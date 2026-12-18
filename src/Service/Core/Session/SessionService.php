<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Session;

use Closure;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\SessionEntityService;

class SessionService
{
    public const string SESSION_NAME = 'session';
    private const int SESSION_LIFETIME = 24 * 60 * 60;
    private const int ABSOLUTE_SESSION_LIFETIME = 30 * 24 * 60 * 60;
    private const SESSION_OPTIONS = [
        'name' => self::SESSION_NAME,
        'cookie_lifetime' => self::SESSION_LIFETIME,
        // Keep server-side sessions for the same lifetime as the cookie. The
        // default 1440 seconds would otherwise discard them after 24 minutes.
        'gc_maxlifetime' => self::SESSION_LIFETIME,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
        'use_strict_mode' => true,
        'use_only_cookies' => true,
    ];
    private const string KEY_USER = 'user';
    private const string KEY_QUICK_TAGS_ENABLED = 'quickTagsEnabled';
    private const string KEY_ABSOLUTE_EXPIRES_AT = 'absoluteExpiresAt';
    private const string KEY_CSRF_TOKEN = 'csrfToken';
    private const string KEY_LOGOUT_GENERATION = 'logoutGeneration';

    private ?Closure $cookieEmitter = null;

    /** @var Closure(): bool|null */
    private ?Closure $headersSentReader = null;

    private RequestSchemeResolver $schemeResolver;

    /**
     * @param bool|null $cookieSecure Force the session cookie's Secure flag. Null uses the
     *                                SESSION_COOKIE_SECURE configuration or derives it from
     *                                the request scheme.
     */
    public function __construct(
        private ?bool $cookieSecure = null,
        private ?AuditLogService $auditLogService = null,
        private ?SessionEntityService $sessionEntityService = null,
        ?RequestSchemeResolver $schemeResolver = null,
        private ?SessionSecurityService $securityService = null,
    )
    {
        $this->schemeResolver = $schemeResolver ?? new RequestSchemeResolver();
        $this->securityService ??= $sessionEntityService === null
            ? null
            : new SessionSecurityService($sessionEntityService);
    }

    /** Injects a cookie emitter for environments where response headers cannot be observed. */
    public function setCookieEmitter(Closure $cookieEmitter): void
    {
        $this->cookieEmitter = $cookieEmitter;
    }

    /** Injects the headers-sent probe so tests can exercise both branches without a subclass. */
    public function setHeadersSentReader(Closure $headersSentReader): void
    {
        $this->headersSentReader = $headersSentReader;
    }

    /**
     * @return void
     *
     * Will start a session ONLY if a session cookie is detected and no session is active.
     */
    public function resumeSession(): void
    {
        if ($this->isSessionActive()) {
            throw new InvalidStateException('Session already started.');
        }
        if (!isset($_COOKIE[self::SESSION_NAME])) {
            return;
        }
        if (session_start($this->getSessionOptions())) {
            if ($this->isAbsoluteLifetimeExceeded()) {
                $this->destroySession();
                return;
            }
            // Authorization validates the generation against the current user
            // row. Defer that lookup until the row is needed, avoiding a second
            // user query on every ordinary session resume.
            $this->initializeSecurityContext();
            $this->ensureAbsoluteExpiry();
            $this->refreshSessionCookie();
        }
    }

    public function discardStaleSessionCookie(): void
    {
        unset($_COOKIE[self::SESSION_NAME]);
        if ($this->headersSent()) {
            return;
        }

        $this->emitCookie(self::SESSION_NAME, '', $this->buildCookieOptions(time() - 3600));
    }

    /**
     * Starts a session. An already active session is not an error: the identifier is
     * regenerated instead, so callers can safely use this on every successful login.
     */
    public function startSession(): void
    {
        $this->startSessionInternal(forLogin: false);
    }

    /**
     * Starts the login session without rotating an already active identifier.
     * The controller binds the freshly authenticated identity first, then uses
     * regenerateId() so the normal logout-generation guard applies to the new
     * session rather than to the identity being replaced.
     */
    public function startSessionForLogin(): void
    {
        $this->startSessionInternal(forLogin: true);
    }

    private function startSessionInternal(bool $forLogin): void
    {
        if ($this->isSessionActive()) {
            if ($forLogin) {
                $this->ensureAbsoluteExpiry();
                return;
            }
            $this->regenerateId();
            return;
        }

        session_start($this->getSessionOptions());
        $this->initializeSecurityContext();
        if (!$forLogin && !$this->isSessionSecurityContextValid(fresh: true)) {
            $this->destroySession();
            return;
        }
        $this->ensureAbsoluteExpiry();
    }

    /**
     * Rotates the session identifier and deletes the previous session record.
     * The new identifier is also emitted as a cookie when headers can still be sent.
     * The synchronizer CSRF token rotates with the identifier unless the caller is
     * only refreshing the privilege snapshot and wants to keep the client's token.
     */
    public function regenerateId(bool $rotateCsrfToken = true, bool $freshSecurityCheck = true): void
    {
        if ($this->securityService !== null
            && !$this->securityService->isAuthenticated()
            && !$this->securityService->isInvalidated()
        ) {
            $this->initializeSecurityContext();
        }
        if (!$this->isSessionSecurityContextValid(fresh: $freshSecurityCheck)) {
            $this->destroySession();
            return;
        }

        if (!$this->isSessionActive()) {
            session_start($this->getSessionOptions());
            $this->initializeSecurityContext();
            if (!$this->isSessionSecurityContextValid(fresh: $freshSecurityCheck)) {
                $this->destroySession();
                return;
            }
            $this->ensureAbsoluteExpiry();
            if ($rotateCsrfToken) {
                $this->rotateCsrfToken();
            }
            $this->refreshSessionCookie();
            return;
        }

        // session_regenerate_id() warns when headers were already sent, so skip the
        // rotation in that case. This only affects responses that already started
        // streaming, not the regular request pipeline.
        if ($this->headersSent()) {
            return;
        }

        if (session_regenerate_id(true)) {
            if ($rotateCsrfToken) {
                $this->rotateCsrfToken();
            }
            $this->refreshSessionCookie();
        }
    }

    public function setUserData(SessionUserData $userData): void
    {
        if ($this->securityService !== null) {
            if (!$this->securityService->isCurrent()) {
                $this->destroySession();
                return;
            }
            if (!$this->securityService->isAuthenticated()
                || $this->securityService->getUserId() !== $userData->id
            ) {
                $generation = $this->securityService->currentGeneration($userData->id);
                if ($generation === null) {
                    $this->securityService->invalidate();
                    $this->destroySession();
                    return;
                }
                $this->securityService->bind($userData->id, $generation);
            }
            $_SESSION[self::KEY_LOGOUT_GENERATION] = $this->securityService->getLogoutGeneration();
        }

        $this->writeUserData($userData);
    }

    /** Binds a deliberately authenticated login to the current logout generation. */
    public function setAuthenticatedUserData(SessionUserData $userData): void
    {
        if ($this->securityService === null) {
            $this->writeUserData($userData);
            return;
        }

        $generation = $this->securityService->currentGeneration($userData->id);
        if ($generation === null) {
            $this->securityService->invalidate();
            $this->destroySession();
            return;
        }
        $this->securityService->bind($userData->id, $generation);
        $_SESSION[self::KEY_LOGOUT_GENERATION] = $generation;
        $this->writeUserData($userData);
    }

    private function writeUserData(SessionUserData $userData): void
    {
        $_SESSION[self::KEY_USER] = $userData;
        $this->ensureCsrfToken();
    }

    public function isSessionSecurityContextValid(bool $fresh = false): bool
    {
        return $this->securityService === null || $this->securityService->isCurrent($fresh);
    }

    private function initializeSecurityContext(): void
    {
        if ($this->securityService === null) {
            return;
        }
        $userData = $this->getUserData();
        if ($userData === null) {
            $this->securityService->clear();
            return;
        }

        // Sessions created before the generation was introduced use generation
        // zero. A later logout therefore invalidates them without forcing a
        // deployment-wide logout before the first revocation.
        $generation = $_SESSION[self::KEY_LOGOUT_GENERATION] ?? 0;
        if (!is_int($generation) || $generation < 0) {
            $generation = 0;
        }
        $this->securityService->bind($userData->id, $generation);
        $_SESSION[self::KEY_LOGOUT_GENERATION] = $generation;
    }

    public function getUserData(): ?SessionUserData
    {
        return $_SESSION[self::KEY_USER] ?? null;
    }

    /**
     * Returns the session's CSRF token, or null for an anonymous session. Legacy
     * sessions that predate the token receive one lazily.
     */
    public function getCsrfToken(): ?string
    {
        if ($this->getUserData() === null) {
            return null;
        }

        return $this->ensureCsrfToken();
    }

    /**
     * Returns a synchronizer token bound to the current pre-authentication
     * browser session, starting an anonymous session when necessary.
     */
    public function getPreSessionCsrfToken(): string
    {
        $restart = $this->securityService?->isInvalidated() === true;
        if ($restart && $this->isSessionActive()) {
            $this->destroySession();
        }
        if (!$this->isSessionActive()) {
            if ($restart) {
                session_id('');
            }
            $this->securityService?->clear();
            session_start($this->getSessionOptions());
            $this->initializeSecurityContext();
            $this->ensureAbsoluteExpiry();
        }

        return $this->ensureCsrfToken();
    }

    /** Validates a presented token without starting or rotating a session. */
    public function validateCsrfToken(?string $presentedToken): bool
    {
        if ($presentedToken === null || $presentedToken === '') {
            return false;
        }
        $sessionToken = $_SESSION[self::KEY_CSRF_TOKEN] ?? null;

        return is_string($sessionToken)
            && $sessionToken !== ''
            && hash_equals($sessionToken, $presentedToken);
    }

    /** Generates the CSRF token if the session does not have one yet. */
    public function ensureCsrfToken(): string
    {
        $token = $_SESSION[self::KEY_CSRF_TOKEN] ?? null;
        if (!is_string($token) || $token === '') {
            $token = $this->rotateCsrfToken();
        }

        return $token;
    }

    private function rotateCsrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION[self::KEY_CSRF_TOKEN] = $token;

        return $token;
    }

    public function setQuickTagsEnabled(bool $enabled): void
    {
        $_SESSION[self::KEY_QUICK_TAGS_ENABLED] = $enabled;
    }

    public function getQuickTagsEnabled(): bool
    {
        return ($_SESSION[self::KEY_QUICK_TAGS_ENABLED] ?? false) === true;
    }

    /**
     * Returns whether the server-side absolute lifetime of the current session has
     * elapsed. Legacy sessions without a stored deadline receive one lazily.
     */
    public function isAbsoluteLifetimeExceeded(): bool
    {
        $expiresAt = $_SESSION[self::KEY_ABSOLUTE_EXPIRES_AT] ?? null;
        if (!is_int($expiresAt)) {
            if ($this->isSessionActive()) {
                $this->ensureAbsoluteExpiry();
            }
            return false;
        }
        return time() >= $expiresAt;
    }

    public function destroySession(): void
    {
        $this->securityService?->invalidate();
        $_SESSION = [];
        unset($_COOKIE[self::SESSION_NAME]);
        if (!$this->isSessionActive()) {
            return;
        }
        if (ini_get('session.use_cookies') && !$this->headersSent()) {
            $this->emitCookie(self::SESSION_NAME, '', $this->buildCookieOptions(time() - 3600));
        }
        session_destroy();
    }

    /**
     * Removes the server-side session row and records the LOGOUT audit entry in
     * one database transaction, then clears the cookie and PHP session state.
     * A failed audit write therefore leaves the session usable and records no
     * logout. Direct constructions without the database services fall back to
     * the old best-effort process-local logout.
     */
    public function logout(?int $userId, ?string $clientAddress): void
    {
        if ($userId === null) {
            $this->destroySession();
            return;
        }
        if ($this->auditLogService === null) {
            $this->destroySession();
            return;
        }
        if ($this->sessionEntityService === null) {
            // No database session store is wired; record first so a failed audit
            // write leaves the session usable instead of silently losing LOGOUT.
            $this->auditLogService->record(
                $userId,
                AuditActionType::LOGOUT,
                'client=' . ($clientAddress ?? 'unknown'),
            );
            $this->destroySession();
            return;
        }

        $sessionId = $this->isSessionActive() ? session_id() : '';
        $this->sessionEntityService->runInTransaction(function () use (
            $sessionId,
            $userId,
            $clientAddress,
        ): void {
            // Advance the user-wide generation in the same transaction as the
            // current-row deletion and audit entry. Any older in-flight session
            // fails the generation guard before it can rotate or insert a row.
            $this->sessionEntityService->advanceLogoutGeneration($userId);
            if ($sessionId !== '') {
                $this->sessionEntityService->deleteBySessionId($sessionId);
            }
            $this->auditLogService->record(
                $userId,
                AuditActionType::LOGOUT,
                'client=' . ($clientAddress ?? 'unknown'),
            );
        });

        $this->destroySession();
    }

    private function isSessionActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    private function ensureAbsoluteExpiry(): void
    {
        if (is_int($_SESSION[self::KEY_ABSOLUTE_EXPIRES_AT] ?? null)) {
            return;
        }
        $_SESSION[self::KEY_ABSOLUTE_EXPIRES_AT] = time() + self::ABSOLUTE_SESSION_LIFETIME;
    }

    /**
     * @return array<string, int|string|bool>
     */
    private function getSessionOptions(): array
    {
        return [...self::SESSION_OPTIONS, 'cookie_secure' => $this->isCookieSecure()];
    }

    private function refreshSessionCookie(): void
    {
        if ($this->headersSent() || $this->securityService?->isInvalidated()) {
            return;
        }

        $cookieParams = session_get_cookie_params();
        $lifetime = $cookieParams['lifetime'] > 0
            ? $cookieParams['lifetime']
            : self::SESSION_LIFETIME;
        $this->emitCookie(self::SESSION_NAME, session_id(), $this->buildCookieOptions(time() + $lifetime));
    }

    /**
     * @return array<string, int|string|bool>
     */
    private function buildCookieOptions(int $expires): array
    {
        $cookieParams = session_get_cookie_params();
        $options = [
            'expires' => $expires,
            'path' => $cookieParams['path'] !== '' ? $cookieParams['path'] : '/',
            'secure' => $this->isCookieSecure(),
            'httponly' => self::SESSION_OPTIONS['cookie_httponly'],
            'samesite' => self::SESSION_OPTIONS['cookie_samesite'],
        ];
        if ($cookieParams['domain'] !== '') {
            $options['domain'] = $cookieParams['domain'];
        }

        return $options;
    }

    /**
     * The Secure flag is forced by configuration when SESSION_COOKIE_SECURE is a
     * boolean; a null value derives it from the request scheme instead.
     */
    private function isCookieSecure(): bool
    {
        if ($this->cookieSecure !== null) {
            return $this->cookieSecure;
        }
        if (defined('SESSION_COOKIE_SECURE')) {
            $configured = constant('SESSION_COOKIE_SECURE');
            if (is_bool($configured)) {
                return $configured;
            }
        }

        return $this->schemeResolver->isHttps();
    }

    protected function headersSent(): bool
    {
        return $this->headersSentReader !== null
            ? ($this->headersSentReader)()
            : headers_sent();
    }

    /** @param array<string, int|string|bool> $options */
    private function emitCookie(string $name, string $value, array $options): void
    {
        if ($this->cookieEmitter !== null) {
            ($this->cookieEmitter)($name, $value, $options);
            return;
        }

        setcookie($name, $value, $options);
    }
}
