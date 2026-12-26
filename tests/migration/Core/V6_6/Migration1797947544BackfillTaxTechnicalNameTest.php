<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_6;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_6\Migration1797947544BackfillTaxTechnicalName;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1797947544BackfillTaxTechnicalName::class)]
class Migration1797947544BackfillTaxTechnicalNameTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    private Migration1797947544BackfillTaxTechnicalName $migration;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1797947544BackfillTaxTechnicalName();

        $this->connection->executeStatement('UPDATE `tax` SET `technical_name` = NULL');
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797947544, $this->migration->getCreationTimestamp());
    }

    public function testSetsTechnicalNamesByName(): void
    {
        $this->migration->update($this->connection);

        static::assertSame($this->fetchId('Standard rate'), $this->fetchIdByTechnicalName('standard_rate'));
        static::assertSame($this->fetchId('Reduced rate'), $this->fetchIdByTechnicalName('reduced_rate'));
        static::assertSame($this->fetchId('Reduced rate 2'), $this->fetchIdByTechnicalName('reduced_rate_2'));
    }

    public function testOldestWinsOnDuplicateNames(): void
    {
        $oldest = $this->fetchId('Reduced rate');
        $younger = $this->insertTax('Reduced rate', '2999-01-01 00:00:00.000');
        $this->connection->executeStatement('UPDATE `tax` SET `created_at` = :createdAt WHERE `id` = :id', ['createdAt' => '2000-01-01 00:00:00.000', 'id' => $oldest]);

        $this->migration->update($this->connection);

        static::assertSame($oldest, $this->fetchIdByTechnicalName('reduced_rate'));
        static::assertNull($this->fetchTechnicalName($younger));
    }

    public function testRenamedGroupStaysWithoutTechnicalName(): void
    {
        $id = $this->fetchId('Reduced rate 2');
        $this->connection->executeStatement('UPDATE `tax` SET `name` = :name WHERE `id` = :id', ['name' => 'My own rate', 'id' => $id]);

        $this->migration->update($this->connection);

        static::assertNull($this->fetchTechnicalName($id));
        static::assertNull($this->fetchIdByTechnicalName('reduced_rate_2'));
    }

    public function testRerunKeepsAssignmentsAndTouchesNothingElse(): void
    {
        $this->migration->update($this->connection);
        $before = $this->connection->fetchAllAssociative('SELECT `id`, `name`, `tax_rate`, `position`, `technical_name`, `updated_at` FROM `tax` ORDER BY `id`');

        $this->insertTax('Standard rate', '2999-01-01 00:00:00.000');
        $this->migration->update($this->connection);

        $after = $this->connection->fetchAllAssociative('SELECT `id`, `name`, `tax_rate`, `position`, `technical_name`, `updated_at` FROM `tax` WHERE `name` <> \'Standard rate\' OR `technical_name` IS NOT NULL ORDER BY `id`');
        static::assertSame($before, $after);
    }

    private function fetchId(string $name): string
    {
        $id = $this->connection->fetchOne('SELECT `id` FROM `tax` WHERE `name` = :name ORDER BY `created_at` ASC, `id` ASC LIMIT 1', ['name' => $name]);
        static::assertIsString($id);

        return $id;
    }

    private function fetchIdByTechnicalName(string $technicalName): ?string
    {
        $id = $this->connection->fetchOne('SELECT `id` FROM `tax` WHERE `technical_name` = :technicalName', ['technicalName' => $technicalName]);

        return \is_string($id) ? $id : null;
    }

    private function fetchTechnicalName(string $id): ?string
    {
        $value = $this->connection->fetchOne('SELECT `technical_name` FROM `tax` WHERE `id` = :id', ['id' => $id]);

        return \is_string($value) ? $value : null;
    }

    private function insertTax(string $name, string $createdAt): string
    {
        $id = Uuid::randomBytes();
        $this->connection->insert('tax', ['id' => $id, 'name' => $name, 'tax_rate' => 7, 'position' => 0, 'created_at' => $createdAt]);

        return $id;
    }
}
