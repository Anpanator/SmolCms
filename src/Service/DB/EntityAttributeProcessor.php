<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use BackedEnum;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

class EntityAttributeProcessor
{
    /**
     * Entity classes are immutable within a process, so reflection metadata is
     * resolved once per class and reused for every mapped row and query. The
     * cache is static so all processor instances share the same metadata.
     *
     * @var array<string, array{
     *     tableName: ?string,
     *     idFieldName: ?string,
     *     propertyTypes: array<string, ReflectionNamedType>,
     *     enumBackingTypes: array<string, string>,
     *     fieldNames: array<int, string>,
     *     columns: array<int, string>
     * }>
     */
    private static array $metadata = [];

    public function __construct(
        private readonly CaseConverter $caseConverter,
    )
    {
    }

    public function getEntityTableName(string $entityClass): string
    {
        $tableName = $this->getMetadata($entityClass)['tableName'];
        if ($tableName === null) {
            throw new InvalidArgumentException("Entity class $entityClass is missing the Entity attribute.");
        }
        return $tableName;
    }

    public function getEntityIdFieldName(string $entityClass): ?string
    {
        return $this->getMetadata($entityClass)['idFieldName'];
    }

    /**
     * @return array<string, ReflectionNamedType>
     */
    public function getEntityPropertyTypes(string $entityClass): array
    {
        return $this->getMetadata($entityClass)['propertyTypes'];
    }

    /**
     * Backing type names (`int` or `string`) for enum-typed entity properties,
     * keyed by property name.
     *
     * @return array<string, string>
     */
    public function getEntityEnumBackingTypes(string $entityClass): array
    {
        return $this->getMetadata($entityClass)['enumBackingTypes'];
    }

    /**
     * @return array<int, string>
     */
    public function getEntityFieldNames(string $entityClass): array
    {
        return $this->getMetadata($entityClass)['fieldNames'];
    }

    /**
     * Database column names for the entity, in declaration order.
     *
     * @return array<int, string>
     */
    public function getEntityColumns(string $entityClass): array
    {
        return $this->getMetadata($entityClass)['columns'];
    }

    /**
     * @return array{
     *     tableName: ?string,
     *     idFieldName: ?string,
     *     propertyTypes: array<string, ReflectionNamedType>,
     *     enumBackingTypes: array<string, string>,
     *     fieldNames: array<int, string>,
     *     columns: array<int, string>
     * }
     */
    private function getMetadata(string $entityClass): array
    {
        if (isset(self::$metadata[$entityClass])) {
            return self::$metadata[$entityClass];
        }

        $refEntity = new ReflectionClass($entityClass);
        $entityAttributes = $refEntity->getAttributes(Entity::class);
        $tableName = null;
        if ($entityAttributes !== []) {
            /** @var Entity $attribute */
            $attribute = $entityAttributes[0]->newInstance();
            $tableName = $attribute->getTable();
        }

        $idFieldName = null;
        $propertyTypes = [];
        $enumBackingTypes = [];
        $fieldNames = [];
        $columns = [];
        foreach ($refEntity->getProperties() as $refProp) {
            $fieldName = $refProp->getName();
            $propertyType = $refProp->getType();
            $propertyTypes[$fieldName] = $propertyType;
            $fieldNames[] = $fieldName;
            $columns[] = $this->caseConverter->camelCaseToSnakeCase($fieldName);
            if ($idFieldName === null && $refProp->getAttributes(Id::class) !== []) {
                $idFieldName = $fieldName;
            }
            if ($propertyType instanceof ReflectionNamedType
                && is_a($propertyType->getName(), BackedEnum::class, true)) {
                $backingType = (new ReflectionEnum($propertyType->getName()))->getBackingType();
                if ($backingType !== null) {
                    $enumBackingTypes[$fieldName] = $backingType->getName();
                }
            }
        }

        return self::$metadata[$entityClass] = [
            'tableName' => $tableName,
            'idFieldName' => $idFieldName,
            'propertyTypes' => $propertyTypes,
            'enumBackingTypes' => $enumBackingTypes,
            'fieldNames' => $fieldNames,
            'columns' => $columns,
        ];
    }
}
