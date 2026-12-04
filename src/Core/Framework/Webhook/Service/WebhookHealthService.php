<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Service;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Health\HealthChange;
use Shopware\Core\Framework\Webhook\Health\HealthConfig;
use Shopware\Core\Framework\Webhook\Health\HealthRow;
use Shopware\Core\Framework\Webhook\Health\WebhookDispatchDecision;
use Shopware\Core\Framework\Webhook\Outbox\OutboxEntry;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\WebhookFailureStrategy;
use Shopware\Tests\Integration\Core\Framework\Webhook\Health\EndpointHealthStateMachineMatrixTest;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see EndpointHealthStateMachineMatrixTest
 */
#[Package('framework')]
class WebhookHealthService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly WebhookOutboxStore $outboxStore,
        private readonly HealthConfig $config,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function gateFor(string $webhookId): WebhookDispatchDecision
    {
        // The loader only hands over a webhook without a health row when it is switched on, which reads as HEALTHY.
        $row = $this->fetchRow($webhookId);
        if ($row === null || $row->state === EndpointState::Healthy) {
            return WebhookDispatchDecision::Deliver;
        }

        if ($row->state === EndpointState::Disabled) {
            return WebhookDispatchDecision::Skip;
        }

        if ($row->state === EndpointState::Degraded) {
            return WebhookDispatchDecision::Hold;
        }

        // SUSPENDED delivers only a due trial; every other event is shed.
        return $this->admitIncidentTrial($webhookId, $row);
    }

    /**
     * With $entry it runs before the success is written to the delivery row, so no worker sees the attempt finished
     * while the health row still waits for its result; a stale attempt changes no health, and a webhook without a
     * health row is left to clearRowlessErrorCount() after the row is written.
     */
    public function recordSuccess(string $webhookId, ?OutboxEntry $entry = null): void
    {
        $row = $this->fetchRow($webhookId);
        if ($row === null) {
            if ($entry === null) {
                $this->clearErrorCount($webhookId);
            }

            return;
        }

        if ($row->state === EndpointState::Healthy && $row->consecutiveTransientFailures === 0 && $row->consecutiveNonTransientFailures === 0) {
            return;
        }

        $this->transition(
            $webhookId,
            // The ownership lock is only safe to take after the health row's, never before.
            fn (HealthRow $row): ?HealthRow => $entry === null || $this->outboxStore->ownsRunningAttempt($entry) ? $this->decideSuccess($row) : null,
        );
    }

    /**
     * Health rows are lazy; a legacy error_count may still be stale on a row-less webhook. Call it only after the
     * success was written, so a stale attempt clears nothing.
     */
    public function clearRowlessErrorCount(string $webhookId): void
    {
        if ($this->fetchRow($webhookId) === null) {
            $this->clearErrorCount($webhookId);
        }
    }

    /**
     * @return EndpointState|null null when $entry no longer owns its delivery row, so the failure is stale evidence
     */
    public function recordFailure(string $webhookId, ErrorClassification $classification, OutboxEntry $entry): ?EndpointState
    {
        // A payload-specific failure is this message's problem, not the endpoint's.
        if ($classification === ErrorClassification::NonTransientPayload) {
            return $this->fetchRow($webhookId)->state ?? EndpointState::Healthy;
        }

        $stale = false;
        $change = $this->transition($webhookId, function (HealthRow $row) use ($classification, $entry, &$stale): ?HealthRow {
            // Must stay first: the ownership lock is only safe to take after the health row's, never before.
            if (!$this->outboxStore->ownsRunningAttempt($entry)) {
                $stale = true;

                return null;
            }

            return $this->decideFailure($row, $classification, $row->trialDeliveryId === $entry->sequence);
        });

        if ($stale) {
            return null;
        }

        return $change->to->state ?? EndpointState::Healthy;
    }

    /**
     * A message-only result does not use up the trial: the next-oldest held row becomes the trial at once.
     * Call it after the failed row is written.
     */
    public function releaseNextTrialAfter(string $webhookId, OutboxEntry $entry): void
    {
        $this->transition($webhookId, function (HealthRow $row) use ($webhookId, $entry): ?HealthRow {
            if (!\in_array($row->state, [EndpointState::Degraded, EndpointState::Suspended], true) || $row->trialDeliveryId !== $entry->sequence) {
                return null;
            }

            if ($this->outboxStore->hasClaimableOrRunningRows($webhookId)) {
                return null;
            }

            $released = $this->outboxStore->releaseOneTrial($webhookId);
            if ($released === null) {
                return null;
            }

            $next = clone $row;
            $next->trialDeliveryId = $released;

            return $next;
        });
    }

    /**
     * Runs every duty, also after one of them failed.
     *
     * @return bool true when every duty succeeded
     */
    public function tick(): bool
    {
        $succeeded = $this->runTickJob('due releases', fn () => $this->runDueReleases());

        $succeeded = $this->runTickJob('surplus in-flight rows', function (): void {
            foreach ($this->findSuspendedWebhookIdsWithClaimableRows() as $webhookId) {
                $this->cancelSurplusInFlightRows($webhookId);
            }
        }) && $succeeded;

        $succeeded = $this->runTickJob('stranded holds', function (): void {
            foreach ($this->findWebhookIdsWithStrandedHolds() as $webhookId) {
                $this->resumeDeliveriesForWebhook($webhookId);
            }
        }) && $succeeded;

        return $this->runTickJob('orphaned holds', fn () => $this->outboxStore->cancelOrphanedHeldRows()) && $succeeded;
    }

    public function pauseDeliveriesForWebhook(string $webhookId): void
    {
        RetryableTransaction::retryable($this->connection, function () use ($webhookId): void {
            // Runs after the state change has committed: a recovery in between must win over this late hold.
            $state = $this->connection->fetchOne(
                'SELECT endpoint_state FROM webhook_health WHERE webhook_id = :id FOR UPDATE',
                ['id' => Uuid::fromHexToBytes($webhookId)]
            );
            if ($state !== EndpointState::Degraded->value && $state !== EndpointState::Suspended->value) {
                return;
            }

            $this->outboxStore->holdDeliverableRows($webhookId);
        });
    }

    public function resumeDeliveriesForWebhook(string $webhookId): void
    {
        RetryableTransaction::retryable($this->connection, function () use ($webhookId): void {
            $state = $this->connection->fetchOne(
                'SELECT endpoint_state FROM webhook_health WHERE webhook_id = :id FOR UPDATE',
                ['id' => Uuid::fromHexToBytes($webhookId)]
            );
            if ($state !== false && $state !== EndpointState::Healthy->value) {
                return;
            }

            $this->outboxStore->resumeHeldRows($webhookId);
        });
    }

    /**
     * Keeps one claimable trial for a SUSPENDED webhook, or none if one is already running.
     */
    public function cancelSurplusInFlightRows(string $webhookId): void
    {
        RetryableTransaction::retryable($this->connection, function () use ($webhookId): void {
            $state = $this->connection->fetchOne(
                'SELECT endpoint_state FROM webhook_health WHERE webhook_id = :id FOR UPDATE',
                ['id' => Uuid::fromHexToBytes($webhookId)]
            );
            if ($state !== EndpointState::Suspended->value) {
                return;
            }

            $this->outboxStore->cancelSurplusDeliverableRows($webhookId);
        });
    }

    /**
     * Finds holds stranded by a recovery race; orphaned rows are handled separately.
     *
     * @return list<string> webhook ids (hex)
     */
    public function findWebhookIdsWithStrandedHolds(): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(d.webhook_id))
             FROM webhook_delivery d
             LEFT JOIN webhook_health wh ON wh.webhook_id = d.webhook_id
             WHERE d.delivery_status = :paused
               AND d.webhook_id IS NOT NULL
               AND (wh.webhook_id IS NULL OR wh.endpoint_state = :healthy)',
            ['paused' => WebhookEventLogDefinition::STATUS_PAUSED, 'healthy' => EndpointState::Healthy->value]
        );
    }

    /**
     * Pre-rework `error_count` failure handling. Runs only with WEBHOOKS_REWORK off.
     */
    public function recordLegacyFailure(string $webhookId, WebhookFailureStrategy $strategy): void
    {
        $row = $this->connection->fetchAssociative(
            'SELECT active, error_count FROM webhook WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($webhookId)]
        );

        if (!\is_array($row) || !$row['active']) {
            return;
        }

        $newCount = (int) $row['error_count'] + 1;

        $params = $strategy === WebhookFailureStrategy::DisableOnThreshold && $newCount >= WebhookFailureStrategy::MAX_ERROR_COUNT
            ? ['error_count' => 0, 'active' => 0]
            : ['error_count' => $newCount];

        $this->connection->update('webhook', $params, ['id' => Uuid::fromHexToBytes($webhookId)]);
    }

    /**
     * Pre-rework `error_count` reset. Runs only with WEBHOOKS_REWORK off.
     */
    public function resetErrorCount(string $webhookId): void
    {
        $this->connection->update('webhook', ['error_count' => 0], ['id' => Uuid::fromHexToBytes($webhookId)]);
    }

    private function clearErrorCount(string $webhookId): void
    {
        $this->connection->executeStatement(
            'UPDATE webhook SET error_count = 0 WHERE id = :id AND error_count <> 0',
            ['id' => Uuid::fromHexToBytes($webhookId)]
        );
    }

    /**
     * A 2xx climbs exactly one state: SUSPENDED → DEGRADED keeps the incident clock and restarts the
     * ladder at tier 0; DEGRADED → HEALTHY ends the incident and resumes the held backlog.
     */
    private function decideSuccess(HealthRow $row): HealthRow
    {
        if ($row->state !== EndpointState::Suspended) {
            return $row->toHealthy(keepStreaks: false);
        }

        $next = clone $row;
        $next->state = EndpointState::Degraded;
        $next->consecutiveTransientFailures = 0;
        $next->consecutiveNonTransientFailures = 0;
        $next->degradedCycleCount = 0;
        $next->cooldownUntil = $this->cooldownAt(0);

        return $next;
    }

    private function decideFailure(HealthRow $row, ErrorClassification $classification, bool $isReleasedTrial): ?HealthRow
    {
        $next = clone $row;

        // The auth streak is independent of the trial ladder and counts on every delivery.
        if ($classification === ErrorClassification::NonTransientAuth) {
            ++$next->consecutiveNonTransientFailures;
        }
        $trips = $classification === ErrorClassification::NonTransientEndpoint
            || ($classification === ErrorClassification::NonTransientAuth && $next->consecutiveNonTransientFailures >= $this->config->nonTransientThreshold);

        if ($row->state === EndpointState::Healthy) {
            if ($trips) {
                return $this->suspend($next, entryTier: 0);
            }

            if ($classification->isTransient()) {
                ++$next->consecutiveTransientFailures;
                if ($next->consecutiveTransientFailures >= $this->config->degradedThreshold) {
                    $next->state = EndpointState::Degraded;
                    $next->degradedCycleCount = 0;
                    $next->cooldownUntil = $this->cooldownAt(0);
                }
            }

            return $next;
        }

        if ($trips && $row->state === EndpointState::Degraded) {
            return $this->suspend($next, entryTier: 0);
        }

        // Only the row the tick released as the trial moves the ladder. Any other result is a straggler,
        // or a trial admitted from new traffic, which was already charged when it was admitted.
        if (!$isReleasedTrial) {
            return $classification === ErrorClassification::NonTransientAuth ? $next : null;
        }

        $nextTier = $row->degradedCycleCount + 1;
        if ($row->state === EndpointState::Degraded && $nextTier > $this->topTier()) {
            // The DEGRADED budget is the schedule's length; an exhausted ladder keeps backing off at the top tier.
            return $this->suspend($next, entryTier: $this->topTier());
        }

        $next->degradedCycleCount = min($nextTier, $this->topTier());
        $next->cooldownUntil = $this->cooldownAt($next->degradedCycleCount);

        return $next;
    }

    /**
     * `suspended_since` is written once per incident and survives a re-suspension.
     */
    private function suspend(HealthRow $next, int $entryTier): HealthRow
    {
        $next->state = EndpointState::Suspended;
        $next->suspendedSince ??= $this->now();
        $next->degradedCycleCount = $entryTier;
        $next->cooldownUntil = $this->cooldownAt($entryTier);

        return $next;
    }

    /**
     * Admits one natural-traffic trial with one guarded UPDATE instead of a locked read. The re-arm succeeds
     * only while the cooldown has elapsed, the ladder is where the caller saw it, and no row of this webhook
     * is held or in flight, so exactly one caller per burst is admitted. A row whose event-log entry is already
     * finished counts as neither. The NOT EXISTS read takes shared locks on this webhook's delivery index entries
     * and their event-log rows: an admission waits for an open insert of the same webhook to finish.
     */
    private function admitIncidentTrial(string $webhookId, HealthRow $row): WebhookDispatchDecision
    {
        $now = $this->now();
        if (!$row->cooldownElapsed($now)) {
            return WebhookDispatchDecision::Skip;
        }

        $tier = min($row->degradedCycleCount + 1, $this->topTier());

        $admitted = (int) $this->connection->executeStatement(
            'UPDATE webhook_health
             SET degraded_cycle_count = :tier, cooldown_until = :cooldown, updated_at = :now
             WHERE webhook_id = :id
               AND endpoint_state = :state
               AND degraded_cycle_count = :seenTier
               AND (cooldown_until IS NULL OR cooldown_until <= :now)
               AND NOT EXISTS (
                   SELECT 1 FROM webhook_delivery d
                   JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
                   WHERE d.webhook_id = :id AND d.delivery_status IN (:paused, :queued, :pendingRetry, :running)
                     AND el.delivery_status NOT IN (:success, :failed)
               )',
            [
                'tier' => $tier,
                'cooldown' => $this->cooldownAt($tier),
                'now' => $now,
                'id' => Uuid::fromHexToBytes($webhookId),
                'state' => $row->state->value,
                'seenTier' => $row->degradedCycleCount,
                'paused' => WebhookEventLogDefinition::STATUS_PAUSED,
                'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                'running' => WebhookEventLogDefinition::STATUS_RUNNING,
                'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failed' => WebhookEventLogDefinition::STATUS_FAILED,
            ]
        );

        return $admitted > 0 ? WebhookDispatchDecision::Deliver : WebhookDispatchDecision::Skip;
    }

    /**
     * @return list<string> webhook ids (hex)
     */
    private function findSuspendedWebhookIdsWithClaimableRows(): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(d.webhook_id))
             FROM webhook_delivery d
             JOIN webhook_health wh ON wh.webhook_id = d.webhook_id
             WHERE wh.endpoint_state = :suspended AND d.delivery_status IN (:queued, :pendingRetry)',
            [
                'suspended' => EndpointState::Suspended->value,
                'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
            ]
        );
    }

    /**
     * @param \Closure(): void $job
     */
    private function runTickJob(string $name, \Closure $job): bool
    {
        try {
            $job();

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Webhook health tick job failed: {job}', ['job' => $name, 'exception' => $e]);

            return false;
        }
    }

    private function runDueReleases(): void
    {
        $now = $this->now();

        /** @var list<string> $candidates */
        $candidates = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(webhook_id))
             FROM webhook_health
             WHERE endpoint_state IN (:degraded, :suspended)
               AND (cooldown_until IS NULL OR cooldown_until <= :now)',
            [
                'now' => $now,
                'degraded' => EndpointState::Degraded->value,
                'suspended' => EndpointState::Suspended->value,
            ]
        );

        foreach ($candidates as $webhookId) {
            $this->transition($webhookId, function (HealthRow $row) use ($webhookId, $now): ?HealthRow {
                if ($row->state === EndpointState::Healthy || !$row->cooldownElapsed($now)) {
                    return null;
                }

                // One release at a time: a trial still in flight, or one released now, ends this tick's duty.
                if ($this->outboxStore->hasDueOrRunningRows($webhookId)) {
                    return null;
                }

                // A row whose retry is hours away would block every trial until then, so it becomes the trial now.
                $released = $this->outboxStore->pullForwardOldestWaitingRow($webhookId)
                    ?? $this->outboxStore->releaseOneTrial($webhookId);
                if ($released !== null) {
                    $next = clone $row;
                    $next->trialDeliveryId = $released;

                    return $next;
                }

                // SUSPENDED never idle-promotes; the gate admits its next natural event instead.
                if ($row->state === EndpointState::Suspended) {
                    return null;
                }

                // Nothing held, nothing in flight: idle promotion. Unproven streaks stay.
                return $row->toHealthy(keepStreaks: true);
            });
        }
    }

    /**
     * The one write path: lock the row, let $decide compute the next row, store it, mirror the legacy
     * columns and flip the backlog. $decide returns null to leave the row untouched.
     *
     * @param \Closure(HealthRow): ?HealthRow $decide
     *
     * @return HealthChange|null the rows before and after, or null when the webhook no longer exists
     */
    private function transition(string $webhookId, \Closure $decide): ?HealthChange
    {
        $id = Uuid::fromHexToBytes($webhookId);

        $change = RetryableTransaction::retryable($this->connection, function () use ($id, $webhookId, $decide): ?HealthChange {
            // Lock first: the upsert S-locks the webhook row and writeRow upgrades it, so two transitions would deadlock.
            $row = $this->fetchRow($webhookId, forUpdate: true);
            if ($row === null) {
                // No row yet: the webhook is what its active column says. Who switched it off is unknown, so an
                // app may switch it back on.
                $this->connection->executeStatement(
                    'INSERT INTO webhook_health (webhook_id, endpoint_state, disabled_since, disabled_origin, created_at)
                     SELECT id,
                            IF(active = 1, :healthy, :disabled),
                            IF(active = 1, NULL, COALESCE(updated_at, created_at)),
                            IF(active = 1, NULL, :escalation),
                            :now
                     FROM webhook WHERE id = :id
                     ON DUPLICATE KEY UPDATE webhook_id = webhook_id',
                    [
                        'id' => $id,
                        'healthy' => EndpointState::Healthy->value,
                        'disabled' => EndpointState::Disabled->value,
                        'escalation' => DisabledOrigin::Escalation->value,
                        'now' => $this->now(),
                    ]
                );

                $row = $this->fetchRow($webhookId, forUpdate: true);
                if ($row === null) {
                    return null;
                }
            }

            $next = $decide($row);
            if ($next === null) {
                return new HealthChange($row, $row);
            }

            $this->writeRow($id, $next);

            // Held rows re-enter under the same lock, so a concurrent gate never sees HEALTHY with a paused backlog.
            if ($next->state === EndpointState::Healthy && $row->state !== EndpointState::Healthy) {
                $this->outboxStore->resumeHeldRows($webhookId);
            }

            return new HealthChange($row, $next);
        });

        if ($change === null || !$change->changedState()) {
            return $change;
        }

        // The pause runs after the commit on purpose. The new state must be visible to the gate before a
        // long flip starts, and the flip must not hold the webhook row: every new event's insert reads that
        // row under a lock.
        if ($this->entersHold($change->from->state, $change->to->state)) {
            $this->pauseDeliveriesForWebhook($webhookId);
        }

        return $change;
    }

    /**
     * The claimable backlog is held when an incident starts or deepens; SUSPENDED → DEGRADED keeps it held as is.
     */
    private function entersHold(EndpointState $from, EndpointState $to): bool
    {
        return $from !== $to
            && $to !== EndpointState::Healthy
            && $from !== EndpointState::Suspended;
    }

    private function fetchRow(string $webhookId, bool $forUpdate = false): ?HealthRow
    {
        $row = $this->connection->fetchAssociative(
            \sprintf(
                'SELECT endpoint_state, consecutive_transient_failures, consecutive_non_transient_failures,
                        degraded_cycle_count, cooldown_until, suspended_since, disabled_since, disabled_origin,
                        trial_delivery_id
                 FROM webhook_health WHERE webhook_id = :id%s',
                $forUpdate ? ' FOR UPDATE' : ''
            ),
            ['id' => Uuid::fromHexToBytes($webhookId)]
        );

        return $row === false ? null : HealthRow::fromRow($row);
    }

    private function writeRow(string $id, HealthRow $row): void
    {
        $this->connection->executeStatement(
            'UPDATE webhook_health wh
             JOIN webhook w ON w.id = wh.webhook_id
             SET wh.endpoint_state = :state,
                 wh.consecutive_transient_failures = :ctf,
                 wh.consecutive_non_transient_failures = :cnf,
                 wh.degraded_cycle_count = :cycle,
                 wh.cooldown_until = :cooldown,
                 wh.suspended_since = :suspended,
                 wh.disabled_since = :disabled,
                 wh.disabled_origin = :origin,
                 wh.trial_delivery_id = :trialDeliveryId,
                 wh.updated_at = :now,
                 w.active = :active,
                 w.error_count = :errorCount
             WHERE wh.webhook_id = :id',
            [
                'state' => $row->state->value,
                'ctf' => $row->consecutiveTransientFailures,
                'cnf' => $row->consecutiveNonTransientFailures,
                'cycle' => $row->degradedCycleCount,
                'cooldown' => $row->cooldownUntil,
                'suspended' => $row->suspendedSince,
                'disabled' => $row->disabledSince,
                'origin' => $row->disabledOrigin?->value,
                'trialDeliveryId' => $row->trialDeliveryId,
                'now' => $this->now(),
                'active' => (int) \in_array($row->state, [EndpointState::Healthy, EndpointState::Degraded], true),
                'errorCount' => $row->state === EndpointState::Healthy ? 0 : max($row->consecutiveTransientFailures, $row->consecutiveNonTransientFailures),
                'id' => $id,
            ]
        );
    }

    private function topTier(): int
    {
        return \count($this->config->cooldownScheduleSeconds) - 1;
    }

    private function cooldownAt(int $tier): string
    {
        $seconds = $this->config->cooldownScheduleSeconds[min($tier, $this->topTier())];

        return $this->clock->now()
            ->modify(\sprintf('+%d seconds', $seconds))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function now(): string
    {
        return $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
