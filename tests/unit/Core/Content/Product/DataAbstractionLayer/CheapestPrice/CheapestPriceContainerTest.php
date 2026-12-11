<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer\CheapestPrice;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CheapestPriceContainer::class)]
class CheapestPriceContainerTest extends TestCase
{
    private const OTHER_CURRENCY = '0195a4e2b1c97d3f8e6a4c2b0d9f7e51';

    /**
     * @param array<string, array<string, mixed>> $variants
     */
    #[DataProvider('variantProvider')]
    #[TestDox('The cheapest price comes from $expectedVariantId when $_dataName')]
    public function testResolvePicksTheCheapestVariant(array $variants, string $expectedVariantId, bool $expectedHasRange): void
    {
        $cheapestPrice = (new CheapestPriceContainer($variants))->resolve(Context::createDefaultContext());

        static::assertNotNull($cheapestPrice);
        static::assertSame($expectedVariantId, $cheapestPrice->getVariantId());
        static::assertSame($expectedHasRange, $cheapestPrice->hasRange());
    }

    /**
     * @return \Generator<string, array{array<string, array<string, mixed>>, string, bool}>
     */
    public static function variantProvider(): \Generator
    {
        yield 'a later variant is cheaper' => [
            ['first' => self::variant(20.0), 'second' => self::variant(10.0), 'third' => self::variant(15.0)],
            'second',
            true,
        ];

        yield 'the first variant is the cheapest' => [
            ['first' => self::variant(10.0), 'second' => self::variant(20.0)],
            'first',
            true,
        ];

        yield 'all variants have the same price' => [
            ['first' => self::variant(10.0), 'second' => self::variant(10.0)],
            'first',
            false,
        ];

        yield 'a later variant with the same price is ranged' => [
            ['first' => self::variant(10.0), 'second' => self::variant(10.0, isRanged: true)],
            'first',
            true,
        ];

        yield 'a later variant has no price in the currency' => [
            ['first' => self::variant(10.0), 'second' => self::variant(5.0, self::OTHER_CURRENCY)],
            'first',
            false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function variant(float $gross, string $currencyId = Defaults::CURRENCY, bool $isRanged = false): array
    {
        return [
            'default' => [
                'price' => [
                    ['currencyId' => $currencyId, 'gross' => $gross, 'net' => $gross, 'linked' => true],
                ],
                'is_ranged' => $isRanged,
                'rule_id' => 'default',
                'parent_id' => 'parent',
                'purchase_unit' => 1.0,
                'reference_unit' => 1.0,
            ],
        ];
    }
}
