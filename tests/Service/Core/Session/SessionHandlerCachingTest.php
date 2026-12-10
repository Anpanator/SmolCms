<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Session;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Persistence\SessionEntity;
use SmolCms\Data\ValidationResult;
use SmolCms\Service\Core\Session\SessionHandler;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class SessionHandlerCachingTest extends SimpleTestCase
{
    #[Mock(SessionEntityService::class)]
    private SessionEntityService|MockObject $sessionEntityService;

    #[Mock(Validator::class)]
    private Validator|MockObject $validator;

    private SessionHandler $sessionHandler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionHandler = new SessionHandler($this->sessionEntityService, $this->validator);
    }

    public function testValidateIdAndReadShareOneLookup(): void
    {
        $session = $this->createSession('cached-session', 'data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('cached-session')
            ->willReturn($session)
            ->seal();
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('cached-session'));
        self::assertSame('data', $this->sessionHandler->read('cached-session'));
    }

    public function testUnchangedWriteDoesNotUpsertOrTouchARecentSession(): void
    {
        $session = $this->createSession('unchanged-session', 'data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('unchanged-session')
            ->willReturn($session);
        $this->sessionEntityService->expects(self::never())->method('upsert');
        $this->sessionEntityService->expects(self::never())->method('touchBySessionId')->seal();
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('unchanged-session'));
        self::assertTrue($this->sessionHandler->write('unchanged-session', 'data'));
    }

    public function testChangedWriteStillUpserts(): void
    {
        $session = $this->createSession('changed-session', 'old-data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('changed-session')
            ->willReturn($session);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('upsert')
            ->with(
                'changed-session',
                'new-data',
                self::isInstanceOf(DateTime::class),
            )
            ->seal();
        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturn(new ValidationResult(true))
            ->seal();

        self::assertTrue($this->sessionHandler->validateId('changed-session'));
        self::assertTrue($this->sessionHandler->write('changed-session', 'new-data'));
    }

    public function testUpdateTimestampSkipsARecentSession(): void
    {
        $session = $this->createSession('recent-session', 'data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('recent-session')
            ->willReturn($session);
        $this->sessionEntityService->expects(self::never())->method('touchBySessionId')->seal();
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('recent-session'));
        self::assertTrue($this->sessionHandler->updateTimestamp('recent-session', 'data'));
    }

    public function testUpdateTimestampUsesOneTargetedUpdateForAStaleSession(): void
    {
        $session = $this->createSession('stale-session', 'data', new DateTime('2000-01-01 00:00:00'));
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('stale-session')
            ->willReturn($session);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('touchBySessionId')
            ->with('stale-session')
            ->willReturn(true)
            ->seal();
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('stale-session'));
        $before = time();
        self::assertTrue($this->sessionHandler->updateTimestamp('stale-session', 'data'));
        self::assertGreaterThanOrEqual($before, $session->getCreated()?->getTimestamp() ?? 0);
    }

    public function testCloseForgetsTheCachedSession(): void
    {
        $session = $this->createSession('closed-session', 'data', new DateTime());
        $this->sessionEntityService
            ->expects(self::exactly(2))
            ->method('findOneBySessionId')
            ->with('closed-session')
            ->willReturn($session)
            ->seal();

        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('closed-session'));
        self::assertTrue($this->sessionHandler->close());
        self::assertTrue($this->sessionHandler->validateId('closed-session'));
    }

    public function testDestroyInvalidatesTheCachedRow(): void
    {
        $session = $this->createSession('destroyed-session', 'data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('destroyed-session')
            ->willReturn($session);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('deleteBySessionId')
            ->with('destroyed-session')
            ->seal();

        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('destroyed-session'));
        self::assertTrue($this->sessionHandler->destroy('destroyed-session'));
        self::assertSame('', $this->sessionHandler->read('destroyed-session'));
    }

    public function testGcKeepsAnActiveCachedSessionWhenOnlyUnrelatedRowsWereDeleted(): void
    {
        $session = $this->createSession('active-gc-session', 'data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('active-gc-session')
            ->willReturn($session);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('deleteOlderThan')
            ->willReturn(1)
            ->seal();

        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('active-gc-session'));
        self::assertSame(1, $this->sessionHandler->gc(86400));
        self::assertSame('data', $this->sessionHandler->read('active-gc-session'));
    }

    public function testGcForgetsACachedRowThatTheCutoffCouldDelete(): void
    {
        $session = $this->createSession('expired-gc-session', 'data', new DateTime('2000-01-01 00:00:00'));
        $this->sessionEntityService
            ->expects(self::exactly(2))
            ->method('findOneBySessionId')
            ->with('expired-gc-session')
            ->willReturnOnConsecutiveCalls($session, null);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('deleteOlderThan')
            ->willReturn(1)
            ->seal();

        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('expired-gc-session'));
        self::assertSame(1, $this->sessionHandler->gc(86400));
        self::assertSame('', $this->sessionHandler->read('expired-gc-session'));
    }

    private function createSession(string $sessionId, string $data, DateTime $created): SessionEntity
    {
        return new SessionEntity(
            id: 1,
            sessionId: $sessionId,
            created: $created,
            data: $data,
        );
    }
}
