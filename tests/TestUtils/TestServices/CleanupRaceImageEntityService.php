<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use PDO;
use SmolCms\Data\Constant\ImageFileVariant;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\Tag\TagAssociationService;

/**
 * ImageEntityService with hooks at each point whose transaction ownership the
 * concurrency tests need to prove: reference checks, row saves, and the end of
 * a transaction body just before commit.
 */
readonly class CleanupRaceImageEntityService extends ImageEntityService
{
    public function __construct(
        PDO                      $pdo,
        CaseConverter            $caseConverter,
        QueryBuilder             $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        TagAssociationService    $tagAssociationService,
        private CleanupRaceHook  $hook,
    )
    {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor, $tagAssociationService);
    }

    public function findByOriginalChecksum(string $checksum, string $extension): array
    {
        $result = parent::findByOriginalChecksum($checksum, $extension);
        if ($this->pdo->inTransaction()) {
            $this->hook->afterOriginalReferenceCheck();
        }
        return $result;
    }

    public function hasOtherImageReference(ImageEntity $image, ImageFileVariant $variant): bool
    {
        $result = parent::hasOtherImageReference($image, $variant);
        $this->hook->afterReferenceCheck();
        return $result;
    }

    public function hasThumbFilenameReference(string $thumbFilename): bool
    {
        $result = parent::hasThumbFilenameReference($thumbFilename);
        $this->hook->afterVariantReferenceCheck();
        return $result;
    }

    public function hasSampleFilenameReference(string $sampleFilename): bool
    {
        $result = parent::hasSampleFilenameReference($sampleFilename);
        $this->hook->afterVariantReferenceCheck();
        return $result;
    }

    public function hasDownloadFilenameReference(string $downloadFilename): bool
    {
        $result = parent::hasDownloadFilenameReference($downloadFilename);
        $this->hook->afterVariantReferenceCheck();
        return $result;
    }

    public function saveOrUpdate(object $entity): void
    {
        parent::saveOrUpdate($entity);
        $this->hook->afterImageSaved();
    }

    public function deleteById(int $id): void
    {
        $this->hook->beforeImageDelete($id);
        parent::deleteById($id);
    }

    public function runInTransaction(callable $operation): mixed
    {
        $this->hook->beforeTransaction();
        return parent::runInTransaction(function () use ($operation): mixed {
            $result = $operation();
            $this->hook->afterTransactionBody();
            return $result;
        });
    }
}
