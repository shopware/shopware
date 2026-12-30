<?php declare(strict_types=1);

namespace Shopware\Core\Content\ImportExport\DataAbstractionLayer\Serializer\Entity;

use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Content\ImportExport\Struct\Config;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

#[Package('fundamentals@after-sales')]
class OrderSerializer extends EntitySerializer
{
    public function supports(string $entity): bool
    {
        return $entity === OrderDefinition::ENTITY_NAME;
    }

    public function serialize(Config $config, EntityDefinition $definition, $entity): iterable
    {
        if ($entity === null) {
            return;
        }

        if ($entity instanceof Struct) {
            $entity = $entity->jsonSerialize();
        }

        if (is_iterable($entity) && !\is_array($entity)) {
            $entity = iterator_to_array($entity);
        }

        yield from parent::serialize($config, $definition, $entity);

        // Only yield the fields that are flattened here. Yielding the whole entity again would overwrite the
        // already serialized fields, e.g. `stateMachineState`, with their raw entities.
        $overrides = [];

        if (isset($entity['lineItems']) && $entity['lineItems'] instanceof OrderLineItemCollection) {
            $modifiedLineItems = [];

            foreach ($entity['lineItems']->getElements() as $lineItem) {
                $lineItem = $lineItem->jsonSerialize();

                $modifiedLineItems[] = $lineItem['quantity'] . 'x ' . $lineItem['productId'];
            }

            $overrides['lineItems'] = implode('|', $modifiedLineItems);
        }

        if (isset($entity['deliveries']) && $entity['deliveries'] instanceof OrderDeliveryCollection && $entity['deliveries']->count() > 0) {
            $deliveries = $entity['deliveries']->first()?->jsonSerialize();

            $trackingCodes = $deliveries['trackingCodes'] ?? null;
            if (\is_array($trackingCodes) && $trackingCodes !== []) {
                $deliveries['trackingCodes'] = implode('|', $trackingCodes);
            }

            if (isset($deliveries['shippingCosts']) && $deliveries['shippingCosts'] instanceof CalculatedPrice) {
                $deliveries['shippingCosts'] = $deliveries['shippingCosts']->getTotalPrice();
            }

            $overrides['deliveries'] = $deliveries;
        }

        if (isset($entity['transactions']) && $entity['transactions'] instanceof OrderTransactionCollection && $entity['transactions']->count() > 0) {
            $transactions = $entity['transactions']->first()?->jsonSerialize();

            $state = $transactions['stateMachineState'] ?? null;
            if ($state instanceof StateMachineStateEntity) {
                $transactions['stateMachineState'] = $state->jsonSerialize();
            }

            if (isset($transactions['amount']) && $transactions['amount'] instanceof CalculatedPrice) {
                $transactions['amount'] = $transactions['amount']->getTotalPrice();
            }

            $overrides['transactions'] = $transactions;
        }

        if (isset($entity['itemRounding']) && $entity['itemRounding'] instanceof CashRoundingConfig) {
            $overrides['itemRounding'] = $entity['itemRounding']->jsonSerialize();
        }

        if (isset($entity['totalRounding']) && $entity['totalRounding'] instanceof CashRoundingConfig) {
            $overrides['totalRounding'] = $entity['totalRounding']->jsonSerialize();
        }

        if (isset($entity['shippingCosts']) && $entity['shippingCosts'] instanceof CalculatedPrice) {
            $overrides['shippingCosts'] = $entity['shippingCosts']->getTotalPrice();
        }

        $runtimeExtensions = array_diff_key($entity['extensions'] ?? [], $definition->getExtensionFields());
        if ($runtimeExtensions !== []) {
            $overrides['extensions'] = $runtimeExtensions;
        }

        yield from $overrides;
    }
}
