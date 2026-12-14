<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Seo\SeoUrlRoute;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Storefront\Framework\Seo\SeoUrlRoute\ProductPageSeoUrlRoute;
use Shopware\Storefront\Framework\StorefrontFrameworkException;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductPageSeoUrlRoute::class)]
class ProductPageSeoUrlRouteTest extends TestCase
{
    public function testGetConfig(): void
    {
        $productDefinition = static::createStub(ProductDefinition::class);
        $route = new ProductPageSeoUrlRoute($productDefinition);

        $config = $route->getConfig();
        static::assertSame($productDefinition, $config->getDefinition());
        static::assertSame(ProductPageSeoUrlRoute::ROUTE_NAME, $config->getRouteName());
        static::assertSame(ProductPageSeoUrlRoute::DEFAULT_TEMPLATE, $config->getTemplate());
        static::assertTrue($config->getSkipInvalid());
    }

    public function testCriteria(): void
    {
        $route = new ProductPageSeoUrlRoute(static::createStub(ProductDefinition::class));

        $criteria = new Criteria();
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('test');
        $route->prepareCriteria($criteria, $salesChannel);
        static::assertTrue($criteria->hasFilter(EqualsFilter::class, 'active'));

        static::assertTrue($criteria->hasFilter(EqualsFilter::class, 'visibilities.salesChannelId'));
    }

    public function testCriteriaFiltersTheMainCategoriesOfTheTemplateBySalesChannel(): void
    {
        $route = new ProductPageSeoUrlRoute(static::createStub(ProductDefinition::class));

        $criteria = (new Criteria())->addAssociation('mainCategories.category');
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-id');
        $route->prepareCriteria($criteria, $salesChannel);

        static::assertEquals(
            [new EqualsFilter('salesChannelId', 'sales-channel-id')],
            $criteria->getAssociation('mainCategories')->getFilters()
        );
        static::assertTrue($criteria->getAssociation('mainCategories')->hasAssociation('category'));
    }

    public function testCriteriaDoesNotLoadMainCategoriesTheTemplateDoesNotUse(): void
    {
        $route = new ProductPageSeoUrlRoute(static::createStub(ProductDefinition::class));

        $criteria = new Criteria();
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-id');
        $route->prepareCriteria($criteria, $salesChannel);

        static::assertFalse($criteria->hasAssociation('mainCategories'));
    }

    public function testMappingWithInvalidEntity(): void
    {
        $route = new ProductPageSeoUrlRoute(static::createStub(ProductDefinition::class));

        $this->expectExceptionObject(StorefrontFrameworkException::invalidArgument('SEO URL Mapping expects argument to be a ProductEntity'));
        $route->getMapping(new ArrayEntity(), new SalesChannelEntity());
    }

    public function testMapping(): void
    {
        $route = new ProductPageSeoUrlRoute(static::createStub(ProductDefinition::class));

        $product = new ProductEntity();
        $product->setId('test');
        $data = $route->getMapping($product, new SalesChannelEntity());

        static::assertNull($data->getError());
        static::assertSame($product, $data->getEntity());
        static::assertSame(['productId' => 'test'], $data->getInfoPathContext());

        $context = $data->getSeoPathInfoContext();
        static::assertArrayHasKey('product', $context);
        static::assertSame($product->jsonSerialize(), $context['product']);
    }
}
