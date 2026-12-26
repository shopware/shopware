<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax\Source;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\Source\PublishedRate;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PublishedRate::class)]
class PublishedRateTest extends TestCase
{
    public function testWholeRatesAreIntegers(): void
    {
        static::assertSame(19, PublishedRate::parse('19.0', 'TEDB'));
        static::assertSame(19, PublishedRate::parse('19.000', 'TEDB'));
        static::assertSame(0, PublishedRate::parse('0', 'TEDB'));
    }

    public function testFractionalRatesKeepAtMostThreeDecimals(): void
    {
        static::assertSame(9.5, PublishedRate::parse('9.50', 'TEDB'));
        static::assertSame(25.5, PublishedRate::parse(' 25.5 ', 'TEDB'));
        static::assertSame(4.9, PublishedRate::parse('4.9004', 'TEDB'));
        static::assertSame(2.123, PublishedRate::parse('2.1234', 'TEDB'));
    }

    public function testSortsByValueAndDeduplicates(): void
    {
        static::assertSame([9.5, 10, 13], PublishedRate::sort([13, 9.5, 10]));
        static::assertSame([6, 12], PublishedRate::sort([12, 12, 6]));
        static::assertSame([], PublishedRate::sort([]));
    }

    public function testAssertsThePlausibleRange(): void
    {
        static::assertSame(30, PublishedRate::assertPlausible(30, 'TEDB', 'in a test'));
        static::assertSame(0.5, PublishedRate::assertPlausible(0.5, 'TEDB', 'in a test'));
    }
}
