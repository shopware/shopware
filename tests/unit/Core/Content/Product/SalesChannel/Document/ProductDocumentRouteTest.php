<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SalesChannel\Document;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductDocument\ProductDocumentCollection;
use Shopware\Core\Content\Product\Aggregate\ProductDocument\ProductDocumentEntity;
use Shopware\Core\Content\Product\Exception\ProductNotFoundException;
use Shopware\Core\Content\Product\Extension\ProductDocumentRouteExtension;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\Document\ProductDocumentRoute;
use Shopware\Core\Content\Product\SalesChannel\Document\ProductDocumentRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Cache\Event\AddCacheTagEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticSalesChannelRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductDocumentRoute::class)]
class ProductDocumentRouteTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $tags = [];

    /**
     * @var list<Criteria>
     */
    private array $aggregatedCriteria = [];

    /**
     * @var list<Criteria>
     */
    private array $documentCriteria = [];

    public function testLoadSearchesTheDocumentsWithAPublicFile(): void
    {
        $variantId = Uuid::randomHex();
        $productCriteria = null;
        $publicDoc = $this->createDocument('media-1', 0);
        $privateDoc = $this->createDocument('media-2', 1);
        $publicMedia = $this->createMedia('media-1');
        $documentRepository = $this->createDocumentRepository([], [new ProductDocumentCollection([$publicDoc, $privateDoc])]);
        $mediaRepository = new StaticEntityRepository([new MediaCollection([$publicMedia])]);

        $result = $this->createRoute(
            [static function (Criteria $criteria) use (&$productCriteria, $variantId): array {
                $productCriteria = $criteria;

                return [self::createProduct($variantId, null)];
            }],
            $documentRepository,
            $mediaRepository,
        )->load($variantId, new Request(), Generator::generateSalesChannelContext(), new Criteria())->getResult();

        static::assertInstanceOf(Criteria::class, $productCriteria);
        static::assertSame([$variantId], $productCriteria->getIds());
        static::assertSame(['parentId'], $productCriteria->getFields());

        static::assertSame([], $this->aggregatedCriteria);

        $documentCriteria = $this->documentCriteria[0];
        static::assertEquals([new EqualsFilter('product.id', $variantId)], $documentCriteria->getFilters());
        static::assertSame([], $documentCriteria->getSorting());
        static::assertSame(Criteria::TOTAL_COUNT_MODE_NONE, $documentCriteria->getTotalCountMode());

        static::assertSame(['media-1', 'media-2'], $mediaRepository->searchedCriteria[0]->getIds());
        static::assertEquals([
            new EqualsFilter('private', false),
            new NotEqualsFilter('path', null),
        ], $mediaRepository->searchedCriteria[0]->getFilters());

        static::assertSame([$publicDoc], array_values($result->getEntities()->getElements()));
        static::assertSame(1, $result->getTotal());
        static::assertSame($publicMedia, $publicDoc->getMedia());
    }

    public function testLoadSortsUnpaginatedDocumentsByPositionAndId(): void
    {
        $productId = Uuid::randomHex();
        $media = $this->createMedia('media-1');

        $posTwo = $this->createDocument('media-1', 2, '01900000000070008000000000000001');
        $posOneHighId = $this->createDocument('media-1', 1, '01900000000070008000000000000003');
        $posOneLowId = $this->createDocument('media-1', 1, '01900000000070008000000000000002');

        $result = $this->createRoute(
            [[self::createProduct($productId, null)]],
            $this->createDocumentRepository([], [new ProductDocumentCollection([$posTwo, $posOneHighId, $posOneLowId])]),
            new StaticEntityRepository([new MediaCollection([$media])]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())->getDocuments();

        static::assertSame([$posOneLowId, $posOneHighId, $posTwo], array_values($result->getElements()));
    }

    public function testLoadPaginatedAggregatesMediaIdsBeforeSearchingDocuments(): void
    {
        $variantId = Uuid::randomHex();
        $documentRepository = $this->createDocumentRepository(['media-1', 'media-2'], [new ProductDocumentCollection()]);
        $mediaRepository = new StaticEntityRepository([new MediaCollection([$this->createMedia('media-1')])]);
        $criteria = (new Criteria())->setLimit(1)->setOffset(0);

        $this->createRoute(
            [[self::createProduct($variantId, null)]],
            $documentRepository,
            $mediaRepository,
        )->load($variantId, new Request(), Generator::generateSalesChannelContext(), $criteria);

        static::assertEquals([new EqualsFilter('product.id', $variantId)], $this->aggregatedCriteria[0]->getFilters());

        static::assertSame(['media-1', 'media-2'], $mediaRepository->searchedCriteria[0]->getIds());
        static::assertEquals([
            new EqualsFilter('private', false),
            new NotEqualsFilter('path', null),
        ], $mediaRepository->searchedCriteria[0]->getFilters());

        $documentCriteria = $this->documentCriteria[0];
        static::assertEquals([new EqualsFilter('product.id', $variantId), new EqualsAnyFilter('mediaId', ['media-1'])], $documentCriteria->getFilters());
        static::assertEquals([new FieldSorting('position'), new FieldSorting('id')], $documentCriteria->getSorting());
    }

    public function testLoadDropsTheProductAndTheFilesOfTheTranslations(): void
    {
        $productId = Uuid::randomHex();
        $criteria = new Criteria();
        $criteria->addAssociation('product.productReviews');
        $criteria->addAssociation('translations.media');
        $criteria->addFields(['id']);

        $this->createRoute(
            [static fn (): array => [self::createProduct($productId, null)]],
            $this->createDocumentRepository(['media-1'], [new ProductDocumentCollection()]),
            new StaticEntityRepository([new MediaCollection([$this->createMedia('media-1')])]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), $criteria);

        $documentCriteria = $this->documentCriteria[0];
        static::assertFalse($documentCriteria->hasAssociation('product'));
        static::assertTrue($documentCriteria->hasAssociation('translations'));
        static::assertFalse($documentCriteria->getAssociation('translations')->hasAssociation('media'));
        static::assertSame([], $documentCriteria->getFields());
    }

    public function testLoadKeepsTheRequestedSorting(): void
    {
        $productId = Uuid::randomHex();
        $documentRepository = $this->createDocumentRepository(['media-1'], [new ProductDocumentCollection()]);
        $criteria = (new Criteria())->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));

        $this->createRoute(
            [[self::createProduct($productId, null)]],
            $documentRepository,
            new StaticEntityRepository([new MediaCollection([$this->createMedia('media-1')])]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), $criteria);

        static::assertEquals([new FieldSorting('createdAt', FieldSorting::DESCENDING)], $this->documentCriteria[0]->getSorting());
    }

    public function testLoadFiltersThePublicFilesBeforeGrouping(): void
    {
        $productId = Uuid::randomHex();
        $criteria = (new Criteria())->addGroupField(new FieldGrouping('position'));

        $this->createRoute(
            [[self::createProduct($productId, null)]],
            $this->createDocumentRepository(['media-1', 'media-2'], [new ProductDocumentCollection()]),
            new StaticEntityRepository([new MediaCollection([$this->createMedia('media-1')])]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), $criteria);

        static::assertEquals([new EqualsFilter('product.id', $productId), new EqualsAnyFilter('mediaId', ['media-1'])], $this->documentCriteria[0]->getFilters());
    }

    public function testLoadReadsTheFieldsTheCriteriaExcludes(): void
    {
        $productId = Uuid::randomHex();
        $criteria = (new Criteria())->excludeFields(['mediaId', 'position']);

        $this->createRoute(
            [[self::createProduct($productId, null)]],
            $this->createDocumentRepository([], [new ProductDocumentCollection()]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), $criteria);

        static::assertSame([], $this->documentCriteria[0]->getExcludedFields());
    }

    public function testLoadKeepsTheExtensionsAndStatesOfTheSearchResult(): void
    {
        $productId = Uuid::randomHex();
        $extension = new ArrayStruct();
        $searchResult = new EntitySearchResult(
            'product_document',
            1,
            new ProductDocumentCollection([$this->createDocument('media-1')]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        );
        $searchResult->addExtension('plugin', $extension);
        $searchResult->addState('plugin-state');

        $result = $this->createRoute(
            [[self::createProduct($productId, null)]],
            new StaticEntityRepository([$searchResult]),
            new StaticEntityRepository([new MediaCollection([$this->createMedia('media-1')])]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())->getResult();

        static::assertSame($extension, $result->getExtension('plugin'));
        static::assertTrue($result->hasState('plugin-state'));
    }

    public function testLoadAssignsTheFilesToTheDocuments(): void
    {
        $productId = Uuid::randomHex();
        $first = $this->createDocument('media-1', 0);
        $second = $this->createDocument('media-2', 1);
        $sharingTheFile = $this->createDocument('media-1', 2);
        $firstMedia = $this->createMedia('media-1');
        $secondMedia = $this->createMedia('media-2');

        $result = $this->createRoute(
            [[self::createProduct($productId, null)]],
            $this->createDocumentRepository([], [new ProductDocumentCollection([$first, $second, $sharingTheFile])]),
            new StaticEntityRepository([new MediaCollection([$firstMedia, $secondMedia])]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())->getResult();

        static::assertSame([$first, $second, $sharingTheFile], array_values($result->getEntities()->getElements()));
        static::assertSame(3, $result->getTotal());
        static::assertSame($firstMedia, $first->getMedia());
        static::assertSame($secondMedia, $second->getMedia());
        static::assertSame($firstMedia, $sharingTheFile->getMedia());
    }

    public function testLoadMatchesNoDocumentWhenNoFileIsPublic(): void
    {
        $productId = Uuid::randomHex();
        $criteria = new Criteria();
        $criteria->addAggregation(new CountAggregation('count', 'id'));

        $this->createRoute(
            [[self::createProduct($productId, null)]],
            $this->createDocumentRepository(['media-1'], [new ProductDocumentCollection()]),
            new StaticEntityRepository([new MediaCollection()]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), $criteria);

        $documentCriteria = $this->documentCriteria[0];
        static::assertEquals([new EqualsFilter('product.id', $productId), new EqualsAnyFilter('mediaId', [])], $documentCriteria->getFilters());
        static::assertNotNull($documentCriteria->getAggregation('count'));
    }

    public function testLoadSkipsTheMediaSearchWithoutDocuments(): void
    {
        $productId = Uuid::randomHex();
        $mediaRepository = new StaticEntityRepository([]);

        $result = $this->createRoute(
            [[self::createProduct($productId, null)]],
            $this->createDocumentRepository([], [new ProductDocumentCollection()]),
            $mediaRepository,
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), new Criteria())->getDocuments();

        static::assertCount(0, $result);
        static::assertSame([], $this->aggregatedCriteria);
        static::assertSame([], $mediaRepository->searchedCriteria);
        static::assertCount(1, $this->documentCriteria);
    }

    public function testLoadSkipsTheDocumentSearchWithoutAPublicFileWhenPaginated(): void
    {
        $productId = Uuid::randomHex();
        $criteria = (new Criteria())->setLimit(10);

        $result = $this->createRoute(
            [[self::createProduct($productId, null)]],
            $this->createDocumentRepository(['media-1'], []),
            new StaticEntityRepository([new MediaCollection()]),
        )->load($productId, new Request(), Generator::generateSalesChannelContext(), $criteria)->getResult();

        static::assertSame(0, $result->getTotal());
        static::assertCount(0, $result->getEntities());
        static::assertSame([], $this->documentCriteria);
    }

    public function testLoadForProductSkipsProductLookupAndTagsParentProduct(): void
    {
        $variantId = Uuid::randomHex();
        $parentId = Uuid::randomHex();
        $product = new SalesChannelProductEntity();
        $product->setId($variantId);
        $product->setParentId($parentId);

        $document = $this->createDocument('media-1', 0);
        $media = $this->createMedia('media-1');

        $result = $this->createRoute(
            [],
            $this->createDocumentRepository([], [new ProductDocumentCollection([$document])]),
            new StaticEntityRepository([new MediaCollection([$media])]),
        )->loadForProduct($product, new Request(), Generator::generateSalesChannelContext(), new Criteria())->getDocuments();

        static::assertSame([$document], array_values($result->getElements()));
        static::assertSame($media, $document->getMedia());
        static::assertSame([ProductDetailRoute::buildName($parentId)], $this->tags);
    }

    public function testLoadForProductPublishesTheExtension(): void
    {
        $product = new SalesChannelProductEntity();
        $product->setId(Uuid::randomHex());
        $request = new Request();
        $context = Generator::generateSalesChannelContext();
        $criteria = new Criteria();
        $response = static::createStub(ProductDocumentRouteResponse::class);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ProductDocumentRouteExtension::onPre(), static function (ProductDocumentRouteExtension $extension) use ($product, $request, $context, $criteria, $response): void {
            static::assertSame(['productId' => $product->getId(), 'request' => $request, 'context' => $context, 'criteria' => $criteria], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        static::assertSame($response, $this->createRoute(dispatcher: $dispatcher)->loadForProduct($product, $request, $context, $criteria));
    }

    public function testLoadTagsTheResponseWithTheParentProduct(): void
    {
        $variantId = Uuid::randomHex();
        $parentId = Uuid::randomHex();

        $this->createRoute([[self::createProduct($variantId, $parentId)]])
            ->load($variantId, new Request(), Generator::generateSalesChannelContext(), new Criteria());

        static::assertSame([ProductDetailRoute::buildName($parentId)], $this->tags);
    }

    public function testLoadThrowsForAProductThatIsNotVisible(): void
    {
        $this->expectException(ProductNotFoundException::class);

        $this->createRoute([new EntityCollection()])
            ->load(Uuid::randomHex(), new Request(), Generator::generateSalesChannelContext(), new Criteria());
    }

    public function testLoadThrowsForAnInvalidProductId(): void
    {
        $this->expectException(ProductNotFoundException::class);

        $this->createRoute()->load('not-a-uuid', new Request(), Generator::generateSalesChannelContext(), new Criteria());
    }

    public function testLoadPublishesTheExtension(): void
    {
        $productId = Uuid::randomHex();
        $request = new Request();
        $context = Generator::generateSalesChannelContext();
        $criteria = new Criteria();
        $response = static::createStub(ProductDocumentRouteResponse::class);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ProductDocumentRouteExtension::onPre(), static function (ProductDocumentRouteExtension $extension) use ($productId, $request, $context, $criteria, $response): void {
            static::assertSame(['productId' => $productId, 'request' => $request, 'context' => $context, 'criteria' => $criteria], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        static::assertSame($response, $this->createRoute(dispatcher: $dispatcher)->load($productId, $request, $context, $criteria));
    }

    /**
     * @param array<mixed> $productSearches
     * @param EntityRepository<ProductDocumentCollection>|null $documentRepository
     * @param StaticEntityRepository<MediaCollection>|null $mediaRepository
     */
    private function createRoute(
        array $productSearches = [],
        ?EntityRepository $documentRepository = null,
        ?StaticEntityRepository $mediaRepository = null,
        EventDispatcher $dispatcher = new EventDispatcher(),
    ): ProductDocumentRoute {
        $dispatcher->addListener(AddCacheTagEvent::class, function (AddCacheTagEvent $event): void {
            $this->tags = [...$this->tags, ...array_values($event->tags)];
        });

        /** @var StaticSalesChannelRepository<ProductCollection> $productRepository */
        $productRepository = new StaticSalesChannelRepository($productSearches);

        return new ProductDocumentRoute(
            $productRepository,
            $documentRepository ?? $this->createDocumentRepository([], []),
            $mediaRepository ?? new StaticEntityRepository([]),
            new CacheTagCollector(new RequestStack(), $dispatcher),
            new ExtensionDispatcher($dispatcher),
        );
    }

    /**
     * @param list<string> $mediaIds
     * @param list<ProductDocumentCollection> $searches
     *
     * @return EntityRepository<ProductDocumentCollection>
     */
    private function createDocumentRepository(array $mediaIds, array $searches): EntityRepository
    {
        $aggregation = new TermsResult('media-ids', array_map(static fn (string $id): Bucket => new Bucket($id, 1, null), $mediaIds));

        /** @var EntityRepository<ProductDocumentCollection>&Stub $repository */
        $repository = static::createStub(EntityRepository::class);
        $repository->method('aggregate')->willReturnCallback(function (Criteria $criteria) use ($aggregation): AggregationResultCollection {
            $this->aggregatedCriteria[] = clone $criteria;

            return new AggregationResultCollection([$aggregation]);
        });
        $repository->method('search')->willReturnCallback(function (Criteria $criteria, Context $context) use (&$searches): EntitySearchResult {
            $this->documentCriteria[] = clone $criteria;
            $documents = array_shift($searches) ?? new ProductDocumentCollection();

            return new EntitySearchResult('product_document', $documents->count(), $documents, null, $criteria, $context);
        });

        return $repository;
    }

    private static function createProduct(string $id, ?string $parentId): PartialEntity
    {
        $product = new PartialEntity();
        $product->set('id', $id);
        $product->set('parentId', $parentId);

        return $product;
    }

    private function createDocument(string $mediaId, int $position = 0, ?string $id = null): ProductDocumentEntity
    {
        $document = new ProductDocumentEntity();
        $document->setId($id ?? Uuid::randomHex());
        $document->setPosition($position);
        $document->setTranslated(['mediaId' => $mediaId]);

        return $document;
    }

    private function createMedia(string $id): MediaEntity
    {
        $media = new MediaEntity();
        $media->setId($id);

        return $media;
    }
}
