<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Cart\Order\Transformer;

use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Order\IdStruct;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\Order\PositionStruct;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeWidening;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use function array_key_exists;
use const PHP_INT_MAX;

/**
 * @phpstan-import-type TransformedAddressArray from AddressTransformer
 *
 * @phpstan-type DeliveryArray array{
 *     id?: string,
 *     identifier?: string,
 *     shippingDateEarliest: string,
 *     shippingDateLatest: string,
 *     shippingMethodId: string,
 *     shippingOrderAddress?: TransformedAddressArray,
 *     shippingOrderAddressId?: string,
 *     shippingOrderAddressVersionId?: string,
 *     shippingCosts: CalculatedPrice,
 *     payload: array<string, mixed>,
 *     positions: list<array{
 *         id: string|null,
 *         price: CalculatedPrice,
 *         orderLineItemId: string,
 *         orderLineItemVersionId: string
 *     }>,
 *     stateId: string,
 *     position?: int
 * }
 */
#[Package('checkout')]
class DeliveryTransformer
{
    /**
     * @param array<string, array<string, mixed>> $lineItems
     * @param array<string, TransformedAddressArray> $addresses
     *
     * @return list<DeliveryArray>
     */
    #[ReturnTypeWidening(version: 'v6.8.0', newType: 'list<array{stateId?: string, ...}>', description: 'The stateId is left out for deliveries with an original id.')]
    public static function transformCollection(
        DeliveryCollection $deliveries,
        array $lineItems,
        string $stateId,
        Context $context,
        array $addresses = []
    ): array {
        $output = [];
        foreach ($deliveries as $delivery) {
            $output[] = self::transform($delivery, $lineItems, $stateId, $context, $addresses);
        }

        $storedPositions = array_map(static fn (array $deliveryData): int => $deliveryData['position'] ?? PHP_INT_MAX, $output);
        asort($storedPositions);
        $ranks = array_flip(array_keys($storedPositions));

        foreach (array_keys($output) as $index) {
            $output[$index]['position'] = $ranks[$index] + 1;
        }

        return $output;
    }

    /**
     * @param array<string, array<string, mixed>> $lineItems
     * @param array<string, TransformedAddressArray> $addresses
     *
     * @return DeliveryArray
     */
    #[ReturnTypeWidening(version: 'v6.8.0', newType: 'array{stateId?: string, ...}', description: 'The stateId is left out for deliveries with an original id.')]
    public static function transform(
        Delivery $delivery,
        array $lineItems,
        string $stateId,
        Context $context,
        array $addresses = []
    ): array {
        $addressId = $delivery->getLocation()->getAddress()?->getId();
        $shippingAddress = null;

        if ($addressId !== null && array_key_exists($addressId, $addresses)) {
            $shippingAddress = $addresses[$addressId];
        } elseif ($delivery->getLocation()->getAddress() !== null) {
            $shippingAddress = AddressTransformer::transform($delivery->getLocation()->getAddress());
        }

        $originalAddressId = $delivery->getExtensionOfType(
            OrderConverter::ORIGINAL_ADDRESS_ID,
            IdStruct::class
        )?->getId();

        $originalAddressVersionId = $delivery->getExtensionOfType(
            OrderConverter::ORIGINAL_ADDRESS_VERSION_ID,
            IdStruct::class
        )?->getId();

        $originalPosition = $delivery->getExtensionOfType(OrderConverter::ORIGINAL_POSITION, PositionStruct::class)?->getPosition();
        $originalId = self::getId($delivery);

        $deliveryData = [
            'id' => $originalId,
            'identifier' => $delivery->getIdentifier(),
            'shippingDateEarliest' => $delivery->getDeliveryDate()->getEarliest()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'shippingDateLatest' => $delivery->getDeliveryDate()->getLatest()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'shippingMethodId' => $delivery->getShippingMethod()->getId(),
            'shippingOrderAddress' => $shippingAddress,
            'shippingCosts' => $delivery->getShippingCosts(),
            'payload' => $delivery->getPayload(),
            'positions' => [],
            'stateId' => $originalId === null ? $stateId : null,
            'position' => $originalPosition,
        ];

        if (!Feature::isActive('v6.8.0.0')) {
            $deliveryData['stateId'] = $stateId;
        }

        if ($originalAddressId !== null && $originalAddressVersionId !== null) {
            $deliveryData['shippingOrderAddressId'] = $originalAddressId;
            $deliveryData['shippingOrderAddressVersionId'] = $originalAddressVersionId;
        }

        $deliveryData = array_filter($deliveryData, static fn (string|int|CalculatedPrice|array|null $item): bool => $item !== null);

        foreach ($delivery->getPositions() as $position) {
            if (!isset($lineItems[$position->getIdentifier()])) {
                continue;
            }

            $deliveryData['positions'][] = [
                'id' => self::getId($position),
                'price' => $position->getPrice(),
                'orderLineItemId' => $lineItems[$position->getIdentifier()]['id'],
                'orderLineItemVersionId' => $context->getVersionId(),
            ];
        }

        return $deliveryData; // @phpstan-ignore return.type (stateId is left out with v6.8.0.0, announced by ReturnTypeWidening)
    }

    private static function getId(Struct $struct): ?string
    {
        return $struct->getExtensionOfType(
            OrderConverter::ORIGINAL_ID,
            IdStruct::class
        )?->getId();
    }
}
