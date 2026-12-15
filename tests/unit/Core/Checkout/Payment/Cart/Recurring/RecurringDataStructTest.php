<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Payment\Cart\Recurring;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\Cart\Recurring\RecurringDataStruct;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(RecurringDataStruct::class)]
class RecurringDataStructTest extends TestCase
{
    public function testSubscriptionIds(): void
    {
        $struct = new RecurringDataStruct('foo', new \DateTime(), subscriptionIds: ['foo', 'bar']);

        static::assertSame(['foo', 'bar'], $struct->getSubscriptionIds());
        static::assertSame(['foo', 'bar'], $struct->jsonSerialize()['subscriptionIds']);
    }

    public function testSubscriptionIdsFallBackToTheSubscriptionId(): void
    {
        $struct = new RecurringDataStruct('foo', new \DateTime());

        static::assertSame(['foo'], $struct->getSubscriptionIds());
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetters(): void
    {
        $time = new \DateTime();
        $struct = new RecurringDataStruct('foo', $time);

        static::assertSame('foo', $struct->getSubscriptionId());
        static::assertSame($time, $struct->getNextSchedule());
    }
}
