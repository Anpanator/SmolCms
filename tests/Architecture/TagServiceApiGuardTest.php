<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SmolCms\Service\Tag\TagService;
use SmolCms\TestUtils\SimpleTestCase;

class TagServiceApiGuardTest extends SimpleTestCase
{
    public function testRemovedAliasesAndNormalizationWrappersAreAbsentAndUnreferenced(): void
    {
        $reflection = new ReflectionClass(TagService::class);
        $removedMethods = [
            'normalizeName',
            'normalizeTagName',
            'normalizeCategoryName',
            'addTagsToImage',
            'deleteTagByName',
            'attachTagToImage',
            'detachTagFromImage',
            'addTagsToImageWithChanges',
            'removeTagFromImage',
            'countTagsForImage',
            'detachAllFromImage',
            'getTagsForImage',
            'suggestTags',
            'suggestTagNames',
            'browseTags',
            'getMostUsedTags',
            'getTagSummariesByIds',
            'getTopTagsForImages',
        ];
        foreach ($removedMethods as $method) {
            self::assertFalse($reflection->hasMethod($method), "TagService::$method must not exist.");
        }

        $forbiddenReferences = [
            'TagService::normalizeName',
            'TagService::normalizeTagName',
            'TagService::normalizeCategoryName',
            'TagService::BROWSE_PER_PAGE',
            '->addTagsToImage(',
            '->deleteTagByName(',
            '->suggestTags(',
        ];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            ROOT_DIR . '/src',
            FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            foreach ($forbiddenReferences as $reference) {
                self::assertStringNotContainsString(
                    $reference,
                    $source,
                    "{$file->getPathname()} still references removed TagService API $reference.",
                );
            }
        }
    }
}
