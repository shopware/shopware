<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Cart\Processor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Processor\DiscountCartProcessor;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures\CalculatedTaxes;
use Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures\HighTaxes;
use Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures\LineItemFixtures;
use Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures\LowTaxes;

/**
 * @internal
 */
#[Package('checkout')]
class DiscountProcessorTest extends TestCase
{
    use IntegrationTestBehaviour;

    final public const DISCOUNT_ID = 'discount-id';

    /**
     * @param array<LineItem> $items
     */
    #[DataProvider('processorProvider')]
    public function testProcessor(array $items, ?CalculatedPrice $expected): void
    {
        $processor = static::getContainer()->get(DiscountCartProcessor::class);

        $context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        $cart = new Cart('test');
        $cart->setLineItems(new LineItemCollection($items));

        $new = new Cart('after');
        $new->setLineItems(
            (new LineItemCollection($items))->filter(static fn (LineItem $item): bool => $item->getType() !== LineItem::DISCOUNT_LINE_ITEM)
        );

        $processor->process(new CartDataCollection(), $cart, $new, $context, new CartBehavior());

        if ($expected === null) {
            static::assertFalse($new->has(self::DISCOUNT_ID));

            return;
        }

        static::assertTrue($new->has(self::DISCOUNT_ID));

        $item = $new->get(self::DISCOUNT_ID);
        static::assertInstanceOf(LineItem::class, $item);
        $price = $item->getPrice();

        static::assertInstanceOf(CalculatedPrice::class, $price);
        static::assertSame($expected->getUnitPrice(), $price->getUnitPrice());
        static::assertSame($expected->getTotalPrice(), $price->getTotalPrice());

        $taxes = $expected->getCalculatedTaxes();

        static::assertSame($taxes->getAmount(), $price->getCalculatedTaxes()->getAmount());

        foreach ($taxes as $tax) {
            $actual = $price->getCalculatedTaxes()->get((string) $tax->getTaxRate());

            static::assertInstanceOf(CalculatedTax::class, $actual, \sprintf('Missing tax for rate %F', $tax->getTaxRate()));
            static::assertSame($tax->getTax(), $actual->getTax());
        }

        foreach ($price->getCalculatedTaxes() as $tax) {
            $actual = $taxes->get((string) $tax->getTaxRate());

            static::assertInstanceOf(CalculatedTax::class, $actual, \sprintf('Missing tax for rate %F', $tax->getTaxRate()));
            static::assertSame($tax->getTax(), $actual->getTax());
        }
    }

    public static function processorProvider(): \Generator
    {
        $fixtures = new LineItemFixtures();

        $context = Generator::generateSalesChannelContext();
        $context->setTaxState(CartPrice::TAX_STATE_GROSS);
        $context->setItemRounding(new CashRoundingConfig(2, 0.01, true));

        yield 'Remove discounts when cart is empty' => [
            [$fixtures->createPercentageDiscount(10, self::DISCOUNT_ID)],
            null,
        ];

        yield 'Remove discount when cart gets negative' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createAbsoluteDiscount(-20, self::DISCOUNT_ID),
            ],
            null,
        ];

        yield 'Remove second discount when cart gets negative' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createAbsoluteDiscount(-5),
                $fixtures->createAbsoluteDiscount(-6, self::DISCOUNT_ID),
            ],
            null,
        ];

        yield 'Remove second discount when cart gets negative and check price' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createAbsoluteDiscount(-5, self::DISCOUNT_ID),
                $fixtures->createAbsoluteDiscount(-5),
            ],
            new CalculatedPrice(-5, -5, new CalculatedTaxes([19 => -0.8]), new TaxRuleCollection()),
        ];

        yield 'Calculate discount for one item' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createPercentageDiscount(-10, self::DISCOUNT_ID),
            ],
            new CalculatedPrice(-1, -1, new CalculatedTaxes([19 => -0.16]), new TaxRuleCollection()),
        ];

        yield 'Calculate absolute discount' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createAbsoluteDiscount(-1, self::DISCOUNT_ID),
            ],
            new CalculatedPrice(-1, -1, new CalculatedTaxes([19 => -0.16]), new TaxRuleCollection()),
        ];

        yield 'Calculate discount for multiple items' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createPercentageDiscount(-10, self::DISCOUNT_ID),
            ],
            new CalculatedPrice(-2, -2, new CalculatedTaxes([19 => -0.32]), new TaxRuleCollection()),
        ];

        yield 'Calculate discount for mixed taxes' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createCalculatedProduct(10, new LowTaxes(), $context),
                $fixtures->createPercentageDiscount(-10, self::DISCOUNT_ID),
            ],
            new CalculatedPrice(-2, -2, new CalculatedTaxes([19 => -0.16, 7 => -0.07]), new TaxRuleCollection()),
        ];

        yield 'Calculate absolute for mixed taxes' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createCalculatedProduct(10, new LowTaxes(), $context),
                $fixtures->createAbsoluteDiscount(-2, self::DISCOUNT_ID),
            ],
            new CalculatedPrice(-2, -2, new CalculatedTaxes([19 => -0.16, 7 => -0.07]), new TaxRuleCollection()),
        ];

        yield 'Calculate discount only for goods' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context, false),
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context, true),
                $fixtures->createAbsoluteDiscount(-1, self::DISCOUNT_ID),
            ],
            new CalculatedPrice(-1, -1, new CalculatedTaxes([19 => -0.16]), new TaxRuleCollection()),
        ];

        yield 'Calculate surcharge for one item' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createPercentageDiscount(10, self::DISCOUNT_ID),
            ],
            new CalculatedPrice(1, 1, new CalculatedTaxes([19 => 0.16]), new TaxRuleCollection()),
        ];

        yield 'Calculate surcharge discount' => [
            [
                $fixtures->createCalculatedProduct(10, new HighTaxes(), $context),
                $fixtures->createAbsoluteDiscount(1, self::DISCOUNT_ID),
            ],
            new CalculatedPrice(1, 1, new CalculatedTaxes([19 => 0.16]), new TaxRuleCollection()),
        ];
    }
}
