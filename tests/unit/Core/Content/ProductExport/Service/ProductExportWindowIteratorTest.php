<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\ProductExport\Service\ProductExportWindowIterator;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticSalesChannelRepository;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportWindowIterator::class)]
class ProductExportWindowIteratorTest extends TestCase
{
    /**
     * @var list<array{int|float|string|null, int|float|string|null}>
     */
    private array $windows = [];

    public function testFetchSearchesTheFirstWindowSortedByAutoIncrement(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $product = $this->createProduct(7);

        $iterator = $this->createIterator($criteria, [
            function (Criteria $criteria) use ($product): SalesChannelProductCollection {
                static::assertEquals([new FieldSorting('autoIncrement', FieldSorting::ASCENDING)], $criteria->getSorting());
                static::assertSame(0, $criteria->getOffset());
                static::assertSame(Criteria::TOTAL_COUNT_MODE_NONE, $criteria->getTotalCountMode());

                return $this->recordWindow($criteria, [$product]);
            },
        ], offset: 0, lastAutoIncrement: 2500);

        static::assertSame([$product], array_values($iterator->fetch()?->getEntities()->getElements() ?? []));
        static::assertSame([[0, 1000]], $this->windows);
        static::assertSame(1000, $iterator->getOffset());
    }

    public function testFetchSearchesWithoutUpperBoundAfterAnEmptyWindow(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $product = $this->createProduct(1500);

        $iterator = $this->createIterator($criteria, [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, []),
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$product]),
        ], offset: 0, lastAutoIncrement: 2500);

        static::assertSame([$product], array_values($iterator->fetch()?->getEntities()->getElements() ?? []));
        static::assertSame([[0, 1000], [1000, null]], $this->windows);
        static::assertSame(2500, $iterator->getOffset());

        static::assertNull($iterator->fetch());
        static::assertCount(2, $this->windows);
    }

    public function testFetchContinuesWithoutUpperBoundAfterAShortWindow(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(2);

        $iterator = $this->createIterator($criteria, [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct(7)]),
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct(1500), $this->createProduct(2500)]),
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct(3000)]),
        ], offset: 0, lastAutoIncrement: 9000);

        static::assertCount(1, $iterator->fetch()?->getEntities() ?? []);
        static::assertSame(1000, $iterator->getOffset());

        static::assertCount(2, $iterator->fetch()?->getEntities() ?? []);
        static::assertSame(2500, $iterator->getOffset());

        static::assertCount(1, $iterator->fetch()?->getEntities() ?? []);
        static::assertSame(9000, $iterator->getOffset());

        static::assertNull($iterator->fetch());
        static::assertSame([[0, 1000], [1000, null], [2500, null]], $this->windows);
    }

    public function testFetchSearchesWithoutUpperBoundFromTheStartForASparseStream(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);

        $iterator = $this->createIterator($criteria, [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct(50)]),
        ], offset: 41, lastAutoIncrement: 100000, withoutUpperBound: true);

        static::assertNotNull($iterator->fetch());
        static::assertSame([[41, null]], $this->windows);
    }

    #[DataProvider('productsWithoutUpperBoundProvider')]
    public function testIsSparseWhenTheProductsWithoutUpperBoundSpreadFurtherThanAFullWindow(int $first, int $second, bool $sparse): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(2);

        $iterator = $this->createIterator($criteria, [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, []),
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct($first), $this->createProduct($second)]),
        ], offset: 0, lastAutoIncrement: 100000);

        static::assertFalse($iterator->isSparse());
        static::assertCount(2, $iterator->fetch()?->getEntities() ?? []);
        static::assertSame($sparse, $iterator->isSparse());
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function productsWithoutUpperBoundProvider(): iterable
    {
        yield 'spread over more than a window' => [1500, 2600, true];
        yield 'close together after a gap' => [8000, 8900, false];
    }

    public function testFetchContinuesInsideTheWindowWhenTheLimitIsReached(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(2);

        $iterator = $this->createIterator($criteria, [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct(5), $this->createProduct(9)]),
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct(12)]),
        ], offset: 0, lastAutoIncrement: 900);

        static::assertCount(2, $iterator->fetch()?->getEntities() ?? []);
        static::assertSame(9, $iterator->getOffset());

        static::assertCount(1, $iterator->fetch()?->getEntities() ?? []);
        static::assertSame([[0, 1000], [9, 1009]], $this->windows);
        static::assertSame(1009, $iterator->getOffset());
    }

    public function testFetchResumesFromTheOffset(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);

        $iterator = $this->createIterator($criteria, [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct(50)]),
        ], offset: 41, lastAutoIncrement: 100);

        static::assertNotNull($iterator->fetch());
        static::assertSame([[41, 1041]], $this->windows);
    }

    public function testFetchReturnsNullWhenNothingFollowsAnEmptyWindowAndKeepsTheOffset(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);

        $iterator = $this->createIterator($criteria, [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, []),
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, []),
        ], offset: 41, lastAutoIncrement: 100000);

        static::assertNull($iterator->fetch());
        static::assertSame([[41, 1041], [1041, null]], $this->windows);
        static::assertSame(41, $iterator->getOffset());
    }

    public function testFetchReturnsNullWhenAnEmptyWindowReachesTheLastAutoIncrement(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);

        $iterator = $this->createIterator($criteria, [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, []),
        ], offset: 41, lastAutoIncrement: 1041);

        static::assertNull($iterator->fetch());
        static::assertSame([[41, 1041]], $this->windows);
    }

    public function testFetchDoesNotSearchWhenTheOffsetIsAtTheLastAutoIncrement(): void
    {
        $iterator = $this->createIterator(new Criteria(), [], offset: 100, lastAutoIncrement: 100);

        static::assertNull($iterator->fetch());
        static::assertSame([], $this->windows);
    }

    public function testFetchMovesToTheWindowEndWithoutLimit(): void
    {
        $iterator = $this->createIterator(new Criteria(), [
            fn (Criteria $criteria): SalesChannelProductCollection => $this->recordWindow($criteria, [$this->createProduct(3), $this->createProduct(4)]),
        ], offset: 0, lastAutoIncrement: 500, windowSize: 300);

        static::assertCount(2, $iterator->fetch()?->getEntities() ?? []);
        static::assertSame([[0, 300]], $this->windows);
        static::assertSame(300, $iterator->getOffset());
    }

    /**
     * @param list<callable(Criteria): SalesChannelProductCollection> $searches
     */
    private function createIterator(Criteria $criteria, array $searches, int $offset, int $lastAutoIncrement, int $windowSize = 1000, bool $withoutUpperBound = false): ProductExportWindowIterator
    {
        return new ProductExportWindowIterator(
            StaticSalesChannelRepository::of(SalesChannelProductCollection::class, $searches),
            Generator::generateSalesChannelContext(),
            $criteria,
            $offset,
            $lastAutoIncrement,
            $windowSize,
            $withoutUpperBound,
        );
    }

    /**
     * @param list<SalesChannelProductEntity> $products
     */
    private function recordWindow(Criteria $criteria, array $products): SalesChannelProductCollection
    {
        $range = $criteria->getFilters()['increment'] ?? null;
        static::assertInstanceOf(RangeFilter::class, $range);
        static::assertSame('autoIncrement', $range->getField());

        $this->windows[] = [$range->getParameter(RangeFilter::GT), $range->getParameter(RangeFilter::LTE)];

        return new SalesChannelProductCollection($products);
    }

    private function createProduct(int $autoIncrement): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId(Uuid::randomHex());
        $product->setAutoIncrement($autoIncrement);

        return $product;
    }
}
