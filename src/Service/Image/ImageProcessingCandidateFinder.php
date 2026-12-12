<?php

declare(strict_types=1);

namespace SmolCms\Service\Image;

use SmolCms\Data\Image\ImageProcessingCandidate;
use SmolCms\Data\Image\ImageType;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Service\DB\ImageEntityService;

/**
 * Selects the next bounded set of originals for the worker. Grouping by checksum
 * keeps the number of follow-up queries bounded by the batch, even when a backlog
 * contains the same original many times.
 */
readonly class ImageProcessingCandidateFinder
{
    public function __construct(
        private ImageEntityService $imageEntityService,
    ) {
    }

    /**
     * @return list<ImageProcessingCandidate>
     */
    public function findOriginalCandidates(int $batchSize): array
    {
        $processableEntities = $this->imageEntityService->findProcessableImages($batchSize);
        if ($processableEntities === []) {
            return [];
        }

        $groups = [];
        foreach ($processableEntities as $entity) {
            $key = $entity->getChecksum() . '.' . $entity->getOriginalExtension();
            $groups[$key] = [
                'checksum' => $entity->getChecksum(),
                'extension' => $entity->getOriginalExtension(),
            ];
        }

        $candidates = [];
        foreach ($groups as $group) {
            if (ImageType::tryFrom($group['extension']) === null) {
                continue;
            }

            // Re-read the full row set so duplicate reconciliation still sees rows that
            // are already complete or queued for deletion, not just the processable slice.
            $entities = $this->imageEntityService->findByOriginalChecksum(
                $group['checksum'],
                $group['extension'],
            );
            if ($entities === []) {
                continue;
            }

            usort($entities, static function (ImageEntity $left, ImageEntity $right): int {
                $dateOrder = $left->getUploadDate() <=> $right->getUploadDate();
                return $dateOrder !== 0 ? $dateOrder : ($left->getId() <=> $right->getId());
            });

            $candidates[] = new ImageProcessingCandidate(
                fileName: ImagePathLayout::fileName($group['checksum'], $group['extension']),
                checksum: $group['checksum'],
                extension: $group['extension'],
                entities: $entities,
                uploadDate: $entities[0]->getUploadDate(),
            );
        }

        usort($candidates, static function (
            ImageProcessingCandidate $left,
            ImageProcessingCandidate $right,
        ): int {
            $dateOrder = $left->uploadDate <=> $right->uploadDate;
            return $dateOrder !== 0 ? $dateOrder : strcmp($left->fileName, $right->fileName);
        });

        return $candidates;
    }
}
