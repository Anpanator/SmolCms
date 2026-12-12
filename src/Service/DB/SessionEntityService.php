<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Persistence\SessionEntity;

readonly class SessionEntityService extends EntityService
{
    public function findOneBySessionId(string $sessionId): ?SessionEntity
    {
        $qc = new QueryCriteria();
        $qc->select(SessionEntity::class)
            ->andWhereColumn('session_id', QueryCriteria::OPERATOR_EQUALS, 'sessionId')
            ->maxResults(1)
            ->withParameters(['sessionId' => $sessionId]);
        $result = $this->execute($qc);
        return $result[0] ?? null;
    }

    public function sessionIdExists(string $sessionId): bool
    {
        $qc = new QueryCriteria();
        $qc->select(SessionEntity::class)
            ->andWhereColumn('session_id', QueryCriteria::OPERATOR_EQUALS, 'sessionId')
            ->withParameters(['sessionId' => $sessionId]);
        return $this->countResults($qc) > 0;
    }

    /**
     * Marks the session as active so garbage collection does not expire it.
     * The creation time doubles as the last-activity timestamp, so this is a
     * targeted single-column UPDATE instead of a read-modify-write cycle.
     */
    public function touchBySessionId(string $sessionId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE session SET created = :created WHERE session_id = :session_id'
        );
        $statement->execute([
            'created' => (new DateTime())->format(DateTimeFormat::SQL),
            'session_id' => $sessionId,
        ]);

        return $statement->rowCount() > 0;
    }

    public function deleteOlderThan(int $seconds): int
    {
        $qc = new QueryCriteria();
        $qc->delete(SessionEntity::class)
            ->andWhereColumn('created', QueryCriteria::OPERATOR_LESS_THAN, 'created')
            ->withParameters(["created" => date(DateTimeFormat::SQL, time() - $seconds)]);
        $statement = $this->prepare($qc);
        $statement->execute();
        return $statement->rowCount();
    }

    public function deleteBySessionId(string $sessionId): void
    {
        $qc = new QueryCriteria();
        $qc->delete(SessionEntity::class)
            ->andWhereColumn('session_id', QueryCriteria::OPERATOR_EQUALS, 'sessionId')
            ->withParameters(["sessionId" => $sessionId]);
        $this->execute($qc);
    }

    /**
     * Inserts a genuinely new session row. Existing rows must be changed through
     * updateBySessionId(), so a stale write cannot resurrect a deleted session.
     */
    public function insert(string $sessionId, string $data, DateTime $created): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO session (session_id, created, data)
             VALUES (:session_id, :created, :data)'
        );
        $statement->execute([
            'session_id' => $sessionId,
            'created' => $created->format(DateTimeFormat::SQL),
            'data' => $data,
        ]);
    }

    /**
     * Updates a session only while its row still exists and reports whether it
     * did. A false return means a concurrent logout or rotation deleted the row;
     * callers must discard the write instead of inserting it again.
     */
    public function updateBySessionId(string $sessionId, string $data, DateTime $created): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE session SET data = :data, created = :created WHERE session_id = :session_id'
        );
        $statement->execute([
            'session_id' => $sessionId,
            'created' => $created->format(DateTimeFormat::SQL),
            'data' => $data,
        ]);

        return $statement->rowCount() > 0;
    }
}
