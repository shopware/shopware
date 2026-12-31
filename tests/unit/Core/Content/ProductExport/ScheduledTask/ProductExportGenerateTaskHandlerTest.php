<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\ScheduledTask;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportGenerateTaskHandler;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGeneration;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Envelope;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportGenerateTaskHandler::class)]
class ProductExportGenerateTaskHandlerTest extends TestCase
{
    /**
     * @param array{id: string, sales_channel_id: string, generated_at: ?string, next_generation_at: ?string, interval: int, is_running: bool, run_heartbeat_at?: string, updated_at: ?string, created_at: ?string} $productExportRow
     */
    #[DataProvider('shouldBeRunDataProvider')]
    public function testShouldBeRun(array $productExportRow, bool $expectedResult, bool $expectsReset): void
    {
        $connection = $this->createMock(Connection::class);

        $connection->method('fetchAllAssociative')
            ->willReturn([$productExportRow]);

        $updateExpectation = $connection->expects($expectsReset ? $this->once() : $this->never())
            ->method('update');

        if ($expectsReset) {
            $updateExpectation->with(
                'product_export',
                ['is_running' => 0],
                ['id' => Uuid::fromHexToBytes($productExportRow['id'])],
                ['id' => ParameterType::BINARY]
            );
        }

        $messageBusMock = new CollectingMessageBus();

        $productExportGenerateTaskHandler = new ProductExportGenerateTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            $connection,
            $messageBusMock,
            new NativeClock(),
        );

        $productExportGenerateTaskHandler->run();

        if ($expectedResult) {
            static::assertCount(1, $messageBusMock->getMessages());
        } else {
            static::assertCount(0, $messageBusMock->getMessages());
        }
    }

    public function testFetchesStorefrontAndHeadlessSalesChannels(): void
    {
        $connection = $this->createMock(Connection::class);

        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                static::stringContains('`type_id` IN (:typeIds)'),
                ['typeIds' => Uuid::fromHexToBytesList(ProductExportEntity::ALLOWED_SALES_CHANNEL_TYPE_IDS)],
                ['typeIds' => ArrayParameterType::BINARY]
            )
            ->willReturn([]);

        $handler = new ProductExportGenerateTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            $connection,
            new CollectingMessageBus(),
            new NativeClock(),
        );

        $handler->run();
    }

    public function testLoadsTheExportsOfAllSalesChannelsWithOneQuery(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([
                ['sales_channel_id' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4'] + self::productExportRow(false, null, 0),
                ['id' => 'b1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4', 'sales_channel_id' => 'c1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4'] + self::productExportRow(false, null, 0),
            ]);

        $messageBus = new CollectingMessageBus();

        $handler = new ProductExportGenerateTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            $connection,
            $messageBus,
            new NativeClock(),
        );

        $handler->run();

        static::assertEquals(
            [
                new ProductExportPartialGeneration('afdd4e21be6b4ad59656fb856d0375e5', 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4'),
                new ProductExportPartialGeneration('b1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4', 'c1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4'),
            ],
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $messageBus->getMessages())
        );
    }

    public static function shouldBeRunDataProvider(): \Generator
    {
        yield 'next generation not reached' => [
            // Should not run because: next generation time not reached (time + interval > now)
            self::productExportRow(false, '3022-07-18 10:59:30', 45),
            false,
            false,
        ];
        yield 'next generation timestamp not reached' => [
            // Should not run because: next generation baseline is explicitly in the future
            self::productExportRow(false, '1022-07-18 10:59:30', 45, null, '3022-07-18 10:59:30'),
            false,
            false,
        ];
        yield 'already running' => [
            // Should not run because: is running is true (another export is being generated atm.)
            self::productExportRow(true, ' ', 10),
            false,
            false,
        ];
        yield 'already running but recent' => [
            // Should not run because: isRunning is true and last activity is recent (below stale threshold)
            self::productExportRow(true, ' ', 10, '-10 seconds'),
            false,
            false,
        ];
        yield 'not generated before' => [
            // Should run because: has not been generated before
            self::productExportRow(false, null, 0),
            true,
            false,
        ];
        yield 'generation is due' => [
            // Should run because: next run is due (last generated + intervall < now)
            self::productExportRow(false, '1022-07-18 10:59:30', 10),
            true,
            false,
        ];
        yield 'next generation timestamp is due' => [
            // Should run because: explicit next generation baseline is due even though generatedAt still reflects completion time
            self::productExportRow(false, '3022-07-18 10:59:30', 10, null, '1022-07-18 10:59:30'),
            true,
            false,
        ];
        yield 'already running but stale' => [
            // Should run because: isRunning is true but last activity is stale
            self::productExportRow(true, null, 10, '-1 hour'),
            true,
            true,
        ];
        yield 'already running without a heartbeat although the export was just saved' => [
            // Should run because: saving the export does not count as an activity of the run
            ['run_heartbeat_at' => '-1 hour'] + self::productExportRow(true, null, 10, '-10 seconds'),
            true,
            true,
        ];
        yield 'already running with a recent heartbeat' => [
            // Should not run because: the run is still active although the export itself was saved long ago
            ['run_heartbeat_at' => '-10 seconds'] + self::productExportRow(true, null, 10, '-1 hour'),
            false,
            false,
        ];
    }

    /**
     * @return array{id: string, sales_channel_id: string, generated_at: ?string, next_generation_at: ?string, interval: int, is_running: bool, run_heartbeat_at?: string, updated_at: ?string, created_at: ?string}
     */
    private static function productExportRow(bool $isRunning, ?string $generatedAt, int $interval, ?string $updatedAt = null, ?string $nextGenerationAt = null, ?string $createdAt = null): array
    {
        return [
            'id' => 'afdd4e21be6b4ad59656fb856d0375e5',
            'sales_channel_id' => 'f1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4',
            'generated_at' => $generatedAt,
            'next_generation_at' => $nextGenerationAt,
            'interval' => $interval,
            'is_running' => $isRunning,
            'updated_at' => $updatedAt,
            'created_at' => $createdAt,
        ];
    }
}
