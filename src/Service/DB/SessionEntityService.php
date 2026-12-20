<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use DateTime;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Data\Persistence\UserLogoutEntity;

use function preg_match;
use function preg_quote;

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

    /** Returns the current logout generation for a user, or null for a missing user. */
    public function getLogoutGeneration(int $userId): ?int
    {
        $qc = new QueryCriteria();
        $qc->select(UserLogoutEntity::class)
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
            ->withParameters(['id' => $userId])
            ->maxResults(1);
        $result = $this->execute($qc);
        $user = $result[0] ?? null;

        return $user instanceof UserLogoutEntity ? $user->getLogoutGeneration() : null;
    }

    /**
     * Advances a user's logout generation in the current write transaction.
     * The expected-generation predicate makes a lost concurrent update visible
     * instead of allowing two logout paths to overwrite one another.
     */
    public function advanceLogoutGeneration(int $userId): ?int
    {
        return $this->withinTransaction(function () use ($userId): ?int {
            $currentGeneration = $this->getLogoutGeneration($userId);
            if ($currentGeneration === null) {
                return null;
            }
            $newGeneration = $currentGeneration + 1;
            $qc = new QueryCriteria();
            $qc->update(UserLogoutEntity::class)
                ->updateFields(['logout_generation'])
                ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'id')
                ->andWhereColumn('logout_generation', QueryCriteria::OPERATOR_EQUALS, 'expected_generation')
                ->withParameters([
                    'id' => $userId,
                    'expected_generation' => $currentGeneration,
                    'logout_generation' => $newGeneration,
                ]);
            $statement = $this->prepare($qc);
            $statement->execute();

            return $statement->rowCount() > 0 ? $newGeneration : null;
        });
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

    /** Deletes every native PHP session containing the given user identity. */
    public function deleteForUser(int $userId): int
    {
        if ($userId < 1) {
            return 0;
        }

        return $this->withinTransaction(function () use ($userId): int {
            $criteria = new QueryCriteria();
            $criteria->select(SessionEntity::class);
            $deleted = 0;
            foreach ($this->execute($criteria) ?? [] as $session) {
                if (self::sessionUserId($session->getData()) !== $userId) {
                    continue;
                }
                $this->deleteBySessionId($session->getSessionId());
                $deleted++;
            }
            return $deleted;
        });
    }

    private static function sessionUserId(string $data): ?int
    {
        $class = preg_quote(SessionUserData::class, '/');
        // SessionUserData declares id first; never evaluate the stored payload.
        $pattern = '/(?:^|;)user\|O:\d+:"' . $class . '":\d+:\{s:2:"id";i:(\d+);/';
        if (preg_match($pattern, $data, $matches) !== 1) {
            return null;
        }
        return (int)$matches[1];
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
     * Inserts an authenticated session only while the user's logout generation
     * still matches. The generation predicate and INSERT are one SQLite
     * statement, so a concurrent logout cannot slip between a separate check
     * and the insert. Returns false when the generation is stale or the user is
     * missing.
     */
    public function insertForGeneration(
        string $sessionId,
        string $data,
        DateTime $created,
        int $userId,
        int $expectedGeneration,
    ): bool {
        $qc = new QueryCriteria();
        $qc->insertSelect(
            SessionEntity::class,
            ['session_id', 'created', 'data'],
            UserLogoutEntity::class,
        )
            ->andWhereColumn('id', QueryCriteria::OPERATOR_EQUALS, 'expected_user_id')
            ->andWhereColumn('logout_generation', QueryCriteria::OPERATOR_EQUALS, 'expected_generation')
            ->withParameters([
                'session_id' => $sessionId,
                'created' => $created->format(DateTimeFormat::SQL),
                'data' => $data,
                'expected_user_id' => $userId,
                'expected_generation' => $expectedGeneration,
            ]);
        $statement = $this->prepare($qc);
        $statement->execute();

        return $statement->rowCount() > 0;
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
