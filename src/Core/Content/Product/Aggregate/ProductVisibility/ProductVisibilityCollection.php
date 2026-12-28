<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Aggregate\ProductVisibility;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<ProductVisibilityEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('inventory')]
class ProductVisibilityCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getProductIds(): array
    {
        return $this->fmap(static fn (ProductVisibilityEntity $visibility): string => $visibility->getProductId());
    }

    public function filterByProductId(string $id): self
    {
        return $this->filter(static fn (ProductVisibilityEntity $visibility): bool => $visibility->getProductId() === $id);
    }

    public function filterBySalesChannelId(string $id): self
    {
        return $this->filter(static fn (ProductVisibilityEntity $visibility): bool => $visibility->getSalesChannelId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'product_visibility_collection';
    }

    protected function getExpectedClass(): string
    {
        return ProductVisibilityEntity::class;
    }
}
