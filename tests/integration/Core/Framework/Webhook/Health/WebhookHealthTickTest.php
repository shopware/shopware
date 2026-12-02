<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\Event\AppActivatedEvent;
use Shopware\Core\Framework\App\Event\AppDeactivatedEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Event\WebhookActivatedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookActivationTrigger;
use Shopware\Core\Framework\Webhook\Event\WebhookDegradedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookDisabledEvent;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Health\HealthConfig;
use Shopware\Core\Framework\Webhook\Health\WebhookDispatchDecision;
use Shopware\Core\Framework\Webhook\Health\WebhookHealthTick;
use Shopware\Core\Framework\Webhook\Message\WebhookEventMessage;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Framework\Webhook\Subscriber\WebhookHealthNotificationSubscriber;
use Shopware\Core\Test\Integration\Builder\Webhook\WebhookBuilder;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
class WebhookHealthTickTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const COOLDOWN_TIER_1 = 600;

    private Connection $connection;

    private WebhookHealthService $service;

    private EventDispatcherInterface $eventDispatcher;

    private IdsCollection $ids;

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
        $this->eventDispatcher = static::getContainer()->get('event_dispatcher');
    }

    public function testTickReleasesTheOldestHeldRowWhenTheCooldownHasElapsed(): void
    {
        $this->seedWebhook('wh-due');
        $this->seedHealth(
            'wh-due',
            EndpointState::Degraded,
            cooldownUntil: self::storageTime('-1 hour'),
            ctf: 5,
            cycle: 3,
        );
        $this->createDelivery('evt-1', 'wh-due', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-2', 'wh-due', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->service->tick();

        $this->assertDeliveryStatus('evt-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-1');
        $this->assertDeliveryStatus('evt-2', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertEventLogStatus('evt-2', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertState('wh-due', EndpointState::Degraded);
        static::assertSame(3, $this->fetchCycle('wh-due'));
    }

    public function testTickDoesNotReleaseBeforeTheCooldownExpires(): void
    {
        $this->seedWebhook('wh-cooling');
        $this->seedHealth('wh-cooling', EndpointState::Degraded, cooldownUntil: self::storageTime('+1 hour'));
        $this->createDelivery('evt-cooling', 'wh-cooling', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();

        $this->assertDeliveryStatus('evt-cooling', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertState('wh-cooling', EndpointState::Degraded);
    }

    public function testTickNoOpsWhileAReleaseIsInFlight(): void
    {
        $this->seedWebhook('wh-claimable');
        $this->seedHealth('wh-claimable', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial-claimable', 'wh-claimable', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->createDelivery('evt-held-claimable', 'wh-claimable', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->seedWebhook('wh-running');
        $this->seedHealth('wh-running', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial-running', 'wh-running', WebhookEventLogDefinition::STATUS_RUNNING, previousAttempts: 1, lastAttemptAt: self::storageTime('now'));
        $this->createDelivery('evt-held-running', 'wh-running', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();

        $this->assertDeliveryStatus('evt-held-claimable', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertDeliveryStatus('evt-held-running', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertState('wh-claimable', EndpointState::Degraded);
        $this->assertState('wh-running', EndpointState::Degraded);
    }

    public function testTickPullsAWaitingRetryForwardAsTheTrialInsteadOfReleasingAHeldRow(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-far', 'wh-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY, previousAttempts: 5);
        $this->setNextRetryAt('evt-far', self::storageTime('+4 hours'));
        $this->createDelivery('evt-held', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();

        $this->assertDeliveryStatus('evt-far', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-far', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-far');
        static::assertSame($this->fetchDeliveryId('evt-far'), $this->fetchTrialDeliveryId('wh-1'));
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertState('wh-1', EndpointState::Degraded);
    }

    public function testTickPullsAWaitingRetryForwardInsteadOfIdlePromoting(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-far', 'wh-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY, previousAttempts: 5);
        $this->setNextRetryAt('evt-far', self::storageTime('+4 hours'));

        $this->service->tick();

        $this->assertState('wh-1', EndpointState::Degraded);
        $this->assertNextRetryAtIsNow('evt-far');
        static::assertSame($this->fetchDeliveryId('evt-far'), $this->fetchTrialDeliveryId('wh-1'));
    }

    public function testTickLeavesADeliverableRowThatIsAlreadyDueAlone(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-due', 'wh-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY, previousAttempts: 1);
        $dueAt = self::storageTime('-1 minute');
        $this->setNextRetryAt('evt-due', $dueAt);
        $this->createDelivery('evt-held', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();

        static::assertSame($dueAt, $this->fetchNextRetryAt('evt-due'));
        static::assertNull($this->fetchTrialDeliveryId('wh-1'));
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertState('wh-1', EndpointState::Degraded);
    }

    public function testTickLeavesAWaitingRetryAloneWhileTheCooldownRuns(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('+1 hour'), ctf: 5);
        $this->createDelivery('evt-far', 'wh-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY, previousAttempts: 5);
        $farAt = self::storageTime('+4 hours');
        $this->setNextRetryAt('evt-far', $farAt);

        $this->service->tick();

        static::assertSame($farAt, $this->fetchNextRetryAt('evt-far'));
        static::assertNull($this->fetchTrialDeliveryId('wh-1'));
        $this->assertState('wh-1', EndpointState::Degraded);
    }

    public function testCrashedDegradedTrialRecoversAndItsLateSuccessStillPromotes(): void
    {
        $outboxStore = static::getContainer()->get(WebhookOutboxStore::class);

        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-held', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        static::assertNotNull($outboxStore->markRunning($this->ids->get('evt-trial')));

        $this->service->tick();
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertState('wh-1', EndpointState::Degraded);

        $outboxStore->resetRunningForPartition(Hasher::hashBinary(WebhookEventMessage::DEFAULT_PARTITION_KEY, 'xxh128'), 0);
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);

        $entry = $outboxStore->markRunning($this->ids->get('evt-trial'));
        static::assertNotNull($entry);
        static::assertTrue($outboxStore->markSuccess($entry, null));
        $this->service->recordSuccess($this->ids->get('wh-1'));

        $this->assertState('wh-1', EndpointState::Healthy);
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-held');
    }

    public function testACrashedTrialClaimedAgainStillMovesTheLadder(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-held', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->claimRunningEntry('evt-trial');
        $this->outboxStore->resetRunningForPartition(Hasher::hashBinary(WebhookEventMessage::DEFAULT_PARTITION_KEY, 'xxh128'), 0);
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        static::assertSame($this->fetchDeliveryId('evt-trial'), $this->fetchTrialDeliveryId('wh-1'));

        $result = $this->service->recordFailure($this->ids->get('wh-1'), ErrorClassification::Transient, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Degraded, $result);
        static::assertSame(1, $this->fetchCycle('wh-1'), 'the same delivery row is still the released trial after crash recovery');
        $this->assertCooldownAbout('wh-1', self::COOLDOWN_TIER_1);
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    public function testTickIdlePromotesAnIdleDegradedWebhookKeepingTheFailureStreaks(): void
    {
        $suspendedSince = '2026-06-01 12:00:00.000';
        $this->seedWebhook('wh-1', active: false, errorCount: 7);
        $this->seedHealth(
            'wh-1',
            EndpointState::Degraded,
            cooldownUntil: self::storageTime('-1 hour'),
            ctf: 7,
            cnf: 1,
            cycle: 3,
            suspendedSince: $suspendedSince,
        );

        $events = $this->captureActivatedEvents();

        $this->service->tick();

        $this->assertState('wh-1', EndpointState::Healthy);
        static::assertSame(7, $this->fetchCtf('wh-1'));
        static::assertSame(1, $this->fetchCnf('wh-1'));
        static::assertSame(0, $this->fetchCycle('wh-1'));
        static::assertNull($this->fetchHealthColumn('wh-1', 'cooldown_until'));
        static::assertNull($this->fetchHealthColumn('wh-1', 'suspended_since'), 'reaching HEALTHY ends the suspension episode');

        static::assertTrue($this->fetchActive('wh-1'));
        static::assertSame(0, $this->fetchErrorCount('wh-1'));

        $activated = $events();
        static::assertCount(1, $activated, 'idle promotion must dispatch exactly one WebhookActivatedEvent');
        static::assertSame($this->ids->get('wh-1'), $activated[0]->webhookId);
        static::assertSame(EndpointState::Degraded, $activated[0]->fromState);
        static::assertSame(WebhookActivationTrigger::Idle, $activated[0]->trigger);
        static::assertSame(
            $suspendedSince,
            $activated[0]->clearedSuspendedSince?->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'the event must carry the suspended_since value this recovery cleared',
        );
    }

    public function testALifecycleEventReachesASubscriberCreatedAfterTheSubscriberListWasCached(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 4);

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            // The idle promotion dispatches its lifecycle event, which loads the per-process subscriber list.
            $this->newTick()->run();
            $this->assertState('wh-1', EndpointState::Healthy);

            // Another process subscribes afterwards: raw SQL invalidates nothing in this process.
            $adminId = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM user WHERE username = :username', ['username' => 'admin']);
            static::assertIsString($adminId);

            WebhookBuilder::ownedByUser($adminId)
                ->id($this->ids->get('observer'))
                ->name('observer')
                ->subscribe(WebhookDegradedEvent::NAME, 'https://example.com/operator-events')
                ->insert($this->connection);

            $this->createDelivery('evt-1', 'wh-1', WebhookEventLogDefinition::STATUS_QUEUED);
            $this->service->recordFailure($this->ids->get('wh-1'), ErrorClassification::Transient, $this->claimRunningEntry('evt-1'));
        });

        $this->assertState('wh-1', EndpointState::Degraded);
        static::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM webhook_delivery WHERE webhook_id = :id', ['id' => $this->ids->getBytes('observer')]),
            'a lifecycle event must reach a webhook another process subscribed after this process cached its subscriber list',
        );
    }

    public function testTickNeverIdlePromotesWhileTheReleasedTrialIsPending(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-1', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->assertDeliveryStatus('evt-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        $this->service->tick();

        $this->assertState('wh-1', EndpointState::Degraded);
    }

    public function testAReleasedTrialsTransientFailureAdvancesTheLadderAtTheResult(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-1', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        $cooldownAtRelease = $this->fetchHealthColumn('wh-1', 'cooldown_until');

        $this->service->tick();

        static::assertSame(0, $this->fetchCycle('wh-1'));
        static::assertSame($cooldownAtRelease, $this->fetchHealthColumn('wh-1', 'cooldown_until'));

        $result = $this->service->recordFailure($this->ids->get('wh-1'), ErrorClassification::Transient, $this->claimRunningEntry('evt-1'));

        static::assertSame(EndpointState::Degraded, $result);
        static::assertSame(1, $this->fetchCycle('wh-1'));
        $this->assertCooldownAbout('wh-1', self::COOLDOWN_TIER_1);
    }

    public function testAReleasedTrialsSuccessPromotesToHealthyAndResumesTheHeldBacklog(): void
    {
        $this->seedWebhook('wh-1', active: false, errorCount: 5);
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-held', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        $this->service->recordSuccess($this->ids->get('wh-1'));

        $this->assertState('wh-1', EndpointState::Healthy);
        static::assertSame(0, $this->fetchCtf('wh-1'));
        static::assertNull($this->fetchHealthColumn('wh-1', 'cooldown_until'));

        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-held');

        static::assertTrue($this->fetchActive('wh-1'));
        static::assertSame(0, $this->fetchErrorCount('wh-1'));
    }

    public function testTheTicksReleaseMarksTheTrialAndRecoveryClearsTheMark(): void
    {
        $this->seedWebhook('wh-1', active: true, errorCount: 5);
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-held', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertNull($this->fetchTrialDeliveryId('wh-1'));

        $this->service->tick();

        static::assertSame($this->fetchDeliveryId('evt-trial'), $this->fetchTrialDeliveryId('wh-1'));

        $this->service->recordSuccess($this->ids->get('wh-1'));

        $this->assertState('wh-1', EndpointState::Healthy);
        static::assertNull($this->fetchTrialDeliveryId('wh-1'));
    }

    public function testAMessageOnlyResultOnTheReleasedTrialReleasesTheNextHeldRowAtOnce(): void
    {
        $this->seedWebhook('wh-1', active: true, errorCount: 5);
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5, cycle: 1);
        $this->createDelivery('evt-oldest', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-next', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->assertDeliveryStatus('evt-oldest', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertDeliveryStatus('evt-next', WebhookEventLogDefinition::STATUS_PAUSED);

        $entry = $this->claimRunningEntry('evt-oldest');
        $result = $this->service->recordFailure($this->ids->get('wh-1'), ErrorClassification::NonTransientPayload, $entry);
        static::assertSame(EndpointState::Degraded, $result);
        static::assertTrue($this->outboxStore->markFailed($entry, null));
        $this->service->releaseNextTrialAfter($this->ids->get('wh-1'), $entry);

        $this->assertState('wh-1', EndpointState::Degraded);
        static::assertSame(1, $this->fetchCycle('wh-1'), 'a message-only result does not use up the trial');
        $this->assertDeliveryStatus('evt-next', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-next', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-next');
        static::assertSame($this->fetchDeliveryId('evt-next'), $this->fetchTrialDeliveryId('wh-1'));
    }

    public function testAMessageOnlyResultOnARowThatIsNotTheTrialReleasesNothing(): void
    {
        $this->seedWebhook('wh-1', active: true, errorCount: 5);
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5, cycle: 1);
        $this->createDelivery('evt-straggler', 'wh-1', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('evt-held', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $entry = $this->claimRunningEntry('evt-straggler');
        static::assertTrue($this->outboxStore->markFailed($entry, null));
        $this->service->releaseNextTrialAfter($this->ids->get('wh-1'), $entry);

        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertNull($this->fetchTrialDeliveryId('wh-1'));
        static::assertSame(1, $this->fetchCycle('wh-1'));
    }

    public function testTickCleansUpStrandedAndOrphanedHeldRows(): void
    {
        $this->seedWebhook('stranded');
        $this->seedHealth('stranded', EndpointState::Healthy);
        $this->createDelivery('evt-stranded', 'stranded', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->seedWebhook('orphaned');
        $this->createDelivery('evt-orphaned', 'orphaned', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->connection->delete('webhook', ['id' => $this->ids->getBytes('orphaned')]);

        $this->service->tick();

        $this->assertDeliveryStatus('evt-stranded', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-stranded', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-stranded');

        static::assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => $this->ids->getBytes('evt-orphaned')]
        ));
        $this->assertEventLogStatus('evt-orphaned', WebhookEventLogDefinition::STATUS_FAILED);
        static::assertSame(WebhookOutboxStore::CANCEL_REASON_ORPHANED, $this->connection->fetchOne(
            'SELECT failure_reason FROM webhook_event_log WHERE id = :id',
            ['id' => $this->ids->getBytes('evt-orphaned')]
        ));
    }

    public function testTickCancelsAHeldRowAgedPastTheGraceWindowAndReleasesTheNextOldest(): void
    {
        $this->seedWebhook('wh-1');
        $this->seedHealth('wh-1', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-old', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-fresh', 'wh-1', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->ageDeliveryRow('evt-old', '-25 hours');
        $this->ageDeliveryRow('evt-fresh', '-23 hours');

        $this->service->tick();

        $this->assertDeliveryDeleted('evt-old');
        $this->assertEventLogStatus('evt-old', WebhookEventLogDefinition::STATUS_FAILED);
        $this->assertFailureReason('evt-old', WebhookOutboxStore::CANCEL_REASON_HELD_EXPIRED);

        $this->assertDeliveryStatus('evt-fresh', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-fresh', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
    }

    public function testTickReleasesASuspendedWebhooksOldestHeldRowButNeverIdlePromotesIt(): void
    {
        $suspendedSince = self::storageTime('-1 day');
        $this->seedWebhook('wh-held', active: false, errorCount: 3);
        $this->seedHealth('wh-held', EndpointState::Suspended, cooldownUntil: self::storageTime('-1 hour'), cnf: 3, suspendedSince: $suspendedSince);
        $this->createDelivery('evt-oldest', 'wh-held', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-younger', 'wh-held', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->seedWebhook('wh-idle', active: false, errorCount: 3);
        $this->seedHealth('wh-idle', EndpointState::Suspended, cooldownUntil: self::storageTime('-1 hour'), cnf: 3, suspendedSince: $suspendedSince);

        $this->service->tick();

        $this->assertDeliveryStatus('evt-oldest', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-oldest', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-oldest');
        $this->assertDeliveryStatus('evt-younger', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertState('wh-held', EndpointState::Suspended);
        static::assertSame(0, $this->fetchCycle('wh-held'));

        $this->assertState('wh-idle', EndpointState::Suspended);
        static::assertNotNull($this->fetchHealthColumn('wh-idle', 'suspended_since'));
    }

    public function testTickRetiresASuspendedWebhookPastTheBoundAndDropsItsWholeBacklog(): void
    {
        $this->seedWebhook('wh-old', active: false, errorCount: 3);
        $this->seedHealth('wh-old', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-8 days'));
        $this->createDelivery('evt-held', 'wh-old', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-running', 'wh-old', WebhookEventLogDefinition::STATUS_RUNNING, previousAttempts: 1, lastAttemptAt: self::storageTime('now'));

        $this->seedWebhook('wh-young', active: false, errorCount: 3);
        $this->seedHealth('wh-young', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-6 days'));

        $events = $this->captureDisabledEvents();

        $this->service->tick();

        $this->assertState('wh-old', EndpointState::Disabled);
        static::assertSame(DisabledOrigin::Escalation->value, $this->fetchHealthColumn('wh-old', 'disabled_origin'));
        static::assertNotNull($this->fetchHealthColumn('wh-old', 'disabled_since'));
        static::assertNull($this->fetchHealthColumn('wh-old', 'cooldown_until'), 'retirement must clear the cooldown');
        static::assertFalse($this->fetchActive('wh-old'));

        foreach (['evt-held', 'evt-running'] as $eventKey) {
            $this->assertDeliveryDeleted($eventKey);
            $this->assertEventLogStatus($eventKey, WebhookEventLogDefinition::STATUS_FAILED);
            $this->assertFailureReason($eventKey, WebhookOutboxStore::DROP_REASON_DISABLED);
        }

        $disabled = $events();
        static::assertCount(1, $disabled, 'retirement must dispatch exactly one WebhookDisabledEvent');
        static::assertSame($this->ids->get('wh-old'), $disabled[0]->webhookId);
        static::assertSame(EndpointState::Suspended, $disabled[0]->fromState);
        static::assertSame(DisabledOrigin::Escalation, $disabled[0]->origin);

        $this->assertState('wh-young', EndpointState::Suspended);
        static::assertNull($this->fetchHealthColumn('wh-young', 'disabled_since'));
    }

    public function testTickRetiresAWebhookPastTheBoundBeforeItsDueTrialIsReleased(): void
    {
        $this->seedWebhook('wh-old', active: false, errorCount: 3);
        $this->seedHealth('wh-old', EndpointState::Suspended, cooldownUntil: self::storageTime('-1 hour'), cnf: 3, suspendedSince: self::storageTime('-8 days'));
        $this->createDelivery('evt-held', 'wh-old', WebhookEventLogDefinition::STATUS_PAUSED);

        $store = new class($this->connection, new MockClock()) extends WebhookOutboxStore {
            /**
             * @var list<string>
             */
            public array $released = [];

            public function releaseOneTrial(string $webhookId): ?int
            {
                $this->released[] = $webhookId;

                return parent::releaseOneTrial($webhookId);
            }
        };

        $this->serviceWith($store)->tick();

        $this->assertState('wh-old', EndpointState::Disabled);
        static::assertNotContains($this->ids->get('wh-old'), $store->released, 'a webhook past the bound gets no trial released');
        $this->assertDeliveryDeleted('evt-held');
        $this->assertFailureReason('evt-held', WebhookOutboxStore::DROP_REASON_DISABLED);
    }

    public function testTickRetiresASuspendedWebhookAlsoDroppingADeliveryRowWhoseEventIsFinished(): void
    {
        $this->seedWebhook('wh-old', active: false, errorCount: 3);
        $this->seedHealth('wh-old', EndpointState::Suspended, cooldownUntil: self::storageTime('-1 hour'), cnf: 3, suspendedSince: self::storageTime('-8 days'));
        $this->createDelivery('evt-done', 'wh-old', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->connection->executeStatement(
            'UPDATE webhook_event_log SET delivery_status = :status WHERE id = :id',
            ['status' => WebhookEventLogDefinition::STATUS_SUCCESS, 'id' => $this->ids->getBytes('evt-done')]
        );

        $this->service->tick();

        $this->assertState('wh-old', EndpointState::Disabled);
        $this->assertDeliveryDeleted('evt-done');
        $this->assertEventLogStatus('evt-done', WebhookEventLogDefinition::STATUS_SUCCESS);
    }

    public function testRetirementSweepSkipsWebhooksOfDeactivatedApps(): void
    {
        $appId = $this->createApp('SwagSkipApp', active: false);
        $this->seedWebhook('wh-1', active: false, errorCount: 3, appId: $appId);
        $this->seedHealth('wh-1', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-8 days'));

        $this->service->tick();

        $this->assertState('wh-1', EndpointState::Suspended);
        static::assertNull($this->fetchHealthColumn('wh-1', 'disabled_since'));
    }

    public function testTickShiftsAPausedSuspensionClockSoDeactivatedTimeNeverRetires(): void
    {
        $appId = $this->createApp('SwagShiftApp', active: true);
        $this->seedWebhook('wh-1', active: false, errorCount: 3, appId: $appId);
        $this->seedHealth('wh-1', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-9 days'));

        $this->connection->executeStatement('UPDATE app SET active = 0 WHERE id = :id', ['id' => Uuid::fromHexToBytes($appId)]);
        $this->service->pauseSuspensionClockForApp($appId);

        $this->connection->executeStatement(
            'UPDATE webhook_health SET updated_at = :cursor WHERE webhook_id = :id',
            [
                'cursor' => (new \DateTimeImmutable('-4 days'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'id' => $this->ids->getBytes('wh-1'),
            ]
        );

        $suspendedSinceBefore = $this->fetchHealthColumn('wh-1', 'suspended_since');
        static::assertIsString($suspendedSinceBefore);
        $cursorBefore = $this->fetchHealthColumn('wh-1', 'updated_at');
        static::assertIsString($cursorBefore);

        $this->service->tick();

        $this->assertState('wh-1', EndpointState::Suspended);
        $shifted = $this->fetchHealthColumn('wh-1', 'suspended_since');
        static::assertIsString($shifted);

        $pausedSeconds = (new \DateTimeImmutable())->getTimestamp() - (new \DateTimeImmutable($cursorBefore))->getTimestamp();
        static::assertEqualsWithDelta(
            (new \DateTimeImmutable($suspendedSinceBefore))->getTimestamp() + $pausedSeconds,
            (new \DateTimeImmutable($shifted))->getTimestamp(),
            90,
            'suspended_since must move forward by exactly the paused interval (now - cursor)',
        );
        $cursorAfter = $this->fetchHealthColumn('wh-1', 'updated_at');
        static::assertIsString($cursorAfter);
        static::assertEqualsWithDelta(
            (new \DateTimeImmutable())->getTimestamp(),
            (new \DateTimeImmutable($cursorAfter))->getTimestamp(),
            5,
            'the shift advances the cursor to now',
        );

        $this->connection->executeStatement('UPDATE app SET active = 1 WHERE id = :id', ['id' => Uuid::fromHexToBytes($appId)]);
        $this->service->tick();

        $this->assertState('wh-1', EndpointState::Suspended);
        static::assertNull($this->fetchHealthColumn('wh-1', 'disabled_since'));
    }

    public function testTickCancelsClaimableRowsBeyondTheOldestOnASuspendedWebhook(): void
    {
        $this->seedWebhook('wh-1', active: false, errorCount: 3);
        $this->seedHealth('wh-1', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-1 day'));
        $this->createDelivery('evt-oldest', 'wh-1', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('evt-surplus', 'wh-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        $this->service->tick();

        $this->assertDeliveryStatus('evt-oldest', WebhookEventLogDefinition::STATUS_QUEUED);

        $this->assertDeliveryDeleted('evt-surplus');
        $this->assertEventLogStatus('evt-surplus', WebhookEventLogDefinition::STATUS_FAILED);
        $this->assertFailureReason('evt-surplus', WebhookOutboxStore::CANCEL_REASON_SUSPENDED);
    }

    public function testTickKeepsTheOldestUnfinishedRowAsTheTrialOnASuspendedWebhook(): void
    {
        $this->seedWebhook('wh-1', active: false, errorCount: 3);
        $this->seedHealth('wh-1', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-1 day'));
        $this->createDelivery('evt-done', 'wh-1', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->connection->executeStatement(
            'UPDATE webhook_event_log SET delivery_status = :status WHERE id = :id',
            ['status' => WebhookEventLogDefinition::STATUS_SUCCESS, 'id' => $this->ids->getBytes('evt-done')]
        );
        $this->createDelivery('evt-real', 'wh-1', WebhookEventLogDefinition::STATUS_QUEUED);

        $this->service->tick();

        $this->assertDeliveryStatus('evt-real', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->assertEventLogStatus('evt-real', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->assertEventLogStatus('evt-done', WebhookEventLogDefinition::STATUS_SUCCESS);
    }

    public function testTickCancelsAllClaimableRowsWhenARunningRowExistsOnASuspendedWebhook(): void
    {
        $this->seedWebhook('wh-1', active: false, errorCount: 3);
        $this->seedHealth('wh-1', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-1 day'));
        $this->createDelivery('evt-running', 'wh-1', WebhookEventLogDefinition::STATUS_RUNNING, previousAttempts: 1, lastAttemptAt: self::storageTime('now'));
        $this->createDelivery('evt-claimable', 'wh-1', WebhookEventLogDefinition::STATUS_QUEUED);

        $this->service->tick();

        $this->assertDeliveryStatus('evt-running', WebhookEventLogDefinition::STATUS_RUNNING);

        $this->assertDeliveryDeleted('evt-claimable');
        $this->assertEventLogStatus('evt-claimable', WebhookEventLogDefinition::STATUS_FAILED);
        $this->assertFailureReason('evt-claimable', WebhookOutboxStore::CANCEL_REASON_SUSPENDED);
    }

    public function testTickDropsAPausedRowStrandedOnADisabledWebhook(): void
    {
        $this->seedWebhook('wh-killed', active: false, errorCount: 3);
        $this->seedHealth('wh-killed', EndpointState::Disabled);
        $this->createDelivery('evt-late', 'wh-killed', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();

        $this->assertDeliveryDeleted('evt-late');
        $this->assertEventLogStatus('evt-late', WebhookEventLogDefinition::STATUS_FAILED);
        $this->assertFailureReason('evt-late', WebhookOutboxStore::DROP_REASON_DISABLED);
    }

    public function testOutcomeDisabledWebhookWhoseDropFailedHasItsDeliverableBacklogCancelledByTheTick(): void
    {
        $this->seedWebhook('wh');
        $this->seedHealth('wh', EndpointState::Healthy);
        $this->createDelivery('evt-queued', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('evt-pending', 'wh', WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        $service = $this->serviceWith($this->dropFailsOnce());

        try {
            $service->disableByOperator($this->ids->get('wh'));
        } catch (\RuntimeException) {
        }
        $this->assertState('wh', EndpointState::Disabled);

        $service->tick();

        static::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM webhook_delivery WHERE webhook_id = :id',
                ['id' => $this->ids->getBytes('wh')]
            ),
            'DISABLED cancels everything undelivered (queued, held, in flight); after the next tick no deliverable row may remain',
        );
    }

    public function testTickShiftsAFreshlySuspendedRowsClock(): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2026-06-15 12:00:00.000'));
        $service = new WebhookHealthService(
            $this->connection,
            new WebhookOutboxStore($this->connection, $clock),
            new HealthConfig([300, 600, 1200, 2400, 3600, 14400], 5, 3, 7),
            $clock,
            new EventDispatcher(),
            new NullLogger(),
        );

        $appId = $this->createApp('SwagFreshSuspendApp', active: false);
        $this->seedWebhook('wh-fresh', appId: $appId);
        $this->createDelivery('evt-trial', 'wh-fresh', WebhookEventLogDefinition::STATUS_QUEUED);

        $service->recordFailure($this->ids->get('wh-fresh'), ErrorClassification::NonTransientEndpoint, $this->claimRunningEntry('evt-trial'));
        $this->assertState('wh-fresh', EndpointState::Suspended);
        $suspendedSinceAtEntry = $this->fetchHealthColumn('wh-fresh', 'suspended_since');
        static::assertIsString($suspendedSinceAtEntry);

        $clock->modify('+4 days');
        $service->tick();

        static::assertSame(
            (new \DateTimeImmutable($suspendedSinceAtEntry))->modify('+4 days')->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            $this->fetchHealthColumn('wh-fresh', 'suspended_since'),
            'a freshly-suspended row must carry a shift cursor, so its clock pauses while the app is off',
        );
    }

    public function testOneSuspensionNoticePerIncidentEvenAfterTheTickMovedTheClock(): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2026-06-15 12:00:00.000'));
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new WebhookHealthNotificationSubscriber($this->connection, $clock));
        $service = new WebhookHealthService(
            $this->connection,
            new WebhookOutboxStore($this->connection, $clock),
            new HealthConfig([300, 600, 1200, 2400, 3600, 14400], 5, 3, 7),
            $clock,
            $dispatcher,
            new NullLogger(),
        );

        $appId = $this->createApp('SwagOneNoticeApp', active: true);
        $this->seedWebhook('wh-one-notice', appId: $appId);

        $this->createDelivery('evt-1', 'wh-one-notice', WebhookEventLogDefinition::STATUS_QUEUED);
        $service->recordFailure($this->ids->get('wh-one-notice'), ErrorClassification::NonTransientEndpoint, $this->claimRunningEntry('evt-1'));
        $this->assertState('wh-one-notice', EndpointState::Suspended);
        $start = $this->fetchHealthColumn('wh-one-notice', 'suspended_since');
        static::assertIsString($start);

        $this->connection->executeStatement('UPDATE app SET active = 0 WHERE id = :id', ['id' => Uuid::fromHexToBytes($appId)]);
        $service->pauseSuspensionClockForApp($appId);
        $clock->modify('+4 days');
        $service->tick();
        static::assertNotSame($start, $this->fetchHealthColumn('wh-one-notice', 'suspended_since'), 'precondition: the tick moved the clock');

        $service->recordSuccess($this->ids->get('wh-one-notice'));
        $this->assertState('wh-one-notice', EndpointState::Degraded);

        $this->createDelivery('evt-2', 'wh-one-notice', WebhookEventLogDefinition::STATUS_QUEUED);
        $service->recordFailure($this->ids->get('wh-one-notice'), ErrorClassification::NonTransientEndpoint, $this->claimRunningEntry('evt-2'));
        $this->assertState('wh-one-notice', EndpointState::Suspended);

        static::assertSame(['warning' => [$this->episodeId('suspended', $start)]], $this->noticesOf('wh-one-notice'), 'a re-suspension in the same incident notifies no one');

        $service->recordSuccess($this->ids->get('wh-one-notice'));
        $service->recordSuccess($this->ids->get('wh-one-notice'));
        $this->assertState('wh-one-notice', EndpointState::Healthy);

        static::assertSame(
            ['positive' => [$this->episodeId('recovered', $start)], 'warning' => [$this->episodeId('suspended', $start)]],
            $this->noticesOf('wh-one-notice'),
            'the recovery notice pairs with the suspension notice of its incident',
        );

        $clock->modify('+1 minute');
        $this->createDelivery('evt-3', 'wh-one-notice', WebhookEventLogDefinition::STATUS_QUEUED);
        $service->recordFailure($this->ids->get('wh-one-notice'), ErrorClassification::NonTransientEndpoint, $this->claimRunningEntry('evt-3'));
        $this->assertState('wh-one-notice', EndpointState::Suspended);

        static::assertCount(2, $this->noticesOf('wh-one-notice')['warning'], 'a new incident after a full recovery notifies again');
    }

    public function testReactivationCatchUpShiftsThePausedSuspensionClock(): void
    {
        $appId = $this->createApp('SwagResumeApp', active: true);
        $this->seedWebhook('wh-1', active: false, errorCount: 3, appId: $appId);
        $this->seedHealth('wh-1', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-9 days'));

        $this->connection->executeStatement('UPDATE app SET active = 0 WHERE id = :id', ['id' => Uuid::fromHexToBytes($appId)]);
        $this->service->pauseSuspensionClockForApp($appId);

        $this->connection->executeStatement(
            'UPDATE webhook_health SET updated_at = :cursor WHERE webhook_id = :id',
            [
                'cursor' => (new \DateTimeImmutable('-4 days'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'id' => $this->ids->getBytes('wh-1'),
            ]
        );
        $this->connection->executeStatement('UPDATE app SET active = 1 WHERE id = :id', ['id' => Uuid::fromHexToBytes($appId)]);

        $this->service->resumeSuspensionClockForApp($appId);

        $this->assertState('wh-1', EndpointState::Suspended);
        $shifted = $this->fetchHealthColumn('wh-1', 'suspended_since');
        static::assertIsString($shifted);
        static::assertEqualsWithDelta(
            (new \DateTimeImmutable('-5 days'))->getTimestamp(),
            (new \DateTimeImmutable($shifted))->getTimestamp(),
            90,
            'reactivation must shift suspended_since forward by the deactivated interval',
        );

        $cursor = $this->fetchHealthColumn('wh-1', 'updated_at');
        static::assertIsString($cursor);
        static::assertEqualsWithDelta((new \DateTimeImmutable())->getTimestamp(), (new \DateTimeImmutable($cursor))->getTimestamp(), 5);
    }

    public function testAppLifecycleEventsPauseAndResumeTheSuspensionClock(): void
    {
        $appId = $this->createApp('SwagLifecycleApp', active: true);
        $this->seedWebhook('wh-1', active: false, errorCount: 3, appId: $appId);
        $this->seedHealth('wh-1', EndpointState::Suspended, suspendedSince: self::storageTime('-9 days'));

        $app = (new AppEntity())->assign(['id' => $appId, 'name' => 'SwagLifecycleApp', 'version' => '1.0.0', 'active' => true]);
        $context = Context::createDefaultContext();
        $cursor = new \DateTimeImmutable('-4 days');

        $suspendedSinceBefore = $this->fetchHealthColumn('wh-1', 'suspended_since');
        static::assertIsString($suspendedSinceBefore);

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($app, $appId, $context, $cursor): void {
            $this->eventDispatcher->dispatch(new AppDeactivatedEvent($app, $context));

            $pausedAt = $this->fetchHealthColumn('wh-1', 'updated_at');
            static::assertIsString($pausedAt);
            static::assertEqualsWithDelta(
                (new \DateTimeImmutable())->getTimestamp(),
                (new \DateTimeImmutable($pausedAt))->getTimestamp(),
                5,
            );

            $this->connection->executeStatement(
                'UPDATE app SET active = 0 WHERE id = :id',
                ['id' => Uuid::fromHexToBytes($appId)],
            );
            $this->connection->executeStatement(
                'UPDATE webhook_health SET updated_at = :cursor WHERE webhook_id = :id',
                [
                    'cursor' => $cursor->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                    'id' => $this->ids->getBytes('wh-1'),
                ],
            );

            $this->connection->executeStatement(
                'UPDATE app SET active = 1 WHERE id = :id',
                ['id' => Uuid::fromHexToBytes($appId)],
            );
            $app->setActive(true);
            $this->eventDispatcher->dispatch(new AppActivatedEvent($app, $context));
        });

        $shifted = $this->fetchHealthColumn('wh-1', 'suspended_since');
        static::assertIsString($shifted);
        $pausedSeconds = (new \DateTimeImmutable())->getTimestamp() - $cursor->getTimestamp();
        static::assertEqualsWithDelta(
            (new \DateTimeImmutable($suspendedSinceBefore))->getTimestamp() + $pausedSeconds,
            (new \DateTimeImmutable($shifted))->getTimestamp(),
            5,
        );
        $this->assertState('wh-1', EndpointState::Suspended);
    }

    public function testFollowingTheActiveColumnSwitchesOnWhatWasSwitchedOnWithoutATick(): void
    {
        $this->seedWebhook('wh-disabled', active: true);
        $this->seedHealth('wh-disabled', EndpointState::Disabled, disabledSince: self::storageTime('-2 days'), disabledOrigin: DisabledOrigin::Escalation);
        $this->seedWebhook('wh-suspended', active: true);
        $this->seedHealth('wh-suspended', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, suspendedSince: self::storageTime('-2 days'));
        $this->createDelivery('evt-held', 'wh-suspended', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->followActiveColumn();

        foreach (['wh-disabled', 'wh-suspended'] as $key) {
            $this->assertState($key, EndpointState::Healthy);
            static::assertTrue($this->fetchActive($key));
            static::assertNull($this->fetchHealthColumn($key, 'disabled_origin'));
            static::assertNull($this->fetchHealthColumn($key, 'suspended_since'));
        }
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-held');
        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh-disabled')), 'a webhook that was switched on must receive deliveries');
    }

    public function testFollowingTheActiveColumnSwitchesOffWhatWasSwitchedOffWithoutATick(): void
    {
        $this->seedWebhook('wh-healthy', active: false);
        $this->seedHealth('wh-healthy', EndpointState::Healthy);
        $this->createDelivery('evt-queued', 'wh-healthy', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('evt-straggler', 'wh-healthy', WebhookEventLogDefinition::STATUS_QUEUED);
        $straggler = $this->claimRunningEntry('evt-straggler');
        $this->seedWebhook('wh-degraded', active: false, errorCount: 5);
        $this->seedHealth('wh-degraded', EndpointState::Degraded, cooldownUntil: self::storageTime('+1 hour'), ctf: 5);
        $this->createDelivery('evt-held', 'wh-degraded', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->followActiveColumn();

        foreach (['wh-healthy', 'wh-degraded'] as $key) {
            $this->assertState($key, EndpointState::Disabled);
            static::assertSame(DisabledOrigin::Escalation->value, $this->fetchHealthColumn($key, 'disabled_origin'), 'who switched it off is unknown, so an app may switch it back on');
            static::assertNotNull($this->fetchHealthColumn($key, 'disabled_since'));
            static::assertFalse($this->fetchActive($key));
        }
        foreach (['evt-queued', 'evt-held'] as $eventKey) {
            $this->assertDeliveryDeleted($eventKey);
            $this->assertEventLogStatus($eventKey, WebhookEventLogDefinition::STATUS_FAILED);
            $this->assertFailureReason($eventKey, WebhookOutboxStore::DROP_REASON_DISABLED);
        }

        $this->service->recordFailure($this->ids->get('wh-healthy'), ErrorClassification::Transient, $straggler);

        static::assertFalse($this->fetchActive('wh-healthy'), 'a webhook that was switched off must stay off after a late result');
    }

    public function testFollowingTheActiveColumnLeavesRowsThatAgreeWithItAlone(): void
    {
        $disabledSince = self::storageTime('-3 days');
        $suspendedSince = self::storageTime('-2 days');
        $this->seedWebhook('wh-operator', active: false);
        $this->seedHealth('wh-operator', EndpointState::Disabled, disabledSince: $disabledSince, disabledOrigin: DisabledOrigin::Operator);
        $this->seedWebhook('wh-suspended', active: false, errorCount: 3);
        $this->seedHealth('wh-suspended', EndpointState::Suspended, cooldownUntil: self::storageTime('+1 hour'), cnf: 3, cycle: 2, suspendedSince: $suspendedSince);
        $this->seedWebhook('wh-degraded', active: true, errorCount: 5);
        $this->seedHealth('wh-degraded', EndpointState::Degraded, cooldownUntil: self::storageTime('+1 hour'), ctf: 5, cycle: 1);
        $this->seedWebhook('wh-rowless', active: false);

        $this->service->followActiveColumn();

        $this->assertState('wh-operator', EndpointState::Disabled);
        static::assertSame(DisabledOrigin::Operator->value, $this->fetchHealthColumn('wh-operator', 'disabled_origin'));
        static::assertSame($disabledSince, $this->fetchHealthColumn('wh-operator', 'disabled_since'));
        $this->assertState('wh-suspended', EndpointState::Suspended);
        static::assertSame($suspendedSince, $this->fetchHealthColumn('wh-suspended', 'suspended_since'));
        static::assertSame(2, $this->fetchCycle('wh-suspended'));
        $this->assertState('wh-degraded', EndpointState::Degraded);
        static::assertSame(1, $this->fetchCycle('wh-degraded'));
        static::assertNull($this->fetchHealthColumn('wh-rowless', 'endpoint_state'), 'a webhook without a row gets none from the heal');
    }

    public function testFollowingTheActiveColumnKeepsAnOperatorDisableThatLandsWhileTheListIsWorkedOff(): void
    {
        foreach (['wh-a', 'wh-b'] as $key) {
            $this->seedWebhook($key, active: true);
            $this->seedHealth($key, EndpointState::Suspended, cnf: 3, cooldownUntil: self::storageTime('+1 hour'), suspendedSince: self::storageTime('-1 day'));
        }

        $disabledDuring = null;
        $store = $this->storeWithHook('resumeHeldRows', function (string $webhookId) use (&$disabledDuring): void {
            $disabledDuring = $webhookId === $this->ids->get('wh-a') ? 'wh-b' : 'wh-a';
            $this->service->disableByOperator($this->ids->get($disabledDuring));
        });

        $this->serviceWith($store)->followActiveColumn();

        static::assertIsString($disabledDuring, 'the operator disabled the other webhook while the first one was handled');
        $this->assertState($disabledDuring, EndpointState::Disabled);
        static::assertSame(DisabledOrigin::Operator->value, $this->fetchHealthColumn($disabledDuring, 'disabled_origin'));
        static::assertFalse($this->fetchActive($disabledDuring));
    }

    public function testFollowingTheActiveColumnKeepsASwitchOnThatLandsWhileTheListIsWorkedOff(): void
    {
        foreach (['wh-a', 'wh-b'] as $key) {
            $this->seedWebhook($key, active: false);
            $this->seedHealth($key, EndpointState::Healthy);
        }

        $switchedOnDuring = null;
        $store = $this->storeWithHook('cancelUndeliveredRows', function (string $webhookId) use (&$switchedOnDuring): void {
            $switchedOnDuring = $webhookId === $this->ids->get('wh-a') ? 'wh-b' : 'wh-a';
            $id = $this->ids->get($switchedOnDuring);
            Feature::withFeatureEnabled('WEBHOOKS_REWORK', static function () use ($id): void {
                static::getContainer()->get('webhook.repository')->update([['id' => $id, 'active' => true]], Context::createDefaultContext());
            });
        });

        $this->serviceWith($store)->followActiveColumn();

        static::assertIsString($switchedOnDuring, 'the other webhook was switched on while the first one was handled');
        $this->assertState($switchedOnDuring, EndpointState::Healthy);
        static::assertTrue($this->fetchActive($switchedOnDuring));
    }

    /**
     * @param 'resumeHeldRows'|'cancelUndeliveredRows' $method
     * @param \Closure(string): void $hook runs once, before the first call of $method
     */
    private function storeWithHook(string $method, \Closure $hook): WebhookOutboxStore
    {
        return new class($this->connection, new MockClock(), $method, $hook) extends WebhookOutboxStore {
            private bool $fired = false;

            public function __construct(Connection $connection, ClockInterface $clock, private readonly string $method, private readonly \Closure $hook)
            {
                parent::__construct($connection, $clock);
            }

            public function resumeHeldRows(string $webhookId): void
            {
                $this->fireOnce('resumeHeldRows', $webhookId);
                parent::resumeHeldRows($webhookId);
            }

            public function cancelUndeliveredRows(string $webhookId): void
            {
                $this->fireOnce('cancelUndeliveredRows', $webhookId);
                parent::cancelUndeliveredRows($webhookId);
            }

            private function fireOnce(string $method, string $webhookId): void
            {
                if ($this->fired || $this->method !== $method) {
                    return;
                }

                $this->fired = true;
                ($this->hook)($webhookId);
            }
        };
    }

    private function dropFailsOnce(): WebhookOutboxStore
    {
        $failure = new \RuntimeException('backlog drop failed');

        return new class($this->connection, new MockClock(), $failure) extends WebhookOutboxStore {
            private bool $failed = false;

            public function __construct(Connection $connection, ClockInterface $clock, private readonly \RuntimeException $failure)
            {
                parent::__construct($connection, $clock);
            }

            public function cancelUndeliveredRows(string $webhookId): void
            {
                if (!$this->failed) {
                    $this->failed = true;

                    throw $this->failure;
                }

                parent::cancelUndeliveredRows($webhookId);
            }
        };
    }

    private function serviceWith(WebhookOutboxStore $store): WebhookHealthService
    {
        return new WebhookHealthService(
            $this->connection,
            $store,
            new HealthConfig([300, 600, 1200, 2400, 3600, 14400], 5, 3, 7),
            new MockClock(),
            new EventDispatcher(),
            new NullLogger(),
        );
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

    /**
     * @return \Closure(): list<WebhookDisabledEvent>
     */
    private function captureDisabledEvents(): \Closure
    {
        /** @var \ArrayObject<int, WebhookDisabledEvent> $captured */
        $captured = new \ArrayObject();
        $listener = static function (WebhookDisabledEvent $event) use ($captured): void {
            $captured->append($event);
        };
        $hooks = EventHookDispatcher::fromContainer(static::getContainer());
        $hooks->on(WebhookDisabledEvent::class, $listener);

        return static function () use ($captured, $listener, $hooks): array {
            $hooks->off(WebhookDisabledEvent::class, $listener);

            return array_values($captured->getArrayCopy());
        };
    }

    /**
     * @return array<string, list<string>> notification ids by status
     */
    private function noticesOf(string $webhookKey): array
    {
        $notices = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT status, LOWER(HEX(id)) AS id FROM notification WHERE message LIKE :name ORDER BY status, id',
            ['name' => '%"' . $webhookKey . '"%']
        ) as $row) {
            $notices[(string) $row['status']][] = (string) $row['id'];
        }

        return $notices;
    }

    private function episodeId(string $kind, string $suspensionStart): string
    {
        return Hasher::hash(\sprintf('webhook-health-%s-%s-%s', $kind, $this->ids->get('wh-one-notice'), $suspensionStart), 'md5');
    }

    private function createApp(string $name, bool $active): string
    {
        $appId = Uuid::randomHex();
        static::getContainer()->get('app.repository')->create([[
            'id' => $appId,
            'name' => $name,
            'path' => 'custom/apps/' . $name,
            'active' => $active,
            'version' => '1.0.0',
            'label' => $name,
            'integration' => ['label' => $name, 'accessKey' => Uuid::randomHex(), 'secretAccessKey' => Uuid::randomHex()],
            'aclRole' => ['name' => $name],
        ]], Context::createDefaultContext());

        return $appId;
    }

    private function newTick(): WebhookHealthTick
    {
        return new WebhookHealthTick(
            static::getContainer()->get(AbstractKeyValueStorage::class),
            new MockClock(),
            new NullLogger(),
            $this->service,
        );
    }

    private function ageDeliveryRow(string $eventKey, string $modifier): void
    {
        $this->connection->executeStatement(
            'UPDATE webhook_delivery SET created_at = :createdAt WHERE webhook_event_log_id = :id',
            [
                'createdAt' => (new \DateTimeImmutable($modifier))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'id' => $this->ids->getBytes($eventKey),
            ]
        );
    }

    private function assertNextRetryAtIsNow(string $eventKey): void
    {
        $nextRetryAt = $this->connection->fetchOne(
            'SELECT next_retry_at FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => $this->ids->getBytes($eventKey)]
        );
        static::assertIsString($nextRetryAt, 'a released row is due now, so next_retry_at is set');
        static::assertEqualsWithDelta(
            (new \DateTimeImmutable())->getTimestamp(),
            (new \DateTimeImmutable($nextRetryAt))->getTimestamp(),
            5,
        );
    }

    private function assertCooldownAbout(string $webhookKey, int $secondsFromNow): void
    {
        $cooldownUntil = $this->fetchHealthColumn($webhookKey, 'cooldown_until');
        static::assertIsString($cooldownUntil, 'cooldown_until must be set');
        static::assertEqualsWithDelta(
            (new \DateTimeImmutable())->getTimestamp() + $secondsFromNow,
            (new \DateTimeImmutable($cooldownUntil))->getTimestamp(),
            30,
            \sprintf('cooldown_until must be about %d seconds from now', $secondsFromNow),
        );
    }
}
