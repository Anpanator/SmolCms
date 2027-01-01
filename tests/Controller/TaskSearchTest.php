<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;

class TaskSearchTest extends FunctionalTestCase
{
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;

    public function testSearchFiltersPaginationAndShape(): void
    {
        $ownerId = $this->loginTaskUser('search');
        $first = $this->createProjectFixture($ownerId, 'SRA');
        $second = $this->createProjectFixture($ownerId, 'SRB');
        $firstProjectId = $first['project']->getId();
        $secondProjectId = $second['project']->getId();

        $firstTask = $this->createTaskViaApi('Fix login bug', [$firstProjectId], ['priority' => 2]);
        $secondTask = $this->createTaskViaApi('Fix logout bug', [$firstProjectId], ['priority' => 8]);
        $thirdTask = $this->createTaskViaApi('Write docs', [$secondProjectId], [
            'priority' => 5,
            'initialStates' => [$secondProjectId => $second['states']['QA']->getId()],
        ]);
        $this->createTaskViaApi('Other work', [$secondProjectId], ['priority' => 1]);
        $this->transitionStateBetween(HttpMethod::POST, $firstProjectId, $firstTask['id'], $first['states']['WIP']->getId());

        $createdField = $this->decode($this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $firstProjectId . '/fields',
            ['name' => 'Summary', 'fieldType' => 'text'],
        ));
        $summaryFieldId = $createdField['fields'][0]['id'];

        $byTitle = $this->searchTasks(['q' => 'login']);
        self::assertSame([$firstTask['id']], array_column($byTitle['tasks'], 'id'));
        self::assertSame(1, $byTitle['total']);
        self::assertSame(1, $byTitle['page']);
        self::assertSame(25, $byTitle['perPage']);
        self::assertSame(
            ['id', 'title', 'description', 'priority', 'revision', 'created', 'updated', 'projects', 'fieldValues'],
            array_keys($byTitle['tasks'][0]),
        );

        $byProject = $this->searchTasks(['projectId' => (string)$firstProjectId]);
        self::assertSame(2, $byProject['total']);
        self::assertSame([$secondTask['id'], $firstTask['id']], array_column($byProject['tasks'], 'id'));

        $byProjectIdValue = $this->searchTasks([
            'projectIdValue' => $firstTask['projects'][0]['projectIdValue'],
        ]);
        self::assertSame([$firstTask['id']], array_column($byProjectIdValue['tasks'], 'id'));

        $byStateId = $this->searchTasks([
            'stateId' => (string)$first['states']['WIP']->getId(),
            'projectId' => (string)$firstProjectId,
        ]);
        self::assertSame([$firstTask['id']], array_column($byStateId['tasks'], 'id'));

        $byState = $this->searchTasks(['state' => 'qa']);
        self::assertSame([$thirdTask['id']], array_column($byState['tasks'], 'id'));

        $byPriority = $this->searchTasks(['priorityMin' => '5', 'priorityMax' => '8']);
        self::assertSame(2, $byPriority['total']);
        self::assertSame([$thirdTask['id'], $secondTask['id']], array_column($byPriority['tasks'], 'id'));

        $today = (new DateTime())->format('Y-m-d');
        self::assertSame(4, $this->searchTasks(['createdFrom' => $today, 'createdTo' => $today])['total']);
        self::assertSame(0, $this->searchTasks(['createdFrom' => '2999-01-01'])['total']);
        self::assertSame(0, $this->searchTasks(['createdTo' => '2000-01-01'])['total']);

        $pageTwo = $this->searchTasks(['page' => '2', 'perPage' => '2']);
        self::assertSame(2, $pageTwo['page']);
        self::assertSame(2, $pageTwo['perPage']);
        self::assertSame(4, $pageTwo['total']);
        self::assertCount(2, $pageTwo['tasks']);

        $fieldTask = $this->createTaskViaApi('Field target', [$firstProjectId], [
            'fieldValues' => [$summaryFieldId => 'Needle value'],
        ]);
        $byField = $this->searchTasks([
            'projectId' => (string)$firstProjectId,
            'fieldValues' => [$summaryFieldId => 'needle'],
        ]);
        self::assertSame([$fieldTask['id']], array_column($byField['tasks'], 'id'));
        self::assertSame(1, $byField['total']);
        self::assertSame(
            0,
            $this->searchTasks([
                'projectId' => (string)$firstProjectId,
                'fieldValues' => [$summaryFieldId => 'missing'],
            ])['total'],
        );

        foreach ([
            ['projectId' => 'abc'],
            ['perPage' => '101'],
            ['priorityMin' => '0'],
            ['priorityMin' => '8', 'priorityMax' => '3'],
            ['createdFrom' => '2026-13-01'],
            ['createdFrom' => '2026-02-30'],
            ['fieldValues' => [$summaryFieldId => 'needle']],
            ['projectId' => (string)$firstProjectId, 'fieldValues' => [0 => 'needle']],
            ['projectId' => (string)$firstProjectId, 'fieldValues' => [999_999 => 'needle']],
            ['projectId' => (string)$firstProjectId, 'fieldValues' => [$summaryFieldId => ['nested']]],
        ] as $invalidQuery) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/search',
                $invalidQuery,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), json_encode($invalidQuery));
        }

        $strangerId = $this->loginTaskUser('search-stranger');
        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/search',
                ['projectId' => (string)$firstProjectId],
            )->getStatus(),
        );
        self::assertSame(0, $this->searchTasks([])['total']);
    }

    public function testSearchWithFieldFiltersReturnsNotFoundForInvisibleOrMissingProject(): void
    {
        $hiddenOwnerId = $this->loginTaskUser('search-fields-hidden-owner');
        $hidden = $this->createProjectFixture($hiddenOwnerId, 'HFS');
        $hiddenProjectId = IdTestUtils::requireId($hidden['project']->getId());
        $hiddenField = $this->createTaskFieldFixture($hiddenProjectId, 'Hidden summary', ProjectFieldType::TEXT);
        $hiddenFieldId = IdTestUtils::requireId($hiddenField->getId());
        $this->loginTaskUser('search-fields-stranger');

        foreach ([
            ['projectId' => (string)$hiddenProjectId, 'fieldValues' => [$hiddenFieldId => 'value']],
            ['projectId' => (string)$hiddenProjectId, 'fieldValues' => [999_999 => 'value']],
            ['projectId' => '999999', 'fieldValues' => [$hiddenFieldId => 'value']],
            ['projectId' => '999999', 'fieldValues' => [999_999 => 'value']],
        ] as $query) {
            $response = $this->simulateApiRequest(
                HttpMethod::GET,
                '/api/projects/tasks/search',
                $query,
            );
            self::assertSame(
                HttpStatus::NOT_FOUND,
                $response->getStatus(),
                json_encode($query, JSON_THROW_ON_ERROR),
            );
            self::assertNull($response->getContent(), json_encode($query, JSON_THROW_ON_ERROR));
        }
    }
}
