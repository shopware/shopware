<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Cms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\EntityResolverContext;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductBoxStruct;
use Shopware\Core\Content\Product\Cms\ProductBoxCmsElementResolver;
use Shopware\Core\Content\Product\Cms\UnavailableParentProductFilter;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ProductBoxCmsElementResolver::class)]
class ProductBoxCmsElementResolverTest extends TestCase
{
    private ProductBoxCmsElementResolver $boxCmsElementResolver;

    private Stub&SystemConfigService $systemConfig;

    private Stub&UnavailableParentProductFilter $unavailableParentProductFilter;

    protected function setUp(): void
    {
        $this->systemConfig = static::createStub(SystemConfigService::class);
        $this->unavailableParentProductFilter = static::createStub(UnavailableParentProductFilter::class);

        $this->boxCmsElementResolver = new ProductBoxCmsElementResolver(
            $this->systemConfig,
            $this->unavailableParentProductFilter,
        );
    }

    public function testGetType(): void
    {
        static::assertSame('product-box', $this->boxCmsElementResolver->getType());
    }

    public function testCollectWithEmptyConfig(): void
    {
        $resolverContext = new ResolverContext(static::createStub(SalesChannelContext::class), new Request());

        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('id');
        $slot->setType('product-box');
        $slot->setFieldConfig(new FieldConfigCollection());

        $collection = $this->boxCmsElementResolver->collect($slot, $resolverContext);

        static::assertNull($collection);
    }

    public function testCollectWithEmptyStaticConfig(): void
    {
        $resolverContext = new ResolverContext(static::createStub(SalesChannelContext::class), new Request());

        $fieldConfig = new FieldConfigCollection([
            new FieldConfig('products', FieldConfig::SOURCE_STATIC, []),
        ]);

        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('id');
        $slot->setType('product-box');
        $slot->setFieldConfig($fieldConfig);

        $collection = $this->boxCmsElementResolver->collect($slot, $resolverContext);

        static::assertNull($collection);
    }

    public function testCollectWithStaticConfig(): void
    {
        $resolverContext = new ResolverContext(static::createStub(SalesChannelContext::class), new Request());

        $productId = Uuid::randomHex();
        $fieldConfig = new FieldConfigCollection([
            new FieldConfig('product', FieldConfig::SOURCE_STATIC, $productId),
        ]);

        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('id');
        $slot->setType('product-box');
        $slot->setFieldConfig($fieldConfig);

        $collection = $this->boxCmsElementResolver->collect($slot, $resolverContext);

        static::assertNotNull($collection);
        static::assertCount(1, $collection->all());

        $criteria = $collection->all()[ProductDefinition::class]['product_id'];
        static::assertSame([$productId], $criteria->getIds());
        static::assertTrue($criteria->hasAssociation('manufacturer'));
        static::assertTrue($criteria->hasAssociation('options'));
        static::assertTrue($criteria->getAssociation('options')->hasAssociation('group'));
    }

    public function testCollectWithMappedConfigButWithoutEntityResolverContext(): void
    {
        $resolverContext = new ResolverContext(static::createStub(SalesChannelContext::class), new Request());

        $fieldConfig = new FieldConfigCollection([
            new FieldConfig('product', FieldConfig::SOURCE_MAPPED, 'category.products'),
        ]);

        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('id');
        $slot->setType('product-box');
        $slot->setFieldConfig($fieldConfig);

        $collection = $this->boxCmsElementResolver->collect($slot, $resolverContext);

        static::assertNull($collection);
    }

    public function testEnrichWithNoProductConfig(): void
    {
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $resolverContext = new ResolverContext($salesChannelContext, new Request());
        $result = new ElementDataCollection();
        $fieldConfig = new FieldConfigCollection();

        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('id');
        $slot->setType('');
        $slot->setFieldConfig($fieldConfig);

        $this->boxCmsElementResolver->enrich($slot, $resolverContext, $result);

        /** @var ProductBoxStruct|null $productBoxStruct */
        $productBoxStruct = $slot->getData();

        static::assertInstanceOf(ProductBoxStruct::class, $productBoxStruct);

        $product = $productBoxStruct->getProduct();
        static::assertNull($product);
    }

    public function testEnrichWithProductConfigIsMapped(): void
    {
        $productId = Uuid::randomHex();
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $product = new SalesChannelProductEntity();
        $product->setId($productId);
        $product->setUniqueIdentifier('product1');

        $resolverContext = new EntityResolverContext($salesChannelContext, new Request(), static::createStub(SalesChannelProductDefinition::class), $product);
        $result = new ElementDataCollection();
        $fieldConfig = new FieldConfigCollection([
            new FieldConfig('product', FieldConfig::SOURCE_MAPPED, $productId),
        ]);

        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('id');
        $slot->setType('');
        $slot->setFieldConfig($fieldConfig);

        $this->boxCmsElementResolver->enrich($slot, $resolverContext, $result);

        /** @var ProductBoxStruct|null $productBoxStruct */
        $productBoxStruct = $slot->getData();

        static::assertInstanceOf(ProductBoxStruct::class, $productBoxStruct);

        $product = $productBoxStruct->getProduct();
        static::assertNotNull($product);
        static::assertSame($productId, $product->getId());
    }

    #[DataProvider('enrichDataProvider')]
    public function testEnrich(bool $closeout, bool $hidden, int $availableStock): void
    {
        if ($hidden) {
            $this->systemConfig->method('getBool')->willReturn(true);
        }

        $salesChannelId = 'f3489c46df62422abdea4aa1bb03511c';
        $productId = Uuid::randomHex();
        $product = new SalesChannelProductEntity();
        $product->setId($productId);
        $product->setStock($availableStock);
        $product->setIsCloseout($closeout);
        $product->setAvailableStock($availableStock);
        $product->internalSetEntityData('product', new FieldVisibility([]));

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);

        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn($salesChannelId);
        $salesChannelContext->method('getSalesChannel')->willReturn($salesChannel);

        $resolverContext = new ResolverContext($salesChannelContext, new Request());
        $result = new ElementDataCollection();
        $result->add('product_id', new EntitySearchResult(
            'product',
            1,
            new ProductCollection([$product]),
            null,
            new Criteria(),
            $resolverContext->getSalesChannelContext()->getContext()
        ));

        $fieldConfig = new FieldConfigCollection();
        $fieldConfig->add(new FieldConfig('product', FieldConfig::SOURCE_STATIC, $productId));

        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('id');
        $slot->setType('');
        $slot->setFieldConfig($fieldConfig);

        $this->boxCmsElementResolver->enrich($slot, $resolverContext, $result);

        /** @var ProductBoxStruct|null $productBoxStruct */
        $productBoxStruct = $slot->getData();

        static::assertInstanceOf(ProductBoxStruct::class, $productBoxStruct);

        $product = $productBoxStruct->getProduct();

        if ($closeout && $hidden && $availableStock === 0) {
            static::assertNull($product);
        } else {
            static::assertNotNull($product);
            static::assertSame($productId, $product->getId());
        }
    }

    #[DataProvider('closeoutParentProvider')]
    public function testEnrichShowsCloseoutParentOnlyWithAvailableVariant(int $parentStock, bool $hasAvailableVariant): void
    {
        $this->systemConfig->method('getBool')->willReturn(true);
        $this->unavailableParentProductFilter->method('filter')->willReturnCallback(
            static fn (ProductCollection $products): ProductCollection => $hasAvailableVariant ? $products : new ProductCollection()
        );

        $productId = Uuid::randomHex();
        $product = new SalesChannelProductEntity();
        $product->setId($productId);
        $product->setStock($parentStock);
        $product->setIsCloseout(true);
        $product->setChildCount(2);
        $product->internalSetEntityData('product', new FieldVisibility([]));

        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn('f3489c46df62422abdea4aa1bb03511c');

        $resolverContext = new ResolverContext($salesChannelContext, new Request());
        $result = new ElementDataCollection();
        $result->add('product_id', new EntitySearchResult(
            'product',
            1,
            new ProductCollection([$product]),
            null,
            new Criteria(),
            $resolverContext->getSalesChannelContext()->getContext()
        ));

        $fieldConfig = new FieldConfigCollection();
        $fieldConfig->add(new FieldConfig('product', FieldConfig::SOURCE_STATIC, $productId));

        $slot = new CmsSlotEntity();
        $slot->setUniqueIdentifier('id');
        $slot->setType('');
        $slot->setFieldConfig($fieldConfig);

        $this->boxCmsElementResolver->enrich($slot, $resolverContext, $result);

        $productBoxStruct = $slot->getData();

        static::assertInstanceOf(ProductBoxStruct::class, $productBoxStruct);
        static::assertSame($hasAvailableVariant ? $product : null, $productBoxStruct->getProduct());
    }

    /**
     * @return iterable<string, array{parentStock: int, hasAvailableVariant: bool}>
     */
    public static function closeoutParentProvider(): iterable
    {
        yield 'parent without own stock is shown when a variant is available' => ['parentStock' => 0, 'hasAvailableVariant' => true];
        yield 'parent without own stock is hidden when no variant is available' => ['parentStock' => 0, 'hasAvailableVariant' => false];
        yield 'parent with own stock is hidden when no variant is available' => ['parentStock' => 10, 'hasAvailableVariant' => false];
    }

    /**
     * @return iterable<array<bool|int>> closeout, hidden, availableStock
     */
    public static function enrichDataProvider(): iterable
    {
        yield 'visible product with stock is enriched' => [false, false, 1];
        yield 'hidden product with stock is enriched when closeout is disabled' => [false, true, 1];
        yield 'closeout product with stock is enriched when it is visible' => [true, false, 1];
        yield 'hidden closeout product with stock is enriched' => [true, true, 1];
        yield 'hidden closeout product without stock is not enriched' => [true, true, 0];
    }
}
