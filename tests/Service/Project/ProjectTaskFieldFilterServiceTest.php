<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Project;

use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\Project\ProjectTaskFieldFilterService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\UserFixtureTrait;

class ProjectTaskFieldFilterServiceTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use UserFixtureTrait;

    #[Autowire]
    private ProjectTaskFieldFilterService $filterService;

    public function testNormalizeAcceptsIntegerAndLeadingZeroFieldKeys(): void
    {
        $owner = $this->createUserFixture('field-filter-owner', 'Field Filter User');
        $fixture = $this->createProjectFixture($owner->getId(), 'FFL');
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $field = $this->createTaskFieldFixture($projectId, 'Summary', ProjectFieldType::TEXT);
        $fieldId = IdTestUtils::requireId($field->getId());
        $expected = [['fieldId' => $fieldId, 'fieldType' => 'text', 'value' => 'value']];

        self::assertSame($expected, $this->filterService->normalize($projectId, [$fieldId => 'value']));
        self::assertSame(
            $expected,
            $this->filterService->normalize($projectId, ['000' . $fieldId => 'value']),
        );
    }

    public function testNormalizeRejectsOverflowWhitespaceAndNonPositiveFieldKeys(): void
    {
        $owner = $this->createUserFixture('field-filter-invalid-owner', 'Field Filter User');
        $fixture = $this->createProjectFixture($owner->getId(), 'FFI');
        $projectId = IdTestUtils::requireId($fixture['project']->getId());
        $field = $this->createTaskFieldFixture($projectId, 'Summary', ProjectFieldType::TEXT);
        $fieldId = IdTestUtils::requireId($field->getId());
        $maximum = (string)PHP_INT_MAX;
        $overflow = str_repeat('9', strlen($maximum) + 1);

        foreach ([
            $overflow,
            substr($maximum, 0, -1) . '8',
            ' ' . $fieldId,
            $fieldId . ' ',
            '0',
            '000',
            '-1',
        ] as $invalidFieldId) {
            try {
                $this->filterService->normalize($projectId, [$invalidFieldId => 'value']);
                self::fail('Expected invalid field key to be rejected: ' . var_export($invalidFieldId, true));
            } catch (BadRequestException $exception) {
                self::assertSame(
                    'Field filters must use positive integer field IDs.',
                    $exception->getMessage(),
                );
            }
        }
    }
}
