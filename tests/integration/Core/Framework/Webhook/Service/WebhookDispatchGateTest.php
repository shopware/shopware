<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\Customer\Event\CustomerBeforeLoginEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\AppLocaleProvider;
use Shopware\Core\Framework\App\Payload\AppPayloadServiceHelper;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Authorization\Policy\PolicyRegistry;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Hookable\HookableEventFactory;
use Shopware\Core\Framework\Webhook\Message\WebhookEventMessage;
use Shopware\Core\Framework\Webhook\Outbox\RetryDelayCalculator;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookClient;
use Shopware\Core\Framework\Webhook\Service\WebhookDeliveryService;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Framework\Webhook\Service\WebhookLoader;
use Shopware\Core\Framework\Webhook\Service\WebhookManager;
use Shopware\Core\Framework\Webhook\Service\WebhookSigningSecretResolver;
use Shopware\Core\Framework\Webhook\Webhook;
use Shopware\Core\Kernel;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\Integration\Builder\Webhook\WebhookBuilder;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Framework\Webhook\Health\WebhookHealthFixtures;

/**
 * @internal
 */
#[Package('framework')]
class WebhookDispatchGateTest extends TestCase
{
    use KernelTestBehaviour;
    use QueueTestBehaviour;
    use WebhookHealthFixtures;

    private Connection $connection;

    private IdsCollection $ids;

    private WebhookOutboxStore $outboxStore;

    /**
     * @var array<string, list<string>>
     */
    private array $appFixtureIds = [];

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->ids = new IdsCollection();
        $this->outboxStore = static::getContainer()->get(WebhookOutboxStore::class);
        $this->appFixtureIds = [];
        $this->cleanupWebhookTables();
    }

    protected function fixtureNow(): string
    {
        return self::storageTime('now');
    }

    protected function tearDown(): void
    {
        $this->cleanupWebhookTables();
        $this->cleanupAppFixtures();
    }

    public function testSuspendedWebhookShedsEventsWritingNoRows(): void
    {
        $this->seedSubscribedWebhook('wh-suspended', CustomerBeforeLoginEvent::EVENT_NAME);
        $this->seedHealth('wh-suspended', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), suspendedSince: self::storageTime('-1 hour'));

        $eventLogRowsBefore = $this->countTable('webhook_event_log');
        $deliveryRowsBefore = $this->countTable('webhook_delivery');

        $event = $this->createCustomerBeforeLoginEvent();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($event): void {
            $manager = $this->getManager();
            $manager->dispatch($event);
            $manager->dispatch($event);
            $manager->dispatch($event);
        });

        static::assertSame($eventLogRowsBefore, $this->countTable('webhook_event_log'));
        static::assertSame($deliveryRowsBefore, $this->countTable('webhook_delivery'));
    }

    public function testDisabledWebhookShedsEventsWritingNoRows(): void
    {
        $this->seedSubscribedWebhook('wh-disabled', CustomerBeforeLoginEvent::EVENT_NAME);
        $this->seedHealth('wh-disabled', EndpointState::Disabled, disabledSince: self::storageTime('-1 hour'), disabledOrigin: DisabledOrigin::Escalation);

        $event = $this->createCustomerBeforeLoginEvent();
        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($event): void {
            $this->getManager()->dispatch($event);
        });

        static::assertSame(0, $this->countTable('webhook_event_log'));
        static::assertSame(0, $this->countTable('webhook_delivery'));
    }

    public function testRoutesDegradedAndHealthyWebhooksIndependently(): void
    {
        $this->seedSubscribedWebhook('wh-degraded', CustomerBeforeLoginEvent::EVENT_NAME);
        $this->seedSubscribedWebhook('wh-healthy', CustomerBeforeLoginEvent::EVENT_NAME);
        $this->seedHealth('wh-degraded', EndpointState::Degraded, ctf: 5, cooldownUntil: self::storageTime('+5 minutes'));

        $event = $this->createCustomerBeforeLoginEvent();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($event): void {
            $this->getManager()->dispatch($event);
        });

        static::assertSame(
            [
                'wh-degraded' => WebhookEventLogDefinition::STATUS_PAUSED,
                'wh-healthy' => WebhookEventLogDefinition::STATUS_QUEUED,
            ],
            $this->connection->fetchAllKeyValue(
                'SELECT webhook.name, webhook_delivery.delivery_status
                 FROM webhook_delivery
                 INNER JOIN webhook ON webhook.id = webhook_delivery.webhook_id
                 ORDER BY webhook.name'
            )
        );

        static::assertSame(
            [
                'wh-degraded' => WebhookEventLogDefinition::STATUS_PAUSED,
                'wh-healthy' => WebhookEventLogDefinition::STATUS_QUEUED,
            ],
            $this->connection->fetchAllKeyValue(
                'SELECT webhook_name, delivery_status
                 FROM webhook_event_log
                 ORDER BY webhook_name'
            )
        );

        static::assertFalse(
            $this->connection->fetchOne(
                'SELECT 1 FROM webhook_health WHERE webhook_id = :id',
                ['id' => $this->ids->getBytes('wh-healthy')]
            )
        );
    }

    public function testLoaderWidensTheCandidateSetToSuspendedOnlyUnderTheFlag(): void
    {
        $this->seedSubscribedWebhook('wh-active', CustomerBeforeLoginEvent::EVENT_NAME);
        $this->seedSubscribedWebhook('wh-suspended', CustomerBeforeLoginEvent::EVENT_NAME, active: false);
        $this->seedHealth('wh-suspended', EndpointState::Suspended, suspendedSince: self::storageTime('-1 hour'));
        $this->seedSubscribedWebhook('wh-inactive', CustomerBeforeLoginEvent::EVENT_NAME, active: false);

        $loader = static::getContainer()->get(WebhookLoader::class);

        $flagOnIds = Feature::withFeatureEnabled(
            'WEBHOOKS_REWORK',
            fn (): array => array_map(static fn (Webhook $webhook): string => $webhook->id, $loader->getWebhooks())
        );
        $flagOffIds = Feature::withFeatureDisabled(
            'WEBHOOKS_REWORK',
            fn (): array => array_map(static fn (Webhook $webhook): string => $webhook->id, $loader->getWebhooks())
        );

        $expectedFlagOn = [$this->ids->get('wh-active'), $this->ids->get('wh-suspended')];
        sort($expectedFlagOn);
        sort($flagOnIds);

        static::assertSame($expectedFlagOn, $flagOnIds);
        static::assertSame([$this->ids->get('wh-active')], $flagOffIds);
    }

    public function testAuthStreakSuspensionLeavesSameAppSiblingHealthyAndDelivering(): void
    {
        $this->seedAppWithWebhooks(['wh-broken', 'wh-sibling'], CustomerBeforeLoginEvent::EVENT_NAME, 'https://example.com/shared-endpoint');

        $health = static::getContainer()->get(WebhookHealthService::class);

        $this->createDelivery('evt-trial', 'wh-broken', WebhookEventLogDefinition::STATUS_QUEUED);
        $entry = $this->claimRunningEntry('evt-trial');

        $health->recordFailure($this->ids->get('wh-broken'), ErrorClassification::NonTransientAuth, $entry);
        $health->recordFailure($this->ids->get('wh-broken'), ErrorClassification::NonTransientAuth, $entry);
        $health->recordFailure($this->ids->get('wh-broken'), ErrorClassification::NonTransientAuth, $entry);

        $this->assertState('wh-broken', EndpointState::Suspended);

        static::assertFalse(
            $this->connection->fetchOne(
                'SELECT 1 FROM webhook_health WHERE webhook_id = :id',
                ['id' => $this->ids->getBytes('wh-sibling')]
            )
        );

        // The trial attempt that drove the suspension is over, so the count below sees only what the dispatch wrote.
        $this->deleteOutboxRows('evt-trial');

        $event = $this->createCustomerBeforeLoginEvent();
        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($event): void {
            $this->getManager()->dispatch($event);
        });

        $siblingStatus = $this->connection->fetchOne(
            'SELECT delivery_status FROM webhook_delivery WHERE webhook_id = :id',
            ['id' => $this->ids->getBytes('wh-sibling')]
        );
        static::assertSame(WebhookEventLogDefinition::STATUS_QUEUED, $siblingStatus);
        static::assertSame(0, $this->countOutboxRowsForWebhook('wh-broken'));
    }

    public function testClaimableEscapeRowIsDeliveredOnceAndItsFailureFeedsTheStreak(): void
    {
        // Simulate a claimable row committed after the suspension pause sweep.
        $this->seedSubscribedWebhook('wh-escape', CustomerBeforeLoginEvent::EVENT_NAME, active: false);
        $this->seedHealth(
            'wh-escape',
            EndpointState::Suspended,
            cnf: 3,
            cooldownUntil: self::storageTime('+5 minutes'),
            suspendedSince: self::storageTime('-1 hour'),
        );
        $this->createDelivery('evt-escape', 'wh-escape', WebhookEventLogDefinition::STATUS_QUEUED);

        $store = static::getContainer()->get(WebhookOutboxStore::class);
        $partitionKey = Hasher::hashBinary(WebhookEventMessage::DEFAULT_PARTITION_KEY, 'xxh128');
        $claimable = [WebhookEventLogDefinition::STATUS_QUEUED, WebhookEventLogDefinition::STATUS_PENDING_RETRY];

        $due = $store->fetchDue($partitionKey, $claimable, 10);
        static::assertCount(1, $due);
        static::assertSame($this->ids->get('evt-escape'), $due[0]->webhookEventId);
        $entry = $store->markRunning($this->ids->get('evt-escape'));
        static::assertNotNull($entry);
        static::assertSame([], $store->fetchDue($partitionKey, $claimable, 10));

        $health = static::getContainer()->get(WebhookHealthService::class);
        $result = $health->recordFailure($this->ids->get('wh-escape'), ErrorClassification::NonTransientAuth, $entry);

        static::assertSame(EndpointState::Suspended, $result);
        $row = $this->connection->fetchAssociative(
            'SELECT consecutive_non_transient_failures, degraded_cycle_count FROM webhook_health WHERE webhook_id = :id',
            ['id' => $this->ids->getBytes('wh-escape')]
        );
        static::assertNotFalse($row);
        static::assertSame(4, (int) $row['consecutive_non_transient_failures']);
        static::assertSame(0, (int) $row['degraded_cycle_count']);
    }

    // Use async delivery so queued and held rows remain observable.
    private function getManager(): WebhookManager
    {
        $isAdminWorkerEnabled = false;
        $healthService = static::getContainer()->get(WebhookHealthService::class);
        $webhookClient = new WebhookClient(
            static::getContainer()->get('shopware.webhook.guzzle'),
            static::getContainer()->get(ClockInterface::class),
        );

        $deliveryService = new WebhookDeliveryService(
            $webhookClient,
            static::getContainer()->get(AppPayloadServiceHelper::class),
            static::getContainer()->get(WebhookSigningSecretResolver::class),
            static::getContainer()->get(WebhookOutboxStore::class),
            static::getContainer()->get(RetryDelayCalculator::class),
            static::getContainer()->get('messenger.default_bus'),
            $healthService,
            static::getContainer()->get('logger'),
            $isAdminWorkerEnabled,
        );

        return new WebhookManager(
            static::getContainer()->get(WebhookLoader::class),
            static::getContainer()->get(HookableEventFactory::class),
            static::getContainer()->get(AppLocaleProvider::class),
            static::getContainer()->get(AppPayloadServiceHelper::class),
            $webhookClient,
            static::getContainer()->get('messenger.default_bus'),
            $_SERVER['APP_URL'],
            Kernel::SHOPWARE_FALLBACK_VERSION,
            $isAdminWorkerEnabled,
            $deliveryService,
            static::getContainer()->get(WebhookOutboxStore::class),
            static::getContainer()->get(PolicyRegistry::class),
            $healthService,
        );
    }

    private function createCustomerBeforeLoginEvent(): CustomerBeforeLoginEvent
    {
        return new CustomerBeforeLoginEvent(
            static::getContainer()->get(SalesChannelContextFactory::class)->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL),
            'test@example.com'
        );
    }

    private function seedSubscribedWebhook(string $key, string $eventName, bool $active = true): void
    {
        $adminId = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM user WHERE username = :username', ['username' => 'admin']);
        static::assertIsString($adminId);

        $webhook = WebhookBuilder::ownedByUser($adminId)
            ->id($this->ids->get($key))
            ->name($key)
            ->subscribe($eventName, 'https://example.com/webhook');
        if (!$active) {
            $webhook->inactive();
        }
        $webhook->insert($this->connection);
    }

    /**
     * @param list<string> $webhookKeys
     */
    private function seedAppWithWebhooks(array $webhookKeys, string $eventName, string $url): void
    {
        $unique = Uuid::randomHex();
        $aclRoleId = Uuid::randomBytes();
        $integrationId = Uuid::randomBytes();
        $appId = Uuid::randomBytes();
        $now = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $this->connection->insert('acl_role', [
            'id' => $aclRoleId,
            'name' => 'role-' . $unique,
            'privileges' => json_encode([], \JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        $this->appFixtureIds['acl_role'][] = $aclRoleId;

        $this->connection->insert('integration', [
            'id' => $integrationId,
            'access_key' => 'key-' . $unique,
            'secret_access_key' => 'secret-' . $unique,
            'label' => 'integration-' . $unique,
            'created_at' => $now,
        ]);
        $this->appFixtureIds['integration'][] = $integrationId;

        $this->connection->insert('app', [
            'id' => $appId,
            'name' => 'app-' . $unique,
            'path' => '/dev/null',
            'version' => '1.0.0',
            'active' => 1,
            'app_secret' => 'app-secret-' . $unique,
            'integration_id' => $integrationId,
            'acl_role_id' => $aclRoleId,
            'created_at' => $now,
        ]);
        $this->appFixtureIds['app'][] = $appId;

        foreach ($webhookKeys as $key) {
            $this->connection->insert('webhook', [
                'id' => $this->ids->getBytes($key),
                'name' => $key,
                'event_name' => $eventName,
                'url' => $url,
                'active' => 1,
                'app_id' => $appId,
                'created_at' => $now,
            ]);
        }
    }

    private function deleteOutboxRows(string $eventKey): void
    {
        $this->connection->executeStatement(
            'DELETE FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => $this->ids->getBytes($eventKey)]
        );
        $this->connection->executeStatement(
            'DELETE FROM webhook_event_log WHERE id = :id',
            ['id' => $this->ids->getBytes($eventKey)]
        );
    }

    private function countTable(string $table): int
    {
        return (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $table));
    }

    private function countOutboxRowsForWebhook(string $key): int
    {
        $deliveries = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM webhook_delivery WHERE webhook_id = :id',
            ['id' => $this->ids->getBytes($key)]
        );
        $logs = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM webhook_event_log WHERE webhook_name = :name',
            ['name' => $key]
        );

        return $deliveries + $logs;
    }

    private function cleanupWebhookTables(): void
    {
        $this->connection->executeStatement('DELETE FROM webhook_stream');
        $this->connection->executeStatement('DELETE FROM webhook_delivery');
        $this->connection->executeStatement('DELETE FROM webhook_event_log');
        $this->connection->executeStatement('DELETE FROM webhook_health');
        $this->connection->executeStatement('DELETE FROM webhook');
    }

    private function cleanupAppFixtures(): void
    {
        foreach (['app', 'integration', 'acl_role'] as $table) {
            foreach ($this->appFixtureIds[$table] ?? [] as $id) {
                $this->connection->executeStatement(
                    \sprintf('DELETE FROM %s WHERE id = :id', $table),
                    ['id' => $id]
                );
            }
        }

        $this->appFixtureIds = [];
    }
}
