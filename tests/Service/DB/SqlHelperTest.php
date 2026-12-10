<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use SmolCms\Service\DB\SqlHelper;
use SmolCms\TestUtils\SimpleTestCase;

class SqlHelperTest extends SimpleTestCase
{
    public function testEscapeLikePatternEscapesEveryWildcardAndTheEscapeCharacter(): void
    {
        self::assertSame('plain text', SqlHelper::escapeLikePattern('plain text'));
        self::assertSame('100\\%', SqlHelper::escapeLikePattern('100%'));
        self::assertSame('a\\_b', SqlHelper::escapeLikePattern('a_b'));
        self::assertSame('a\\\\b', SqlHelper::escapeLikePattern('a\\b'));
        self::assertSame('\\\\\\%\\_', SqlHelper::escapeLikePattern('\\%_'));
    }

    public function testQuoteIdentifierDoublesEmbeddedDoubleQuotes(): void
    {
        self::assertSame('"user"', SqlHelper::quoteIdentifier('user'));
        self::assertSame('"weird""name"', SqlHelper::quoteIdentifier('weird"name'));
        self::assertSame('""', SqlHelper::quoteIdentifier(''));
    }
}
