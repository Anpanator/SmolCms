<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use SmolCms\TestUtils\SimpleTestCase;

use function getenv;
use function getmypid;
use function glob;
use function is_dir;
use function rtrim;
use function str_contains;

final class SharedChromiumBrowserTest extends SimpleTestCase
{
    public function testSharedBrowserReusesOneProcessAndCleansUpOnClose(): void
    {
        SharedChromiumBrowser::close();
        self::assertFalse(SharedChromiumBrowser::isRunning());

        $home = getenv('HOME');
        self::assertIsString($home);
        self::assertNotSame('', $home);
        $profilePattern = rtrim($home, '/') . '/tmp/smolcms-chromium-' . getmypid() . '-*';
        $profilesBefore = glob($profilePattern) ?: [];

        $browser = SharedChromiumBrowser::browser();
        $profile = $browser->userDataDir();
        $pid = $browser->processId();
        try {
            self::assertTrue(SharedChromiumBrowser::isRunning());
            self::assertSame($browser, SharedChromiumBrowser::browser());

            $page = $browser->createPage();
            $page->navigate('data:text/html,<title>shared</title>');
            self::assertSame('shared', $page->evaluate('document.title'));

            SharedChromiumBrowser::cleanupPages();
            self::assertTrue($browser->isRunning());
            $closed = false;
            try {
                $page->evaluate('1');
            } catch (CdpException $exception) {
                $closed = str_contains($exception->getMessage(), 'closed');
            }
            self::assertTrue($closed, 'cleanupPages() must close created page targets.');
        } finally {
            SharedChromiumBrowser::close();
        }

        self::assertFalse(SharedChromiumBrowser::isRunning());
        self::assertFalse($browser->isRunning());
        self::assertDirectoryDoesNotExist($profile);
        self::assertFalse(is_dir('/proc/' . $pid));
        self::assertSame($profilesBefore, glob($profilePattern) ?: []);
    }

    public function testCloseWithoutRunningBrowserIsIdempotent(): void
    {
        SharedChromiumBrowser::close();
        SharedChromiumBrowser::close();

        self::assertFalse(SharedChromiumBrowser::isRunning());
    }
}
