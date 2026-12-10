<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use DateTime;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\TestUtils\SimpleTestCase;
use SplFileInfo;

class DateTimeFormatTest extends SimpleTestCase
{
    public function testSqlFormatRendersTheCanonicalDateTimeShape(): void
    {
        $date = new DateTime('2024-02-03 04:05:06');

        self::assertSame('2024-02-03 04:05:06', $date->format(DateTimeFormat::SQL));
    }

    public function testApplicationTimezoneIsPinnedExplicitly(): void
    {
        self::assertTrue(defined('APP_TIMEZONE'));
        self::assertSame('UTC', APP_TIMEZONE);
        self::assertSame(APP_TIMEZONE, date_default_timezone_get());
    }

    public function testSourceUsesTheSharedConstantInsteadOfTheFormatLiteral(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(ROOT_DIR . '/src'),
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if ($path === ROOT_DIR . '/src/Data/Constant/DateTimeFormat.php') {
                continue;
            }
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'Y-m-d H:i:s',
                $contents,
                "$path must use DateTimeFormat::SQL instead of a format literal.",
            );
        }
    }
}
