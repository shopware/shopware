<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Write;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Tells which records of a write payload are already stored, the way the DAL decides between insert and update.
 * The privilege enforcer, the upsert tool and the payload validator each decide on that answer with their own policy.
 *
 * A record is identified by the full primary key of its entity, as the DAL writes it:
 * - an entity with an `id` by its `id`, a translation or a mapping by its key fields, for example `productId` and `languageId`;
 * - the `versionId` of a versioned entity is the one of the record if that is a valid id, in any case, else the version of the context;
 * - a reference version field, such as the `productVersionId` of a product translation, is the one of the record if
 *   that is a valid id, else the live version, as the DAL writes a record without it to the live version.
 *
 * The key is read from the record itself. A key field inside `extensions` does not identify the record: the DAL
 * reads the primary key before it merges `extensions` into the record and generates a new id instead.
 *
 * The records are looked up through the DAL, with one search per entity and version. The search runs in the version
 * of the keys and filters on every version field of the key: in a draft version a DAL search also finds the records
 * that exist only live, the filter keeps those out, so a key counts as stored only within its own version.
 * Only the links of a version-aware mapping entity in a draft version are read from the table, see findDraftLinks().
 */
#[Package('framework')]
final class McpRecordExistence
{
    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Whether the records of the definition can be told apart by their primary key, which holds when every part of
     * it is an id.
     */
    public function identifies(EntityDefinition $definition): bool
    {
        foreach ($definition->getPrimaryKeys() as $field) {
            if (!$field instanceof FkField && !$field instanceof IdField) {
                return false;
            }
        }

        return $this->identityFields($definition) !== [];
    }

    /**
     * @return list<string> the property names of the primary key fields that are no version, e.g. `["id"]` or `["productId", "languageId"]`
     */
    public function identityFields(EntityDefinition $definition): array
    {
        $fields = [];

        foreach ($definition->getPrimaryKeys() as $field) {
            if (!$field instanceof VersionField && !$field instanceof ReferenceVersionField) {
                $fields[] = $field->getPropertyName();
            }
        }

        return $fields;
    }

    /**
     * @param array<array-key, mixed> $records
     * @param string $contextVersionId the version of the context the write runs with
     *
     * @return array<array-key, McpRecordKey|null> the key of every record by its index, null for a record that is
     *                                             no object, misses a part of the key or has one that is no valid id
     */
    public function keys(EntityDefinition $definition, array $records, string $contextVersionId): array
    {
        $identifies = $this->identifies($definition);
        $keys = [];

        foreach ($records as $index => $record) {
            $keys[$index] = $identifies && \is_array($record) ? $this->keyOf($definition, $record, $contextVersionId) : null;
        }

        return $keys;
    }

    /**
     * @param array<array-key, McpRecordKey> $keys keys of records of the definition, see keys()
     * @param Context $context the context the write runs with; the lookup runs in the version of each key and in the system scope
     *
     * @return array<array-key, bool> whether a row with the key is stored, by the index of the key
     */
    public function exist(EntityDefinition $definition, array $keys, Context $context): array
    {
        $groups = [];
        foreach ($keys as $index => $key) {
            $groups[implode('|', $key->version)][$index] = $key;
        }

        $stored = [];
        foreach ($groups as $group) {
            $found = $this->isDraftLink($definition, $group[array_key_first($group)])
                ? $this->findDraftLinks($definition, $group)
                : $this->search($definition, $group, $context);

            foreach ($group as $index => $key) {
                $stored[$index] = isset($found[implode('|', $key->identity)]);
            }
        }

        $result = [];
        foreach ($keys as $index => $_) {
            $result[$index] = $stored[$index];
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $record
     */
    private function keyOf(EntityDefinition $definition, array $record, string $contextVersionId): ?McpRecordKey
    {
        $identity = [];
        $version = [];

        foreach ($definition->getPrimaryKeys() as $field) {
            $name = $field->getPropertyName();
            $value = $record[$name] ?? null;

            if ($field instanceof VersionField || $field instanceof ReferenceVersionField) {
                // The DAL writes a version as given, upper case included, without validating it as an id.
                $value = \is_string($value) ? strtolower($value) : null;
                $valid = $value !== null && Uuid::isValid($value);
                $version[$name] = $valid ? $value : ($field instanceof VersionField ? $contextVersionId : Defaults::LIVE_VERSION);
            } elseif (\is_string($value) && Uuid::isValid($value)) {
                $identity[$name] = $value;
            } else {
                return null;
            }
        }

        return $identity === [] ? null : new McpRecordKey($identity, $version);
    }

    /**
     * Searches the keys through the repository of the definition, in the version of the keys.
     * The DAL search returns the identity fields of a stored record, without its version fields.
     *
     * @param non-empty-array<array-key, McpRecordKey> $keys keys of the same version
     *
     * @return array<string, true> the identities of the keys that are stored, joined with `|`
     */
    private function search(EntityDefinition $definition, array $keys, Context $context): array
    {
        $first = $keys[array_key_first($keys)];
        $properties = array_keys($first->identity);

        $criteria = new Criteria();
        foreach ($first->version as $property => $versionId) {
            $criteria->addFilter(new EqualsFilter($property, $versionId));
        }

        $identities = [];
        foreach ($keys as $key) {
            $identities[implode('|', $key->identity)] = $key->identity;
        }

        if (\count($properties) === 1) {
            $criteria->addFilter(new EqualsAnyFilter($properties[0], array_keys($identities)));
        } else {
            $criteria->addFilter(new OrFilter(array_values(array_map(
                static fn (array $identity): AndFilter => new AndFilter(array_values(array_map(
                    static fn (string $property, string $id): EqualsFilter => new EqualsFilter($property, $id),
                    array_keys($identity),
                    $identity,
                ))),
                $identities,
            ))));
        }

        // The DAL reads a versioned entity, a translation or a mapping in the version of the context, matched on the
        // first version field of the primary key, so the search runs in that version of the key.
        $versionId = $this->searchVersion($first);
        if ($versionId !== null) {
            $context = $context->createWithVersionId($versionId);
        }

        $repository = $this->registry->getRepository($definition->getEntityName());
        $ids = $context->scope(Context::SYSTEM_SCOPE, static fn (Context $context): array => $repository->searchIds($criteria, $context)->getIds());

        $found = [];
        foreach ($ids as $id) {
            $identity = \is_array($id) ? array_map(static fn (string $property): string => $id[$property], $properties) : [$id];
            $found[implode('|', $identity)] = true;
        }

        return $found;
    }

    /**
     * The version the DAL reads the key in: the first version field of the primary key, null for an unversioned key.
     */
    private function searchVersion(McpRecordKey $key): ?string
    {
        $first = array_key_first($key->version);

        return $first === null ? null : $key->version[$first];
    }

    /**
     * Whether the key is a link of a version-aware mapping entity, such as `product_category`, in a draft version.
     * Such an entity has no `version_id` column of its own, only the reference versions of the entities it links.
     */
    private function isDraftLink(EntityDefinition $definition, McpRecordKey $key): bool
    {
        $versionId = $this->searchVersion($key);

        return $versionId !== null
            && $versionId !== Defaults::LIVE_VERSION
            && $definition->isVersionAware()
            && !$definition->getFields()->has('versionId')
            && $definition->getParentDefinition() === null;
    }

    /**
     * Reads the links of a version-aware mapping entity in a draft version straight from the table.
     * The DAL cannot search such an entity in a draft version: EntityDefinitionQueryHelper::getBaseQuery() then joins
     * on the `version_id` and `id` columns, which a mapping table lacks, and in the live version it only finds live rows.
     * Replace this with the DAL once it can search version-aware mapping entities in a draft version.
     *
     * @see https://github.com/shopware/shopware/issues/24329
     *
     * @param non-empty-array<array-key, McpRecordKey> $keys keys of the same version
     *
     * @return array<string, true> the identities of the keys that are stored, joined with `|`
     */
    private function findDraftLinks(EntityDefinition $definition, array $keys): array
    {
        $first = $keys[array_key_first($keys)];
        $conditions = [];
        $params = [];
        $types = [];

        $index = 0;
        foreach ($first->version as $property => $versionId) {
            $name = 'v' . $index++;
            $conditions[] = $this->column($definition, $property) . ' = :' . $name;
            $params[$name] = Uuid::fromHexToBytes($versionId);
        }

        $columns = array_map(fn (string $property): string => $this->column($definition, $property), array_keys($first->identity));

        $identities = [];
        foreach ($keys as $key) {
            $identities[implode('|', $key->identity)] = array_values($key->identity);
        }

        if (\count($columns) === 1) {
            $conditions[] = $columns[0] . ' IN (:ids)';
            $params['ids'] = array_map(static fn (array $identity): string => Uuid::fromHexToBytes($identity[0]), array_values($identities));
            $types['ids'] = ArrayParameterType::BINARY;
        } else {
            $alternatives = [];
            $row = 0;
            foreach ($identities as $identity) {
                $parts = [];
                foreach ($identity as $position => $id) {
                    $name = 'k' . $row . '_' . $position;
                    $parts[] = $columns[$position] . ' = :' . $name;
                    $params[$name] = Uuid::fromHexToBytes($id);
                }
                $alternatives[] = '(' . implode(' AND ', $parts) . ')';
                ++$row;
            }
            $conditions[] = '(' . implode(' OR ', $alternatives) . ')';
        }

        $select = \count($columns) === 1
            ? 'LOWER(HEX(' . $columns[0] . '))'
            : 'CONCAT_WS(\'|\', ' . implode(', ', array_map(static fn (string $column): string => 'LOWER(HEX(' . $column . '))', $columns)) . ')';

        /** @var list<string> $found */
        $found = $this->connection->fetchFirstColumn(
            'SELECT ' . $select . ' FROM ' . EntityDefinitionQueryHelper::escape($definition->getEntityName()) . ' WHERE ' . implode(' AND ', $conditions),
            $params,
            $types,
        );

        return array_fill_keys($found, true);
    }

    private function column(EntityDefinition $definition, string $property): string
    {
        $field = $definition->getPrimaryKeys()->get($property);

        // identifies() only lets id fields through, which are all stored in a column.
        \assert($field instanceof StorageAware);

        return EntityDefinitionQueryHelper::escape($field->getStorageName());
    }
}
