<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Cms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Cms\UnavailableParentProductFilter;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilter;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilterFactory;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticSalesChannelRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(UnavailableParentProductFilter::class)]
class UnavailableParentProductFilterTest extends TestCase
{
    public function testDoesNotQueryVariantsWithoutParents(): void
    {
        $products = new ProductCollection([$this->createProduct('simple', 0)]);

        // the repository has no result configured and would throw when it is called
        $filtered = $this->createFilter([])->filter($products, Generator::generateSalesChannelContext());

        static::assertSame(['simple'], array_values($filtered->getIds()));
    }

    public function testRemovesOnlyParentsWithoutAvailableVariant(): void
    {
        $products = new ProductCollection([
            $this->createProduct('sold-out-parent', 2),
            $this->createProduct('simple', 0),
            $this->createProduct('available-parent', 2),
        ]);

        // only hidden parents need a tag, visible products are tagged when the cms page is loaded
        $cacheTagCollector = $this->createMock(CacheTagCollector::class);
        $cacheTagCollector
            ->expects($this->once())
            ->method('addTag')
            ->with('product-sold-out-parent');

        $variantCriteria = null;
        $filter = $this->createFilter([
            static function (Criteria $criteria) use (&$variantCriteria): AggregationResultCollection {
                $variantCriteria = $criteria;

                return new AggregationResultCollection([
                    new TermsResult('parentIds', [new Bucket('available-parent', 1, null)]),
                ]);
            },
        ], $cacheTagCollector);

        $filtered = $filter->filter($products, Generator::generateSalesChannelContext());

        static::assertSame(['simple', 'available-parent'], array_values($filtered->getIds()));

        static::assertInstanceOf(Criteria::class, $variantCriteria);
        static::assertEquals([
            new EqualsAnyFilter('product.parentId', ['sold-out-parent', 'available-parent']),
            new ProductCloseoutFilter(),
        ], $variantCriteria->getFilters());
    }

    public function testRemovesAllParentsWhenNoVariantIsAvailable(): void
    {
        $products = new ProductCollection([$this->createProduct('sold-out-parent', 2)]);

        $filtered = $this->createFilter([new AggregationResultCollection()])
            ->filter($products, Generator::generateSalesChannelContext());

        static::assertCount(0, $filtered);
    }

    /**
     * @param array<mixed> $searches
     */
    private function createFilter(array $searches, ?CacheTagCollector $cacheTagCollector = null): UnavailableParentProductFilter
    {
        return new UnavailableParentProductFilter(
            StaticSalesChannelRepository::of(ProductCollection::class, $searches),
            new ProductCloseoutFilterFactory(),
            $cacheTagCollector ?? static::createStub(CacheTagCollector::class),
        );
    }

    private function createProduct(string $id, int $childCount): ProductEntity
    {
        $product = new ProductEntity();
        $product->setId($id);
        $product->setChildCount($childCount);

        return $product;
    }
}
