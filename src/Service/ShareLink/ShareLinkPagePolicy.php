<?php

declare(strict_types=1);

namespace SmolCms\Service\ShareLink;

use SmolCms\Data\Constant\ShareLinkPage;

interface ShareLinkPagePolicy
{
    public function pageKey(): ShareLinkPage;

    /**
     * @return array<string, string>|null
     */
    public function normalizeParameters(mixed $parameters): ?array;

    /**
     * @param array<string, string> $normalizedParameters
     */
    public function ownerCanAccessTarget(int $ownerId, array $normalizedParameters): bool;

    /**
     * @param array<string, string> $normalizedParameters
     */
    public function buildPagePath(array $normalizedParameters): string;
}
