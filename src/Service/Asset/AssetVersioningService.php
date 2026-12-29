<?php

declare(strict_types=1);

namespace SmolCms\Service\Asset;

use RuntimeException;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\File\FileSystemAccessService;

readonly class AssetVersioningService
{
    private const string HTML_SHELL_FILE = ROOT_DIR . '/private/assets/index.html';
    private const string JAVASCRIPT_DIRECTORY = ROOT_DIR . '/public/js';
    private const string CSS_DIRECTORY = ROOT_DIR . '/public/css';

    private const string HTML_TAG_PATTERN = '~<script\b[^>]*>|<link\b[^>]*>~i';
    private const string JAVASCRIPT_DECLARATION_PATTERN = '~(?<![\w$.])\b(?:'
        . 'import\s*(?<sidequote>[\'"])(?<sidecontent>[^\'"]*)\k<sidequote>'
        . '|(?:import(?=\s*[{*]|\s+[A-Za-z_$])|export(?=\s*[{*]))'
        . '(?:(?!;).)*?\bfrom\s*(?<fromquote>[\'"])(?<fromcontent>[^\'"]*)\k<fromquote>'
        . ')~si';
    private const string CSS_IMPORT_STRING_PATTERN = '~@import\s*(?:"(?<dq>[^"]*)"|\'(?<sq>[^\']*)\')~i';
    private const string CSS_URL_PATTERN = '~url\(\s*(?:"(?<udq>[^"]*)"|\'(?<usq>[^\']*)\'|(?<uuq>[^)\s]+))\s*\)~i';

    public function __construct(
        private FileSystemAccessService $fileSystemAccessService,
        private DeployedCommitHash $deployedCommitHash,
        private string $htmlShellFile = self::HTML_SHELL_FILE,
        private string $javascriptDirectory = self::JAVASCRIPT_DIRECTORY,
        private string $cssDirectory = self::CSS_DIRECTORY,
    ) {
    }

    /**
     * @return array{enabled: bool, filesUpdated: int, urlsVersioned: int}
     */
    public function versionAssets(): array
    {
        $hash = $this->deployedCommitHash->getHash();
        if ($hash === null) {
            return [
                'enabled' => false,
                'filesUpdated' => 0,
                'urlsVersioned' => 0,
            ];
        }

        $filesUpdated = 0;
        $urlsVersioned = 0;

        $shellResult = $this->versionAssetFile(
            $this->htmlShellFile,
            $hash,
            $this->rewriteHtml(...),
        );
        $filesUpdated += $shellResult['updated'] ? 1 : 0;
        $urlsVersioned += $shellResult['count'];

        foreach ($this->listAssetFiles($this->javascriptDirectory, '.js') as $javascriptFile) {
            $result = $this->versionAssetFile($javascriptFile, $hash, $this->rewriteJavaScript(...));
            $filesUpdated += $result['updated'] ? 1 : 0;
            $urlsVersioned += $result['count'];
        }

        foreach ($this->listAssetFiles($this->cssDirectory, '.css') as $cssFile) {
            $result = $this->versionAssetFile($cssFile, $hash, $this->rewriteCss(...));
            $filesUpdated += $result['updated'] ? 1 : 0;
            $urlsVersioned += $result['count'];
        }

        return [
            'enabled' => true,
            'filesUpdated' => $filesUpdated,
            'urlsVersioned' => $urlsVersioned,
        ];
    }

    public function versionHtml(string $html, string $hash): string
    {
        $resolvedHash = (new DeployedCommitHash($hash))->getHash();
        if ($resolvedHash === null) {
            return $html;
        }

        return $this->rewriteHtml($html, $resolvedHash)['content'];
    }

    public function versionJavaScript(string $javascript, string $hash): string
    {
        $resolvedHash = (new DeployedCommitHash($hash))->getHash();
        if ($resolvedHash === null) {
            return $javascript;
        }

        return $this->rewriteJavaScript($javascript, $resolvedHash)['content'];
    }

    public function versionCss(string $css, string $hash): string
    {
        $resolvedHash = (new DeployedCommitHash($hash))->getHash();
        if ($resolvedHash === null) {
            return $css;
        }

        return $this->rewriteCss($css, $resolvedHash)['content'];
    }

    /**
     * @param callable(string, string): array{content: string, count: int} $rewriter
     * @return array{updated: bool, count: int}
     */
    private function versionAssetFile(string $path, string $hash, callable $rewriter): array
    {
        $source = $this->fileSystemAccessService->readFile($path);
        $result = $rewriter($source, $hash);
        $updated = $result['content'] !== $source;
        if ($updated) {
            $this->fileSystemAccessService->writeFile($path, $result['content']);
        }

        return [
            'updated' => $updated,
            'count' => $result['count'],
        ];
    }

    /**
     * @return list<string>
     */
    private function listAssetFiles(string $directory, string $extension): array
    {
        $files = [];
        foreach ($this->fileSystemAccessService->listFiles($directory) as $file) {
            if (str_ends_with($file, $extension)) {
                $files[] = $directory . '/' . $file;
            }
        }
        foreach ($this->fileSystemAccessService->listDirectories($directory) as $subdirectory) {
            $files = [
                ...$files,
                ...$this->listAssetFiles($directory . '/' . $subdirectory, $extension),
            ];
        }

        return $files;
    }

    /**
     * @return array{content: string, count: int}
     */
    private function rewriteHtml(string $html, string $hash): array
    {
        $count = 0;
        $updatedHtml = preg_replace_callback(
            self::HTML_TAG_PATTERN,
            function (array $matches) use ($hash, &$count): string {
                $tag = $matches[0];
                if (preg_match('~^<script\b~i', $tag) === 1) {
                    return $this->rewriteHtmlAttribute(
                        $tag,
                        'src',
                        ['/public/js/'],
                        ['.js'],
                        $hash,
                        $count,
                    );
                }
                if (preg_match('~^<link\b~i', $tag) === 1) {
                    return $this->rewriteHtmlAttribute(
                        $tag,
                        'href',
                        ['/public/css/'],
                        ['.css'],
                        $hash,
                        $count,
                    );
                }

                return $tag;
            },
            $html,
        );
        if ($updatedHtml === null) {
            throw new RuntimeException('Could not version HTML asset URLs.');
        }

        return [
            'content' => $updatedHtml,
            'count' => $count,
        ];
    }

    /**
     * @param list<string> $localPrefixes
     * @param list<string> $extensions
     */
    private function rewriteHtmlAttribute(
        string $tag,
        string $attributeName,
        array $localPrefixes,
        array $extensions,
        string $hash,
        int &$count,
    ): string {
        $attributePattern = '~(?<prefix>(?:^|\s)' . preg_quote($attributeName, '~')
            . '\s*=\s*)(?<token>"[^"]*"|\'[^\']*\'|[^\s>"\'][^\s>]*)~i';
        $updatedTag = preg_replace_callback(
            $attributePattern,
            function (array $matches) use ($localPrefixes, $extensions, $hash, &$count): string {
                $token = $matches['token'];
                $quote = '';
                if (str_starts_with($token, '"') || str_starts_with($token, "'")) {
                    $quote = $token[0];
                    $value = substr($token, 1, -1);
                } else {
                    $value = $token;
                }

                $versionedValue = $this->versionLocalAssetUrl(
                    $value,
                    $hash,
                    $localPrefixes,
                    $extensions,
                );
                if ($versionedValue !== $value) {
                    $count++;
                }

                return $matches['prefix'] . $quote . $versionedValue . $quote;
            },
            $tag,
        );
        if ($updatedTag === null) {
            throw new RuntimeException("Could not version the HTML $attributeName attribute.");
        }

        return $updatedTag;
    }

    /**
     * @return array{content: string, count: int}
     */
    private function rewriteJavaScript(string $javascript, string $hash): array
    {
        $maskedJavaScript = $this->maskJavaScriptNonCode($javascript);
        preg_match_all(
            self::JAVASCRIPT_DECLARATION_PATTERN,
            $maskedJavaScript,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );

        $replacements = [];
        $count = 0;
        foreach ($matches as $match) {
            if (($match['sidecontent'][0] ?? null) !== null) {
                $this->collectReplacement(
                    $javascript,
                    $match['sidecontent'][0],
                    $match['sidecontent'][1],
                    $hash,
                    ['/public/js/'],
                    ['.js'],
                    $replacements,
                    $count,
                );
                continue;
            }
            if (($match['fromcontent'][0] ?? null) !== null) {
                $this->collectReplacement(
                    $javascript,
                    $match['fromcontent'][0],
                    $match['fromcontent'][1],
                    $hash,
                    ['/public/js/'],
                    ['.js'],
                    $replacements,
                    $count,
                );
            }
        }

        return [
            'content' => $this->applyReplacements($javascript, $replacements),
            'count' => $count,
        ];
    }

    /**
     * @return array{content: string, count: int}
     */
    private function rewriteCss(string $css, string $hash): array
    {
        $maskedCss = $this->maskCssNonCode($css);
        $replacements = [];
        $count = 0;

        preg_match_all(
            self::CSS_IMPORT_STRING_PATTERN,
            $maskedCss,
            $importMatches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );
        foreach ($importMatches as $match) {
            $this->collectCssMatch(
                $css,
                $match,
                ['dq', 'sq'],
                ['/public/css/'],
                ['.css'],
                $hash,
                $replacements,
                $count,
            );
        }

        preg_match_all(
            self::CSS_URL_PATTERN,
            $maskedCss,
            $urlMatches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );
        foreach ($urlMatches as $match) {
            $this->collectCssMatch(
                $css,
                $match,
                ['udq', 'usq', 'uuq'],
                ['/public/css/', '/public/js/'],
                ['.css', '.js'],
                $hash,
                $replacements,
                $count,
            );
        }

        return [
            'content' => $this->applyReplacements($css, $replacements),
            'count' => $count,
        ];
    }

    /**
     * @param array<string, array{0: string|null, 1: int}> $match
     * @param list<string> $groupNames
     * @param list<string> $localPrefixes
     * @param list<string> $extensions
     */
    private function collectCssMatch(
        string $source,
        array $match,
        array $groupNames,
        array $localPrefixes,
        array $extensions,
        string $hash,
        array &$replacements,
        int &$count,
    ): void {
        foreach ($groupNames as $groupName) {
            $value = $match[$groupName][0] ?? null;
            if ($value === null) {
                continue;
            }

            $this->collectReplacement(
                $source,
                $value,
                $match[$groupName][1],
                $hash,
                $localPrefixes,
                $extensions,
                $replacements,
                $count,
            );

            return;
        }
    }

    /**
     * @param list<string> $localPrefixes
     * @param list<string> $extensions
     * @param array<string, array{offset: int, length: int, replacement: string}> $replacements
     */
    private function collectReplacement(
        string $source,
        string $maskedValue,
        int $offset,
        string $hash,
        array $localPrefixes,
        array $extensions,
        array &$replacements,
        int &$count,
    ): void {
        $key = $offset . ':' . strlen($maskedValue);
        if (isset($replacements[$key])) {
            return;
        }

        $originalValue = substr($source, $offset, strlen($maskedValue));
        $versionedValue = $this->versionLocalAssetUrl(
            $originalValue,
            $hash,
            $localPrefixes,
            $extensions,
        );
        if ($versionedValue === $originalValue) {
            return;
        }

        $replacements[$key] = [
            'offset' => $offset,
            'length' => strlen($maskedValue),
            'replacement' => $versionedValue,
        ];
        $count++;
    }

    /**
     * @param array<string, array{offset: int, length: int, replacement: string}> $replacements
     */
    private function applyReplacements(string $source, array $replacements): string
    {
        $replacements = array_values($replacements);
        usort(
            $replacements,
            static fn(array $first, array $second): int => $second['offset'] <=> $first['offset'],
        );

        $updated = $source;
        foreach ($replacements as $replacement) {
            $updated = substr_replace(
                $updated,
                $replacement['replacement'],
                $replacement['offset'],
                $replacement['length'],
            );
        }

        return $updated;
    }

    /**
     * @param list<string> $localPrefixes
     * @param list<string> $extensions
     */
    private function versionLocalAssetUrl(
        string $url,
        string $hash,
        array $localPrefixes,
        array $extensions,
    ): string {
        [$path, $query, $fragment] = $this->splitUrl($url);
        if (!$this->isLocalAssetPath($path, $localPrefixes, $extensions)) {
            return $url;
        }

        $updatedUrl = $path . '?' . $this->upsertVersionParameter($query ?? '', $hash);
        if ($fragment !== null) {
            $updatedUrl .= '#' . $fragment;
        }

        return $updatedUrl;
    }

    /**
     * @param list<string> $localPrefixes
     * @param list<string> $extensions
     */
    private function isLocalAssetPath(string $path, array $localPrefixes, array $extensions): bool
    {
        if ($path === '' || str_contains($path, "\0")) {
            return false;
        }
        if (
            str_starts_with($path, '//')
            || preg_match('~^[a-z][a-z0-9+.-]*:~i', $path) === 1
        ) {
            return false;
        }

        $isRelative = str_starts_with($path, './') || str_starts_with($path, '../');
        $hasLocalPrefix = array_any(
            $localPrefixes,
            static fn(string $prefix): bool => str_starts_with($path, $prefix),
        );
        if (!$isRelative && !$hasLocalPrefix) {
            return false;
        }

        return array_any(
            $extensions,
            static fn(string $extension): bool => str_ends_with($path, $extension),
        );
    }

    /**
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    private function splitUrl(string $url): array
    {
        $fragment = null;
        $fragmentPosition = strpos($url, '#');
        if ($fragmentPosition !== false) {
            $fragment = substr($url, $fragmentPosition + 1);
            $url = substr($url, 0, $fragmentPosition);
        }

        $query = null;
        $queryPosition = strpos($url, '?');
        if ($queryPosition !== false) {
            $query = substr($url, $queryPosition + 1);
            $url = substr($url, 0, $queryPosition);
        }

        return [$url, $query, $fragment];
    }

    private function upsertVersionParameter(string $query, string $hash): string
    {
        $segments = $query === '' ? [] : explode('&', $query);
        $updatedSegments = [];
        $versionWritten = false;
        foreach ($segments as $segment) {
            $name = explode('=', $segment, 2)[0];
            if ($name === 'v') {
                if (!$versionWritten) {
                    $updatedSegments[] = 'v=' . $hash;
                    $versionWritten = true;
                }
                continue;
            }
            $updatedSegments[] = $segment;
        }
        if (!$versionWritten) {
            $updatedSegments[] = 'v=' . $hash;
        }

        return implode('&', $updatedSegments);
    }

    private function maskJavaScriptNonCode(string $javascript): string
    {
        $length = strlen($javascript);
        $masked = $javascript;
        $position = 0;
        while ($position < $length) {
            $character = $javascript[$position];
            $next = $position + 1 < $length ? $javascript[$position + 1] : null;
            if ($character === '/' && $next === '/') {
                $end = $position + 2;
                while ($end < $length && $javascript[$end] !== "\n" && $javascript[$end] !== "\r") {
                    $end++;
                }
                $this->blankRange($masked, $position, $end);
                $position = $end;
                continue;
            }
            if ($character === '/' && $next === '*') {
                $closing = strpos($javascript, '*/', $position + 2);
                $end = $closing === false ? $length : $closing + 2;
                $this->blankRange($masked, $position, $end);
                $position = $end;
                continue;
            }
            if ($character === "'" || $character === '"') {
                $end = $this->scanQuotedString($javascript, $position, $character);
                $innerEnd = $end <= $length && substr($javascript, $end - 1, 1) === $character ? $end - 1 : $end;
                $this->blankRange($masked, $position + 1, $innerEnd);
                $position = $end;
                continue;
            }
            if ($character === '`') {
                $end = $this->findTemplateEnd($javascript, $position);
                $this->blankRange($masked, $position, $end);
                $position = $end;
                continue;
            }
            $position++;
        }

        return $masked;
    }

    private function maskCssNonCode(string $css): string
    {
        $length = strlen($css);
        $masked = $css;
        $position = 0;
        while ($position < $length) {
            $character = $css[$position];
            $next = $position + 1 < $length ? $css[$position + 1] : null;
            if ($character === '/' && $next === '*') {
                $closing = strpos($css, '*/', $position + 2);
                $end = $closing === false ? $length : $closing + 2;
                $this->blankRange($masked, $position, $end);
                $position = $end;
                continue;
            }
            if ($character === "'" || $character === '"') {
                $end = $this->scanQuotedString($css, $position, $character);
                $innerEnd = $end <= $length && substr($css, $end - 1, 1) === $character ? $end - 1 : $end;
                $this->blankRange($masked, $position + 1, $innerEnd);
                $position = $end;
                continue;
            }
            $position++;
        }

        return $masked;
    }

    private function scanQuotedString(string $source, int $start, string $quote): int
    {
        $length = strlen($source);
        $position = $start + 1;
        while ($position < $length) {
            if ($source[$position] === '\\') {
                $position += 2;
                continue;
            }
            if ($source[$position] === $quote) {
                return $position + 1;
            }
            $position++;
        }

        return $length;
    }

    private function findTemplateEnd(string $source, int $start): int
    {
        $length = strlen($source);
        $position = $start + 1;
        while ($position < $length) {
            $character = $source[$position];
            if ($character === '\\') {
                $position += 2;
                continue;
            }
            if ($character === '`') {
                return $position + 1;
            }
            if ($character === '$' && $position + 1 < $length && $source[$position + 1] === '{') {
                $position = $this->findBalancedBraceEnd($source, $position + 2);
                continue;
            }
            $position++;
        }

        return $length;
    }

    private function findBalancedBraceEnd(string $source, int $start): int
    {
        $length = strlen($source);
        $depth = 1;
        $position = $start;
        while ($position < $length) {
            $character = $source[$position];
            $next = $position + 1 < $length ? $source[$position + 1] : null;
            if ($character === "'" || $character === '"') {
                $position = $this->scanQuotedString($source, $position, $character);
                continue;
            }
            if ($character === '`') {
                $position = $this->findTemplateEnd($source, $position);
                continue;
            }
            if ($character === '/' && $next === '/') {
                $position += 2;
                while ($position < $length && $source[$position] !== "\n" && $source[$position] !== "\r") {
                    $position++;
                }
                continue;
            }
            if ($character === '/' && $next === '*') {
                $closing = strpos($source, '*/', $position + 2);
                $position = $closing === false ? $length : $closing + 2;
                continue;
            }
            if ($character === '{') {
                $depth++;
            } elseif ($character === '}') {
                $depth--;
                if ($depth === 0) {
                    return $position + 1;
                }
            }
            $position++;
        }

        return $length;
    }

    private function blankRange(string &$text, int $start, int $end): void
    {
        if ($end <= $start) {
            return;
        }
        $text = substr_replace($text, str_repeat(' ', $end - $start), $start, $end - $start);
    }
}
