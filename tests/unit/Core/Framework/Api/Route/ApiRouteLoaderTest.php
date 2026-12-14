<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Route;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Route\ApiRouteLoader;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityWriteGateway;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ApiRouteLoader::class)]
class ApiRouteLoaderTest extends TestCase
{
    public function testLoad(): void
    {
        $definitionRegistry = new StaticDefinitionInstanceRegistry(
            [new ProductDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGateway::class),
        );

        $loader = new ApiRouteLoader($definitionRegistry);

        static::assertTrue($loader->supports('resource', ApiRouteScope::ID));

        $routes = $loader->load('resource');

        static::assertCount(8, $routes);
        static::assertArrayHasKey('api.product.detail', $routes->all());
        static::assertArrayHasKey('api.product.update', $routes->all());
        static::assertArrayHasKey('api.product.delete', $routes->all());
        static::assertArrayHasKey('api.product.list', $routes->all());
        static::assertArrayHasKey('api.product.search', $routes->all());
        static::assertArrayHasKey('api.product.search-ids', $routes->all());
        static::assertArrayHasKey('api.product.create', $routes->all());

        foreach (['detail', 'list', 'search', 'search-ids', 'aggregate'] as $action) {
            $route = $routes->get('api.product.' . $action);
            static::assertNotNull($route);
            static::assertContains('QUERY', $route->getMethods());
        }
        foreach (['create', 'update', 'delete'] as $action) {
            $route = $routes->get('api.product.' . $action);
            static::assertNotNull($route);
            static::assertNotContains('QUERY', $route->getMethods());
        }

        $this->expectExceptionObject(ApiException::apiRoutesAreAlreadyLoaded());
        $loader->load('resource', ApiRouteScope::ID);
    }
}
