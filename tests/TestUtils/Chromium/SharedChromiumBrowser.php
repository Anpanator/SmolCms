<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

/**
 * Owns the Chromium browser shared by the frontend test group.
 *
 * FrontendBrowserExtension starts it before the "frontend" PHPUnit test suite
 * and closes it after the suite. Test classes still create and close their own
 * pages. CLI runs that bypass the configured test suite start it lazily on
 * first use and close it when the test runner finishes.
 */
final class SharedChromiumBrowser
{
    /** @var list<string> */
    public const array CHROMIUM_ARGUMENTS = ['--window-size=1280,900'];

    private static ?ChromiumBrowser $browser = null;

    public static function start(): void
    {
        if (self::$browser !== null) {
            if (!self::$browser->isRunning()) {
                throw new CdpException('The shared Chromium browser is not running.');
            }
            return;
        }
        self::$browser = ChromiumBrowser::launch(self::CHROMIUM_ARGUMENTS);
    }

    public static function browser(): ChromiumBrowser
    {
        self::start();
        return self::$browser
            ?? throw new CdpException('The shared Chromium browser is not running.');
    }

    public static function isRunning(): bool
    {
        return self::$browser !== null && self::$browser->isRunning();
    }

    /**
     * Closes every page target and clears browser-level state while keeping
     * the shared browser process alive for the next test.
     */
    public static function cleanupPages(): void
    {
        $browser = self::$browser;
        if ($browser === null || !$browser->isRunning()) {
            return;
        }
        $browser->closePages();
        $browser->sendCommand('Browser.resetPermissions');
        $browser->clearEvents();
    }

    public static function close(): void
    {
        try {
            self::$browser?->close();
        } finally {
            self::$browser = null;
        }
    }
}
