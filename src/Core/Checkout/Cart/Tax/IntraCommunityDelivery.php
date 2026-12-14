<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Cart\Tax;

use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * What documents state about an order that is an intra-community delivery.
 *
 * @internal
 *
 * @codeCoverageIgnore plain data holder
 */
#[Package('checkout')]
final readonly class IntraCommunityDelivery
{
    /**
     * @param string|null $buyerVatId null if no VAT ID of the order starts with the code of a member state
     */
    public function __construct(
        public OrderAddressEntity $shippingAddress,
        public ?string $buyerVatId,
    ) {
    }
}
