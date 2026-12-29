<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Asset;

use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Service\Asset\AssetVersioningService;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\File\FileSystemAccessService;
use SmolCms\TestUtils\Attributes\Stub;
use SmolCms\TestUtils\SimpleTestCase;

class AssetVersioningServiceTest extends SimpleTestCase
{
    private const string TEST_HASH = 'abc1234';

    #[Stub(FileSystemAccessService::class)]
    private FileSystemAccessService|MockObject $fileSystemAccessServiceStub;

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function testVersionHtmlVersionsLocalScriptAndStylesheetUrls(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="/public/css/main.css">
    <link rel="stylesheet" href='/public/css/projects-board.css?theme=dark#board'>
    <link rel="stylesheet" href="https://cdn.example.com/theme.css">
    <link rel="stylesheet" href="/public/img/not-a-stylesheet.css">
    <link rel="icon" href="/public/img/favicon.png">
</head>
<body>
<script type="module" src="/public/js/main.js" integrity="sha384-test" crossorigin="anonymous"></script>
<script src="https://cdn.example.com/app.js"></script>
<script src="/public/js/versioned.js?v=old&mode=1#top"></script>
<script>import './inline.js';</script>
</body>
</html>
HTML;
        $service = $this->createService();

        $versioned = $service->versionHtml($html, self::TEST_HASH);

        self::assertStringContainsString(
            '<link rel="stylesheet" href="/public/css/main.css?v=abc1234">',
            $versioned,
        );
        self::assertStringContainsString(
            "href='/public/css/projects-board.css?theme=dark&v=abc1234#board'",
            $versioned,
        );
        self::assertStringContainsString(
            'src="/public/js/main.js?v=abc1234" integrity="sha384-test" crossorigin="anonymous"',
            $versioned,
        );
        self::assertStringContainsString(
            'src="/public/js/versioned.js?v=abc1234&mode=1#top"',
            $versioned,
        );
        self::assertStringContainsString('href="https://cdn.example.com/theme.css"', $versioned);
        self::assertStringContainsString('href="/public/img/not-a-stylesheet.css"', $versioned);
        self::assertStringContainsString('src="https://cdn.example.com/app.js"', $versioned);
        self::assertStringContainsString("<script>import './inline.js';</script>", $versioned);
        self::assertStringNotContainsString('v=abc1234&v=', $versioned);
    }

    public function testVersionJavaScriptVersionsStaticLocalImportsAndExports(): void
    {
        $javascript = <<<'JS'
import {get, postJson} from './api.js';
import defaultDom from "../dom.js";
import './side-effect.js';
import * as namespace from './namespace.js';
import {
    alpha,
    beta,
} from '../forms.js';
import from from './from-binding.js';
export {normalize} from './normalize.js';
export * from './all.js';
export * as named from '../named.js';
import{repo}from'./repo.js';
// import ignored from './commented.js';
const literal = "import ignored from './string.js'";
const template = `import ignored from './template.js'`;
import remote from 'https://cdn.example.com/lib.js';
import protocolRelative from '//cdn.example.com/lib.js';
import dataUrl from 'data:text/javascript,export default 1;';
import stylesheet from './theme.css';
import json from './data.json';
import versioned from './versioned.js?v=old&mode=1#frag';
import rootLocal from '/public/js/root-local.js';
export const untouched = "./not-an-import.js";
JS;
        $service = $this->createService();

        $versioned = $service->versionJavaScript($javascript, self::TEST_HASH);

        self::assertStringContainsString("import {get, postJson} from './api.js?v=abc1234';", $versioned);
        self::assertStringContainsString('import defaultDom from "../dom.js?v=abc1234";', $versioned);
        self::assertStringContainsString("import './side-effect.js?v=abc1234';", $versioned);
        self::assertStringContainsString("import * as namespace from './namespace.js?v=abc1234';", $versioned);
        self::assertStringContainsString("} from '../forms.js?v=abc1234';", $versioned);
        self::assertStringContainsString("import from from './from-binding.js?v=abc1234';", $versioned);
        self::assertStringContainsString("export {normalize} from './normalize.js?v=abc1234';", $versioned);
        self::assertStringContainsString("export * from './all.js?v=abc1234';", $versioned);
        self::assertStringContainsString("export * as named from '../named.js?v=abc1234';", $versioned);
        self::assertStringContainsString("import{repo}from'./repo.js?v=abc1234';", $versioned);
        self::assertStringContainsString("import versioned from './versioned.js?v=abc1234&mode=1#frag';", $versioned);
        self::assertStringContainsString(
            "import rootLocal from '/public/js/root-local.js?v=abc1234';",
            $versioned,
        );

        self::assertStringContainsString("// import ignored from './commented.js';", $versioned);
        self::assertStringContainsString('const literal = "import ignored from \'./string.js\'";', $versioned);
        self::assertStringContainsString("const template = `import ignored from './template.js'`;", $versioned);
        self::assertStringContainsString("import remote from 'https://cdn.example.com/lib.js';", $versioned);
        self::assertStringContainsString(
            "import protocolRelative from '//cdn.example.com/lib.js';",
            $versioned,
        );
        self::assertStringContainsString(
            "import dataUrl from 'data:text/javascript,export default 1;';",
            $versioned,
        );
        self::assertStringContainsString("import stylesheet from './theme.css';", $versioned);
        self::assertStringContainsString("import json from './data.json';", $versioned);
        self::assertStringContainsString('export const untouched = "./not-an-import.js";', $versioned);
        self::assertStringNotContainsString('v=abc1234&v=', $versioned);
    }

    public function testVersionCssVersionsLocalImportsAndAssetUrls(): void
    {
        $css = <<<'CSS'
@import url('./projects-board.css');
@import url("../projects-admin.css");
@import './plain.css' screen;
@import url(./unquoted.css);
@import url('./versioned.css?v=old&mode=1#frag');
@import url('https://cdn.example.com/remote.css');
@import '//cdn.example.com/protocol-relative.css';
.local-image { background: url('./photo.png'); }
.local-font { src: url("../fonts/font.woff2#iefix"); }
.script-ref { behavior: url('./widget.js'); }
.stylesheet-ref { background: url( '/public/css/root.css' ); }
.double-ref { background: url("./double.css?v=x"); }
.remote-ref { background: url('https://cdn.example.com/pic.css'); }
.commented { /* url('./ignored.css') */ }
.content::before { content: "./not-a-url.css"; }
CSS;
        $service = $this->createService();

        $versioned = $service->versionCss($css, self::TEST_HASH);

        self::assertStringContainsString("@import url('./projects-board.css?v=abc1234');", $versioned);
        self::assertStringContainsString('@import url("../projects-admin.css?v=abc1234");', $versioned);
        self::assertStringContainsString("@import './plain.css?v=abc1234' screen;", $versioned);
        self::assertStringContainsString('@import url(./unquoted.css?v=abc1234);', $versioned);
        self::assertStringContainsString("@import url('./versioned.css?v=abc1234&mode=1#frag');", $versioned);
        self::assertStringContainsString("background: url('./photo.png');", $versioned);
        self::assertStringContainsString('src: url("../fonts/font.woff2#iefix");', $versioned);
        self::assertStringContainsString("behavior: url('./widget.js?v=abc1234');", $versioned);
        self::assertStringContainsString("url( '/public/css/root.css?v=abc1234' );", $versioned);
        self::assertStringContainsString('url("./double.css?v=abc1234");', $versioned);
        self::assertStringContainsString("@import url('https://cdn.example.com/remote.css');", $versioned);
        self::assertStringContainsString("@import '//cdn.example.com/protocol-relative.css';", $versioned);
        self::assertStringContainsString("background: url('https://cdn.example.com/pic.css');", $versioned);
        self::assertStringContainsString("/* url('./ignored.css') */", $versioned);
        self::assertStringContainsString('content: "./not-a-url.css";', $versioned);
        self::assertStringNotContainsString('v=abc1234&v=', $versioned);
    }

    public function testRealRepositoryAssetsVersionEveryLocalReference(): void
    {
        $realFileSystem = new FileSystemAccessService(
            ROOT_DIR . '/public/js',
            ROOT_DIR . '/public/css',
            ROOT_DIR . '/private/assets',
        );
        $service = $this->createService();
        $localJavaScriptSpecifiers = 0;

        foreach ($this->assetFiles($realFileSystem, ROOT_DIR . '/public/js', '.js') as $path) {
            $source = $realFileSystem->readFile($path);
            $versioned = $service->versionJavaScript($source, self::TEST_HASH);

            preg_match_all(
                '~(?<![\w$.])\b(?:import|export)\b[^;]*?\bfrom\s*([\'"])([^\'"]+)\1~s',
                $versioned,
                $fromMatches,
            );
            $specifiers = $fromMatches[2];
            preg_match_all(
                '~(?<![\w$.])\bimport\s*([\'"])([^\'"]+)\1~',
                $versioned,
                $sideMatches,
            );
            $specifiers = [...$specifiers, ...$sideMatches[2]];

            foreach ($specifiers as $specifier) {
                if (!$this->isLocalJavaScriptSpecifier($specifier)) {
                    continue;
                }
                $localJavaScriptSpecifiers++;
                self::assertMatchesRegularExpression(
                    '~[?&]v=abc1234(?=$|[&#])~',
                    $specifier,
                    "$path left a local module specifier unversioned: $specifier",
                );
            }
        }
        self::assertGreaterThan(50, $localJavaScriptSpecifiers);

        $cssLocalReferences = 0;
        foreach ($this->assetFiles($realFileSystem, ROOT_DIR . '/public/css', '.css') as $path) {
            $source = $realFileSystem->readFile($path);
            $versioned = $service->versionCss($source, self::TEST_HASH);

            preg_match_all(
                '~@import\s+(?:url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s]+))\s*\)|"([^"]*)"|\'([^\']*)\')~i',
                $versioned,
                $importMatches,
                PREG_SET_ORDER,
            );
            foreach ($importMatches as $match) {
                $url = ($match[1] ?? '') ?: (($match[2] ?? '') ?: (($match[3] ?? '') ?: (($match[4] ?? '') ?: ($match[5] ?? ''))));
                if (!$this->isLocalCssReference($url)) {
                    continue;
                }
                $cssLocalReferences++;
                self::assertMatchesRegularExpression(
                    '~[?&]v=abc1234(?=$|[&#])~',
                    $url,
                    "$path left a local @import URL unversioned: $url",
                );
            }

            preg_match_all(
                '~url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s]+))\s*\)~i',
                $versioned,
                $urlMatches,
                PREG_SET_ORDER,
            );
            foreach ($urlMatches as $match) {
                $url = ($match[1] ?? '') ?: (($match[2] ?? '') ?: ($match[3] ?? ''));
                if (!$this->isLocalCssReference($url)) {
                    continue;
                }
                $cssLocalReferences++;
                self::assertMatchesRegularExpression(
                    '~[?&]v=abc1234(?=$|[&#])~',
                    $url,
                    "$path left a local CSS url() reference unversioned: $url",
                );
            }
        }
        self::assertGreaterThanOrEqual(2, $cssLocalReferences);

        $mainCssVersioned = $service->versionCss(
            $realFileSystem->readFile(ROOT_DIR . '/public/css/main.css'),
            self::TEST_HASH,
        );
        self::assertStringContainsString("@import url('./projects-board.css?v=abc1234');", $mainCssVersioned);
        self::assertStringContainsString("@import url('./projects-admin.css?v=abc1234');", $mainCssVersioned);

        $shellVersioned = $service->versionHtml(
            $realFileSystem->readFile(ROOT_DIR . '/private/assets/index.html'),
            self::TEST_HASH,
        );
        self::assertStringContainsString('href="/public/css/main.css?v=abc1234"', $shellVersioned);
        self::assertStringContainsString('src="/public/js/main.js?v=abc1234"', $shellVersioned);
    }




    public function testPublicTransformRejectsInvalidHash(): void
    {
        $service = $this->createService();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SMOLCMS_COMMIT_HASH');
        $service->versionJavaScript("import './api.js';", 'bad hash');
    }


    private function createService(): AssetVersioningService
    {
        return new AssetVersioningService(
            $this->fileSystemAccessServiceStub,
            new DeployedCommitHash(''),
        );
    }

    /**
     * @return list<string>
     */
    private function assetFiles(
        FileSystemAccessService $fileSystemAccessService,
        string $directory,
        string $extension,
    ): array {
        $files = [];
        foreach ($fileSystemAccessService->listFiles($directory) as $file) {
            if (str_ends_with($file, $extension)) {
                $files[] = $directory . '/' . $file;
            }
        }
        foreach ($fileSystemAccessService->listDirectories($directory) as $subdirectory) {
            $files = [
                ...$files,
                ...$this->assetFiles($fileSystemAccessService, $directory . '/' . $subdirectory, $extension),
            ];
        }

        return $files;
    }

    private function isLocalJavaScriptSpecifier(string $specifier): bool
    {
        $path = $this->urlPath($specifier);

        return (str_starts_with($path, './') || str_starts_with($path, '../')
                || str_starts_with($path, '/public/js/'))
            && str_ends_with($path, '.js');
    }

    private function isLocalCssReference(string $url): bool
    {
        $path = $this->urlPath($url);
        if (
            !(str_starts_with($path, './') || str_starts_with($path, '../')
                || str_starts_with($path, '/public/css/')
                || str_starts_with($path, '/public/js/'))
        ) {
            return false;
        }

        return str_ends_with($path, '.css') || str_ends_with($path, '.js');
    }

    private function urlPath(string $url): string
    {
        $fragmentPosition = strpos($url, '#');
        if ($fragmentPosition !== false) {
            $url = substr($url, 0, $fragmentPosition);
        }
        $queryPosition = strpos($url, '?');
        if ($queryPosition !== false) {
            $url = substr($url, 0, $queryPosition);
        }

        return $url;
    }
}
