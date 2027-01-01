<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SmolCms\TestUtils\SimpleTestCase;
use SplFileInfo;

class RequestInputBoundaryTest extends SimpleTestCase
{
    private const array FORBIDDEN_VARIABLES = [
        '$_GET',
        '$_POST',
        '$_COOKIE',
        '$_FILES',
        '$_SERVER',
        '$_REQUEST',
    ];

    public function testProductionCodeReadsRequestSuperglobalsOnlyThroughRequestInput(): void
    {
        $allowedPath = ROOT_DIR . '/src/Service/Core/RequestInput.php';
        $violations = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(ROOT_DIR . '/src'),
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if ($path === $allowedPath) {
                continue;
            }
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            foreach (token_get_all($contents) as $token) {
                if (!is_array($token) || $token[0] !== T_VARIABLE) {
                    continue;
                }
                if (in_array($token[1], self::FORBIDDEN_VARIABLES, true)) {
                    $violations[] = $path . ':' . $token[2] . ' uses ' . $token[1];
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            "Request input must pass through RequestInput:\n" . implode("\n", $violations),
        );
    }
}
