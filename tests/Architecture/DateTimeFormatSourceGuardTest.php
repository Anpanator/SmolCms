<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SmolCms\TestUtils\SimpleTestCase;
use SplFileInfo;

class DateTimeFormatSourceGuardTest extends SimpleTestCase
{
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
