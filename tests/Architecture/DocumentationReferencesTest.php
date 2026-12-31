<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use SmolCms\TestUtils\SimpleTestCase;

class DocumentationReferencesTest extends SimpleTestCase
{
    public function testReadmeIncludesEveryTopLevelDocument(): void
    {
        $root = dirname(__DIR__, 2);
        $readme = $this->readFile($root . '/README.adoc');
        $includeCount = preg_match_all('/include::([^\[]+)\[/', $readme, $matches);
        self::assertIsInt($includeCount);
        self::assertGreaterThan(0, $includeCount);

        foreach ($matches[1] as $includePath) {
            self::assertFileExists($root . '/' . $includePath, "README include is missing: $includePath");
        }

        $included = array_flip($matches[1]);
        foreach (glob($root . '/docs/*.adoc') ?: [] as $document) {
            $relativePath = substr($document, strlen($root) + 1);
            self::assertArrayHasKey(
                $relativePath,
                $included,
                "Top-level documentation must be included by README.adoc: $relativePath",
            );
        }
    }

    public function testCrossReferencesResolveWithinDocumentation(): void
    {
        $root = dirname(__DIR__, 2);
        $documents = $this->documentPaths($root);
        $anchors = $this->collectAnchors($documents);

        $referenceCount = 0;
        foreach ($documents as $document) {
            $contents = $this->stripDelimitedBlocks($this->readFile($document));
            $targets = $this->extractXrefTargets($contents);
            $referenceCount += count($targets);
            foreach ($targets as $target) {
                self::assertArrayHasKey(
                    $target,
                    $anchors,
                    "$document references missing xref <<$target>>",
                );
            }
        }
        self::assertGreaterThan(0, $referenceCount);
    }

    public function testDocumentLinksPointToExistingFiles(): void
    {
        $root = dirname(__DIR__, 2);
        $documents = $this->documentPaths($root);

        $linkCount = 0;
        foreach ($documents as $document) {
            $contents = $this->stripDelimitedBlocks($this->readFile($document));
            $links = $this->extractLinkTargets($contents);
            $linkCount += count($links);
            foreach ($links as $linkPath) {
                $relativeToDocument = dirname($document) . '/' . $linkPath;
                $relativeToRoot = $root . '/' . $linkPath;
                self::assertTrue(
                    file_exists($relativeToDocument) || file_exists($relativeToRoot),
                    "$document links to missing file: $linkPath",
                );
            }
        }
        self::assertGreaterThan(0, $linkCount);
    }

    public function testDelimitedSourceBlocksAreIgnored(): void
    {
        $contents = <<<'ADOC'
== Real heading

----
== Source heading
See <<_source_anchor>>.
link:missing-from-source.adoc[missing]
----

See <<_real_heading>>.
ADOC;

        $visible = $this->stripDelimitedBlocks($contents);
        $anchors = $this->extractAnchors($visible);
        self::assertArrayHasKey('_real_heading', $anchors);
        self::assertArrayNotHasKey('_source_heading', $anchors);
        self::assertSame(['_real_heading'], $this->extractXrefTargets($visible));
        self::assertSame([], $this->extractLinkTargets($visible));
    }

    public function testExplicitHeadingAnchorSuppressesGeneratedId(): void
    {
        $contents = <<<'ADOC'
[#_custom_heading]
=== Shared title

See <<_custom_heading>>.
ADOC;

        $anchors = $this->extractAnchors($this->stripDelimitedBlocks($contents));
        self::assertArrayHasKey('_custom_heading', $anchors);
        self::assertArrayNotHasKey('_shared_title', $anchors);
    }

    public function testHeadingIdsPreserveUnicodeLetters(): void
    {
        $anchors = $this->extractAnchors("== Café & naïve\n");

        self::assertArrayHasKey('_café_naïve', $anchors);
    }

    /** @return list<string> */
    private function documentPaths(string $root): array
    {
        return [
            $root . '/README.adoc',
            ...(glob($root . '/docs/*.adoc') ?: []),
            ...(glob($root . '/docs/api/*.adoc') ?: []),
        ];
    }

    /**
     * @param list<string> $documents
     * @return array<string, true>
     */
    private function collectAnchors(array $documents): array
    {
        $anchors = [];
        foreach ($documents as $document) {
            $contents = $this->stripDelimitedBlocks($this->readFile($document));
            foreach ($this->extractAnchors($contents) as $anchor => $_) {
                $anchors[$anchor] = true;
            }
        }
        return $anchors;
    }

    /**
     * Remove listing, literal, passthrough, and comment blocks so code snippets
     * do not contribute headings, anchors, xrefs, or links.
     */
    private function stripDelimitedBlocks(string $contents): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $contents);
        self::assertIsArray($lines);

        $visible = [];
        $delimiter = null;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (preg_match('/^(-{4,}|\.{4,}|\/{4,}|\+{4,})$/', $trimmed) === 1) {
                if ($delimiter === null) {
                    $delimiter = $trimmed;
                    continue;
                }
                if ($delimiter === $trimmed) {
                    $delimiter = null;
                    continue;
                }
            }
            if ($delimiter === null) {
                $visible[] = $line;
            }
        }
        return implode("\n", $visible);
    }

    /**
     * @return list<string>
     */
    private function extractXrefTargets(string $contents): array
    {
        $matchCount = preg_match_all('/<<([^,>]+)(?:,[^>]*)?>>/', $contents, $matches);
        self::assertIsInt($matchCount);
        return $matches[1];
    }

    /**
     * @return list<string>
     */
    private function extractLinkTargets(string $contents): array
    {
        $matchCount = preg_match_all('/link:([^\[]+)\[/', $contents, $matches);
        self::assertIsInt($matchCount);

        $targets = [];
        foreach ($matches[1] as $linkPath) {
            if (str_contains($linkPath, '://')
                || str_starts_with($linkPath, '#')
                || str_starts_with($linkPath, 'mailto:')) {
                continue;
            }
            $targets[] = $linkPath;
        }
        return $targets;
    }

    /**
     * @return array<string, true>
     */
    private function extractAnchors(string $contents): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $contents);
        self::assertIsArray($lines);

        $anchors = [];
        $explicitHeadingAnchor = false;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (preg_match('/^\[#([^\]]+)\]/', $trimmed, $matches) === 1) {
                $anchors[$matches[1]] = true;
                $explicitHeadingAnchor = true;
                continue;
            }
            if (preg_match('/^=+\s+(.+)$/', $line, $matches) === 1) {
                if (!$explicitHeadingAnchor) {
                    $anchors[$this->headingAnchor($matches[1])] = true;
                }
                $explicitHeadingAnchor = false;
                continue;
            }
            $explicitHeadingAnchor = false;
        }
        return $anchors;
    }

    private function headingAnchor(string $title): string
    {
        $lower = mb_strtolower($title, 'UTF-8');
        $cleaned = preg_replace(
            '/<[^>]+>|&(?:[a-z][a-z]+\d{0,2}|#\d\d\d{0,4}|#x[\da-f][\da-f][\da-f]{0,3});|[^ \p{L}\p{N}\p{M}_.-]+?/u',
            '',
            $lower,
        );
        self::assertIsString($cleaned);
        $separated = preg_replace('/[ _.-]+/u', '_', $cleaned);
        self::assertIsString($separated);
        return '_' . trim($separated, '_');
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        return $contents;
    }
}
