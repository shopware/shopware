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
            $this->createProductPriceEntity('expensive-gross', gross: 200, net: 10),
            $this->createProductPriceEntity('cheap-gross', gross: 100, net: 20),
        ]);

        $collection->sortByPrice($context);

        static::assertSame(['cheap-gross', 'expensive-gross'], $collection->getKeys());
    }

    public function testSortByPriceUsesNetInNetTaxState(): void
    {
        $context = Context::createDefaultContext();
        $context->setTaxState(CartPrice::TAX_STATE_NET);

        $collection = new ProductPriceCollection([
            $this->createProductPriceEntity('expensive-gross', gross: 200, net: 10),
            $this->createProductPriceEntity('cheap-gross', gross: 100, net: 20),
        ]);

        $collection->sortByPrice($context);

        static::assertSame(['expensive-gross', 'cheap-gross'], $collection->getKeys());
    }

    public function testSortByPricePreservesTiesKeysAndTheEmptyPriceFallback(): void
    {
        $firstTie = $this->createProductPriceEntity('z', gross: 10, net: 10);
        $secondTie = $this->createProductPriceEntity('a', gross: 10, net: 10);
        $zero = $this->createProductPriceEntity('zero', gross: 0, net: 0);
        $negative = $this->createProductPriceEntity('negative', gross: -5, net: -5);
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
            $this->createProductPriceEntity('expensive-net', gross: 10, net: 200),
            $this->createProductPriceEntity('cheap-net', gross: 20, net: 100),
        ]);

        $collection->sortByPrice($context);

        static::assertSame(['cheap-net', 'expensive-net'], $collection->getKeys());
    }

    public function testSortByPriceAcceptsEmptyAndSingleCollections(): void
    {
        $context = Context::createDefaultContext();
        $empty = new ProductPriceCollection();
        $empty->sortByPrice($context);
        static::assertSame([], $empty->getElements());

        $price = $this->createProductPriceEntity('single', gross: 10, net: 8);
        $collection = new ProductPriceCollection([$price]);

        $collection->sortByPrice($context);

        static::assertSame(['single' => $price], $collection->getElements());
    }

    private function createProductPriceEntity(string $id, float $gross, float $net): ProductPriceEntity
    {
        $price = new ProductPriceEntity();
        $price->setId($id);
        $price->setPrice(new PriceCollection([new Price(Uuid::randomHex(), $net, $gross, false)]));

        return $price;
    }
}
