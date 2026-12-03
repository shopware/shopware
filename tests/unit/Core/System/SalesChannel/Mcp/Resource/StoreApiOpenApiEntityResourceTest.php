<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Mcp\Resource;

use Mcp\Schema\Content\TextResourceContents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\System\SalesChannel\Mcp\Resource\StoreApiOpenApiEntityCompletionProvider;
use Shopware\Core\System\SalesChannel\Mcp\Resource\StoreApiOpenApiEntityResource;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StoreApiOpenApiEntityResource::class)]
#[CoversClass(StoreApiOpenApiEntityCompletionProvider::class)]
class StoreApiOpenApiEntityResourceTest extends TestCase
{
    public function testReturnsTheStoreApiSchemaOfAnEntity(): void
    {
        $schemas = ['Product' => ['properties' => ['calculatedPrice' => ['type' => 'object']]]];
        $provider = $this->createMock(OpenApiEntitySchemaProvider::class);
        $provider->expects($this->once())->method('getSchema')->with(DefinitionService::STORE_API, 'product')->willReturn($schemas);

        $contents = (new StoreApiOpenApiEntityResource($provider))('product')->contents[0];

        static::assertInstanceOf(TextResourceContents::class, $contents);
        static::assertSame('shopware://openapi/store/entity/product', $contents->uri);
        static::assertSame(
            ['entity' => 'product', 'api' => 'store-api', 'schemas' => $schemas],
            json_decode($contents->text, true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    public function testAnEntityTheStoreApiDoesNotExposeIsNotFound(): void
    {
        $provider = static::createStub(OpenApiEntitySchemaProvider::class);
        $provider->method('getSchema')->willReturn(null);

        $this->expectExceptionObject(McpException::openApiEntityNotFound('acl_role'));

        (new StoreApiOpenApiEntityResource($provider))('acl_role');
    }

    public function testCompletionListsTheEntitiesWithThePrefix(): void
    {
        $provider = $this->createMock(OpenApiEntitySchemaProvider::class);
        $provider->expects($this->once())->method('getEntityNames')->with(DefinitionService::STORE_API)->willReturn(['category', 'product', 'product_media']);

        static::assertSame(['product', 'product_media'], (new StoreApiOpenApiEntityCompletionProvider($provider))->getCompletions('prod'));
    }
}
