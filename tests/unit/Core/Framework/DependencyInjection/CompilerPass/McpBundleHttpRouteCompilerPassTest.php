<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\McpBundleHttpRouteCompilerPass;
use Shopware\Core\Framework\Log\Package;
use Symfony\AI\McpBundle\Routing\RouteLoader;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpBundleHttpRouteCompilerPass::class)]
class McpBundleHttpRouteCompilerPassTest extends TestCase
{
    public function testBundleRoutesAreRemoved(): void
    {
        $container = new ContainerBuilder();
        $container->register(McpBundleHttpRouteCompilerPass::ROUTE_LOADER_ID, RouteLoader::class)
            ->setArguments([[
                ['name' => 'default', 'path' => '/mcp', 'controller' => 'mcp.server.default.controller::handle'],
            ]])
            ->addTag('routing.loader');

        (new McpBundleHttpRouteCompilerPass())->process($container);

        $loader = $container->get(McpBundleHttpRouteCompilerPass::ROUTE_LOADER_ID);
        static::assertInstanceOf(RouteLoader::class, $loader);
        static::assertCount(0, $loader->load('.', 'mcp'));
    }

    public function testDoesNothingWithoutTheBundleRouteLoader(): void
    {
        $container = new ContainerBuilder();

        (new McpBundleHttpRouteCompilerPass())->process($container);

        static::assertFalse($container->hasDefinition(McpBundleHttpRouteCompilerPass::ROUTE_LOADER_ID));
    }
}
