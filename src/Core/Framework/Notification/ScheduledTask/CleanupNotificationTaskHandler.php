<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Notification\ScheduledTask;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[Package('framework')]
#[AsMessageHandler(handles: CleanupNotificationTask::class)]
final class CleanupNotificationTaskHandler extends ScheduledTaskHandler
{
    private const BATCH_SIZE = 500;

    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly SystemConfigService $systemConfigService,
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $entryLifetimeSeconds = $this->systemConfigService->getInt('core.notification.entryLifetimeSeconds');

        if ($entryLifetimeSeconds <= 0) {
            return;
        }

        $deleteBefore = $this->clock
            ->now()
            ->modify(\sprintf('- %d seconds', $entryLifetimeSeconds))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        do {
            $deleted = $this->connection->executeStatement(
                'DELETE FROM `notification` WHERE `created_at` < :before LIMIT :limit',
                ['before' => $deleteBefore, 'limit' => self::BATCH_SIZE],
                ['limit' => Types::INTEGER]
            );
        } while ($deleted === self::BATCH_SIZE);
    }
}
