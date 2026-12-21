<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskFieldValueTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

    public function testDynamicFieldsAreInheritedValidatedAndRetainedAfterProjectRemoval(): void
    {
        $ownerId = $this->loginTaskUser('fields');
        $first = $this->createProjectFixture($ownerId, 'FLA');
        $second = $this->createProjectFixture($ownerId, 'FLB');
        $third = $this->createProjectFixture($ownerId, 'FLC');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();
        $thirdProjectId = $third['project']->getId();

        $text = $this->createTaskFieldFixture($firstProjectId, 'Summary', ProjectFieldType::TEXT);
        $number = $this->createTaskFieldFixture($firstProjectId, 'Amount', ProjectFieldType::NUMBER, position: 1);
        $date = $this->createTaskFieldFixture($firstProjectId, 'Due', ProjectFieldType::DATE, position: 2);
        $select = $this->createTaskFieldFixture(
            $firstProjectId,
            'Severity',
            ProjectFieldType::SELECT,
            ['Low', 'High'],
            position: 3,
        );
        $checkbox = $this->createTaskFieldFixture(
            $firstProjectId,
            'Approved',
            ProjectFieldType::CHECKBOX,
            required: true,
            position: 4,
        );
        $secondText = $this->createTaskFieldFixture($secondProjectId, 'Customer', ProjectFieldType::TEXT);
        $thirdText = $this->createTaskFieldFixture($thirdProjectId, 'Hidden', ProjectFieldType::TEXT);

        $task = $this->createTaskViaApi('Dynamic task', [$firstProjectId, $secondProjectId], [
            'fieldValues' => [
                $text->getId() => 'Hello',
                $number->getId() => 42,
                $date->getId() => '2026-12-06',
                $select->getId() => 'High',
                $checkbox->getId() => true,
                $secondText->getId() => 'Acme',
            ],
        ]);
        self::assertSame('Hello', $task['fieldValues'][$text->getId()]);
        self::assertSame('42', $task['fieldValues'][$number->getId()]);
        self::assertSame('1', $task['fieldValues'][$checkbox->getId()]);
        self::assertSame('Acme', $task['fieldValues'][$secondText->getId()]);
        self::assertCount(6, $task['availableFields']);
        $approved = $this->findField($task['availableFields'], $checkbox->getId());
        self::assertTrue($approved['required']);
        $severity = $this->findField($task['availableFields'], $select->getId());
        self::assertSame(['Low', 'High'], $severity['options']);

        foreach ([
            [$number->getId() => 'abc'],
            [$date->getId() => '2026-02-30'],
            [$select->getId() => 'Critical'],
            [$checkbox->getId() => 2],
            [$text->getId() => str_repeat('x', 1001)],
            [$thirdText->getId() => 'Not inherited'],
        ] as $invalidFieldValues) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/projects/tasks/' . $task['id'],
                ['revision' => 1, 'fieldValues' => $invalidFieldValues],
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
            self::assertNull($invalid->getContent());
        }

        $removed = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/tasks/' . $task['id'] . '/projects/remove',
            ['projectId' => $firstProjectId],
        );
        self::assertSame(HttpStatus::OK, $removed->getStatus());
        $remaining = $this->decode($removed);
        self::assertSame([$secondText->getId() => 'Acme'], $remaining['fieldValues']);
        self::assertCount(1, $remaining['availableFields']);
        self::assertSame($secondText->getId(), $remaining['availableFields'][0]['id']);
        self::assertArrayNotHasKey($checkbox->getId(), array_column($remaining['availableFields'], 'id', 'id'));
    }

    public function testDuplicateNormalizedFieldKeysUseLastValueOverApi(): void
    {
        $ownerId = $this->loginTaskUser('field-keys');
        $fixture = $this->createProjectFixture($ownerId, 'FKY');
        $projectId = $fixture['project']->getId();
        $text = $this->createTaskFieldFixture($projectId, 'Summary', ProjectFieldType::TEXT);
        $fieldId = IdTestUtils::requireId($text->getId());
        $leadingZeroKey = '0' . $fieldId;

        $task = $this->createTaskViaApi('Duplicate key task', [$projectId], [
            'fieldValues' => [
                $fieldId => 'first',
                $leadingZeroKey => 'last',
            ],
        ]);
        self::assertSame([$fieldId => 'last'], $task['fieldValues']);

        $invalid = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            [
                'revision' => 1,
                'fieldValues' => [
                    $leadingZeroKey => 'kept',
                    'not-a-field' => 'invalid',
                ],
            ],
        );
        self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
        self::assertNull($invalid->getContent());

        $updated = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            [
                'revision' => 1,
                'fieldValues' => [
                    $fieldId => null,
                    $leadingZeroKey => 'restored',
                ],
            ],
        );
        self::assertSame(HttpStatus::OK, $updated->getStatus());
        self::assertSame([$fieldId => 'restored'], $this->decode($updated)['fieldValues']);

        $cleared = $this->simulateApiRequest(
            HttpMethod::PATCH,
            '/api/projects/tasks/' . $task['id'],
            [
                'revision' => 2,
                'fieldValues' => [
                    $leadingZeroKey => 'ignored',
                    $fieldId => null,
                ],
            ],
        );
        self::assertSame(HttpStatus::OK, $cleared->getStatus());
        self::assertSame([], $this->decode($cleared)['fieldValues']);
    }
}
