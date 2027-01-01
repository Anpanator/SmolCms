<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core;

use SmolCms\Service\Core\RequestInput;
use SmolCms\TestUtils\SimpleTestCase;

class RequestInputTest extends SimpleTestCase
{
    public function testExplicitValuesAreReturnedWithoutTouchingGlobals(): void
    {
        $requestInput = new RequestInput(
            server: ['HTTP_HOST' => 'explicit.example'],
            cookies: ['session' => 'cookie-value'],
            queryParameters: ['page' => '2'],
            postParameters: ['name' => 'Ada'],
            files: ['upload' => ['name' => 'file.txt']],
        );

        self::assertSame(['HTTP_HOST' => 'explicit.example'], $requestInput->getServer());
        self::assertSame(['session' => 'cookie-value'], $requestInput->getCookies());
        self::assertSame('cookie-value', $requestInput->getCookie('session'));
        self::assertTrue($requestInput->hasCookie('session'));
        self::assertNull($requestInput->getCookie('missing'));
        self::assertFalse($requestInput->hasCookie('missing'));
        self::assertSame(['page' => '2'], $requestInput->getQueryParameters());
        self::assertSame(['name' => 'Ada'], $requestInput->getPostParameters());
        self::assertSame(['upload' => ['name' => 'file.txt']], $requestInput->getFiles());
    }

    public function testConstructorSnapshotsGlobalsOnce(): void
    {
        $originalServer = $_SERVER;
        $originalCookies = $_COOKIE;
        $originalQuery = $_GET;
        $originalPost = $_POST;
        $originalFiles = $_FILES;
        try {
            $_SERVER = ['REQUEST_METHOD' => 'POST'];
            $_COOKIE = ['session' => 'original'];
            $_GET = ['q' => 'original'];
            $_POST = ['field' => 'original'];
            $_FILES = ['upload' => ['name' => 'original.txt']];

            $requestInput = new RequestInput();

            $_SERVER = ['REQUEST_METHOD' => 'GET'];
            $_COOKIE = ['session' => 'changed'];
            $_GET = ['q' => 'changed'];
            $_POST = ['field' => 'changed'];
            $_FILES = ['upload' => ['name' => 'changed.txt']];

            self::assertSame(['REQUEST_METHOD' => 'POST'], $requestInput->getServer());
            self::assertSame('original', $requestInput->getCookie('session'));
            self::assertSame(['q' => 'original'], $requestInput->getQueryParameters());
            self::assertSame(['field' => 'original'], $requestInput->getPostParameters());
            self::assertSame(['upload' => ['name' => 'original.txt']], $requestInput->getFiles());
        } finally {
            $_SERVER = $originalServer;
            $_COOKIE = $originalCookies;
            $_GET = $originalQuery;
            $_POST = $originalPost;
            $_FILES = $originalFiles;
        }
    }

    public function testCookieMutationAndReplacementUpdateTheSnapshot(): void
    {
        $requestInput = new RequestInput(server: [], cookies: []);

        $requestInput->setCookie('session', 'abc');
        self::assertSame('abc', $requestInput->getCookie('session'));
        self::assertTrue($requestInput->hasCookie('session'));

        $requestInput->removeCookie('session');
        self::assertNull($requestInput->getCookie('session'));
        self::assertFalse($requestInput->hasCookie('session'));

        $requestInput->setCookies(['theme' => 'dark']);
        self::assertSame(['theme' => 'dark'], $requestInput->getCookies());

        $requestInput->replace(
            server: ['HTTP_HOST' => 'next.example'],
            cookies: ['session' => 'next'],
            queryParameters: ['q' => 'next'],
            postParameters: ['field' => 'next'],
            files: ['upload' => ['name' => 'next.txt']],
        );

        self::assertSame(['HTTP_HOST' => 'next.example'], $requestInput->getServer());
        self::assertSame(['session' => 'next'], $requestInput->getCookies());
        self::assertSame(['q' => 'next'], $requestInput->getQueryParameters());
        self::assertSame(['field' => 'next'], $requestInput->getPostParameters());
        self::assertSame(['upload' => ['name' => 'next.txt']], $requestInput->getFiles());
    }

    public function testHasCookieIgnoresNullValuesLikeIsset(): void
    {
        $requestInput = new RequestInput(server: [], cookies: ['session' => null]);

        self::assertFalse($requestInput->hasCookie('session'));
        self::assertNull($requestInput->getCookie('session'));
    }
}
