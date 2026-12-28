<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Mcp\Resource;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Mcp\Resource\StoreApiOpenApiEntityCompletionProvider;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StoreApiOpenApiEntityCompletionProvider::class)]
class StoreApiOpenApiEntityCompletionProviderTest extends TestCase
{
    public function testListsTheEntitiesWithThePrefix(): void
    {
        $provider = $this->createMock(OpenApiEntitySchemaProvider::class);
        $provider->expects($this->once())->method('getEntityNames')->with(DefinitionService::STORE_API)->willReturn(['category', 'product', 'product_media']);

        static::assertSame(['product', 'product_media'], (new StoreApiOpenApiEntityCompletionProvider($provider))->getCompletions('prod'));
    }
}
