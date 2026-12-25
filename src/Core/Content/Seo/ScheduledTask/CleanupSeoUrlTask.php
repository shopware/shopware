<?php declare(strict_types=1);

namespace Shopware\Core\Content\Seo\ScheduledTask;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Content\Seo\ScheduledTask\CleanupSeoUrlTaskHandlerTest
 */
#[Package('inventory')]
class CleanupSeoUrlTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'seo_url.cleanup';
    }

    public static function getDefaultInterval(): int
    {
        return self::WEEKLY;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
