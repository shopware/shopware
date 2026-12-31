<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Notification\ScheduledTask;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Registry\TaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\Notification\ScheduledTask\CleanupNotificationTask;
use Shopware\Core\Framework\Notification\ScheduledTask\CleanupNotificationTaskHandler;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
class CleanupNotificationTaskHandlerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const NOW = '2026-10-22 12:00:00';

    private const DAY = 86400;

    private Connection $connection;

    private SystemConfigService $systemConfigService;

    /**
     * @var EntityRepository<ScheduledTaskCollection>
     */
    private EntityRepository $scheduledTaskRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM `notification`');

        $this->systemConfigService = static::getContainer()->get(SystemConfigService::class);
        $this->scheduledTaskRepository = static::getContainer()->get('scheduled_task.repository');
    }

    /**
     * @param list<string> $createdAt
     * @param list<string> $expectedMessages
     */
    #[DataProvider('cleanupProvider')]
    public function testRunDeletesNotificationsOlderThanTheLifetime(int $entryLifetimeSeconds, array $createdAt, array $expectedMessages): void
    {
        $this->systemConfigService->set('core.notification.entryLifetimeSeconds', $entryLifetimeSeconds);

        foreach ($createdAt as $date) {
            $this->insertNotification($date, $date);
        }

        $this->createHandler()->run();

        static::assertSame($expectedMessages, $this->fetchMessages());
    }

    /**
     * @return iterable<string, array{int, list<string>, list<string>}>
     */
    public static function cleanupProvider(): iterable
    {
        $dates = ['2026-08-01 12:00:00', '2026-09-22 11:59:59', '2026-09-22 12:00:00', '2026-10-22 11:00:00'];

        yield 'keeps the last 30 days' => [30 * self::DAY, $dates, ['2026-09-22 12:00:00', '2026-10-22 11:00:00']];
        yield 'keeps the last day' => [self::DAY, $dates, ['2026-10-22 11:00:00']];
        yield 'keeps everything when disabled' => [-1, $dates, $dates];
        yield 'keeps everything when the lifetime is zero' => [0, $dates, $dates];
    }

    public function testRunDeletesMoreThanOneBatch(): void
    {
        $this->systemConfigService->set('core.notification.entryLifetimeSeconds', 30 * self::DAY);

        for ($i = 0; $i < 1001; ++$i) {
            $this->insertNotification('2026-01-01 12:00:00', 'old');
        }
        $this->insertNotification('2026-10-22 11:00:00', 'new');

        $this->createHandler()->run();

        static::assertSame(['new'], $this->fetchMessages());
    }

    public function testIsRegistered(): void
    {
        $registry = static::getContainer()->get(TaskRegistry::class);
        $registry->registerTasks();

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', CleanupNotificationTask::getTaskName()));
        $task = $this->scheduledTaskRepository->search($criteria, Context::createDefaultContext())->getEntities()->first();

        static::assertNotNull($task);
        static::assertSame(CleanupNotificationTask::getDefaultInterval(), $task->getRunInterval());
    }

    private function createHandler(): CleanupNotificationTaskHandler
    {
        return new CleanupNotificationTaskHandler(
            $this->scheduledTaskRepository,
            static::createStub(LoggerInterface::class),
            $this->systemConfigService,
            $this->connection,
            new MockClock(new \DateTimeImmutable(self::NOW)),
        );
    }

    private function insertNotification(string $createdAt, string $message): void
    {
        $this->connection->insert('notification', [
            'id' => Uuid::randomBytes(),
            'status' => 'info',
            'message' => $message,
            'admin_only' => 0,
            'required_privileges' => '[]',
            'created_at' => (new \DateTimeImmutable($createdAt))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    /**
     * @return list<string>
     */
    private function fetchMessages(): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn('SELECT `message` FROM `notification` ORDER BY `created_at`, `message`');
    }
}
