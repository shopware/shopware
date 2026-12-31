<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SalesChannel\Document;

use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Product\Aggregate\ProductDocument\ProductDocumentCollection;
use Shopware\Core\Content\Product\Aggregate\ProductDocument\ProductDocumentDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductDocument\ProductDocumentEntity;
use Shopware\Core\Content\Product\Extension\ProductDocumentRouteExtension;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductException;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Package('inventory')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class ProductDocumentRoute
{
    /**
     * @internal
     *
     * @param SalesChannelRepository<ProductCollection> $productRepository
     * @param EntityRepository<ProductDocumentCollection> $productDocumentRepository
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly EntityRepository $productDocumentRepository,
        private readonly EntityRepository $mediaRepository,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly ExtensionDispatcher $extensions,
    ) {
    }

    #[Route(
        path: '/store-api/product/{productId}/documents',
        name: 'store-api.product.documents',
        methods: [Request::METHOD_POST, Request::METHOD_GET],
        defaults: [PlatformRequest::ATTRIBUTE_ENTITY => ProductDocumentDefinition::ENTITY_NAME, PlatformRequest::ATTRIBUTE_HTTP_CACHE => true]
    )]
    public function load(string $productId, Request $request, SalesChannelContext $context, Criteria $criteria): ProductDocumentRouteResponse
    {
        return $this->extensions->publish(
            name: ProductDocumentRouteExtension::NAME,
            extension: new ProductDocumentRouteExtension($productId, $request, $context, $criteria),
            function: fn (string $productId, Request $request, SalesChannelContext $context, Criteria $criteria): ProductDocumentRouteResponse => $this->_load($productId, $context, $criteria),
        );
    }

    /**
     * @internal
     */
    public function loadForProduct(
        SalesChannelProductEntity $product,
        Request $request,
        SalesChannelContext $context,
        Criteria $criteria,
    ): ProductDocumentRouteResponse {
        return $this->extensions->publish(
            name: ProductDocumentRouteExtension::NAME,
            extension: new ProductDocumentRouteExtension($product->getId(), $request, $context, $criteria),
            function: fn (string $productId, Request $request, SalesChannelContext $context, Criteria $criteria): ProductDocumentRouteResponse => $this->_load($productId, $context, $criteria, $product),
        );
    }

    private function _load(string $productId, SalesChannelContext $context, Criteria $criteria, ?SalesChannelProductEntity $product = null): ProductDocumentRouteResponse
    {
        $parentId = $product !== null
            ? ($product->getParentId() ?? $product->getId())
            : $this->getVisibleParentId($productId, $context);

        $this->cacheTagCollector->addTag(ProductDetailRoute::buildName($parentId));

        $criteria->setTitle('product-document-route');
        $criteria->resetFields();
        $criteria->resetExcludedFields();
        $criteria->removeAssociation('product');
        if ($criteria->hasAssociation('translations')) {
            $criteria->getAssociation('translations')->removeAssociation('media');
        }
        $criteria->addFilter(new EqualsFilter('product.id', $productId));

        if ($criteria->getLimit() === null && $criteria->getOffset() === null && $criteria->getAggregations() === [] && $criteria->getGroupFields() === []) {
            return $this->loadUnpaginated($criteria, $context->getContext());
        }

        $media = $this->loadPublicMedia($productId, $context->getContext());
        $criteria->addFilter(new EqualsAnyFilter('mediaId', array_values($media->getIds())));

        if ($criteria->getSorting() === []) {
            $criteria->addSorting(new FieldSorting('position'), new FieldSorting('id'));
        }

        if ($media->count() === 0 && $criteria->getAggregations() === []) {
            return new ProductDocumentRouteResponse(new EntitySearchResult(
                ProductDocumentDefinition::ENTITY_NAME,
                0,
                new ProductDocumentCollection(),
                null,
                $criteria,
                $context->getContext(),
            ));
        }

        $result = $this->productDocumentRepository->search($criteria, $context->getContext());

        foreach ($result->getEntities() as $document) {
            $mediaId = $document->getTranslation('mediaId');
            $document->setMedia(\is_string($mediaId) ? $media->get($mediaId) : null);
        }

        return new ProductDocumentRouteResponse($result);
    }

    private function loadUnpaginated(Criteria $criteria, Context $context): ProductDocumentRouteResponse
    {
        $applyDefaultSorting = $criteria->getSorting() === [];

        // Keep totalCountMode NONE and defer default sorting to PHP so RepositorySearchDetector
        // can skip the extra search-ids query and read product_document in a single query.
        $searchCriteria = clone $criteria;
        $searchCriteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);

        $result = $this->productDocumentRepository->search($searchCriteria, $context);

        $mediaIds = [];
        foreach ($result->getEntities() as $document) {
            $mediaId = $document->getTranslation('mediaId');
            if (\is_string($mediaId)) {
                $mediaIds[$mediaId] = $mediaId;
            }
        }

        if ($mediaIds === []) {
            return new ProductDocumentRouteResponse(new EntitySearchResult(
                ProductDocumentDefinition::ENTITY_NAME,
                0,
                new ProductDocumentCollection(),
                null,
                $criteria,
                $context,
            ));
        }

        $media = $this->loadPublicMediaByIds(array_values($mediaIds), $context);

        $documents = new ProductDocumentCollection();
        foreach ($result->getEntities() as $document) {
            $mediaId = $document->getTranslation('mediaId');
            $documentMedia = \is_string($mediaId) ? $media->get($mediaId) : null;
            if ($documentMedia === null) {
                continue;
            }

            $document->setMedia($documentMedia);
            $documents->add($document);
        }

        if ($applyDefaultSorting && $documents->count() > 1) {
            $documents->sort(static function (ProductDocumentEntity $a, ProductDocumentEntity $b): int {
                $positionA = $a->getVars()['position'] ?? 0;
                $positionB = $b->getVars()['position'] ?? 0;

                return ($positionA <=> $positionB) ?: strcmp($a->getId(), $b->getId());
            });
        }

        $publicResult = new EntitySearchResult(
            ProductDocumentDefinition::ENTITY_NAME,
            $documents->count(),
            $documents,
            null,
            $criteria,
            $context,
        );
        $publicResult->setExtensions($result->getExtensions());
        $publicResult->addState(...$result->getStates());

        return new ProductDocumentRouteResponse($publicResult);
    }

    private function getVisibleParentId(string $productId, SalesChannelContext $context): string
    {
        if (!Uuid::isValid($productId)) {
            throw ProductException::productNotFound($productId);
        }

        $criteria = new Criteria([$productId]);
        $criteria->setTitle('product-document-route::product');
        $criteria->addFields(['parentId']);

        $product = $this->productRepository->search($criteria, $context)->getEntities()->first();
        if ($product === null) {
            throw ProductException::productNotFound($productId);
        }

        $parentId = $product->get('parentId');

        return \is_string($parentId) ? $parentId : $productId;
    }

    private function loadPublicMedia(string $productId, Context $context): MediaCollection
    {
        $criteria = new Criteria();
        $criteria->setTitle('product-document-route::media-ids');
        $criteria->addFilter(new EqualsFilter('product.id', $productId));
        $criteria->addAggregation(new TermsAggregation('media-ids', 'mediaId'));

        $mediaIds = $this->productDocumentRepository->aggregate($criteria, $context)->get('media-ids');
        if (!$mediaIds instanceof TermsResult || $mediaIds->getKeys() === []) {
            return new MediaCollection();
        }

        return $this->loadPublicMediaByIds($mediaIds->getKeys(), $context);
    }

    /**
     * @param list<string> $mediaIds
     */
    private function loadPublicMediaByIds(array $mediaIds, Context $context): MediaCollection
    {
        $mediaCriteria = new Criteria($mediaIds);
        $mediaCriteria->setTitle('product-document-route::media');
        $mediaCriteria->addFilter(
            new EqualsFilter('private', false),
            new NotEqualsFilter('path', null),
        );

        return $this->mediaRepository->search($mediaCriteria, $context)->getEntities();
    }
}
