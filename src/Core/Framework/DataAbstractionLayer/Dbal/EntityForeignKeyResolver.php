<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Flag;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RestrictDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ReverseInherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\SetNullOnDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Exception\InvalidUuidException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageDefinition;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Determines all associated data for a definition.
 * Used to determines which associated will be deleted to or which associated data would restrict a delete operation.
 *
 * @internal
 */
#[Package('framework')]
class EntityForeignKeyResolver implements ResetInterface
{
    private ArrayStruct $restrictDeleteMetaFields;

    /**
     * @internal
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityDefinitionQueryHelper $queryHelper
    ) {
        $this->restrictDeleteMetaFields = new ArrayStruct();
    }

    /**
     * Returns a list of all entities and their primary keys which will restrict the deletion in the mysql server
     * Example:
     *  [
     *      "shipping_method" => [
     *          ["id" => "cace68bdbca140b6ac43a083fb19f82b"],
     *          ["id" => "50330f5531ed485fbd72ba016b20ea2a"],
     *      ],
     *      "promotion_persona_rule" => [
     *          ["promotionId" => "29d6334b01e64be28c89a5f1757fd661", "ruleId" => "9fd6c61cf9844a8984a45f4e5b55a59c"],
     *      ]
     *  ]
     *
     * Entities with a composite primary key, like the mapping entity of a many-to-many association, are listed with all their key properties.
     *
     * @param array<string>|array<array<string, string>> $ids
     *
     * @throws \RuntimeException
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function getAffectedDeleteRestrictions(
        EntityDefinition $definition,
        array $ids,
        Context $context,
        bool $restrictDeleteOnlyFirstLevel = false
    ): array {
        $this->reset();

        $this->fetch($definition, $ids, RestrictDelete::class, $context, $restrictDeleteOnlyFirstLevel);

        return $this->restrictDeleteMetaFields->getVars();
    }

    /**
     * Returns a list of all entities and their primary keys which will be deleted by the mysql server
     * Example:
     *  [
     *      "order_customer" => [
     *          "cace68bdbca140b6ac43a083fb19f82b",
     *          "50330f5531ed485fbd72ba016b20ea2a",
     *      ],
     *      "order_address" => [
     *          "29d6334b01e64be28c89a5f1757fd661",
     *          "484ef1124595434fa9b14d6d2cc1e9f8",
     *          "601133b1173f4ca3aeda5ef64ad38355",
     *          "9fd6c61cf9844a8984a45f4e5b55a59c",
     *      ]
     *  ]
     *
     * @param array<string>|array<array<string, string>> $ids
     *
     * @throws \RuntimeException
     *
     * @return array<string, list<string>>
     */
    public function getAffectedDeletes(EntityDefinition $definition, array $ids, Context $context): array
    {
        return $this->fetch($definition, $ids, CascadeDelete::class, $context);
    }

    /**
     * Returns an associated nested array which contains all affected set null on delete entities.
     * Example:
     *   [
     *       'product.manufacturer_id' => [
     *           '1ffd7ea958c643558256927aae8efb07'
     *           '1ffd7ea958c643558256927aae8efb07'
     *       ]
     *   ]
     *
     * @param array<string>|array<array<string, string>> $ids
     *
     * @throws \RuntimeException
     *
     * @return array<string, list<string>>
     */
    public function getAffectedSetNulls(EntityDefinition $definition, array $ids, Context $context): array
    {
        return $this->fetch($definition, $ids, SetNullOnDelete::class, $context);
    }

    /**
     * Returns a list of all entities and their primary keys which will be deleted by the mysql server
     * Example:
     *  [
     *      "order_customer" => [
     *          "cace68bdbca140b6ac43a083fb19f82b",
     *          "50330f5531ed485fbd72ba016b20ea2a",
     *      ],
     *      "order_address" => [
     *          "29d6334b01e64be28c89a5f1757fd661",
     *          "484ef1124595434fa9b14d6d2cc1e9f8",
     *          "601133b1173f4ca3aeda5ef64ad38355",
     *          "9fd6c61cf9844a8984a45f4e5b55a59c",
     *      ]
     *  ]
     *
     * @param array<string>|array<array<string, string>> $ids
     *
     * @throws \RuntimeException
     *
     * @return array<string, list<string>>
     */
    public function getAllReverseInherited(EntityDefinition $definition, array $ids, Context $context): array
    {
        return $this->fetch($definition, $ids, ReverseInherited::class, $context);
    }

    public function reset(): void
    {
        $this->restrictDeleteMetaFields = new ArrayStruct();
    }

    /**
     * @param class-string<Flag> $class
     * @param array<string>|array<array<string, string>> $ids
     * @param array<string, array<string, true>> $visited primary keys already resolved on the current cascade chain, per entity
     *
     * @throws InvalidUuidException
     *
     * @return array<string, list<string>>
     */
    private function fetch(
        EntityDefinition $definition,
        array $ids,
        string $class,
        Context $context,
        bool $restrictDeleteOnlyFirstLevel = false,
        array $visited = []
    ): array {
        if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
            return [];
        }

        if (!$definition->getFields()->has('id')) {
            return [];
        }

        // prevent cascade delete and set null foreign key check for language definition,
        // otherwise all ids of language translations have to be checked
        // RestrictDelete is processed as usual to enable foreign key checks
        if (!$restrictDeleteOnlyFirstLevel && $definition->getClass() === LanguageDefinition::class) {
            return [];
        }

        $cascades = $definition->getFields()->filter(static fn (Field $field): bool => $field->is($class));

        if ($cascades->count() === 0) {
            return [];
        }

        $entityName = $definition->getEntityName();
        $visited[$entityName] = ($visited[$entityName] ?? []) + array_fill_keys(self::flatPrimaryKeys($ids), true);

        $result = [];
        foreach ($cascades as $association) {
            if (!$association instanceof AssociationField) {
                continue;
            }

            $affected = $this->fetchAssociation($ids, $definition, $association, $class, $context, $restrictDeleteOnlyFirstLevel, $visited);

            $result = $this->mergeAffected($result, $affected);
        }

        return $result;
    }

    /**
     * @param array<string, list<mixed>> $result
     * @param array<string, list<mixed>> $affected
     *
     * @return array<string, list<mixed>>
     */
    private function mergeAffected(array $result, array $affected): array
    {
        foreach ($affected as $entity => $keys) {
            $unique = [];
            foreach ([...$result[$entity] ?? [], ...$keys] as $key) {
                $unique[\is_array($key) ? serialize($key) : 's:' . $key] ??= $key;
            }

            $result[$entity] = array_values($unique);
        }

        return $result;
    }

    /**
     * @param array<string>|array<array<string, string>> $ids
     *
     * @return list<string>
     */
    private static function flatPrimaryKeys(array $ids): array
    {
        $flat = [];

        foreach ($ids as $id) {
            if (\is_string($id)) {
                $flat[] = $id;

                continue;
            }

            if (\is_string($id['id'] ?? null)) {
                $flat[] = $id['id'];
            }
        }

        return $flat;
    }

    /**
     * @param array<string>|array<array<string, string>> $ids
     * @param class-string<Flag> $class
     * @param array<string, array<string, true>> $visited primary keys already resolved on the current cascade chain, per entity
     *
     * @return array<string, list<string>>
     */
    private function fetchAssociation(
        array $ids,
        EntityDefinition $root,
        AssociationField $association,
        string $class,
        Context $context,
        bool $restrictDeleteOnlyFirstLevel = false,
        array $visited = []
    ): array {
        if ($ids === []) {
            return [];
        }

        $query = new QueryBuilder($this->connection);
        $query->from(
            EntityDefinitionQueryHelper::escape($root->getEntityName()),
            EntityDefinitionQueryHelper::escape($root->getEntityName())
        );

        $this->queryHelper->resolveField($association, $root, $root->getEntityName(), $query, $context);

        $alias = $root->getEntityName() . '.' . $association->getPropertyName();

        if ($association instanceof ManyToManyAssociationField) {
            $alias .= '.mapping';
        }

        if ($class === RestrictDelete::class) {
            foreach ($root->getRestrictDeleteMetaFields() as $field) {
                if (!$field instanceof StorageAware) {
                    continue;
                }

                $query->addSelect(\sprintf(
                    '%s.%s as %s',
                    EntityDefinitionQueryHelper::escape($root->getEntityName()),
                    EntityDefinitionQueryHelper::escape($field->getStorageName()),
                    EntityDefinitionQueryHelper::escape('_' . $field->getPropertyName())
                ));
            }
        }

        $primaryKeys = $association->getReferenceDefinition()->getPrimaryKeys()->filter(static function (Field $field): bool {
            if ($field instanceof ReferenceVersionField || $field instanceof VersionField) {
                return false;
            }

            return true;
        });

        $properties = [];
        foreach ($primaryKeys as $field) {
            if (!$field instanceof StorageAware) {
                continue;
            }
            $storageName = $field->getStorageName();
            $properties[] = $field->getPropertyName();

            $vars = [
                '#root#' => EntityDefinitionQueryHelper::escape($alias),
                '#field#' => EntityDefinitionQueryHelper::escape($storageName),
                '#property#' => $field->getPropertyName(),
            ];

            $template = '#root#.#field# as #property#';
            if ($field instanceof IdField || $field instanceof FkField) {
                $template = 'LOWER(HEX(#root#.#field#)) as #property#';
            }

            $accessor = str_replace(array_keys($vars), array_values($vars), $template);
            $query->addSelect($accessor);

            $accessor = str_replace(array_keys($vars), array_values($vars), '#root#.#field#');
            $query->andWhere($accessor . ' IS NOT NULL');
        }

        if ($root->isVersionAware()) {
            $query->andWhere(EntityDefinitionQueryHelper::escape($root->getEntityName()) . '.`version_id` = :version');
            $query->setParameter('version', Uuid::fromHexToBytes($context->getVersionId()));
        }

        $this->queryHelper->addIdCondition(new Criteria($ids), $root, $query);

        $affected = $query->executeQuery()->fetchAllAssociative();

        if ($affected === []) {
            return [];
        }

        $property = null;
        if ($primaryKeys->count() === 1) {
            $property = $primaryKeys->first()?->getPropertyName();
            \assert(\is_string($property));

            // prevent infinite loop when the cascade chain leads back to already resolved records
            $resolved = $visited[$association->getReferenceDefinition()->getEntityName()] ?? [];

            if ($resolved !== []) {
                $affected = array_values(array_filter(
                    $affected,
                    static fn (array $row): bool => !isset($resolved[$row[$property]])
                ));
            }
        }

        if ($class === RestrictDelete::class) {
            // composite primary keys, like those of mapping and translation entities, restrict with all their key properties
            $this->buildRestrictDeleteMetaData(
                $association->getReferenceDefinition()->getEntityName(),
                $root,
                $affected,
                $properties
            );
        }

        // create flat list for single primary key entities
        if ($property !== null) {
            $affected = array_column($affected, $property);
        }

        // prevent circular reference for many to many
        if ($association instanceof ManyToManyAssociationField) {
            return [$association->getReferenceDefinition()->getEntityName() => $affected];
        }

        if ($class === SetNullOnDelete::class) {
            // add entity prefix for the current association
            // stop recursion here, set null of an foreign key has no further impact
            return [$association->getReferenceDefinition()->getEntityName() . '.' . $association->getReferenceField() => $affected];
        }

        if ($affected === []) {
            return [];
        }

        // add entity prefix for the current association
        $formatted = [$association->getReferenceDefinition()->getEntityName() => $affected];

        // Only include entities directly associated with the definition
        if ($restrictDeleteOnlyFirstLevel && $class === RestrictDelete::class) {
            return $formatted;
        }
        // call recursion for nested cascades
        $nested = $this->fetch($association->getReferenceDefinition(), $affected, $class, $context, $restrictDeleteOnlyFirstLevel, $visited);

        return $this->mergeAffected($formatted, $nested);
    }

    /**
     * @param list<array<string, string>> $affected
     * @param list<string> $properties primary key properties of the restricting entity
     */
    private function buildRestrictDeleteMetaData(
        string $entityName,
        EntityDefinition $root,
        array $affected,
        array $properties,
    ): void {
        if ($affected === []) {
            return;
        }

        $keys = array_flip($properties);
        $metaFields = $root->getRestrictDeleteMetaFields();
        $rows = $this->restrictDeleteMetaFields->get($entityName) ?? [];

        foreach ($affected as $row) {
            $params = array_intersect_key($row, $keys);

            $rootParams = $metaFields->map(
                static fn (Field $field) => $field instanceof IdField
                    ? Uuid::fromBytesToHex($row['_' . $field->getPropertyName()])
                    : $row['_' . $field->getPropertyName()]
            );

            if ($rootParams !== []) {
                $params[$root->getEntityName()] = $rootParams;
            }

            $rows[] = $params;
        }

        $this->restrictDeleteMetaFields->set($entityName, $rows);
    }
}
