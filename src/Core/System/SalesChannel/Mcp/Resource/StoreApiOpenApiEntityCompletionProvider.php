<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Mcp\Resource;

use Mcp\Capability\Completion\ProviderInterface;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Lists the entities {@see StoreApiOpenApiEntityResource} can serve: those the Store API exposes fields of.
 */
#[Package('framework')]
class StoreApiOpenApiEntityCompletionProvider implements ProviderInterface
{
    /**
     * @internal
     */
    public function __construct(private readonly OpenApiEntitySchemaProvider $schemaProvider)
    {
    }

    public function getCompletions(string $currentValue): array
    {
        return array_values(array_filter(
            $this->schemaProvider->getEntityNames(DefinitionService::STORE_API),
            static fn (string $entity): bool => str_starts_with($entity, $currentValue),
        ));
    }
}
