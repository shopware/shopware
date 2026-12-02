<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Adapter\Storage\MySQLKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\Health\WebhookHealthTick;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WebhookHealthTick::class)]
class WebhookHealthTickTest extends TestCase
{
    public function testRunsTheDutiesAndWritesTheHeartbeat(): void
    {
        $clock = new MockClock('2026-07-02 12:00:00');

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->expects($this->once())
            ->method('set')
            ->with(WebhookHealthTick::HEARTBEAT_STORAGE_KEY, '2026-07-02 12:00:00.000');

        $healthService = $this->createMock(WebhookHealthService::class);
        $healthService->expects($this->once())->method('tick')->willReturn(true);

        $tick = new WebhookHealthTick($storage, $clock, new NullLogger(), $healthService);

        $tick->run();
    }

    public function testWritesNoHeartbeatAfterATickWithAFailedDuty(): void
    {
        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->expects($this->never())->method('set');

        $healthService = $this->createMock(WebhookHealthService::class);
        $healthService->expects($this->once())->method('tick')->willReturn(false);

        $tick = new WebhookHealthTick($storage, new MockClock('2026-07-02 12:00:00'), new NullLogger(), $healthService);

        $tick->run();
    }

    #[DataProvider('staleHeartbeatProvider')]
    public function testFollowsTheActiveColumnBeforeTheDutiesAfterAPeriodWithoutTicks(?string $heartbeat): void
    {
        $clock = new MockClock('2026-07-02 12:00:00');

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->expects($this->once())->method('get')->with(WebhookHealthTick::HEARTBEAT_STORAGE_KEY)->willReturn($heartbeat);

        $calls = [];
        $healthService = $this->createMock(WebhookHealthService::class);
        $healthService->expects($this->once())->method('followActiveColumn')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'followActiveColumn';
        });
        $healthService->expects($this->once())->method('tick')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'tick';

            return true;
        });

        (new WebhookHealthTick($storage, $clock, new NullLogger(), $healthService))->run();

        static::assertSame(['followActiveColumn', 'tick'], $calls);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function staleHeartbeatProvider(): iterable
    {
        yield 'never ticked' => [null];
        yield 'one second past two intervals' => ['2026-07-02 11:57:59.000'];
        yield 'unreadable heartbeat' => ['not a date'];
    }

    public function testDoesNotFollowTheActiveColumnWhileTheLastTickIsWithinTwoIntervals(): void
    {
        $clock = new MockClock('2026-07-02 12:00:00');

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->expects($this->once())->method('get')->with(WebhookHealthTick::HEARTBEAT_STORAGE_KEY)->willReturn('2026-07-02 11:58:00.000');

        $healthService = $this->createMock(WebhookHealthService::class);
        $healthService->expects($this->never())->method('followActiveColumn');
        $healthService->expects($this->once())->method('tick');

        (new WebhookHealthTick($storage, $clock, new NullLogger(), $healthService))->run();
    }

    public function testRunsAgainAtTheExactDebounceBoundary(): void
    {
        $clock = new MockClock('2026-07-02 12:00:00');

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->expects($this->exactly(2))->method('set');

        $healthService = $this->createMock(WebhookHealthService::class);
        $healthService->expects($this->exactly(2))->method('tick')->willReturn(true);

        $tick = new WebhookHealthTick($storage, $clock, new NullLogger(), $healthService);

        $tick->run();
        $clock->modify('+59 seconds');
        $tick->run();
        $clock->modify('+1 second');
        $tick->run();
    }

    public function testLogsFailureAndDebouncesTheNextAttempt(): void
    {
        $exception = new \RuntimeException('duty blew up');
        $clock = new MockClock('2026-07-02 12:00:00');

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->expects($this->never())->method('set');

        $healthService = $this->createMock(WebhookHealthService::class);
        $healthService->expects($this->exactly(2))->method('tick')->willThrowException($exception);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))
            ->method('error')
            ->with('Webhook health tick failed', ['exception' => $exception]);

        $tick = new WebhookHealthTick($storage, $clock, $logger, $healthService);

        $tick->run();
        $clock->modify('+59 seconds');
        $tick->run();
        $clock->modify('+1 second');
        $tick->run();
    }

    #[DataProvider('heartbeatProvider')]
    public function testStatusReportsTheHeartbeatAndWhetherItIsStale(mixed $storedHeartbeat, ?string $expectedLastTickAt, bool $expectedStale): void
    {
        $storage = static::createStub(AbstractKeyValueStorage::class);
        $storage->method('get')->willReturn($storedHeartbeat);

        $tick = new WebhookHealthTick($storage, new MockClock('2026-07-02 12:00:00'), new NullLogger(), static::createStub(WebhookHealthService::class));

        static::assertSame(['lastTickAt' => $expectedLastTickAt, 'stale' => $expectedStale], $tick->status());
    }

    public function testStatusReportsAHeartbeatThatAnotherProcessWroteAfterTheFirstRead(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))
            ->method('fetchAllKeyValue')
            ->willReturnOnConsecutiveCalls([], [WebhookHealthTick::HEARTBEAT_STORAGE_KEY => '2026-07-02 11:59:30.000']);

        $tick = new WebhookHealthTick(
            new MySQLKeyValueStorage($connection),
            new MockClock('2026-07-02 12:00:00'),
            new NullLogger(),
            static::createStub(WebhookHealthService::class),
        );

        static::assertSame(['lastTickAt' => null, 'stale' => true], $tick->status());
        static::assertSame(['lastTickAt' => '2026-07-02 11:59:30.000', 'stale' => false], $tick->status());
    }

    /**
     * @return \Generator<string, array{mixed, ?string, bool}>
     */
    public static function heartbeatProvider(): \Generator
    {
        yield 'no completed tick yet is stale' => [null, null, true];
        yield 'a non-string stored value reads as no heartbeat' => [123, null, true];
        yield 'an unparsable heartbeat is stale' => ['not a date', 'not a date', true];
        yield 'a tick within the interval is fresh' => ['2026-07-02 11:59:30.000', '2026-07-02 11:59:30.000', false];
        yield 'one missed interval is still fresh' => ['2026-07-02 11:58:00.000', '2026-07-02 11:58:00.000', false];
        yield 'more than two intervals old is stale' => ['2026-07-02 11:57:59.000', '2026-07-02 11:57:59.000', true];
    }
}
