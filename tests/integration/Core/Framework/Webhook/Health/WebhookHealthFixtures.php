<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Shopware\Core\Checkout\Customer\Event\CustomerBeforeLoginEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Message\WebhookEventMessage;
use Shopware\Core\Framework\Webhook\Outbox\OutboxEntry;

/**
 * Rows and assertions shared by the endpoint-health integration tests.
 *
 * The using class provides `$ids` (IdsCollection), `$connection` (Connection) and `$outboxStore` (WebhookOutboxStore),
 * and says what "now" is, so rows of a mock-clock test are never stamped with the wall clock.
 * Timestamps are storage-format strings; pass every `seedHealth()` argument after `$state` by name.
 *
 * @internal
 */
trait WebhookHealthFixtures
{
    private const FIXTURE_URL = 'https://endpoint.example.com/hook';

    abstract protected function fixtureNow(): string;

    private static function storageTime(string $modifier): string
    {
        return (new \DateTimeImmutable($modifier))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function seedWebhook(string $key, bool $active = true, int $errorCount = 0, ?string $appId = null): void
    {
        $this->connection->insert('webhook', [
            'id' => $this->ids->getBytes($key),
            'name' => $key,
            'event_name' => CustomerBeforeLoginEvent::EVENT_NAME,
            'url' => self::FIXTURE_URL,
            'app_id' => $appId === null ? null : Uuid::fromHexToBytes($appId),
            'active' => (int) $active,
            'error_count' => $errorCount,
            'created_at' => $this->fixtureNow(),
        ]);
    }

    private function seedHealth(
        string $key,
        EndpointState $state,
        int $ctf = 0,
        int $cnf = 0,
        int $cycle = 0,
        ?string $cooldownUntil = null,
        ?string $suspendedSince = null,
        ?string $disabledSince = null,
        ?DisabledOrigin $disabledOrigin = null,
    ): void {
        $this->connection->insert('webhook_health', [
            'webhook_id' => $this->ids->getBytes($key),
            'endpoint_state' => $state->value,
            'consecutive_transient_failures' => $ctf,
            'consecutive_non_transient_failures' => $cnf,
            'degraded_cycle_count' => $cycle,
            'cooldown_until' => $cooldownUntil,
            'suspended_since' => $suspendedSince,
            'disabled_since' => $disabledSince,
            'disabled_origin' => $disabledOrigin?->value,
            'created_at' => $this->fixtureNow(),
        ]);
    }

    private function createDelivery(
        string $eventKey,
        string $webhookKey,
        string $deliveryStatus,
        ?string $createdAt = null,
        int $previousAttempts = 0,
        ?string $lastAttemptAt = null,
    ): void {
        $createdAt ??= $this->fixtureNow();

        $this->connection->insert('webhook_event_log', [
            'id' => $this->ids->getBytes($eventKey),
            'delivery_status' => $deliveryStatus,
            'webhook_name' => $webhookKey,
            'event_name' => CustomerBeforeLoginEvent::EVENT_NAME,
            'url' => self::FIXTURE_URL,
            'created_at' => $createdAt,
        ]);

        $this->connection->insert('webhook_delivery', [
            'webhook_event_log_id' => $this->ids->getBytes($eventKey),
            'webhook_id' => $this->ids->getBytes($webhookKey),
            'partition_key' => Hasher::hashBinary(WebhookEventMessage::DEFAULT_PARTITION_KEY, 'xxh128'),
            'delivery_status' => $deliveryStatus,
            'execution_count' => $previousAttempts,
            'last_attempt_at' => $lastAttemptAt,
            'created_at' => $createdAt,
        ]);
    }

    private function claimRunningEntry(string $eventKey): OutboxEntry
    {
        $entry = $this->outboxStore->markRunning($this->ids->get($eventKey));
        static::assertNotNull($entry, 'the seeded row must be claimable for the worker');

        return $entry;
    }

    private function markReleasedTrial(string $webhookKey, string $eventKey): void
    {
        $this->connection->executeStatement(
            'UPDATE webhook_health
             SET trial_delivery_id = (SELECT id FROM webhook_delivery WHERE webhook_event_log_id = :eventId)
             WHERE webhook_id = :webhookId',
            ['eventId' => $this->ids->getBytes($eventKey), 'webhookId' => $this->ids->getBytes($webhookKey)]
        );
    }

    private function fetchTrialDeliveryId(string $key): ?int
    {
        $value = $this->fetchHealthColumn($key, 'trial_delivery_id');

        return $value === null ? null : (int) $value;
    }

    private function fetchDeliveryId(string $eventKey): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT id FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => $this->ids->getBytes($eventKey)]
        );
    }

    private function setNextRetryAt(string $eventKey, string $at): void
    {
        $this->connection->executeStatement(
            'UPDATE webhook_delivery SET next_retry_at = :at WHERE webhook_event_log_id = :id',
            ['at' => $at, 'id' => $this->ids->getBytes($eventKey)]
        );
    }

    private function fetchNextRetryAt(string $eventKey): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT next_retry_at FROM webhook_delivery WHERE webhook_event_log_id = :id',
            ['id' => $this->ids->getBytes($eventKey)]
        );

        return \is_string($value) ? $value : null;
    }

    private function fetchHealthColumn(string $key, string $column): ?string
    {
        $value = $this->connection->fetchOne(
            \sprintf('SELECT %s FROM webhook_health WHERE webhook_id = :id', $column),
            ['id' => $this->ids->getBytes($key)]
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    private function fetchCtf(string $key): int
    {
        return (int) $this->fetchHealthColumn($key, 'consecutive_transient_failures');
    }

    private function fetchCnf(string $key): int
    {
        return (int) $this->fetchHealthColumn($key, 'consecutive_non_transient_failures');
    }

    private function fetchCycle(string $key): int
    {
        return (int) $this->fetchHealthColumn($key, 'degraded_cycle_count');
    }

    private function fetchActive(string $key): bool
    {
        return (bool) $this->connection->fetchOne('SELECT active FROM webhook WHERE id = :id', ['id' => $this->ids->getBytes($key)]);
    }

    private function fetchErrorCount(string $key): int
    {
        return (int) $this->connection->fetchOne('SELECT error_count FROM webhook WHERE id = :id', ['id' => $this->ids->getBytes($key)]);
    }

    private function assertState(string $key, EndpointState $expected, string $message = ''): void
    {
        static::assertSame($expected->value, $this->fetchHealthColumn($key, 'endpoint_state'), $message);
    }

    private function assertDeliveryStatus(string $eventKey, string $expectedStatus): void
    {
        static::assertSame(
            $expectedStatus,
            $this->connection->fetchOne(
                'SELECT delivery_status FROM webhook_delivery WHERE webhook_event_log_id = :id',
                ['id' => $this->ids->getBytes($eventKey)]
            ),
            'webhook_delivery status'
        );
    }

    private function assertEventLogStatus(string $eventKey, string $expectedStatus): void
    {
        static::assertSame(
            $expectedStatus,
            $this->connection->fetchOne(
                'SELECT delivery_status FROM webhook_event_log WHERE id = :id',
                ['id' => $this->ids->getBytes($eventKey)]
            ),
            'webhook_event_log status'
        );
    }

    private function assertFailureReason(string $eventKey, string $expectedReason): void
    {
        static::assertSame(
            $expectedReason,
            $this->connection->fetchOne('SELECT failure_reason FROM webhook_event_log WHERE id = :id', ['id' => $this->ids->getBytes($eventKey)])
        );
    }

    private function assertDeliveryDeleted(string $eventKey): void
    {
        static::assertFalse(
            $this->connection->fetchOne('SELECT 1 FROM webhook_delivery WHERE webhook_event_log_id = :id', ['id' => $this->ids->getBytes($eventKey)]),
            'Expected delivery row to be deleted'
        );
    }
}
