<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Resource;

use Mcp\Capability\Completion\ProviderInterface;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\AllowList\McpResourceUriMatcher;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Lists the entities {@see OpenApiEntityResource} can serve to the caller: those with an Admin API schema
 * that the caller's ACL allows to read and whose URI the integration's resource allowlist allows to read.
 */
#[Package('framework')]
class OpenApiEntityCompletionProvider implements ProviderInterface
{
    /**
     * @internal
     */
    public function __construct(
        private readonly OpenApiEntitySchemaProvider $schemaProvider,
        private readonly McpContextProvider $contextProvider,
        private readonly McpAllowlistProvider $allowlistProvider,
    ) {
    }

    public function getCompletions(string $currentValue): array
    {
        $context = $this->contextProvider->getContext();
        $allowedUris = $this->allowlistProvider->resourcesForCurrentRequest();

        return array_values(array_filter(
            $this->schemaProvider->getEntityNames(DefinitionService::API),
            static fn (string $entity): bool => str_starts_with($entity, $currentValue)
                && $context->isAllowed($entity . ':read')
                && ($allowedUris === null || McpResourceUriMatcher::isAllowed(OpenApiEntityResource::URI_PREFIX . $entity, $allowedUris)),
        ));
    }
}
