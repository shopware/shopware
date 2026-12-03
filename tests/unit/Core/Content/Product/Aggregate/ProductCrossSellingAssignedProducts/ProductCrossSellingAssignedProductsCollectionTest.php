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
            $this->assignment('c', 30),
            $this->assignment('a', 10),
            $this->assignment('b', 20),
        ]);

        $collection->sortByPosition();

        static::assertSame(['a', 'b', 'c'], array_keys($collection->getElements()));
    }

    public function testSortByPositionPreservesStableTiesKeysAndEntities(): void
    {
        $firstTie = $this->assignment('z', 10);
        $secondTie = $this->assignment('a', 10);
        $first = $this->assignment('first', 0);
        $collection = new ProductCrossSellingAssignedProductsCollection([$firstTie, $secondTie, $first]);

        $collection->sortByPosition();

        static::assertSame(['first' => $first, 'z' => $firstTie, 'a' => $secondTie], $collection->getElements());
    }

    public function testSortByPositionDoesNotReadAnUninitializedSinglePosition(): void
    {
        $assignment = new ProductCrossSellingAssignedProductsEntity();
        $assignment->setId('single');
        $collection = new ProductCrossSellingAssignedProductsCollection([$assignment]);

        $collection->sortByPosition();

        static::assertSame(['single' => $assignment], $collection->getElements());
    }

    public function testGetProductIdsAndApiAlias(): void
    {
        $a = $this->assignment('a', 1);
        $a->setProductId('product-a');
        $b = $this->assignment('b', 2);
        $b->setProductId('product-b');

        $collection = new ProductCrossSellingAssignedProductsCollection([$a, $b]);

        static::assertSame(['product-a', 'product-b'], array_values($collection->getProductIds()));
        static::assertSame('product_cross_selling_assigned_products_collection', $collection->getApiAlias());
    }

    private function assignment(string $id, int $position): ProductCrossSellingAssignedProductsEntity
    {
        $assignment = new ProductCrossSellingAssignedProductsEntity();
        $assignment->setUniqueIdentifier($id);
        $assignment->setPosition($position);

        return $assignment;
    }
}
