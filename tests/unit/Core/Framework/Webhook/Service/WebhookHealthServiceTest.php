<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Webhook\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\Health\HealthConfig;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WebhookHealthService::class)]
class WebhookHealthServiceTest extends TestCase
{
    public function testAFailingTickJobDoesNotStopTheLaterJobs(): void
    {
        $exception = new \RuntimeException('stranded holds blew up');

        $suspendedFinderRuns = 0;
        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(static function (string $sql) use ($exception, &$suspendedFinderRuns): array {
            if (str_contains($sql, 'LEFT JOIN webhook_health')) {
                throw $exception;
            }

            if (str_contains($sql, 'wh.endpoint_state = :suspended AND d.delivery_status')) {
                ++$suspendedFinderRuns;
            }

            return [];
        });

        $outboxStore = $this->createMock(WebhookOutboxStore::class);
        $outboxStore->expects($this->once())->method('cancelOrphanedHeldRows');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Webhook health tick job failed: {job}', ['job' => 'stranded holds', 'exception' => $exception]);

        static::assertFalse($this->createService($outboxStore, $logger, $connection)->tick());
        static::assertSame(1, $suspendedFinderRuns);
    }

    public function testACleanTickReportsSuccess(): void
    {
        $outboxStore = $this->createMock(WebhookOutboxStore::class);
        $outboxStore->expects($this->once())->method('cancelOrphanedHeldRows');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        static::assertTrue($this->createService($outboxStore, $logger)->tick());
    }

    public function testPausingTheSuspensionClocksRetriesALostDeadlock(): void
    {
        $executions = 0;
        $connection = static::createStub(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure($connection));
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$executions): int {
            static::assertStringContainsString('SET wh.updated_at = :now', $sql);
            if (++$executions === 1) {
                throw new DeadlockException(new DriverException('Deadlock found when trying to get lock'), null);
            }

            return 1;
        });

        $outboxStore = static::createStub(WebhookOutboxStore::class);
        $logger = static::createStub(LoggerInterface::class);

        $this->createService($outboxStore, $logger, $connection)->pauseSuspensionClockForApp('0123456789abcdef0123456789abcdef');

        static::assertSame(2, $executions);
    }

    private function createService(WebhookOutboxStore $outboxStore, LoggerInterface $logger, ?Connection $connection = null): WebhookHealthService
    {
        return new WebhookHealthService(
            $connection ?? static::createStub(Connection::class),
            $outboxStore,
            new HealthConfig([300, 600], 5, 3, 7),
            new MockClock('2026-07-02 12:00:00'),
            new EventDispatcher(),
            $logger,
        );
    }
}
