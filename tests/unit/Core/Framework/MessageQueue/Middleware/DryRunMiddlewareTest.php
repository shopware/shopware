<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\Middleware;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\Middleware\DryRunMiddleware;
use Shopware\Core\Framework\Util\DryRunScope;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DryRunMiddleware::class)]
class DryRunMiddlewareTest extends TestCase
{
    private InMemoryTransport $transport;

    private MessageBus $bus;

    protected function setUp(): void
    {
        // an in-memory transport is not part of the database transaction, like Redis or AMQP
        $this->transport = new InMemoryTransport();

        $this->bus = new MessageBus([
            new DryRunMiddleware(),
            new SendMessageMiddleware(new SendersLocator(
                [DryRunMessage::class => ['async']],
                new ServiceLocator(['async' => fn (): InMemoryTransport => $this->transport])
            )),
        ]);
    }

    public function testMessageIsSentOutsideOfADryRun(): void
    {
        $this->bus->dispatch(new DryRunMessage());

        static::assertCount(1, $this->transport->getSent());
    }

    public function testMessageIsDroppedInsideOfADryRun(): void
    {
        DryRunScope::run(Context::createDefaultContext(), function (): void {
            $this->bus->dispatch(new DryRunMessage());
        });

        static::assertSame([], $this->transport->getSent());

        $this->bus->dispatch(new DryRunMessage());

        static::assertCount(1, $this->transport->getSent(), 'The bus sends again as soon as the dry-run is over');
    }

    public function testReceivedMessageIsPassedOnInsideOfADryRun(): void
    {
        $recorder = new RecordingMiddleware();
        $bus = new MessageBus([new DryRunMiddleware(), $recorder]);

        $message = new DryRunMessage();
        DryRunScope::run(Context::createDefaultContext(), static function () use ($bus, $message): void {
            $bus->dispatch(new Envelope($message, [new ReceivedStamp('async')]));
        });

        static::assertSame([$message], $recorder->messages, 'A worker that handles a message while a dry-run is open must not lose it');
    }
}

/**
 * @internal
 */
class DryRunMessage
{
}

/**
 * @internal
 */
class RecordingMiddleware implements MiddlewareInterface
{
    /**
     * @var list<object>
     */
    public array $messages = [];

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $this->messages[] = $envelope->getMessage();

        return $envelope;
    }
}
