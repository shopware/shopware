<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Resource;

use Mcp\Schema\Content\TextResourceContents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Mcp\Resource\OpenApiEntityCompletionProvider;
use Shopware\Core\Framework\Mcp\Resource\OpenApiEntityResource;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApiEntityResource::class)]
#[CoversClass(OpenApiEntityCompletionProvider::class)]
class OpenApiEntityResourceTest extends TestCase
{
    public function testReturnsTheSchemaOfAnEntityTheCallerCanRead(): void
    {
        $schemas = ['Category' => ['properties' => ['type' => ['enum' => ['page', 'link', 'folder']]]]];
        $provider = $this->createMock(OpenApiEntitySchemaProvider::class);
        $provider->expects($this->once())->method('getSchema')->with(DefinitionService::API, 'category')->willReturn($schemas);

        $resource = new OpenApiEntityResource($provider, $this->contextProvider(['category:read']));
        $contents = $resource('category')->contents[0];

        static::assertInstanceOf(TextResourceContents::class, $contents);
        static::assertSame('shopware://openapi/admin/entity/category', $contents->uri);
        static::assertSame('application/json', $contents->mimeType);
        static::assertSame(
            ['entity' => 'category', 'api' => 'api', 'schemas' => $schemas],
            json_decode($contents->text, true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    public function testAnEntityTheCallerCannotReadIsNotFoundAndNeverGenerated(): void
    {
        $provider = $this->createMock(OpenApiEntitySchemaProvider::class);
        $provider->expects($this->never())->method('getSchema');

        $resource = new OpenApiEntityResource($provider, $this->contextProvider(['product:read']));

        $this->expectExceptionObject(McpException::openApiEntityNotFound('category'));

        $resource('category');
    }

    public function testAnEntityWithoutASchemaIsNotFound(): void
    {
        $provider = static::createStub(OpenApiEntitySchemaProvider::class);
        $provider->method('getSchema')->willReturn(null);

        $resource = new OpenApiEntityResource($provider, $this->contextProvider(['product_category:read']));

        $this->expectExceptionObject(McpException::openApiEntityNotFound('product_category'));

        $resource('product_category');
    }

    public function testCompletionListsOnlyReadableEntitiesWithThePrefix(): void
    {
        $provider = static::createStub(OpenApiEntitySchemaProvider::class);
        $provider->method('getEntityNames')->willReturn(['category', 'customer', 'order', 'product']);

        $completion = new OpenApiEntityCompletionProvider($provider, $this->contextProvider(['category:read', 'product:read']), $this->allowlistProvider(null));

        static::assertSame(['category', 'product'], $completion->getCompletions(''));
        static::assertSame(['category'], $completion->getCompletions('c'));
        static::assertSame([], $completion->getCompletions('o'));
    }

    public function testCompletionOnlyOffersEntitiesTheResourceAllowlistAllowsToRead(): void
    {
        $provider = static::createStub(OpenApiEntitySchemaProvider::class);
        $provider->method('getEntityNames')->willReturn(['category', 'product', 'order']);
        $context = $this->contextProvider(['category:read', 'product:read', 'order:read']);

        $concrete = new OpenApiEntityCompletionProvider($provider, $context, $this->allowlistProvider(['shopware://openapi/admin/entity/product']));
        static::assertSame(['product'], $concrete->getCompletions(''));

        $template = new OpenApiEntityCompletionProvider($provider, $context, $this->allowlistProvider(['shopware://openapi/admin/entity/{entity}']));
        static::assertSame(['category', 'product', 'order'], $template->getCompletions(''));

        $other = new OpenApiEntityCompletionProvider($provider, $context, $this->allowlistProvider(['shopware://currencies']));
        static::assertSame([], $other->getCompletions(''));
    }

    /**
     * @param list<string>|null $resources
     */
    private function allowlistProvider(?array $resources): McpAllowlistProvider
    {
        $provider = static::createStub(McpAllowlistProvider::class);
        $provider->method('resourcesForCurrentRequest')->willReturn($resources);

        return $provider;
    }

    /**
     * @param list<string> $privileges
     */
    private function contextProvider(array $privileges): McpContextProvider
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions($privileges);

        $provider = static::createStub(McpContextProvider::class);
        $provider->method('getContext')->willReturn(new Context($source));

        return $provider;
    }
}
