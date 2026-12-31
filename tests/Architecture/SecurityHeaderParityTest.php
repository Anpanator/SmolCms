<?php
declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use SmolCms\Service\Core\Startup\SetSecurityHeadersStartupAction;
use SmolCms\TestUtils\SimpleTestCase;

/**
 * The security headers are defined twice: in the nginx snippet for responses
 * nginx delivers itself and in SetSecurityHeadersStartupAction for deployments
 * where PHP's headers reach the client. Both lists must stay identical.
 */
class SecurityHeaderParityTest extends SimpleTestCase
{
    private const string SNIPPET_FILE = ROOT_DIR . '/docker/nginx-security-headers.conf';
    private const string INCLUDE_DIRECTIVE = 'include nginx-security-headers.conf;';
    private const string SNIPPET_LINE_PATTERN = '~^add_header\s+(?<name>\S+)\s+"(?<value>[^"]*)"\s+always;$~';
    private const string HEADER_LINE_PATTERN = '~^(?<name>[^:]+): (?<value>.+)$~';

    private const array NGINX_CONFIGURATIONS = [
        'docker' => ROOT_DIR . '/docker/nginx.conf',
        'reference' => ROOT_DIR . '/private/references/nginx.conf',
    ];

    /** @var array<string, mixed> */
    private array $originalServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalServer = $_SERVER;
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['SERVER_PORT']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        parent::tearDown();
    }

    public function testSnippetDefinesTheSecurityHeadersOnEveryResponseCode(): void
    {
        self::assertSame([
            'Cross-Origin-Resource-Policy' => 'same-site',
            'Content-Security-Policy' => "default-src 'self'; base-uri 'none'; form-action 'self'; "
                . "frame-ancestors 'none'; img-src 'self' data:; object-src 'none'; "
                . "script-src 'self'; style-src 'self'; connect-src 'self'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'X-Frame-Options' => 'DENY',
        ], $this->snippetHeaders());
    }

    public function testPhpStartupActionEmitsTheSnippetHeadersVerbatim(): void
    {
        $emittedHeaders = [];
        $action = new SetSecurityHeadersStartupAction(
            headerEmitter: static function (string $header) use (&$emittedHeaders): void {
                $emittedHeaders[] = $header;
            },
        );

        $action->runAction();

        self::assertSame($this->snippetHeaders(), $this->splitHeaderLines($emittedHeaders));
    }

    public function testNginxConfigurationsIncludeTheSnippetWhereNginxOwnsTheHeaders(): void
    {
        foreach (self::NGINX_CONFIGURATIONS as $name => $path) {
            $configuration = $this->withoutComments($this->readFile($path));
            $serverBlock = $this->block($configuration, 'server {');
            $serverLevel = $this->withoutBlocks($serverBlock, 'location');

            self::assertSame(4, substr_count($configuration, self::INCLUDE_DIRECTIVE), "$name: snippet include count");
            self::assertStringContainsString(self::INCLUDE_DIRECTIVE, $serverLevel, "$name: server level");
            self::assertStringContainsString(
                self::INCLUDE_DIRECTIVE,
                $this->block($serverBlock, 'location /public/ {'),
                "$name: /public/ location",
            );
            self::assertStringContainsString(
                self::INCLUDE_DIRECTIVE,
                $this->locationBlock($serverBlock, 'location ~ "^/public/img/thumb/'),
                "$name: static thumbnail location",
            );
            self::assertStringContainsString(
                self::INCLUDE_DIRECTIVE,
                $this->locationBlock($serverBlock, 'location ~ "^/public/(?:js|css)/'),
                "$name: versioned asset location",
            );

            foreach (array_keys($this->snippetHeaders()) as $headerName) {
                self::assertStringNotContainsString(
                    "add_header $headerName ",
                    $configuration,
                    "$name: $headerName belongs in the snippet",
                );
                self::assertStringContainsString(
                    "fastcgi_hide_header $headerName;",
                    $serverLevel,
                    "$name: the PHP copy of $headerName must be hidden",
                );
            }
        }
    }

    /** @return array<string, string> */
    private function snippetHeaders(): array
    {
        $headers = [];
        foreach ($this->readFile(self::SNIPPET_FILE) |> explode("\n", ?) as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            self::assertSame(1, preg_match(self::SNIPPET_LINE_PATTERN, $line, $match), "Unexpected snippet line: $line");
            $headers[$match['name']] = $match['value'];
        }
        return $headers;
    }

    /**
     * @param list<string> $headerLines
     * @return array<string, string>
     */
    private function splitHeaderLines(array $headerLines): array
    {
        $headers = [];
        foreach ($headerLines as $line) {
            self::assertSame(1, preg_match(self::HEADER_LINE_PATTERN, $line, $match), "Unexpected header line: $line");
            $headers[$match['name']] = $match['value'];
        }
        return $headers;
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents, $path);
        return $contents;
    }

    private function withoutComments(string $configuration): string
    {
        $withoutComments = preg_replace('~^[ \t]*#.*$~m', '', $configuration);
        self::assertNotNull($withoutComments);
        return $withoutComments;
    }

    /** @return string The body of the brace block that follows the first occurrence of the marker */
    private function block(string $configuration, string $marker): string
    {
        $markerPosition = strpos($configuration, $marker);
        self::assertNotFalse($markerPosition, "Missing: $marker");
        $open = strpos($configuration, '{', $markerPosition);
        self::assertNotFalse($open, "Missing block after: $marker");
        $close = $this->closingBrace($configuration, $open);
        return substr($configuration, $open + 1, $close - $open - 1);
    }

    /** @return string The block without the nested brace blocks that follow the keyword */
    private function withoutBlocks(string $block, string $keyword): string
    {
        $result = '';
        $offset = 0;
        $pattern = '~\b' . preg_quote($keyword, '~') . '\b[^{]*\{~';
        while (preg_match($pattern, $block, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $open = $match[0][1] + strlen($match[0][0]) - 1;
            $result .= substr($block, $offset, $match[0][1] - $offset);
            $offset = $this->closingBrace($block, $open) + 1;
        }
        return $result . substr($block, $offset);
    }

    private function locationBlock(string $configuration, string $locationPrefix): string
    {
        $pattern = '~' . preg_quote($locationPrefix, '~') . '[^\n]*\{~';
        self::assertSame(
            1,
            preg_match($pattern, $configuration, $match, PREG_OFFSET_CAPTURE),
            "Missing location: $locationPrefix",
        );
        $open = $match[0][1] + strlen($match[0][0]) - 1;
        return substr($configuration, $open + 1, $this->closingBrace($configuration, $open) - $open - 1);
    }

    private function closingBrace(string $text, int $open): int
    {
        $depth = 0;
        for ($position = $open, $length = strlen($text); $position < $length; $position++) {
            if ($text[$position] === '{') {
                $depth++;
            } elseif ($text[$position] === '}' && --$depth === 0) {
                return $position;
            }
        }
        self::fail('Unbalanced braces in configuration');
    }
}
