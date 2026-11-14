<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

use SmolCms\TestUtils\SimpleTestCase;

class AppConfigTest extends SimpleTestCase
{
    public function testDebugModeIsExplicitlyDisabledByDefault(): void
    {
        self::assertTrue(defined('APP_DEBUG'));
        self::assertFalse(APP_DEBUG);
    }

    public function testEntrypointUsesTheApplicationDebugFlagForDisplayErrors(): void
    {
        $appSource = file_get_contents(ROOT_DIR . '/src/app.php');
        self::assertIsString($appSource);
        self::assertStringContainsString("ini_set('display_errors', APP_DEBUG ? '1' : '0');", $appSource);
    }

    public function testExceptionResponsesDoNotReadThePhpDisplayErrorsSetting(): void
    {
        $serviceSource = file_get_contents(ROOT_DIR . '/src/Service/Core/ExceptionResponseService.php');
        self::assertIsString($serviceSource);
        self::assertStringNotContainsString('ini_get', $serviceSource);
        self::assertStringNotContainsString('display_errors', $serviceSource);
        self::assertStringContainsString('return new Response($status);', $serviceSource);
    }
}
