<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AsScheduledTask;

/**
 * @internal
 */
#[AsScheduledTask(name: 'test.invokable', interval: AsScheduledTask::DAILY)]
class InvokableTask
{
    public int $runs = 0;

    public function __construct(private readonly ?\Throwable $failure = null)
    {
    }

    public function __invoke(): void
    {
        ++$this->runs;

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
