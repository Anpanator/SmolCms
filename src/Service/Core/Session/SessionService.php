<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Session;

use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\DTO\WebAuthnPendingLogin;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\RequestSchemeResolver;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\WebAuthnLimits;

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
    private const string KEY_WEBAUTHN = 'webauthn';
    private const string WEBAUTHN_REGISTRATION = 'registration';
    private const string WEBAUTHN_LOGIN = 'login';
    private const string WEBAUTHN_LOGIN_CHALLENGE = 'loginChallenge';
    private const string WEBAUTHN_REAUTH = 'reauth';
    private const string WEBAUTHN_REAUTH_CONFIRMATION = 'reauthConfirmation';

    private ?Closure $cookieEmitter = null;

    /** @var Closure(): bool|null */
    private ?Closure $headersSentReader = null;

    private RequestSchemeResolver $schemeResolver;

    private Clock $clock;

    private RequestInput $requestInput;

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
        ?Clock $clock = null,
        private ?SessionHandler $sessionHandler = null,
        ?RequestInput $requestInput = null,
    )
    {
        $this->requestInput = $requestInput ?? new RequestInput();
        $this->schemeResolver = $schemeResolver
            ?? new RequestSchemeResolver(requestInput: $this->requestInput);
        $this->securityService ??= $sessionEntityService === null
            ? null
            : new SessionSecurityService($sessionEntityService);
        $this->clock = $clock ?? new Clock();
    }

    /**
     * Injects a cookie emitter for environments where response headers cannot be
     * observed. Pass null to restore PHP's setcookie().
     */
    public function setCookieEmitter(?Closure $cookieEmitter): void
    {
        $this->cookieEmitter = $cookieEmitter;
    }

    /** Returns the injected cookie emitter, or null when PHP's setcookie() is used. */
    public function getCookieEmitter(): ?Closure
    {
        return $this->cookieEmitter;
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
        $sessionId = $this->requestInput->getCookie(self::SESSION_NAME);
        if (!is_string($sessionId) || $sessionId === '') {
            return;
        }
        if (session_id() !== $sessionId) {
            session_id($sessionId);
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
        $this->requestInput->removeCookie(self::SESSION_NAME);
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

        $this->startNewSession();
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
        $this->clearWebAuthnState();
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
            $this->startNewSession();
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
        $this->clearWebAuthnState();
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
        $this->clearWebAuthnState();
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
            $this->securityService?->clear();
            $this->startNewSession();
            $this->initializeSecurityContext();
            $this->ensureAbsoluteExpiry();
        }

        return $this->ensureCsrfToken();
    }

    /** Validates a presented token without starting or rotating a session. */
    public function validateCsrfToken(#[SensitiveParameter] ?string $presentedToken): bool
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
        return $this->clock->now()->getTimestamp() >= $expiresAt;
    }

    public function destroySession(): void
    {
        $this->securityService?->invalidate();
        $_SESSION = [];
        $this->requestInput->removeCookie(self::SESSION_NAME);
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

    /**
     * Stores a fresh registration challenge bound to the authenticated user and
     * current logout generation, replacing any earlier registration challenge.
     */
    public function beginWebAuthnRegistration(int $userId): string
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('User ID must be a positive integer.');
        }
        $this->ensureSessionActiveForWebAuthn();
        $challenge = self::generateWebAuthnChallenge();
        $state = $this->readWebAuthnState();
        $state[self::WEBAUTHN_REGISTRATION] = [
            'challenge' => $challenge,
            'expiresAt' => $this->webAuthnExpiry(),
            'userId' => $userId,
            'logoutGeneration' => $this->currentSessionLogoutGeneration(),
        ];
        $this->writeWebAuthnState($state);
        return $challenge;
    }

    /**
     * Consumes the registration challenge for an attempt. The stored state is
     * removed even when the user, time, or presented challenge does not match.
     */
    public function consumeWebAuthnRegistrationChallenge(
        int $userId,
        #[SensitiveParameter] ?string $presentedChallenge = null,
    ): ?string {
        $state = $this->readWebAuthnState();
        $entry = $state[self::WEBAUTHN_REGISTRATION] ?? null;
        unset($state[self::WEBAUTHN_REGISTRATION]);
        $this->writeWebAuthnState($state);
        if (!$this->matchesAuthenticatedUser($userId)) {
            return null;
        }
        return $this->validateWebAuthnChallengeEntry(
            $entry,
            $userId,
            $this->currentSessionLogoutGeneration(),
            $presentedChallenge,
        );
    }

    /**
     * Starts a pending password-plus-WebAuthn login. Existing authenticated
     * session identity is cleared so the pending state is never authenticated;
     * any earlier ceremony state is replaced.
     */
    public function beginWebAuthnLogin(int $userId, string $loginName, ?string $clientAddress): string
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('User ID must be a positive integer.');
        }
        if (!mb_check_encoding($loginName, 'UTF-8')) {
            throw new InvalidArgumentException('Login name must be valid UTF-8.');
        }
        $this->ensureSessionActiveForWebAuthn();
        unset(
            $_SESSION[self::KEY_USER],
            $_SESSION[self::KEY_LOGOUT_GENERATION],
            $_SESSION[self::KEY_QUICK_TAGS_ENABLED],
        );
        $this->securityService?->clear();
        $expiresAt = $this->webAuthnExpiry();
        $challenge = self::generateWebAuthnChallenge();
        $this->writeWebAuthnState([
            self::WEBAUTHN_LOGIN => [
                'userId' => $userId,
                'loginName' => $loginName,
                'clientAddress' => $clientAddress,
                'expiresAt' => $expiresAt,
            ],
            self::WEBAUTHN_LOGIN_CHALLENGE => [
                'challenge' => $challenge,
                'expiresAt' => $expiresAt,
                'userId' => $userId,
            ],
        ]);
        return $challenge;
    }

    /** Returns the unexpired pending login context, or null when absent or expired. */
    public function getPendingWebAuthnLogin(): ?WebAuthnPendingLogin
    {
        $state = $this->readWebAuthnState();
        $entry = $state[self::WEBAUTHN_LOGIN] ?? null;
        $pending = $this->validateWebAuthnPendingLogin($entry);
        if ($pending === null) {
            if (array_key_exists(self::WEBAUTHN_LOGIN, $state)
                || array_key_exists(self::WEBAUTHN_LOGIN_CHALLENGE, $state)) {
                unset($state[self::WEBAUTHN_LOGIN], $state[self::WEBAUTHN_LOGIN_CHALLENGE]);
                $this->writeWebAuthnState($state);
            }
            return null;
        }
        return $pending;
    }

    /**
     * Issues a fresh assertion challenge for an unexpired pending login,
     * replacing the previous login challenge and refreshing the pending TTL.
     */
    public function refreshWebAuthnLoginChallenge(): ?string
    {
        $state = $this->readWebAuthnState();
        $pending = $this->validateWebAuthnPendingLogin($state[self::WEBAUTHN_LOGIN] ?? null);
        if ($pending === null) {
            unset($state[self::WEBAUTHN_LOGIN], $state[self::WEBAUTHN_LOGIN_CHALLENGE]);
            $this->writeWebAuthnState($state);
            return null;
        }
        $expiresAt = $this->webAuthnExpiry();
        $challenge = self::generateWebAuthnChallenge();
        $state[self::WEBAUTHN_LOGIN]['expiresAt'] = $expiresAt;
        $state[self::WEBAUTHN_LOGIN_CHALLENGE] = [
            'challenge' => $challenge,
            'expiresAt' => $expiresAt,
            'userId' => $pending->userId,
        ];
        $this->writeWebAuthnState($state);
        return $challenge;
    }

    /**
     * Consumes the pending login assertion challenge for an attempt while
     * leaving the unexpired pending login context so options can be refreshed.
     */
    public function consumeWebAuthnLoginChallenge(
        int $userId,
        #[SensitiveParameter] ?string $presentedChallenge = null,
    ): ?string {
        $state = $this->readWebAuthnState();
        $pending = $this->validateWebAuthnPendingLogin($state[self::WEBAUTHN_LOGIN] ?? null);
        if ($pending === null) {
            unset($state[self::WEBAUTHN_LOGIN], $state[self::WEBAUTHN_LOGIN_CHALLENGE]);
            $this->writeWebAuthnState($state);
            return null;
        }
        $consumed = $this->consumeWebAuthnChallengeState(
            $state,
            self::WEBAUTHN_LOGIN_CHALLENGE,
            'login',
        );
        if ($consumed === null || $pending->userId !== $userId) {
            return null;
        }
        return $this->validateWebAuthnChallengeEntry(
            $consumed['entry'],
            $userId,
            null,
            $presentedChallenge,
        );
    }

    public function clearWebAuthnPendingLogin(): void
    {
        $state = $this->readWebAuthnState();
        unset($state[self::WEBAUTHN_LOGIN], $state[self::WEBAUTHN_LOGIN_CHALLENGE]);
        $this->writeWebAuthnState($state);
    }

    /** Stores a fresh re-authentication assertion challenge for the authenticated user. */
    public function beginWebAuthnReauth(int $userId): string
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('User ID must be a positive integer.');
        }
        $this->ensureSessionActiveForWebAuthn();
        $challenge = self::generateWebAuthnChallenge();
        $state = $this->readWebAuthnState();
        $state[self::WEBAUTHN_REAUTH] = [
            'challenge' => $challenge,
            'expiresAt' => $this->webAuthnExpiry(),
            'userId' => $userId,
            'logoutGeneration' => $this->currentSessionLogoutGeneration(),
        ];
        $this->writeWebAuthnState($state);
        return $challenge;
    }

    /**
     * Consumes the re-authentication challenge for an attempt. The stored state
     * is removed even when the user, time, generation, or challenge mismatches.
     */
    public function consumeWebAuthnReauthChallenge(
        int $userId,
        #[SensitiveParameter] ?string $presentedChallenge = null,
    ): ?string {
        $state = $this->readWebAuthnState();
        $consumed = $this->consumeWebAuthnChallengeState($state, self::WEBAUTHN_REAUTH, 'reauth');
        if ($consumed === null || !$this->matchesAuthenticatedUser($userId)) {
            return null;
        }
        return $this->validateWebAuthnChallengeEntry(
            $consumed['entry'],
            $userId,
            $this->currentSessionLogoutGeneration(),
            $presentedChallenge,
        );
    }

    public function clearWebAuthnReauthChallenge(): void
    {
        $state = $this->readWebAuthnState();
        unset($state[self::WEBAUTHN_REAUTH]);
        $this->writeWebAuthnState($state);
    }

    /** Grants a single-use re-authentication confirmation bound to user and logout generation. */
    public function setWebAuthnReauthConfirmation(int $userId): void
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('User ID must be a positive integer.');
        }
        $this->ensureSessionActiveForWebAuthn();
        $state = $this->readWebAuthnState();
        $state[self::WEBAUTHN_REAUTH_CONFIRMATION] = [
            'userId' => $userId,
            'expiresAt' => $this->webAuthnExpiry(),
            'logoutGeneration' => $this->currentSessionLogoutGeneration(),
        ];
        $this->writeWebAuthnState($state);
    }

    public function hasValidWebAuthnReauthConfirmation(int $userId): bool
    {
        $state = $this->readWebAuthnState();
        if (!array_key_exists(self::WEBAUTHN_REAUTH_CONFIRMATION, $state)) {
            return false;
        }
        $valid = $this->validateWebAuthnReauthConfirmation(
            $state[self::WEBAUTHN_REAUTH_CONFIRMATION],
            $userId,
        );
        if (!$valid) {
            unset($state[self::WEBAUTHN_REAUTH_CONFIRMATION]);
            $this->writeWebAuthnState($state);
        }
        return $valid;
    }

    public function consumeWebAuthnReauthConfirmation(int $userId): bool
    {
        $state = $this->readWebAuthnState();
        $entry = $state[self::WEBAUTHN_REAUTH_CONFIRMATION] ?? null;
        unset($state[self::WEBAUTHN_REAUTH_CONFIRMATION]);
        $this->writeWebAuthnState($state);
        return $this->validateWebAuthnReauthConfirmation($entry, $userId);
    }

    /** Clears every pending WebAuthn challenge, login, and confirmation state. */
    public function clearWebAuthnState(): void
    {
        $this->writeWebAuthnState([]);
    }

    private function ensureSessionActiveForWebAuthn(): void
    {
        $restart = $this->securityService?->isInvalidated() === true;
        if ($restart) {
            if ($this->isSessionActive()) {
                $this->destroySession();
            }
            $this->securityService?->clear();
        }
        if ($this->isSessionActive()) {
            return;
        }
        $this->startNewSession();
        $this->initializeSecurityContext();
        $this->ensureAbsoluteExpiry();
    }

    private function generateWebAuthnChallenge(): string
    {
        return Base64Url::encode(random_bytes(WebAuthnLimits::CHALLENGE_BYTES));
    }

    private function webAuthnExpiry(): int
    {
        return $this->clock->now()->getTimestamp() + WebAuthnLimits::CEREMONY_STATE_TTL_SECONDS;
    }

    private function currentSessionLogoutGeneration(): int
    {
        if ($this->securityService?->isAuthenticated() === true) {
            return $this->securityService->getLogoutGeneration();
        }
        $generation = $_SESSION[self::KEY_LOGOUT_GENERATION] ?? 0;
        return is_int($generation) && $generation >= 0 ? $generation : 0;
    }

    private function matchesAuthenticatedUser(int $userId): bool
    {
        return $this->getUserData()?->id === $userId;
    }

    /** @return array<string, mixed> */
    private function readWebAuthnState(): array
    {
        if ($this->securityService?->isInvalidated() === true) {
            $this->clearWebAuthnState();
            return [];
        }
        $state = $_SESSION[self::KEY_WEBAUTHN] ?? [];
        if (!is_array($state)) {
            $this->clearWebAuthnState();
            return [];
        }
        return $state;
    }

    /** @param array<string, mixed> $state */
    private function writeWebAuthnState(#[SensitiveParameter] array $state): void
    {
        $this->setWebAuthnState($state);
        $this->persistWebAuthnState();
    }

    /** @param array<string, mixed> $state */
    private function setWebAuthnState(#[SensitiveParameter] array $state): void
    {
        if ($state === []) {
            unset($_SESSION[self::KEY_WEBAUTHN]);
            return;
        }
        $_SESSION[self::KEY_WEBAUTHN] = $state;
    }

    private function persistWebAuthnState(): void
    {
        if ($this->sessionHandler === null || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $data = session_encode();
        if ($data === false) {
            throw new InvalidStateException('Could not encode WebAuthn session state.');
        }
        $sessionId = session_id();
        if ($sessionId !== '') {
            $this->sessionHandler->writeWebAuthnState($sessionId, $data);
        }
    }

    private function currentSessionData(): ?string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $data = session_encode();
        return $data === false ? null : $data;
    }

    /**
     * Removes one challenge locally and claims its exact persisted payload.
     * The returned entry retains the checks performed by the caller.
     *
     * @param array<string, mixed> $state
     * @return array{entry: array<string, mixed>, challenge: string}|null
     */
    private function consumeWebAuthnChallengeState(
        #[SensitiveParameter] array &$state,
        string $key,
        string $ceremony,
    ): ?array {
        if ($this->sessionHandler !== null && $this->sessionEntityService?->isInTransaction()) {
            return null;
        }
        if ($this->sessionHandler === null && $this->sessionEntityService !== null) {
            return null;
        }
        $entry = $state[$key] ?? null;
        $previousData = $this->currentSessionData();
        unset($state[$key]);
        $this->setWebAuthnState($state);
        $challenge = is_array($entry) ? ($entry['challenge'] ?? null) : null;
        $expiresAt = is_array($entry) ? ($entry['expiresAt'] ?? null) : null;
        if (!is_string($challenge) || $challenge === '' || !is_int($expiresAt)) {
            $this->writeWebAuthnState($state);
            return null;
        }
        if ($this->sessionHandler !== null) {
            if ($previousData === null || !$this->sessionHandler->claimWebAuthnChallenge(
                $challenge,
                $ceremony,
                $expiresAt,
                $previousData,
            )) {
                return null;
            }
        } else {
            $this->writeWebAuthnState($state);
        }
        return ['entry' => $entry, 'challenge' => $challenge];
    }

    private function validateWebAuthnChallengeEntry(
        #[SensitiveParameter] mixed $entry,
        int $userId,
        ?int $expectedLogoutGeneration,
        #[SensitiveParameter] ?string $presentedChallenge,
    ): ?string {
        if (!is_array($entry)) {
            return null;
        }
        $challenge = $entry['challenge'] ?? null;
        $expiresAt = $entry['expiresAt'] ?? null;
        $entryUserId = $entry['userId'] ?? null;
        if (!is_string($challenge)
            || $challenge === ''
            || !is_int($expiresAt)
            || !is_int($entryUserId)
            || $entryUserId !== $userId) {
            return null;
        }
        if ($expiresAt <= $this->clock->now()->getTimestamp()) {
            return null;
        }
        if ($expectedLogoutGeneration !== null) {
            $generation = $entry['logoutGeneration'] ?? null;
            if (!is_int($generation) || $generation !== $expectedLogoutGeneration) {
                return null;
            }
        }
        if ($presentedChallenge !== null
            && !hash_equals($challenge, $presentedChallenge)) {
            return null;
        }
        return $challenge;
    }

    private function validateWebAuthnPendingLogin(#[SensitiveParameter] mixed $entry): ?WebAuthnPendingLogin
    {
        if (!is_array($entry)) {
            return null;
        }
        $userId = $entry['userId'] ?? null;
        $loginName = $entry['loginName'] ?? null;
        $clientAddress = $entry['clientAddress'] ?? null;
        $expiresAt = $entry['expiresAt'] ?? null;
        if (!is_int($userId)
            || $userId < 1
            || !is_string($loginName)
            || !is_int($expiresAt)
            || ($clientAddress !== null && !is_string($clientAddress))) {
            return null;
        }
        if ($expiresAt <= $this->clock->now()->getTimestamp()) {
            return null;
        }
        return new WebAuthnPendingLogin($userId, $loginName, $clientAddress, $expiresAt);
    }

    private function validateWebAuthnReauthConfirmation(#[SensitiveParameter] mixed $entry, int $userId): bool
    {
        if (!is_array($entry)) {
            return false;
        }
        $entryUserId = $entry['userId'] ?? null;
        $expiresAt = $entry['expiresAt'] ?? null;
        $logoutGeneration = $entry['logoutGeneration'] ?? null;
        if (!is_int($entryUserId)
            || $entryUserId !== $userId
            || !is_int($expiresAt)
            || !is_int($logoutGeneration)) {
            return false;
        }
        if (!$this->matchesAuthenticatedUser($userId)) {
            return false;
        }
        if ($expiresAt <= $this->clock->now()->getTimestamp()) {
            return false;
        }
        return $logoutGeneration === $this->currentSessionLogoutGeneration();
    }

    private function isSessionActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    /**
     * Starts a new PHP session without letting session_start() fall back to the
     * cookie superglobal. Incoming request cookies are read only from the
     * shared request input snapshot, and only by resumeSession().
     */
    private function startNewSession(): void
    {
        session_id('');
        session_start($this->getSessionOptions());
    }

    private function ensureAbsoluteExpiry(): void
    {
        if (is_int($_SESSION[self::KEY_ABSOLUTE_EXPIRES_AT] ?? null)) {
            return;
        }
        $_SESSION[self::KEY_ABSOLUTE_EXPIRES_AT] =
            $this->clock->now()->getTimestamp() + self::ABSOLUTE_SESSION_LIFETIME;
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
    private function emitCookie(string $name, #[SensitiveParameter] string $value, array $options): void
    {
        if ($this->cookieEmitter !== null) {
            ($this->cookieEmitter)($name, $value, $options);
            return;
        }

        setcookie($name, $value, $options);
    }
}
