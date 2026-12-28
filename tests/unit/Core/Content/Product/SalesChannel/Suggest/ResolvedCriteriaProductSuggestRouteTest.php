<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SalesChannel\Suggest;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Events\ProductSuggestCriteriaEvent;
use Shopware\Core\Content\Product\Events\ProductSuggestResultEvent;
use Shopware\Core\Content\Product\Extension\ProductSuggestResolveCriteriaExtension;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Listing\Filter\ManufacturerListingFilterHandler;
use Shopware\Core\Content\Product\SalesChannel\Listing\Filter\PriceListingFilterHandler;
use Shopware\Core\Content\Product\SalesChannel\Listing\Filter\ShippingFreeListingFilterHandler;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\AggregationListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\BehaviorListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\CompositeListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\PagingListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Suggest\AbstractProductSuggestRoute;
use Shopware\Core\Content\Product\SalesChannel\Suggest\ProductSuggestRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Suggest\ResolvedCriteriaProductSuggestRoute;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchBuilderInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Test\TestCaseHelper\CallableClass;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ResolvedCriteriaProductSuggestRoute::class)]
class ResolvedCriteriaProductSuggestRouteTest extends TestCase
{
    private const LISTING_AGGREGATIONS = ['manufacturer', 'price', 'shipping-free-filter'];

    /**
     * @param array<string, mixed> $query
     * @param array<string> $expected
     */
    #[DataProvider('loadProvider')]
    public function testRequestHandling(array $query, array $expected): void
    {
        $decorated = new SuggestRouteStub();
        $route = $this->createRouteWithListingProcessors($decorated);

        $request = new Request(array_merge(['search' => 'foo'], $query));
        $route->load($request, static::createStub(SalesChannelContext::class), new Criteria());

        static::assertInstanceOf(Criteria::class, $decorated->criteria);
        $fields = $decorated->criteria->getFilterFields();

        static::assertSame($expected, $fields);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param list<string> $expected
     */
    #[DataProvider('aggregationFlagProvider')]
    public function testListingAggregationsAreOnlyComputedWhenTheClientAsksForThem(array $query, array $body, array $expected): void
    {
        $decorated = new SuggestRouteStub();
        $route = $this->createRouteWithListingProcessors($decorated);

        $request = new Request(array_merge(['search' => 'foo'], $query), $body);
        $route->load($request, static::createStub(SalesChannelContext::class), new Criteria());

        static::assertInstanceOf(Criteria::class, $decorated->criteria);
        static::assertSame($expected, array_keys($decorated->criteria->getAggregations()));
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string> $expected
     */
    #[DataProvider('requestedAggregationProvider')]
    public function testAggregationsOfTheCriteriaAreKeptUnlessTheClientResetsThem(array $query, array $expected): void
    {
        $decorated = new SuggestRouteStub();
        $route = $this->createRouteWithListingProcessors($decorated);

        $requested = new TermsAggregation('manufacturer', 'product.manufacturerId');
        $criteria = (new Criteria())->addAggregation($requested, new CountAggregation('total', 'product.id'));

        $route->load(new Request(array_merge(['search' => 'foo'], $query)), static::createStub(SalesChannelContext::class), $criteria);

        static::assertInstanceOf(Criteria::class, $decorated->criteria);
        static::assertSame($expected, array_keys($decorated->criteria->getAggregations()));

        if ($query === []) {
            static::assertSame($requested, $decorated->criteria->getAggregation('manufacturer'));
        }
    }

    public static function requestedAggregationProvider(): \Generator
    {
        yield 'without the flag, only the aggregations of the criteria are computed' => [[], ['manufacturer', 'total']];

        yield 'a true flag also resets the aggregations of the criteria' => [['no-aggregations' => '1'], []];

        yield 'a false flag adds the listing aggregations' => [['no-aggregations' => '0'], ['manufacturer', 'total', 'price', 'shipping-free-filter']];
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testListingAggregationsAreComputedWithoutTheFlagBeforeTheNextMajor(): void
    {
        $decorated = new SuggestRouteStub();
        $route = $this->createRouteWithListingProcessors($decorated);

        $route->load(new Request(['search' => 'foo']), static::createStub(SalesChannelContext::class), new Criteria());

        static::assertInstanceOf(Criteria::class, $decorated->criteria);
        static::assertSame(self::LISTING_AGGREGATIONS, array_keys($decorated->criteria->getAggregations()));
    }

    public function testEvents(): void
    {
        $request = new Request();
        $request->query->set('search', 'test');

        $criteria = new Criteria();

        $builder = $this->createMock(ProductSearchBuilderInterface::class);
        $builder->expects($this->once())->method('build');

        $dispatcher = new EventDispatcher();
        $listener = $this->createMock(CallableClass::class);
        $listener->expects($this->exactly(1))->method('__invoke');
        $dispatcher->addListener(ProductSuggestCriteriaEvent::class, $listener);

        $resultListener = $this->createMock(CallableClass::class);
        $resultListener->expects($this->exactly(1))->method('__invoke');
        $dispatcher->addListener(ProductSuggestResultEvent::class, $resultListener);

        $context = static::createStub(SalesChannelContext::class);

        $route = new ResolvedCriteriaProductSuggestRoute(
            $builder,
            $dispatcher,
            static::createStub(AbstractProductSuggestRoute::class),
            new CompositeListingProcessor([]),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $route->load($request, $context, $criteria);
    }

    public function testPublishesExtensionBeforeTheSearchParameterIsRequired(): void
    {
        $request = new Request();
        $context = Generator::generateSalesChannelContext();
        $criteria = new Criteria();
        $response = static::createStub(ProductSuggestRouteResponse::class);

        $builder = $this->createMock(ProductSearchBuilderInterface::class);
        $builder->expects($this->never())->method('build');

        $decorated = $this->createMock(AbstractProductSuggestRoute::class);
        $decorated->expects($this->never())->method('load');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('product-suggest-route.resolve-criteria.pre', static function (ProductSuggestResolveCriteriaExtension $extension) use ($request, $context, $criteria, $response): void {
            static::assertSame(['request' => $request, 'context' => $context, 'criteria' => $criteria], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new ResolvedCriteriaProductSuggestRoute(
            $builder,
            new EventDispatcher(),
            $decorated,
            new CompositeListingProcessor([]),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->load($request, $context, $criteria));
    }

    public function testPreListenersRunBeforeTheCriteriaAreResolved(): void
    {
        $decorated = new SuggestRouteStub();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ProductSuggestResolveCriteriaExtension::onPre(), static function (ProductSuggestResolveCriteriaExtension $extension): void {
            $extension->request->query->set('limit', 7);
        });

        $route = new ResolvedCriteriaProductSuggestRoute(
            static::createStub(ProductSearchBuilderInterface::class),
            new EventDispatcher(),
            $decorated,
            new CompositeListingProcessor([new PagingListingProcessor(new StaticSystemConfigService())]),
            new ExtensionDispatcher($dispatcher),
        );

        $route->load(new Request(['search' => 'foo']), Generator::generateSalesChannelContext(), new Criteria());

        static::assertSame(7, $decorated->criteria?->getLimit());
    }

    public static function loadProvider(): \Generator
    {
        yield 'Test with empty request' => [
            [],
            [
                'product.visibilities.visibility',
                'product.visibilities.salesChannelId',
                'product.active',
            ],
        ];

        yield 'Test with manufacturer filter' => [
            ['manufacturer' => 'foo'],
            [
                'product.visibilities.visibility',
                'product.visibilities.salesChannelId',
                'product.active',
                'product.manufacturerId',
            ],
        ];

        yield 'Test with min price filter' => [
            ['min-price' => 100],
            [
                'product.visibilities.visibility',
                'product.visibilities.salesChannelId',
                'product.active',
                'product.cheapestPrice',
            ],
        ];

        yield 'Test with max price filter' => [
            ['max-price' => 100],
            [
                'product.visibilities.visibility',
                'product.visibilities.salesChannelId',
                'product.active',
                'product.cheapestPrice',
            ],
        ];

        yield 'Test with shipping free filter' => [
            ['shipping-free' => true],
            [
                'product.visibilities.visibility',
                'product.visibilities.salesChannelId',
                'product.active',
                'product.shippingFree',
            ],
        ];
    }

    public static function aggregationFlagProvider(): \Generator
    {
        yield 'without the flag, the listing aggregations are skipped' => [[], [], []];

        yield 'a null flag in the body counts as not sent' => [[], ['no-aggregations' => null], []];

        yield 'a query flag without a value counts as not sent' => [['no-aggregations' => ''], [], []];

        yield 'a true flag skips the listing aggregations' => [['no-aggregations' => '1'], [], []];

        yield 'a false query flag opts in to the listing aggregations' => [['no-aggregations' => '0'], [], self::LISTING_AGGREGATIONS];

        yield 'a false body flag opts in to the listing aggregations' => [[], ['no-aggregations' => false], self::LISTING_AGGREGATIONS];

        yield 'only-aggregations keeps the listing aggregations' => [['only-aggregations' => '1'], [], self::LISTING_AGGREGATIONS];

        yield 'a false only-aggregations flag counts as not sent' => [['only-aggregations' => '0'], [], []];
    }

    private function createRouteWithListingProcessors(SuggestRouteStub $decorated): ResolvedCriteriaProductSuggestRoute
    {
        return new ResolvedCriteriaProductSuggestRoute(
            static::createStub(ProductSearchBuilderInterface::class),
            new EventDispatcher(),
            $decorated,
            new CompositeListingProcessor([
                new PagingListingProcessor(new StaticSystemConfigService()),
                new AggregationListingProcessor(
                    [
                        new ManufacturerListingFilterHandler(),
                        new PriceListingFilterHandler(),
                        new ShippingFreeListingFilterHandler(),
                    ],
                    new EventDispatcher()
                ),
                new BehaviorListingProcessor(),
            ]),
            new ExtensionDispatcher(new EventDispatcher()),
        );
    }
}

/**
 * @internal
 */
class SuggestRouteStub extends AbstractProductSuggestRoute
{
    public ?Criteria $criteria = null;

    public function getDecorated(): AbstractProductSuggestRoute
    {
        throw new DecorationPatternException(self::class);
    }

    public function load(Request $request, SalesChannelContext $context, Criteria $criteria): ProductSuggestRouteResponse
    {
        $this->criteria = $criteria;

        return new ProductSuggestRouteResponse(
            new ProductListingResult('product', 0, new ProductCollection(), null, $criteria, Context::createDefaultContext())
        );
    }
}
