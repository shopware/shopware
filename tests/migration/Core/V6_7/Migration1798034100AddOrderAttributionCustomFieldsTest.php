<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1798034100AddOrderAttributionCustomFields;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1798034100AddOrderAttributionCustomFields::class)]
class Migration1798034100AddOrderAttributionCustomFieldsTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    private Migration1798034100AddOrderAttributionCustomFields $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1798034100AddOrderAttributionCustomFields();

        $this->connection->executeStatement('DELETE FROM `custom_field_set` WHERE `name` = "sw_order_attribution"');
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798034100, $this->migration->getCreationTimestamp());
    }

    public function testRegistersTheOrderCustomFieldsOnce(): void
    {
        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        static::assertSame([
            ['name' => 'sw_referral_source', 'type' => 'text', 'store_api_aware' => '0'],
            ['name' => 'sw_utm_source', 'type' => 'text', 'store_api_aware' => '0'],
            ['name' => 'sw_utm_medium', 'type' => 'text', 'store_api_aware' => '0'],
            ['name' => 'sw_utm_campaign', 'type' => 'text', 'store_api_aware' => '0'],
            ['name' => 'sw_utm_term', 'type' => 'text', 'store_api_aware' => '0'],
            ['name' => 'sw_utm_content', 'type' => 'text', 'store_api_aware' => '0'],
            ['name' => 'sw_referrer', 'type' => 'text', 'store_api_aware' => '0'],
        ], $this->connection->fetchAllAssociative(
            'SELECT `custom_field`.`name`, `custom_field`.`type`, CAST(`custom_field`.`store_api_aware` AS CHAR) AS `store_api_aware`
            FROM `custom_field`
            INNER JOIN `custom_field_set` ON `custom_field_set`.`id` = `custom_field`.`set_id`
            INNER JOIN `custom_field_set_relation` ON `custom_field_set_relation`.`set_id` = `custom_field_set`.`id`
            WHERE `custom_field_set`.`name` = "sw_order_attribution"
                AND `custom_field_set`.`global` = 1
                AND `custom_field_set_relation`.`entity_name` = "order"
            ORDER BY JSON_EXTRACT(`custom_field`.`config`, "$.customFieldPosition")'
        ));
    }

    public function testKeepsACustomFieldThatAlreadyUsesTheName(): void
    {
        $id = random_bytes(16);
        $this->connection->insert('custom_field', [
            'id' => $id,
            'name' => 'sw_utm_source',
            'type' => 'html',
            'created_at' => '2026-01-01 00:00:00.000',
        ]);

        $this->migration->update($this->connection);

        static::assertSame(
            'html',
            $this->connection->fetchOne('SELECT `type` FROM `custom_field` WHERE `id` = :id', ['id' => $id])
        );
    }
}
