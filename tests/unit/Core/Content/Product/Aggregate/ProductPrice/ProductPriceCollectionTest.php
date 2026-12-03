<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductPrice;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceCollection;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductPriceCollection::class)]
class ProductPriceCollectionTest extends TestCase
{
    public function testSortByPriceUsesGrossInGrossTaxState(): void
    {
        $context = Context::createDefaultContext();
        $context->setTaxState(CartPrice::TAX_STATE_GROSS);

        $collection = new ProductPriceCollection([
            $this->createPrice('expensive-gross', gross: 200, net: 10),
            $this->createPrice('cheap-gross', gross: 100, net: 20),
        ]);

        $collection->sortByPrice($context);

        static::assertSame(['cheap-gross', 'expensive-gross'], $collection->getKeys());
    }

    public function testSortByPriceUsesNetInNetTaxState(): void
    {
        $context = Context::createDefaultContext();
        $context->setTaxState(CartPrice::TAX_STATE_NET);

        $collection = new ProductPriceCollection([
            $this->createPrice('expensive-gross', gross: 200, net: 10),
            $this->createPrice('cheap-gross', gross: 100, net: 20),
        ]);

        $collection->sortByPrice($context);

        static::assertSame(['expensive-gross', 'cheap-gross'], $collection->getKeys());
    }

    public function testSortByPricePreservesTiesKeysAndTheEmptyPriceFallback(): void
    {
        $firstTie = $this->createPrice('z', gross: 10, net: 10);
        $secondTie = $this->createPrice('a', gross: 10, net: 10);
        $zero = $this->createPrice('zero', gross: 0, net: 0);
        $negative = $this->createPrice('negative', gross: -5, net: -5);
        $empty = new ProductPriceEntity();
        $empty->setId('empty');
        $empty->setPrice(new PriceCollection());
        $collection = new ProductPriceCollection([$firstTie, $empty, $secondTie, $zero, $negative]);

        $collection->sortByPrice(Context::createDefaultContext());

        static::assertSame([
            'negative' => $negative,
            'empty' => $empty,
            'zero' => $zero,
            'z' => $firstTie,
            'a' => $secondTie,
        ], $collection->getElements());
    }

    public function testSortByPriceUsesNetInTaxFreeState(): void
    {
        $context = Context::createDefaultContext();
        $context->setTaxState(CartPrice::TAX_STATE_FREE);
        $collection = new ProductPriceCollection([
            $this->createPrice('expensive-net', gross: 10, net: 200),
            $this->createPrice('cheap-net', gross: 20, net: 100),
        ]);

        $collection->sortByPrice($context);

        static::assertSame(['cheap-net', 'expensive-net'], $collection->getKeys());
    }

    public function testSortByPriceDoesNotReadAnUninitializedSinglePrice(): void
    {
        $price = new ProductPriceEntity();
        $price->setId('single');
        $collection = new ProductPriceCollection([$price]);

        $collection->sortByPrice(Context::createDefaultContext());

        static::assertSame(['single' => $price], $collection->getElements());
    }

    private function createPrice(string $id, float $gross, float $net): ProductPriceEntity
    {
        $price = new ProductPriceEntity();
        $price->setId($id);
        $price->setPrice(new PriceCollection([new Price(Uuid::randomHex(), $net, $gross, false)]));

        return $price;
    }
}
