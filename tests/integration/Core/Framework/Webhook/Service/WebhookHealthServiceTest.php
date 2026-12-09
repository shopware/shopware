<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Framework\Webhook\WebhookFailureStrategy;
use Shopware\Core\Test\Integration\Builder\Webhook\WebhookBuilder;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Tests\Integration\Core\Framework\Webhook\Health\WebhookHealthFixtures;

/**
 * @internal
 */
#[Package('framework')]
class WebhookHealthServiceTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private IdsCollection $ids;

    private Connection $connection;

    private WebhookHealthService $service;

    private WebhookOutboxStore $outboxStore;

    protected function fixtureNow(): string
    {
        return self::storageTime('now');
    }

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->service = static::getContainer()->get(WebhookHealthService::class);
        $this->outboxStore = static::getContainer()->get(WebhookOutboxStore::class);
    }

    public function testRecordTerminalFailureIncrementsBelowThreshold(): void
    {
        WebhookBuilder::withoutOwner()
            ->id($this->ids->get('wh-1'))
            ->errorCount(0)
            ->insert($this->connection);

        $this->service->recordLegacyFailure($this->ids->get('wh-1'), WebhookFailureStrategy::DisableOnThreshold);

        static::assertSame(1, $this->fetchErrorCount('wh-1'));
        static::assertTrue($this->fetchActive('wh-1'));
    }

    public function testRecordTerminalFailureDeactivatesAtThreshold(): void
    {
        WebhookBuilder::withoutOwner()
            ->id($this->ids->get('wh-1'))
            ->errorCount(WebhookFailureStrategy::MAX_ERROR_COUNT - 1)
            ->insert($this->connection);

        $this->service->recordLegacyFailure($this->ids->get('wh-1'), WebhookFailureStrategy::DisableOnThreshold);

        static::assertSame(0, $this->fetchErrorCount('wh-1'));
        static::assertFalse($this->fetchActive('wh-1'));
    }

    public function testRecordTerminalFailureIsNoOpOnInactiveWebhook(): void
    {
        WebhookBuilder::withoutOwner()
            ->id($this->ids->get('wh-1'))
            ->inactive()
            ->errorCount(3)
            ->insert($this->connection);

        $this->service->recordLegacyFailure($this->ids->get('wh-1'), WebhookFailureStrategy::DisableOnThreshold);

        static::assertSame(3, $this->fetchErrorCount('wh-1'));
        static::assertFalse($this->fetchActive('wh-1'));
    }

    public function testRecordTerminalFailureIsNoOpOnMissingWebhook(): void
    {
        $this->service->recordLegacyFailure(Uuid::randomHex(), WebhookFailureStrategy::DisableOnThreshold);

        $this->addToAssertionCount(1);
    }

    public function testRecordTerminalFailureKeepsActiveUnderIgnoreStrategy(): void
    {
        WebhookBuilder::withoutOwner()
            ->id($this->ids->get('wh-1'))
            ->errorCount(WebhookFailureStrategy::MAX_ERROR_COUNT + 5)
            ->insert($this->connection);

        $this->service->recordLegacyFailure($this->ids->get('wh-1'), WebhookFailureStrategy::Ignore);

        static::assertSame(WebhookFailureStrategy::MAX_ERROR_COUNT + 6, $this->fetchErrorCount('wh-1'));
        static::assertTrue($this->fetchActive('wh-1'));
    }

    public function testResetErrorCount(): void
    {
        WebhookBuilder::withoutOwner()
            ->id($this->ids->get('wh-1'))
            ->errorCount(5)
            ->insert($this->connection);

        $this->service->resetErrorCount($this->ids->get('wh-1'));

        static::assertSame(0, $this->fetchErrorCount('wh-1'));
    }

    public function testRecordFailureOnAReclaimedAttemptWritesNoHealthEvidence(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Healthy);
        $this->createDelivery('evt-1', 'wh-1', WebhookEventLogDefinition::STATUS_QUEUED);

        $entry = $this->claimRunningEntry('evt-1');

        $before = $this->fetchHealthRow('wh-1');

        $this->connection->executeStatement(
            'UPDATE webhook_delivery SET execution_count = execution_count + 1 WHERE webhook_event_log_id = :id',
            ['id' => $this->ids->getBytes('evt-1')]
        );

        $state = $this->service->recordFailure($this->ids->get('wh-1'), ErrorClassification::Transient, $entry);

        static::assertSame($before, $this->fetchHealthRow('wh-1'));
        static::assertNull($state);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchHealthRow(string $key): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM webhook_health WHERE webhook_id = :id',
            ['id' => $this->ids->getBytes($key)]
        );

        static::assertIsArray($row);

        return $row;
    }
}
