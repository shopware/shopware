<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Resource;

use Mcp\Capability\Attribute\CompletionProvider;
use Mcp\Capability\Attribute\McpResourceTemplate;
use Mcp\Schema\Result\ReadResourceResult;
use Mcp\Server\RequestContext;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Util\Json;

/**
 * @experimental stableVersion:v6.8.0
 *
 * The Admin API OpenAPI schema of one entity: field types, descriptions, allowed values and read-only flags.
 * `shopware-entity-schema` gives the compact view of the same data. An entity the caller may not read does not
 * exist for this resource, so it is neither completed nor readable.
 */
#[Package('framework')]
#[McpResourceTemplate(
    uriTemplate: OpenApiEntityResource::URI_PREFIX . '{entity}',
    name: 'openapi-admin-entity',
    description: 'The Admin API OpenAPI component schema of one entity (for example category): field types, descriptions, allowed values such as the category types, read-only fields and associations. Use it when the compact shopware-entity-schema is not enough. Only entities the caller can read are available.',
    mimeType: 'application/json',
)]
class OpenApiEntityResource
{
    final public const URI_PREFIX = 'shopware://openapi/admin/entity/';

    /**
     * @internal
     */
    public function __construct(
        private readonly OpenApiEntitySchemaProvider $schemaProvider,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[CompletionProvider(provider: OpenApiEntityCompletionProvider::class)]
        string $entity,
        ?RequestContext $requestContext = null,
    ): ReadResourceResult {
        $schemas = $this->contextProvider->getContext()->isAllowed($entity . ':read')
            ? $this->schemaProvider->getSchema(DefinitionService::API, $entity)
            : null;

        if ($schemas === null) {
            throw McpException::openApiEntityNotFound($entity);
        }

        return McpResourceCacheHint::read([
            'uri' => self::URI_PREFIX . $entity,
            'mimeType' => 'application/json',
            'text' => Json::encode(['entity' => $entity, 'api' => DefinitionService::API, 'schemas' => $schemas]),
        ], $requestContext, McpResourceCacheHint::SHOP_CONFIGURATION_TTL_MS);
    }
}
