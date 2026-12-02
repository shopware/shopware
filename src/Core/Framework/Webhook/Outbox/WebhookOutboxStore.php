<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Outbox;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\EndpointState;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\Webhook\Outbox\WebhookOutboxStoreTest
 */
#[Package('framework')]
class WebhookOutboxStore
{
    public const CANCEL_REASON_SUSPENDED = 'endpoint_suspended';

    public const CANCEL_REASON_HELD_EXPIRED = 'held_backlog_expired';

    public const CANCEL_REASON_ORPHANED = 'webhook_deleted';

    public const DROP_REASON_DISABLED = 'webhook_disabled';

    /**
     * Held deliveries older than this are cancelled before they can be released.
     */
    public const HELD_GRACE_AGE_HOURS = 24;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    public function recordOutboxEntry(OutboxInsert $insert): ?OutboxEntry
    {
        return $this->recordOutboxEntryWithStatus($insert, WebhookEventLogDefinition::STATUS_QUEUED);
    }

    public function recordNotPermitted(string $webhookId): void
    {
        $this->insertEventLog($webhookId, Uuid::randomBytes(), WebhookEventLogDefinition::STATUS_NOT_PERMITTED, null);
    }

    public function recordHeldOutboxEntry(OutboxInsert $insert): ?OutboxEntry
    {
        return $this->recordOutboxEntryWithStatus($insert, WebhookEventLogDefinition::STATUS_PAUSED);
    }

    /**
     * Writes an inline admin-worker delivery directly as RUNNING before the HTTP call starts.
     *
     * @deprecated tag:v6.8.0 - Only used for the inline admin-worker delivery path that existed before WEBHOOKS_REWORK.
     * To be removed when the admin_worker for webhooks becomes a transport concern.
     */
    public function recordInflightOutboxEntry(OutboxInsert $insert): ?OutboxEntry
    {
        return $this->recordOutboxEntryWithStatus($insert, WebhookEventLogDefinition::STATUS_RUNNING);
    }

    /**
     * Creates the missing webhook_delivery and webhook_stream rows for a legacy
     * webhook_event_log that is still in its initial QUEUED state. No-op for any other
     * status (RUNNING / PENDING_RETRY / SUCCESS / FAILED) or if a delivery row already
     * exists.
     *
     * @deprecated tag:v6.8.0 — rollout-compat for `async` envelopes that were
     * serialized before WEBHOOKS_REWORK shipped. Remove alongside the flag-OFF path in WebhookEventMessageHandler.
     */
    public function backfillDelivery(OutboxInsert $insert): ?OutboxEntry
    {
        return RetryableTransaction::retryable($this->connection, function () use ($insert): ?OutboxEntry {
            $eventLogId = Uuid::fromHexToBytes($insert->webhookEventId);

            if ($this->hasDeliveryRow($insert->webhookEventId)) {
                return null;
            }

            $eventLogStatus = $this->connection->fetchOne(
                'SELECT delivery_status FROM webhook_event_log WHERE id = :id FOR UPDATE',
                ['id' => $eventLogId]
            );

            if ($eventLogStatus !== WebhookEventLogDefinition::STATUS_QUEUED) {
                return null;
            }

            try {
                $entry = $this->insertDeliveryAndStream($insert, $eventLogId, WebhookEventLogDefinition::STATUS_QUEUED);
            } catch (UniqueConstraintViolationException) {
                // Two workers racing the same backfill — first commit wins, drop the duplicate.
                return null;
            }

            // Backfilled rows have no dispatch-order sequence — null signals.
            $this->connection->executeStatement(
                'UPDATE webhook_event_log SET sequence = NULL WHERE id = :id',
                ['id' => $eventLogId]
            );

            return $entry;
        });
    }

    /**
     * Returns up to $budget deliveries for the given partition whose current status is in
     * $statuses and whose next_retry_at has passed (or is NULL). Ordered by webhook_delivery.id ASC.
     *
     * Ordering contract:
     *   - First-attempt deliveries (QUEUED rows; `next_retry_at` is always NULL for QUEUED
     *     because markRunning never sets it) are yielded strictly in sequence order.
     *   - Once a row is in retry (PENDING_RETRY with a future `next_retry_at`), it is skipped
     *     until due. A later QUEUED row therefore can be yielded ahead of an earlier pending
     *     retry. This is deliberate — retry-side ordering is best-effort to avoid
     *     head-of-line blocking when a single endpoint is slow. The consumer contract
     *     (`X-Shopware-Sequence`) lets receivers reconcile on their side.
     *
     * @param non-empty-list<WebhookEventLogDefinition::STATUS_QUEUED|WebhookEventLogDefinition::STATUS_PENDING_RETRY> $statuses
     *
     * @return list<OutboxEntry>
     */
    public function fetchDue(string $partitionKey, array $statuses, int $budget): array
    {
        $sql = <<<'SQL'
            SELECT d.id, d.webhook_event_log_id, d.execution_count, d.delivery_status, d.webhook_id,
                   el.serialized_webhook_message
            FROM webhook_delivery d
            JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
            WHERE d.partition_key = :pk
              AND d.delivery_status IN (:statuses) AND (d.next_retry_at IS NULL OR d.next_retry_at <= :now)
              AND el.delivery_status NOT IN (:successStatus, :failedStatus)
            ORDER BY d.id ASC
            LIMIT :budget
            SQL;

        $rows = $this->connection->fetchAllAssociative(
            $sql,
            [
                'pk' => $partitionKey,
                'now' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'budget' => max(1, $budget),
                'statuses' => $statuses,
                'successStatus' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failedStatus' => WebhookEventLogDefinition::STATUS_FAILED,
            ],
            [
                'budget' => Types::INTEGER,
                'statuses' => ArrayParameterType::STRING,
            ]
        );

        return array_map(
            static fn (array $row) => new OutboxEntry(
                webhookId: $row['webhook_id'] === null ? null : Uuid::fromBytesToHex($row['webhook_id']),
                webhookEventId: Uuid::fromBytesToHex($row['webhook_event_log_id']),
                sequence: (int) $row['id'],
                executionCount: (int) $row['execution_count'],
                deliveryStatus: (string) $row['delivery_status'],
                serializedWebhookMessage: (string) $row['serialized_webhook_message'],
            ),
            $rows
        );
    }

    public function hasDeliveryRow(string $eventLogId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => Uuid::fromHexToBytes($eventLogId)]
        );
    }

    /**
     * Transitions the delivery row to RUNNING and returns the updated entry. Returns
     * null when the transition did not happen — either the row doesn't exist, or it
     * was already RUNNING (another caller owns the delivery on this attempt). Callers
     * that get null must not deliver: the owner of the transition handles it.
     */
    public function markRunning(string $eventLogId): ?OutboxEntry
    {
        $now = $this->clock->now();
        $id = Uuid::fromHexToBytes($eventLogId);
        $nowFormatted = $now->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $affected = RetryableTransaction::retryable($this->connection, function () use ($id, $now, $nowFormatted): int {
            // EXISTS guards blue/green deployment drift: a trunk runner can flip event_log to FAILED without touching webhook_delivery.
            $affected = (int) $this->connection->executeStatement(
                'UPDATE webhook_delivery
                 SET delivery_status = :runningStatus,
                     execution_count = execution_count + 1,
                     next_retry_at = NULL,
                     last_attempt_at = :now,
                     updated_at = :now
                 WHERE webhook_event_log_id = :id
	                   AND delivery_status IN (:queuedStatus, :pendingRetryStatus)
	                   AND EXISTS (
	                       SELECT 1
	                       FROM webhook_event_log el
	                       WHERE el.id = webhook_delivery.webhook_event_log_id
	                         AND el.delivery_status NOT IN (:successStatus, :failedStatus)
	                   )',
                [
                    'runningStatus' => WebhookEventLogDefinition::STATUS_RUNNING,
                    'queuedStatus' => WebhookEventLogDefinition::STATUS_QUEUED,
                    'pendingRetryStatus' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                    'successStatus' => WebhookEventLogDefinition::STATUS_SUCCESS,
                    'failedStatus' => WebhookEventLogDefinition::STATUS_FAILED,
                    'now' => $nowFormatted,
                    'id' => $id,
                ]
            );

            if ($affected > 0) {
                $this->connection->executeStatement(
                    'UPDATE webhook_event_log SET delivery_status = :status, timestamp = :ts WHERE id = :id',
                    [
                        'status' => WebhookEventLogDefinition::STATUS_RUNNING,
                        'ts' => $now->getTimestamp(),
                        'id' => $id,
                    ]
                );
            }

            return $affected;
        });

        if ($affected === 0) {
            return null;
        }

        // Row was just updated inside the transaction; it must still exist here.
        $row = $this->connection->fetchAssociative(
            'SELECT execution_count, id, webhook_id FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => $id]
        );
        \assert($row !== false);

        return new OutboxEntry(
            webhookId: $row['webhook_id'] === null ? null : Uuid::fromBytesToHex($row['webhook_id']),
            webhookEventId: $eventLogId,
            sequence: (int) $row['id'],
            executionCount: (int) $row['execution_count'],
            deliveryStatus: WebhookEventLogDefinition::STATUS_RUNNING,
        );
    }

    public function markSuccess(OutboxEntry $entry, ?DeliveryResponse $response): bool
    {
        return $this->finishRunningAttempt($entry, WebhookEventLogDefinition::STATUS_SUCCESS, $response, deleteDelivery: true);
    }

    public function markPaused(OutboxEntry $entry, ?DeliveryResponse $response): bool
    {
        // A held row gives its attempt back, so trials do not use up its retries.
        return $this->finishRunningAttempt($entry, WebhookEventLogDefinition::STATUS_PAUSED, $response, giveAttemptBack: true);
    }

    /**
     * Schedules a retry at the given time. The caller owns delay computation;
     * the repository just persists the state.
     */
    public function markPendingRetry(OutboxEntry $entry, \DateTimeImmutable $retryAt, ?DeliveryResponse $response): bool
    {
        return $this->finishRunningAttempt($entry, WebhookEventLogDefinition::STATUS_PENDING_RETRY, $response, nextRetryAt: $retryAt);
    }

    /**
     * Resets delivery to QUEUED so the next markRunning() can claim it.
     * Used while Messenger owns the retry lifecycle (feature flag OFF).
     *
     * @deprecated tag:v6.8.0 - Only used for the Messenger-owned retry lifecycle that existed before WEBHOOKS_REWORK. Remove alongside the flag-OFF path in WebhookEventMessageHandler.
     *
     * @phpstan-ignore shopware.deprecatedMethod (called on the flag-OFF retry path; deprecation notice would pollute logs)
     */
    public function resetForRetry(OutboxEntry $entry, ?DeliveryResponse $response): bool
    {
        return $this->finishRunningAttempt($entry, WebhookEventLogDefinition::STATUS_QUEUED, $response);
    }

    public function markFailed(OutboxEntry $entry, ?DeliveryResponse $response): bool
    {
        return $this->finishRunningAttempt($entry, WebhookEventLogDefinition::STATUS_FAILED, $response, deleteDelivery: true);
    }

    /**
     * Called when the retry budget is exhausted on a pre-rework envelope (no partition key).
     * Always marks the event failed and deletes the delivery row — pre-rework messages have
     * no other worker that could still be handling them.
     *
     * @deprecated tag:v6.8.0 — pre-rework envelopes are drained once WEBHOOKS_REWORK is
     * permanent. Remove with the flag.
     */
    public function markLegacyFailedAfterRetryExhausted(string $eventLogId): bool
    {
        return RetryableTransaction::retryable(
            $this->connection,
            fn (): bool => $this->markFailedAfterRetryExhausted($eventLogId)
        );
    }

    /**
     * Called when the retry budget is exhausted on a rework-shape envelope during a rolling
     * deploy. Marks the event failed only if no other worker is currently delivering or has
     * a retry scheduled — otherwise leaves the row untouched so the other worker can finish.
     *
     * @deprecated tag:v6.8.0 — only used during the rollout window. Once WEBHOOKS_REWORK is
     * permanent, the subscriber early-returns and this method is unreachable. Remove with the flag.
     */
    public function markFailedAfterRetryExhaustedIfIdle(string $eventLogId): bool
    {
        return RetryableTransaction::retryable($this->connection, function () use ($eventLogId): bool {
            $id = Uuid::fromHexToBytes($eventLogId);

            $delivery = $this->connection->fetchAssociative(
                'SELECT delivery_status, next_retry_at FROM webhook_delivery WHERE webhook_event_log_id = :id FOR UPDATE',
                ['id' => $id]
            );

            if ($delivery !== false) {
                $deliveryStatus = (string) $delivery['delivery_status'];
                $nextRetryAt = $delivery['next_retry_at'];

                // Another worker is mid-flight on this delivery. Leave it alone.
                // @deprecated tag:v6.8.0 — remove with the flag.
                if ($deliveryStatus === WebhookEventLogDefinition::STATUS_RUNNING) {
                    return false;
                }

                // Another worker has already scheduled the next retry. Don't cancel it.
                // @deprecated tag:v6.8.0 — remove with the flag.
                if ($deliveryStatus === WebhookEventLogDefinition::STATUS_PENDING_RETRY
                    && $nextRetryAt !== null
                    && $nextRetryAt > $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT)
                ) {
                    return false;
                }
            }

            return $this->markFailedAfterRetryExhausted($eventLogId);
        });
    }

    public function markUndeliverableFetchedEntryFailed(OutboxEntry $entry): bool
    {
        return RetryableTransaction::retryable($this->connection, function () use ($entry): bool {
            $ownsFetchedEntry = (bool) $this->connection->fetchOne(
                'SELECT 1
                 FROM webhook_delivery
                 WHERE webhook_event_log_id = :id
                   AND id = :sequence
                   AND execution_count = :executionCount
                   AND delivery_status IN (:queuedStatus, :pendingRetryStatus)
                 FOR UPDATE',
                [
                    'id' => Uuid::fromHexToBytes($entry->webhookEventId),
                    'sequence' => $entry->sequence,
                    'executionCount' => $entry->executionCount,
                    'queuedStatus' => WebhookEventLogDefinition::STATUS_QUEUED,
                    'pendingRetryStatus' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                ],
                [
                    'sequence' => Types::INTEGER,
                    'executionCount' => Types::INTEGER,
                ]
            );

            if (!$ownsFetchedEntry) {
                return false;
            }

            $markedFailed = $this->updateEventLog($entry->webhookEventId, WebhookEventLogDefinition::STATUS_FAILED, null);
            $this->deleteDelivery($entry->webhookEventId);

            return $markedFailed;
        });
    }

    /**
     * Resets RUNNING rows in the partition with `last_attempt_at` older than
     * `$staleAfterSeconds` back to PENDING_RETRY, except for DEGRADED webhooks, whose rows are held again, and
     * SUSPENDED and DISABLED webhooks, whose rows are cancelled. Return value is the multi-table affected count of the
     * PENDING_RETRY reset; assertions should check row state, not the count.
     */
    public function resetRunningForPartition(string $partitionKey, int $staleAfterSeconds): int
    {
        $now = $this->clock->now();
        $nowFormatted = $now->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $cutoff = $now->modify(\sprintf('-%d seconds', $staleAfterSeconds))->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        // Multi-table UPDATE acquires locks on both webhook_delivery and webhook_event_log;
        // the terminal writers (markSuccess / markFailed / markPendingRetry) lock the same
        // pair via two separate statements. A deadlock between the two paths is plausible
        // under InnoDB depending on the optimizer plan. Wrap in RetryableTransaction so
        // InnoDB aborts are retried in-place instead of bubbling into the receiver's
        // consecutive-deadlock fuse.
        return RetryableTransaction::retryable($this->connection, function () use ($partitionKey, $nowFormatted, $now, $cutoff): int {
            $stale = [
                'pk' => $partitionKey,
                'running' => WebhookEventLogDefinition::STATUS_RUNNING,
                'cutoff' => $cutoff,
            ];

            // Narrow before locking to avoid pinning unrelated health rows.
            /** @var list<string> $suspectedIds */
            $suspectedIds = $this->connection->fetchFirstColumn(
                'SELECT DISTINCT wh.webhook_id
                 FROM webhook_delivery d
                 JOIN webhook_health wh ON wh.webhook_id = d.webhook_id
                 WHERE d.partition_key = :pk AND d.delivery_status = :running
                   AND d.last_attempt_at <= :cutoff AND wh.endpoint_state IN (:states)',
                [...$stale, 'states' => [EndpointState::Degraded->value, EndpointState::Suspended->value, EndpointState::Disabled->value]],
                ['states' => ArrayParameterType::STRING]
            );

            $lockedStates = [];
            if ($suspectedIds !== []) {
                // Recheck under the health lock so a concurrent recovery wins.
                /** @var list<array{webhook_id: string, endpoint_state: string}> $lockedStates */
                $lockedStates = $this->connection->fetchAllAssociative(
                    'SELECT webhook_id, endpoint_state FROM webhook_health WHERE webhook_id IN (:ids) FOR UPDATE',
                    ['ids' => $suspectedIds],
                    ['ids' => ArrayParameterType::BINARY]
                );
            }

            $lockedIdsIn = static fn (EndpointState $state): array => array_column(
                array_filter($lockedStates, static fn (array $row): bool => $row['endpoint_state'] === $state->value),
                'webhook_id'
            );

            $degradedIds = $lockedIdsIn(EndpointState::Degraded);
            if ($degradedIds !== []) {
                $this->connection->executeStatement(
                    'UPDATE webhook_delivery d
                     JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
                     SET d.delivery_status = :paused,
                         d.updated_at = :now,
                         el.delivery_status = :paused,
                         el.timestamp = :ts
                     WHERE d.partition_key = :pk AND d.delivery_status = :running
                       AND d.last_attempt_at <= :cutoff AND d.webhook_id IN (:ids)
                       AND el.delivery_status NOT IN (:successStatus, :failedStatus)',
                    [
                        ...$stale,
                        'ids' => $degradedIds,
                        'paused' => WebhookEventLogDefinition::STATUS_PAUSED,
                        'now' => $nowFormatted,
                        'ts' => $now->getTimestamp(),
                        'successStatus' => WebhookEventLogDefinition::STATUS_SUCCESS,
                        'failedStatus' => WebhookEventLogDefinition::STATUS_FAILED,
                    ],
                    ['ids' => ArrayParameterType::BINARY]
                );
            }

            $suspendedIds = $lockedIdsIn(EndpointState::Suspended);
            if ($suspendedIds !== []) {
                $this->cancelDeliveries(
                    'd.partition_key = :pk AND d.delivery_status = :running AND d.last_attempt_at <= :cutoff AND d.webhook_id IN (:ids)',
                    [...$stale, 'ids' => $suspendedIds],
                    self::CANCEL_REASON_SUSPENDED,
                    ['ids' => ArrayParameterType::BINARY]
                );
            }

            $disabledIds = $lockedIdsIn(EndpointState::Disabled);
            if ($disabledIds !== []) {
                $this->cancelDeliveries(
                    'd.partition_key = :pk AND d.delivery_status = :running AND d.last_attempt_at <= :cutoff AND d.webhook_id IN (:ids)',
                    [...$stale, 'ids' => $disabledIds],
                    self::DROP_REASON_DISABLED,
                    ['ids' => ArrayParameterType::BINARY]
                );
            }

            return (int) $this->connection->executeStatement(
                'UPDATE webhook_delivery d
                 JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
                 SET d.delivery_status = :new,
                     d.next_retry_at   = :now,
                     d.updated_at      = :now,
                     el.delivery_status = :new,
                     el.timestamp       = :ts
	                 WHERE d.partition_key = :pk
	                   AND d.delivery_status = :old
	                   AND d.last_attempt_at <= :cutoff
	                   AND el.delivery_status NOT IN (:successStatus, :failedStatus)',
                [
                    'old' => WebhookEventLogDefinition::STATUS_RUNNING,
                    'new' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                    'now' => $nowFormatted,
                    'ts' => $now->getTimestamp(),
                    'pk' => $partitionKey,
                    'cutoff' => $cutoff,
                    'successStatus' => WebhookEventLogDefinition::STATUS_SUCCESS,
                    'failedStatus' => WebhookEventLogDefinition::STATUS_FAILED,
                ]
            );
        });
    }

    /**
     * Holds the webhook's deliverable rows. Updates both status mirrors atomically so no row remains claimable
     * mid-transition. Runs in the caller's transaction.
     */
    public function holdDeliverableRows(string $webhookId): void
    {
        $this->flipDeliveryStatus(
            'd.webhook_id = :id AND d.delivery_status IN (:queued, :pendingRetry)',
            [
                'id' => Uuid::fromHexToBytes($webhookId),
                'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
            ],
            WebhookEventLogDefinition::STATUS_PAUSED
        );
    }

    /**
     * Cancels expired holds, then atomically resumes the rest to preserve claim order. Runs in the caller's
     * transaction.
     */
    public function resumeHeldRows(string $webhookId): void
    {
        $this->cancelAgedHeldRows($webhookId);

        $this->flipDeliveryStatus(
            'd.webhook_id = :id AND d.delivery_status = :paused',
            ['id' => Uuid::fromHexToBytes($webhookId), 'paused' => WebhookEventLogDefinition::STATUS_PAUSED],
            WebhookEventLogDefinition::STATUS_PENDING_RETRY
        );
    }

    /**
     * Cancels expired holds, then releases the oldest remaining row as the only trial. Runs in the
     * caller's transaction.
     *
     * @return int|null the released delivery row's id, or null when nothing was held
     */
    public function releaseOneTrial(string $webhookId): ?int
    {
        $this->cancelAgedHeldRows($webhookId);

        $deliveryId = $this->connection->fetchOne(
            'SELECT d.id
             FROM webhook_delivery d
             JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
             WHERE d.webhook_id = :id AND d.delivery_status = :paused
               AND el.delivery_status NOT IN (:success, :failed)
             ORDER BY d.id ASC
             LIMIT 1
             FOR UPDATE',
            [
                'id' => Uuid::fromHexToBytes($webhookId),
                'paused' => WebhookEventLogDefinition::STATUS_PAUSED,
                'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failed' => WebhookEventLogDefinition::STATUS_FAILED,
            ]
        );

        if ($deliveryId === false) {
            return null;
        }

        $this->flipDeliveryStatus('d.id = :deliveryId', ['deliveryId' => $deliveryId], WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        return (int) $deliveryId;
    }

    /**
     * Cancels every undelivered row of the webhook. Runs in the caller's transaction.
     */
    public function cancelUndeliveredRows(string $webhookId): void
    {
        $this->cancelDeliveries(
            'd.webhook_id = :id AND d.delivery_status IN (:queued, :pendingRetry, :paused, :running)',
            [
                'id' => Uuid::fromHexToBytes($webhookId),
                'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                'paused' => WebhookEventLogDefinition::STATUS_PAUSED,
                'running' => WebhookEventLogDefinition::STATUS_RUNNING,
            ],
            self::DROP_REASON_DISABLED
        );
    }

    /**
     * Keeps one claimable trial among the webhook's deliverable rows, or none if one is already running, and cancels
     * the rest. A row whose event-log entry is already finished is never kept. Runs in the caller's transaction.
     */
    public function cancelSurplusDeliverableRows(string $webhookId): void
    {
        $id = Uuid::fromHexToBytes($webhookId);

        $hasRunning = (bool) $this->connection->fetchOne(
            'SELECT 1 FROM webhook_delivery d
             JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
             WHERE d.webhook_id = :id AND d.delivery_status = :running
               AND el.delivery_status NOT IN (:success, :failed)
             LIMIT 1 FOR UPDATE',
            [
                'id' => $id,
                'running' => WebhookEventLogDefinition::STATUS_RUNNING,
                'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failed' => WebhookEventLogDefinition::STATUS_FAILED,
            ]
        );

        $keepId = null;
        if (!$hasRunning) {
            $oldest = $this->connection->fetchOne(
                'SELECT d.id FROM webhook_delivery d
                 JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
                 WHERE d.webhook_id = :id AND d.delivery_status IN (:queued, :pendingRetry)
                   AND el.delivery_status NOT IN (:success, :failed)
                 ORDER BY d.id ASC LIMIT 1 FOR UPDATE',
                [
                    'id' => $id,
                    'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                    'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                    'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
                    'failed' => WebhookEventLogDefinition::STATUS_FAILED,
                ]
            );
            $keepId = $oldest === false ? null : (int) $oldest;
        }

        $keepClause = $keepId !== null ? ' AND d.id <> :keepId' : '';
        $keepParam = $keepId !== null ? ['keepId' => $keepId] : [];

        $this->cancelDeliveries(
            'd.webhook_id = :id AND d.delivery_status IN (:queued, :pendingRetry)' . $keepClause,
            [
                'id' => $id,
                'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                ...$keepParam,
            ],
            self::CANCEL_REASON_SUSPENDED
        );
    }

    /**
     * ON DELETE SET NULL leaves held rows unroutable; update and delete them atomically.
     */
    public function cancelOrphanedHeldRows(): void
    {
        RetryableTransaction::retryable($this->connection, function (): void {
            $this->cancelDeliveries(
                'd.webhook_id IS NULL AND d.delivery_status = :paused',
                ['paused' => WebhookEventLogDefinition::STATUS_PAUSED],
                self::CANCEL_REASON_ORPHANED
            );
        });
    }

    /**
     * Excludes outbox rows already completed by a legacy worker during a rolling deployment.
     */
    public function hasClaimableOrRunningRows(string $webhookId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM webhook_delivery d
             JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
             WHERE d.webhook_id = :id
               AND d.delivery_status IN (:queued, :pendingRetry, :running)
               AND el.delivery_status NOT IN (:success, :failed)
             LIMIT 1',
            [
                'id' => Uuid::fromHexToBytes($webhookId),
                'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                'running' => WebhookEventLogDefinition::STATUS_RUNNING,
                'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failed' => WebhookEventLogDefinition::STATUS_FAILED,
            ]
        );
    }

    /**
     * Whether a row runs or a deliverable row is due now. Excludes outbox rows already completed by a legacy worker.
     */
    public function hasDueOrRunningRows(string $webhookId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM webhook_delivery d
             JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
             WHERE d.webhook_id = :id
               AND (
                   d.delivery_status IN (:queued, :running)
                   OR (d.delivery_status = :pendingRetry AND (d.next_retry_at IS NULL OR d.next_retry_at <= :now))
               )
               AND el.delivery_status NOT IN (:success, :failed)
             LIMIT 1',
            [
                'id' => Uuid::fromHexToBytes($webhookId),
                'queued' => WebhookEventLogDefinition::STATUS_QUEUED,
                'running' => WebhookEventLogDefinition::STATUS_RUNNING,
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                'now' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failed' => WebhookEventLogDefinition::STATUS_FAILED,
            ]
        );
    }

    /**
     * Makes the oldest deliverable row whose retry is not due yet due now; nothing else of the row changes. The
     * caller owns the transaction and health-row lock.
     *
     * @return int|null the row's id, or null when no row waits for its retry
     */
    public function pullForwardOldestWaitingRow(string $webhookId): ?int
    {
        $now = $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $deliveryId = $this->connection->fetchOne(
            'SELECT d.id
             FROM webhook_delivery d
             JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
             WHERE d.webhook_id = :id AND d.delivery_status = :pendingRetry AND d.next_retry_at > :now
               AND el.delivery_status NOT IN (:success, :failed)
             ORDER BY d.id ASC
             LIMIT 1
             FOR UPDATE',
            [
                'id' => Uuid::fromHexToBytes($webhookId),
                'pendingRetry' => WebhookEventLogDefinition::STATUS_PENDING_RETRY,
                'now' => $now,
                'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failed' => WebhookEventLogDefinition::STATUS_FAILED,
            ]
        );

        if ($deliveryId === false) {
            return null;
        }

        $this->connection->executeStatement(
            'UPDATE webhook_delivery SET next_retry_at = :now WHERE id = :deliveryId',
            ['now' => $now, 'deliveryId' => $deliveryId]
        );

        return (int) $deliveryId;
    }

    /**
     * Transaction ownership stays with callers to preserve the health-to-delivery lock order.
     */
    public function ownsRunningAttempt(OutboxEntry $entry): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1
             FROM webhook_delivery
             WHERE webhook_event_log_id = :id
               AND id = :sequence
               AND execution_count = :executionCount
               AND delivery_status = :status
             FOR UPDATE',
            [
                'id' => Uuid::fromHexToBytes($entry->webhookEventId),
                'sequence' => $entry->sequence,
                'executionCount' => $entry->executionCount,
                'status' => WebhookEventLogDefinition::STATUS_RUNNING,
            ],
            [
                'sequence' => Types::INTEGER,
                'executionCount' => Types::INTEGER,
            ]
        );
    }

    /**
     * Moves the matching non-terminal deliveries and their event-log rows to $status together. A row moved to
     * PENDING_RETRY is due at once.
     *
     * @param array<string, mixed> $params parameters referenced by $deliveryPredicate
     */
    private function flipDeliveryStatus(string $deliveryPredicate, array $params, string $status): void
    {
        $now = $this->clock->now();
        $dueNow = $status === WebhookEventLogDefinition::STATUS_PENDING_RETRY ? 'd.next_retry_at = :now,' : '';

        $this->connection->executeStatement(
            \sprintf(
                'UPDATE webhook_delivery d
                 JOIN webhook_event_log el ON el.id = d.webhook_event_log_id
                 SET d.delivery_status = :status,
                     %s
                     d.updated_at = :now,
                     el.delivery_status = :status,
                     el.timestamp = :ts
                 WHERE %s
                   AND el.delivery_status NOT IN (:success, :failed)',
                $dueNow,
                $deliveryPredicate
            ),
            [
                ...$params,
                'status' => $status,
                'now' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'ts' => $now->getTimestamp(),
                'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failed' => WebhookEventLogDefinition::STATUS_FAILED,
            ]
        );
    }

    /**
     * Cancels the webhook's held rows older than the grace window, in the caller's transaction.
     */
    private function cancelAgedHeldRows(string $webhookId): void
    {
        $now = $this->clock->now();
        $cutoff = $now
            ->modify(\sprintf('-%d hours', self::HELD_GRACE_AGE_HOURS))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $id = Uuid::fromHexToBytes($webhookId);

        $this->cancelDeliveries(
            'd.webhook_id = :id AND d.delivery_status = :paused AND d.created_at < :cutoff',
            [
                'id' => $id,
                'paused' => WebhookEventLogDefinition::STATUS_PAUSED,
                'cutoff' => $cutoff,
            ],
            self::CANCEL_REASON_HELD_EXPIRED
        );
    }

    /**
     * Cancels the deliveries matching $deliveryPredicate: their event-log rows become FAILED with
     * $reason and keep their payload so a replay can pick them up, then the delivery rows go.
     *
     * @param array<string, mixed> $params parameters referenced by $deliveryPredicate
     * @param array<string, ArrayParameterType> $types parameter types for $params
     */
    private function cancelDeliveries(string $deliveryPredicate, array $params, string $reason, array $types = []): void
    {
        $this->connection->executeStatement(
            \sprintf(
                'UPDATE webhook_event_log el
                 JOIN webhook_delivery d ON d.webhook_event_log_id = el.id
                 SET el.delivery_status = :failed, el.failure_reason = :reason, el.timestamp = :ts
                 WHERE %s
                   AND el.delivery_status NOT IN (:success, :failed)',
                $deliveryPredicate
            ),
            [
                ...$params,
                'failed' => WebhookEventLogDefinition::STATUS_FAILED,
                'reason' => $reason,
                'ts' => $this->clock->now()->getTimestamp(),
                'success' => WebhookEventLogDefinition::STATUS_SUCCESS,
            ],
            $types
        );

        $this->connection->executeStatement(
            \sprintf('DELETE d FROM webhook_delivery d WHERE %s', $deliveryPredicate),
            $params,
            $types
        );
    }

    /**
     * @param WebhookEventLogDefinition::STATUS_QUEUED|WebhookEventLogDefinition::STATUS_RUNNING|WebhookEventLogDefinition::STATUS_PAUSED $initialStatus
     */
    private function recordOutboxEntryWithStatus(OutboxInsert $insert, string $initialStatus): ?OutboxEntry
    {
        // an old message before the rework, would have only an event_log record. We need to handle that gracefully.
        return RetryableTransaction::retryable($this->connection, function () use ($insert, $initialStatus): ?OutboxEntry {
            $eventLogId = Uuid::fromHexToBytes($insert->webhookEventId);

            try {
                $inserted = $this->insertEventLog($insert->webhookId, $eventLogId, $initialStatus, $insert->serializedMessage);
            } catch (UniqueConstraintViolationException) {
                return null;
            }

            if (!$inserted) {
                return null;
            }

            return $this->insertDeliveryAndStream($insert, $eventLogId, $initialStatus);
        });
    }

    private function insertDeliveryAndStream(OutboxInsert $insert, string $eventLogId, string $initialStatus): OutboxEntry
    {
        $now = $this->clock->now();
        $nowFormatted = $now->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $isRunning = $initialStatus === WebhookEventLogDefinition::STATUS_RUNNING;
        $executionCount = $isRunning ? 1 : 0;

        $webhookId = $this->connection->fetchOne(
            'SELECT id FROM webhook WHERE id = :webhookId',
            ['webhookId' => Uuid::fromHexToBytes($insert->webhookId)]
        );

        $this->connection->insert('webhook_delivery', [
            'webhook_event_log_id' => $eventLogId,
            'webhook_id' => $webhookId === false ? null : $webhookId,
            'partition_key' => $insert->partitionKey,
            'delivery_status' => $initialStatus,
            'execution_count' => $executionCount,
            'last_attempt_at' => $isRunning ? $nowFormatted : null,
            'created_at' => $nowFormatted,
        ]);

        $sequence = (int) $this->connection->lastInsertId();

        $this->connection->executeStatement(
            'UPDATE webhook_event_log SET sequence = :sequence WHERE id = :id',
            ['sequence' => $sequence, 'id' => $eventLogId]
        );

        // Restart the stream's cleanup grace window on every delivery write.
        $this->connection->executeStatement(
            'INSERT INTO webhook_stream (id, partition_key, created_at) VALUES (:id, :pk, :now)
             ON DUPLICATE KEY UPDATE created_at = :now',
            [
                'id' => Uuid::randomBytes(),
                'pk' => $insert->partitionKey,
                'now' => $nowFormatted,
            ]
        );

        return new OutboxEntry(
            webhookId: $webhookId === false ? null : Uuid::fromBytesToHex($webhookId),
            webhookEventId: $insert->webhookEventId,
            sequence: $sequence,
            executionCount: $executionCount,
            deliveryStatus: $initialStatus,
        );
    }

    /**
     * CAS-guarded event-log update: never rolls back a terminal status. A later reject
     * or retry write that races a concurrent markSuccess / markFailed must not overwrite
     * the winner's outcome.
     */
    private function updateEventLog(string $eventLogId, string $status, ?DeliveryResponse $response): bool
    {
        $id = Uuid::fromHexToBytes($eventLogId);

        if ($response === null) {
            $affected = (int) $this->connection->executeStatement(
                'UPDATE webhook_event_log
                 SET delivery_status = :status
                 WHERE id = :id
                   AND delivery_status NOT IN (:successStatus, :failedStatus)',
                [
                    'status' => $status,
                    'id' => $id,
                    'successStatus' => WebhookEventLogDefinition::STATUS_SUCCESS,
                    'failedStatus' => WebhookEventLogDefinition::STATUS_FAILED,
                ]
            );

            return $affected > 0;
        }

        $affected = (int) $this->connection->executeStatement(
            'UPDATE webhook_event_log
             SET delivery_status = :status,
                 request_content = :requestContent,
                 processing_time = :processingTime,
                 response_content = :responseContent,
                 response_status_code = :responseStatusCode,
                 response_reason_phrase = :responseReasonPhrase
             WHERE id = :id
               AND delivery_status NOT IN (:successStatus, :failedStatus)',
            [
                'status' => $status,
                'requestContent' => $response->requestContent,
                'processingTime' => $response->processingTimeSeconds,
                'responseContent' => $response->responseContent,
                'responseStatusCode' => $response->responseStatusCode,
                'responseReasonPhrase' => $response->responseReasonPhrase,
                'id' => $id,
                'successStatus' => WebhookEventLogDefinition::STATUS_SUCCESS,
                'failedStatus' => WebhookEventLogDefinition::STATUS_FAILED,
            ]
        );

        return $affected > 0;
    }

    private function finishRunningAttempt(
        OutboxEntry $entry,
        string $status,
        ?DeliveryResponse $response,
        ?\DateTimeImmutable $nextRetryAt = null,
        bool $giveAttemptBack = false,
        bool $deleteDelivery = false,
    ): bool {
        return RetryableTransaction::retryable($this->connection, function () use ($entry, $status, $response, $nextRetryAt, $giveAttemptBack, $deleteDelivery): bool {
            if (!$this->ownsRunningAttempt($entry)) {
                return false;
            }

            $this->updateEventLog($entry->webhookEventId, $status, $response);

            if ($deleteDelivery) {
                $this->deleteDelivery($entry->webhookEventId);

                return true;
            }

            $set = 'delivery_status = :status, updated_at = :now';
            $params = [
                'status' => $status,
                'now' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'id' => Uuid::fromHexToBytes($entry->webhookEventId),
            ];

            if ($nextRetryAt !== null) {
                $set .= ', next_retry_at = :nextRetryAt';
                $params['nextRetryAt'] = $nextRetryAt->format(Defaults::STORAGE_DATE_TIME_FORMAT);
            }

            if ($giveAttemptBack) {
                $set .= ', execution_count = GREATEST(execution_count, 1) - 1';
            }

            $this->connection->executeStatement(
                'UPDATE webhook_delivery SET ' . $set . ' WHERE webhook_event_log_id = :id',
                $params
            );

            return true;
        });
    }

    private function deleteDelivery(string $eventLogId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => Uuid::fromHexToBytes($eventLogId)]
        );
    }

    private function markFailedAfterRetryExhausted(string $eventLogId): bool
    {
        $markedFailed = $this->updateEventLog($eventLogId, WebhookEventLogDefinition::STATUS_FAILED, null);
        $this->deleteDelivery($eventLogId);

        return $markedFailed;
    }

    private function insertEventLog(string $webhookId, string $eventLogId, string $status, ?string $serializedMessage): bool
    {
        $createdAt = $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $affected = $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO webhook_event_log (
                    id, app_name, delivery_status, webhook_name, event_name,
                    app_version, url, only_live_version, created_at,
                    serialized_webhook_message, webhook_id
                )
                SELECT
                    :id, a.name, :status, w.name, w.event_name,
                    a.version, w.url, w.only_live_version, :createdAt,
                    :serializedMessage, w.id
                FROM webhook w
                LEFT JOIN app a ON (a.id = w.app_id)
                WHERE w.id = :webhookId
            SQL,
            [
                'id' => $eventLogId,
                'status' => $status,
                'createdAt' => $createdAt,
                'serializedMessage' => $serializedMessage,
                'webhookId' => Uuid::fromHexToBytes($webhookId),
            ]
        );

        return $affected > 0;
    }
}
