<?php

declare(strict_types=1);

namespace SmolCms\Service\ShareLink;

use InvalidArgumentException;
use JsonException;
use PDO;
use SensitiveParameter;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\ShareLinkLimits;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Data\Persistence\ShareLinkEntity;
use SmolCms\Exception\InvalidStateException;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\ShareLinkEntityService;

/**
 * Owner-scoped management of page share links. Payloads expose only the
 * relative page URL and signing token derived from page parameters; the
 * stored signing secret never leaves this service.
 */
readonly class ShareLinkService extends EntityService
{
    public function __construct(
        PDO $pdo,
        CaseConverter $caseConverter,
        QueryBuilder $queryBuilder,
        EntityAttributeProcessor $entityAttributeProcessor,
        private ShareLinkEntityService $shareLinkEntityService,
        private ShareLinkPageRegistry $pageRegistry,
        private ShareLinkSignatureService $signatureService,
        private Clock $clock,
        private AuditLogService $auditLogService,
    ) {
        parent::__construct($pdo, $caseConverter, $queryBuilder, $entityAttributeProcessor);
    }

    /**
     * @return array{
     *     id: int,
     *     publicId: string,
     *     page: string,
     *     parameters: array<string, string>,
     *     name: ?string,
     *     createdAt: string,
     *     expiresAt: ?string,
     *     permanent: bool,
     *     lastUsedAt: ?string,
     *     useCount: int,
     *     url: string
     * }|null
     */
    public function createForOwner(
        int $actorId,
        ShareLinkPage $page,
        mixed $parameters,
        ?string $rawName,
        bool $permanent,
    ): ?array {
        $policy = $this->pageRegistry->getPolicy($page)
            ?? throw new InvalidArgumentException("Unsupported share link page '{$page->value}'.");
        $normalizedParameters = $policy->normalizeParameters($parameters)
            ?? throw new InvalidArgumentException('Invalid share link parameters.');
        $revalidated = $policy->normalizeParameters($normalizedParameters)
            ?? throw new InvalidArgumentException('Invalid share link parameters.');
        $name = self::normalizeName($rawName);

        return $this->withinTransaction(function () use (
            $actorId,
            $page,
            $policy,
            $revalidated,
            $name,
            $permanent,
        ): ?array {
            if (!$policy->ownerCanAccessTarget($actorId, $revalidated)) {
                return null;
            }

            $createdAt = $this->clock->now();
            $expiresAt = $permanent
                ? null
                : (clone $createdAt)->modify('+' . ShareLinkLimits::DEFAULT_VALIDITY_SECONDS . ' seconds');
            $publicId = $this->signatureService->generatePublicId();
            $secret = $this->signatureService->generateSecret();
            $entity = new ShareLinkEntity(
                id: null,
                publicId: $publicId,
                ownerId: $actorId,
                pageKey: $page->value,
                parameters: json_encode(
                    $revalidated,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                ),
                secret: $secret,
                name: $name,
                createdAt: $createdAt,
                expiresAt: $expiresAt,
                lastUsedAt: null,
                useCount: 0,
            );
            $this->shareLinkEntityService->saveAsNew($entity);
            $id = $entity->getId()
                ?? throw new InvalidStateException('Expected a persisted share link ID.');
            $this->auditLogService->record(
                $actorId,
                AuditActionType::SHARE_LINK_CREATED,
                sprintf('share_link_id=%d;page=%s', $id, $page->value),
            );

            return $this->entityPayload($entity);
        });
    }

    /**
     * @return list<array{
     *     id: int,
     *     publicId: string,
     *     page: string,
     *     parameters: array<string, string>,
     *     name: ?string,
     *     createdAt: string,
     *     expiresAt: ?string,
     *     permanent: bool,
     *     lastUsedAt: ?string,
     *     useCount: int,
     *     url: string
     * }>
     */
    public function listActiveForOwner(int $actorId): array
    {
        return $this->shareLinkEntityService->findActiveByOwnerId($actorId, $this->clock->now())
            |> array_map($this->entityPayload(...), ?);
    }

    public function deleteForOwner(int $actorId, int $shareLinkId): bool
    {
        return $this->withinTransaction(function () use ($actorId, $shareLinkId): bool {
            $entity = $this->shareLinkEntityService->findOneByIdAndOwnerId($shareLinkId, $actorId);
            if ($entity === null) {
                return false;
            }
            if (!$this->shareLinkEntityService->deleteByIdAndOwnerId($shareLinkId, $actorId)) {
                return false;
            }
            $this->auditLogService->record(
                $actorId,
                AuditActionType::SHARE_LINK_DELETED,
                sprintf('share_link_id=%d;page=%s', $shareLinkId, $entity->getPageKey()),
            );
            return true;
        });
    }

    private static function normalizeName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException('The share link name must be valid UTF-8.');
        }
        $normalized = mb_trim($name);
        if ($normalized === '') {
            return null;
        }
        if (mb_strlen($normalized, 'UTF-8') > ShareLinkLimits::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'The share link name must not exceed %d characters.',
                ShareLinkLimits::MAX_NAME_LENGTH,
            ));
        }
        return $normalized;
    }

    /**
     * @return array{
     *     id: int,
     *     publicId: string,
     *     page: string,
     *     parameters: array<string, string>,
     *     name: ?string,
     *     createdAt: string,
     *     expiresAt: ?string,
     *     permanent: bool,
     *     lastUsedAt: ?string,
     *     useCount: int,
     *     url: string
     * }
     */
    private function entityPayload(ShareLinkEntity $entity): array
    {
        $pageKey = $entity->getPageKey();
        $policy = $this->pageRegistry->getPolicy($pageKey)
            ?? throw new InvalidStateException("Stored share link uses unknown page '{$pageKey}'.");
        $decoded = self::decodeStoredParameters($entity);
        $parameters = $policy->normalizeParameters($decoded)
            ?? throw new InvalidStateException('Stored share link parameters are invalid.');
        $url = $this->buildRelativeUrl($entity, $policy, $parameters);
        $id = $entity->getId()
            ?? throw new InvalidStateException('Expected a persisted share link ID.');
        $expiresAt = $entity->getExpiresAt();

        return [
            'id' => $id,
            'publicId' => $entity->getPublicId(),
            'page' => $pageKey,
            'parameters' => $parameters,
            'name' => $entity->getName(),
            'createdAt' => $entity->getCreatedAt()->format(DateTimeFormat::SQL),
            'expiresAt' => $expiresAt?->format(DateTimeFormat::SQL),
            'permanent' => $expiresAt === null,
            'lastUsedAt' => $entity->getLastUsedAt()?->format(DateTimeFormat::SQL),
            'useCount' => $entity->getUseCount(),
            'url' => $url,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeStoredParameters(ShareLinkEntity $entity): array
    {
        try {
            $decoded = json_decode($entity->getParameters(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidStateException('Stored share link parameters are not valid JSON.', 0, $exception);
        }
        if (!is_array($decoded)) {
            throw new InvalidStateException('Stored share link parameters must be a JSON object.');
        }
        return $decoded;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function buildRelativeUrl(
        ShareLinkEntity $entity,
        ShareLinkPagePolicy $policy,
        array $parameters,
    ): string {
        $pagePath = $policy->buildPagePath($parameters);
        $signature = $this->signatureService->sign(
            $entity->getPageKey(),
            $parameters,
            $entity->getSecret(),
        );
        $token = $this->signatureService->buildToken($entity->getPublicId(), $signature);

        return self::appendQueryParameterSorted($pagePath, 'share', $token);
    }

    private static function appendQueryParameterSorted(
        string $pathWithQuery,
        string $name,
        #[SensitiveParameter] string $value,
    ): string {
        $parts = explode('?', $pathWithQuery, 2);
        $path = $parts[0];
        $query = [];
        if (isset($parts[1]) && $parts[1] !== '') {
            foreach (explode('&', $parts[1]) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $pairParts = explode('=', $pair, 2);
                $query[rawurldecode($pairParts[0])] = rawurldecode($pairParts[1] ?? '');
            }
        }
        $query[$name] = $value;
        ksort($query, SORT_STRING);
        $encoded = [];
        foreach ($query as $key => $item) {
            $encoded[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$item);
        }

        return $path . '?' . implode('&', $encoded);
    }
}
