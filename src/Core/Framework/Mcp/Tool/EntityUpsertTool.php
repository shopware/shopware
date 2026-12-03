<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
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
            return $this->executeWithDryRunResult($this->connection, $context, fn () => $this->write($repository, $data, $context, $mode, true));
        }

        if ($mode === self::MODE_UPSERT) {
            return $this->write($repository, $data, $context, $mode, false);
        }

        // The existence check and the write share one transaction, so nothing is written on a mismatch.
        return $this->connection->transactional(fn (): McpToolResult => $this->write($repository, $data, $context, $mode, false));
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

        return $this->successResult($this->formatWriteEvents($repository->upsert($data, $context)), ['dryRun' => $dryRun]);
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
        $ids = [];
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

            if (isset($ids[$id]) && $mode === self::MODE_CREATE) {
                $problems[] = ['recordIndex' => $index, 'id' => $id, 'problem' => \sprintf('repeats the id of record %d, mode "create" would overwrite it', $ids[$id])];

                continue;
            }

            $ids[$id] ??= $index;
        }

        if ($ids !== []) {
            $existing = array_flip(array_map(
                static fn (mixed $found): string => \is_string($found) ? $found : '',
                $repository->searchIds(new Criteria(array_keys($ids)), $context)->getIds(),
            ));
            foreach ($ids as $id => $index) {
                if ($mode === self::MODE_CREATE && isset($existing[$id])) {
                    $problems[] = ['recordIndex' => $index, 'id' => $id, 'problem' => 'already exists, mode "create" would overwrite it'];
                } elseif ($mode === self::MODE_UPDATE && !isset($existing[$id])) {
                    $problems[] = ['recordIndex' => $index, 'id' => $id, 'problem' => 'does not exist, mode "update" would create it'];
                }
            }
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
}
