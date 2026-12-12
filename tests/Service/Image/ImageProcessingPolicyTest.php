<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Image;

use DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\LogLevel;
use SmolCms\Data\Persistence\ImageEntity;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Service\Core\LoggingService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Image\ImageProcessingPolicy;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ImageProcessingPolicyTest extends SimpleTestCase
{
    #[Mock(UserService::class)]
    private UserService|MockObject $userService;

    #[Mock(LoggingService::class)]
    private LoggingService|MockObject $loggingService;

    private ImageProcessingPolicy $testee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testee = new ImageProcessingPolicy($this->userService, $this->loggingService);
    }

    public function testIsFullyProcessedRequiresNonPendingStatusAndEveryVariantField(): void
    {
        $this->userService->expects(self::never())->method('findOneById');
        $this->loggingService->expects(self::never())->method('log');

        self::assertFalse($this->testee->isFullyProcessed($this->createImage(ImageStatus::PENDING)));
        self::assertFalse($this->testee->isFullyProcessed($this->createImage(ImageStatus::ACCEPTED, width: null)));
        self::assertTrue($this->testee->isFullyProcessed($this->createImage(ImageStatus::ACCEPTED)));
        self::assertTrue($this->testee->isFullyProcessed($this->createImage(ImageStatus::PENDING_REVIEW)));
    }

    public function testResolvePostProcessingStatusAcceptsWizardUploads(): void
    {
        $this->userService->expects(self::once())
            ->method('findOneById')
            ->with(42)
            ->willReturn($this->createUser(42, AccessLevel::WIZARD));
        $this->loggingService->expects(self::never())->method('log');

        self::assertSame(
            ImageStatus::ACCEPTED,
            $this->testee->resolvePostProcessingStatus($this->createImage(ImageStatus::PENDING, userId: 42)),
        );
    }

    public function testResolvePostProcessingStatusSendsNoviceUploadsToReview(): void
    {
        $this->userService->expects(self::once())
            ->method('findOneById')
            ->with(43)
            ->willReturn($this->createUser(43, AccessLevel::NOVICE));
        $this->loggingService->expects(self::never())->method('log');

        self::assertSame(
            ImageStatus::PENDING_REVIEW,
            $this->testee->resolvePostProcessingStatus($this->createImage(ImageStatus::PENDING, userId: 43)),
        );
    }

    public function testResolvePostProcessingStatusKeepsMissingUploaderInReviewAndLogsError(): void
    {
        $this->userService->expects(self::once())
            ->method('findOneById')
            ->with(987654321)
            ->willReturn(null);
        $this->loggingService->expects(self::once())
            ->method('log')
            ->with(
                LogLevel::ERROR,
                self::callback(
                    static fn(string $message): bool => str_contains(
                        $message,
                        'Uploader of image 5 no longer exists',
                    )
                ),
            );

        self::assertSame(
            ImageStatus::PENDING_REVIEW,
            $this->testee->resolvePostProcessingStatus($this->createImage(ImageStatus::PENDING, userId: 987654321)),
        );
    }

    private function createImage(
        ImageStatus $status,
        int $userId = 1,
        ?int $width = 100,
    ): ImageEntity {
        $complete = $status !== ImageStatus::PENDING;
        return new ImageEntity(
            id: 5,
            userId: $userId,
            uploadDate: new DateTime('2026-01-01 00:00:00'),
            status: $status,
            checksum: hash('sha256', 'image'),
            originalExtension: 'png',
            thumbFilename: $complete ? 'thumb.avif' : null,
            sampleFilename: $complete ? 'sample.webp' : null,
            downloadFilename: $complete ? 'download.webp' : null,
            width: $complete ? $width : null,
            height: $complete ? 100 : null,
            format: $complete ? 'webp' : null,
            fileSize: $complete ? 1000 : null,
        );
    }

    private function createUser(int $id, AccessLevel $accessLevel): UserEntity
    {
        return new UserEntity(
            id: $id,
            loginName: 'user-' . $id,
            password: 'unused',
            displayName: 'User ' . $id,
            state: 'active',
            registerDate: new DateTime('2026-01-01 00:00:00'),
            lastLoginDate: null,
            accessLevel: $accessLevel,
        );
    }
}
