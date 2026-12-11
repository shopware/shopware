<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\Aggregate\ProductManufacturer;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<ProductManufacturerEntity>
 */
#[Package('inventory')]
class ProductManufacturerCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getMediaIds(): array
    {
        return $this->fmap(static fn (ProductManufacturerEntity $productManufacturer): ?string => $productManufacturer->getMediaId());
    }

    public function filterByMediaId(string $id): self
    {
        return $this->filter(static fn (ProductManufacturerEntity $productManufacturer): bool => $productManufacturer->getMediaId() === $id);
    }

    public function sortByName(): self
    {
        $this->sortBy(static fn (ProductManufacturerEntity $manufacturer): string => mb_strtolower($manufacturer->getTranslated()['name'] ?? '', 'UTF-8'));

        return $this;
    }

    public function getApiAlias(): string
    {
        return 'product_manufacturer_collection';
    }

    protected function getExpectedClass(): string
    {
        return ProductManufacturerEntity::class;
    }
}
