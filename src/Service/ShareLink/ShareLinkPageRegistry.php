<?php

declare(strict_types=1);

namespace SmolCms\Service\ShareLink;

use SmolCms\Data\Constant\ShareLinkPage;

/**
 * Resolves the page policy for a share-link page key and delegates the generic
 * parameter normalization, ownership check, and page-path operations.
 */
readonly class ShareLinkPageRegistry
{
    /** @var array<string, ShareLinkPagePolicy> */
    private array $policies;

    public function __construct(ShareLinkPagePolicy ...$policies)
    {
        $indexed = [];
        foreach ($policies as $policy) {
            $indexed[$policy->pageKey()->value] = $policy;
        }
        $this->policies = $indexed;
    }

    public function getPolicy(ShareLinkPage|string $page): ?ShareLinkPagePolicy
    {
        $pageKey = $page instanceof ShareLinkPage ? $page->value : $page;
        return $this->policies[$pageKey] ?? null;
    }

    /**
     * @return array<string, string>|null
     */
    public function normalizeParameters(ShareLinkPage|string $page, mixed $parameters): ?array
    {
        return $this->getPolicy($page)?->normalizeParameters($parameters);
    }

    /**
     * @param array<string, string> $normalizedParameters
     */
    public function ownerCanAccessTarget(
        ShareLinkPage|string $page,
        int $ownerId,
        array $normalizedParameters,
    ): bool {
        return $this->getPolicy($page)?->ownerCanAccessTarget($ownerId, $normalizedParameters) ?? false;
    }

    /**
     * @param array<string, string> $normalizedParameters
     */
    public function buildPagePath(ShareLinkPage|string $page, array $normalizedParameters): ?string
    {
        return $this->getPolicy($page)?->buildPagePath($normalizedParameters);
    }
}
