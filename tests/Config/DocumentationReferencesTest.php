<?php

declare(strict_types=1);

namespace SmolCms\Test\Config;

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
            $contents = $this->readFile($document);
            $matchCount = preg_match_all('/<<([^,>]+)(?:,[^>]*)?>>/', $contents, $matches);
            self::assertIsInt($matchCount);
            $referenceCount += $matchCount;
            foreach ($matches[1] as $target) {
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
            $contents = $this->readFile($document);
            $matchCount = preg_match_all('/link:([^\[]+)\[/', $contents, $matches);
            self::assertIsInt($matchCount);
            $linkCount += $matchCount;
            foreach ($matches[1] as $linkPath) {
                if (str_contains($linkPath, '://')
                    || str_starts_with($linkPath, '#')
                    || str_starts_with($linkPath, 'mailto:')) {
                    continue;
                }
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
            $contents = $this->readFile($document);

            $explicitCount = preg_match_all('/^\[#([^\]]+)\]/m', $contents, $explicitMatches);
            self::assertIsInt($explicitCount);
            foreach ($explicitMatches[1] as $anchor) {
                $anchors[$anchor] = true;
            }

            $headingCount = preg_match_all('/^=+\s+(.+)$/m', $contents, $headingMatches);
            self::assertIsInt($headingCount);
            foreach ($headingMatches[1] as $title) {
                $slug = preg_replace('/[^a-z0-9]+/', '_', strtolower($title));
                self::assertIsString($slug);
                $anchors['_' . trim($slug, '_')] = true;
            }
        }
        return $anchors;
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        return $contents;
    }
}
