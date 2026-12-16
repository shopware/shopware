<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Mcp\Write\McpRecordKey;
use Shopware\Core\Framework\Mcp\Write\McpWriteInspection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-entity-upsert',
    title: 'Entity Upsert',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    description: 'Create or update Shopware entity data. Always use dryRun=true (default) first to validate, then set dryRun=false to persist. If you don\'t already know the required fields, shopware-entity-schema will tell you. Returns, in dryRun mode and on commit alike, each written record with its real operation: insert, update or delete. A dry run therefore shows whether a record would be created or updated, a many-to-many link that already exists included. Pass mode=\'create\' or mode=\'update\' to fail instead of silently doing the other. Many-to-many links (e.g. product categories) can only be added here. To remove one, use shopware-entity-delete on the mapping entity; a "remove" flag inside "categories" would be written to the category itself.'
)]
#[McpToolDependsOn('shopware-entity-schema')]
#[McpToolGroup('entity')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload')]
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
        private readonly McpRecordExistence $recordExistence,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Entity name to write, e.g. "product" or "category". See the shopware://entities resource for the full list.')]
        string $entity,
        #[Schema(description: 'The entity\'s fields as a JSON string: one OBJECT, or an ARRAY of objects to write several records in a single call. Include "id" on a record to UPDATE it, omit it to CREATE one — e.g. {"id":"...","name":"Summer Sale"} renames an existing category, and [{...},{...}] upserts both. shopware-entity-schema lists the field names and which are required.')]
        string $payload,
        #[Schema(description: 'Validate without writing. Leave true first, then call again with false to persist.')]
        bool $dryRun = true,
        #[Schema(description: 'upsert (default) creates or updates each record, depending on whether it exists. create fails if a record with the given id already exists, update fails if a record does not exist (or has no id, or no primary key for an entity without id). The mode applies to every record of the entity, nested ones included: mode create fails for a new variant with an existing parent, mode update for an existing product with a new child. Nested records of other entities, e.g. the tax of a new product, are still created or updated depending on whether they exist. On a mismatch nothing is written, and the error names each record that does not match.', enum: [self::MODE_UPSERT, self::MODE_CREATE, self::MODE_UPDATE])]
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

        // The inspection checks the write type of every record of the entity again on the commands the DAL built,
        // nested ones included, as a DAL create or update would, but names the records that do not match.
        // So a record another call creates after the check above fails the create instead of being overwritten.
        $inspection = new McpWriteInspection(
            $this->registry,
            $this->recordExistence,
            $repository->getDefinition(),
            $context,
            match ($mode) {
                self::MODE_CREATE => InsertCommand::class,
                self::MODE_UPDATE => UpdateCommand::class,
                default => null,
            },
        );

        $this->eventDispatcher->addListener(EntityWriteEvent::class, $inspection, \PHP_INT_MAX);

        try {
            $events = $repository->upsert($data, $context);
        } catch (McpException $e) {
            $mismatches = $inspection->mismatches();
            if ($mismatches === []) {
                throw $e;
            }

            return $this->commandMismatchResult($mode, $mismatches);
        } finally {
            $this->eventDispatcher->removeListener(EntityWriteEvent::class, $inspection);
        }

        return $this->successResult($this->reportStoredLinksAsUpdates($this->formatWriteResults($events), $inspection), ['dryRun' => $dryRun]);
    }

    /**
     * The DAL writes a link of a mapping entity with ON DUPLICATE KEY UPDATE and reports it as an insert, even when it is
     * already stored. Such a link is reported as an update, so a dry run does not look like it adds links that exist.
     *
     * @param list<array{entity: string, ids: list<string|array<string, string>>, operation: string}> $results
     *
     * @return list<array{entity: string, ids: list<string|array<string, string>>, operation: string}>
     */
    private function reportStoredLinksAsUpdates(array $results, McpWriteInspection $inspection): array
    {
        $reported = [];
        foreach ($results as $result) {
            if ($result['operation'] !== EntityWriteResult::OPERATION_INSERT) {
                $reported[] = $result;

                continue;
            }

            $inserted = [];
            $updated = [];
            foreach ($result['ids'] as $id) {
                if ($inspection->isStoredLink($result['entity'], $id)) {
                    $updated[] = $id;
                } else {
                    $inserted[] = $id;
                }
            }

            if ($inserted !== []) {
                $reported[] = ['entity' => $result['entity'], 'ids' => $inserted, 'operation' => EntityWriteResult::OPERATION_INSERT];
            }

            if ($updated !== []) {
                $reported[] = ['entity' => $result['entity'], 'ids' => $updated, 'operation' => EntityWriteResult::OPERATION_UPDATE];
            }
        }

        return $reported;
    }

    /**
     * @param non-empty-list<array{path: string, entity: string, id?: string, primaryKey?: array<string, string>, problem: string}> $records
     */
    private function commandMismatchResult(string $mode, array $records): McpToolResult
    {
        return $this->errorResult(
            \sprintf(
                'Nothing was written, mode "%s" does not match the stored data: %s. The mode applies to every %s in the payload, nested ones included. Use mode "upsert" to accept either.',
                $mode,
                implode('; ', array_map(static fn (array $record): string => \sprintf(
                    'the %s%s%s at %s %s',
                    substr_count($record['path'], '/') > 1 ? 'nested ' : '',
                    $record['entity'],
                    isset($record['id']) ? ' ' . $record['id'] : '',
                    $record['path'],
                    $record['problem'],
                ), $records)),
                $records[0]['entity'],
            ),
            McpToolError::INVALID_ARGUMENTS,
            ['records' => $records],
        );
    }

    /**
     * Checks every record against what is stored, so `create` never overwrites and `update` never creates.
     * The DAL upsert decides by itself and would silently do the other.
     *
     * A record is matched by its full primary key, as the DAL writes it, see {@see McpRecordExistence}: the `id` and
     * the version of a versioned entity, or the key fields of an entity without an `id`, such as `productId` and
     * `languageId` of a translation or the two foreign keys of a mapping. The DAL writes a mapping with ON DUPLICATE
     * KEY UPDATE even on create, so `create` has to look those keys up as well.
     *
     * @param EntityRepository<*> $repository
     * @param list<mixed> $data
     */
    private function modeMismatch(EntityRepository $repository, array $data, Context $context, string $mode): ?McpToolResult
    {
        $definition = $repository->getDefinition();
        $hasId = $definition->getPrimaryKeys()->get('id') !== null;
        $keys = $this->recordExistence->keys($definition, $data, $context->getVersionId());

        /** @var array<string, int> $firstIndex */
        $firstIndex = [];
        $lookup = [];
        $problems = [];
        foreach ($data as $index => $record) {
            if (!\is_array($record)) {
                continue;
            }

            $key = $keys[$index];

            if ($hasId) {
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
            } elseif ($key === null) {
                // In mode "create" the DAL reports a missing or invalid key when it writes.
                if ($mode === self::MODE_UPDATE) {
                    $problems[] = ['recordIndex' => $index, 'problem' => \sprintf(
                        'has no valid %s, mode "update" needs the primary key of an existing record',
                        implode(', ', $this->recordExistence->identityFields($definition)),
                    )];
                }

                continue;
            }

            if ($key === null) {
                continue;
            }

            $identifier = $hasId ? ['id' => $key->identity['id']] : ['primaryKey' => $this->primaryKey($definition, $key)];

            // A key exists only in its own version, so the same key in another version is no repeat.
            if (isset($firstIndex[$key->toString()])) {
                if ($mode === self::MODE_CREATE) {
                    $problems[] = ['recordIndex' => $index, ...$identifier, 'problem' => \sprintf(
                        'repeats the %s of record %d, mode "create" would overwrite it',
                        $hasId ? 'id' : 'primary key',
                        $firstIndex[$key->toString()],
                    )];
                }

                continue;
            }

            $firstIndex[$key->toString()] = $index;
            $lookup[$index] = $key;
        }

        foreach ($this->recordExistence->exist($definition, $lookup, $context) as $index => $stored) {
            $identifier = $hasId ? ['id' => $lookup[$index]->identity['id']] : ['primaryKey' => $this->primaryKey($definition, $lookup[$index])];

            if ($mode === self::MODE_CREATE && $stored) {
                $problems[] = ['recordIndex' => $index, ...$identifier, 'problem' => 'already exists, mode "create" would overwrite it'];
            } elseif ($mode === self::MODE_UPDATE && !$stored) {
                $problems[] = ['recordIndex' => $index, ...$identifier, 'problem' => 'does not exist, mode "update" would create it'];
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
     * The full primary key of a record as the DAL writes it, versions included, in the order of the definition.
     *
     * @return array<string, string>
     */
    private function primaryKey(EntityDefinition $definition, McpRecordKey $key): array
    {
        $parts = [...$key->identity, ...$key->version];
        $primaryKey = [];

        foreach ($definition->getPrimaryKeys() as $field) {
            $name = $field->getPropertyName();
            if (isset($parts[$name])) {
                $primaryKey[$name] = $parts[$name];
            }
        }

        return $primaryKey;
    }
}
