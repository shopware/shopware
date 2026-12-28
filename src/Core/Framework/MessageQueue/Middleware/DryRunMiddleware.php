<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\Middleware;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\DryRunScope;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Drops every message that is dispatched while a dry-run is open.
 *
 * The write of a dry-run is rolled back, so the message would be about something that never happened. A
 * transport that is not part of the database transaction, such as Redis or AMQP, would keep it, and the
 * worker would process it after the rollback. A message that is already received is passed on.
 *
 * @internal
 */
#[Package('framework')]
class DryRunMiddleware implements MiddlewareInterface
{
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (!DryRunScope::isActive() || $envelope->last(ReceivedStamp::class) !== null) {
            return $stack->next()->handle($envelope, $stack);
        }

        return $envelope;
    }
}
