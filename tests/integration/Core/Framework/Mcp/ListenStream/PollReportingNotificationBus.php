<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\ListenStream;

use Mcp\Schema\JsonRpc\Notification;
use Mcp\Server\Subscription\NotificationBusInterface;
use Shopware\Core\Framework\Log\Package;

/**
 * Lets a test act on a poll of an open `subscriptions/listen` stream.
 *
 * @internal
 */
#[Package('framework')]
final class PollReportingNotificationBus implements NotificationBusInterface
{
    /**
     * @var (\Closure(int): void)|null called with the number of each poll of an open stream
     */
    public ?\Closure $onPoll = null;

    private int $polls = 0;

    public function __construct(private readonly NotificationBusInterface $bus)
    {
    }

    public function publish(Notification $notification): void
    {
        $this->bus->publish($notification);
    }

    public function cursor(): int
    {
        $this->polls = 0;

        return $this->bus->cursor();
    }

    public function since(int $cursor): array
    {
        ++$this->polls;
        if ($this->onPoll !== null) {
            ($this->onPoll)($this->polls);
        }

        return $this->bus->since($cursor);
    }
}
