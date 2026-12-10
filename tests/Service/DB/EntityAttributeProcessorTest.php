<?php
declare(strict_types=1);

namespace SmolCms\Test\Service\DB;

use DateTime;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;
use SmolCms\Service\DB\EntityAttributeProcessor;
use SmolCms\TestUtils\SimpleTestCase;

class EntityAttributeProcessorTest extends SimpleTestCase
{
    private EntityAttributeProcessor $entityAttributeProcessor;

    public function testGetTableName_success()
    {
        $result = $this->entityAttributeProcessor->getEntityTableName(TestClass::class);

        self::assertSame('TableName', $result);
    }

    public function testGetEntityIdFieldName_success()
    {
        $result = $this->entityAttributeProcessor->getEntityIdFieldName(TestClass::class);

        self::assertSame('id', $result);
    }

    public function testGetEntityIdFieldName_successClassHasNoIdAttribute()
    {
        $result = $this->entityAttributeProcessor->getEntityIdFieldName(TestClassWithoutIdAttribute::class);

        self::assertNull($result);
    }

    public function testGetEntityColumns_returnsSnakeCaseColumnNames(): void
    {
        self::assertSame(
            ['id', 'upload_date', 'original_extension'],
            $this->entityAttributeProcessor->getEntityColumns(TestClassWithMappedColumns::class),
        );
    }

    public function testMetadataIsCachedPerEntityClass(): void
    {
        $firstTypes = $this->entityAttributeProcessor->getEntityPropertyTypes(TestClass::class);
        $secondTypes = $this->entityAttributeProcessor->getEntityPropertyTypes(TestClass::class);

        self::assertSame($firstTypes, $secondTypes);
        self::assertArrayHasKey('id', $firstTypes);
        self::assertSame(['id'], $this->entityAttributeProcessor->getEntityFieldNames(TestClass::class));
        self::assertSame(['id'], $this->entityAttributeProcessor->getEntityColumns(TestClass::class));
        self::assertSame('TableName', $this->entityAttributeProcessor->getEntityTableName(TestClass::class));

        // A second call must return the same cached metadata, not re-reflect.
        self::assertSame(
            $this->entityAttributeProcessor->getEntityColumns(TestClassWithMappedColumns::class),
            $this->entityAttributeProcessor->getEntityColumns(TestClassWithMappedColumns::class),
        );
    }

    public function testMetadataCacheIsSharedAcrossProcessorInstances(): void
    {
        $otherProcessor = new EntityAttributeProcessor(new CaseConverter());

        self::assertSame(
            $this->entityAttributeProcessor->getEntityPropertyTypes(TestClassWithEnum::class),
            $otherProcessor->getEntityPropertyTypes(TestClassWithEnum::class),
        );
        self::assertSame(
            $this->entityAttributeProcessor->getEntityColumns(TestClassWithEnum::class),
            $otherProcessor->getEntityColumns(TestClassWithEnum::class),
        );
    }

    public function testGetEntityEnumBackingTypes_returnsEnumPropertyBackingTypes(): void
    {
        self::assertSame(
            ['accessLevel' => 'int'],
            $this->entityAttributeProcessor->getEntityEnumBackingTypes(TestClassWithEnum::class),
        );
        self::assertSame([], $this->entityAttributeProcessor->getEntityEnumBackingTypes(TestClass::class));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->entityAttributeProcessor = new EntityAttributeProcessor(new CaseConverter());
    }


}

#[Entity('TableName')]
class TestClass
{
    public function __construct(
        #[Id]
        private int $id
    )
    {
    }
}

#[Entity('EnumTable')]
class TestClassWithEnum
{
    public function __construct(
        #[Id]
        private ?int $id,
        private AccessLevel $accessLevel,
    )
    {
    }
}

#[Entity('MappedTable')]
class TestClassWithMappedColumns
{
    public function __construct(
        #[Id]
        private ?int $id,
        private DateTime $uploadDate,
        private string $originalExtension,
    )
    {
    }
}

class TestClassWithoutIdAttribute
{
    public function __construct(
        private int $id
    )
    {
    }
}
