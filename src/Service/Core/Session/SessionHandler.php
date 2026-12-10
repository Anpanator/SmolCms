<?php
declare(strict_types=1);

namespace SmolCms\Service\Core\Session;

use DateTime;
use RuntimeException;
use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\Validation\Validator;

/**
 * Database-backed PHP session handler.
 *
 * Writes are a single atomic upsert, so two concurrent requests using the same
 * session cannot interleave a read-modify-write cycle or lose the row. The
 * handler still does not hold a cross-request lock, so concurrent writers use
 * last-write-wins semantics.
 *
 * The row found by validateId() is cached for read(), so a resumed request
 * performs one session lookup instead of separate existence and data reads.
 * Session data is only rewritten when its serialized payload changes, and the
 * activity timestamp is refreshed with one targeted UPDATE at most once per
 * interval.
 */
class SessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private const int ACTIVITY_REFRESH_INTERVAL_SECONDS = 300;

    private ?string $cachedSessionId = null;
    private ?SessionEntity $cachedSession = null;

    public function __construct(
        private SessionEntityService $sessionEntityService,
        private Validator            $validator
    )
    {
    }


    public function close(): bool
    {
        // Each PHP request opens its own handler instance; tests reuse one, so
        // do not let a row cached for the previous request leak into the next.
        $this->forgetCachedSession();
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->sessionEntityService->deleteBySessionId($id);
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
            $created = $this->cachedSession->getCreated();
            $cutoff = time() - $max_lifetime - self::ACTIVITY_REFRESH_INTERVAL_SECONDS;
            if ($created === null || $created->getTimestamp() < $cutoff) {
                // Only the cached row's own cutoff matters. An unrelated expired
                // row must not force a second session SELECT during resume.
                $this->forgetCachedSession();
            }
        }
        return $deleted;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        return $this->loadSession($id)?->getData() ?? '';
    }

    public function write(string $id, string $data): bool
    {
        $created = new DateTime();
        $cached = $this->cachedSessionId === $id ? $this->cachedSession : null;
        if ($cached !== null && $cached->getData() === $data) {
            $this->refreshActivityIfDue($cached, $created);
            return true;
        }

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
        $this->sessionEntityService->upsert($id, $data, $created);
        $this->cachedSessionId = $id;
        $this->cachedSession = $session;

        return true;
    }

    public function validateId(string $id): bool
    {
        return $this->loadSession($id) !== null;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        if ($this->cachedSessionId !== $id) {
            return $this->sessionEntityService->touchBySessionId($id);
        }
        if ($this->cachedSession === null) {
            return false;
        }

        $now = new DateTime();
        if (!$this->isActivityRefreshDue($this->cachedSession, $now)) {
            return true;
        }
        if (!$this->sessionEntityService->touchBySessionId($id)) {
            return false;
        }
        $this->cachedSession->setCreated($now);

        return true;
    }

    private function loadSession(string $id): ?SessionEntity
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
        if ($this->sessionEntityService->touchBySessionId($session->getSessionId())) {
            $session->setCreated($now);
        }
    }

    private function isActivityRefreshDue(SessionEntity $session, DateTime $now): bool
    {
        $lastActivity = $session->getCreated();

        return $lastActivity === null
            || $now->getTimestamp() - $lastActivity->getTimestamp() >= self::ACTIVITY_REFRESH_INTERVAL_SECONDS;
    }

    private function forgetCachedSession(): void
    {
        $this->cachedSessionId = null;
        $this->cachedSession = null;
    }
}
