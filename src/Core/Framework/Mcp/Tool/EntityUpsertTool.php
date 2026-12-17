<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteTypeIntendException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Mcp\Write\McpStoredLinkFinder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-entity-upsert',
    title: 'Entity Upsert',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    description: 'Create or update Shopware entity data. Always use dryRun=true (default) first to validate, then set dryRun=false to persist. If you don\'t already know the required fields, shopware-entity-schema will tell you. Returns, in dryRun mode and on commit alike, each written record with its real operation: insert, update or delete. A dry run therefore shows whether a record would be created or updated, a many-to-many link that already exists included. Pass mode=\'create\' or mode=\'update\' to fail instead of silently doing the other; a many-to-many link can only be created, and creating one that exists succeeds. Many-to-many links (e.g. product categories) can only be added here. To remove one, use shopware-entity-delete on the mapping entity; a "remove" flag inside "categories" would be written to the category itself.'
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
        #[Schema(description: 'upsert (default) creates or updates each record, depending on whether it exists. create fails if a record of the entity already exists, update fails if one does not exist, a record without id included. The mode applies to every record of the entity, nested ones included: mode create fails for a new variant with an existing parent, mode update for an existing product with a new child. Nested records of other entities, e.g. the tax of a new product, are still created or updated depending on whether they exist. On a failure nothing is written. A link of a mapping entity without own id, e.g. category_tag, cannot be updated, only created or deleted: mode update fails for it, and mode create succeeds for a link that already exists.', enum: [self::MODE_UPSERT, self::MODE_CREATE, self::MODE_UPDATE])]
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
     * Writes with the DAL method of the mode. The DAL checks the write type of every record of the entity, nested ones
     * included, before it writes anything, see WriteCommandQueue::ensureIs().
     *
     * @param EntityRepository<*> $repository
     * @param list<mixed> $data
     */
    private function write(EntityRepository $repository, array $data, Context $context, string $mode, bool $dryRun): McpToolResult
    {
        $storedLinks = new McpStoredLinkFinder($this->registry, $this->recordExistence, $context);

        $this->eventDispatcher->addListener(EntityWriteEvent::class, $storedLinks, \PHP_INT_MAX);

        try {
            $events = match ($mode) {
                self::MODE_CREATE => $repository->create($data, $context),
                self::MODE_UPDATE => $repository->update($data, $context),
                default => $repository->upsert($data, $context),
            };
        } catch (WriteTypeIntendException $e) {
            return $this->errorResult($e->getMessage(), McpToolError::INVALID_ARGUMENTS, ['errorCode' => $e->getErrorCode()]);
        } finally {
            $this->eventDispatcher->removeListener(EntityWriteEvent::class, $storedLinks);
        }

        return $this->successResult($this->reportStoredLinksAsUpdates($this->formatWriteResults($events), $storedLinks), ['dryRun' => $dryRun]);
    }

    /**
     * The DAL writes a link of a mapping entity with ON DUPLICATE KEY UPDATE and reports it as an insert, even when it is
     * already stored. Such a link is reported as an update, so a dry run does not look like it adds links that exist.
     *
     * @param list<array{entity: string, ids: list<string|array<string, string>>, operation: string}> $results
     *
     * @return list<array{entity: string, ids: list<string|array<string, string>>, operation: string}>
     */
    private function reportStoredLinksAsUpdates(array $results, McpStoredLinkFinder $storedLinks): array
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
                if ($storedLinks->isStoredLink($result['entity'], $id)) {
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
}
