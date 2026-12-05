<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Mcp\Resource;

use Mcp\Capability\Attribute\CompletionProvider;
use Mcp\Capability\Attribute\McpResourceTemplate;
use Mcp\Schema\Result\ReadResourceResult;
use Mcp\Server\RequestContext;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Resource\McpResourceCacheHint;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\System\SalesChannel\SalesChannelException;

/**
 * @experimental stableVersion:v6.8.0
 *
 * The Store API counterpart of {@see \Shopware\Core\Framework\Mcp\Resource\OpenApiEntityResource}: the
 * OpenAPI schema of one entity as the Store API exposes it. Fields the Store API hides are not part of it.
 */
#[Package('framework')]
#[McpResourceTemplate(
    uriTemplate: StoreApiOpenApiEntityResource::URI_PREFIX . '{entity}',
    name: 'openapi-store-entity',
    description: 'The Store API OpenAPI component schema of one entity (for example product): the fields the Store API exposes with their types, descriptions and allowed values.',
    mimeType: 'application/json',
)]
class StoreApiOpenApiEntityResource
{
    final public const URI_PREFIX = 'shopware://openapi/store/entity/';

    /**
     * @internal
     */
    public function __construct(private readonly OpenApiEntitySchemaProvider $schemaProvider)
    {
    }

    public function __invoke(
        #[CompletionProvider(provider: StoreApiOpenApiEntityCompletionProvider::class)]
        string $entity,
        ?RequestContext $requestContext = null,
    ): ReadResourceResult {
        $schemas = $this->schemaProvider->getSchema(DefinitionService::STORE_API, $entity);

        if ($schemas === null) {
            throw SalesChannelException::mcpOpenApiEntityNotFound($entity);
        }

        return McpResourceCacheHint::read([
            'uri' => self::URI_PREFIX . $entity,
            'mimeType' => 'application/json',
            'text' => Json::encode(['entity' => $entity, 'api' => DefinitionService::STORE_API, 'schemas' => $schemas]),
        ], $requestContext, McpResourceCacheHint::SHOP_CONFIGURATION_TTL_MS);
    }
}
