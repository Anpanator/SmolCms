<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Session;

use DateTime;
use RuntimeException;
use SensitiveParameter;
use SessionHandlerInterface;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\Validation\Validator;

/**
 * Database-backed PHP session handler.
 *
 * Changed writes are existence-checked: a session that this request read is
 * updated only while its row still exists, so a write that races a logout or
 * identifier rotation cannot recreate the deleted row. The missing row is a
 * silent discard, not an insert; only a genuinely new identifier created by
 * login or rotation is inserted. Fresh authenticated inserts use a
 * generation-conditioned SQL statement, and an invalidated request discards all
 * later writes. Ordinary concurrent writers for a live row use last-write-wins
 * semantics; WebAuthn state writes and claims instead use compare-and-swap
 * updates so stale ceremony writes are discarded.
 *
 * The row found by validateId() is cached for read(), so a resumed request
 * performs one session lookup instead of separate existence and data reads.
 * Session data is only rewritten when its serialized payload changes, and the
 * activity timestamp is refreshed with one targeted UPDATE at most once per
 * interval.
 */
class SessionHandler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface
{
    private const int ACTIVITY_REFRESH_INTERVAL_SECONDS = 300;

    private ?string $cachedSessionId = null;
    private ?SessionEntity $cachedSession = null;
    private bool $webAuthnWriteInProgress = false;

    /** @var array<string, true> Sessions known to be deleted; their writes must not re-insert. */
    private array $discardedSessionIds = [];

    public function __construct(
        private SessionEntityService $sessionEntityService,
        private Validator            $validator,
        private ?SessionSecurityService $securityService = null,
    )
    {
        $this->securityService ??= new SessionSecurityService($sessionEntityService);
    }


    public function close(): bool
    {
        // Each PHP request opens its own handler instance; tests reuse one, so
        // do not let a row cached for the previous request leak into the next.
        $this->forgetCachedSession();
        return true;
    }

    public function create_sid(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function destroy(#[SensitiveParameter] string $id): bool
    {
        $this->sessionEntityService->deleteBySessionId($id);
        $this->discardedSessionIds[$id] = true;
        if ($this->cachedSessionId === $id) {
            $this->cachedSession = null;
        }
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        // The timestamp is refreshed at most once per interval but may lag the
        // last request by that much. Allow the interval as tolerance so an idle
        // session is not deleted before its cookie could expire.
        $deleted = $this->sessionEntityService->deleteOlderThan(
            $max_lifetime + self::ACTIVITY_REFRESH_INTERVAL_SECONDS,
        );
        if ($deleted > 0 && $this->cachedSession !== null) {
            $sessionId = $this->cachedSession->getSessionId();
            $created = $this->cachedSession->getCreated();
            $cutoff = time() - $max_lifetime - self::ACTIVITY_REFRESH_INTERVAL_SECONDS;
            if ($created === null || $created->getTimestamp() < $cutoff) {
                // The same cutoff deleted the cached row. Mark it deleted so a
                // later write does not insert it again as a new identifier.
                // Only the cached row's own cutoff matters. An unrelated expired
                // row must not force a second session SELECT during resume.
                $this->discardWrite($sessionId);
            }
        }
        return $deleted;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function read(#[SensitiveParameter] string $id): string
    {
        return $this->loadSession($id)?->getData() ?? '';
    }

    public function write(#[SensitiveParameter] string $id, #[SensitiveParameter] string $data): bool
    {
        if ($this->securityService?->isInvalidated()) {
            $this->discardWrite($id);
            return true;
        }

        $created = new DateTime();
        $cached = $this->cachedSessionId === $id ? $this->cachedSession : null;
        if ($cached !== null && $cached->getData() === $data) {
            $this->refreshActivityIfDue($cached, $created);
            return true;
        }
        if (isset($this->discardedSessionIds[$id])) {
            // The row was deleted while this request was in flight. Discard the
            // stale write instead of resurrecting the logged-out session.
            $this->forgetCachedSession();
            return true;
        }

        $session = $this->createValidatedSession($cached, $id, $data, $created);
        if ($cached !== null) {
            if (!$this->updateExistingSession($cached, $session, $id, $data, $created)) {
                return true;
            }
        } elseif (!$this->insertNewSession($id, $data, $created)) {
            return true;
        }
        if ($this->webAuthnWriteInProgress && $this->resolveWebAuthnRowId($session, $id) === null) {
            return true;
        }
        $this->rememberCachedSession($id, $session);

        return true;
    }

    /** Persists WebAuthn state with a compare-and-swap update for existing rows. */
    public function writeWebAuthnState(#[SensitiveParameter] string $id, #[SensitiveParameter] string $data): bool
    {
        $this->webAuthnWriteInProgress = true;
        try {
            return $this->write($id, $data);
        } finally {
            $this->webAuthnWriteInProgress = false;
        }
    }

    /**
     * Atomically claims the challenge represented by the current session
     * payload. The expected payload must still be the handler's cached row.
     */
    public function claimWebAuthnChallenge(
        #[SensitiveParameter] string $challenge,
        string $ceremony,
        int $expiresAt,
        #[SensitiveParameter] string $expectedData,
    ): bool {
        $id = session_id();
        $cached = $this->cachedSessionId === $id ? $this->cachedSession : null;
        $rowId = $cached?->getId();
        if ($id === '' || $cached === null || $rowId === null || $cached->getData() !== $expectedData) {
            if ($id !== '') {
                $this->discardWrite($id);
            }
            return false;
        }
        $newData = session_encode();
        if ($newData === false) {
            throw new RuntimeException('Could not encode the WebAuthn session claim.');
        }
        $claimedAt = new DateTime();
        $claimed = $this->sessionEntityService->claimWebAuthnChallenge(
            $id,
            $rowId,
            $expectedData,
            $newData,
            hash('sha256', $challenge),
            $ceremony,
            $expiresAt,
            $claimedAt,
        );
        if (!$claimed) {
            $this->discardWrite($id);
            return false;
        }
        $cached->setData($newData);
        $cached->setCreated($claimedAt);
        return true;
    }

    public function validateId(#[SensitiveParameter] string $id): bool
    {
        return $this->loadSession($id) !== null;
    }

    public function updateTimestamp(#[SensitiveParameter] string $id, #[SensitiveParameter] string $data): bool
    {
        if ($this->securityService?->isInvalidated()) {
            $this->discardWrite($id);
            return true;
        }
        if ($this->cachedSessionId !== $id) {
            // Report success even when the row is gone: a discarded activity
            // refresh must not make PHP emit a shutdown warning.
            $this->sessionEntityService->touchBySessionId($id);
            return true;
        }
        if ($this->cachedSession === null) {
            return true;
        }

        $now = new DateTime();
        if (!$this->isActivityRefreshDue($this->cachedSession, $now)) {
            return true;
        }
        if (!$this->sessionEntityService->touchBySessionId($id)) {
            // The row was deleted while this request was in flight; ignore the
            // touch and remember that a later write must not insert it again.
            $this->discardWrite($id);
            return true;
        }
        $this->cachedSession->setCreated($now);

        return true;
    }

    private function createValidatedSession(
        ?SessionEntity $cached,
        #[SensitiveParameter] string $id,
        #[SensitiveParameter] string $data,
        DateTime $created,
    ): SessionEntity {
        $session = new SessionEntity(
            id: $cached?->getId(),
            sessionId: $id,
            created: $created,
            data: $data
        );

        $validationResult = $this->validator->validate($session);
        if (!$validationResult->isValid()) {
            throw new RuntimeException("Invalid Session: {$validationResult->getMessagesAsString()}");
        }

        return $session;
    }

    private function updateExistingSession(
        SessionEntity $cached,
        SessionEntity $session,
        #[SensitiveParameter] string $id,
        #[SensitiveParameter] string $data,
        DateTime $created,
    ): bool {
        if ($this->webAuthnWriteInProgress) {
            $rowId = $this->resolveWebAuthnRowId($cached, $id);
            if ($rowId === null) {
                return false;
            }
            $session->setId($rowId);
            $updated = $this->sessionEntityService->updateBySessionIdAndData(
                $id,
                $data,
                $created,
                $cached->getData(),
                $rowId,
            );
        } else {
            $updated = $this->sessionEntityService->updateBySessionId($id, $data, $created);
        }
        if (!$updated) {
            $this->discardWrite($id);
            return false;
        }

        return true;
    }

    private function insertNewSession(
        #[SensitiveParameter] string $id,
        #[SensitiveParameter] string $data,
        DateTime $created,
    ): bool {
        // A missing cached row means this request created the identifier
        // (login or rotation); resumed sessions always have a cached row.
        // Authenticated inserts use one generation-conditioned statement,
        // rather than a separate check followed by an autocommit INSERT.
        $inserted = true;
        if ($this->securityService?->isAuthenticated()) {
            $userId = $this->securityService->getUserId();
            $inserted = $userId !== null && $this->sessionEntityService->insertForGeneration(
                $id,
                $data,
                $created,
                $userId,
                $this->securityService->getLogoutGeneration(),
            );
        } else {
            $this->sessionEntityService->insert($id, $data, $created);
        }
        if (!$inserted) {
            $this->securityService?->invalidate();
            $this->discardWrite($id);
            return false;
        }

        return true;
    }

    private function resolveWebAuthnRowId(
        SessionEntity $session,
        #[SensitiveParameter] string $sessionId,
    ): ?int {
        $rowId = $session->getId();
        if ($rowId !== null) {
            return $rowId;
        }
        $rowId = $this->sessionEntityService->findOneBySessionId($sessionId)?->getId();
        if ($rowId === null) {
            $this->discardWrite($sessionId);
            return null;
        }
        $session->setId($rowId);

        return $rowId;
    }

    private function rememberCachedSession(#[SensitiveParameter] string $id, SessionEntity $session): void
    {
        $this->cachedSessionId = $id;
        $this->cachedSession = $session;
    }

    private function loadSession(#[SensitiveParameter] string $id): ?SessionEntity
    {
        if ($this->cachedSessionId === $id) {
            return $this->cachedSession;
        }

        $this->cachedSessionId = $id;
        $this->cachedSession = $this->sessionEntityService->findOneBySessionId($id);

        return $this->cachedSession;
    }

    private function refreshActivityIfDue(SessionEntity $session, DateTime $now): void
    {
        if (!$this->isActivityRefreshDue($session, $now)) {
            return;
        }
        $sessionId = $session->getSessionId();
        if ($this->sessionEntityService->touchBySessionId($sessionId)) {
            $session->setCreated($now);
            return;
        }
        $this->discardWrite($sessionId);
    }

    private function isActivityRefreshDue(SessionEntity $session, DateTime $now): bool
    {
        $lastActivity = $session->getCreated();

        return $lastActivity === null
            || $now->getTimestamp() - $lastActivity->getTimestamp() >= self::ACTIVITY_REFRESH_INTERVAL_SECONDS;
    }

    private function discardWrite(#[SensitiveParameter] string $sessionId): void
    {
        $this->discardedSessionIds[$sessionId] = true;
        $this->forgetCachedSession();
    }

    private function forgetCachedSession(): void
    {
        $this->cachedSessionId = null;
        $this->cachedSession = null;
    }
}
