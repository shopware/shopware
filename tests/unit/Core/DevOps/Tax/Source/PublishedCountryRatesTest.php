<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax\Source;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\Source\PublishedCountryRates;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PublishedCountryRates::class)]
class PublishedCountryRatesTest extends TestCase
{
    public function testCarriesTheGivenRates(): void
    {
        $rates = new PublishedCountryRates('FI', 25.5, [10, 14], [12], ['2027-01-01' => 26]);

        static::assertSame('FI', $rates->iso);
        static::assertSame(25.5, $rates->standard);
        static::assertSame([10, 14], $rates->reduced);
        static::assertSame([12], $rates->parking);
        static::assertSame(['2027-01-01' => 26], $rates->upcomingStandard);
    }

    public function testDefaultsToNoParkingAndNoUpcomingRates(): void
    {
        $rates = new PublishedCountryRates('DE', 19, [7]);

        static::assertSame([], $rates->parking);
        static::assertSame([], $rates->upcomingStandard);
    }

    public function testUpcomingRatesCanBeUnreported(): void
    {
        static::assertNull((new PublishedCountryRates('DE', 19, [7], [], null))->upcomingStandard);
    }
}
