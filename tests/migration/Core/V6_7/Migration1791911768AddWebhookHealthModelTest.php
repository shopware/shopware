<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1791911768AddWebhookHealthModel;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1791911768AddWebhookHealthModel::class)]
class Migration1791911768AddWebhookHealthModelTest extends TestCase
{
    private Connection $connection;

    /**
     * @var list<string>
     */
    private array $createdWebhookIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = KernelLifecycleManager::getConnection();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdWebhookIds as $id) {
            $this->connection->delete('webhook', ['id' => $id]);
        }

        parent::tearDown();
    }

    public function testWritesNoHealthRowForExistingWebhooks(): void
    {
        $inactive = $this->insertWebhook(active: 0, errorCount: 0);
        $failing = $this->insertWebhook(active: 1, errorCount: 9);
        $healthy = $this->insertWebhook(active: 1, errorCount: 0);

        $this->migrate();

        static::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM webhook_health WHERE webhook_id IN (:ids)',
                ['ids' => [$inactive, $failing, $healthy]],
                ['ids' => ArrayParameterType::BINARY]
            ),
            'a health row is created from webhook.active on the first health write, not by the migration'
        );
    }

    public function testRerunPreservesExistingRows(): void
    {
        $existing = $this->insertWebhook(active: 1, errorCount: 0);
        $this->connection->insert('webhook_health', [
            'webhook_id' => $existing,
            'endpoint_state' => 'degraded',
            'consecutive_transient_failures' => 3,
            'created_at' => '2026-01-02 00:00:00.000',
        ]);

        $this->migrate();

        $existingHealth = $this->fetchHealth($existing);
        static::assertSame('degraded', $existingHealth['endpoint_state']);
        static::assertSame(3, (int) $existingHealth['consecutive_transient_failures']);
    }

    public function testAddsTheDeliveryStatusIndexOnlyOnce(): void
    {
        $this->migrate();
        $this->migrate();

        static::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index',
            ['table' => 'webhook_delivery', 'index' => 'idx.webhook_delivery.status_webhook']
        ));
    }

    public function testCreatesRequiredSchemaAndCascade(): void
    {
        $webhookId = $this->insertWebhook(active: 1, errorCount: 0);
        $this->migrate();

        $columns = $this->connection->fetchFirstColumn('SHOW COLUMNS FROM `webhook_health`');

        static::assertSame([], array_diff([
            'webhook_id',
            'endpoint_state',
            'consecutive_transient_failures',
            'consecutive_non_transient_failures',
            'degraded_cycle_count',
            'cooldown_until',
            'suspended_since',
            'disabled_since',
            'disabled_origin',
            'trial_delivery_id',
            'suspension_started_at',
            'created_at',
            'updated_at',
        ], $columns));

        $eventLogColumns = $this->connection->fetchFirstColumn('SHOW COLUMNS FROM `webhook_event_log` LIKE \'failure_reason\'');
        static::assertContains('failure_reason', $eventLogColumns);

        $indexes = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
            ['table' => 'webhook_health']
        );

        static::assertContains('PRIMARY', $indexes);
        static::assertContains('idx.webhook_health.probe_due', $indexes);

        static::assertSame(
            ['delivery_status', 'webhook_id'],
            $this->connection->fetchFirstColumn(
                'SELECT COLUMN_NAME FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index
                 ORDER BY SEQ_IN_INDEX',
                ['table' => 'webhook_delivery', 'index' => 'idx.webhook_delivery.status_webhook']
            ),
            'the stranded-hold finder filters webhook_delivery by status, so an index must start with it'
        );

        $this->connection->insert('webhook_health', ['webhook_id' => $webhookId, 'created_at' => '2026-01-02 00:00:00.000']);

        $this->connection->delete('webhook', ['id' => $webhookId]);

        static::assertFalse($this->connection->fetchOne('SELECT 1 FROM webhook_health WHERE webhook_id = :id', ['id' => $webhookId]));
    }

    private function insertWebhook(int $active, int $errorCount): string
    {
        $id = Uuid::randomBytes();

        $this->connection->insert('webhook', [
            'id' => $id,
            'name' => 'health-migration-test-' . Uuid::randomHex(),
            'event_name' => 'test.event',
            'url' => 'https://example.com/webhook',
            'active' => $active,
            'error_count' => $errorCount,
            'created_at' => '2026-01-01 00:00:00.000',
        ]);

        $this->createdWebhookIds[] = $id;

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchHealth(string $webhookId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT endpoint_state, consecutive_transient_failures, cooldown_until, disabled_since, disabled_origin
             FROM webhook_health WHERE webhook_id = :id',
            ['id' => $webhookId]
        );

        static::assertIsArray($row);

        return $row;
    }

    private function migrate(): void
    {
        (new Migration1791911768AddWebhookHealthModel())->update($this->connection);
    }
}
