<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use InvalidArgumentException;

/**
 * Uses the ChromiumBrowser shared across the frontend test group.
 * Each test still creates and closes its own fixture pages through the
 * instance-scoped page lifecycle (for example ChromiumBrowser::closePages()).
 */
trait SharedChromiumBrowserTrait
{
    private static ?ChromiumBrowser $browser = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$browser = SharedChromiumBrowser::browser();
    }

    public static function tearDownAfterClass(): void
    {
        try {
            SharedChromiumBrowser::cleanupPages();
        } finally {
            self::$browser = null;
            parent::tearDownAfterClass();
        }
    }

    protected function tearDown(): void
    {
        try {
            SharedChromiumBrowser::cleanupPages();
        } finally {
            parent::tearDown();
        }
    }

    private static function browser(): ChromiumBrowser
    {
        return self::$browser
            ?? throw new InvalidArgumentException('The shared Chromium fixture browser is not running.');
    }
}
