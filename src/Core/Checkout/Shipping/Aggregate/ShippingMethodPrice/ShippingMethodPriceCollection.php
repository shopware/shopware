<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<ShippingMethodPriceEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
class ShippingMethodPriceCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getShippingMethodIds(): array
    {
        return $this->fmap(static fn (ShippingMethodPriceEntity $shippingMethodPrice): string => $shippingMethodPrice->getShippingMethodId());
    }

    public function filterByShippingMethodId(string $id): self
    {
        return $this->filter(static fn (ShippingMethodPriceEntity $shippingMethodPrice): bool => $shippingMethodPrice->getShippingMethodId() === $id);
    }

    public function getApiAlias(): string
    {
        return 'shipping_method_price_collection';
    }

    protected function getExpectedClass(): string
    {
        return ShippingMethodPriceEntity::class;
    }
}
