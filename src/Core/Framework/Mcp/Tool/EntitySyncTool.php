<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Sync\SyncBehavior;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Api\Sync\SyncResult;
use Shopware\Core\Framework\Api\Sync\SyncServiceInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;

/**
 * @experimental stableVersion:v6.8.0
 *
 * The Admin API sync endpoint (`POST /api/_action/sync`) as an MCP tool: several upsert and delete
 * operations, on one or several entities, written by `SyncService` in one call.
 *
 * The privileges of the operations are declared with `operationsArgument` and enforced by the tool executor.
 * A dry run runs the whole batch in one transaction and rolls it back, see {@see McpToolResponse::executeWithDryRunResult()}.
 * Errors of a batch carry the index of the record counted across all operations and name the operation in `details`.
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-entity-sync',
    title: 'Entity Sync',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    description: 'Bulk write: run many upsert and delete operations, on one or several entities, in a single call and one database transaction, the same way as the Admin API sync endpoint. Either every operation is written or none is. Use this, NOT shopware-entity-upsert or shopware-entity-delete, for imports and bulk changes (many records at once), and when changes to different entities must succeed or fail together, e.g. creating a tax rate and moving products onto it, or replacing the categories of many products. For one or a few records of one entity, shopware-entity-upsert and shopware-entity-delete are simpler. Always use dryRun=true (default) first: it runs every operation in one transaction and rolls it back, reports for each record whether it would be inserted, updated or deleted, checks references between the operations of the batch, and changes nothing. A field an entity does not have, or one that cannot be written, fails the call with the operation, the record and the field. Then call again with dryRun=false. Many-to-many links are removed by a delete on the mapping entity, e.g. "product_category" with payload [{"productId":"...","categoryId":"..."}].'
)]
#[McpToolDependsOn('shopware-entity-schema')]
#[McpToolGroup('entity')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update', 'delete'], operationsArgument: 'operations')]
class EntitySyncTool extends McpToolResponse
{
    /**
     * The values of the `indexing-behavior` header this tool accepts. `disable-indexing` is left out on
     * purpose: the written data would stay unindexed (no search, no SEO URLs, stale listing prices) until
     * someone runs a full reindex, which a model cannot do and does not know it has to.
     */
    private const SUPPORTED_INDEXING_BEHAVIORS = ['', EntityIndexerRegistry::USE_INDEXING_QUEUE];

    /**
     * @internal
     */
    public function __construct(
        private readonly SyncServiceInterface $syncService,
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpContextProvider $contextProvider,
        private readonly Connection $connection,
        private readonly McpWritePayloadValidator $payloadValidator,
        private readonly McpToolErrorMapper $errorMapper,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'The operations as a JSON array, in the format of the Admin API sync endpoint. Each operation is {"entity": "product", "action": "upsert" or "delete", "payload": [...]} with an optional "key" that names it in errors. An upsert payload is a list of records: include "id" to UPDATE a record, omit it to CREATE one. A delete payload is a list of primary keys, e.g. [{"id":"..."}], or for a mapping entity every key field, e.g. [{"productId":"...","categoryId":"..."}]. A delete may use "criteria" instead of "payload", e.g. [{"type":"equals","field":"productId","value":"..."}], to delete every matching row. shopware-entity-schema lists the field names.')]
        string $operations,
        #[Schema(description: 'Run every operation in one transaction and report the result, then roll it back so nothing changes, not even when the last operation fails. Leave true first, then call again with false to write.')]
        bool $dryRun = true,
        #[Schema(description: 'How the written data is indexed, like the "indexing-behavior" header of the sync endpoint. Leave empty to index right away. "use-queue-indexing" indexes in the background through the message queue, which makes large imports faster. A dry run indexes nothing.', enum: self::SUPPORTED_INDEXING_BEHAVIORS)]
        string $indexingBehavior = '',
        #[Schema(description: 'Do not trigger Flow Builder flows for these writes, like the "sw-skip-trigger-flow" header. A dry run never triggers flows.')]
        bool $skipTriggerFlow = false,
    ): McpToolResult {
        if (!\in_array($indexingBehavior, self::SUPPORTED_INDEXING_BEHAVIORS, true)) {
            return $this->errorResult(
                \sprintf('Unsupported indexingBehavior "%s". Leave it empty to index right away, or use "%s" to index through the message queue. "%s" is not supported.', $indexingBehavior, EntityIndexerRegistry::USE_INDEXING_QUEUE, EntityIndexerRegistry::DISABLE_INDEXING),
                McpToolError::INVALID_ARGUMENTS,
            );
        }

        $context = $this->contextProvider->getContext();

        $syncOperations = $this->parseOperations($operations);
        if ($syncOperations instanceof McpToolResult) {
            return $syncOperations;
        }

        // Where the records of each operation start in the batch, so an error names the record by its position in the whole call.
        $offsets = [];
        $position = 0;
        foreach ($syncOperations as $operation) {
            $offsets[$operation->getKey()] = $position;
            $position += \count($operation->getPayload());
        }

        // In the scope the sync writes with, so a field counts as write-protected exactly when the write would reject it.
        $invalid = $context->scope(
            Context::CRUD_API_SCOPE,
            fn (Context $context): ?McpToolError => $this->validatePayloads($syncOperations, $offsets, $context),
        );
        if ($invalid !== null) {
            return new McpToolResult(error: $invalid);
        }

        // The tool's context is shared with the rest of the request; the flow state must not leak into it.
        $context = clone $context;
        // The `indexing-behavior` and `sw-skip-trigger-flow` headers of the MCP request are states of that context.
        // The arguments decide, so a header can neither change the write nor differ from what `_meta` reports.
        $context->removeState(EntityIndexerRegistry::DISABLE_INDEXING);
        $context->removeState(EntityIndexerRegistry::USE_INDEXING_QUEUE);
        $context->removeState(Context::SKIP_TRIGGER_FLOW);
        if ($skipTriggerFlow) {
            $context->addState(Context::SKIP_TRIGGER_FLOW);
        }

        $behavior = new SyncBehavior($indexingBehavior !== '' ? $indexingBehavior : null);
        $meta = [
            'dryRun' => $dryRun,
            'operations' => \count($syncOperations),
            'indexingBehavior' => $indexingBehavior !== '' ? $indexingBehavior : 'default',
            'skipTriggerFlow' => $skipTriggerFlow,
        ];

        $sync = fn (): McpToolResult => $this->sync($syncOperations, $context, $behavior, $meta);

        try {
            return $dryRun ? $this->executeWithDryRunResult($this->connection, $context, $sync) : $sync();
        } catch (WriteException|WriteConstraintViolationException $e) {
            // The DAL names a field `/<operation key>/<row>/<field>`, the error names the record of the batch and the operation.
            return new McpToolResult(error: $this->errorMapper->map($e, 'shopware-entity-sync', fn (string $path): array => $this->locate($path, $offsets)));
        }
    }

    /**
     * Keeps the written event of the sync, which names the operation the DAL made for each record. A dry run
     * does not dispatch it, so a listener that reacts to a write never sees data that is rolled back.
     *
     * @param list<SyncOperation> $operations
     * @param array<string, mixed> $meta
     */
    private function sync(array $operations, Context $context, SyncBehavior $behavior, array $meta): McpToolResult
    {
        $written = null;
        $behavior = new SyncBehavior(
            $behavior->getIndexingBehavior(),
            $behavior->getSkipIndexers(),
            $behavior->getOnlyIndexers(),
            static function (EntityWrittenContainerEvent $event) use (&$written): void {
                $written = $event;
            },
        );

        // Same scope as the Admin API sync endpoint, so write protection and ACL behave the same.
        $result = $context->scope(
            Context::CRUD_API_SCOPE,
            fn (Context $context): SyncResult => $this->syncService->sync($operations, $context, $behavior),
        );

        $data = [
            'results' => $written instanceof EntityWrittenContainerEvent ? $this->formatWriteResults($written) : [],
            'notFound' => $result->getNotFound(),
        ];

        $entities = array_fill_keys(array_map(static fn (SyncOperation $operation): string => $operation->getEntity(), $operations), true);

        return $this->successResult($data, $meta, $this->summary($data, $entities, $meta['dryRun'] === true));
    }

    /**
     * Counts the records of the entities the operations name. The written event also holds what the DAL writes on
     * the side, such as the translation of a product or the product and category next to a deleted
     * `product_category` row; those are counted apart, so the summary does not overstate the batch. A side write
     * to an entity that an operation names as well is counted with it, the event does not tell them apart.
     *
     * @param array{results: list<array{entity: string, ids: list<mixed>, operation: string}>, notFound: array<array<mixed>>} $data
     * @param array<string, true> $entities
     */
    private function summary(array $data, array $entities, bool $dryRun): string
    {
        $counts = ['insert' => 0, 'update' => 0, 'delete' => 0];
        $sideWrites = 0;
        foreach ($data['results'] as $result) {
            if (!isset($entities[$result['entity']])) {
                $sideWrites += \count($result['ids']);

                continue;
            }

            $counts[$result['operation']] = ($counts[$result['operation']] ?? 0) + \count($result['ids']);
        }

        $summary = \sprintf(
            '%s %d inserted, %d updated, %d deleted, %d not found.',
            $dryRun ? 'Dry run, nothing was changed. Would be:' : 'Done:',
            $counts['insert'],
            $counts['update'],
            $counts['delete'],
            array_sum(array_map(count(...), $data['notFound'])),
        );

        if ($sideWrites > 0) {
            $summary .= \sprintf(' Plus %d side writes to other entities, such as translations, listed in results.', $sideWrites);
        }

        return $dryRun ? $summary . ' Call again with dryRun=false to write.' : $summary;
    }

    /**
     * The path the DAL names a field by is `/<operation key>/<row>/<field>`. The key is looked up among the keys
     * of the call, longest first, because a key may contain a slash itself.
     *
     * @param array<string, int> $offsets
     *
     * @return array{0: int|null, 1: string|null, 2: array<string, mixed>}
     */
    private function locate(string $path, array $offsets): array
    {
        $keys = array_map(strval(...), array_keys($offsets));
        usort($keys, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        foreach ($keys as $key) {
            if (!str_starts_with($path, '/' . $key . '/')) {
                continue;
            }

            if (preg_match('#^(\d+)(/.*)?\z#', substr($path, \strlen($key) + 2), $matches) === 1) {
                return [$offsets[$key] + (int) $matches[1], ($matches[2] ?? '') === '' ? null : $matches[2], ['operation' => $key]];
            }
        }

        return [null, $path === '' ? null : $path, []];
    }

    /**
     * @return list<SyncOperation>|McpToolResult
     */
    private function parseOperations(string $operations): array|McpToolResult
    {
        try {
            $decoded = json_decode($operations, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->errorResult(\sprintf('Invalid JSON for "operations": %s', $e->getMessage()), McpToolError::INVALID_ARGUMENTS);
        }

        if (!\is_array($decoded) || $decoded === []) {
            return $this->errorResult('"operations" must be a non-empty JSON array of sync operations.', McpToolError::INVALID_ARGUMENTS);
        }

        $syncOperations = [];
        $keys = [];
        foreach ($decoded as $key => $operation) {
            if (!\is_array($operation)) {
                return $this->errorResult(\sprintf('Operation "%s" must be an object with "entity", "action" and "payload".', $key), McpToolError::INVALID_ARGUMENTS, ['operation' => (string) $key]);
            }

            $malformed = $this->malformedOperation($operation, $key);
            if ($malformed !== null) {
                return new McpToolResult(error: $malformed);
            }

            try {
                $syncOperation = SyncOperation::createFromArray($operation, (string) $key);
            } catch (ShopwareHttpException $e) {
                return $this->errorResult($e->getMessage(), McpToolError::INVALID_ARGUMENTS, ['operation' => (string) $key]);
            }

            $operationKey = $syncOperation->getKey();
            if (isset($keys[$operationKey])) {
                return $this->errorResult(\sprintf('Operation "%s": the key is used by more than one operation, so an error could not name the right one. Give every operation its own "key".', $operationKey), McpToolError::INVALID_ARGUMENTS, ['operation' => $operationKey]);
            }
            $keys[$operationKey] = true;

            $entity = $syncOperation->getEntity();
            if (!$this->registry->has($entity)) {
                $suggestion = McpUnknownEntity::suggest($this->registry, $entity);

                return $this->errorResult(
                    \sprintf('Operation "%s": %s', $operationKey, McpUnknownEntity::message($entity, $suggestion)),
                    McpToolError::INVALID_ARGUMENTS,
                    ['operation' => $operationKey] + ($suggestion === null ? [] : ['suggestion' => $suggestion]),
                );
            }

            $syncOperations[] = $syncOperation;
        }

        return $syncOperations;
    }

    /**
     * Checks the types of the fields of an operation before {@see SyncOperation::createFromArray()} reads them, which
     * fails with a TypeError on a payload that is no list or an action that is no string. A missing field is left to
     * {@see SyncOperation::validate()}. The error carries no pointer, which always points into a single record: the
     * operation, the field and, for a single wrong payload row or criteria item, the item are named in its details.
     *
     * @param array<array-key, mixed> $operation
     */
    private function malformedOperation(array $operation, int|string $index): ?McpToolError
    {
        $key = $operation['key'] ?? null;
        if ($key !== null && !\is_string($key) && !\is_int($key)) {
            return $this->malformed(\sprintf('Operation "%s": "key" must be a string.', $index), (string) $index, 'key');
        }
        $name = $key !== null ? (string) $key : (string) $index;

        foreach (['entity', 'action'] as $field) {
            if (isset($operation[$field]) && !\is_string($operation[$field])) {
                return $this->malformed(\sprintf('Operation "%s": "%s" must be a string.', $name, $field), $name, $field);
            }
        }

        $shapes = [
            'payload' => '"payload" must be a list of objects, e.g. [{"id":"..."}]',
            'criteria' => '"criteria" must be a list of filter objects, e.g. [{"type":"equals","field":"productId","value":"..."}]',
        ];
        foreach ($shapes as $field => $shape) {
            if (!isset($operation[$field])) {
                continue;
            }

            $list = $operation[$field];
            if (!\is_array($list) || !array_is_list($list)) {
                return $this->malformed(\sprintf('Operation "%s": %s.', $name, $shape), $name, $field);
            }

            foreach ($list as $row => $item) {
                if (!\is_array($item)) {
                    return $this->malformed(\sprintf('Operation "%s": %s, item %d is not an object.', $name, $shape, $row), $name, $field, $row);
                }
            }
        }

        return null;
    }

    private function malformed(string $message, string $operation, string $field, ?int $item = null): McpToolError
    {
        $details = ['operation' => $operation, 'field' => $field];
        if ($item !== null) {
            $details['item'] = $item;
        }

        return new McpToolError($message, McpToolError::INVALID_ARGUMENTS, $details);
    }

    /**
     * Checks the payload of every operation before anything is written, so a dry run and a write reject the same
     * batches: the keys of each upsert record with {@see McpWritePayloadValidator}, and the primary key of each
     * delete row. The failures of all operations are reported together.
     *
     * @param list<SyncOperation> $operations
     * @param array<string, int> $offsets
     */
    private function validatePayloads(array $operations, array $offsets, Context $context): ?McpToolError
    {
        $errors = [];
        // The DAL sees the records an earlier operation queued, so a later operation that carries the id of one updates it.
        /** @var array<string, array<string, true>> $seen */
        $seen = [];
        foreach ($operations as $operation) {
            $key = $operation->getKey();
            $definition = $this->registry->getByEntityName($operation->getEntity());

            if ($operation->getAction() === SyncOperation::ACTION_DELETE) {
                $found = $this->validateDeleteKeys($operation, $definition, $offsets[$key], $context);
            } else {
                $records = [];
                foreach (array_values($operation->getPayload()) as $row => $record) {
                    $records[$offsets[$key] + $row] = $record;
                }
                $seen[$operation->getEntity()] ??= [];
                $found = $this->payloadValidator->errors($definition, $records, $context, $seen[$operation->getEntity()]);
            }

            foreach ($found as $error) {
                $errors[] = new McpToolError(
                    \sprintf('operation "%s", %s', $key, $error->message),
                    $error->code,
                    $error->details + ['operation' => $key],
                    $error->pointer,
                    $error->recordIndex,
                );
            }
        }

        return $errors === [] ? null : $this->errorMapper->combine($errors);
    }

    /**
     * Delete rows of a mapping entity name every key field, as in shopware-entity-delete (#20869). Version
     * fields of the key default to the context version in the DAL, which is the live version in a live
     * context. In a versioned context the tool refuses to guess, because a mapping row does not say which
     * side is versioned, and a wrong guess matches no row and removes nothing without an error.
     *
     * @return list<McpToolError>
     */
    private function validateDeleteKeys(SyncOperation $operation, EntityDefinition $definition, int $offset, Context $context): array
    {
        if ($operation->getPayload() === []) {
            return [];
        }

        [$keyFields, $versionFields] = $this->primaryKeyFields($definition);

        if (\count($keyFields) <= 1) {
            return [];
        }

        $usage = \sprintf(
            'Entity "%s" has a composite primary key. Name %s in every payload row, e.g. %s.',
            $definition->getEntityName(),
            implode(' and ', $keyFields),
            Json::encode([array_fill_keys($keyFields, '...')]),
        );

        $errors = [];
        foreach (array_values($operation->getPayload()) as $row => $record) {
            $index = $offset + $row;

            foreach ($keyFields as $keyField) {
                $value = \is_array($record) ? ($record[$keyField] ?? null) : null;
                if (!\is_string($value) || $value === '') {
                    $errors[] = $this->errorMapper->located($usage, McpToolError::INVALID_ARGUMENTS, '/' . $keyField, $index);

                    continue;
                }

                if (!Uuid::isValid($value)) {
                    $errors[] = $this->errorMapper->located(\sprintf('"%s" must be a UUID. %s', $keyField, $usage), McpToolError::INVALID_ARGUMENTS, '/' . $keyField, $index);
                }
            }

            foreach ($versionFields as $versionField) {
                $version = \is_array($record) ? ($record[$versionField] ?? null) : null;
                if ($version !== null) {
                    if (!\is_string($version) || !Uuid::isValid($version)) {
                        $errors[] = $this->errorMapper->located(\sprintf('"%s" must be a version UUID.', $versionField), McpToolError::INVALID_ARGUMENTS, '/' . $versionField, $index);
                    }

                    continue;
                }

                if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
                    $errors[] = $this->errorMapper->located(\sprintf(
                        'This request runs in version %s. Name every version field (%s) in each payload row, for example the live version %s for a side that is not being edited.',
                        $context->getVersionId(),
                        implode(', ', $versionFields),
                        Defaults::LIVE_VERSION,
                    ), McpToolError::INVALID_ARGUMENTS, '/' . $versionField, $index);
                }
            }
        }

        return $errors;
    }

    /**
     * @return array{list<string>, list<string>} the key fields and the version fields of the primary key
     */
    private function primaryKeyFields(EntityDefinition $definition): array
    {
        $keyFields = [];
        $versionFields = [];
        foreach ($definition->getPrimaryKeys() as $field) {
            if ($field instanceof VersionField || $field instanceof ReferenceVersionField) {
                $versionFields[] = $field->getPropertyName();

                continue;
            }

            $keyFields[] = $field->getPropertyName();
        }

        return [$keyFields, $versionFields];
    }
}
