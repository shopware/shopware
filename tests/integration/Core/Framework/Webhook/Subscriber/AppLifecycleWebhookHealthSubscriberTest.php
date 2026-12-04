<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Subscriber;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\Event\AppInstalledEvent;
use Shopware\Core\Framework\App\Event\AppUpdatedEvent;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Event\WebhookActivatedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookActivationTrigger;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Outbox\OutboxInsert;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Tests\Integration\Core\Framework\Webhook\Health\WebhookHealthFixtures;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
class AppLifecycleWebhookHealthSubscriberTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const SUSPENDED_SINCE = '2026-06-01 12:00:00.000';

    private const DISABLED_SINCE = '2026-06-02 12:00:00.000';

    private Connection $connection;

    private IdsCollection $ids;

    private EventDispatcherInterface $eventDispatcher;

    private WebhookOutboxStore $outboxStore;

    protected function fixtureNow(): string
    {
        return self::storageTime('now');
    }

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->ids = new IdsCollection();
        $this->eventDispatcher = static::getContainer()->get('event_dispatcher');
        $this->outboxStore = static::getContainer()->get(WebhookOutboxStore::class);
    }

    public function testAppUpdateResetsTheAppsNonHealthyWebhooksSparingTheOperatorKill(): void
    {
        $appId = $this->createApp('SwagReregApp');
        $otherAppId = $this->createApp('SwagOtherApp');

        $this->seedWebhook('wh-degraded', active: true, errorCount: 5, appId: $appId);
        $this->seedHealth('wh-degraded', EndpointState::Degraded, ctf: 5, cycle: 2, cooldownUntil: self::storageTime('+5 minutes'));
        $this->seedWebhook('wh-suspended', active: false, errorCount: 3, appId: $appId);
        $this->seedHealth(
            'wh-suspended',
            EndpointState::Suspended,
            cnf: 3,
            cooldownUntil: self::storageTime('+4 hours'),
            suspendedSince: self::SUSPENDED_SINCE,
        );
        $this->seedHeldRow('evt-held', 'wh-suspended');
        $this->seedWebhook('wh-escalation', active: false, errorCount: 3, appId: $appId);
        $this->seedHealth(
            'wh-escalation',
            EndpointState::Disabled,
            cnf: 3,
            disabledSince: self::DISABLED_SINCE,
            disabledOrigin: DisabledOrigin::Escalation,
        );
        // A column that says on (written while the flag was off, for example) must not win over the operator's disable.
        $this->seedWebhook('wh-operator', active: true, errorCount: 0, appId: $appId);
        $this->seedHealth('wh-operator', EndpointState::Disabled, disabledSince: self::DISABLED_SINCE, disabledOrigin: DisabledOrigin::Operator);
        $this->seedWebhook('wh-other', active: false, errorCount: 3, appId: $otherAppId);
        $this->seedHealth('wh-other', EndpointState::Suspended, cnf: 3, suspendedSince: self::SUSPENDED_SINCE);

        $events = $this->captureActivatedEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($appId): void {
            $this->eventDispatcher->dispatch($this->appUpdatedEvent($appId));
        });

        foreach (['wh-degraded', 'wh-suspended', 'wh-escalation'] as $key) {
            $health = $this->fetchHealthRow($key);
            static::assertSame(EndpointState::Healthy->value, $health['endpoint_state'], $key);
            static::assertSame(0, (int) $health['consecutive_transient_failures'], $key);
            static::assertSame(0, (int) $health['consecutive_non_transient_failures'], $key);
            static::assertSame(0, (int) $health['degraded_cycle_count'], $key);
            static::assertNull($health['cooldown_until'], $key);
            static::assertNull($health['suspended_since'], $key);
            static::assertNull($health['disabled_since'], $key);
            static::assertNull($health['disabled_origin'], $key);
            static::assertSame(['active' => 1, 'error_count' => 0], $this->fetchBcColumns($key), $key);
        }

        $this->assertHeldRowResumed('evt-held');

        $operator = $this->fetchHealthRow('wh-operator');
        static::assertSame(EndpointState::Disabled->value, $operator['endpoint_state']);
        static::assertSame(DisabledOrigin::Operator->value, $operator['disabled_origin']);
        static::assertSame(1, $this->fetchBcColumns('wh-operator')['active'], 'a refused reactivation writes nothing, not even the synced column');

        static::assertSame(EndpointState::Suspended->value, $this->fetchHealthRow('wh-other')['endpoint_state']);

        $activated = $events();
        static::assertCount(3, $activated);
        $byWebhookId = [];
        foreach ($activated as $event) {
            $byWebhookId[$event->webhookId] = $event;
            static::assertSame(WebhookActivationTrigger::AppReset, $event->trigger);
        }
        static::assertEqualsCanonicalizing(
            [$this->ids->get('wh-degraded'), $this->ids->get('wh-suspended'), $this->ids->get('wh-escalation')],
            array_keys($byWebhookId),
        );
        static::assertSame(EndpointState::Degraded, $byWebhookId[$this->ids->get('wh-degraded')]->fromState);
        static::assertSame(EndpointState::Suspended, $byWebhookId[$this->ids->get('wh-suspended')]->fromState);
        static::assertSame(EndpointState::Disabled, $byWebhookId[$this->ids->get('wh-escalation')]->fromState);
        static::assertSame(
            self::SUSPENDED_SINCE,
            $byWebhookId[$this->ids->get('wh-suspended')]->clearedSuspendedSince?->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        );
    }

    public function testAppInstallResetsASuspendedWebhook(): void
    {
        $appId = $this->createApp('SwagInstallApp');
        $this->seedWebhook('wh', active: false, errorCount: 3, appId: $appId);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::SUSPENDED_SINCE);

        $events = $this->captureActivatedEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($appId): void {
            $this->eventDispatcher->dispatch(new AppInstalledEvent($this->appEntity($appId), $this->manifest(), Context::createDefaultContext()));
        });

        static::assertSame(EndpointState::Healthy->value, $this->fetchHealthRow('wh')['endpoint_state']);

        $activated = $events();
        static::assertCount(1, $activated);
        static::assertSame($this->ids->get('wh'), $activated[0]->webhookId);
        static::assertSame(WebhookActivationTrigger::AppReset, $activated[0]->trigger);
        static::assertSame(EndpointState::Suspended, $activated[0]->fromState);
    }

    public function testAppUpdateIsNoOpUnderFlagOff(): void
    {
        $appId = $this->createApp('SwagFlagOffApp');
        $this->seedWebhook('wh', active: false, errorCount: 3, appId: $appId);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::SUSPENDED_SINCE);
        $this->seedHeldRow('evt-held', 'wh');

        $events = $this->captureActivatedEvents();

        Feature::withFeatureDisabled('WEBHOOKS_REWORK', function () use ($appId): void {
            $this->eventDispatcher->dispatch($this->appUpdatedEvent($appId));
        });

        static::assertCount(0, $events());
        static::assertSame(EndpointState::Suspended->value, $this->fetchHealthRow('wh')['endpoint_state']);
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    /**
     * @return \Closure(): list<WebhookActivatedEvent>
     */
    private function captureActivatedEvents(): \Closure
    {
        /** @var \ArrayObject<int, WebhookActivatedEvent> $captured */
        $captured = new \ArrayObject();
        $listener = static function (WebhookActivatedEvent $event) use ($captured): void {
            $captured->append($event);
        };
        $hooks = EventHookDispatcher::fromContainer(static::getContainer());
        $hooks->on(WebhookActivatedEvent::class, $listener);

        return static function () use ($captured, $listener, $hooks): array {
            $hooks->off(WebhookActivatedEvent::class, $listener);

            return array_values($captured->getArrayCopy());
        };
    }

    public function testAppUpdateSwitchesOnTheAppsWebhooksThatAreOffWithoutARowOrBehindAHealthyRow(): void
    {
        $appId = $this->createApp('SwagReregApp');
        $this->seedWebhook('wh-off-without-row', active: false, errorCount: 0, appId: $appId);
        $this->seedWebhook('wh-off-behind-healthy-row', active: false, errorCount: 0, appId: $appId);
        $this->seedHealth('wh-off-behind-healthy-row', EndpointState::Healthy);
        $this->seedWebhook('wh-on-without-row', active: true, errorCount: 0, appId: $appId);

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($appId): void {
            $this->eventDispatcher->dispatch($this->appUpdatedEvent($appId));
        });

        foreach (['wh-off-without-row', 'wh-off-behind-healthy-row'] as $key) {
            static::assertSame(EndpointState::Healthy->value, $this->fetchHealthRow($key)['endpoint_state'], $key);
            static::assertSame(['active' => 1, 'error_count' => 0], $this->fetchBcColumns($key), $key);
        }
        static::assertNull($this->fetchHealthColumn('wh-on-without-row', 'endpoint_state'), 'a webhook that is on and has no row needs none');
        static::assertTrue($this->fetchActive('wh-on-without-row'));
    }

    private function appUpdatedEvent(string $appId): AppUpdatedEvent
    {
        return new AppUpdatedEvent($this->appEntity($appId), $this->manifest(), Context::createDefaultContext());
    }

    private function appEntity(string $appId): AppEntity
    {
        $app = static::getContainer()->get('app.repository')
            ->search(new Criteria([$appId]), Context::createDefaultContext())
            ->getEntities()
            ->first();
        static::assertInstanceOf(AppEntity::class, $app);

        return $app;
    }

    private function manifest(): Manifest
    {
        return Manifest::createFromXmlFile(__DIR__ . '/../../App/Manifest/_fixtures/minimal/manifest.xml');
    }

    private function createApp(string $name): string
    {
        $appId = Uuid::randomHex();
        static::getContainer()->get('app.repository')->create([[
            'id' => $appId,
            'name' => $name,
            'path' => 'custom/apps/' . $name,
            'active' => true,
            'version' => '1.0.0',
            'label' => $name,
            'integration' => ['label' => $name, 'accessKey' => Uuid::randomHex(), 'secretAccessKey' => Uuid::randomHex()],
            'aclRole' => ['name' => $name],
        ]], Context::createDefaultContext());

        return $appId;
    }

    private function seedHeldRow(string $eventKey, string $webhookKey): void
    {
        $entry = $this->outboxStore->recordHeldOutboxEntry(new OutboxInsert(
            webhookEventId: $this->ids->get($eventKey),
            webhookId: $this->ids->get($webhookKey),
            partitionKey: Hasher::hashBinary('default', 'xxh128'),
            serializedMessage: 'serialized-payload',
        ));
        static::assertNotNull($entry);
    }

    private function assertHeldRowResumed(string $eventKey): void
    {
        $this->assertDeliveryStatus($eventKey, WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus($eventKey, WebhookEventLogDefinition::STATUS_PENDING_RETRY);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchHealthRow(string $key): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT endpoint_state, consecutive_transient_failures, consecutive_non_transient_failures,
                    degraded_cycle_count, cooldown_until, suspended_since, disabled_since, disabled_origin
             FROM webhook_health WHERE webhook_id = :id',
            ['id' => $this->ids->getBytes($key)],
        );
        static::assertIsArray($row);

        return $row;
    }

    /**
     * @return array{active: int, error_count: int}
     */
    private function fetchBcColumns(string $key): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT active, error_count FROM webhook WHERE id = :id',
            ['id' => $this->ids->getBytes($key)],
        );
        static::assertIsArray($row);

        return ['active' => (int) $row['active'], 'error_count' => (int) $row['error_count']];
    }
}
