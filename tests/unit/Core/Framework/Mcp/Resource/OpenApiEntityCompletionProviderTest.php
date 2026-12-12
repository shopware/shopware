<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Resource;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Resource\OpenApiEntityCompletionProvider;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApiEntityCompletionProvider::class)]
class OpenApiEntityCompletionProviderTest extends TestCase
{
    public function testListsOnlyReadableEntitiesWithThePrefix(): void
    {
        $provider = static::createStub(OpenApiEntitySchemaProvider::class);
        $provider->method('getEntityNames')->willReturn(['category', 'customer', 'order', 'product']);

        $completion = new OpenApiEntityCompletionProvider($provider, $this->contextProvider(['category:read', 'product:read']), $this->allowlistProvider(null));

        static::assertSame(['category', 'product'], $completion->getCompletions(''));
        static::assertSame(['category'], $completion->getCompletions('c'));
        static::assertSame([], $completion->getCompletions('o'));
    }

    public function testOnlyOffersEntitiesTheResourceAllowlistAllowsToRead(): void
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
