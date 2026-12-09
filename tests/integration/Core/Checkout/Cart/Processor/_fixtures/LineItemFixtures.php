<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures;

use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\GrossPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\NetPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\CurrencyPriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\PercentagePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
#[Package('checkout')]
class LineItemFixtures
{
    public function createAbsoluteDiscount(float $price, ?string $id = null): LineItem
    {
        $item = new LineItem($id ?? Uuid::randomHex(), LineItem::DISCOUNT_LINE_ITEM);
        $item->setPriceDefinition(new CurrencyPriceDefinition(new PriceCollection([
            new Price(Defaults::CURRENCY, $price, $price, false),
        ])));
        $item->setRemovable(true);

        return $item;
    }

    public function createPercentageDiscount(int $percentage, ?string $id = null): LineItem
    {
        $item = new LineItem($id ?? Uuid::randomHex(), LineItem::DISCOUNT_LINE_ITEM);
        $item->setPriceDefinition(new PercentagePriceDefinition($percentage));
        $item->setRemovable(true);

        return $item;
    }

    /**
     * @param array<LineItem> $items
     */
    public function createContainer(array $items = []): LineItem
    {
        $item = new LineItem(Uuid::randomHex(), LineItem::CONTAINER_LINE_ITEM);
        $item->setChildren(new LineItemCollection($items));
        $item->setRemovable(true);
        $item->setGood(true);

        return $item;
    }

    public function createProduct(float $price, TaxRuleCollection $taxes, bool $good = true, int $quantity = 1): LineItem
    {
        $item = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE, null, $quantity);
        $item->setPriceDefinition(new QuantityPriceDefinition($price, $taxes, $quantity));
        $item->setGood($good);

        return $item;
    }

    public function createCalculatedProduct(float $price, TaxRuleCollection $taxes, SalesChannelContext $context, bool $good = true, int $quantity = 1): LineItem
    {
        $definition = new QuantityPriceDefinition($price, $taxes, $quantity);

        $item = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE, null, $quantity);
        $item->setPriceDefinition($definition);
        $item->setGood($good);

        $calculator = new QuantityPriceCalculator(
            new GrossPriceCalculator(new TaxCalculator(), new CashRounding()),
            new NetPriceCalculator(new TaxCalculator(), new CashRounding())
        );
        $item->setPrice($calculator->calculate($definition, $context));

        return $item;
    }
}
