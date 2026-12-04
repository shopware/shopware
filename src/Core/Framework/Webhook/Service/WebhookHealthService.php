<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Event\WebhookActivatedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookActivationTrigger;
use Shopware\Core\Framework\Webhook\Event\WebhookDegradedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookDisabledEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookSuspendedEvent;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Health\HealthChange;
use Shopware\Core\Framework\Webhook\Health\HealthConfig;
use Shopware\Core\Framework\Webhook\Health\HealthRow;
use Shopware\Core\Framework\Webhook\Health\ReactivationOutcome;
use Shopware\Core\Framework\Webhook\Health\SuspensionCause;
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
        private readonly EventDispatcherInterface $eventDispatcher,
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
     *
     * $writeRow writes the successful attempt. It runs exactly once: after a state change is committed and before
     * its lifecycle event, so a listener finds the success written, or before this method returns when no state
     * changed.
     *
     * @param (\Closure(): void)|null $writeRow
     */
    public function recordSuccess(string $webhookId, ?OutboxEntry $entry = null, ?\Closure $writeRow = null): void
    {
        $written = false;
        $write = static function () use ($writeRow, &$written): void {
            $written = true;
            if ($writeRow !== null) {
                $writeRow();
            }
        };

        $row = $this->fetchRow($webhookId);
        if ($row === null) {
            if ($entry === null) {
                $this->clearErrorCount($webhookId);
            }
        } elseif ($row->state !== EndpointState::Healthy || $row->consecutiveTransientFailures !== 0 || $row->consecutiveNonTransientFailures !== 0) {
            $this->transition(
                $webhookId,
                // The ownership lock is only safe to take after the health row's, never before.
                fn (HealthRow $row): ?HealthRow => $entry === null || $this->outboxStore->ownsRunningAttempt($entry) ? $this->decideSuccess($row) : null,
                trigger: WebhookActivationTrigger::Trial,
                beforeEmit: $write,
            );
        }

        if (!$written) {
            $write();
        }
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
     * $placeFailedRow writes the failed attempt with the resulting state. It runs after the state change is
     * committed and the backlog flipped, and before the lifecycle event, so a listener finds the failure written.
     * A stale failure places nothing.
     *
     * @param (\Closure(EndpointState): void)|null $placeFailedRow
     *
     * @return EndpointState|null null when $entry no longer owns its delivery row, so the failure is stale evidence
     */
    public function recordFailure(string $webhookId, ErrorClassification $classification, OutboxEntry $entry, ?\Closure $placeFailedRow = null): ?EndpointState
    {
        $placed = false;
        $place = static function (EndpointState $state) use ($placeFailedRow, &$placed): void {
            $placed = true;
            if ($placeFailedRow !== null) {
                $placeFailedRow($state);
            }
        };

        // A payload-specific failure is this message's problem, not the endpoint's.
        if ($classification === ErrorClassification::NonTransientPayload) {
            $state = $this->fetchRow($webhookId)->state ?? EndpointState::Healthy;
            $place($state);

            return $state;
        }

        $stale = false;
        $change = $this->transition($webhookId, function (HealthRow $row) use ($classification, $entry, &$stale): ?HealthRow {
            // Must stay first: the ownership lock is only safe to take after the health row's, never before.
            if (!$this->outboxStore->ownsRunningAttempt($entry)) {
                $stale = true;

                return null;
            }

            return $this->decideFailure($row, $classification, $row->trialDeliveryId === $entry->sequence);
        }, beforeEmit: $place);

        if ($stale) {
            return null;
        }

        $state = $change->to->state ?? EndpointState::Healthy;
        if (!$placed) {
            $place($state);
        }

        return $state;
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
        $succeeded = $this->runTickJob('suspension clocks', fn () => $this->shiftSuspensionClocks(appId: null));
        // Retire before releasing, so a webhook past the bound sends no trial on its way out.
        $succeeded = $this->runTickJob('retirement', fn () => $this->retireSuspendedPastBound()) && $succeeded;
        $succeeded = $this->runTickJob('due releases', fn () => $this->runDueReleases()) && $succeeded;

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

        $succeeded = $this->runTickJob('disabled backlog', function (): void {
            foreach ($this->findDisabledWebhookIdsWithUndeliveredRows() as $webhookId) {
                $this->dropBacklogForWebhook($webhookId);
            }
        }) && $succeeded;

        return $this->runTickJob('orphaned holds', fn () => $this->outboxStore->cancelOrphanedHeldRows()) && $succeeded;
    }

    public function pauseDeliveriesForWebhook(string $webhookId): void
    {
        // Runs after the state change has committed: a recovery in between must win over this late hold.
        $this->withLockedHealthState($webhookId, [EndpointState::Degraded, EndpointState::Suspended], function () use ($webhookId): void {
            $this->outboxStore->holdDeliverableRows($webhookId);
        });
    }

    public function resumeDeliveriesForWebhook(string $webhookId): void
    {
        $this->withLockedHealthState($webhookId, [EndpointState::Healthy], function () use ($webhookId): void {
            $this->outboxStore->resumeHeldRows($webhookId);
        });
    }

    /**
     * Keeps one claimable trial for a SUSPENDED webhook, or none if one is already running.
     */
    public function cancelSurplusInFlightRows(string $webhookId): void
    {
        $this->withLockedHealthState($webhookId, [EndpointState::Suspended], function () use ($webhookId): void {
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
     * @return list<string> webhook ids (hex)
     */
    public function findDisabledWebhookIdsWithUndeliveredRows(): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(d.webhook_id))
             FROM webhook_delivery d
             JOIN webhook_health wh ON wh.webhook_id = d.webhook_id
             WHERE wh.endpoint_state = :disabled AND d.delivery_status IN (:queued, :pendingRetry, :running, :paused)',
            [
                'disabled' => EndpointState::Disabled->value,
                'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                'running' => WebhookEventLogDefinition::STATUS_RUNNING,
                'paused' => WebhookEventLogDefinition::STATUS_PAUSED,
            ]
        );
    }

    /**
     * Marks the moment from which suspension time stops counting; `updated_at` is the cursor.
     */
    public function pauseSuspensionClockForApp(string $appId): void
    {
        RetryableTransaction::retryable($this->connection, function () use ($appId): void {
            $this->connection->executeStatement(
                'UPDATE webhook_health wh
                 JOIN webhook w ON w.id = wh.webhook_id
                 SET wh.updated_at = :now
                 WHERE w.app_id = :appId AND wh.endpoint_state = :suspended',
                [
                    'now' => $this->now(),
                    'appId' => Uuid::fromHexToBytes($appId),
                    'suspended' => EndpointState::Suspended->value,
                ]
            );
        });
    }

    public function resumeSuspensionClockForApp(string $appId): void
    {
        $this->shiftSuspensionClocks($appId);
    }

    /**
     * @param bool|null $activeBefore webhook.active before the write that reports this change; a missing health row is created from it
     */
    public function reactivate(string $webhookId, WebhookActivationTrigger $trigger, ?bool $activeBefore = null): ReactivationOutcome
    {
        $change = $this->transition($webhookId, function (HealthRow $row) use ($trigger): ?HealthRow {
            // The app update no longer writes the active column itself, so an app reset writes a HEALTHY row
            // unchanged: that switches the column back on and resumes stranded holds. Any other reactivation that
            // changes nothing, or is refused, writes nothing.
            if ($row->state === EndpointState::Healthy && $trigger === WebhookActivationTrigger::AppReset) {
                return clone $row;
            }

            if ($row->state === EndpointState::Healthy || !$this->reactivationAllows($trigger, $row)) {
                return null;
            }

            return $row->toHealthy(keepStreaks: false);
        }, trigger: $trigger, activeBefore: $activeBefore);

        if ($change === null) {
            return ReactivationOutcome::Unchanged;
        }

        if ($change->changedState()) {
            return ReactivationOutcome::Reactivated;
        }

        $refused = $change->from->state === EndpointState::Disabled
            && $change->from->disabledOrigin === DisabledOrigin::Operator
            && !$this->reactivationAllows($trigger, $change->from);

        return $refused ? ReactivationOutcome::RefusedOperatorDisabled : ReactivationOutcome::Unchanged;
    }

    public function reactivateForApp(string $appId): void
    {
        // Also the webhooks that are switched off without a row, or behind a row that says HEALTHY: the app
        // update no longer writes the active column itself.
        /** @var list<string> $webhookIds */
        $webhookIds = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(w.id)) FROM webhook w
             LEFT JOIN webhook_health wh ON wh.webhook_id = w.id
             WHERE w.app_id = :appId AND (wh.endpoint_state <> :healthy OR w.active = 0)',
            [
                'appId' => Uuid::fromHexToBytes($appId),
                'healthy' => EndpointState::Healthy->value,
            ]
        );

        foreach ($webhookIds as $webhookId) {
            $this->reactivate($webhookId, WebhookActivationTrigger::AppReset);
        }
    }

    /**
     * After a period without ticks (flag off, or no worker), code that does not know the health rows may have
     * switched webhook.active. The column wins: every row that contradicts it follows it.
     */
    public function followActiveColumn(): void
    {
        /** @var list<string> $candidates */
        $candidates = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(wh.webhook_id))
             FROM webhook_health wh
             JOIN webhook w ON w.id = wh.webhook_id
             WHERE (w.active = 1 AND wh.endpoint_state IN (:suspended, :disabled))
                OR (w.active = 0 AND wh.endpoint_state IN (:healthy, :degraded))',
            [
                'suspended' => EndpointState::Suspended->value,
                'disabled' => EndpointState::Disabled->value,
                'healthy' => EndpointState::Healthy->value,
                'degraded' => EndpointState::Degraded->value,
            ]
        );

        foreach ($candidates as $webhookId) {
            $change = $this->transition($webhookId, function (HealthRow $row) use ($webhookId): ?HealthRow {
                // The list was read without locks: an operator's switch that landed since then must win.
                $active = (bool) $this->connection->fetchOne(
                    'SELECT active FROM webhook WHERE id = :id FOR UPDATE',
                    ['id' => Uuid::fromHexToBytes($webhookId)]
                );

                if ($active && \in_array($row->state, [EndpointState::Suspended, EndpointState::Disabled], true)) {
                    return $row->toHealthy(keepStreaks: false);
                }

                // Who switched it off is unknown, so an app may switch it back on.
                if (!$active && \in_array($row->state, [EndpointState::Healthy, EndpointState::Degraded], true)) {
                    return $row->toDisabled(DisabledOrigin::Escalation, $this->now());
                }

                return null;
            }, trigger: WebhookActivationTrigger::Manual);

            if ($change !== null && $change->changedState() && $change->to->state === EndpointState::Disabled) {
                $this->logger->warning('Webhook endpoint disabled to match its active column', ['webhookId' => $webhookId]);
            }
        }
    }

    /**
     * The operator's off switch works in every state and turns an escalation disable into an operator kill.
     *
     * @param bool|null $activeBefore webhook.active before the write that reports this change; a missing health row is created from it
     *
     * @return bool|null true when this call switched the webhook off, null when the webhook no longer exists
     */
    public function disableByOperator(string $webhookId, ?bool $activeBefore = null): ?bool
    {
        $change = $this->transition($webhookId, function (HealthRow $row): ?HealthRow {
            if ($row->state !== EndpointState::Disabled) {
                return $row->toDisabled(DisabledOrigin::Operator, $this->now());
            }

            if ($row->disabledOrigin === DisabledOrigin::Operator) {
                return null;
            }

            $next = clone $row;
            $next->disabledOrigin = DisabledOrigin::Operator;

            return $next;
        }, activeBefore: $activeBefore);

        if ($change === null) {
            return null;
        }

        // Switching a webhook off and taking over an automatic disable are both the operator's act.
        if ($change->from->disabledOrigin !== DisabledOrigin::Operator && $change->to->disabledOrigin === DisabledOrigin::Operator) {
            $this->logger->warning('Webhook endpoint disabled by operator', ['webhookId' => $webhookId]);
        }

        return $change->changedState();
    }

    /**
     * @deprecated tag:v6.8.0 - Pre-rework `error_count` failure handling. Runs only with WEBHOOKS_REWORK
     * off and is removed together with the `webhook.active`/`error_count` columns.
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
     * @deprecated tag:v6.8.0 - Pre-rework `error_count` reset. Runs only with WEBHOOKS_REWORK off and is
     * removed together with the legacy columns.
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
    private function decideSuccess(HealthRow $row): ?HealthRow
    {
        if ($row->state === EndpointState::Disabled) {
            return null;
        }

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
        if ($row->state === EndpointState::Disabled) {
            return null;
        }

        $next = clone $row;

        // The auth streak is independent of the trial ladder and counts on every delivery.
        if ($classification === ErrorClassification::NonTransientAuth) {
            ++$next->consecutiveNonTransientFailures;
        }
        $trips = $classification === ErrorClassification::NonTransientEndpoint
            || ($classification === ErrorClassification::NonTransientAuth && $next->consecutiveNonTransientFailures >= $this->config->nonTransientThreshold);
        $tripCause = $classification === ErrorClassification::NonTransientEndpoint ? SuspensionCause::Gone : SuspensionCause::AuthStreak;

        if ($row->state === EndpointState::Healthy) {
            if ($trips) {
                return $this->suspend($next, entryTier: 0, cause: $tripCause);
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
            return $this->suspend($next, entryTier: 0, cause: $tripCause);
        }

        // Only the row the tick released as the trial moves the ladder. Any other result is a straggler,
        // or a trial admitted from new traffic, which was already charged when it was admitted.
        if (!$isReleasedTrial) {
            return $classification === ErrorClassification::NonTransientAuth ? $next : null;
        }

        $nextTier = $row->degradedCycleCount + 1;
        if ($row->state === EndpointState::Degraded && $nextTier > $this->topTier()) {
            // The DEGRADED budget is the schedule's length; an exhausted ladder keeps backing off at the top tier.
            return $this->suspend($next, entryTier: $this->topTier(), cause: SuspensionCause::ScheduleExhausted);
        }

        $next->degradedCycleCount = min($nextTier, $this->topTier());
        $next->cooldownUntil = $this->cooldownAt($next->degradedCycleCount);

        return $next;
    }

    /**
     * `suspended_since` is written once per incident and survives a re-suspension. The start of the suspension is
     * kept apart from it, because a deactivated app moves `suspended_since` forward.
     */
    private function suspend(HealthRow $next, int $entryTier, SuspensionCause $cause): HealthRow
    {
        $next->state = EndpointState::Suspended;
        $next->suspensionCause = $cause;
        if ($next->suspendedSince === null) {
            $next->suspendedSince = $next->suspensionStartedAt = $this->now();
        }
        $next->degradedCycleCount = $entryTier;
        $next->cooldownUntil = $this->cooldownAt($entryTier);

        return $next;
    }

    /**
     * Keeps operator kills out of automated recovery. The manual switch only switches on what is off: a
     * DEGRADED webhook is on and keeps its incident.
     */
    private function reactivationAllows(WebhookActivationTrigger $trigger, HealthRow $row): bool
    {
        return match ($trigger) {
            WebhookActivationTrigger::Manual => $row->state === EndpointState::Suspended || $row->state === EndpointState::Disabled,
            WebhookActivationTrigger::AppReset,
            WebhookActivationTrigger::AppReactivateApi => !($row->state === EndpointState::Disabled && $row->disabledOrigin === DisabledOrigin::Operator),
            WebhookActivationTrigger::Trial,
            WebhookActivationTrigger::Idle => false,
        };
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
            'SELECT LOWER(HEX(wh.webhook_id))
             FROM webhook_health wh
             LEFT JOIN webhook w ON w.id = wh.webhook_id
             LEFT JOIN app a ON a.id = w.app_id
             WHERE (wh.cooldown_until IS NULL OR wh.cooldown_until <= :now)
               AND (
                    wh.endpoint_state = :degraded
                    OR (wh.endpoint_state = :suspended AND (a.id IS NULL OR a.active = 1))
               )',
            [
                'now' => $now,
                'degraded' => EndpointState::Degraded->value,
                'suspended' => EndpointState::Suspended->value,
            ]
        );

        foreach ($candidates as $webhookId) {
            $this->transition($webhookId, function (HealthRow $row) use ($webhookId, $now): ?HealthRow {
                if (!\in_array($row->state, [EndpointState::Degraded, EndpointState::Suspended], true) || !$row->cooldownElapsed($now)) {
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
            }, trigger: WebhookActivationTrigger::Idle);
        }
    }

    private function retireSuspendedPastBound(): void
    {
        $cutoff = $this->clock->now()
            ->modify(\sprintf('-%d days', $this->config->maxSuspendedDays))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        /** @var list<string> $candidates */
        $candidates = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(wh.webhook_id))
             FROM webhook_health wh
             LEFT JOIN webhook w ON w.id = wh.webhook_id
             LEFT JOIN app a ON a.id = w.app_id
             WHERE wh.endpoint_state = :suspended
               AND wh.suspended_since IS NOT NULL AND wh.suspended_since <= :cutoff
               AND (a.id IS NULL OR a.active = 1)',
            ['suspended' => EndpointState::Suspended->value, 'cutoff' => $cutoff]
        );

        foreach ($candidates as $webhookId) {
            $change = $this->transition($webhookId, function (HealthRow $row) use ($cutoff): ?HealthRow {
                if ($row->state !== EndpointState::Suspended || $row->suspendedSince === null || $row->suspendedSince > $cutoff) {
                    return null;
                }

                return $row->toDisabled(DisabledOrigin::Escalation, $this->now());
            });

            if ($change === null || !$change->changedState()) {
                continue;
            }

            $this->logger->warning('Webhook endpoint disabled after exceeding the suspension bound', [
                'webhookId' => $webhookId,
                'maxSuspendedDays' => $this->config->maxSuspendedDays,
            ]);
        }
    }

    /**
     * Moves suspension clocks forward by the time since the pause cursor, so deactivated time never counts
     * toward the retirement bound. Scoped to one app on reactivation; to every inactive app on the tick.
     */
    private function shiftSuspensionClocks(?string $appId): void
    {
        $now = $this->now();

        // Narrow lock-free first: an UPDATE that reads webhook or app locks rows and index entries it never writes.
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            \sprintf(
                'SELECT wh.webhook_id
                 FROM webhook_health wh
                 JOIN webhook w ON w.id = wh.webhook_id
                 %s
                   AND wh.endpoint_state = :suspended
                   AND wh.suspended_since IS NOT NULL
                   AND wh.updated_at IS NOT NULL AND wh.updated_at < :now',
                $appId === null ? 'JOIN app a ON a.id = w.app_id WHERE a.active = 0' : 'WHERE w.app_id = :appId'
            ),
            [
                ...($appId === null ? [] : ['appId' => Uuid::fromHexToBytes($appId)]),
                'now' => $now,
                'suspended' => EndpointState::Suspended->value,
            ]
        );
        if ($ids === []) {
            return;
        }

        // suspended_since reads the pre-update cursor, so it must be assigned before updated_at.
        $this->connection->executeStatement(
            'UPDATE webhook_health
             SET suspended_since = TIMESTAMPADD(MICROSECOND, TIMESTAMPDIFF(MICROSECOND, updated_at, :now), suspended_since),
                 updated_at = :now
             WHERE webhook_id IN (:ids)
               AND endpoint_state = :suspended
               AND suspended_since IS NOT NULL
               AND updated_at IS NOT NULL AND updated_at < :now',
            [
                'ids' => $ids,
                'now' => $now,
                'suspended' => EndpointState::Suspended->value,
            ],
            ['ids' => ArrayParameterType::BINARY]
        );
    }

    /**
     * The one write path: lock the row, let $decide compute the next row, store it, mirror the legacy
     * columns, flip the backlog and emit the lifecycle event. $decide returns null to leave the row untouched.
     *
     * @param \Closure(HealthRow): ?HealthRow $decide
     * @param WebhookActivationTrigger|null $trigger required when $decide can move the webhook into HEALTHY; on HEALTHY → HEALTHY it also resumes the held backlog, so failure counting passes none
     * @param bool|null $activeBefore webhook.active before the write that brought the caller here; a missing row is created from it instead of the column
     * @param (\Closure(EndpointState): void)|null $beforeEmit runs only when the state changed, after the backlog flip
     *
     * @return HealthChange|null the rows before and after, or null when the webhook no longer exists
     */
    private function transition(string $webhookId, \Closure $decide, ?WebhookActivationTrigger $trigger = null, ?bool $activeBefore = null, ?\Closure $beforeEmit = null): ?HealthChange
    {
        $id = Uuid::fromHexToBytes($webhookId);

        $change = RetryableTransaction::retryable($this->connection, function () use ($id, $webhookId, $decide, $trigger, $activeBefore): ?HealthChange {
            // Lock first: the upsert S-locks the webhook row and writeRow upgrades it, so two transitions would deadlock.
            $row = $this->fetchRow($webhookId, forUpdate: true);
            if ($row === null) {
                // No row yet: the webhook is what its active column says, or said before the write that brought
                // the caller here. Who switched it off is unknown, so an app may switch it back on.
                $this->connection->executeStatement(
                    'INSERT INTO webhook_health (webhook_id, endpoint_state, disabled_since, disabled_origin, created_at)
                     SELECT id,
                            IF(COALESCE(:activeBefore, active) = 1, :healthy, :disabled),
                            IF(COALESCE(:activeBefore, active) = 1, NULL, COALESCE(updated_at, created_at)),
                            IF(COALESCE(:activeBefore, active) = 1, NULL, :escalation),
                            :now
                     FROM webhook WHERE id = :id
                     ON DUPLICATE KEY UPDATE webhook_id = webhook_id',
                    [
                        'id' => $id,
                        'activeBefore' => $activeBefore === null ? null : (int) $activeBefore,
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
            // HEALTHY → HEALTHY resumes only with an activation trigger; the tick heals other stranded holds.
            if ($next->state === EndpointState::Healthy && ($row->state !== EndpointState::Healthy || $trigger !== null)) {
                $this->outboxStore->resumeHeldRows($webhookId);
            }

            return new HealthChange($row, $next);
        });

        if ($change === null || !$change->changedState()) {
            return $change;
        }

        // Pause and drop run after the commit on purpose. The new state must be visible to the gate before a
        // long flip starts, and the flip must not hold the webhook row: every new event's insert reads that
        // row under a lock.
        if ($change->to->state === EndpointState::Disabled) {
            $this->dropBacklogForWebhook($webhookId);
        } elseif ($this->entersHold($change->from->state, $change->to->state)) {
            $this->pauseDeliveriesForWebhook($webhookId);
        }

        if ($beforeEmit !== null) {
            $beforeEmit($change->to->state);
        }

        $this->emit($webhookId, $change, $trigger);

        return $change;
    }

    /**
     * The claimable backlog is held when an incident starts or deepens; SUSPENDED → DEGRADED keeps it held as is.
     */
    private function entersHold(EndpointState $from, EndpointState $to): bool
    {
        return \in_array($to, [EndpointState::Degraded, EndpointState::Suspended], true)
            && $from !== EndpointState::Suspended;
    }

    /**
     * Drops the undelivered backlog while the webhook remains DISABLED.
     */
    private function dropBacklogForWebhook(string $webhookId): void
    {
        // Lock before checking so a concurrent reactivation wins over a stale drop.
        $this->withLockedHealthState($webhookId, [EndpointState::Disabled], function () use ($webhookId): void {
            $this->outboxStore->cancelUndeliveredRows($webhookId);
        });
    }

    /**
     * Runs $work in a transaction that holds the webhook's health row lock, only while the webhook is in one of $allowed.
     * A webhook without a health row counts as HEALTHY.
     *
     * @param non-empty-list<EndpointState> $allowed
     * @param \Closure(): void $work
     */
    private function withLockedHealthState(string $webhookId, array $allowed, \Closure $work): void
    {
        RetryableTransaction::retryable($this->connection, function () use ($webhookId, $allowed, $work): void {
            $state = $this->connection->fetchOne(
                'SELECT endpoint_state FROM webhook_health WHERE webhook_id = :id FOR UPDATE',
                ['id' => Uuid::fromHexToBytes($webhookId)]
            );
            if (!\in_array(EndpointState::tryFrom($state === false ? EndpointState::Healthy->value : (string) $state), $allowed, true)) {
                return;
            }

            $work();
        });
    }

    /**
     * Every state entry emits one best-effort lifecycle event after the transition has committed.
     */
    private function emit(string $webhookId, HealthChange $change, ?WebhookActivationTrigger $trigger): void
    {
        $ref = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(app_id)) AS app_id, name, event_name FROM webhook WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($webhookId)]
        );
        $appId = \is_array($ref) && \is_string($ref['app_id']) ? $ref['app_id'] : null;
        $name = \is_array($ref) && \is_string($ref['name']) ? $ref['name'] : null;
        $eventName = \is_array($ref) && \is_string($ref['event_name']) ? $ref['event_name'] : null;

        $from = $change->from;
        $to = $change->to;
        $now = $this->clock->now();

        if ($to->state === EndpointState::Healthy) {
            \assert($trigger !== null);
            $event = new WebhookActivatedEvent(
                $webhookId,
                $appId,
                $from->state,
                $trigger,
                $name,
                $eventName,
                $now,
                $from->suspendedSince === null ? null : new \DateTimeImmutable($from->suspendedSince),
            );
        } elseif ($to->state === EndpointState::Degraded) {
            $event = new WebhookDegradedEvent($webhookId, $appId, $from->state, $name, $eventName, $now);
        } elseif ($to->state === EndpointState::Suspended) {
            \assert($to->suspensionCause !== null && $to->suspendedSince !== null);
            $event = new WebhookSuspendedEvent($webhookId, $appId, $from->state, new \DateTimeImmutable($to->suspendedSince), $to->suspensionCause, $name, $eventName, $now);
        } else {
            \assert($to->disabledOrigin !== null);
            $event = new WebhookDisabledEvent($webhookId, $appId, $from->state, $to->disabledOrigin, $name, $eventName, $now);
        }

        try {
            $this->eventDispatcher->dispatch($event);
        } catch (\Throwable $e) {
            // Lifecycle events are advisory; the committed transition is the truth.
            $this->logger->warning('Webhook lifecycle event listener failed', [
                'event' => $event::class,
                'exception' => $e::class,
            ]);
        }
    }

    private function fetchRow(string $webhookId, bool $forUpdate = false): ?HealthRow
    {
        $row = $this->connection->fetchAssociative(
            \sprintf(
                'SELECT endpoint_state, consecutive_transient_failures, consecutive_non_transient_failures,
                        degraded_cycle_count, cooldown_until, suspended_since, disabled_since, disabled_origin,
                        trial_delivery_id, suspension_started_at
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
                 wh.suspension_started_at = :suspensionStartedAt,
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
                'suspensionStartedAt' => $row->suspensionStartedAt,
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
