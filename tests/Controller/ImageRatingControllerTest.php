<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use PDO;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageRating;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\LoginWithAccessLevel;
use SmolCms\TestUtils\UserFixtureTrait;

class ImageRatingControllerTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;
    use UserFixtureTrait;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private PDO $pdo;

    private function createForeignUploader(): int
    {
        return IdTestUtils::requireId($this->createUserFixture(
            'rating-foreign-uploader-' . bin2hex(random_bytes(4)),
            'Rating Foreign Uploader',
        )->getId());
    }

    public function testRatingRequiresAuthenticationValidSessionOrCsrfAndJsonValidation(): void
    {
        $unauthenticated = $this->simulateRatingPost(['imageId' => 1, 'rating' => 'safe']);
        self::assertSame(HttpStatus::UNAUTHORIZED, $unauthenticated->getStatus());
        self::assertNull($unauthenticated->getContent());

        $loginName = 'rating-auth-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Rating Auth');
        $actorId = $this->sessionService->getUserData()->id;
        $apiKey = $this->apiKeyService->generateForUser($actorId);
        $this->sessionService->destroySession();

        $apiKeyOnly = $this->simulateRequest(
            new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/rating'),
                method: HttpMethod::POST,
                headers: ['Authorization' => 'Bearer ' . $apiKey],
                postParams: ['imageId' => 1, 'rating' => 'safe'],
            ),
        );
        self::assertSame(HttpStatus::UNAUTHORIZED, $apiKeyOnly->getStatus());

        $this->loginUser($loginName, 'Rating Auth');
        $csrfRejected = $this->simulateRequest(
            new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/rating'),
                method: HttpMethod::POST,
                postParams: ['imageId' => 1, 'rating' => 'safe'],
            ),
            withBrowserSignals: false,
        );
        self::assertSame(HttpStatus::FORBIDDEN, $csrfRejected->getStatus());

        $invalidBodies = [
            'missing body' => null,
            'missing image id' => ['rating' => 'safe'],
            'zero image id' => ['imageId' => 0, 'rating' => 'safe'],
            'negative image id' => ['imageId' => -1, 'rating' => 'safe'],
            'string image id' => ['imageId' => '1', 'rating' => 'safe'],
            'float image id' => ['imageId' => 1.5, 'rating' => 'safe'],
            'missing rating' => ['imageId' => 1],
            'null rating' => ['imageId' => 1, 'rating' => null],
            'empty rating' => ['imageId' => 1, 'rating' => ''],
            'unknown rating' => ['imageId' => 1, 'rating' => 'explicit'],
            'non-string rating' => ['imageId' => 1, 'rating' => ['safe']],
        ];
        foreach ($invalidBodies as $label => $body) {
            $response = $this->simulateRatingPost($body);
            self::assertSame(HttpStatus::BAD_REQUEST, $response->getStatus(), $label);
            self::assertNull($response->getContent(), $label);
        }
    }

    public function testRatingReturnsNotFoundForUnknownImageWithoutAudit(): void
    {
        $this->loginUser('rating-missing-' . bin2hex(random_bytes(4)), 'Rating Missing');
        $actorId = $this->sessionService->getUserData()->id;

        $response = $this->simulateRatingPost(['imageId' => 999999, 'rating' => 'safe']);

        self::assertSame(HttpStatus::NOT_FOUND, $response->getStatus());
        self::assertNull($response->getContent());
        self::assertSame([], $this->ratingAuditEntries($actorId));
    }

    public function testRatingEnforcesTheExistingImageMutationPolicy(): void
    {
        $this->loginUser('rating-policy-actor-' . bin2hex(random_bytes(4)), 'Rating Policy Actor');
        $actor = $this->sessionService->getUserData();
        $foreignUserId = $this->createForeignUploader();

        $foreignPending = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $foreignUserId,
            status: ImageStatus::PENDING_REVIEW,
        );
        $forbidden = $this->simulateRatingPost([
            'imageId' => $foreignPending->getId(),
            'rating' => 'safe',
        ]);
        self::assertSame(HttpStatus::FORBIDDEN, $forbidden->getStatus());
        self::assertNull($this->reloadRating($foreignPending->getId()));
        self::assertSame([], $this->ratingAuditEntries($actor->id));

        $this->tagAssociationService->attachTagToImage($foreignPending->getId(), 'tagme');
        $tagmeAllowed = $this->simulateRatingPost([
            'imageId' => $foreignPending->getId(),
            'rating' => 'safe',
        ]);
        self::assertSame(HttpStatus::OK, $tagmeAllowed->getStatus());
        self::assertSame(ImageRating::SAFE, $this->reloadRating($foreignPending->getId()));

        $foreignUnprocessed = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->id,
            status: ImageStatus::PENDING,
        );
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateRatingPost([
                'imageId' => $foreignUnprocessed->getId(),
                'rating' => 'questionable',
            ])->getStatus(),
        );

        $deletedAccepted = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $actor->id,
            status: ImageStatus::ACCEPTED,
            deletedAt: new \DateTime('2026-12-31 00:00:00'),
        );
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateRatingPost([
                'imageId' => $deletedAccepted->getId(),
                'rating' => 'safe',
            ])->getStatus(),
        );

        $this->loginUserWithAccessLevel(
            'rating-policy-mod-' . bin2hex(random_bytes(4)),
            'Rating Policy Moderator',
            AccessLevel::MOD,
        );
        $modAllowed = $this->simulateRatingPost([
            'imageId' => $deletedAccepted->getId(),
            'rating' => 'hardcore',
        ]);
        self::assertSame(HttpStatus::OK, $modAllowed->getStatus());
        self::assertSame(ImageRating::HARDCORE, $this->reloadRating($deletedAccepted->getId()));
    }

    public function testRatingUpdatePersistsAuditsAndTreatsUnchangedRatingAsNoOp(): void
    {
        $loginName = 'rating-success-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Rating Success');
        $actor = $this->sessionService->getUserData();
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $this->createForeignUploader(),
            status: ImageStatus::ACCEPTED,
        );
        self::assertNull($image->getRating());

        $first = $this->simulateRatingPost(['imageId' => $image->getId(), 'rating' => 'safe']);
        self::assertSame(HttpStatus::OK, $first->getStatus());
        self::assertSame(
            ['rating' => 'safe'],
            json_decode((string)$first->getContent(), true, JSON_THROW_ON_ERROR),
        );
        self::assertSame(ImageRating::SAFE, $this->reloadRating($image->getId()));
        $entries = $this->ratingAuditEntries($actor->id);
        self::assertCount(1, $entries);
        self::assertSame(AuditActionType::IMAGE_RATING_CHANGED->value, $entries[0]['actionType']);
        self::assertSame("image_id={$image->getId()};rating=null->safe", $entries[0]['context']);

        $noOp = $this->simulateRatingPost(['imageId' => $image->getId(), 'rating' => 'safe']);
        self::assertSame(HttpStatus::OK, $noOp->getStatus());
        self::assertSame(
            ['rating' => 'safe'],
            json_decode((string)$noOp->getContent(), true, JSON_THROW_ON_ERROR),
        );
        self::assertCount(1, $this->ratingAuditEntries($actor->id));

        $changed = $this->simulateRatingPost(['imageId' => $image->getId(), 'rating' => 'nudity']);
        self::assertSame(HttpStatus::OK, $changed->getStatus());
        self::assertSame(
            ['rating' => 'nudity'],
            json_decode((string)$changed->getContent(), true, JSON_THROW_ON_ERROR),
        );
        self::assertSame(ImageRating::NUDITY, $this->reloadRating($image->getId()));
        $entries = $this->ratingAuditEntries($actor->id);
        self::assertCount(2, $entries);
        self::assertSame("image_id={$image->getId()};rating=safe->nudity", $entries[0]['context']);
        self::assertSame("image_id={$image->getId()};rating=null->safe", $entries[1]['context']);
    }

    public function testRatingUpdateAndAuditRollBackTogetherWhenAuditInsertFails(): void
    {
        $loginName = 'rating-rollback-' . bin2hex(random_bytes(4));
        $this->loginUser($loginName, 'Rating Rollback');
        $actor = $this->sessionService->getUserData();
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $this->createForeignUploader(),
            status: ImageStatus::ACCEPTED,
        );
        $this->pdo->exec(
            "CREATE TRIGGER fail_image_rating_audit BEFORE INSERT ON audit_log "
            . 'WHEN NEW.action_type = ' . AuditActionType::IMAGE_RATING_CHANGED->value . ' '
            . "BEGIN SELECT RAISE(ABORT, 'audit failure'); END;"
        );

        $response = $this->simulateRatingPost(['imageId' => $image->getId(), 'rating' => 'hardcore']);

        self::assertSame(HttpStatus::INTERNAL_SERVER_ERROR, $response->getStatus());
        self::assertNull($response->getContent());
        self::assertNull($this->reloadRating($image->getId()));
        self::assertSame([], $this->ratingAuditEntries($actor->id));
    }

    /** @return list<array{actionType: int, context: string}> */
    private function ratingAuditEntries(int $actorId): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($actorId, 50)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === AuditActionType::IMAGE_RATING_CHANGED->value,
            )
            |> array_values(...);
    }

    private function reloadRating(?int $imageId): ?ImageRating
    {
        $image = $imageId === null ? null : $this->imageEntityService->findOneById($imageId);
        self::assertNotNull($image);
        return $image->getRating();
    }

    private function simulateRatingPost(?array $postParams): Response
    {
        $request = new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/image/rating'),
            method: HttpMethod::POST,
            postParams: $postParams,
        );
        return $this->simulateRequest($request);
    }
}
