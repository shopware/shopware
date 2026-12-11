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
use Shopware\Core\Checkout\Cart\Processor\ContainerCartProcessor;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures\CalculatedTaxes;
use Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures\HighTaxes;
use Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures\LineItemFixtures;
use Shopware\Tests\Integration\Core\Checkout\Cart\Processor\_fixtures\LowTaxes;

/**
 * @internal
 */
#[Package('checkout')]
class ContainerCartProcessorTest extends TestCase
{
    use IntegrationTestBehaviour;

    #[DataProvider('calculationProvider')]
    public function testCalculation(LineItem $item, ?CalculatedPrice $expected): void
    {
        $processor = static::getContainer()->get(ContainerCartProcessor::class);

        $context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        $cart = new Cart('test');
        $cart->setLineItems(new LineItemCollection([$item]));

        $new = new Cart('after');
        $processor->process(new CartDataCollection(), $cart, $new, $context, new CartBehavior());

        if ($expected === null) {
            static::assertFalse($new->has($item->getId()));

            return;
        }

        static::assertTrue($new->has($item->getId()));

        static::assertInstanceOf(CalculatedPrice::class, $item->getPrice());
        static::assertSame($expected->getUnitPrice(), $item->getPrice()->getUnitPrice());
        static::assertSame($expected->getTotalPrice(), $item->getPrice()->getTotalPrice());
        static::assertSame($expected->getCalculatedTaxes()->getAmount(), $item->getPrice()->getCalculatedTaxes()->getAmount());

        foreach ($expected->getCalculatedTaxes() as $tax) {
            $actual = $item->getPrice()->getCalculatedTaxes()->get((string) $tax->getTaxRate());

            static::assertInstanceOf(CalculatedTax::class, $actual, \sprintf('Missing tax for rate %F', $tax->getTaxRate()));
            static::assertSame($tax->getTax(), $actual->getTax());
        }

        foreach ($item->getPrice()->getCalculatedTaxes() as $tax) {
            $actual = $expected->getCalculatedTaxes()->get((string) $tax->getTaxRate());

            static::assertInstanceOf(CalculatedTax::class, $actual, \sprintf('Missing tax for rate %F', $tax->getTaxRate()));
            static::assertSame($tax->getTax(), $actual->getTax());
        }
    }

    public static function calculationProvider(): \Generator
    {
        $fixtures = new LineItemFixtures();

        yield 'Test empty container will be removed' => [
            $fixtures->createContainer(),
            null,
        ];

        yield 'Test container with one quantity price definition' => [
            $fixtures->createContainer([
                $fixtures->createProduct(20, new HighTaxes()),
            ]),
            new CalculatedPrice(20, 20, new CalculatedTaxes([19 => 3.19]), new HighTaxes()),
        ];

        yield 'Test percentage discount for one item' => [
            $fixtures->createContainer([
                $fixtures->createProduct(20, new HighTaxes()),
                $fixtures->createPercentageDiscount(-10),
            ]),
            new CalculatedPrice(18, 18, new CalculatedTaxes([19 => 2.87]), new HighTaxes()),
        ];

        yield 'Test absolute discount for one item' => [
            $fixtures->createContainer([
                $fixtures->createProduct(20, new HighTaxes()),
                $fixtures->createAbsoluteDiscount(-10),
            ]),
            new CalculatedPrice(10, 10, new CalculatedTaxes([19 => 1.59]), new HighTaxes()),
        ];

        yield 'Test discount calculation for two items' => [
            $fixtures->createContainer([
                $fixtures->createProduct(20, new HighTaxes()),
                $fixtures->createProduct(20, new LowTaxes()),
                $fixtures->createPercentageDiscount(-10),
            ]),
            new CalculatedPrice(36, 36, new CalculatedTaxes([19 => 2.87, 7 => 1.18]), new HighTaxes()),
        ];

        yield 'Test discount calculation with random order' => [
            $fixtures->createContainer([
                $fixtures->createProduct(20, new LowTaxes()),
                $fixtures->createPercentageDiscount(-10),
                $fixtures->createProduct(20, new HighTaxes()),
            ]),
            new CalculatedPrice(36, 36, new CalculatedTaxes([19 => 2.87, 7 => 1.18]), new HighTaxes()),
        ];

        yield 'Test nested calculation' => [
            $fixtures->createContainer([ // 108,40€ - 10% = 97,56€
                $fixtures->createProduct(20, new HighTaxes()),
                $fixtures->createProduct(20, new LowTaxes()),
                $fixtures->createPercentageDiscount(-10),

                $fixtures->createContainer([ // 76€ - 10% = 68,40€
                    $fixtures->createProduct(20, new HighTaxes()),
                    $fixtures->createProduct(20, new LowTaxes()),

                    $fixtures->createContainer([                             // 40 - 10% = 36€
                        $fixtures->createProduct(20, new HighTaxes()),
                        $fixtures->createProduct(20, new LowTaxes()),
                        $fixtures->createPercentageDiscount(-10),
                    ]),
                    $fixtures->createPercentageDiscount(-10),
                ]),
            ]),
            // v6.8: PercentagePriceCalculator scales and rounds each calculated tax instead of recalculating
            new CalculatedPrice(97.56, 97.56, new CalculatedTaxes(Feature::isActive('PROPORTIONAL_CART_TAXES') ? [19 => 7.78, 7 => 3.19] : [19 => 7.77, 7 => 3.20]), new HighTaxes()),
        ];
    }
}
