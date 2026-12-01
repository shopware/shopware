<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Template\View;

use Shopware\Core\Checkout\Cart\Tax\IntraCommunityDelivery;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\TaxCategory;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * The VAT exemption an e-invoice states for the whole order, with the data its category requires.
 * Without one, every position keeps the category of its tax rate.
 *
 * @internal
 */
#[Package('after-sales')]
final readonly class TaxExemptionView
{
    public function __construct(
        public TaxCategory $taxCategory,
        public string $buyerVatId,
        public ?OrderAddressEntity $deliveryAddress,
    ) {
    }

    /**
     * @param IntraCommunityDelivery|null $delivery the resolved intra-community delivery of the order, callers need it for more than the exemption
     */
    public static function fromOrder(OrderEntity $order, ?IntraCommunityDelivery $delivery, IntraCommunityTaxResolver $resolver, ?string $sellerVatId): ?self
    {
        return self::fromIntraCommunitySupply($delivery?->buyerVatId, $delivery?->shippingAddress, $sellerVatId)
            ?? self::fromReverseCharge($resolver->getReverseChargeVatId($order), $sellerVatId);
    }

    /**
     * Category K needs the seller and the buyer VAT ID (BR-IC-02) and a delivery address with zip code
     * (BR-IC-12, BR-DE-11), without one of them the e-invoice keeps the rate-based category.
     */
    public static function fromIntraCommunitySupply(?string $buyerVatId, ?OrderAddressEntity $deliveryAddress, ?string $sellerVatId): ?self
    {
        if ($buyerVatId === null || $buyerVatId === '' || ($sellerVatId ?? '') === '' || $deliveryAddress === null || ($deliveryAddress->getZipcode() ?? '') === '') {
            return null;
        }

        return new self(TaxCategory::INTRA_COMMUNITY_SUPPLY, $buyerVatId, $deliveryAddress);
    }

    /**
     * The category of a position: that of the exemption, without one that of its tax rate.
     */
    public static function getTaxCategory(?self $taxExemption, float $taxRate): TaxCategory
    {
        return $taxExemption->taxCategory ?? TaxCategory::fromRate($taxRate);
    }

    /**
     * Category AE needs the seller and the buyer VAT ID (BR-AE-02), but no delivery address, because digital products are
     * not delivered. Without one of them the e-invoice keeps the rate-based category.
     */
    public static function fromReverseCharge(?string $buyerVatId, ?string $sellerVatId): ?self
    {
        if ($buyerVatId === null || ($sellerVatId ?? '') === '') {
            return null;
        }

        return new self(TaxCategory::REVERSE_CHARGE, $buyerVatId, null);
    }
}
