<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Api\Acl\AclCriteriaValidator;
use Shopware\Core\Framework\Api\Serializer\JsonEntityEncoder;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\ShopwareHttpException;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-entity-read',
    title: 'Entity Read',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'Read a single Shopware entity by its UUID. Use when you already have an entity ID. For searching by other fields, use shopware-entity-search instead. Returns {success, data: {id, ...fields}, _meta: {}}. Pass criteria JSON to include associations or select fields.'
)]
#[McpToolDependsOn('shopware-entity-schema')]
#[McpToolGroup('entity')]
#[McpToolRequires(entityParam: 'entity', operations: ['read'])]
class EntityReadTool extends McpToolResponse
{
    use McpEntityIncludes;

    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly RequestCriteriaBuilder $criteriaBuilder,
        private readonly McpContextProvider $contextProvider,
        private readonly JsonEntityEncoder $encoder,
        private readonly AclCriteriaValidator $criteriaValidator,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Entity name to read, e.g. "order" or "product". See the shopware://entities resource for the full list.')]
        string $entity,
        #[Schema(description: 'The entity\'s UUID (32-character hex). To find a record by any other field, use shopware-entity-search instead.')]
        string $id,
        #[Schema(description: 'A JSON OBJECT of Admin API criteria, as a string — most usefully "associations" to include related data, e.g. {"associations":{"lineItems":{}}} on an order, and "includes" to trim the response. Defaults to no criteria.')]
        string $criteria = '{}',
    ): McpToolResult {
        $context = $this->withInheritance($this->contextProvider->getContext());

        if (!$this->registry->has($entity)) {
            return $this->errorResult(\sprintf('Entity "%s" not found. Use the shopware://entities resource for available entity names.', $entity), McpToolError::INVALID_ARGUMENTS);
        }

        if ($error = $this->requirePrivilegeResult($context, $entity . ':read')) {
            return $error;
        }

        $payload = $this->decodeJsonOrErrorResult($criteria, 'criteria');
        if ($payload instanceof McpToolResult) {
            return $payload;
        }

        $definition = $this->registry->getByEntityName($entity);
        $repository = $this->registry->getRepository($entity);

        try {
            $criteriaObj = $this->criteriaBuilder->fromArray(
                $payload,
                new Criteria([$id]),
                $definition,
                $context,
            );
        } catch (ShopwareHttpException $e) {
            // Scoped to this call on purpose: a DAL failure from the read
            // below is a bug, not bad input, and must still reach the log.
            // `fromArray()` only parses the payload and checks field flags, so
            // every ShopwareHttpException it raises is something the caller can fix.
            return $this->invalidCriteriaResult($e);
        }

        // Criteria can reference associated entities that require their own read privileges
        // (same association ACL model as the Admin API).
        $missing = $this->criteriaValidator->validate($entity, $criteriaObj, $context);
        if ($missing !== []) {
            return $this->missingPrivilegesResult($missing);
        }

        $narrowedEntities = $this->applyDefaultIncludes($definition, $criteriaObj);

        $result = $repository->search($criteriaObj, $context);
        $entityResult = $result->getEntities()->get($id);

        if ($entityResult === null) {
            return $this->errorResult(\sprintf('Entity "%s" with ID "%s" not found.', $entity, $id), McpToolError::NOT_FOUND);
        }

        $encoded = $this->narrowTranslated(
            $this->encoder->encode($criteriaObj, $definition, $entityResult, '/api'),
            $definition,
            $criteriaObj,
            $narrowedEntities,
        );

        return $this->successResult($encoded);
    }
}
