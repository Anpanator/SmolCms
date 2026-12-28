<?php

declare(strict_types=1);

namespace SmolCms\Data\DTO;

/**
 * Verified share-link access result. It contains only the owning user, link,
 * page, and canonical page parameters needed for owner-scoped read access.
 */
readonly class ResolvedShareLink
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(
        public int $ownerId,
        public int $linkId,
        public string $page,
        public array $parameters,
    ) {
    }
}
