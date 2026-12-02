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

        return WebhookDispatchDecision::Hold;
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

        // Any 2xx clears both failure streaks; DEGRADED → HEALTHY also resumes the held backlog.
        $this->transition(
            $webhookId,
            // The ownership lock is only safe to take after the health row's, never before.
            fn (HealthRow $row): ?HealthRow => $entry === null || $this->outboxStore->ownsRunningAttempt($entry) ? $row->toHealthy(keepStreaks: false) : null,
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
        if (!$classification->isTransient()) {
            return $this->fetchRow($webhookId)->state ?? EndpointState::Healthy;
        }

        $stale = false;
        $change = $this->transition($webhookId, function (HealthRow $row) use ($entry, &$stale): ?HealthRow {
            // Must stay first: the ownership lock is only safe to take after the health row's, never before.
            if (!$this->outboxStore->ownsRunningAttempt($entry)) {
                $stale = true;

                return null;
            }

            return $this->decideTransientFailure($row, $row->trialDeliveryId === $entry->sequence);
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
            if ($row->state !== EndpointState::Degraded || $row->trialDeliveryId !== $entry->sequence) {
                return null;
            }

            if ($this->outboxStore->hasClaimableOrRunningRows($webhookId)) {
                return null;
            }

            $released = $this->outboxStore->releaseOneTrialLocked($webhookId);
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
            if ($state !== EndpointState::Degraded->value) {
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

    private function decideTransientFailure(HealthRow $row, bool $isReleasedTrial): ?HealthRow
    {
        $next = clone $row;

        if ($row->state === EndpointState::Degraded) {
            // Only the row the tick released as the trial moves the ladder. Any other result is a straggler,
            // or a trial admitted from new traffic, which was already charged when it was admitted.
            if (!$isReleasedTrial) {
                return null;
            }

            $next->degradedCycleCount = min($row->degradedCycleCount + 1, $this->topTier());
            $next->cooldownUntil = $this->cooldownAt($next->degradedCycleCount);

            return $next;
        }

        ++$next->consecutiveTransientFailures;
        if ($next->consecutiveTransientFailures >= $this->config->degradedThreshold) {
            $next->state = EndpointState::Degraded;
            $next->degradedCycleCount = 0;
            $next->cooldownUntil = $this->cooldownAt(0);
        }

        return $next;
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
             WHERE endpoint_state = :degraded
               AND (cooldown_until IS NULL OR cooldown_until <= :now)',
            [
                'now' => $now,
                'degraded' => EndpointState::Degraded->value,
            ]
        );

        foreach ($candidates as $webhookId) {
            $this->transition($webhookId, function (HealthRow $row) use ($webhookId, $now): ?HealthRow {
                if ($row->state !== EndpointState::Degraded || !$row->cooldownElapsed($now)) {
                    return null;
                }

                // One release at a time: a trial still in flight, or one released now, ends this tick's duty.
                if ($this->outboxStore->hasDueOrRunningRows($webhookId)) {
                    return null;
                }

                // A row whose retry is hours away would block every trial until then, so it becomes the trial now.
                $released = $this->outboxStore->pullForwardOldestWaitingRow($webhookId)
                    ?? $this->outboxStore->releaseOneTrialLocked($webhookId);
                if ($released !== null) {
                    $next = clone $row;
                    $next->trialDeliveryId = $released;

                    return $next;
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
        if ($change->to->state === EndpointState::Degraded) {
            $this->pauseDeliveriesForWebhook($webhookId);
        }

        return $change;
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

    private function cooldownAt(int $index): string
    {
        $seconds = $this->config->cooldownScheduleSeconds[min($index, $this->topTier())];

        return $this->clock->now()
            ->modify(\sprintf('+%d seconds', $seconds))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function now(): string
    {
        return $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
