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
 */
readonly class SessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function __construct(
        private SessionEntityService $sessionEntityService,
        private Validator            $validator
    )
    {
    }


    public function close(): bool
    {
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->sessionEntityService->deleteBySessionId($id);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->sessionEntityService->deleteOlderThan($max_lifetime);
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        $session = $this->sessionEntityService->findOneBySessionId($id);
        return $session ? $session->getData() : '';
    }

    public function write(string $id, string $data): bool
    {
        $created = new DateTime();
        $session = new SessionEntity(
            id: null,
            sessionId: $id,
            created: $created,
            data: $data
        );

        $validationResult = $this->validator->validate($session);
        if (!$validationResult->isValid()) {
            throw new RuntimeException("Invalid Session: {$validationResult->getMessagesAsString()}");
        }
        $this->sessionEntityService->upsert($id, $data, $created);

        return true;
    }

    public function validateId(string $id): bool
    {
        return $this->sessionEntityService->sessionIdExists($id);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->sessionEntityService->touchBySessionId($id);
    }
}
