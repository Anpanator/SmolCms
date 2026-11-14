<?php
declare(strict_types=1);

namespace SmolCms\Service\DB;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;
use SmolCms\Service\Core\CaseConverter;
use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

class EntityAttributeProcessor
{
    /**
     * Entity classes are immutable within a process, so reflection metadata is
     * resolved once per class and reused for every mapped row and query.
     *
     * @var array<string, array{
     *     tableName: ?string,
     *     idFieldName: ?string,
     *     propertyTypes: array<string, ReflectionNamedType>,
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
        $fieldNames = [];
        $columns = [];
        foreach ($refEntity->getProperties() as $refProp) {
            $fieldName = $refProp->getName();
            $propertyTypes[$fieldName] = $refProp->getType();
            $fieldNames[] = $fieldName;
            $columns[] = $this->caseConverter->camelCaseToSnakeCase($fieldName);
            if ($idFieldName === null && $refProp->getAttributes(Id::class) !== []) {
                $idFieldName = $fieldName;
            }
        }

        return self::$metadata[$entityClass] = [
            'tableName' => $tableName,
            'idFieldName' => $idFieldName,
            'propertyTypes' => $propertyTypes,
            'fieldNames' => $fieldNames,
            'columns' => $columns,
        ];
    }
}
