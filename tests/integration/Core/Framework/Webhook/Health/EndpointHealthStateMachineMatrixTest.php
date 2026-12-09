<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Health\WebhookDispatchDecision;
use Shopware\Core\Framework\Webhook\Outbox\OutboxEntry;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class EndpointHealthStateMachineMatrixTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const DEGRADED_THRESHOLD = 5;

    private const NON_TRANSIENT_THRESHOLD = 3;

    private const COOLDOWN_TIER_0 = 300;

    private const COOLDOWN_TIER_2 = 1200;

    private const COOLDOWN_TOP_TIER = 14400;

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

    public function testOnlyTheFailingWebhookForASharedEndpointDegradesAtTheThreshold(): void
    {
        $this->seedWebhook('webhook-a', active: true, errorCount: 0);
        $this->seedWebhook('webhook-b', active: true, errorCount: 0);
        $this->seedHealth('webhook-a', EndpointState::Healthy, ctf: self::DEGRADED_THRESHOLD - 1);
        $this->seedHealth('webhook-b', EndpointState::Healthy, ctf: self::DEGRADED_THRESHOLD - 1);
        $this->createDelivery('a-queued', 'webhook-a', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('a-pending', 'webhook-a', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->createDelivery('b-queued', 'webhook-b', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('a-running', 'webhook-a', WebhookEventLogDefinition::STATUS_QUEUED);

        $entry = $this->outboxStore->markRunning($this->ids->get('a-running'));
        static::assertNotNull($entry);

        $this->createDelivery('a-retried', 'webhook-a', WebhookEventLogDefinition::STATUS_PENDING_RETRY, previousAttempts: 1);

        $retryResult = $this->service->recordFailure(
            $this->ids->get('webhook-a'),
            ErrorClassification::Transient,
            $this->claimRunningEntry('a-retried'),
        );

        static::assertSame(EndpointState::Degraded, $retryResult, 'a failed retry counts like any other failed attempt');
        static::assertSame(self::DEGRADED_THRESHOLD, $this->fetchCtf('webhook-a'));
        $this->assertDeliveryStatus('a-queued', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertEventLogStatus('a-queued', WebhookEventLogDefinition::STATUS_PAUSED);

        $result = $this->service->recordFailure(
            $this->ids->get('webhook-a'),
            ErrorClassification::Transient,
            $entry,
        );

        static::assertSame(EndpointState::Degraded, $result);
        $this->assertState('webhook-a', EndpointState::Degraded);
        static::assertSame(self::DEGRADED_THRESHOLD, $this->fetchCtf('webhook-a'));
        $this->assertHealthTimestampAbout('webhook-a', 'cooldown_until', self::COOLDOWN_TIER_0);
        $this->assertDeliveryStatus('a-queued', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertEventLogStatus('a-queued', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertDeliveryStatus('a-pending', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertEventLogStatus('a-pending', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertTrue($this->fetchActive('webhook-a'));
        static::assertSame(self::DEGRADED_THRESHOLD, $this->fetchErrorCount('webhook-a'));

        $this->assertState('webhook-b', EndpointState::Healthy);
        static::assertSame(self::DEGRADED_THRESHOLD - 1, $this->fetchCtf('webhook-b'));
        $this->assertDeliveryStatus('b-queued', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->assertEventLogStatus('b-queued', WebhookEventLogDefinition::STATUS_QUEUED);
        static::assertTrue($this->fetchActive('webhook-b'));
        static::assertSame(0, $this->fetchErrorCount('webhook-b'));
    }

    public function testSuccessfulTrialRecoversTheWebhookAndResumesItsBacklog(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 5);
        $this->seedHealth(
            'wh',
            EndpointState::Degraded,
            ctf: 5,
            cnf: 1,
            cycle: 2,
            cooldownUntil: (new \DateTimeImmutable('+1 hour'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        );
        $this->createDelivery('evt-held', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->recordSuccess($this->ids->get('wh'));

        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(0, $this->fetchCtf('wh'));
        static::assertSame(0, $this->fetchCnf('wh'));
        static::assertSame(0, $this->fetchCycle('wh'));
        static::assertNull($this->fetchHealthColumn('wh', 'cooldown_until'));
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        static::assertTrue($this->fetchActive('wh'));
        static::assertSame(0, $this->fetchErrorCount('wh'));
    }

    public function testOnlyFailuresAfterTheCooldownAdvanceTheDegradedLadder(): void
    {
        $futureCooldown = (new \DateTimeImmutable('+1 hour'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->seedWebhook('trial', active: true, errorCount: 5);
        $this->seedWebhook('straggler', active: true, errorCount: 5);
        $this->seedHealth('trial', EndpointState::Degraded, cycle: 1, cooldownUntil: self::past());
        $this->seedHealth('straggler', EndpointState::Degraded, cycle: 1, cooldownUntil: $futureCooldown);
        $this->createDelivery('trial-running', 'trial', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('straggler-running', 'straggler', WebhookEventLogDefinition::STATUS_QUEUED);

        $trialEntry = $this->outboxStore->markRunning($this->ids->get('trial-running'));
        $stragglerEntry = $this->outboxStore->markRunning($this->ids->get('straggler-running'));
        static::assertNotNull($trialEntry);
        static::assertNotNull($stragglerEntry);
        $this->markReleasedTrial('trial', 'trial-running');

        $this->service->recordFailure($this->ids->get('trial'), ErrorClassification::Transient, $trialEntry);
        $this->service->recordFailure($this->ids->get('straggler'), ErrorClassification::Transient, $stragglerEntry);

        static::assertSame(2, $this->fetchCycle('trial'));
        $this->assertHealthTimestampAbout('trial', 'cooldown_until', self::COOLDOWN_TIER_2);
        static::assertSame(1, $this->fetchCycle('straggler'));
        static::assertSame($futureCooldown, $this->fetchHealthColumn('straggler', 'cooldown_until'));
    }

    public function testALateStragglerAfterTheWaitDoesNotMoveTheDegradedLadder(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 5);
        $elapsedCooldown = self::past();
        $this->seedHealth('wh', EndpointState::Degraded, ctf: 5, cycle: 1, cooldownUntil: $elapsedCooldown);
        $this->createDelivery('evt-straggler', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-straggler'));

        static::assertSame(EndpointState::Degraded, $result);
        static::assertSame(1, $this->fetchCycle('wh'), 'only the row the tick released moves the ladder, even when the wait is over');
        static::assertSame($elapsedCooldown, $this->fetchHealthColumn('wh', 'cooldown_until'));
    }

    public function testASuccessBetweenFailedAttemptsResetsTheCount(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy);
        $this->createDelivery('evt-retried', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        for ($attempt = 1; $attempt < self::DEGRADED_THRESHOLD; ++$attempt) {
            $entry = $this->claimRunningEntry('evt-retried');
            static::assertSame($attempt, $entry->executionCount);
            static::assertSame(EndpointState::Healthy, $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $entry));
            $this->outboxStore->markPendingRetry($entry, new \DateTimeImmutable('-1 minute'), null);
        }
        static::assertSame(self::DEGRADED_THRESHOLD - 1, $this->fetchCtf('wh'), 'every failed attempt of the delivery counts');

        $this->service->recordSuccess($this->ids->get('wh'));
        static::assertSame(0, $this->fetchCtf('wh'), 'a success in between resets the count');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-retried'));

        static::assertSame(EndpointState::Healthy, $result);
        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(1, $this->fetchCtf('wh'), 'the count starts over after the success');
    }

    public function testAuthStreakSuspendsOnlyAtThreeConsecutiveFailuresWithoutASuccessInBetween(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $entry = $this->claimRunningEntry('evt-trial');

        $this->recordAuthFailures('wh', 2, $entry);
        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(2, $this->fetchCnf('wh'));

        $this->service->recordSuccess($this->ids->get('wh'));
        static::assertSame(0, $this->fetchCnf('wh'), 'any 2xx resets the auth streak');

        $this->recordAuthFailures('wh', 2, $entry);
        $this->assertState('wh', EndpointState::Healthy, 'the pre-success failures no longer count');
        static::assertSame(2, $this->fetchCnf('wh'));

        $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $entry);
        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(2, $this->fetchCnf('wh'), 'a transient failure leaves the auth streak untouched');

        $this->createDelivery('evt-queued', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientAuth, $entry);

        static::assertSame(EndpointState::Suspended, $result, 'the third post-reset auth failure suspends');
        static::assertSame(3, $this->fetchCnf('wh'));
        static::assertSame(0, $this->fetchCycle('wh'), 'a direct trip enters the ladder at tier 0');
        $this->assertHealthTimestampAbout('wh', 'suspended_since', 0);
        $this->assertHealthTimestampAbout('wh', 'cooldown_until', self::COOLDOWN_TIER_0);
        $this->assertDeliveryStatus('evt-queued', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertEventLogStatus('evt-queued', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    public function testCountedTransientRetriesLeaveTheRejectionStreakUnchanged(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy, cnf: self::NON_TRANSIENT_THRESHOLD - 1);
        $this->createDelivery('evt-retried', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('evt-rejected', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        for ($attempt = 1; $attempt < self::DEGRADED_THRESHOLD; ++$attempt) {
            $entry = $this->claimRunningEntry('evt-retried');
            static::assertSame($attempt, $entry->executionCount);
            $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $entry);
            $this->outboxStore->markPendingRetry($entry, new \DateTimeImmutable('-1 minute'), null);
        }

        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(self::DEGRADED_THRESHOLD - 1, $this->fetchCtf('wh'));
        static::assertSame(self::NON_TRANSIENT_THRESHOLD - 1, $this->fetchCnf('wh'), 'counted retries neither advance nor reset the rejection streak');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientAuth, $this->claimRunningEntry('evt-rejected'));

        static::assertSame(EndpointState::Suspended, $result, 'the rejection streak still suspends at its own threshold');
        static::assertSame(self::NON_TRANSIENT_THRESHOLD, $this->fetchCnf('wh'));
    }

    public function testGoneSuspendsImmediatelyWithTierZeroCooldownAndHoldsTheBacklog(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy);
        $this->createDelivery('evt-queued', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientEndpoint, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Suspended, $result);
        static::assertSame(0, $this->fetchCnf('wh'), '410 bypasses the auth streak, leaving it untouched');
        static::assertSame(0, $this->fetchCycle('wh'), 'a direct trip enters the ladder at tier 0');
        $this->assertHealthTimestampAbout('wh', 'suspended_since', 0);
        $this->assertHealthTimestampAbout('wh', 'cooldown_until', self::COOLDOWN_TIER_0);
        $this->assertDeliveryStatus('evt-queued', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertEventLogStatus('evt-queued', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    public function testTrialSuccessOnSuspendedDeEscalatesOneStateKeepingSuspendedSinceAndTheHeldBacklog(): void
    {
        $since = self::past();
        $this->seedWebhook('wh', active: false, errorCount: 5);
        $this->seedHealth('wh', EndpointState::Suspended, ctf: 5, cnf: 3, cycle: 4, cooldownUntil: self::past(), suspendedSince: $since);
        $this->createDelivery('evt-held', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->recordSuccess($this->ids->get('wh'));

        $this->assertState('wh', EndpointState::Degraded);
        static::assertSame(0, $this->fetchCycle('wh'));
        static::assertSame(0, $this->fetchCtf('wh'));
        static::assertSame(0, $this->fetchCnf('wh'));
        $this->assertHealthTimestampAbout('wh', 'cooldown_until', self::COOLDOWN_TIER_0);
        static::assertSame($since, $this->fetchHealthColumn('wh', 'suspended_since'), 'suspended_since survives the de-escalation');
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertEventLogStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertTrue($this->fetchActive('wh'), 'DEGRADED mirrors active = 1');
        static::assertSame(0, $this->fetchErrorCount('wh'), 'both streaks reset, so the mirrored count is 0');
    }

    public function testRecordSuccessReconcilesAStaleLegacyErrorCountWithoutAHealthRow(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 7);

        $this->service->recordSuccess($this->ids->get('wh'));

        static::assertSame(0, $this->fetchErrorCount('wh'), 'a success clears a stale legacy error_count even with no health row');
    }

    public function testSuspendedSinceKeepsTheOriginalTimestampAcrossAFlapAndClearsOnlyAtHealthy(): void
    {
        $original = self::past();
        $this->seedWebhook('wh', active: false, errorCount: 3);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, cooldownUntil: self::future(), suspendedSince: $original);

        $this->service->recordSuccess($this->ids->get('wh'));
        $this->assertState('wh', EndpointState::Degraded);
        static::assertSame($original, $this->fetchHealthColumn('wh', 'suspended_since'));

        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientEndpoint, $this->claimRunningEntry('evt-trial'));
        $this->assertState('wh', EndpointState::Suspended);
        static::assertSame($original, $this->fetchHealthColumn('wh', 'suspended_since'), 'a flap keeps the original suspension timestamp');

        $this->service->recordSuccess($this->ids->get('wh'));
        $this->service->recordSuccess($this->ids->get('wh'));
        $this->assertState('wh', EndpointState::Healthy);
        static::assertNull($this->fetchHealthColumn('wh', 'suspended_since'), 'only reaching HEALTHY clears the suspension clock');
    }

    public function testExhaustingTheCooldownScheduleSuspendsAtTheTopTier(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 5);
        $this->seedHealth('wh', EndpointState::Degraded, ctf: 5, cycle: self::TOP_TIER_INDEX, cooldownUntil: self::past());
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->markReleasedTrial('wh', 'evt-trial');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Suspended, $result, 'the DEGRADED budget is the schedule length');
        static::assertSame(self::TOP_TIER_INDEX, $this->fetchCycle('wh'), 'the ladder stays at the top tier');
        $this->assertHealthTimestampAbout('wh', 'cooldown_until', self::COOLDOWN_TOP_TIER);
        $this->assertHealthTimestampAbout('wh', 'suspended_since', 0);
    }

    public function testSuspensionFromTheAuthStreakHoldsAgainstARacingTransientResult(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy, cnf: self::NON_TRANSIENT_THRESHOLD - 1);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $entry = $this->claimRunningEntry('evt-trial');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientAuth, $entry);
        static::assertSame(EndpointState::Suspended, $result);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $entry);

        static::assertSame(EndpointState::Suspended, $result);
        $this->assertState('wh', EndpointState::Suspended);
        static::assertSame(self::NON_TRANSIENT_THRESHOLD, $this->fetchCnf('wh'));
        static::assertSame(0, $this->fetchCycle('wh'), 'the late transient neither re-transitions nor climbs the ladder');
        static::assertFalse($this->fetchActive('wh'));
    }

    public function testSuccessWinsOverAPriorTransientFailure(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-trial'));
        $this->service->recordSuccess($this->ids->get('wh'));

        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(0, $this->fetchCtf('wh'));
    }

    public function testMissingHealthRowGatesAsDeliverWithoutWritingARow(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);

        static::assertSame(WebhookDispatchDecision::Deliver, $this->service->gateFor($this->ids->get('wh')));
        static::assertFalse(
            (bool) $this->connection->fetchOne('SELECT 1 FROM webhook_health WHERE webhook_id = :id', ['id' => $this->ids->getBytes('wh')]),
            'gateFor is a read — only a state-changing failure upserts the health row'
        );
    }

    public function testSuspendedGateAdmitsExactlyOneNaturalTrialOnceTheCooldownElapsesWithNothingHeld(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 3);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, cycle: 1, cooldownUntil: self::past(), suspendedSince: self::past());

        static::assertSame(
            WebhookDispatchDecision::Deliver,
            $this->service->gateFor($this->ids->get('wh')),
            'an elapsed cooldown with nothing held and nothing in flight must admit the natural event as the trial'
        );
        static::assertSame(2, $this->fetchCycle('wh'), 'admission advances the ladder one tier so its own result lands as a straggler');
        static::assertSame(
            WebhookDispatchDecision::Skip,
            $this->service->gateFor($this->ids->get('wh')),
            'exactly one Deliver — the admission re-armed the cooldown, so the rest of the burst sheds'
        );
    }

    public function testFirstTransientFailureOnAWebhookWithoutHealthRowInsertsHealthyRow(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Healthy, $result);
        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(1, $this->fetchCtf('wh'), 'the first failure seeds consecutive_transient_failures = 1');
        static::assertSame(0, $this->fetchErrorCount('wh'), 'HEALTHY still mirrors error_count = 0');
    }

    public function testFirstFailureOnASwitchedOffWebhookWithoutHealthRowInsertsADisabledRowAndKeepsItOff(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 0);
        $this->createDelivery('evt-straggler', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-straggler'));

        $this->assertState('wh', EndpointState::Disabled);
        static::assertSame('escalation', $this->fetchHealthColumn('wh', 'disabled_origin'), 'who switched it off is unknown, so an app may switch it back on');
        static::assertNotNull($this->fetchHealthColumn('wh', 'disabled_since'));
        static::assertFalse($this->fetchActive('wh'), 'a webhook that was switched off must stay off');
    }

    public function testFirstAuthFailureOnAWebhookWithoutHealthRowInsertsTheStreakRow(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientAuth, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Healthy, $result, 'one auth failure is below the streak threshold');
        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(1, $this->fetchCnf('wh'), 'the first failure seeds consecutive_non_transient_failures = 1');
        static::assertTrue($this->fetchActive('wh'));
        static::assertSame(0, $this->fetchErrorCount('wh'));
    }

    public function testGoneFailureOnAWebhookWithoutHealthRowInsertsASuspendedRow(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientEndpoint, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Suspended, $result, '410 suspends even on the first contact');
        $this->assertState('wh', EndpointState::Suspended);
        $this->assertHealthTimestampAbout('wh', 'suspended_since', 0);
        $this->assertHealthTimestampAbout('wh', 'cooldown_until', self::COOLDOWN_TIER_0);
        static::assertFalse($this->fetchActive('wh'));
    }

    public function testAuthSuspensionOfOneWebhookLeavesItsEventUrlSiblingUntouched(): void
    {
        $this->seedWebhook('broken', active: true, errorCount: 0);
        $this->seedWebhook('sibling', active: true, errorCount: 0);
        $this->createDelivery('evt-trial', 'broken', WebhookEventLogDefinition::STATUS_QUEUED);

        $this->recordAuthFailures('broken', self::NON_TRANSIENT_THRESHOLD, $this->claimRunningEntry('evt-trial'));

        $this->assertState('broken', EndpointState::Suspended);
        static::assertFalse($this->fetchActive('broken'));

        static::assertFalse(
            (bool) $this->connection->fetchOne('SELECT 1 FROM webhook_health WHERE webhook_id = :id', ['id' => $this->ids->getBytes('sibling')]),
            'a sibling that never failed must not get a health row from its neighbour failing'
        );
        static::assertTrue($this->fetchActive('sibling'), 'the sibling stays active — no cross-webhook blast radius');
        static::assertSame(0, $this->fetchErrorCount('sibling'));
    }

    private function recordAuthFailures(string $key, int $count, OutboxEntry $entry): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->service->recordFailure($this->ids->get($key), ErrorClassification::NonTransientAuth, $entry);
        }
    }

    private static function past(): string
    {
        return (new \DateTimeImmutable('-1 hour'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private static function future(): string
    {
        return (new \DateTimeImmutable('+1 hour'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function assertHealthTimestampAbout(string $key, string $column, int $secondsFromNow): void
    {
        $value = $this->fetchHealthColumn($key, $column);
        static::assertIsString($value, \sprintf('%s must be set', $column));
        static::assertEqualsWithDelta(
            (new \DateTimeImmutable())->getTimestamp() + $secondsFromNow,
            (new \DateTimeImmutable($value))->getTimestamp(),
            30,
            \sprintf('%s must be about %d seconds from now', $column, $secondsFromNow)
        );
    }
}
