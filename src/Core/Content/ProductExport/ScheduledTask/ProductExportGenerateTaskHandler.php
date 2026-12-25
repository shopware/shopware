<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\ScheduledTask;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[AsMessageHandler(handles: ProductExportGenerateTask::class)]
final class ProductExportGenerateTaskHandler extends ScheduledTaskHandler
{
    /**
     * @internal
     *
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly Connection $connection,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly int $staleMinSeconds = 300,
        private readonly float $staleIntervalFactor = 2.0
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $now = $this->clock->now();

        foreach ($this->fetchProductExports() as $productExport) {
            if (!$this->shouldBeRun($productExport, $now)) {
                continue;
            }

            $this->messageBus->dispatch(
                new ProductExportPartialGeneration($productExport['id'], $productExport['sales_channel_id'])
            );
        }
    }

    /**
     * Loads the cron job exports of all storefront and headless sales channels with one query,
     * one row per export and sales channel it is generated for
     *
     * @return list<array<string, mixed>>
     */
    private function fetchProductExports(): array
    {
        $productExports = [];
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT
                    LOWER(HEX(product_export.id)) AS id,
                    LOWER(HEX(storefront_sales_channel.id)) AS sales_channel_id,
                    product_export.generated_at,
                    product_export.next_generation_at,
                    product_export.interval,
                    product_export.is_running,
                    product_export.run_heartbeat_at,
                    product_export.updated_at,
                    product_export.created_at
                FROM product_export
                INNER JOIN sales_channel
                    ON sales_channel.id = product_export.sales_channel_id
                INNER JOIN sales_channel_domain
                    ON sales_channel_domain.id = product_export.sales_channel_domain_id
                INNER JOIN sales_channel storefront_sales_channel
                    ON storefront_sales_channel.id IN (product_export.storefront_sales_channel_id, sales_channel_domain.sales_channel_id)
                WHERE product_export.generate_by_cronjob = 1
                  AND sales_channel.active = 1
                  AND storefront_sales_channel.`type_id` IN (:typeIds)
            SQL,
            ['typeIds' => Uuid::fromHexToBytesList(ProductExportEntity::ALLOWED_SALES_CHANNEL_TYPE_IDS)],
            ['typeIds' => ArrayParameterType::BINARY]
        );

        foreach ($rows as $row) {
            if (!\is_string($row['id']) || !\is_string($row['sales_channel_id'])) {
                continue;
            }

            $productExports[] = $row;
        }

        return $productExports;
    }

    /**
     * @param array<string, mixed> $productExport
     */
    private function shouldBeRun(array $productExport, \DateTimeImmutable $now): bool
    {
        if ($productExport['is_running']) {
            // If a previous run was aborted unexpectedly, the flag may be stuck.
            // Consider the run stale if it hasn't sent a heartbeat for a
            // reasonable duration based on the configured interval.
            if ($this->isStale($productExport, $now)) {
                // Reset the running flag to allow scheduling to continue
                $this->connection->update(
                    'product_export',
                    ['is_running' => 0],
                    ['id' => Uuid::fromHexToBytes($productExport['id'])],
                    ['id' => ParameterType::BINARY]
                );

                return true;
            }

            return false;
        }

        if ($productExport['generated_at'] === null) {
            return true;
        }

        $nextGenerationAt = $productExport['next_generation_at'];
        if (\is_string($nextGenerationAt)) {
            return $now >= new \DateTimeImmutable($nextGenerationAt);
        }

        $generatedAt = new \DateTimeImmutable($productExport['generated_at']);

        return $now->getTimestamp() - $generatedAt->getTimestamp() >= $productExport['interval'];
    }

    /**
     * @param array<string, mixed> $productExport
     */
    private function isStale(array $productExport, \DateTimeImmutable $now): bool
    {
        // Determine the last activity timestamp: the heartbeat of the run when available, otherwise updatedAt or createdAt
        $lastActivity = $productExport['run_heartbeat_at'] ?? $productExport['updated_at'] ?? $productExport['created_at'];
        if ($lastActivity === null) {
            return false;
        }

        $lastActivity = new \DateTimeImmutable($lastActivity);

        // Threshold: max(configured min seconds, configured factor * interval)
        $interval = max(1, $productExport['interval']);
        $threshold = max($this->staleMinSeconds, (int) \ceil($this->staleIntervalFactor * $interval));

        return ($now->getTimestamp() - $lastActivity->getTimestamp()) >= $threshold;
    }
}
