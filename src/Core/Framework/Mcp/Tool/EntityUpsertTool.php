<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-entity-upsert',
    title: 'Entity Upsert',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    description: 'Create or update Shopware entity data. Always use dryRun=true (default) first to validate, then set dryRun=false to persist. If you don\'t already know the required fields, shopware-entity-schema will tell you. Returns, in dryRun mode and on commit alike, each written record with its real operation: insert, update or delete. A dry run therefore shows whether a record would be created or updated. Pass mode=\'create\' or mode=\'update\' to fail instead of silently doing the other. Many-to-many links (e.g. product categories) can only be added here. To remove one, use shopware-entity-delete on the mapping entity; a "remove" flag inside "categories" would be written to the category itself.'
)]
#[McpToolDependsOn('shopware-entity-schema')]
#[McpToolGroup('entity')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'])]
class EntityUpsertTool extends McpToolResponse
{
    public const MODE_UPSERT = 'upsert';

    public const MODE_CREATE = 'create';

    public const MODE_UPDATE = 'update';

    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpContextProvider $contextProvider,
        private readonly Connection $connection,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Entity name to write, e.g. "product" or "category". See the shopware://entities resource for the full list.')]
        string $entity,
        #[Schema(description: 'The entity\'s fields as a JSON string: one OBJECT, or an ARRAY of objects to write several records in a single call. Include "id" on a record to UPDATE it, omit it to CREATE one — e.g. {"id":"...","name":"Summer Sale"} renames an existing category, and [{...},{...}] upserts both. shopware-entity-schema lists the field names and which are required.')]
        string $payload,
        #[Schema(description: 'Validate without writing. Leave true first, then call again with false to persist.')]
        bool $dryRun = true,
        #[Schema(description: 'upsert (default) creates or updates each record, depending on whether it exists. create fails if a record with the given id already exists, update fails if a record does not exist (or has no id, or no primary key for an entity without id). Only the top-level records are checked: nested records, e.g. the tax of a new product, are still created or updated depending on whether they exist. On a mismatch nothing is written.', enum: [self::MODE_UPSERT, self::MODE_CREATE, self::MODE_UPDATE])]
        string $mode = self::MODE_UPSERT,
    ): McpToolResult {
        $context = $this->contextProvider->getContext();

        if (!\in_array($mode, [self::MODE_UPSERT, self::MODE_CREATE, self::MODE_UPDATE], true)) {
            return $this->errorResult(\sprintf('Unknown mode "%s". Use "upsert", "create" or "update".', $mode), McpToolError::INVALID_ARGUMENTS);
        }

        if (!$this->registry->has($entity)) {
            return $this->errorResult(\sprintf('Entity "%s" not found. Use the shopware://entities resource for available entity names.', $entity), McpToolError::INVALID_ARGUMENTS);
        }

        $data = $this->decodeJsonOrErrorResult($payload, 'payload');
        if ($data instanceof McpToolResult) {
            return $data;
        }

        if (!\array_is_list($data)) {
            $data = [$data];
        }

        $needsCreate = false;
        $needsUpdate = false;
        foreach ($data as $item) {
            if (isset($item['id'])) {
                $needsUpdate = true;
            } else {
                $needsCreate = true;
            }
        }

        $privileges = [];
        if ($mode === self::MODE_CREATE) {
            $privileges[] = $entity . ':create';
        } elseif ($mode === self::MODE_UPDATE) {
            $privileges[] = $entity . ':update';
        } elseif ($needsCreate) {
            $privileges[] = $entity . ':create';
        }
        if ($mode === self::MODE_UPSERT && $needsUpdate) {
            $privileges[] = $entity . ':update';
        }
        if ($privileges === []) {
            $privileges[] = $entity . ':create';
        }

        if ($error = $this->requirePrivilegeResult($context, ...$privileges)) {
            return $error;
        }

        $repository = $this->registry->getRepository($entity);

        if ($dryRun) {
            return $this->executeWithDryRunResult($this->connection, $context, fn (): McpToolResult => $this->write($repository, $data, $context, $mode, true));
        }

        // No outer transaction: the DAL commits its own write before it dispatches the written events.
        // An outer one would send webhooks, messages and cache invalidations before the data is committed.
        return $this->write($repository, $data, $context, $mode, false);
    }

    /**
     * @param EntityRepository<*> $repository
     * @param list<mixed> $data
     */
    private function write(EntityRepository $repository, array $data, Context $context, string $mode, bool $dryRun): McpToolResult
    {
        if ($mode !== self::MODE_UPSERT && ($mismatch = $this->modeMismatch($repository, $data, $context, $mode))) {
            return $mismatch;
        }

        // The DAL checks the write type of every record again while it writes, and a create runs a plain INSERT.
        // So a record another call creates after the check above fails the create instead of being overwritten.
        $events = match ($mode) {
            self::MODE_CREATE => $repository->create($data, $context),
            self::MODE_UPDATE => $repository->update($data, $context),
            default => $repository->upsert($data, $context),
        };

        return $this->successResult($this->formatWriteResults($events), ['dryRun' => $dryRun]);
    }

    /**
     * Checks every record against what is stored, so `create` never overwrites and `update` never creates.
     * The DAL upsert decides by itself and would silently do the other.
     *
     * @param EntityRepository<*> $repository
     * @param list<mixed> $data
     */
    private function modeMismatch(EntityRepository $repository, array $data, Context $context, string $mode): ?McpToolResult
    {
        if ($this->hasCompositePrimaryKey($repository)) {
            return $this->mismatchResult($mode, $this->existingKeys($repository, $data, $context, $mode));
        }

        /** @var array<string, array<string, int>> $idsByVersion */
        $idsByVersion = [];
        $problems = [];
        foreach ($data as $index => $record) {
            if (!\is_array($record)) {
                continue;
            }

            $id = $record['id'] ?? null;
            if ($id === null) {
                if ($mode === self::MODE_UPDATE) {
                    $problems[] = ['recordIndex' => $index, 'problem' => 'has no id, mode "update" needs the id of an existing record'];
                }

                continue;
            }

            if (!\is_string($id) || !Uuid::isValid($id)) {
                $problems[] = ['recordIndex' => $index, 'problem' => 'has an id that is not a UUID'];

                continue;
            }

            // The DAL writes a record to the version in its payload, not to the version of the context.
            $versionId = $this->versionOf($repository, $record, $context);
            if (isset($idsByVersion[$versionId][$id]) && $mode === self::MODE_CREATE) {
                $problems[] = ['recordIndex' => $index, 'id' => $id, 'problem' => \sprintf('repeats the id of record %d, mode "create" would overwrite it', $idsByVersion[$versionId][$id])];

                continue;
            }

            $idsByVersion[$versionId][$id] ??= $index;
        }

        foreach ($idsByVersion as $versionId => $ids) {
            $existing = array_flip($this->existingIds($repository, array_keys($ids), $versionId, $context));
            foreach ($ids as $id => $index) {
                if ($mode === self::MODE_CREATE && isset($existing[$id])) {
                    $problems[] = ['recordIndex' => $index, 'id' => $id, 'problem' => 'already exists, mode "create" would overwrite it'];
                } elseif ($mode === self::MODE_UPDATE && !isset($existing[$id])) {
                    $problems[] = ['recordIndex' => $index, 'id' => $id, 'problem' => 'does not exist, mode "update" would create it'];
                }
            }
        }

        return $this->mismatchResult($mode, $problems);
    }

    /**
     * @param list<array{recordIndex: int, problem: string, id?: string, primaryKey?: array<string, string>}> $problems
     */
    private function mismatchResult(string $mode, array $problems): ?McpToolResult
    {
        if ($problems === []) {
            return null;
        }

        usort($problems, static fn (array $a, array $b): int => $a['recordIndex'] <=> $b['recordIndex']);

        return $this->errorResult(
            \sprintf(
                'Nothing was written, mode "%s" does not match the stored data: %s. Use mode "upsert" to accept either.',
                $mode,
                implode('; ', array_map(static fn (array $p): string => \sprintf('record %d %s', $p['recordIndex'], $p['problem']), $problems)),
            ),
            McpToolError::INVALID_ARGUMENTS,
            ['records' => $problems],
        );
    }

    /**
     * Returns the ids that are stored in exactly the given version, as the DAL decides between insert and update by the full primary key.
     * A DAL search in a draft version also finds the records that exist only live, so the search filters on the version as well.
     *
     * @param EntityRepository<*> $repository
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function existingIds(EntityRepository $repository, array $ids, string $versionId, Context $context): array
    {
        $criteria = new Criteria($ids);
        if ($repository->getDefinition()->isVersionAware()) {
            $criteria->addFilter(new EqualsFilter('versionId', $versionId));
            $context = $context->createWithVersionId($versionId);
        }

        return array_values(array_map(
            static fn (mixed $found): string => \is_string($found) ? $found : '',
            $repository->searchIds($criteria, $context)->getIds(),
        ));
    }

    /**
     * The version a record is written to: its own `versionId` on a version-aware entity, else the version of the context.
     *
     * @param EntityRepository<*> $repository
     * @param array<array-key, mixed> $record
     */
    private function versionOf(EntityRepository $repository, array $record, Context $context): string
    {
        $versionId = $record['versionId'] ?? null;
        if (!$repository->getDefinition()->isVersionAware() || !\is_string($versionId) || !Uuid::isValid($versionId)) {
            return $context->getVersionId();
        }

        return $versionId;
    }

    /**
     * @param EntityRepository<*> $repository
     */
    private function hasCompositePrimaryKey(EntityRepository $repository): bool
    {
        return \count($this->keyFields($repository)) > 1;
    }

    /**
     * The primary key fields without the version fields, which the DAL fills in when a record omits them.
     *
     * @param EntityRepository<*> $repository
     *
     * @return list<string>
     */
    private function keyFields(EntityRepository $repository): array
    {
        $keyFields = [];
        foreach ($repository->getDefinition()->getPrimaryKeys() as $field) {
            if (!$field instanceof VersionField && !$field instanceof ReferenceVersionField) {
                $keyFields[] = $field->getPropertyName();
            }
        }

        return $keyFields;
    }

    /**
     * A mapping entity such as `product_category` or a translation such as `product_translation` has no `id`,
     * its primary key is the pair of foreign keys plus the version of a versioned reference.
     * The DAL writes such a record with ON DUPLICATE KEY UPDATE even on create, so the mode looks the full key up itself.
     *
     * @param EntityRepository<*> $repository
     * @param list<mixed> $data
     *
     * @return list<array{recordIndex: int, problem: string, primaryKey?: array<string, string>}>
     */
    private function existingKeys(EntityRepository $repository, array $data, Context $context, string $mode): array
    {
        $keyFields = $this->keyFields($repository);
        $columns = [];
        foreach ($repository->getDefinition()->getPrimaryKeys() as $field) {
            if ($field instanceof StorageAware) {
                $columns[$field->getPropertyName()] = $field;
            }
        }

        $records = [];
        $problems = [];
        foreach ($data as $index => $record) {
            $primaryKey = [];
            foreach ($columns as $property => $field) {
                $value = \is_array($record) ? ($record[$property] ?? null) : null;
                if (\is_string($value) && Uuid::isValid($value)) {
                    $primaryKey[$property] = strtolower($value);

                    continue;
                }

                if ($field instanceof VersionField) {
                    $primaryKey[$property] = $context->getVersionId();

                    continue;
                }

                if ($field instanceof ReferenceVersionField) {
                    // A record without its reference version is written to the live version, also in a draft context:
                    // the DAL only takes another version from a referenced record written in the same call.
                    $primaryKey[$property] = Defaults::LIVE_VERSION;

                    continue;
                }

                // In mode "create" the DAL reports a missing or invalid key when it writes.
                if ($mode === self::MODE_UPDATE) {
                    $problems[] = ['recordIndex' => $index, 'problem' => \sprintf('has no valid %s, mode "update" needs the primary key of an existing record', implode(', ', $keyFields))];
                }

                continue 2;
            }

            $key = implode('-', $primaryKey);
            if (isset($records[$key])) {
                if ($mode === self::MODE_CREATE) {
                    $problems[] = ['recordIndex' => $index, 'primaryKey' => $primaryKey, 'problem' => \sprintf('repeats the primary key of record %d, mode "create" would overwrite it', $records[$key]['index'])];
                }

                continue;
            }

            $records[$key] = ['index' => $index, 'primaryKey' => $primaryKey];
        }

        if ($records === []) {
            return $problems;
        }

        // A key exists only in its own version, so every version is looked up on its own.
        $recordsByVersion = [];
        foreach ($records as $key => $record) {
            $versions = array_diff_key($record['primaryKey'], array_flip($keyFields));
            $recordsByVersion[implode('-', $versions)][$key] = $record;
        }

        $existing = [];
        foreach ($recordsByVersion as $versionRecords) {
            $existing += array_flip($this->storedKeys($repository, $keyFields, $versionRecords, $context));
        }

        foreach ($records as $key => $record) {
            if ($mode === self::MODE_CREATE && isset($existing[$key])) {
                $problems[] = ['recordIndex' => $record['index'], 'primaryKey' => $record['primaryKey'], 'problem' => 'already exists, mode "create" would overwrite it'];
            } elseif ($mode === self::MODE_UPDATE && !isset($existing[$key])) {
                $problems[] = ['recordIndex' => $record['index'], 'primaryKey' => $record['primaryKey'], 'problem' => 'does not exist, mode "update" would create it'];
            }
        }

        return $problems;
    }

    /**
     * Looks up records that all share the same version values, and returns the keys of those that are stored in exactly that version.
     * A DAL search returns the keys without their version fields, and only a translation reads its reference version from the context,
     * so the search runs in that version and filters on every version field of the primary key.
     *
     * @param EntityRepository<*> $repository
     * @param list<string> $keyFields
     * @param non-empty-array<string, array{index: int, primaryKey: array<string, string>}> $records
     *
     * @return list<string> the keys of the stored records, as used in $records
     */
    private function storedKeys(EntityRepository $repository, array $keyFields, array $records, Context $context): array
    {
        $template = reset($records)['primaryKey'];
        $versions = array_diff_key($template, array_flip($keyFields));

        $definition = $repository->getDefinition();
        $contextVersionId = $versions === [] ? null : (string) reset($versions);
        if ($contextVersionId !== null && $contextVersionId !== Defaults::LIVE_VERSION && $this->isVersionedMappingEntity($definition)) {
            return $this->storedDraftKeys($definition, $records);
        }

        $criteria = new Criteria();
        foreach ($versions as $field => $versionId) {
            $criteria->addFilter(new EqualsFilter($field, $versionId));
        }
        $criteria->addFilter(new OrFilter(array_map(
            static fn (array $record): AndFilter => new AndFilter(array_map(
                static fn (string $field): EqualsFilter => new EqualsFilter($field, $record['primaryKey'][$field]),
                $keyFields,
            )),
            array_values($records),
        )));

        if ($contextVersionId !== null) {
            $context = $context->createWithVersionId($contextVersionId);
        }

        $keys = [];
        foreach ($repository->searchIds($criteria, $context)->getIds() as $found) {
            if (!\is_array($found)) {
                continue;
            }

            $primaryKey = $template;
            foreach ($keyFields as $field) {
                $primaryKey[$field] = $found[$field];
            }
            $keys[] = implode('-', $primaryKey);
        }

        return $keys;
    }

    /**
     * A mapping entity such as `product_category` is version aware, but has no `version_id` column of its own.
     */
    private function isVersionedMappingEntity(EntityDefinition $definition): bool
    {
        return $definition->isVersionAware()
            && !$definition->getFields()->has('versionId')
            && $definition->getParentDefinition() === null;
    }

    /**
     * Reads the keys of mapping records in a draft version straight from the table.
     * The DAL cannot search such an entity in a draft version: EntityDefinitionQueryHelper::getBaseQuery() then joins on
     * the `version_id` and `id` columns, which a mapping table lacks, and in the live context it only finds live rows.
     * Replace this with the DAL once it can search version-aware mapping entities in a draft version.
     *
     * @see https://github.com/shopware/shopware/issues/24329
     *
     * @param non-empty-array<string, array{index: int, primaryKey: array<string, string>}> $records
     *
     * @return list<string> the keys of the stored records, as used in $records
     */
    private function storedDraftKeys(EntityDefinition $definition, array $records): array
    {
        $columns = [];
        foreach ($definition->getPrimaryKeys() as $field) {
            if ($field instanceof StorageAware) {
                $columns[$field->getPropertyName()] = $field->getStorageName();
            }
        }

        $conditions = [];
        $parameters = [];
        foreach ($records as $record) {
            $parts = [];
            foreach ($columns as $property => $column) {
                $parts[] = EntityDefinitionQueryHelper::escape($column) . ' = ?';
                $parameters[] = Uuid::fromHexToBytes($record['primaryKey'][$property]);
            }
            $conditions[] = '(' . implode(' AND ', $parts) . ')';
        }

        $select = array_map(
            static fn (string $column): string => 'LOWER(HEX(' . EntityDefinitionQueryHelper::escape($column) . '))',
            array_values($columns),
        );

        $rows = $this->connection->fetchAllNumeric(
            \sprintf('SELECT %s FROM %s WHERE %s', implode(', ', $select), EntityDefinitionQueryHelper::escape($definition->getEntityName()), implode(' OR ', $conditions)),
            $parameters,
        );

        return array_map(static fn (array $row): string => implode('-', $row), $rows);
    }
}
