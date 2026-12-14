<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Cms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Cms\Extension\CmsSlotsDataEnrichExtension;
use Shopware\Core\Content\Cms\SalesChannel\Struct\BuyBoxStruct;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductDescriptionReviewsStruct;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewCollection;
use Shopware\Core\Content\Product\Cms\BuyBoxCmsElementResolver;
use Shopware\Core\Content\Product\Cms\BuyBoxReviewCountSubscriber;
use Shopware\Core\Content\Product\Cms\ProductDescriptionReviewsCmsElementResolver;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorLoader;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewResult;
use Shopware\Core\Content\Product\SalesChannel\Review\RatingMatrix;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\CountResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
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
            new StaticSystemConfigService(['core.listing.showReview' => true]),
        );

        static::assertSame('buy-box', $resolver->getType());
    }

    public function testEnrichBuyBox(): void
    {
        $configurationLoader = static::createStub(ProductConfiguratorLoader::class);
        $repository = StaticEntityRepository::of(ProductReviewCollection::class, [
            new AggregationResultCollection([new CountResult('review-count', 4)]),
        ]);

        $resolver = new BuyBoxCmsElementResolver(
            $configurationLoader,
            $repository,
            new StaticSystemConfigService(['core.listing.showReview' => true]),
        );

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
        static::assertSame(4, $data->getTotalReviews());
    }

    public function testEnrichSkipsReviewCountQueryWhenReviewsDisabled(): void
    {
        $configurationLoader = static::createStub(ProductConfiguratorLoader::class);
        $repository = StaticEntityRepository::of(ProductReviewCollection::class, [
            static function (): never {
                static::fail('product_review.repository::aggregate() must not be called when core.listing.showReview is false');
            },
        ]);

        $resolver = new BuyBoxCmsElementResolver(
            $configurationLoader,
            $repository,
            new StaticSystemConfigService(['core.listing.showReview' => false]),
        );

        $productId = 'product-1';
        $slot = new CmsSlotEntity();
        $slot->setId('slot-1');
        $slot->setFieldConfig(new FieldConfigCollection([new FieldConfig('product', FieldConfig::SOURCE_STATIC, $productId)]));

        $context = new ResolverContext(Generator::generateSalesChannelContext(), new Request());

        $product = new SalesChannelProductEntity();
        $product->setId($productId);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new SalesChannelProductCollection([$product]));

        $data = new ElementDataCollection();
        $data->add('product_slot-1', $result);

        $resolver->enrich($slot, $context, $data);

        $buyBox = $slot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $buyBox);
        static::assertSame(0, $buyBox->getTotalReviews());
    }

    public function testEnrichDefersReviewCountWhenReviewsSlotIsPresent(): void
    {
        $configurationLoader = static::createStub(ProductConfiguratorLoader::class);
        $repository = StaticEntityRepository::of(ProductReviewCollection::class, [
            static function (): never {
                static::fail('product_review.repository::aggregate() must not be called when review count is reused');
            },
        ]);
        $systemConfig = new StaticSystemConfigService(['core.listing.showReview' => true]);
        $subscriber = new BuyBoxReviewCountSubscriber($systemConfig);

        $resolver = new BuyBoxCmsElementResolver(
            $configurationLoader,
            $repository,
            $systemConfig,
            $subscriber,
        );

        $productId = 'product-1';
        $buyBoxSlot = new CmsSlotEntity();
        $buyBoxSlot->setId('slot-1');
        $buyBoxSlot->setSlot('right');
        $buyBoxSlot->setType('buy-box');
        $buyBoxSlot->setFieldConfig(new FieldConfigCollection([new FieldConfig('product', FieldConfig::SOURCE_STATIC, $productId)]));

        $reviewsSlot = new CmsSlotEntity();
        $reviewsSlot->setId('slot-2');
        $reviewsSlot->setSlot('content');
        $reviewsSlot->setType(ProductDescriptionReviewsCmsElementResolver::TYPE);

        $salesChannelContext = Generator::generateSalesChannelContext();
        $resolverContext = new ResolverContext($salesChannelContext, new Request());

        $product = new SalesChannelProductEntity();
        $product->setId($productId);

        $slots = new CmsSlotCollection([$buyBoxSlot, $reviewsSlot]);
        $extension = new CmsSlotsDataEnrichExtension($slots, [], [], [], $resolverContext);

        $subscriber->onPreEnrich($extension);

        $searchResult = static::createStub(EntitySearchResult::class);
        $searchResult->method('getEntities')->willReturn(new SalesChannelProductCollection([$product]));

        $data = new ElementDataCollection();
        $data->add('product_slot-1', $searchResult);

        $resolver->enrich($buyBoxSlot, $resolverContext, $data);

        $buyBox = $buyBoxSlot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $buyBox);
        static::assertSame(0, $buyBox->getTotalReviews());

        $reviewSearchResult = new EntitySearchResult(
            'product_review',
            3,
            new ProductReviewCollection(),
            new AggregationResultCollection([
                new TermsResult('ratingMatrix', [new Bucket('5', 2, null), new Bucket('4', 1, null)]),
            ]),
            new Criteria(),
            $salesChannelContext->getContext(),
        );
        $reviewsStruct = new ProductDescriptionReviewsStruct();
        $reviewsStruct->setProduct($product);
        $reviewsStruct->setReviews(ProductReviewResult::fromSearchResult($reviewSearchResult, new RatingMatrix([]), $productId, 3));
        $reviewsSlot->setData($reviewsStruct);

        $extension->result = $slots;
        $subscriber->onPostEnrich($extension);

        static::assertSame(3, $buyBox->getTotalReviews());
    }

    public function testEnrichSetsEmptyBuyBoxWithoutConfig(): void
    {
        $configurationLoader = static::createStub(ProductConfiguratorLoader::class);

        $repository = StaticEntityRepository::of(ProductReviewCollection::class, []);

        $resolver = new BuyBoxCmsElementResolver(
            $configurationLoader,
            $repository,
            new StaticSystemConfigService(['core.listing.showReview' => true]),
        );

        $slot = new CmsSlotEntity();
        $slot->setId('slot-1');

        $context = new ResolverContext(Generator::generateSalesChannelContext(), new Request());
        $data = new ElementDataCollection();

        $resolver->enrich($slot, $context, $data);

        $data = $slot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $data);
        static::assertNull($data->getProduct());
    }
}
