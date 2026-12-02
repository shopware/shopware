<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Health\WebhookDispatchDecision;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class SuspendedRecoveryTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const COOLDOWN_TIER_0 = 300;

    private const COOLDOWN_TIER_1 = 600;

    private const TOP_TIER_INDEX = 5;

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

    public function testTickReleasesTheOldestHeldRowWhileTheGateKeepsShedding(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-2 days'), cooldownUntil: self::storageTime('-1 minute'));
        $this->createDelivery('evt-oldest', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-younger', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);

        static::assertSame(WebhookDispatchDecision::Skip, $this->service->gateFor($this->ids->get('wh')));
        static::assertSame(0, $this->fetchCycle('wh'));
        static::assertLessThan(0, $this->cooldownDeltaSeconds('wh'));

        $this->service->tick();

        $this->assertDeliveryStatus('evt-oldest', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-oldest', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertDeliveryStatus('evt-younger', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertState('wh', EndpointState::Suspended);
        static::assertSame(0, $this->fetchCycle('wh'));

        static::assertSame(WebhookDispatchDecision::Skip, $this->service->gateFor($this->ids->get('wh')));
    }

    public function testGateAdmitsExactlyOneNaturalTrialPerBurst(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-2 days'), cooldownUntil: self::storageTime('-1 minute'));

        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh')));

        static::assertSame(1, $this->fetchCycle('wh'));
        $this->assertCooldownAbout('wh', self::COOLDOWN_TIER_1);

        static::assertSame(WebhookDispatchDecision::Skip, $this->service->gateFor($this->ids->get('wh')));
        static::assertSame(WebhookDispatchDecision::Skip, $this->service->gateFor($this->ids->get('wh')));
        static::assertSame(1, $this->fetchCycle('wh'));
        $this->assertState('wh', EndpointState::Suspended);
    }

    public function testANaturalTrialIsChargedOnlyAtAdmission(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-2 days'), cooldownUntil: self::storageTime('-1 minute'));

        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh')));
        static::assertSame(1, $this->fetchCycle('wh'), 'admission charges tier 1');

        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $entry = $this->claimRunningEntry('evt-trial');
        $this->nudgeCooldown('wh', '-1 minute');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $entry);

        static::assertSame(EndpointState::Suspended, $result);
        static::assertSame(1, $this->fetchCycle('wh'), 'a natural trial is charged only at admission; its result must not climb another tier');
    }

    public function testAMessageOnlyResultOnANaturalTrialStillSpendsItsWait(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-2 days'), cooldownUntil: self::storageTime('-1 minute'));

        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh')));
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $entry = $this->claimRunningEntry('evt-trial');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientPayload, $entry);
        static::assertSame(EndpointState::Suspended, $result);
        static::assertTrue($this->outboxStore->markFailed($entry, null));
        $this->service->releaseNextTrialAfter($this->ids->get('wh'), $entry);

        static::assertSame(
            WebhookDispatchDecision::Skip,
            $this->service->gateFor($this->ids->get('wh')),
            'a trial admitted from new traffic is not marked, so the next event waits for the wait to end',
        );
        static::assertSame(1, $this->fetchCycle('wh'));

        $this->nudgeCooldown('wh', '-1 minute');
        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh')));
    }

    public function testAMessageOnlyResultOnTheReleasedTrialOfASuspendedWebhookReleasesTheNextHeldRow(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, cycle: 1, suspendedSince: self::storageTime('-2 days'), cooldownUntil: self::storageTime('-1 minute'));
        $this->createDelivery('evt-oldest', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-next', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $this->assertDeliveryStatus('evt-oldest', WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        $entry = $this->claimRunningEntry('evt-oldest');
        static::assertSame(EndpointState::Suspended, $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientPayload, $entry));
        static::assertTrue($this->outboxStore->markFailed($entry, null));
        $this->service->releaseNextTrialAfter($this->ids->get('wh'), $entry);

        $this->assertDeliveryStatus('evt-next', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        static::assertSame($this->fetchDeliveryId('evt-next'), $this->fetchTrialDeliveryId('wh'), 'the next row is now the remembered trial');
        static::assertSame(1, $this->fetchCycle('wh'), 'a message-only result does not move the schedule');
    }

    public function testGateHoldsNewEventsOnceTheTrialMovedTheWebhookToDegraded(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-2 days'), cooldownUntil: self::storageTime('-1 minute'));

        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh')));

        $this->service->recordSuccess($this->ids->get('wh'));
        $this->assertState('wh', EndpointState::Degraded);
        static::assertNotNull($this->fetchHealthColumn('wh', 'suspended_since'));

        static::assertSame(WebhookDispatchDecision::Hold, $this->service->gateFor($this->ids->get('wh')));
        static::assertSame(WebhookDispatchDecision::Hold, $this->service->gateFor($this->ids->get('wh')));
        static::assertSame(0, $this->fetchCycle('wh'));
        $this->assertCooldownAbout('wh', self::COOLDOWN_TIER_0);
    }

    public function testGateNeverAdmitsATrialWhileDegraded(): void
    {
        $this->seedWebhook('wh', active: true);
        $this->seedHealth('wh', EndpointState::Degraded, suspendedSince: self::storageTime('-1 day'), cooldownUntil: self::storageTime('-1 minute'));

        static::assertSame(WebhookDispatchDecision::Hold, $this->service->gateFor($this->ids->get('wh')));

        static::assertSame(0, $this->fetchCycle('wh'));
        static::assertLessThan(0, $this->cooldownDeltaSeconds('wh'));
    }

    public function testTrialSuccessClimbsToDegradedThenHealthyResumingHeldRows(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 5);
        $this->seedHealth('wh', EndpointState::Suspended, ctf: 5, cycle: self::TOP_TIER_INDEX, suspendedSince: self::storageTime('-3 days'), cooldownUntil: self::storageTime('-1 minute'));
        // Auto-increment ids preserve insertion order for the oldest-row trial selection.
        $this->createDelivery('evt-stale', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-second-trial', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-backlog', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->ageDeliveryRow('evt-stale', '-25 hours');
        $suspendedSinceBefore = $this->fetchHealthColumn('wh', 'suspended_since');

        $this->service->tick();

        $this->assertDeliveryDeleted('evt-stale');
        $this->assertEventLogStatus('evt-stale', WebhookEventLogDefinition::STATUS_FAILED);
        $this->assertFailureReason('evt-stale', WebhookOutboxStore::CANCEL_REASON_HELD_EXPIRED);
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        $this->deliverSuccessfully('evt-trial');
        $this->service->recordSuccess($this->ids->get('wh'));

        $this->assertState('wh', EndpointState::Degraded);
        static::assertSame(0, $this->fetchCycle('wh'));
        static::assertSame(0, $this->fetchCtf('wh'));
        static::assertSame(0, $this->fetchCnf('wh'));
        $this->assertCooldownAbout('wh', self::COOLDOWN_TIER_0);
        static::assertSame($suspendedSinceBefore, $this->fetchHealthColumn('wh', 'suspended_since'));
        $this->assertDeliveryStatus('evt-second-trial', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->nudgeCooldown('wh', '-1 minute');
        $this->service->tick();
        $this->assertDeliveryStatus('evt-second-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        $this->deliverSuccessfully('evt-second-trial');
        $this->service->recordSuccess($this->ids->get('wh'));

        $this->assertState('wh', EndpointState::Healthy);
        static::assertNull($this->fetchHealthColumn('wh', 'cooldown_until'));
        static::assertNull($this->fetchHealthColumn('wh', 'suspended_since'));
        $this->assertDeliveryStatus('evt-backlog', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-backlog', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-backlog');
        static::assertTrue($this->fetchActive('wh'));
        static::assertSame(0, $this->fetchErrorCount('wh'));
    }

    public function testTransientTrialFailureReHoldsTheRowOneTierUp(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, ctf: 5, cnf: 3, suspendedSince: self::storageTime('-2 days'), cooldownUntil: self::storageTime('-1 minute'));
        $this->createDelivery('evt-1', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $suspendedSinceBefore = $this->fetchHealthColumn('wh', 'suspended_since');

        $this->service->tick();
        $this->assertDeliveryStatus('evt-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $entry = $this->claimRunningEntry('evt-1');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $entry);

        static::assertSame(EndpointState::Suspended, $result);
        static::assertSame(1, $this->fetchCycle('wh'));
        $this->assertCooldownAbout('wh', self::COOLDOWN_TIER_1);
        static::assertSame(3, $this->fetchCnf('wh'));
        static::assertSame($suspendedSinceBefore, $this->fetchHealthColumn('wh', 'suspended_since'));

        static::assertTrue($this->outboxStore->markPaused($entry, null));
        $this->assertDeliveryStatus('evt-1', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->nudgeCooldown('wh', '-1 minute');
        $this->service->tick();
        $this->assertDeliveryStatus('evt-1', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
    }

    public function testGateAdmitsANaturalTrialDespiteADeliveryRowWhoseEventIsFinished(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-1 day'), cooldownUntil: self::storageTime('-1 hour'));
        $this->createDelivery('evt-done', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->connection->executeStatement(
            'UPDATE webhook_event_log SET delivery_status = :status WHERE id = :id',
            ['status' => WebhookEventLogDefinition::STATUS_SUCCESS, 'id' => $this->ids->getBytes('evt-done')]
        );

        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh')));
        static::assertSame(1, $this->fetchCycle('wh'));
        $this->assertCooldownAbout('wh', self::COOLDOWN_TIER_1);
    }

    public function testTickPullsAWaitingRetryForwardAsTheTrialWhileTheGateKeepsSkipping(): void
    {
        $this->seedWaitingRetryOnASuspendedWebhook();

        $this->service->tick();

        $this->assertDeliveryStatus('evt-far', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertNextRetryAtIsNow('evt-far');
        static::assertSame($this->fetchDeliveryId('evt-far'), $this->fetchTrialDeliveryId('wh'));
        static::assertSame(WebhookDispatchDecision::Skip, $this->service->gateFor($this->ids->get('wh')));
        $this->assertState('wh', EndpointState::Suspended);
        static::assertSame(0, $this->fetchCycle('wh'));
    }

    public function testAPulledForwardTrialThatFailsIsHeldAgainOneTierUp(): void
    {
        $this->seedWaitingRetryOnASuspendedWebhook();

        $this->service->tick();
        $entry = $this->claimRunningEntry('evt-far');
        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $entry);
        static::assertTrue($this->outboxStore->markPaused($entry, null));

        static::assertSame(EndpointState::Suspended, $result);
        static::assertSame(1, $this->fetchCycle('wh'));
        $this->assertCooldownAbout('wh', self::COOLDOWN_TIER_1);
        $this->assertDeliveryStatus('evt-far', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    public function testAPulledForwardTrialThatSucceedsClimbsToDegraded(): void
    {
        $this->seedWaitingRetryOnASuspendedWebhook();

        $this->service->tick();
        static::assertSame($this->fetchDeliveryId('evt-far'), $this->fetchTrialDeliveryId('wh'));
        $entry = $this->claimRunningEntry('evt-far');
        $this->service->recordSuccess($this->ids->get('wh'), $entry);
        static::assertTrue($this->outboxStore->markSuccess($entry, null));

        $this->assertState('wh', EndpointState::Degraded);
        static::assertSame(0, $this->fetchCycle('wh'));
        $this->assertCooldownAbout('wh', self::COOLDOWN_TIER_0);
    }

    public function testAuthTrialFailureFailsTheRowAndAdvancesTheStreak(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-2 days'), cooldownUntil: self::storageTime('-1 minute'));
        $this->createDelivery('evt-1', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $entry = $this->claimRunningEntry('evt-1');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientAuth, $entry);

        static::assertSame(EndpointState::Suspended, $result);
        static::assertSame(4, $this->fetchCnf('wh'));
        static::assertSame(1, $this->fetchCycle('wh'));

        static::assertTrue($this->outboxStore->markFailed($entry, null));
        $this->assertDeliveryDeleted('evt-1');
        $this->assertEventLogStatus('evt-1', WebhookEventLogDefinition::STATUS_FAILED);
        static::assertSame(0, $this->countDeliveriesByStatus('wh', WebhookEventLogDefinition::STATUS_PAUSED));
    }

    public function testAuthBrokenEndpointNeverRecoversOnTrafficAndRetiresAtTheBound(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-8 days'), cooldownUntil: self::storageTime('-1 minute'));
        $suspendedSinceBefore = $this->fetchHealthColumn('wh', 'suspended_since');

        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh')));
        static::assertSame(1, $this->fetchCycle('wh'));

        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientAuth, $this->claimRunningEntry('evt-trial'));

        $this->assertState('wh', EndpointState::Suspended);
        static::assertSame(4, $this->fetchCnf('wh'));
        static::assertSame(1, $this->fetchCycle('wh'));
        static::assertSame($suspendedSinceBefore, $this->fetchHealthColumn('wh', 'suspended_since'));

        $this->service->tick();

        $this->assertState('wh', EndpointState::Disabled);
        static::assertSame(DisabledOrigin::Escalation->value, $this->fetchHealthColumn('wh', 'disabled_origin'));
        static::assertSame(WebhookDispatchDecision::Skip, $this->service->gateFor($this->ids->get('wh')));
    }

    public function testRetirementIsANoOpOnAWebhookATrialRecoveredToDegraded(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 5);
        $this->seedHealth('wh', EndpointState::Degraded, ctf: 5, suspendedSince: self::storageTime('-8 days'), cooldownUntil: self::storageTime('+1 hour'));

        $this->service->tick();

        $this->assertState('wh', EndpointState::Degraded);
        static::assertNull($this->fetchHealthColumn('wh', 'disabled_since'));
    }

    private function seedWaitingRetryOnASuspendedWebhook(): void
    {
        $this->seedWebhook('wh', active: false);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::storageTime('-1 day'), cooldownUntil: self::storageTime('-1 hour'));
        $this->createDelivery('evt-far', 'wh', WebhookEventLogDefinition::STATUS_PENDING_RETRY, previousAttempts: 5);
        $this->setNextRetryAt('evt-far', self::storageTime('+4 hours'));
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

    private function nudgeCooldown(string $key, string $modifier): void
    {
        $this->connection->executeStatement(
            'UPDATE webhook_health SET cooldown_until = :cooldown WHERE webhook_id = :id',
            [
                'cooldown' => (new \DateTimeImmutable($modifier))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'id' => $this->ids->getBytes($key),
            ]
        );
    }

    private function deliverSuccessfully(string $eventKey): void
    {
        static::assertTrue($this->outboxStore->markSuccess($this->claimRunningEntry($eventKey), null));
    }

    private function assertCooldownAbout(string $key, int $secondsFromNow): void
    {
        static::assertEqualsWithDelta(
            $secondsFromNow,
            $this->cooldownDeltaSeconds($key),
            60,
            \sprintf('cooldown_until must be about %d seconds from now', $secondsFromNow),
        );
    }

    private function assertNextRetryAtIsNow(string $eventKey): void
    {
        $nextRetryAt = $this->connection->fetchOne(
            'SELECT next_retry_at FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => $this->ids->getBytes($eventKey)]
        );
        static::assertIsString($nextRetryAt, 'a resumed row is due now, so next_retry_at is set');
        static::assertEqualsWithDelta(
            (new \DateTimeImmutable())->getTimestamp(),
            (new \DateTimeImmutable($nextRetryAt))->getTimestamp(),
            5,
        );
    }

    private function countDeliveriesByStatus(string $webhookKey, string $status): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM webhook_delivery WHERE webhook_id = :id AND delivery_status = :status',
            ['id' => $this->ids->getBytes($webhookKey), 'status' => $status]
        );
    }

    private function cooldownDeltaSeconds(string $key): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT TIMESTAMPDIFF(SECOND, NOW(3), cooldown_until) FROM webhook_health WHERE webhook_id = :id',
            ['id' => $this->ids->getBytes($key)]
        );
    }
}
