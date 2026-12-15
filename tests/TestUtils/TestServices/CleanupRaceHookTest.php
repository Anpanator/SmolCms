<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use Closure;
use RuntimeException;
use SmolCms\TestUtils\SimpleTestCase;

class CleanupRaceHookTest extends SimpleTestCase
{
    public function testAllOneShotCallbacksAreClearedBeforeInvoking(): void
    {
        $hook = new CleanupRaceHook();

        $this->assertOneShot(
            $hook->setAfterDeleteCommit(...),
            $hook->afterDeleteCommit(...),
            'afterDeleteCommit',
        );
        $this->assertOneShot(
            $hook->setBeforeDeleteOriginal(...),
            $hook->beforeDeleteOriginal(...),
            'beforeDeleteOriginal',
        );
        $this->assertOneShot(
            $hook->setAfterReferenceCheck(...),
            $hook->afterReferenceCheck(...),
            'afterReferenceCheck',
        );
        $this->assertOneShot(
            $hook->setAfterVariantReferenceCheck(...),
            $hook->afterVariantReferenceCheck(...),
            'afterVariantReferenceCheck',
        );
        $this->assertOneShot(
            $hook->setAfterOriginalReferenceCheck(...),
            $hook->afterOriginalReferenceCheck(...),
            'afterOriginalReferenceCheck',
        );
        $this->assertOneShot(
            $hook->setAfterOriginalStored(...),
            $hook->afterOriginalStored(...),
            'afterOriginalStored',
        );
        $this->assertOneShot(
            $hook->setAfterTemporaryVariantStored(...),
            static fn(): mixed => $hook->afterTemporaryVariantStored('relative/path.webp'),
            'afterTemporaryVariantStored',
        );
        $this->assertOneShot(
            $hook->setAfterVariantStored(...),
            static fn(): mixed => $hook->afterVariantStored('relative/path.webp'),
            'afterVariantStored',
        );
        $this->assertOneShot(
            $hook->setAfterImageSaved(...),
            $hook->afterImageSaved(...),
            'afterImageSaved',
        );
        $this->assertOneShot(
            $hook->setAfterTransactionBody(...),
            $hook->afterTransactionBody(...),
            'afterTransactionBody',
        );
        $this->assertOneShot(
            $hook->setBeforeImageDelete(...),
            static fn(): mixed => $hook->beforeImageDelete(7),
            'beforeImageDelete',
        );
        $this->assertOneShot(
            $hook->setBeforeDeleteFile(...),
            static fn(): mixed => $hook->beforeDeleteFile('/tmp/file'),
            'beforeDeleteFile',
        );
    }

    public function testPersistentCallbacksStayArmed(): void
    {
        $hook = new CleanupRaceHook();
        $moveCalls = 0;
        $transactionCalls = 0;
        $hook->setBeforeVariantMove(function () use (&$moveCalls): void {
            $moveCalls++;
        });
        $hook->setBeforeTransaction(function () use (&$transactionCalls): void {
            $transactionCalls++;
        });

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $hook->beforeVariantMove('relative/path.webp');
            $hook->beforeTransaction();
        }

        self::assertSame(2, $moveCalls);
        self::assertSame(2, $transactionCalls);
    }

    private function assertOneShot(Closure $setter, Closure $invoker, string $label): void
    {
        $calls = 0;
        $setter(function () use (&$calls, $label): never {
            $calls++;
            throw new RuntimeException($label . ' callback failure');
        });

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $invoker();
            } catch (RuntimeException) {
                // Expected: the callback must not stay armed after throwing.
            }
        }

        self::assertSame(1, $calls, $label . ' must be cleared before it is invoked.');
    }
}
