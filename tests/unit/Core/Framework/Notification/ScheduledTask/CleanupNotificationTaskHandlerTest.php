<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Notification\ScheduledTask;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Notification\ScheduledTask\CleanupNotificationTaskHandler;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CleanupNotificationTaskHandler::class)]
class CleanupNotificationTaskHandlerTest extends TestCase
{
    public function testRunDeletesInBatchesUntilABatchIsNotFull(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(3))
            ->method('executeStatement')
            ->with(
                'DELETE FROM `notification` WHERE `created_at` < :before LIMIT :limit',
                ['before' => '2026-09-22 12:00:00.000', 'limit' => 500],
                ['limit' => Types::INTEGER]
            )
            ->willReturnOnConsecutiveCalls(500, 500, 3);

        $this->createHandler(2592000, $connection)->run();
    }

    #[DataProvider('disabledLifetimeProvider')]
    public function testRunDeletesNothingWithoutAPositiveLifetime(int $entryLifetimeSeconds): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $this->createHandler($entryLifetimeSeconds, $connection)->run();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function disabledLifetimeProvider(): iterable
    {
        yield 'disabled' => [-1];
        yield 'zero' => [0];
    }

    private function createHandler(int $entryLifetimeSeconds, Connection $connection): CleanupNotificationTaskHandler
    {
        return new CleanupNotificationTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            new StaticSystemConfigService(['core.notification.entryLifetimeSeconds' => $entryLifetimeSeconds]),
            $connection,
            new MockClock(new \DateTimeImmutable('2026-10-22 12:00:00')),
        );
    }
}
