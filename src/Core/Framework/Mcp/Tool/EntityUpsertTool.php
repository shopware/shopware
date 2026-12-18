<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-entity-upsert',
    title: 'Entity Upsert',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    description: 'Create or update Shopware entity data, for example change the stock or description of a product. Always use dryRun=true (default) first to validate, then set dryRun=false to persist. If you don\'t already know the required fields, shopware-entity-schema will tell you. Returns validation result in dryRun mode, or the written entity data on commit. A field the entity does not have, or one that cannot be written, fails the whole call with its pointer; the error suggests the closest field name. On a variant, send only the fields you change: reads return values inherited from the parent, and writing one back stops the variant from inheriting it. Many-to-many links (e.g. product categories) can only be added here. To remove one, use shopware-entity-delete on the mapping entity; a "remove" flag inside "categories" would be written to the category itself.'
)]
#[McpToolDependsOn('shopware-entity-schema')]
#[McpToolGroup('entity')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'])]
class EntityUpsertTool extends McpToolResponse
{
    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpContextProvider $contextProvider,
        private readonly Connection $connection,
        private readonly McpWritePayloadValidator $payloadValidator,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Entity name to write, e.g. "product" or "category". See the shopware://entities resource for the full list.')]
        string $entity,
        #[Schema(description: 'The entity\'s fields as a JSON string: one OBJECT, or an ARRAY of objects to write several records in a single call. Include "id" on a record to UPDATE it, omit it to CREATE one — e.g. {"id":"...","name":"Summer Sale"} renames an existing category, and [{...},{...}] upserts both. shopware-entity-schema lists the field names and which are required.')]
        string $payload,
        #[Schema(description: 'Validate without writing. Leave true first, then call again with false to persist.')]
        bool $dryRun = true,
    ): McpToolResult {
        $context = $this->contextProvider->getContext();

        if (!$this->registry->has($entity)) {
            return $this->unknownEntityResult($this->registry, $entity);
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
        if ($needsCreate) {
            $privileges[] = $entity . ':create';
        }
        if ($needsUpdate) {
            $privileges[] = $entity . ':update';
        }
        if ($privileges === []) {
            $privileges[] = $entity . ':create';
        }

        if ($error = $this->requirePrivilegeResult($context, ...$privileges)) {
            return $error;
        }

        // Before the dry run, so a dry run and a write reject the same payloads and nothing is written for either.
        $invalidPayload = $this->payloadValidator->validate($this->registry->getByEntityName($entity), $data, $context);
        if ($invalidPayload !== null) {
            return new McpToolResult(error: $invalidPayload);
        }

        $repository = $this->registry->getRepository($entity);

        if ($dryRun) {
            return $this->executeWithDryRunResult($this->connection, $context, function () use ($repository, $data, $context): McpToolResult {
                $events = $repository->upsert($data, $context);

                return $this->successResult($this->formatWriteEvents($events, 'upsert'), ['dryRun' => true]);
            });
        }

        $events = $repository->upsert($data, $context);

        return $this->successResult($this->formatWriteEvents($events, 'upsert'), ['dryRun' => false]);
    }
}
