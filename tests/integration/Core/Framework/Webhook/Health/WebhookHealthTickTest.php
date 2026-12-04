<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Message\WebhookEventMessage;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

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
        $this->seedWebhook('wh-1', active: false, errorCount: 7);
        $this->seedHealth(
            'wh-1',
            EndpointState::Degraded,
            cooldownUntil: self::storageTime('-1 hour'),
            ctf: 7,
            cycle: 3,
        );

        $this->service->tick();

        $this->assertState('wh-1', EndpointState::Healthy);
        static::assertSame(7, $this->fetchCtf('wh-1'));
        static::assertSame(0, $this->fetchCycle('wh-1'));
        static::assertNull($this->fetchHealthColumn('wh-1', 'cooldown_until'));
        static::assertTrue($this->fetchActive('wh-1'));
        static::assertSame(0, $this->fetchErrorCount('wh-1'));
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
