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

        if (isset($entity['lineItems']) && $entity['lineItems'] instanceof OrderLineItemCollection) {
            $lineItems = $entity['lineItems']->getElements();
            $modifiedLineItems = [];

            foreach ($lineItems as $lineItem) {
                $lineItem = $lineItem->jsonSerialize();

                $modifiedLineItems[] = $lineItem['quantity'] . 'x ' . $lineItem['productId'];
            }

            $entity['lineItems'] = implode('|', $modifiedLineItems);
        }

        if (isset($entity['deliveries']) && $entity['deliveries'] instanceof OrderDeliveryCollection && $entity['deliveries']->count() > 0) {
            $entity['deliveries'] = $entity['deliveries']->first()?->jsonSerialize();

            $trackingCodes = $entity['deliveries']['trackingCodes'] ?? null;
            if (\is_array($trackingCodes) && $trackingCodes !== []) {
                $entity['deliveries']['trackingCodes'] = implode('|', $trackingCodes);
            }

            if (isset($entity['deliveries']['shippingCosts']) && $entity['deliveries']['shippingCosts'] instanceof CalculatedPrice) {
                $entity['deliveries']['shippingCosts'] = $entity['deliveries']['shippingCosts']->getTotalPrice();
            }
        }

        if (isset($entity['transactions']) && $entity['transactions'] instanceof OrderTransactionCollection && $entity['transactions']->count() > 0) {
            $entity['transactions'] = $entity['transactions']->first()?->jsonSerialize();

            $state = $entity['transactions']['stateMachineState'] ?? null;
            if ($state instanceof StateMachineStateEntity) {
                $entity['transactions']['stateMachineState'] = $state->jsonSerialize();
            }

            if (isset($entity['transactions']['amount']) && $entity['transactions']['amount'] instanceof CalculatedPrice) {
                $entity['transactions']['amount'] = $entity['transactions']['amount']->getTotalPrice();
            }
        }

        if (isset($entity['itemRounding']) && $entity['itemRounding'] instanceof CashRoundingConfig) {
            $entity['itemRounding'] = $entity['itemRounding']->jsonSerialize();
        }

        if (isset($entity['totalRounding']) && $entity['totalRounding'] instanceof CashRoundingConfig) {
            $entity['totalRounding'] = $entity['totalRounding']->jsonSerialize();
        }

        if (isset($entity['shippingCosts']) && $entity['shippingCosts'] instanceof CalculatedPrice) {
            $entity['shippingCosts'] = $entity['shippingCosts']->getTotalPrice();
        }

        yield from $entity;
    }
}
