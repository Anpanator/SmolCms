<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Asset;

use InvalidArgumentException;
use PHPUnit\Framework\MockObject;
use SmolCms\Service\Asset\AssetVersioningService;
use SmolCms\Service\Asset\JavaScriptIntegrityService;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class AssetVersioningServiceFileTest extends SimpleTestCase
{
    private const string TEST_HASH = 'abc1234';

    #[Mock(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessService;

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function testVersionAssetsWritesVersionedImageCopies(): void
    {
        $htmlPath = '/app/private/assets/index.html';
        $javascriptDirectory = '/app/public/js';
        $cssDirectory = '/app/public/css';
        $service = new AssetVersioningService(
            $this->fileSystemAccessService,
            new DeployedCommitHash(self::TEST_HASH),
            $htmlPath,
            $javascriptDirectory,
            $cssDirectory,
        );

        $html = '<link rel="stylesheet" href="/public/css/main.css"><script src="/public/js/main.js"></script>';
        $mainJavaScript = "import './dep.js';\n";
        $depJavaScript = "export const value = 1;\n";
        $mainCss = "@import url('./base.css');\n";

        $this->fileSystemAccessService->method('listFiles')->willReturnMap([
            [$javascriptDirectory, ['main.js']],
            [$javascriptDirectory . '/sub', ['dep.js']],
            [$cssDirectory, ['main.css']],
        ]);
        $this->fileSystemAccessService->method('listDirectories')->willReturnMap([
            [$javascriptDirectory, ['sub']],
            [$javascriptDirectory . '/sub', []],
            [$cssDirectory, []],
        ]);
        $this->fileSystemAccessService->method('readFile')->willReturnMap([
            [$htmlPath, $html],
            [$javascriptDirectory . '/main.js', $mainJavaScript],
            [$javascriptDirectory . '/sub/dep.js', $depJavaScript],
            [$cssDirectory . '/main.css', $mainCss],
        ]);

        $writes = [];
        $this->fileSystemAccessService
            ->expects($this->exactly(3))
            ->method('writeFile')
            ->willReturnCallback(static function (string $path, string $content) use (&$writes): void {
                $writes[$path] = $content;
            })
            ->seal();

        $result = $service->versionAssets();

        self::assertSame(
            ['enabled' => true, 'filesUpdated' => 3, 'urlsVersioned' => 4],
            $result,
        );
        self::assertStringContainsString('/public/css/main.css?v=abc1234', $writes[$htmlPath]);
        self::assertStringContainsString('/public/js/main.js?v=abc1234', $writes[$htmlPath]);
        self::assertStringContainsString("./dep.js?v=abc1234", $writes[$javascriptDirectory . '/main.js']);
        self::assertStringContainsString("@import url('./base.css?v=abc1234');", $writes[$cssDirectory . '/main.css']);
        self::assertArrayNotHasKey($javascriptDirectory . '/sub/dep.js', $writes);
    }

    public function testUnsetHashLeavesAssetsUnversioned(): void
    {
        $this->fileSystemAccessService
            ->expects($this->never())
            ->method('readFile');
        $this->fileSystemAccessService
            ->expects($this->never())
            ->method('writeFile')
            ->seal();
        $service = new AssetVersioningService(
            $this->fileSystemAccessService,
            new DeployedCommitHash(''),
            '/app/private/assets/index.html',
            '/app/public/js',
            '/app/public/css',
        );

        self::assertSame(
            ['enabled' => false, 'filesUpdated' => 0, 'urlsVersioned' => 0],
            $service->versionAssets(),
        );
        self::assertSame(
            '<script src="/public/js/main.js"></script>',
            $service->versionHtml('<script src="/public/js/main.js"></script>', ''),
        );
        self::assertSame(
            "import './api.js';",
            $service->versionJavaScript("import './api.js';", ''),
        );
        self::assertSame(
            "@import url('./main.css');",
            $service->versionCss("@import url('./main.css');", ''),
        );
    }

    public function testInvalidHashIsRejectedWithoutTouchingAssets(): void
    {
        $this->fileSystemAccessService
            ->expects($this->never())
            ->method('readFile')
            ->seal();
        $service = new AssetVersioningService(
            $this->fileSystemAccessService,
            new DeployedCommitHash('NOT-A-HASH'),
            '/app/private/assets/index.html',
            '/app/public/js',
            '/app/public/css',
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SMOLCMS_COMMIT_HASH');
        $service->versionAssets();
    }

    public function testVersionedShellIntegrityMatchesRewrittenMainJavaScript(): void
    {
        $service = new AssetVersioningService(
            $this->fileSystemAccessService,
            new DeployedCommitHash(''),
        );
        $javascript = "import {value} from './dep.js';\nexport const result = value;\n";
        $versionedJavaScript = $service->versionJavaScript($javascript, self::TEST_HASH);
        $versionedHtml = $service->versionHtml(
            '<script type="module" src="/public/js/main.js"></script>',
            self::TEST_HASH,
        );
        self::assertNotSame($javascript, $versionedJavaScript);

        $this->fileSystemAccessService->method('fileExists')->willReturn(true);
        $this->fileSystemAccessService
            ->expects($this->once())
            ->method('readFile')
            ->with(ROOT_DIR . '/public/js/main.js')
            ->willReturn($versionedJavaScript)
            ->seal();
        $integrityService = new JavaScriptIntegrityService(
            $this->fileSystemAccessService,
            ROOT_DIR . '/public/js',
        );

        $result = $integrityService->addIntegrityAttributes($versionedHtml);

        $expectedIntegrity = 'sha384-' . base64_encode(hash('sha384', $versionedJavaScript, true));
        $oldIntegrity = 'sha384-' . base64_encode(hash('sha384', $javascript, true));
        self::assertSame(1, $result['scriptCount']);
        self::assertStringContainsString('src="/public/js/main.js?v=abc1234"', $result['html']);
        self::assertStringContainsString('integrity="' . $expectedIntegrity . '"', $result['html']);
        self::assertStringNotContainsString($oldIntegrity, $result['html']);
    }
}
