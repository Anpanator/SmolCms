<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Session;

use DateTime;
use RuntimeException;
use SessionIdInterface;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Service\Core\Session\SessionHandler;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;

class SessionHandlerTest extends FunctionalTestCase
{
    #[Autowire]
    private SessionHandler $sessionHandler;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

    /** @var string[] */
    private array $sessionIds = [];

    protected function tearDown(): void
    {
        foreach (array_unique($this->sessionIds) as $sessionId) {
            $this->sessionHandler->destroy($sessionId);
        }
        parent::tearDown();
    }

    public function testCreateSidReturnsAUniqueLowercaseHexIdentifier(): void
    {
        self::assertInstanceOf(SessionIdInterface::class, $this->sessionHandler);

        $first = $this->sessionHandler->create_sid();
        $second = $this->sessionHandler->create_sid();

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first);
        self::assertNotSame($first, $second);
    }

    public function testWriteAndRead_RoundTrip(): void
    {
        $sessionId = $this->trackSession('handler-round-trip');
        $data = 'user|s:4:"test";';

        self::assertTrue($this->sessionHandler->write($sessionId, $data));
        self::assertSame($data, $this->sessionHandler->read($sessionId));
    }

    public function testWrite_UpdatesExistingSession(): void
    {
        $sessionId = $this->trackSession('handler-update');

        $this->sessionHandler->write($sessionId, 'first');
        $existingSession = $this->sessionEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($existingSession);
        $existingId = $existingSession->getId();

        $this->sessionHandler->write($sessionId, 'second');
        $updatedSession = $this->sessionEntityService->findOneBySessionId($sessionId);

        self::assertNotNull($updatedSession);
        self::assertSame($existingId, $updatedSession->getId());
        self::assertSame('second', $updatedSession->getData());
    }

    public function testWrite_KeepsExactlyOneRowAcrossRepeatedWrites(): void
    {
        $sessionId = $this->trackSession('handler-repeated-writes');

        for ($index = 0; $index < 5; $index++) {
            self::assertTrue($this->sessionHandler->write($sessionId, 'value-' . $index));
        }

        $sessions = $this->sessionEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($sessions);
        self::assertSame('value-4', $sessions->getData());
        self::assertTrue($this->sessionEntityService->sessionIdExists($sessionId));
    }

    public function testWrite_RefreshesActivityTimestamp(): void
    {
        $sessionId = $this->trackSession('handler-write-touch');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sessionId,
            created: new DateTime('2000-01-01 00:00:00'),
            data: 'old-data',
        ));
        self::assertTrue($this->sessionHandler->validateId($sessionId));

        self::assertTrue($this->sessionHandler->write($sessionId, 'new-data'));

        $session = $this->sessionEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($session);
        self::assertSame('new-data', $session->getData());
        $created = $session->getCreated();
        self::assertNotNull($created);
        self::assertGreaterThan(time() - 5, $created->getTimestamp());
    }

    public function testUpdateTimestamp_RefreshesActivityTimestamp(): void
    {
        $sessionId = $this->trackSession('handler-update-timestamp');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sessionId,
            created: new DateTime('2000-01-01 00:00:00'),
            data: 'data',
        ));

        self::assertTrue($this->sessionHandler->updateTimestamp($sessionId, 'data'));

        $session = $this->sessionEntityService->findOneBySessionId($sessionId);
        self::assertNotNull($session);
        $created = $session->getCreated();
        self::assertNotNull($created);
        self::assertGreaterThan(time() - 5, $created->getTimestamp());
    }

    public function testUpdateTimestamp_DiscardsForMissingSession(): void
    {
        self::assertTrue(
            $this->sessionHandler->updateTimestamp('handler-missing-update', 'data'),
            'A missing activity row reports success so PHP does not warn at shutdown.',
        );
        self::assertNull($this->sessionEntityService->findOneBySessionId('handler-missing-update'));
    }

    public function testDestroy_DeletesSession(): void
    {
        $sessionId = $this->trackSession('handler-destroy');
        $this->sessionHandler->write($sessionId, 'data');

        self::assertTrue($this->sessionHandler->destroy($sessionId));
        self::assertSame('', $this->sessionHandler->read($sessionId));
    }

    public function testWrite_DoesNotRecreateASessionRemovedByGc(): void
    {
        $sessionId = $this->trackSession('handler-gc-then-write');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sessionId,
            created: new DateTime('2000-01-01 00:00:00'),
            data: 'old-data',
        ));
        self::assertTrue($this->sessionHandler->validateId($sessionId));

        self::assertSame(1, $this->sessionHandler->gc(86400));

        self::assertTrue(
            $this->sessionHandler->write($sessionId, 'stale-data'),
            'A discarded stale write reports success so PHP does not warn at shutdown.',
        );
        self::assertNull($this->sessionEntityService->findOneBySessionId($sessionId));
    }

    public function testWrite_DoesNotRecreateASessionDestroyedByTheSameHandler(): void
    {
        $sessionId = $this->trackSession('handler-destroy-then-write');
        $this->sessionHandler->write($sessionId, 'original-data');

        self::assertTrue($this->sessionHandler->destroy($sessionId));
        self::assertTrue(
            $this->sessionHandler->write($sessionId, 'stale-data'),
            'A discarded stale write reports success so PHP does not warn at shutdown.',
        );
        self::assertNull($this->sessionEntityService->findOneBySessionId($sessionId));
    }

    public function testUpdateTimestamp_DoesNotRecreateASessionDestroyedByTheSameHandler(): void
    {
        $sessionId = $this->trackSession('handler-destroy-then-touch');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $sessionId,
            created: new DateTime('2000-01-01 00:00:00'),
            data: 'old-data',
        ));
        self::assertTrue($this->sessionHandler->validateId($sessionId));

        self::assertTrue($this->sessionHandler->destroy($sessionId));
        self::assertTrue(
            $this->sessionHandler->updateTimestamp($sessionId, 'old-data'),
            'A discarded activity refresh reports success so PHP does not warn at shutdown.',
        );
        self::assertNull($this->sessionEntityService->findOneBySessionId($sessionId));
    }

    public function testValidateId_ReportsWhetherSessionExists(): void
    {
        $sessionId = $this->trackSession('handler-validate');
        $this->sessionHandler->write($sessionId, 'data');

        self::assertTrue($this->sessionHandler->validateId($sessionId));
        self::assertFalse($this->sessionHandler->validateId('handler-missing'));
    }

    public function testGc_DeletesExpiredSessions(): void
    {
        $expiredSessionId = $this->trackSession('handler-expired');
        $activeSessionId = $this->trackSession('handler-active');

        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $expiredSessionId,
            created: new DateTime('2000-01-01 00:00:00'),
            data: 'expired-data',
        ));
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $activeSessionId,
            created: new DateTime(),
            data: 'active-data',
        ));

        self::assertSame(1, $this->sessionHandler->gc(3600));
        self::assertSame('', $this->sessionHandler->read($expiredSessionId));
        self::assertSame('active-data', $this->sessionHandler->read($activeSessionId));
    }

    public function testGc_AllowsTheActivityRefreshIntervalAsIdleLifetimeTolerance(): void
    {
        $withinToleranceId = $this->trackSession('handler-gc-within-tolerance');
        $beyondToleranceId = $this->trackSession('handler-gc-beyond-tolerance');
        $withinTolerance = (new DateTime())->modify('-86500 seconds');
        $beyondTolerance = (new DateTime())->modify('-86900 seconds');
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $withinToleranceId,
            created: $withinTolerance,
            data: 'recent-enough',
        ));
        $this->sessionEntityService->saveAsNew(new SessionEntity(
            id: null,
            sessionId: $beyondToleranceId,
            created: $beyondTolerance,
            data: 'expired',
        ));

        self::assertSame(1, $this->sessionHandler->gc(86400));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId($withinToleranceId));
        self::assertNull($this->sessionEntityService->findOneBySessionId($beyondToleranceId));
    }

    public function testWrite_ThrowsForInvalidSessionData(): void
    {
        $sessionId = $this->trackSession('handler-invalid-data');

        try {
            $this->sessionHandler->write($sessionId, str_repeat('x', 2 ** 24));
            self::fail('Writing oversized session data should fail validation.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Invalid Session', $exception->getMessage());
        }

        self::assertNull($this->sessionEntityService->findOneBySessionId($sessionId));
    }

    private function trackSession(string $sessionId): string
    {
        $this->sessionIds[] = $sessionId;
        return $sessionId;
    }

}
