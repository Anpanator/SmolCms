<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\Service\DB\EntityService;
use SmolCms\Service\DB\QueryBuilder;
use SmolCms\Service\DB\QueryCriteria;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\QueryCountingPdo;

class EntityServiceBatchLookupTest extends SimpleTestCase
{
    private QueryCountingPdo $pdo;
    private BatchTestEntityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = new QueryCountingPdo('sqlite::memory:');
        $this->pdo->exec(
            'CREATE TABLE batch_test_entity (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, test_value)'
        );
        $processor = new EntityAttributeProcessor(new CaseConverter());
        $this->service = new BatchTestEntityService(
            $this->pdo,
            new CaseConverter(),
            new QueryBuilder($processor),
            $processor,
        );
    }

    public function testEmptyListsReturnEmptyWithoutQuerying(): void
    {
        $this->pdo->resetQueries();

        self::assertSame([], $this->service->findTestEntitiesByIds([]));
        self::assertSame([], $this->service->findTestEntitiesByColumn('name', []));
        self::assertSame([], $this->pdo->getQueries());
    }

    public function testChunkInValuesDeduplicatesAndSplitsAtChunkSize(): void
    {
        self::assertSame([], $this->service->chunkTestValues([]));

        $values = array_merge([1, 1, 2], range(3, EntityService::IN_LIST_CHUNK_SIZE + 1));
        $chunks = $this->service->chunkTestValues($values);

        self::assertCount(2, $chunks);
        self::assertCount(EntityService::IN_LIST_CHUNK_SIZE, $chunks[0]);
        self::assertSame([EntityService::IN_LIST_CHUNK_SIZE + 1], $chunks[1]);
    }

    public function testFindEntitiesByIdsDeduplicatesAndSkipsMissingIds(): void
    {
        $this->createEntities(2);
        $this->pdo->resetQueries();

        $result = $this->service->findTestEntitiesByIds([2, 1, 2, 1, 999]);

        self::assertCount(1, $this->pdo->getQueries());
        ksort($result);
        self::assertSame([1, 2], array_keys($result));
        self::assertSame('row-1', $result[1]->getName());
        self::assertSame('row-2', $result[2]->getName());
    }

    public function testFindEntitiesByIdsChunksAtBoundary(): void
    {
        $this->createEntities(EntityService::IN_LIST_CHUNK_SIZE + 1);

        $this->pdo->resetQueries();
        $exactBoundary = $this->service->findTestEntitiesByIds(range(1, EntityService::IN_LIST_CHUNK_SIZE));
        self::assertCount(EntityService::IN_LIST_CHUNK_SIZE, $exactBoundary);
        self::assertCount(1, $this->pdo->getQueries());

        $this->pdo->resetQueries();
        $overBoundary = $this->service->findTestEntitiesByIds(
            range(1, EntityService::IN_LIST_CHUNK_SIZE + 1)
        );
        self::assertCount(EntityService::IN_LIST_CHUNK_SIZE + 1, $overBoundary);
        self::assertCount(2, $this->pdo->getQueries());
        self::assertArrayHasKey(EntityService::IN_LIST_CHUNK_SIZE + 1, $overBoundary);
    }

    public function testFindAllByColumnValuesPreservesBindingTypes(): void
    {
        $this->service->saveAll([
            new BatchTestEntity(null, 'int', 1),
            new BatchTestEntity(null, 'string', '1'),
            new BatchTestEntity(null, 'float', 1.5),
        ]);

        $intMatches = $this->service->findTestEntitiesByColumn('test_value', [1]);
        $stringMatches = $this->service->findTestEntitiesByColumn('test_value', ['1']);
        $floatMatches = $this->service->findTestEntitiesByColumn('test_value', [1.5]);
        $mixedMatches = $this->service->findTestEntitiesByColumn('test_value', [1, '1']);

        self::assertSame(['int'], self::names($intMatches));
        self::assertSame(['string'], self::names($stringMatches));
        self::assertSame(['float'], self::names($floatMatches));
        self::assertEqualsCanonicalizing(['int', 'string'], self::names($mixedMatches));
    }

    /**
     * @param list<BatchTestEntity> $entities
     * @return list<string>
     */
    private static function names(array $entities): array
    {
        return array_map(static fn(BatchTestEntity $entity): string => $entity->getName(), $entities);
    }

    private function createEntities(int $count): void
    {
        $entities = [];
        for ($index = 1; $index <= $count; $index++) {
            $entities[] = new BatchTestEntity(null, 'row-' . $index);
        }
        $this->service->saveAll($entities);
    }
}

readonly class BatchTestEntityService extends EntityService
{
    /** @param list<int|string> $ids @return array<int|string, BatchTestEntity> */
    public function findTestEntitiesByIds(array $ids): array
    {
        return $this->findEntitiesByIds(BatchTestEntity::class, $ids);
    }

    /**
     * @param list<int|string|float|bool|null> $values
     * @param (callable(QueryCriteria): void)|null $configure
     * @return list<BatchTestEntity>
     */
    public function findTestEntitiesByColumn(string $column, array $values, ?callable $configure = null): array
    {
        return $this->findAllByColumnValues(BatchTestEntity::class, $column, $values, $configure);
    }

    /**
     * @param list<int|string|float|bool|null> $values
     * @return list<list<int|string|float|bool|null>>
     */
    public function chunkTestValues(array $values): array
    {
        return $this->chunkInValues($values);
    }
}

#[Entity(table: 'batch_test_entity')]
class BatchTestEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private string $name,
        private mixed $testValue = null,
    )
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTestValue(): mixed
    {
        return $this->testValue;
    }
}
