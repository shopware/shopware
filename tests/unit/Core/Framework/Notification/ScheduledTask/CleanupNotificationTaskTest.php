<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Notification\ScheduledTask;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Notification\ScheduledTask\CleanupNotificationTask;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CleanupNotificationTask::class)]
class CleanupNotificationTaskTest extends TestCase
{
    public function testTask(): void
    {
        static::assertSame('notification.cleanup', CleanupNotificationTask::getTaskName());
        static::assertSame(86400, CleanupNotificationTask::getDefaultInterval());
        static::assertTrue(CleanupNotificationTask::shouldRescheduleOnFailure());
    }
}
