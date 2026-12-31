<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Cms\ProductSlider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\DataResolver\CriteriaCollection;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductSliderStruct;
use Shopware\Core\Content\Product\Cms\ProductSlider\StaticProductProcessor;
use Shopware\Core\Content\Product\Cms\UnavailableParentProductFilter;
use Shopware\Core\Content\Product\Events\ProductSliderStaticCriteriaEvent;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilterFactory;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticSalesChannelRepository;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(StaticProductProcessor::class)]
class StaticProductProcessorTest extends TestCase
{
    private FieldConfigCollection $config;

    private SystemConfigService&MockObject $configService;

    private EventDispatcherInterface&MockObject $eventDispatcher;

    protected function setUp(): void
    {
        $this->config = new FieldConfigCollection();
        $this->configService = $this->createMock(SystemConfigService::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
    }

    public function testGetDecorated(): void
    {
        $this->configService->expects($this->never())->method('getBool');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        $this->expectException(DecorationPatternException::class);
        $this->getProcessor()->getDecorated();
    }

    public function testGetSource(): void
    {
        $this->configService->expects($this->never())->method('getBool');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        static::assertSame('static', $this->getProcessor()->getSource());
    }

    public function testCollect(): void
    {
        $slot = ProductSliderFixture::getSlot($this->config);
        $resolverContext = ProductSliderFixture::getResolverContext();

        $expectedIds = ['product-1', 'product-2'];

        $config = new FieldConfig('products', FieldConfig::SOURCE_STATIC, $expectedIds);
        $this->config->add($config);

        $this->configService->expects($this->never())->method('getBool');

        $this->eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::isInstanceOf(ProductSliderStaticCriteriaEvent::class));

        $collection = $this->getProcessor()->collect($slot, $this->config, $resolverContext);
        static::assertInstanceOf(CriteriaCollection::class, $collection);

        $list = $collection->all();
        static::assertCount(1, $list);

        $list = array_shift($list);
        $criteria = $list['product-slider_id'] ?? null;
        static::assertInstanceOf(Criteria::class, $criteria);

        $ids = $criteria->getIds();
        static::assertSame($expectedIds, $ids);

        static::assertTrue($criteria->hasAssociation('options'));
        static::assertTrue($criteria->getAssociation('options')->hasAssociation('group'));
    }

    public function testCollectEventCanModifyCriteria(): void
    {
        $slot = ProductSliderFixture::getSlot($this->config);
        $resolverContext = ProductSliderFixture::getResolverContext();

        $config = new FieldConfig('products', FieldConfig::SOURCE_STATIC, ['product-1']);
        $this->config->add($config);

        $this->configService->expects($this->never())->method('getBool');

        $this->eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function (ProductSliderStaticCriteriaEvent $event): ProductSliderStaticCriteriaEvent {
                $event->criteria->addAssociation('manufacturer');

                return $event;
            });

        $collection = $this->getProcessor()->collect($slot, $this->config, $resolverContext);
        static::assertInstanceOf(CriteriaCollection::class, $collection);

        $list = $collection->all();
        $list = array_shift($list);
        $criteria = $list['product-slider_id'] ?? null;
        static::assertInstanceOf(Criteria::class, $criteria);
        static::assertTrue($criteria->hasAssociation('manufacturer'));
    }

    public function testEnrichWithAvailableProducts(): void
    {
        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->hideUnavailableProducts(false);

        $this->config->add(new FieldConfig('products', FieldConfig::SOURCE_STATIC, ['product-1', 'product-2']));
        $slot = ProductSliderFixture::getSlot($this->config);
        $resolverContext = ProductSliderFixture::getResolverContext();

        $products = ProductSliderFixture::getProducts();
        $searchResult = ProductSliderFixture::getEntitySearchResult($products);

        $data = new ElementDataCollection();
        $data->add('product-slider_id', $searchResult);

        $this->getProcessor()->enrich($slot, $data, $resolverContext);

        $data = $slot->getData();
        static::assertInstanceOf(ProductSliderStruct::class, $data);

        $products = $data->getProducts();
        static::assertInstanceOf(ProductCollection::class, $products);
        static::assertCount(2, $products);
        static::assertTrue($products->has('product-1'));
        static::assertTrue($products->has('product-2'));
    }

    public function testEnrichRestoresConfiguredProductOrder(): void
    {
        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->hideUnavailableProducts(false);

        // Configure the slot with products in order [product-2, product-1]
        $this->config->add(new FieldConfig('products', FieldConfig::SOURCE_STATIC, ['product-2', 'product-1']));
        $slot = ProductSliderFixture::getSlot($this->config);
        $resolverContext = ProductSliderFixture::getResolverContext();

        // Simulate the DB returning products in a different order (e.g. as merged from another slider)
        $products = ProductSliderFixture::getProducts(); // returns [product-1, product-2]
        $searchResult = ProductSliderFixture::getEntitySearchResult($products);
        $searchResult->assign(['criteria' => new Criteria(['product-1', 'product-2', 'product-2', 'product-1'])]);

        $data = new ElementDataCollection();
        $data->add('product-slider_id', $searchResult);

        $this->getProcessor()->enrich($slot, $data, $resolverContext);

        $enrichedData = $slot->getData();
        static::assertInstanceOf(ProductSliderStruct::class, $enrichedData);

        $enrichedProducts = $enrichedData->getProducts();
        static::assertInstanceOf(ProductCollection::class, $enrichedProducts);
        static::assertCount(2, $enrichedProducts);

        $ids = array_values($enrichedProducts->getIds());
        static::assertSame(['product-2', 'product-1'], $ids, 'Products must be in the configured slider order, not DB order');
    }

    public function testEnrichHideUnavailableProducts(): void
    {
        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->hideUnavailableProducts(true);

        $this->config->add(new FieldConfig('products', FieldConfig::SOURCE_STATIC, ['product-1', 'product-2']));
        $slot = ProductSliderFixture::getSlot($this->config);
        $resolverContext = ProductSliderFixture::getResolverContext();

        $products = ProductSliderFixture::getProducts();
        $searchResult = ProductSliderFixture::getEntitySearchResult($products);

        $data = new ElementDataCollection();
        $data->add('product-slider_id', $searchResult);

        $this->getProcessor()->enrich($slot, $data, $resolverContext);

        $data = $slot->getData();
        static::assertInstanceOf(ProductSliderStruct::class, $data);

        $products = $data->getProducts();
        static::assertInstanceOf(ProductCollection::class, $products);
        static::assertCount(1, $products);
        static::assertTrue($products->has('product-1'));
        static::assertFalse($products->has('product-2'));
    }

    public function testEnrichHidesParentsWithoutAvailableVariant(): void
    {
        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->hideUnavailableProducts(true);

        $this->config->add(new FieldConfig('products', FieldConfig::SOURCE_STATIC, ['sold-out-parent', 'available-parent']));
        $slot = ProductSliderFixture::getSlot($this->config);

        $soldOutParent = new ProductEntity();
        $soldOutParent->setId('sold-out-parent');
        $soldOutParent->setIsCloseout(true);
        $soldOutParent->setStock(10);
        $soldOutParent->setChildCount(2);

        $availableParent = new ProductEntity();
        $availableParent->setId('available-parent');
        $availableParent->setIsCloseout(true);
        $availableParent->setStock(0);
        $availableParent->setChildCount(2);

        $data = new ElementDataCollection();
        $data->add('product-slider_id', ProductSliderFixture::getEntitySearchResult(
            new ProductCollection([$soldOutParent, $availableParent])
        ));

        $processor = $this->getProcessor([
            new AggregationResultCollection([new TermsResult('parentIds', [new Bucket('available-parent', 1, null)])]),
        ]);
        $processor->enrich($slot, $data, ProductSliderFixture::getResolverContext());

        $slider = $slot->getData();
        static::assertInstanceOf(ProductSliderStruct::class, $slider);
        static::assertSame(['available-parent'], array_values($slider->getProducts()?->getIds() ?? []));
    }

    public function testEnrichDoesNothingWithoutSearchResult(): void
    {
        $this->configService->expects($this->never())->method('getBool');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        $slot = ProductSliderFixture::getSlot($this->config);
        $resolverContext = ProductSliderFixture::getResolverContext();
        $data = new ElementDataCollection();

        $this->getProcessor()->enrich($slot, $data, $resolverContext);

        $data = $slot->getData();
        static::assertNull($data);
    }

    public function testEnrichDoesNothingWithoutProducts(): void
    {
        $this->configService->expects($this->never())->method('getBool');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        $slot = ProductSliderFixture::getSlot($this->config);
        $resolverContext = ProductSliderFixture::getResolverContext();

        $searchResult = new EntitySearchResult(
            'tax',
            2,
            new EntityCollection(),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $data = new ElementDataCollection();
        $data->add('product-slider_id', $searchResult);

        $this->getProcessor()->enrich($slot, $data, $resolverContext);

        $data = $slot->getData();
        static::assertNull($data);
    }

    /**
     * @param list<AggregationResultCollection> $variantResults
     */
    private function getProcessor(array $variantResults = []): StaticProductProcessor
    {
        return new StaticProductProcessor(
            $this->configService,
            $this->eventDispatcher,
            new UnavailableParentProductFilter(
                StaticSalesChannelRepository::of(ProductCollection::class, $variantResults),
                new ProductCloseoutFilterFactory(),
                static::createStub(CacheTagCollector::class),
            ),
        );
    }

    private function hideUnavailableProducts(bool $value): void
    {
        $this->configService->expects($this->once())->method('getBool')->willReturn($value);
    }
}
