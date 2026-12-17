<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Aggregate\ProductCrossSellingAssignedProducts;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<ProductCrossSellingAssignedProductsEntity>
 */
#[Package('inventory')]
class ProductCrossSellingAssignedProductsCollection extends EntityCollection
{
    public function getApiAlias(): string
    {
        return 'product_cross_selling_assigned_products_collection';
    }

    /**
     * @return array<string>
     */
    public function getProductIds(): array
    {
        return $this->fmap(static fn (ProductCrossSellingAssignedProductsEntity $entity): string => $entity->getProductId());
    }

    public function sortByPosition(): void
    {
        $this->sortBy(static fn (ProductCrossSellingAssignedProductsEntity $entity): int => $entity->getPosition());
    }

    protected function getExpectedClass(): string
    {
        return ProductCrossSellingAssignedProductsEntity::class;
    }
}
