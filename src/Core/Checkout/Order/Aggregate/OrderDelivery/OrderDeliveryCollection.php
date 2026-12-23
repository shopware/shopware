<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\Aggregate\OrderDelivery;

use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<OrderDeliveryEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
class OrderDeliveryCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getOrderIds(): array
    {
        return $this->fmap(static fn (OrderDeliveryEntity $orderDelivery): string => $orderDelivery->getOrderId());
    }

    public function filterByOrderId(string $id): self
    {
        return $this->filter(static fn (OrderDeliveryEntity $orderDelivery): bool => $orderDelivery->getOrderId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getShippingAddressIds(): array
    {
        return $this->fmap(static fn (OrderDeliveryEntity $orderDelivery): string => $orderDelivery->getShippingOrderAddressId());
    }

    public function filterByShippingAddressId(string $id): self
    {
        return $this->filter(static fn (OrderDeliveryEntity $orderDelivery): bool => $orderDelivery->getShippingOrderAddressId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getShippingMethodIds(): array
    {
        return $this->fmap(static fn (OrderDeliveryEntity $orderDelivery): string => $orderDelivery->getShippingMethodId());
    }

    public function filterByShippingMethodId(string $id): self
    {
        return $this->filter(static fn (OrderDeliveryEntity $orderDelivery): bool => $orderDelivery->getShippingMethodId() === $id);
    }

    public function getShippingAddress(): OrderAddressCollection
    {
        return new OrderAddressCollection(
            $this->fmap(static fn (OrderDeliveryEntity $orderDelivery): ?OrderAddressEntity => $orderDelivery->getShippingOrderAddress())
        );
    }

    public function getShippingMethods(): ShippingMethodCollection
    {
        return new ShippingMethodCollection(
            $this->fmap(static fn (OrderDeliveryEntity $orderDelivery): ?ShippingMethodEntity => $orderDelivery->getShippingMethod())
        );
    }

    /**
     * Returns the deliveries that are not shipping discounts, sorted by position.
     * Deliveries with the same position list the primary delivery first, then the highest shipping costs first.
     */
    public function getShipments(?string $primaryOrderDeliveryId = null): self
    {
        $shipments = $this->filter(static fn (OrderDeliveryEntity $orderDelivery): bool => $orderDelivery->getShippingCosts()->getTotalPrice() >= 0);
        $shipments->sort(static fn (OrderDeliveryEntity $a, OrderDeliveryEntity $b): int => [$a->getPosition(), $b->getId() === $primaryOrderDeliveryId, $b->getShippingCosts()->getUnitPrice(), $a->getId()]
            <=> [$b->getPosition(), $a->getId() === $primaryOrderDeliveryId, $a->getShippingCosts()->getUnitPrice(), $b->getId()]);

        return $shipments;
    }

    public function getApiAlias(): string
    {
        return 'order_delivery_collection';
    }

    protected function getExpectedClass(): string
    {
        return OrderDeliveryEntity::class;
    }
}
