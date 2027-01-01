<?php

declare(strict_types=1);

namespace SmolCms\Service\ShareLink;

use JsonException;
use PDO;
use SensitiveParameter;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\DTO\ResolvedShareLink;
use SmolCms\Data\Persistence\ShareLinkEntity;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\ShareLinkEntityService;
use SmolCms\Service\DB\UserService;

/**
 * Public share-link access resolution. Every invalid token, page, parameter,
 * signature, expiry, owner, or target condition fails uniformly with null.
 * Optional usage recording re-reads and re-verifies the link inside a write
 * transaction before incrementing its counter.
 */
readonly class ShareLinkAccessService extends EntityService
{
    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private ShareLinkEntityService $shareLinkEntityService,
        private ShareLinkSignatureService $signatureService,
        private ShareLinkPageRegistry $pageRegistry,
        private UserService $userService,
        private Clock $clock,
    ) {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * Resolves a share token for a page and its canonical page parameters.
     *
     * When $recordUsage is true, a successful resolution increments the link's
     * use count and updates lastUsedAt; failed resolutions never change usage.
     */
    public function resolve(
        string $pageKey,
        mixed $rawPageParameters,
        #[SensitiveParameter] string $token,
        bool $recordUsage,
    ): ?ResolvedShareLink {
        $parsedToken = $this->signatureService->parseToken($token);
        if ($parsedToken === null) {
            return null;
        }
        $policy = $this->pageRegistry->getPolicy($pageKey);
        if ($policy === null) {
            return null;
        }
        $normalizedParameters = $policy->normalizeParameters($rawPageParameters);
        if ($normalizedParameters === null) {
            return null;
        }
        $page = $policy->pageKey()->value;
        $link = $this->shareLinkEntityService->findOneByPublicId($parsedToken['publicId']);
        if ($link === null) {
            return null;
        }
        $resolved = $this->validateLink(
            $link,
            $page,
            $normalizedParameters,
            $parsedToken['signature'],
        );
        if ($resolved === null || !$recordUsage) {
            return $resolved;
        }

        return $this->withinTransaction(function () use (
            $resolved,
            $page,
            $normalizedParameters,
            $parsedToken,
        ): ?ResolvedShareLink {
            $link = $this->shareLinkEntityService->findOneById($resolved->linkId);
            if ($link === null) {
                return null;
            }
            $rechecked = $this->validateLink(
                $link,
                $page,
                $normalizedParameters,
                $parsedToken['signature'],
            );
            if ($rechecked === null) {
                return null;
            }
            $link->setUseCount($link->getUseCount() + 1);
            $link->setLastUsedAt($this->clock->now());
            $this->shareLinkEntityService->update($link);

            return $rechecked;
        });
    }

    /**
     * @param array<string, string> $normalizedParameters
     */
    private function validateLink(
        ShareLinkEntity $link,
        string $page,
        array $normalizedParameters,
        #[SensitiveParameter] string $signature,
    ): ?ResolvedShareLink {
        if ($link->getPageKey() !== $page) {
            return null;
        }
        $policy = $this->pageRegistry->getPolicy($page);
        if ($policy === null) {
            return null;
        }
        $storedParameters = self::decodeStoredParameters($link);
        if ($storedParameters === null) {
            return null;
        }
        $storedNormalized = $policy->normalizeParameters($storedParameters);
        if ($storedNormalized === null || $storedParameters !== $storedNormalized) {
            return null;
        }
        if (!self::parametersEqual($storedNormalized, $normalizedParameters)) {
            return null;
        }
        if (!$this->signatureService->verify(
            $page,
            $normalizedParameters,
            $link->getSecret(),
            $signature,
        )) {
            return null;
        }
        $expiresAt = $link->getExpiresAt();
        if ($expiresAt !== null && $expiresAt <= $this->clock->now()) {
            return null;
        }
        $ownerId = $link->getOwnerId();
        $owner = $this->userService->findOneById($ownerId);
        if ($owner === null || $owner->getState() !== UserState::ACTIVE->value) {
            return null;
        }
        if (!$policy->ownerCanAccessTarget($ownerId, $normalizedParameters)) {
            return null;
        }
        $linkId = $link->getId();
        if ($linkId === null) {
            return null;
        }

        return new ResolvedShareLink(
            ownerId: $ownerId,
            linkId: $linkId,
            page: $page,
            parameters: $normalizedParameters,
        );
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function decodeStoredParameters(ShareLinkEntity $link): ?array
    {
        try {
            $decoded = json_decode($link->getParameters(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, string> $left
     * @param array<string, string> $right
     */
    private static function parametersEqual(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }
        ksort($left, SORT_STRING);
        ksort($right, SORT_STRING);

        return $left === $right;
    }
}
