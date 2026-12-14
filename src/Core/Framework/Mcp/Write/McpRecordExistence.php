<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Write;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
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
 * The lookup matches the stored columns exactly, with one query per entity and version. A DAL search is no option:
 * in a draft version it also finds the records that exist only live, so it cannot tell a draft record from a live one.
 */
#[Package('framework')]
final class McpRecordExistence
{
    /**
     * @internal
     */
    public function __construct(private readonly Connection $connection)
    {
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
     *
     * @return array<array-key, bool> whether a row with the key is stored, by the index of the key
     */
    public function exist(EntityDefinition $definition, array $keys): array
    {
        $groups = [];
        foreach ($keys as $index => $key) {
            $groups[implode('|', $key->version)][$index] = $key;
        }

        $stored = [];
        foreach ($groups as $group) {
            $found = $this->find($definition, $group);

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
     * @param non-empty-array<array-key, McpRecordKey> $keys keys of the same version
     *
     * @return array<string, true> the identities of the keys that are stored, joined with `|`
     */
    private function find(EntityDefinition $definition, array $keys): array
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
