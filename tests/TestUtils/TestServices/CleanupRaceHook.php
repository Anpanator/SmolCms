<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use Closure;

/**
 * Test-only synchronization points for the image cleanup concurrency tests.
 * Callbacks are consumed once so later service calls do not re-trigger them;
 * beforeVariantMove is persistent and can decide per relative path.
 */
final class CleanupRaceHook
{
    private ?Closure $afterDeleteCommit = null;
    private ?Closure $beforeDeleteOriginal = null;
    private ?Closure $afterReferenceCheck = null;
    private ?Closure $afterVariantReferenceCheck = null;
    private ?Closure $afterOriginalReferenceCheck = null;
    private ?Closure $afterOriginalStored = null;
    private ?Closure $afterTemporaryVariantStored = null;
    private ?Closure $afterVariantStored = null;
    private ?Closure $beforeVariantMove = null;
    private ?Closure $afterImageSaved = null;
    private ?Closure $afterTransactionBody = null;
    private ?Closure $beforeImageDelete = null;
    private ?Closure $beforeTransaction = null;
    private ?Closure $beforeDeleteFile = null;

    public function setAfterDeleteCommit(?Closure $callback): void
    {
        $this->afterDeleteCommit = $callback;
    }

    public function setBeforeDeleteOriginal(?Closure $callback): void
    {
        $this->beforeDeleteOriginal = $callback;
    }

    public function setAfterReferenceCheck(?Closure $callback): void
    {
        $this->afterReferenceCheck = $callback;
    }

    public function setAfterVariantReferenceCheck(?Closure $callback): void
    {
        $this->afterVariantReferenceCheck = $callback;
    }

    public function setAfterOriginalReferenceCheck(?Closure $callback): void
    {
        $this->afterOriginalReferenceCheck = $callback;
    }

    public function setAfterOriginalStored(?Closure $callback): void
    {
        $this->afterOriginalStored = $callback;
    }

    public function setAfterTemporaryVariantStored(?Closure $callback): void
    {
        $this->afterTemporaryVariantStored = $callback;
    }

    public function setAfterVariantStored(?Closure $callback): void
    {
        $this->afterVariantStored = $callback;
    }

    public function setBeforeVariantMove(?Closure $callback): void
    {
        $this->beforeVariantMove = $callback;
    }

    public function setAfterImageSaved(?Closure $callback): void
    {
        $this->afterImageSaved = $callback;
    }

    public function setAfterTransactionBody(?Closure $callback): void
    {
        $this->afterTransactionBody = $callback;
    }

    public function setBeforeImageDelete(?Closure $callback): void
    {
        $this->beforeImageDelete = $callback;
    }

    public function setBeforeTransaction(?Closure $callback): void
    {
        $this->beforeTransaction = $callback;
    }

    public function setBeforeDeleteFile(?Closure $callback): void
    {
        $this->beforeDeleteFile = $callback;
    }

    public function afterDeleteCommit(): void
    {
        $callback = $this->afterDeleteCommit;
        $this->afterDeleteCommit = null;
        $callback?->__invoke();
    }

    public function beforeDeleteOriginal(): void
    {
        $callback = $this->beforeDeleteOriginal;
        $this->beforeDeleteOriginal = null;
        $callback?->__invoke();
    }

    public function afterReferenceCheck(): void
    {
        $callback = $this->afterReferenceCheck;
        $this->afterReferenceCheck = null;
        $callback?->__invoke();
    }

    public function afterVariantReferenceCheck(): void
    {
        $callback = $this->afterVariantReferenceCheck;
        $this->afterVariantReferenceCheck = null;
        $callback?->__invoke();
    }

    public function afterOriginalReferenceCheck(): void
    {
        $callback = $this->afterOriginalReferenceCheck;
        $this->afterOriginalReferenceCheck = null;
        $callback?->__invoke();
    }

    public function afterOriginalStored(): void
    {
        $callback = $this->afterOriginalStored;
        $this->afterOriginalStored = null;
        $callback?->__invoke();
    }

    public function afterTemporaryVariantStored(string $relativePath): void
    {
        $callback = $this->afterTemporaryVariantStored;
        $this->afterTemporaryVariantStored = null;
        $callback?->__invoke($relativePath);
    }

    public function afterVariantStored(string $relativePath): void
    {
        $callback = $this->afterVariantStored;
        $this->afterVariantStored = null;
        $callback?->__invoke($relativePath);
    }

    public function beforeVariantMove(string $relativePath): void
    {
        $callback = $this->beforeVariantMove;
        $callback?->__invoke($relativePath);
    }

    public function afterImageSaved(): void
    {
        $callback = $this->afterImageSaved;
        $this->afterImageSaved = null;
        $callback?->__invoke();
    }

    public function afterTransactionBody(): void
    {
        $callback = $this->afterTransactionBody;
        $this->afterTransactionBody = null;
        $callback?->__invoke();
    }

    public function beforeImageDelete(int $imageId): void
    {
        $callback = $this->beforeImageDelete;
        $this->beforeImageDelete = null;
        $callback?->__invoke($imageId);
    }

    public function beforeTransaction(): void
    {
        $callback = $this->beforeTransaction;
        $callback?->__invoke();
    }

    public function beforeDeleteFile(string $path): void
    {
        $callback = $this->beforeDeleteFile;
        $this->beforeDeleteFile = null;
        $callback?->__invoke($path);
    }

    public function reset(): void
    {
        $this->afterDeleteCommit = null;
        $this->beforeDeleteOriginal = null;
        $this->afterReferenceCheck = null;
        $this->afterVariantReferenceCheck = null;
        $this->afterOriginalReferenceCheck = null;
        $this->afterOriginalStored = null;
        $this->afterTemporaryVariantStored = null;
        $this->afterVariantStored = null;
        $this->beforeVariantMove = null;
        $this->afterImageSaved = null;
        $this->afterTransactionBody = null;
        $this->beforeImageDelete = null;
        $this->beforeTransaction = null;
        $this->beforeDeleteFile = null;
    }
}
