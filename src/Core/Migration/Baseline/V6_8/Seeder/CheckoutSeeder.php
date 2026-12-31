<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class CheckoutSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        $deliveryTimeIds = [];
        foreach ($this->load('delivery_time') as $deliveryTime) {
            $translations = $deliveryTime['translations'];
            unset($deliveryTime['translations']);

            $deliveryTimeId = $this->id();
            $deliveryTimeIds[\sprintf('%d-%d-%s', $deliveryTime['min'], $deliveryTime['max'], $deliveryTime['unit'])] = $deliveryTimeId;

            $this->insert($connection, 'delivery_time', ['id' => $deliveryTimeId, ...$deliveryTime]);
            $this->translate($connection, 'delivery_time_translation', ['delivery_time_id' => $deliveryTimeId], $translations);
        }

        $this->insertEntities($connection, 'payment_method', 'technical_name', $this->load('payment_method'));

        $ruleIds = $this->fetchIds($connection, 'rule', 'name');
        foreach ($this->load('shipping_method') as $technicalName => $shippingMethod) {
            $prices = $shippingMethod['prices'];
            $shippingMethod['availability_rule_id'] = $ruleIds[$shippingMethod['availability_rule']];
            $shippingMethod['delivery_time_id'] = $deliveryTimeIds[$shippingMethod['delivery_time']];
            unset($shippingMethod['prices'], $shippingMethod['availability_rule'], $shippingMethod['delivery_time']);

            $shippingMethodId = $this->insertEntities($connection, 'shipping_method', 'technical_name', [$technicalName => $shippingMethod])[$technicalName];

            foreach ($prices as $price) {
                $this->insert($connection, 'shipping_method_price', ['id' => $this->id(), 'shipping_method_id' => $shippingMethodId, ...$price]);
            }
        }
    }
}
