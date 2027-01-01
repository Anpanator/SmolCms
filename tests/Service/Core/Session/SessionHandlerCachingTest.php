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

    public function testUnchangedWriteDoesNotUpdateOrTouchARecentSession(): void
    {
        $session = $this->createSession('unchanged-session', 'data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('unchanged-session')
            ->willReturn($session);
        $this->sessionEntityService->expects(self::never())->method('updateBySessionId');
        $this->sessionEntityService->expects(self::never())->method('insert');
        $this->sessionEntityService->expects(self::never())->method('touchBySessionId')->seal();
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('unchanged-session'));
        self::assertTrue($this->sessionHandler->write('unchanged-session', 'data'));
    }

    public function testChangedWriteUpdatesTheExistingRowWhileItStillExists(): void
    {
        $session = $this->createSession('changed-session', 'old-data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('changed-session')
            ->willReturn($session);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('updateBySessionId')
            ->with(
                'changed-session',
                'new-data',
                self::isInstanceOf(DateTime::class),
            )
            ->willReturn(true);
        $this->sessionEntityService->expects(self::never())->method('insert');
        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturn(new ValidationResult(true));

        self::assertTrue($this->sessionHandler->validateId('changed-session'));
        self::assertTrue($this->sessionHandler->write('changed-session', 'new-data'));
    }

    public function testChangedWriteAfterDeleteIsDiscardedAndClearsTheCache(): void
    {
        $session = $this->createSession('deleted-session', 'old-data', new DateTime());
        $this->sessionEntityService
            ->expects(self::exactly(2))
            ->method('findOneBySessionId')
            ->with('deleted-session')
            ->willReturnOnConsecutiveCalls($session, null);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('updateBySessionId')
            ->with(
                'deleted-session',
                'new-data',
                self::isInstanceOf(DateTime::class),
            )
            ->willReturn(false);
        $this->sessionEntityService->expects(self::never())->method('insert');
        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturn(new ValidationResult(true));

        self::assertTrue($this->sessionHandler->validateId('deleted-session'));
        self::assertTrue(
            $this->sessionHandler->write('deleted-session', 'new-data'),
            'A deliberate discard reports success so PHP does not warn at shutdown.',
        );
        self::assertSame('', $this->sessionHandler->read('deleted-session'));
    }

    public function testWriteAfterDestroyDoesNotInsertTheDeletedSession(): void
    {
        $session = $this->createSession('destroyed-write-session', 'old-data', new DateTime());
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('destroyed-write-session')
            ->willReturn($session);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('deleteBySessionId')
            ->with('destroyed-write-session');
        $this->sessionEntityService->expects(self::never())->method('insert');
        $this->sessionEntityService->expects(self::never())->method('updateBySessionId');
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('destroyed-write-session'));
        self::assertTrue($this->sessionHandler->destroy('destroyed-write-session'));
        self::assertTrue($this->sessionHandler->write('destroyed-write-session', 'new-data'));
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

    public function testWriteForANewSessionInserts(): void
    {
        $this->sessionEntityService->expects(self::never())->method('updateBySessionId');
        $this->sessionEntityService
            ->expects(self::once())
            ->method('insert')
            ->with(
                'new-session',
                'data',
                self::isInstanceOf(DateTime::class),
            )
            ->seal();
        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturn(new ValidationResult(true))
            ->seal();

        self::assertTrue($this->sessionHandler->write('new-session', 'data'));
    }

    public function testUpdateTimestampForAMissingSessionIsADiscard(): void
    {
        $this->sessionEntityService
            ->expects(self::once())
            ->method('touchBySessionId')
            ->with('missing-touch-session')
            ->willReturn(false)
            ->seal();
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue(
            $this->sessionHandler->updateTimestamp('missing-touch-session', 'data'),
            'A missing activity row reports success so PHP does not warn at shutdown.',
        );
    }

    public function testUpdateTimestampDiscardsWhenTheCachedRowWasDeleted(): void
    {
        $session = $this->createSession('deleted-touch-session', 'data', new DateTime('2000-01-01 00:00:00'));
        $this->sessionEntityService
            ->expects(self::exactly(2))
            ->method('findOneBySessionId')
            ->with('deleted-touch-session')
            ->willReturnOnConsecutiveCalls($session, null);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('touchBySessionId')
            ->with('deleted-touch-session')
            ->willReturn(false)
            ->seal();
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('deleted-touch-session'));
        self::assertTrue($this->sessionHandler->updateTimestamp('deleted-touch-session', 'data'));
        self::assertSame('', $this->sessionHandler->read('deleted-touch-session'));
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

    public function testGcMarksTheCachedDeletedRowSoALaterWriteIsDiscarded(): void
    {
        $session = $this->createSession('gc-then-write-session', 'data', new DateTime('2000-01-01 00:00:00'));
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('gc-then-write-session')
            ->willReturn($session);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('deleteOlderThan')
            ->willReturn(1);
        $this->sessionEntityService->expects(self::never())->method('insert');
        $this->sessionEntityService->expects(self::never())->method('updateBySessionId');
        $this->validator->expects(self::never())->method('validate');

        self::assertTrue($this->sessionHandler->validateId('gc-then-write-session'));
        self::assertSame(1, $this->sessionHandler->gc(86400));
        self::assertTrue($this->sessionHandler->write('gc-then-write-session', 'changed-data'));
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

    public function testWebAuthnWriteReloadsThePersistedRowIdForANewSession(): void
    {
        $persisted = $this->createSession('webauthn-new-session', 'new-data', new DateTime(), 42);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('insert')
            ->with(
                'webauthn-new-session',
                'new-data',
                self::isInstanceOf(DateTime::class),
            );
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('webauthn-new-session')
            ->willReturn($persisted);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('updateBySessionIdAndData')
            ->with(
                'webauthn-new-session',
                'updated-data',
                self::isInstanceOf(DateTime::class),
                'new-data',
                42,
            )
            ->willReturn(true);
        $this->validator
            ->expects(self::exactly(2))
            ->method('validate')
            ->willReturn(new ValidationResult(true));

        self::assertTrue($this->sessionHandler->writeWebAuthnState('webauthn-new-session', 'new-data'));
        self::assertTrue($this->sessionHandler->writeWebAuthnState('webauthn-new-session', 'updated-data'));
    }

    public function testWebAuthnWriteReloadsACachedRowIdBeforeCompareAndSwap(): void
    {
        $cached = $this->createSession(
            'webauthn-cached-session',
            'old-data',
            new DateTime(),
            null,
        );
        $persisted = $this->createSession(
            'webauthn-cached-session',
            'old-data',
            new DateTime(),
            77,
        );
        $this->sessionEntityService
            ->expects(self::exactly(2))
            ->method('findOneBySessionId')
            ->with('webauthn-cached-session')
            ->willReturnOnConsecutiveCalls($cached, $persisted);
        $this->sessionEntityService
            ->expects(self::once())
            ->method('updateBySessionIdAndData')
            ->with(
                'webauthn-cached-session',
                'new-data',
                self::isInstanceOf(DateTime::class),
                'old-data',
                77,
            )
            ->willReturn(true);
        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturn(new ValidationResult(true));

        self::assertTrue($this->sessionHandler->validateId('webauthn-cached-session'));
        self::assertTrue($this->sessionHandler->writeWebAuthnState('webauthn-cached-session', 'new-data'));
    }

    public function testWebAuthnWriteDiscardsWhenThePersistedRowIsMissingAfterInsert(): void
    {
        $this->sessionEntityService
            ->expects(self::once())
            ->method('insert')
            ->with(
                'webauthn-missing-session',
                'new-data',
                self::isInstanceOf(DateTime::class),
            );
        $this->sessionEntityService
            ->expects(self::once())
            ->method('findOneBySessionId')
            ->with('webauthn-missing-session')
            ->willReturn(null);
        $this->sessionEntityService
            ->expects(self::never())
            ->method('updateBySessionId')
            ->seal();
        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturn(new ValidationResult(true));

        self::assertTrue(
            $this->sessionHandler->writeWebAuthnState('webauthn-missing-session', 'new-data'),
            'A discarded WebAuthn write reports success so PHP does not warn at shutdown.',
        );
        self::assertTrue(
            $this->sessionHandler->writeWebAuthnState('webauthn-missing-session', 'later-data'),
            'A missing persisted row must keep later WebAuthn writes out of the insert path.',
        );
    }

    private function createSession(
        string $sessionId,
        string $data,
        DateTime $created,
        ?int $id = 1,
    ): SessionEntity {
        return new SessionEntity(
            id: $id,
            sessionId: $sessionId,
            created: $created,
            data: $data,
        );
    }
}
