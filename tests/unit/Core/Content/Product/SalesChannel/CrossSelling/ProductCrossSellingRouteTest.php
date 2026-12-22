<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SalesChannel\CrossSelling;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSelling\ProductCrossSellingCollection;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSelling\ProductCrossSellingDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSelling\ProductCrossSellingEntity;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSellingAssignedProducts\ProductCrossSellingAssignedProductsCollection;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSellingAssignedProducts\ProductCrossSellingAssignedProductsEntity;
use Shopware\Core\Content\Product\Events\ProductCrossSellingStreamCriteriaEvent;
use Shopware\Core\Content\Product\Extension\ProductCrossSellingRouteExtension;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\CrossSelling\CrossSellingElementCollection;
use Shopware\Core\Content\Product\SalesChannel\CrossSelling\ProductCrossSellingRoute;
use Shopware\Core\Content\Product\SalesChannel\CrossSelling\ProductCrossSellingRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Content\ProductStream\ProductStreamException;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilderInterface;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Generator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductCrossSellingRoute::class)]
class ProductCrossSellingRouteTest extends TestCase
{
    /**
     * @var EntityRepository<ProductCrossSellingCollection>&Stub
     */
    private Stub&EntityRepository $crossSellingRepository;

    private Stub&ProductListingLoader $listingLoader;

    private CacheTagCollector&Stub $cacheTagCollector;

    private ProductStreamBuilder&Stub $productStreamBuilder;

    private Connection&Stub $connection;

    private ProductCrossSellingRoute $route;

    protected function setUp(): void
    {
        $this->crossSellingRepository = static::createStub(EntityRepository::class);
        $this->listingLoader = static::createStub(ProductListingLoader::class);
        $this->cacheTagCollector = static::createStub(CacheTagCollector::class);
        $this->connection = static::createStub(Connection::class);
        $this->connection->method('fetchOne')->willReturn(false);
        $this->productStreamBuilder = static::createStub(ProductStreamBuilder::class);
        $this->productStreamBuilder->method('enrichCriteria')->willReturnCallback(static function (Criteria $criteria, mixed ...$_): void {
            $criteria->addFilter(new EqualsFilter('product.product_stream', 'stream'));
        });

        $this->route = $this->createRoute();
    }

    public function testLoadAddsTags(): void
    {
        $productId = Uuid::randomHex();
        $crossSellingId = Uuid::randomHex();
        $streamId = Uuid::randomHex();
        $childId = Uuid::randomHex();
        $childParentId = Uuid::randomHex();

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier($crossSellingId);
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $crossSelling->setProductStreamId($streamId);
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $child = new ProductEntity();
        $child->setUniqueIdentifier($childId);
        $child->setId($childId);
        $child->setParentId($childParentId);

        $this->listingLoader->method('load')->willReturn(
            new EntitySearchResult(
                'product',
                1,
                new ProductCollection([$child]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $calls = [
            [EntityCacheKeyGenerator::buildStreamTag($streamId)],
            [
                EntityCacheKeyGenerator::buildProductTag($productId),
                EntityCacheKeyGenerator::buildProductTag($childId),
                EntityCacheKeyGenerator::buildProductTag($childParentId),
            ],
        ];
        $matcher = $this->exactly(\count($calls));
        $cacheTagCollector = $this->createMock(CacheTagCollector::class);
        $cacheTagCollector->expects($matcher)
            ->method('addTag')
            ->willReturnCallback(static function (string ...$tags) use ($matcher, $calls): void {
                self::assertSame($calls[$matcher->numberOfInvocations() - 1], $tags);
            });

        $this->createRoute($cacheTagCollector)->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria());
    }

    public function testLoadByStreamPropagatesDirectVariantState(): void
    {
        $productId = Uuid::randomHex();
        $crossSellingId = Uuid::randomHex();
        $streamId = Uuid::randomHex();

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier($crossSellingId);
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $crossSelling->setProductStreamId($streamId);
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $this->productStreamBuilder->method('enrichCriteria')->willReturnCallback(static function (Criteria $criteria, string $id, mixed ...$_) use ($streamId): void {
            static::assertSame($streamId, $id);
            $criteria->addFilter(new EqualsFilter('product.product_stream', $streamId));
            $criteria->addState(ProductListingLoader::STATE_SKIP_ADD_GROUPING);
        });

        $listingLoader = $this->createMock(ProductListingLoader::class);
        $listingLoader->expects($this->once())
            ->method('load')
            ->willReturnCallback(function (Criteria $criteria): EntitySearchResult {
                static::assertTrue($criteria->hasState(ProductListingLoader::STATE_SKIP_ADD_GROUPING));

                return new EntitySearchResult(
                    'product',
                    0,
                    new ProductCollection(),
                    null,
                    $criteria,
                    Context::createDefaultContext()
                );
            });

        $this->createRoute(listingLoader: $listingLoader)->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria());
    }

    public function testLoadByStreamIgnoresPartialFieldSelection(): void
    {
        $productId = Uuid::randomHex();
        $crossSellingProductId = Uuid::randomHex();

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier(Uuid::randomHex());
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $crossSelling->setProductStreamId(Uuid::randomHex());
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $listingLoader = $this->createMock(ProductListingLoader::class);
        $listingLoader->expects($this->once())
            ->method('load')
            ->willReturnCallback(static fn (Criteria $criteria): EntitySearchResult => self::searchProducts($criteria, $crossSellingProductId));

        $element = $this->createRoute(listingLoader: $listingLoader)
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), (new Criteria())->addFields(['id', 'name']))
            ->getResult()
            ->first();

        static::assertNotNull($element);
        static::assertSame([$crossSellingProductId], array_values($element->getProducts()->getIds()));
        static::assertSame(1, $element->getTotal());
    }

    public function testLoadDropsThePartialFieldSelectionBeforeTheCriteriaEvents(): void
    {
        $productId = Uuid::randomHex();
        $crossSellingProductId = Uuid::randomHex();

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier(Uuid::randomHex());
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $crossSelling->setProductStreamId(Uuid::randomHex());
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $listingLoader = $this->createMock(ProductListingLoader::class);
        $listingLoader->expects($this->once())
            ->method('load')
            ->willReturnCallback(static fn (Criteria $criteria): EntitySearchResult => self::searchProducts($criteria, $crossSellingProductId));

        // excludeFields() is the documented way to drop heavy columns, but it rejects a criteria that
        // still carries an addFields() selection, so the subscriber must not see one
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(
            ProductCrossSellingStreamCriteriaEvent::class,
            static function (ProductCrossSellingStreamCriteriaEvent $event): void {
                $event->getCriteria()->excludeFields(['description']);
            }
        );

        $route = new ProductCrossSellingRoute(
            $this->crossSellingRepository,
            $eventDispatcher,
            $this->productStreamBuilder,
            static::createStub(SalesChannelRepository::class),
            static::createStub(SystemConfigService::class),
            $listingLoader,
            static::createStub(AbstractProductCloseoutFilterFactory::class),
            $this->cacheTagCollector,
            $this->connection,
            new ExtensionDispatcher(new EventDispatcher()),
            static::createStub(LoggerInterface::class),
        );

        $element = $route
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), (new Criteria())->addFields(['id', 'name']))
            ->getResult()
            ->first();

        static::assertNotNull($element);
        static::assertSame([$crossSellingProductId], array_values($element->getProducts()->getIds()));
    }

    public function testLoadByIdsIgnoresPartialFieldSelection(): void
    {
        $productId = Uuid::randomHex();
        $crossSellingProductId = Uuid::randomHex();

        $assignedProduct = new ProductCrossSellingAssignedProductsEntity();
        $assignedProduct->setUniqueIdentifier(Uuid::randomHex());
        $assignedProduct->setProductId($crossSellingProductId);
        $assignedProduct->setPosition(1);

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier(Uuid::randomHex());
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_LIST);
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');
        $crossSelling->setAssignedProducts(new ProductCrossSellingAssignedProductsCollection([$assignedProduct]));

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $productRepository = $this->createMock(SalesChannelRepository::class);
        $productRepository->expects($this->once())
            ->method('search')
            ->willReturnCallback(static fn (Criteria $criteria): EntitySearchResult => self::searchProducts($criteria, $crossSellingProductId));

        $element = $this->createRoute(productRepository: $productRepository)
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), (new Criteria())->addFields(['id', 'name']))
            ->getResult()
            ->first();

        static::assertNotNull($element);
        static::assertSame([$crossSellingProductId], array_values($element->getProducts()->getIds()));
        static::assertSame(1, $element->getTotal());
    }

    public function testLoadAlwaysAddsStreamTagForStreamCrossSelling(): void
    {
        $productId = Uuid::randomHex();
        $crossSellingId = Uuid::randomHex();
        $streamId = Uuid::randomHex();

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier($crossSellingId);
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $crossSelling->setProductStreamId($streamId);
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $this->listingLoader->method('load')->willReturn(
            new EntitySearchResult(
                'product',
                0,
                new ProductCollection(),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $observedTags = [];
        $this->cacheTagCollector
            ->method('addTag')
            ->willReturnCallback(static function (string ...$tags) use (&$observedTags): void {
                foreach ($tags as $tag) {
                    $observedTags[] = $tag;
                }
            });

        $this->route->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria());

        static::assertContains(
            EntityCacheKeyGenerator::buildStreamTag($streamId),
            $observedTags,
            'Stream tag must be added unconditionally so product_stream_filter writes invalidate cross-selling responses.'
        );
    }

    public function testLoadByStreamExcludesTheCurrentProduct(): void
    {
        $productId = Uuid::randomHex();

        $criteria = $this->loadStreamCriteria($productId);

        static::assertContainsEquals(
            new NotFilter(NotFilter::CONNECTION_OR, [
                new EqualsFilter('product.id', $productId),
                new EqualsFilter('product.parentId', $productId),
            ]),
            $criteria->getFilters()
        );
    }

    public function testLoadByStreamExcludesTheCompleteVariantFamilyOfTheCurrentVariant(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $criteria = $this->loadStreamCriteria($variantId, $parentId);

        static::assertContainsEquals(
            new NotFilter(NotFilter::CONNECTION_OR, [
                new EqualsFilter('product.id', $parentId),
                new EqualsFilter('product.parentId', $parentId),
            ]),
            $criteria->getFilters(),
            'Variant grouping and main variant resolution would otherwise resolve a sibling variant back to the currently viewed variant.'
        );
    }

    public function testLoadByStreamFallsBackToBuildFiltersForInterfaceOnlyBuilder(): void
    {
        $productId = Uuid::randomHex();
        $crossSellingId = Uuid::randomHex();
        $streamId = Uuid::randomHex();

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier($crossSellingId);
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $crossSelling->setProductStreamId($streamId);
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        // A builder that only implements the deprecated interface (e.g. a decorator that has not yet adopted
        // AbstractProductStreamBuilder). The route must fall back to buildFilters() without a TypeError, add
        // the stream filters and leave display-as-group enabled (no skip-grouping state).
        $productStreamBuilder = $this->createMock(ProductStreamBuilderInterface::class);
        $productStreamBuilder->expects($this->once())
            ->method('buildFilters')
            ->willReturn([new EqualsFilter('product.product_stream', $streamId)]);

        $listingLoader = $this->createMock(ProductListingLoader::class);
        $listingLoader->expects($this->once())
            ->method('load')
            ->willReturnCallback(function (Criteria $criteria) use ($streamId): EntitySearchResult {
                static::assertContainsEquals(new EqualsFilter('product.product_stream', $streamId), $criteria->getFilters());
                static::assertFalse($criteria->hasState(ProductListingLoader::STATE_SKIP_ADD_GROUPING));

                return new EntitySearchResult(
                    'product',
                    0,
                    new ProductCollection(),
                    null,
                    $criteria,
                    Context::createDefaultContext()
                );
            });

        $route = new ProductCrossSellingRoute(
            $this->crossSellingRepository,
            static::createStub(EventDispatcherInterface::class),
            $productStreamBuilder,
            static::createStub(SalesChannelRepository::class),
            static::createStub(SystemConfigService::class),
            $listingLoader,
            static::createStub(AbstractProductCloseoutFilterFactory::class),
            $this->cacheTagCollector,
            $this->connection,
            new ExtensionDispatcher(new EventDispatcher()),
            static::createStub(LoggerInterface::class),
        );

        $route->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria());
    }

    public function testLoadByStreamReturnsAnEmptyElementAndLogsAWarningForABrokenStream(): void
    {
        $productId = Uuid::randomHex();
        $streamId = Uuid::randomHex();
        $crossSelling = $this->stubStreamCrossSelling($productId, $streamId);

        $exception = ProductStreamException::noFilters($streamId);
        $productStreamBuilder = static::createStub(ProductStreamBuilder::class);
        $productStreamBuilder->method('enrichCriteria')->willThrowException($exception);

        $listingLoader = $this->createMock(ProductListingLoader::class);
        $listingLoader->expects($this->never())->method('load');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Product stream configured for cross-selling has no usable filters.',
                [
                    'productStreamId' => $streamId,
                    'exception' => $exception,
                ]
            );

        $observedTags = [];
        $this->cacheTagCollector
            ->method('addTag')
            ->willReturnCallback(static function (string ...$tags) use (&$observedTags): void {
                foreach ($tags as $tag) {
                    $observedTags[] = $tag;
                }
            });

        $element = $this->createRoute(listingLoader: $listingLoader, productStreamBuilder: $productStreamBuilder, logger: $logger)
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())
            ->getResult()
            ->first();

        static::assertNotNull($element);
        static::assertSame($crossSelling, $element->getCrossSelling());
        static::assertSame($streamId, $element->getStreamId());
        static::assertCount(0, $element->getProducts());
        static::assertSame(0, $element->getTotal());
        static::assertContains(
            EntityCacheKeyGenerator::buildStreamTag($streamId),
            $observedTags,
            'The cached response must be invalidated once the stream gets usable filters.'
        );
    }

    public function testLoadByStreamSelectsAllProductsForAnEmptyStream(): void
    {
        $productId = Uuid::randomHex();
        $streamId = Uuid::randomHex();
        $this->stubStreamCrossSelling($productId, $streamId);

        $productStreamBuilder = static::createStub(ProductStreamBuilder::class);
        $productStreamBuilder->method('enrichCriteria')->willThrowException(ProductStreamException::emptyProductStream($streamId));

        $crossSellingProduct = new ProductEntity();
        $crossSellingProduct->setId(Uuid::randomHex());
        $crossSellingProduct->setUniqueIdentifier($crossSellingProduct->getId());

        $listingLoader = $this->createMock(ProductListingLoader::class);
        $listingLoader->expects($this->once())
            ->method('load')
            ->willReturnCallback(static function (Criteria $criteria) use ($productId, $crossSellingProduct): EntitySearchResult {
                static::assertEquals(
                    [
                        new NotFilter(NotFilter::CONNECTION_OR, [
                            new EqualsFilter('product.id', $productId),
                            new EqualsFilter('product.parentId', $productId),
                        ]),
                    ],
                    $criteria->getFilters()
                );

                return new EntitySearchResult(
                    'product',
                    1,
                    new ProductCollection([$crossSellingProduct]),
                    null,
                    $criteria,
                    Context::createDefaultContext()
                );
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $element = $this->createRoute(listingLoader: $listingLoader, productStreamBuilder: $productStreamBuilder, logger: $logger)
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())
            ->getResult()
            ->first();

        static::assertNotNull($element);
        static::assertSame([$crossSellingProduct], array_values($element->getProducts()->getElements()));
        static::assertSame(1, $element->getTotal());
    }

    public function testPublishesExtension(): void
    {
        $productId = Uuid::randomHex();
        $request = new Request();
        $context = Generator::generateSalesChannelContext();
        $criteria = new Criteria();
        $response = new ProductCrossSellingRouteResponse(new CrossSellingElementCollection());

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('product-cross-selling-route.load.pre', static function (ProductCrossSellingRouteExtension $extension) use ($productId, $request, $context, $criteria, $response): void {
            static::assertSame(['productId' => $productId, 'request' => $request, 'context' => $context, 'criteria' => $criteria], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new ProductCrossSellingRoute(
            static::createStub(EntityRepository::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(ProductStreamBuilder::class),
            static::createStub(SalesChannelRepository::class),
            static::createStub(SystemConfigService::class),
            static::createStub(ProductListingLoader::class),
            static::createStub(AbstractProductCloseoutFilterFactory::class),
            static::createStub(CacheTagCollector::class),
            static::createStub(Connection::class),
            new ExtensionDispatcher($dispatcher),
            static::createStub(LoggerInterface::class),
        );

        static::assertSame($response, $route->load($productId, $request, $context, $criteria));
    }

    public function testLoadByIdsSkipsRootProductIdQuery(): void
    {
        $productId = Uuid::randomHex();
        $assignedProductId = Uuid::randomHex();

        $assignedProduct = new ProductCrossSellingAssignedProductsEntity();
        $assignedProduct->setUniqueIdentifier(Uuid::randomHex());
        $assignedProduct->setProductId($assignedProductId);
        $assignedProduct->setPosition(1);

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier(Uuid::randomHex());
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_LIST);
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');
        $crossSelling->setAssignedProducts(new ProductCrossSellingAssignedProductsCollection([$assignedProduct]));

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult('product_cross_selling', 1, new ProductCrossSellingCollection([$crossSelling]), null, new Criteria(), Context::createDefaultContext())
        );

        $productRepository = static::createStub(SalesChannelRepository::class);
        $productRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria): EntitySearchResult => self::searchProducts($criteria, $assignedProductId)
        );

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')
            ->willThrowException(new \RuntimeException('Root product lookup should not run for product list cross-sellings.'));

        $result = $this->createRoute(productRepository: $productRepository, connection: $connection)
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())
            ->getResult();

        static::assertCount(1, $result);
        static::assertSame(1, $result->first()?->getTotal());
    }

    public function testLoadByIdsChecksVariantAvailabilityOfParentsOnElasticsearch(): void
    {
        $productId = Uuid::randomHex();
        $parentId = Uuid::randomHex();

        $assignedProduct = new ProductCrossSellingAssignedProductsEntity();
        $assignedProduct->setUniqueIdentifier(Uuid::randomHex());
        $assignedProduct->setProductId($parentId);
        $assignedProduct->setPosition(1);

        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier(Uuid::randomHex());
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_LIST);
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');
        $crossSelling->setAssignedProducts(new ProductCrossSellingAssignedProductsCollection([$assignedProduct]));

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult('product_cross_selling', 1, new ProductCrossSellingCollection([$crossSelling]), null, new Criteria(), Context::createDefaultContext())
        );

        $parent = new ProductEntity();
        $parent->setUniqueIdentifier($parentId);
        $parent->setId($parentId);
        $parent->setChildCount(2);

        $productRepository = $this->createMock(SalesChannelRepository::class);
        $productRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria): EntitySearchResult => new EntitySearchResult('product', 1, new ProductCollection([$parent]), null, $criteria, Context::createDefaultContext())
        );

        $parentCheckCriteria = null;
        $productRepository->expects($this->once())
            ->method('aggregate')
            ->willReturnCallback(static function (Criteria $criteria) use (&$parentCheckCriteria, $parentId): AggregationResultCollection {
                $parentCheckCriteria = $criteria;

                return new AggregationResultCollection([new TermsResult('parentIds', [new Bucket($parentId, 1, null)])]);
            });

        $element = $this->createRoute(productRepository: $productRepository)
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())
            ->getResult()
            ->first();

        static::assertNotNull($element);
        static::assertSame([$parentId], array_values($element->getProducts()->getIds()), 'A parent with an available variant stays in the cross-selling');
        static::assertInstanceOf(Criteria::class, $parentCheckCriteria);
        static::assertTrue(
            $parentCheckCriteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE),
            'The variant availability check of parents runs on every product detail page and must be allowed to use Elasticsearch'
        );
    }

    public function testLoadByMultipleStreamsFetchesRootProductIdOnlyOnce(): void
    {
        $productId = Uuid::randomHex();
        $parentId = Uuid::randomHex();

        $first = new ProductCrossSellingEntity();
        $first->setUniqueIdentifier(Uuid::randomHex());
        $first->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $first->setProductStreamId(Uuid::randomHex());
        $first->setProductId($parentId);
        $first->setLimit(10);
        $first->setSortBy('name');
        $first->setSortDirection('ASC');

        $second = new ProductCrossSellingEntity();
        $second->setUniqueIdentifier(Uuid::randomHex());
        $second->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $second->setProductStreamId(Uuid::randomHex());
        $second->setProductId($parentId);
        $second->setLimit(10);
        $second->setSortBy('name');
        $second->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult('product_cross_selling', 2, new ProductCrossSellingCollection([$first, $second]), null, new Criteria(), Context::createDefaultContext())
        );

        $fetchCount = 0;
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static function () use (&$fetchCount, $parentId): string {
            ++$fetchCount;

            return $parentId;
        });

        $listingLoader = static::createStub(ProductListingLoader::class);
        $listingLoader->method('load')->willReturn(
            new EntitySearchResult('product', 0, new ProductCollection(), null, new Criteria(), Context::createDefaultContext())
        );

        $result = $this->createRoute(listingLoader: $listingLoader, connection: $connection)
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())
            ->getResult();

        static::assertCount(2, $result);
        static::assertSame(1, $fetchCount);
    }

    /**
     * Loads a single stream cross-selling of the product and returns the criteria it was loaded with.
     *
     * @param string|null $parentId parent of the loaded product, which also owns the cross-selling because
     *                              variants inherit the cross-sellings of their parent
     */
    private function loadStreamCriteria(string $productId, ?string $parentId = null): Criteria
    {
        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier(Uuid::randomHex());
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $crossSelling->setProductStreamId(Uuid::randomHex());
        $crossSelling->setProductId($parentId ?? $productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($parentId ?? false);

        $streamCriteria = null;
        $listingLoader = $this->createMock(ProductListingLoader::class);
        $listingLoader->expects($this->once())
            ->method('load')
            ->willReturnCallback(static function (Criteria $criteria) use (&$streamCriteria): EntitySearchResult {
                $streamCriteria = $criteria;

                return new EntitySearchResult(
                    'product',
                    0,
                    new ProductCollection(),
                    null,
                    $criteria,
                    Context::createDefaultContext()
                );
            });

        $this->createRoute(listingLoader: $listingLoader, connection: $connection)
            ->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria());

        static::assertInstanceOf(Criteria::class, $streamCriteria);

        return $streamCriteria;
    }

    /**
     * Emulates the reader: an allowlist field selection hydrates PartialEntity instances into a generic
     * EntityCollection, which the cross selling elements are not typed against.
     *
     * @return EntitySearchResult<covariant EntityCollection<Entity>>
     */
    private static function searchProducts(Criteria $criteria, string $productId): EntitySearchResult
    {
        if ($criteria->getFields() !== []) {
            $partial = new PartialEntity();
            $partial->setUniqueIdentifier($productId);
            $partial->assign(['id' => $productId]);
            $partial->internalSetEntityData(ProductDefinition::ENTITY_NAME, new FieldVisibility([]));

            $products = new EntityCollection([$partial]);
        } else {
            $product = new ProductEntity();
            $product->setUniqueIdentifier($productId);
            $product->setId($productId);

            $products = new ProductCollection([$product]);
        }

        return new EntitySearchResult(
            'product',
            1,
            $products,
            null,
            $criteria,
            Context::createDefaultContext()
        );
    }

    /**
     * @param SalesChannelRepository<ProductCollection>|null $productRepository
     */
    private function createRoute(
        ?CacheTagCollector $cacheTagCollector = null,
        ?ProductListingLoader $listingLoader = null,
        ?SalesChannelRepository $productRepository = null,
        ?Connection $connection = null,
        ?ProductStreamBuilder $productStreamBuilder = null,
        ?LoggerInterface $logger = null,
    ): ProductCrossSellingRoute {
        return new ProductCrossSellingRoute(
            $this->crossSellingRepository,
            static::createStub(EventDispatcherInterface::class),
            $productStreamBuilder ?? $this->productStreamBuilder,
            $productRepository ?? static::createStub(SalesChannelRepository::class),
            static::createStub(SystemConfigService::class),
            $listingLoader ?? $this->listingLoader,
            static::createStub(AbstractProductCloseoutFilterFactory::class),
            $cacheTagCollector ?? $this->cacheTagCollector,
            $connection ?? $this->connection,
            new ExtensionDispatcher(new EventDispatcher()),
            $logger ?? static::createStub(LoggerInterface::class),
        );
    }

    private function stubStreamCrossSelling(string $productId, string $streamId): ProductCrossSellingEntity
    {
        $crossSelling = new ProductCrossSellingEntity();
        $crossSelling->setUniqueIdentifier(Uuid::randomHex());
        $crossSelling->setType(ProductCrossSellingDefinition::TYPE_PRODUCT_STREAM);
        $crossSelling->setProductStreamId($streamId);
        $crossSelling->setProductId($productId);
        $crossSelling->setLimit(10);
        $crossSelling->setSortBy('name');
        $crossSelling->setSortDirection('ASC');

        $this->crossSellingRepository->method('search')->willReturn(
            new EntitySearchResult(
                'product_cross_selling',
                1,
                new ProductCrossSellingCollection([$crossSelling]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        return $crossSelling;
    }
}
