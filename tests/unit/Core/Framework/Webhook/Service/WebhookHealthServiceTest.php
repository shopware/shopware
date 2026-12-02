<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Webhook\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\Health\HealthConfig;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Symfony\Component\Clock\MockClock;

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

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(static function (string $sql) use ($exception): array {
            if (str_contains($sql, 'LEFT JOIN webhook_health')) {
                throw $exception;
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
    }

    public function testACleanTickReportsSuccess(): void
    {
        $outboxStore = $this->createMock(WebhookOutboxStore::class);
        $outboxStore->expects($this->once())->method('cancelOrphanedHeldRows');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        static::assertTrue($this->createService($outboxStore, $logger)->tick());
    }

    private function createService(WebhookOutboxStore $outboxStore, LoggerInterface $logger, ?Connection $connection = null): WebhookHealthService
    {
        return new WebhookHealthService(
            $connection ?? static::createStub(Connection::class),
            $outboxStore,
            new HealthConfig([300, 600], 5, 3, 7),
            new MockClock('2026-07-02 12:00:00'),
            $logger,
        );
    }
}
