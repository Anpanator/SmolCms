<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use InvalidArgumentException;

/**
 * Shares one ChromiumBrowser across the test methods of a fixture class.
 * Each test still creates and closes its own fixture pages through the
 * instance-scoped page lifecycle (for example ChromiumBrowser::closePages()).
 */
trait SharedChromiumBrowserTrait
{
    private static ?ChromiumBrowser $browser = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$browser = ChromiumBrowser::launch(static::chromiumBrowserArguments());
    }

    public static function tearDownAfterClass(): void
    {
        try {
            self::$browser?->close();
        } finally {
            self::$browser = null;
            parent::tearDownAfterClass();
        }
    }

    /** @return list<string> */
    protected static function chromiumBrowserArguments(): array
    {
        return [];
    }

    private static function browser(): ChromiumBrowser
    {
        return self::$browser
            ?? throw new InvalidArgumentException('The shared Chromium fixture browser is not running.');
    }
}
