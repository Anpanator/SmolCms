<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use PDO;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\Tag\TagAssociationService;

/**
 * ImageEntityService double that can report checksums as already stored on a
 * chosen findExistingChecksums() call without inserting a row. This simulates
 * a concurrent upload committing between the batch preflight lookup and the
 * write-lock recheck.
 */
readonly class DuplicateOnRecheckImageEntityService extends ImageEntityService
{
    public function __construct(
        PDO                      $pdo,
        CaseConverter            $caseConverter,
        QueryBuilder             $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        TagAssociationService    $tagAssociationService,
        private DuplicateOnRecheckHook $hook,
    ) {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor, $tagAssociationService);
    }

    public function findExistingChecksums(array $checksums): array
    {
        if ($this->hook->shouldReportDuplicate()) {
            return $checksums;
        }
        return parent::findExistingChecksums($checksums);
    }
}
