<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Store\Struct;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Struct\StoreLicenseSubscriptionStruct;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(StoreLicenseSubscriptionStruct::class)]
class StoreLicenseSubscriptionStructTest extends TestCase
{
    public function testFromArrayConvertsTheExpirationDateString(): void
    {
        $subscription = StoreLicenseSubscriptionStruct::fromArray([
            'expirationDate' => '2026-03-01T10:30:00+01:00',
        ]);

        static::assertSame('2026-03-01T10:30:00+01:00', $subscription->getExpirationDate()->format(\DATE_ATOM));
    }
}
