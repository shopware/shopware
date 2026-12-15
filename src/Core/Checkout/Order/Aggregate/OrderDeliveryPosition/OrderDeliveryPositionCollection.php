<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Order\Aggregate\OrderDeliveryPosition;

use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<OrderDeliveryPositionEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
class OrderDeliveryPositionCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getOrderDeliveryIds(): array
    {
        return $this->fmap(static fn (OrderDeliveryPositionEntity $orderDeliveryPosition): string => $orderDeliveryPosition->getOrderDeliveryId());
    }

    public function filterByOrderDeliveryId(string $id): self
    {
        return $this->filter(static fn (OrderDeliveryPositionEntity $orderDeliveryPosition): bool => $orderDeliveryPosition->getOrderDeliveryId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getOrderLineItemIds(): array
    {
        return $this->fmap(static fn (OrderDeliveryPositionEntity $orderDeliveryPosition): string => $orderDeliveryPosition->getOrderLineItemId());
    }

    public function filterByOrderLineItemId(string $id): self
    {
        return $this->filter(static fn (OrderDeliveryPositionEntity $orderDeliveryPosition): bool => $orderDeliveryPosition->getOrderLineItemId() === $id);
    }

    public function getOrderLineItems(): OrderLineItemCollection
    {
        return new OrderLineItemCollection(
            $this->fmap(static fn (OrderDeliveryPositionEntity $orderDeliveryPosition): ?OrderLineItemEntity => $orderDeliveryPosition->getOrderLineItem())
        );
    }

    public function getApiAlias(): string
    {
        return 'order_delivery_position_collection';
    }

    protected function getExpectedClass(): string
    {
        return OrderDeliveryPositionEntity::class;
    }
}
