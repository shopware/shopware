<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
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
        #[Schema(description: 'upsert (default) creates or updates each record, depending on whether it exists. create fails if a record with the given id already exists, update fails if a record does not exist (or has no id). On a mismatch nothing is written.', enum: [self::MODE_UPSERT, self::MODE_CREATE, self::MODE_UPDATE])]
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

        if ($mode === self::MODE_CREATE) {
            array_push($problems, ...$this->existingLinks($repository, $data, $context));
        }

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
     * A DAL search in a draft version also finds the records that exist only live, so it cannot tell a draft record from a live one.
     *
     * @param EntityRepository<*> $repository
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function existingIds(EntityRepository $repository, array $ids, string $versionId, Context $context): array
    {
        $definition = $repository->getDefinition();
        $idField = $definition->getFields()->get('id');
        $versionField = $definition->getFields()->filterInstance(VersionField::class)->first();

        if (!$definition->isVersionAware() || !$idField instanceof StorageAware || !$versionField instanceof StorageAware) {
            return array_values(array_map(
                static fn (mixed $found): string => \is_string($found) ? $found : '',
                $repository->searchIds(new Criteria($ids), $context)->getIds(),
            ));
        }

        /** @var list<string> $found */
        $found = $this->connection->fetchFirstColumn(
            \sprintf(
                'SELECT LOWER(HEX(%1$s)) FROM %2$s WHERE %1$s IN (:ids) AND %3$s = :versionId',
                EntityDefinitionQueryHelper::escape($idField->getStorageName()),
                EntityDefinitionQueryHelper::escape($definition->getEntityName()),
                EntityDefinitionQueryHelper::escape($versionField->getStorageName()),
            ),
            ['ids' => Uuid::fromHexToBytesList($ids), 'versionId' => Uuid::fromHexToBytes($versionId)],
            ['ids' => ArrayParameterType::BINARY],
        );

        return $found;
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
     * A mapping entity such as `product_category` has no `id`, its primary key is the pair of foreign keys.
     * The DAL writes such a link with ON DUPLICATE KEY UPDATE even on create, so `create` looks the keys up itself.
     *
     * @param EntityRepository<*> $repository
     * @param list<mixed> $data
     *
     * @return list<array{recordIndex: int, primaryKey: array<string, string>, problem: string}>
     */
    private function existingLinks(EntityRepository $repository, array $data, Context $context): array
    {
        $keyFields = [];
        foreach ($repository->getDefinition()->getPrimaryKeys() as $field) {
            if (!$field instanceof VersionField && !$field instanceof ReferenceVersionField) {
                $keyFields[] = $field->getPropertyName();
            }
        }

        if (\count($keyFields) < 2) {
            return [];
        }

        $records = [];
        $problems = [];
        $filters = [];
        foreach ($data as $index => $record) {
            $primaryKey = [];
            foreach ($keyFields as $keyField) {
                $value = \is_array($record) ? ($record[$keyField] ?? null) : null;
                // The DAL reports a missing or invalid key when it writes.
                if (!\is_string($value) || !Uuid::isValid($value)) {
                    continue 2;
                }
                $primaryKey[$keyField] = $value;
            }

            $key = implode('-', $primaryKey);
            if (isset($records[$key])) {
                $problems[] = ['recordIndex' => $index, 'primaryKey' => $primaryKey, 'problem' => \sprintf('repeats the primary key of record %d, mode "create" would overwrite it', $records[$key])];

                continue;
            }

            $records[$key] = $index;
            $filters[] = new AndFilter(array_map(
                static fn (string $field, string $value): EqualsFilter => new EqualsFilter($field, $value),
                array_keys($primaryKey),
                $primaryKey,
            ));
        }

        if ($filters === []) {
            return $problems;
        }

        foreach ($repository->searchIds((new Criteria())->addFilter(new OrFilter($filters)), $context)->getIds() as $found) {
            if (!\is_array($found)) {
                continue;
            }

            $primaryKey = [];
            foreach ($keyFields as $keyField) {
                $primaryKey[$keyField] = $found[$keyField];
            }

            $index = $records[implode('-', $primaryKey)] ?? null;
            if ($index !== null) {
                $problems[] = ['recordIndex' => $index, 'primaryKey' => $primaryKey, 'problem' => 'already exists, mode "create" would overwrite it'];
            }
        }

        return $problems;
    }
}
