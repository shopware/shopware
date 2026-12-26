<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Promotion\Cart\Discount\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemQuantity;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemQuantityCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemFlatCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PercentagePriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountLineItem;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackage;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackageCollection;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\AdvancedPackageFilter;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\FilterServiceRegistry;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\Sorter\FilterSorterPriceAsc;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AdvancedPackageFilter::class)]
class AdvancedPackageFilterTest extends TestCase
{
    /**
     * @param list<string> $expectedItems
     */
    #[DataProvider('maximumUsageProvider')]
    public function testMaximumUsageOfAllItemsIsCountedOverAllPackages(string $usageKey, array $expectedItems): void
    {
        $discount = $this->createDiscount($usageKey);
        $filter = new AdvancedPackageFilter(new FilterServiceRegistry([new FilterSorterPriceAsc()], []));

        $vertical = $filter->filterPackages($discount, new DiscountPackageCollection([
            $this->createPackage(['a' => 10.0, 'b' => 20.0]),
            $this->createPackage(['c' => 30.0, 'd' => 40.0]),
        ]), 2);
        static::assertSame($expectedItems, $this->getItemIds($vertical), 'vertical picker');

        $horizontal = $filter->filterPackages($discount, new DiscountPackageCollection([
            $this->createPackage(['a' => 10.0, 'b' => 20.0, 'c' => 30.0, 'd' => 40.0]),
        ]), 2);
        static::assertSame($expectedItems, $this->getItemIds($horizontal), 'horizontal picker');
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function maximumUsageProvider(): iterable
    {
        yield 'less items than packages' => ['1', ['a']];
        yield 'more items than packages' => ['3', ['a', 'b', 'c']];
        yield 'unlimited' => ['ALL', ['a', 'b', 'c', 'd']];
    }

    private function createDiscount(string $usageKey): DiscountLineItem
    {
        return new DiscountLineItem('discount', new PercentagePriceDefinition(-10.0), [
            'discountScope' => 'set',
            'discountType' => 'percentage',
            'filter' => [
                'sorterKey' => 'PRICE_ASC',
                'applierKey' => 'ALL',
                'usageKey' => $usageKey,
                'pickerKey' => '',
                'considerAdvancedRules' => true,
            ],
        ], null);
    }

    /**
     * @param array<string, float> $prices
     */
    private function createPackage(array $prices): DiscountPackage
    {
        $quantities = [];
        $cartItems = [];

        foreach ($prices as $id => $price) {
            $item = new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE);
            $item->setPrice(new CalculatedPrice($price, $price, new CalculatedTaxCollection(), new TaxRuleCollection()));

            $quantities[] = new LineItemQuantity($id, 1);
            $cartItems[] = $item;
        }

        $package = new DiscountPackage(new LineItemQuantityCollection($quantities));
        $package->setCartItems(new LineItemFlatCollection($cartItems));

        return $package;
    }

    /**
     * @return list<string>
     */
    private function getItemIds(DiscountPackageCollection $packages): array
    {
        $ids = [];
        foreach ($packages as $package) {
            foreach ($package->getMetaData() as $item) {
                $ids[] = $item->getLineItemId();
            }
        }

        return $ids;
    }
}
