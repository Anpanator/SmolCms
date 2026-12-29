<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Asset;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Service\Asset\AssetService;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class AssetServiceTest extends SimpleTestCase
{
    private const string TEST_HTML_PATH = ROOT_DIR . '/tests/TestUtils/TestFiles/integrity-test.html';

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    private AssetService $assetService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assetService = new AssetService(
            $this->fileSystemAccessService,
            new DeployedCommitHash(''),
        );
    }

    public function testGetHtmlShell_readsHtmlAsset(): void
    {
        $html = file_get_contents(self::TEST_HTML_PATH);
        self::assertIsString($html);

        $this->fileSystemAccessService
            ->expects($this->once())
            ->method('readFile')
            ->with(ROOT_DIR . '/private/assets/index.html')
            ->willReturn($html)
            ->seal();

        self::assertSame($html, $this->assetService->getHtmlShell());
    }

    public function testGetHtmlShell_injectsTheDeployedCommitHashMetaTag(): void
    {
        $html = $this->loadHtmlForMock();
        $assetService = new AssetService(
            $this->fileSystemAccessService,
            new DeployedCommitHash('abc1234'),
        );

        $shell = $assetService->getHtmlShell();

        self::assertStringContainsString(
            '<meta name="smolcms-commit-hash" content="abc1234">',
            $shell,
        );
        self::assertLessThan(
            strpos($shell, '</head>'),
            strpos($shell, 'smolcms-commit-hash'),
        );
    }

    public function testGetHtmlShell_preservesVersionedAssetUrlsWhenInjectingMetaTag(): void
    {
        $html = '<!DOCTYPE html><html><head>'
            . '<link rel="stylesheet" href="/public/css/main.css?v=abc1234">'
            . '</head><body>'
            . '<script type="module" src="/public/js/main.js?v=abc1234" '
            . 'integrity="sha384-x" crossorigin="anonymous"></script>'
            . '</body></html>';
        $this->fileSystemAccessService
            ->expects($this->once())
            ->method('readFile')
            ->with(ROOT_DIR . '/private/assets/index.html')
            ->willReturn($html)
            ->seal();
        $assetService = new AssetService(
            $this->fileSystemAccessService,
            new DeployedCommitHash('abc1234'),
        );

        $shell = $assetService->getHtmlShell();

        self::assertStringContainsString('/public/css/main.css?v=abc1234', $shell);
        self::assertStringContainsString('/public/js/main.js?v=abc1234', $shell);
        self::assertStringContainsString(
            '<meta name="smolcms-commit-hash" content="abc1234">',
            $shell,
        );
    }

    private function loadHtmlForMock(): string
    {
        $html = file_get_contents(self::TEST_HTML_PATH);
        self::assertIsString($html);

        $this->fileSystemAccessService
            ->expects($this->once())
            ->method('readFile')
            ->with(ROOT_DIR . '/private/assets/index.html')
            ->willReturn($html)
            ->seal();

        return $html;
    }
}
