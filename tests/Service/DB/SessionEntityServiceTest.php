<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use PDO;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class SessionEntityServiceTest extends FunctionalTestCase
{
    #[Autowire]
    private SessionEntityService $sessionEntityService;

    #[Autowire]
    private PDO $pdo;

    public function testFindOneBySessionIdAndExists_returnsSavedSession(): void
    {
        $session = new SessionEntity(
            id: null,
            sessionId: 'session-service-found',
            created: new DateTime('2024-02-03 04:05:06'),
            data: 'session data',
        );

        $this->sessionEntityService->saveAsNew($session);

        $result = $this->sessionEntityService->findOneBySessionId('session-service-found');

        self::assertNotNull($result);
        self::assertSame($session->getId(), $result->getId());
        self::assertSame('session data', $result->getData());
        self::assertSame('2024-02-03 04:05:06', $result->getCreated()?->format('Y-m-d H:i:s'));
        self::assertTrue($this->sessionEntityService->sessionIdExists('session-service-found'));
    }

    public function testFindOneBySessionIdAndExists_returnsNotFoundForMissingSession(): void
    {
        self::assertNull($this->sessionEntityService->findOneBySessionId('session-service-missing'));
        self::assertFalse($this->sessionEntityService->sessionIdExists('session-service-missing'));
    }

    public function testDeleteBySessionId_deletesOnlyMatchingSession(): void
    {
        $deletedSession = new SessionEntity(
            id: null,
            sessionId: 'session-service-delete',
            created: new DateTime('2024-01-01 00:00:00'),
            data: 'to delete',
        );
        $retainedSession = new SessionEntity(
            id: null,
            sessionId: 'session-service-retain',
            created: new DateTime('2024-01-01 00:00:00'),
            data: 'to retain',
        );
        $this->sessionEntityService->saveAsNew($deletedSession);
        $this->sessionEntityService->saveAsNew($retainedSession);

        $this->sessionEntityService->deleteBySessionId('session-service-delete');

        self::assertNull($this->sessionEntityService->findOneBySessionId('session-service-delete'));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId('session-service-retain'));
    }

    public function testTouchBySessionId_refreshesActivityAndReportsMissingSessions(): void
    {
        $session = new SessionEntity(
            id: null,
            sessionId: 'session-service-touch',
            created: new DateTime('2000-01-01 00:00:00'),
            data: 'data',
        );
        $this->sessionEntityService->saveAsNew($session);

        self::assertTrue($this->sessionEntityService->touchBySessionId('session-service-touch'));
        self::assertFalse($this->sessionEntityService->touchBySessionId('session-service-missing-touch'));

        $touchedSession = $this->sessionEntityService->findOneBySessionId('session-service-touch');
        self::assertNotNull($touchedSession);
        $created = $touchedSession->getCreated();
        self::assertNotNull($created);
        self::assertGreaterThan(time() - 5, $created->getTimestamp());
    }

    public function testUpsert_InsertsAndReplacesTheSameRow(): void
    {
        $this->sessionEntityService->upsert(
            'session-service-upsert',
            'first',
            new DateTime('2026-11-01 10:00:00'),
        );
        $this->sessionEntityService->upsert(
            'session-service-upsert',
            'second',
            new DateTime('2026-11-02 10:00:00'),
        );

        $session = $this->sessionEntityService->findOneBySessionId('session-service-upsert');
        self::assertNotNull($session);
        self::assertSame('second', $session->getData());
        self::assertSame('2026-11-02 10:00:00', $session->getCreated()?->format('Y-m-d H:i:s'));

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM session WHERE session_id = :session_id');
        $statement->execute(['session_id' => 'session-service-upsert']);
        self::assertSame(1, (int)$statement->fetchColumn());
    }

    public function testDeleteOlderThan_deletesExpiredSessionsOnly(): void
    {
        $expiredSession = new SessionEntity(
            id: null,
            sessionId: 'session-service-expired',
            created: new DateTime('2000-01-01 00:00:00'),
            data: 'expired',
        );
        $currentSession = new SessionEntity(
            id: null,
            sessionId: 'session-service-current',
            created: new DateTime(),
            data: 'current',
        );
        $this->sessionEntityService->saveAsNew($expiredSession);
        $this->sessionEntityService->saveAsNew($currentSession);

        self::assertGreaterThanOrEqual(1, $this->sessionEntityService->deleteOlderThan(3600));

        self::assertNull($this->sessionEntityService->findOneBySessionId('session-service-expired'));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId('session-service-current'));
    }
}
