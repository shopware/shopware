<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductCrossSellingAssignedProducts;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSellingAssignedProducts\ProductCrossSellingAssignedProductsCollection;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSellingAssignedProducts\ProductCrossSellingAssignedProductsEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductCrossSellingAssignedProductsCollection::class)]
class ProductCrossSellingAssignedProductsCollectionTest extends TestCase
{
    public function testSortByPositionOrdersAscending(): void
    {
        $collection = new ProductCrossSellingAssignedProductsCollection([
            $this->createAssignedProductEntity('c', 30),
            $this->createAssignedProductEntity('a', 10),
            $this->createAssignedProductEntity('b', 20),
        ]);

        $collection->sortByPosition();

        static::assertSame(['a', 'b', 'c'], array_keys($collection->getElements()));
    }

    public function testSortByPositionPreservesStableTiesKeysAndEntities(): void
    {
        $firstTie = $this->createAssignedProductEntity('z', 10);
        $secondTie = $this->createAssignedProductEntity('a', 10);
        $first = $this->createAssignedProductEntity('first', 0);
        $collection = new ProductCrossSellingAssignedProductsCollection([$firstTie, $secondTie, $first]);

        $collection->sortByPosition();

        static::assertSame(['first' => $first, 'z' => $firstTie, 'a' => $secondTie], $collection->getElements());
    }

    public function testSortByPositionAcceptsEmptyAndSingleCollections(): void
    {
        $empty = new ProductCrossSellingAssignedProductsCollection();
        $empty->sortByPosition();
        static::assertSame([], $empty->getElements());

        $assignment = $this->createAssignedProductEntity('single', 10);
        $collection = new ProductCrossSellingAssignedProductsCollection([$assignment]);

        $collection->sortByPosition();

        static::assertSame(['single' => $assignment], $collection->getElements());
    }

    public function testGetProductIdsAndApiAlias(): void
    {
        $a = $this->createAssignedProductEntity('a', 1);
        $a->setProductId('product-a');
        $b = $this->createAssignedProductEntity('b', 2);
        $b->setProductId('product-b');

        $collection = new ProductCrossSellingAssignedProductsCollection([$a, $b]);

        static::assertSame(['product-a', 'product-b'], array_values($collection->getProductIds()));
        static::assertSame('product_cross_selling_assigned_products_collection', $collection->getApiAlias());
    }

    private function createAssignedProductEntity(string $id, int $position): ProductCrossSellingAssignedProductsEntity
    {
        $assignment = new ProductCrossSellingAssignedProductsEntity();
        $assignment->setUniqueIdentifier($id);
        $assignment->setPosition($position);

        return $assignment;
    }
}
