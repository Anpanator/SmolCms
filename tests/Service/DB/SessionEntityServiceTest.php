<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;

use function serialize;

class SessionEntityServiceTest extends FunctionalTestCase
{
    use UserFixtureTrait;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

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

    public function testInsert_AddsANewSessionRow(): void
    {
        $this->sessionEntityService->insert(
            'session-service-insert',
            'first',
            new DateTime('2026-11-01 10:00:00'),
        );

        $session = $this->sessionEntityService->findOneBySessionId('session-service-insert');
        self::assertNotNull($session);
        self::assertSame('first', $session->getData());
        self::assertSame('2026-11-01 10:00:00', $session->getCreated()?->format('Y-m-d H:i:s'));

        self::assertTrue($this->sessionEntityService->sessionIdExists('session-service-insert'));
    }

    public function testInsertForGenerationOnlyInsertsWhileGenerationMatches(): void
    {
        $user = $this->createUserFixture('generation-conditional', 'Generation Conditional', AccessLevel::NOVICE);
        $userId = $user->getId();
        self::assertNotNull($userId);
        $created = new DateTime('2026-11-01 10:00:00');

        self::assertTrue($this->sessionEntityService->insertForGeneration(
            'generation-current',
            'current',
            $created,
            $userId,
            0,
        ));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId('generation-current'));
        self::assertSame(1, $this->sessionEntityService->advanceLogoutGeneration($userId));

        self::assertFalse($this->sessionEntityService->insertForGeneration(
            'generation-stale',
            'stale',
            $created,
            $userId,
            0,
        ));
        self::assertNull($this->sessionEntityService->findOneBySessionId('generation-stale'));
        self::assertTrue($this->sessionEntityService->insertForGeneration(
            'generation-current-1',
            'current-1',
            $created,
            $userId,
            1,
        ));
    }

    public function testUpdateBySessionId_ReplacesTheExistingRowAndReportsAMissingOne(): void
    {
        $this->sessionEntityService->insert(
            'session-service-update',
            'first',
            new DateTime('2026-11-01 10:00:00'),
        );

        self::assertTrue($this->sessionEntityService->updateBySessionId(
            'session-service-update',
            'second',
            new DateTime('2026-11-02 10:00:00'),
        ));

        $session = $this->sessionEntityService->findOneBySessionId('session-service-update');
        self::assertNotNull($session);
        self::assertSame('second', $session->getData());
        self::assertSame('2026-11-02 10:00:00', $session->getCreated()?->format('Y-m-d H:i:s'));

        $this->sessionEntityService->deleteBySessionId('session-service-update');

        self::assertFalse(
            $this->sessionEntityService->updateBySessionId(
                'session-service-update',
                'stale',
                new DateTime('2026-11-03 10:00:00'),
            ),
            'A missing row must report failure so the handler can discard the stale write.',
        );
        self::assertNull($this->sessionEntityService->findOneBySessionId('session-service-update'));
    }

    public function testDeleteForUser_deletesOnlyMatchingNativeSessions(): void
    {
        $firstUserId = IdTestUtils::requireId(
            $this->createUserFixture('session-delete-first', 'First Session User')->getId(),
        );
        $secondUserId = IdTestUtils::requireId(
            $this->createUserFixture('session-delete-second', 'Second Session User')->getId(),
        );
        $this->saveNativeSession('session-service-user-a1', $firstUserId, 'First Session User');
        $this->saveNativeSession('session-service-user-a2', $firstUserId, 's:2:"id";i:999;');
        $this->saveNativeSession('session-service-user-b', $secondUserId, 'Second Session User');
        $malformed = new SessionEntity(
            id: null,
            sessionId: 'session-service-malformed',
            created: new DateTime('2024-01-01 00:00:00'),
            data: 'not a native session payload',
        );
        $this->sessionEntityService->saveAsNew($malformed);

        self::assertSame(2, $this->sessionEntityService->deleteForUser($firstUserId));
        self::assertNull($this->sessionEntityService->findOneBySessionId('session-service-user-a1'));
        self::assertNull($this->sessionEntityService->findOneBySessionId('session-service-user-a2'));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId('session-service-user-b'));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId('session-service-malformed'));
        self::assertSame(0, $this->sessionEntityService->deleteForUser($firstUserId));
        self::assertSame(0, $this->sessionEntityService->deleteForUser(0));

        self::assertSame(1, $this->sessionEntityService->deleteForUser($secondUserId));
        self::assertNull($this->sessionEntityService->findOneBySessionId('session-service-user-b'));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId('session-service-malformed'));
    }

    private function saveNativeSession(string $sessionId, int $userId, string $displayName): void
    {
        $data = 'absoluteExpiresAt|i:1800329643;user|'
            . serialize(new SessionUserData($userId, $displayName))
            . 'quickTagsEnabled|b:0;';
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sessionId,
            created: new DateTime('2026-01-01 00:00:00'),
            data: $data,
        ));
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
