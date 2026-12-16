<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Cms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\EntityResolverContext;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Cms\SalesChannel\Struct\BuyBoxStruct;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewCollection;
use Shopware\Core\Content\Product\Cms\BuyBoxCmsElementResolver;
use Shopware\Core\Content\Product\Cms\ProductDetailResolverContext;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorLoader;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Content\Property\PropertyGroupEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(BuyBoxCmsElementResolver::class)]
class BuyBoxCmsElementResolverTest extends TestCase
{
    public function testGetType(): void
    {
        $repository = StaticEntityRepository::of(ProductReviewCollection::class, []);

        $resolver = new BuyBoxCmsElementResolver(
            static::createStub(ProductConfiguratorLoader::class),
            $repository,
        );

        static::assertSame('buy-box', $resolver->getType());
    }

    public function testEnrichBuyBox(): void
    {
        $configurationLoader = static::createStub(ProductConfiguratorLoader::class);
        $repository = StaticEntityRepository::of(ProductReviewCollection::class, [new AggregationResultCollection()]);

        $resolver = new BuyBoxCmsElementResolver($configurationLoader, $repository);

        $productId = 'product-1';
        $config = new FieldConfigCollection([new FieldConfig('product', FieldConfig::SOURCE_STATIC, $productId)]);

        $slot = new CmsSlotEntity();
        $slot->setId('slot-1');
        $slot->setFieldConfig($config);

        $context = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $product = new SalesChannelProductEntity();
        $product->setId($productId);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new SalesChannelProductCollection([$product]));

        $data = new ElementDataCollection();
        $data->add('product_slot-1', $result);

        $resolver->enrich($slot, $context, $data);

        $data = $slot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $data);

        $product = $data->getProduct();
        static::assertInstanceOf(ProductEntity::class, $product);
        static::assertSame('product-1', $product->getId());
    }

    public function testEnrichSetsEmptyBuyBoxWithoutConfig(): void
    {
        $configurationLoader = static::createStub(ProductConfiguratorLoader::class);

        $repository = StaticEntityRepository::of(ProductReviewCollection::class, []);

        $resolver = new BuyBoxCmsElementResolver($configurationLoader, $repository);

        $slot = new CmsSlotEntity();
        $slot->setId('slot-1');

        $context = new ResolverContext(Generator::generateSalesChannelContext(), new Request());
        $data = new ElementDataCollection();

        $resolver->enrich($slot, $context, $data);

        $data = $slot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $data);
        static::assertNull($data->getProduct());
    }

    public function testEnrichReusesPreloadedConfiguratorForMatchingProduct(): void
    {
        $configuratorLoader = $this->createMock(ProductConfiguratorLoader::class);
        $configuratorLoader->expects($this->never())->method('load');

        $repository = StaticEntityRepository::of(ProductReviewCollection::class, [new AggregationResultCollection()]);
        $resolver = new BuyBoxCmsElementResolver($configuratorLoader, $repository);

        $product = new SalesChannelProductEntity();
        $product->setId('product-1');

        $group = new PropertyGroupEntity();
        $group->setId('group-1');
        $preloadedConfigurator = new PropertyGroupCollection([$group]);

        $slot = new CmsSlotEntity();
        $slot->setId('slot-1');
        $slot->setFieldConfig(new FieldConfigCollection([
            new FieldConfig('product', FieldConfig::SOURCE_MAPPED, $product->getId()),
        ]));

        $context = new ProductDetailResolverContext(
            Generator::generateSalesChannelContext(),
            new Request(),
            new SalesChannelProductDefinition(),
            $product,
            $preloadedConfigurator,
        );

        $resolver->enrich($slot, $context, new ElementDataCollection());

        $buyBox = $slot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $buyBox);
        static::assertSame($product, $buyBox->getProduct());
        static::assertSame($preloadedConfigurator, $buyBox->getConfiguratorSettings());
    }

    public function testEnrichLoadsConfiguratorWhenPreloadedConfiguratorIsNull(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $product = new SalesChannelProductEntity();
        $product->setId('product-1');

        $loadedConfigurator = new PropertyGroupCollection();
        $configuratorLoader = $this->createMock(ProductConfiguratorLoader::class);
        $configuratorLoader->expects($this->once())
            ->method('load')
            ->with($product, $salesChannelContext)
            ->willReturn($loadedConfigurator);

        $repository = StaticEntityRepository::of(ProductReviewCollection::class, [new AggregationResultCollection()]);
        $resolver = new BuyBoxCmsElementResolver($configuratorLoader, $repository);

        $slot = new CmsSlotEntity();
        $slot->setId('slot-1');
        $slot->setFieldConfig(new FieldConfigCollection([
            new FieldConfig('product', FieldConfig::SOURCE_MAPPED, $product->getId()),
        ]));

        $context = new ProductDetailResolverContext(
            $salesChannelContext,
            new Request(),
            new SalesChannelProductDefinition(),
            $product,
        );

        $resolver->enrich($slot, $context, new ElementDataCollection());

        $buyBox = $slot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $buyBox);
        static::assertSame($loadedConfigurator, $buyBox->getConfiguratorSettings());
    }

    public function testEnrichLoadsConfiguratorWhenSlotProductDiffersFromContextProduct(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $contextProduct = new SalesChannelProductEntity();
        $contextProduct->setId('product-1');

        $slotProduct = new SalesChannelProductEntity();
        $slotProduct->setId('product-2');

        $preloadedConfigurator = new PropertyGroupCollection();
        $slotConfigurator = new PropertyGroupCollection();

        $configuratorLoader = $this->createMock(ProductConfiguratorLoader::class);
        $configuratorLoader->expects($this->once())
            ->method('load')
            ->with($slotProduct, $salesChannelContext)
            ->willReturn($slotConfigurator);

        $repository = StaticEntityRepository::of(ProductReviewCollection::class, [new AggregationResultCollection()]);
        $resolver = new BuyBoxCmsElementResolver($configuratorLoader, $repository);

        $slot = new CmsSlotEntity();
        $slot->setId('slot-1');
        $slot->setFieldConfig(new FieldConfigCollection([
            new FieldConfig('product', FieldConfig::SOURCE_STATIC, $slotProduct->getId()),
        ]));

        $searchResult = static::createStub(EntitySearchResult::class);
        $searchResult->method('getEntities')->willReturn(new SalesChannelProductCollection([$slotProduct]));

        $data = new ElementDataCollection();
        $data->add('product_slot-1', $searchResult);

        $context = new ProductDetailResolverContext(
            $salesChannelContext,
            new Request(),
            new SalesChannelProductDefinition(),
            $contextProduct,
            $preloadedConfigurator,
        );

        $resolver->enrich($slot, $context, $data);

        $buyBox = $slot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $buyBox);
        static::assertSame($slotProduct, $buyBox->getProduct());
        static::assertSame($slotConfigurator, $buyBox->getConfiguratorSettings());
    }

    public function testEnrichLoadsConfiguratorWithPlainEntityResolverContext(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $product = new SalesChannelProductEntity();
        $product->setId('product-1');

        $loadedConfigurator = new PropertyGroupCollection();
        $configuratorLoader = $this->createMock(ProductConfiguratorLoader::class);
        $configuratorLoader->expects($this->once())
            ->method('load')
            ->with($product, $salesChannelContext)
            ->willReturn($loadedConfigurator);

        $repository = StaticEntityRepository::of(ProductReviewCollection::class, [new AggregationResultCollection()]);
        $resolver = new BuyBoxCmsElementResolver($configuratorLoader, $repository);

        $slot = new CmsSlotEntity();
        $slot->setId('slot-1');
        $slot->setFieldConfig(new FieldConfigCollection([
            new FieldConfig('product', FieldConfig::SOURCE_MAPPED, $product->getId()),
        ]));

        $context = new EntityResolverContext(
            $salesChannelContext,
            new Request(),
            new SalesChannelProductDefinition(),
            $product,
        );

        $resolver->enrich($slot, $context, new ElementDataCollection());

        $buyBox = $slot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $buyBox);
        static::assertSame($loadedConfigurator, $buyBox->getConfiguratorSettings());
    }
}
