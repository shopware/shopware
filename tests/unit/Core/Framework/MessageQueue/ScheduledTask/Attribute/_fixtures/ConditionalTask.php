<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AsScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\ConditionalScheduledTask;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * @internal
 */
#[AsScheduledTask(name: 'test.conditional', interval: AsScheduledTask::HOURLY, rescheduleOnFailure: true, method: 'cleanup')]
class ConditionalTask implements ConditionalScheduledTask
{
    public int $runs = 0;

    public static function shouldRun(ParameterBagInterface $bag): bool
    {
        return (bool) $bag->get('test.conditional.enabled');
    }

    public function cleanup(): void
    {
        ++$this->runs;
    }
}
