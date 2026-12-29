<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\CliCommand;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Asset\AssetVersioningService;
use SmolCms\Service\Core\CliCommand\VersionAssetsExecutor;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class VersionAssetsExecutorTest extends SimpleTestCase
{
    #[Mock(AssetVersioningService::class)]
    private AssetVersioningService|MockObject $assetVersioningService;

    private VersionAssetsExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->executor = new VersionAssetsExecutor($this->assetVersioningService);
    }

    public function testHandlesTheVersionAssetsFlagAndDescribesIt(): void
    {
        $this->assetVersioningService
            ->expects($this->never())
            ->method('versionAssets')
            ->seal();

        self::assertSame(CliCommandFlag::VERSION_ASSETS, $this->executor->handles());
        self::assertStringContainsString('?v=', $this->executor->helptext());
    }

    public function testExecuteReportsUnversionedModeWhenHashIsEmpty(): void
    {
        $this->assetVersioningService
            ->expects($this->once())
            ->method('versionAssets')
            ->willReturn(['enabled' => false, 'filesUpdated' => 0, 'urlsVersioned' => 0])
            ->seal();

        $this->expectOutputString("SMOLCMS_COMMIT_HASH is empty; asset URLs were left unversioned.\n");
        $this->executor->execute([]);
    }

    public function testExecuteReportsVersionedUrlAndFileCounts(): void
    {
        $this->assetVersioningService
            ->expects($this->once())
            ->method('versionAssets')
            ->willReturn(['enabled' => true, 'filesUpdated' => 2, 'urlsVersioned' => 3])
            ->seal();

        $this->expectOutputString("Versioned 3 asset URLs across 2 files.\n");
        $this->executor->execute([]);
    }
}
