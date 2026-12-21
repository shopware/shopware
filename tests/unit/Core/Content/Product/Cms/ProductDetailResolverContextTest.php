<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Cms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Cms\ProductDetailResolverContext;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ProductDetailResolverContext::class)]
class ProductDetailResolverContextTest extends TestCase
{
    public function testExposesProductAndPreloadedConfigurator(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $request = new Request();
        $definition = new SalesChannelProductDefinition();
        $product = new SalesChannelProductEntity();
        $product->setId('product-1');
        $configurator = new PropertyGroupCollection();

        $resolverContext = new ProductDetailResolverContext(
            $salesChannelContext,
            $request,
            $definition,
            $product,
            $configurator,
        );

        static::assertSame($salesChannelContext, $resolverContext->getSalesChannelContext());
        static::assertSame($request, $resolverContext->getRequest());
        static::assertSame($definition, $resolverContext->getDefinition());
        static::assertSame($product, $resolverContext->getEntity());
        static::assertSame($configurator, $resolverContext->configurator);
    }

    public function testDefaultsConfiguratorToNull(): void
    {
        $resolverContext = new ProductDetailResolverContext(
            Generator::generateSalesChannelContext(),
            new Request(),
            new SalesChannelProductDefinition(),
            new SalesChannelProductEntity(),
        );

        static::assertNull($resolverContext->configurator);
    }
}
