<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_6;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_6\Migration1797947753ClassifyShippedTaxRules;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1797947753ClassifyShippedTaxRules::class)]
class Migration1797947753ClassifyShippedTaxRulesTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    private Migration1797947753ClassifyShippedTaxRules $migration;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1797947753ClassifyShippedTaxRules();

        $this->connection->executeStatement('UPDATE `tax_rule` SET `shipped_tax_rate` = NULL, `shipped_at` = NULL');
        $this->connection->executeStatement('UPDATE `tax` SET `technical_name` = \'standard_rate\' WHERE `id` = (SELECT `id` FROM (SELECT `id` FROM `tax` WHERE `name` = \'Standard rate\' ORDER BY `created_at` ASC, `id` ASC LIMIT 1) AS `t`) AND `technical_name` IS NULL');
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797947753, $this->migration->getCreationTimestamp());
    }

    public function testUntouchedRuleGetsBaselineEqualToItsRate(): void
    {
        $id = $this->fetchEntireCountryRuleId('DE', 'standard_rate');
        $rate = $this->fetchTaxRate($id);

        $this->migration->update($this->connection);

        $row = $this->fetchRule($id);
        static::assertEqualsWithDelta(19.0, (float) $row['shipped_tax_rate'], 0.0001);
        static::assertEqualsWithDelta($rate, (float) $row['tax_rate'], 0.0001);
        static::assertNotNull($row['shipped_at']);
    }

    public function testReducedRatesAndDecimalRatesAreClassified(): void
    {
        $this->connection->executeStatement('UPDATE `tax` SET `technical_name` = \'reduced_rate\' WHERE `name` = \'Reduced rate\' AND `technical_name` IS NULL');
        $this->connection->executeStatement('UPDATE `tax` SET `technical_name` = \'reduced_rate_2\' WHERE `name` = \'Reduced rate 2\' AND `technical_name` IS NULL');
        $reduced = $this->fetchEntireCountryRuleId('FR', 'reduced_rate');
        $reduced2 = $this->fetchEntireCountryRuleId('FR', 'reduced_rate_2');
        $decimal = $this->fetchEntireCountryRuleId('FI', 'standard_rate');

        $this->migration->update($this->connection);

        static::assertEqualsWithDelta(10.0, (float) $this->fetchRule($reduced)['shipped_tax_rate'], 0.0001);
        static::assertEqualsWithDelta(5.5, (float) $this->fetchRule($reduced2)['shipped_tax_rate'], 0.0001);
        static::assertEqualsWithDelta(25.5, (float) $this->fetchRule($decimal)['shipped_tax_rate'], 0.0001);
    }

    public function testRuleOfCountryOutsideTheDatasetStaysUnclassified(): void
    {
        $id = $this->insertRule($this->fetchTaxId('standard_rate'), $this->fetchCountryId('US'), 'entire_country', 6);

        $this->migration->update($this->connection);

        static::assertNull($this->fetchRule($id)['shipped_tax_rate']);
    }

    public function testEditedRuleKeepsItsRateAndGetsTheDatasetBaseline(): void
    {
        $id = $this->fetchEntireCountryRuleId('DE', 'standard_rate');
        $this->connection->executeStatement('UPDATE `tax_rule` SET `tax_rate` = 18, `updated_at` = NOW(3) WHERE `id` = :id', ['id' => $id]);

        $this->migration->update($this->connection);

        $row = $this->fetchRule($id);
        static::assertEqualsWithDelta(18.0, (float) $row['tax_rate'], 0.0001);
        static::assertEqualsWithDelta(19.0, (float) $row['shipped_tax_rate'], 0.0001);
    }

    public function testDatedRuleOfAnotherDateBelongsToTheCurrentRate(): void
    {
        $id = $this->fetchEntireCountryRuleId('DE', 'standard_rate');
        $this->connection->executeStatement('UPDATE `tax_rule` SET `active_from` = \'2099-01-01 00:00:00.000\' WHERE `id` = :id', ['id' => $id]);

        $this->migration->update($this->connection);

        static::assertEqualsWithDelta(19.0, (float) $this->fetchRule($id)['shipped_tax_rate'], 0.0001);
    }

    public function testZipCodeRuleAndRuleOfGroupWithoutTechnicalNameStayUnclassified(): void
    {
        $standardTaxId = $this->fetchTaxId('standard_rate');
        $countryId = $this->fetchCountryId('DE');
        $zipCodeRuleId = $this->insertRule($standardTaxId, $countryId, 'zip_code', 5);

        $ownGroupId = Uuid::randomBytes();
        $this->connection->insert('tax', ['id' => $ownGroupId, 'name' => 'Own group', 'tax_rate' => 3, 'position' => 9, 'created_at' => '2000-01-01 00:00:00.000']);
        $ownGroupRuleId = $this->insertRule($ownGroupId, $countryId, 'entire_country', 3);

        $this->migration->update($this->connection);

        static::assertNull($this->fetchRule($zipCodeRuleId)['shipped_tax_rate']);
        static::assertNull($this->fetchRule($ownGroupRuleId)['shipped_tax_rate']);
    }

    public function testNeverWritesTaxRateAndIsRerunSafe(): void
    {
        $before = $this->fetchAllRates();

        $this->migration->update($this->connection);
        $first = $this->connection->fetchAllAssociative('SELECT `id`, `shipped_tax_rate` FROM `tax_rule` ORDER BY `id`');
        static::assertNotSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `tax_rule` WHERE `shipped_tax_rate` IS NOT NULL'));
        $this->migration->update($this->connection);
        $second = $this->connection->fetchAllAssociative('SELECT `id`, `shipped_tax_rate` FROM `tax_rule` ORDER BY `id`');

        static::assertSame($before, $this->fetchAllRates());
        static::assertSame($first, $second);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAllRates(): array
    {
        return $this->connection->fetchAllAssociative('SELECT `id`, `tax_rate`, `updated_at` FROM `tax_rule` ORDER BY `id`');
    }

    private function fetchEntireCountryRuleId(string $iso, string $technicalName): string
    {
        $id = $this->connection->fetchOne(
            'SELECT `tax_rule`.`id` FROM `tax_rule`
                INNER JOIN `tax` ON `tax`.`id` = `tax_rule`.`tax_id`
                INNER JOIN `country` ON `country`.`id` = `tax_rule`.`country_id`
                INNER JOIN `tax_rule_type` ON `tax_rule_type`.`id` = `tax_rule`.`tax_rule_type_id`
            WHERE `country`.`iso` = :iso AND `tax`.`technical_name` = :technicalName AND `tax_rule_type`.`technical_name` = \'entire_country\'
            LIMIT 1',
            ['iso' => $iso, 'technicalName' => $technicalName]
        );
        static::assertIsString($id);

        return $id;
    }

    private function fetchTaxRate(string $ruleId): float
    {
        return (float) $this->connection->fetchOne('SELECT `tax_rate` FROM `tax_rule` WHERE `id` = :id', ['id' => $ruleId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRule(string $id): array
    {
        return $this->connection->fetchAssociative('SELECT * FROM `tax_rule` WHERE `id` = :id', ['id' => $id]) ?: [];
    }

    private function fetchTaxId(string $technicalName): string
    {
        $id = $this->connection->fetchOne('SELECT `id` FROM `tax` WHERE `technical_name` = :technicalName LIMIT 1', ['technicalName' => $technicalName]);
        static::assertIsString($id, $technicalName);

        return $id;
    }

    private function fetchCountryId(string $iso): string
    {
        $id = $this->connection->fetchOne('SELECT `id` FROM `country` WHERE `iso` = :iso', ['iso' => $iso]);
        static::assertIsString($id);

        return $id;
    }

    private function insertRule(string $taxId, string $countryId, string $type, int $rate): string
    {
        $typeId = $this->connection->fetchOne('SELECT `id` FROM `tax_rule_type` WHERE `technical_name` = :type', ['type' => $type]);
        static::assertIsString($typeId);

        $id = Uuid::randomBytes();
        $this->connection->insert('tax_rule', [
            'id' => $id,
            'tax_id' => $taxId,
            'tax_rule_type_id' => $typeId,
            'country_id' => $countryId,
            'tax_rate' => $rate,
            'data' => '{"zipCode": "12345"}',
            'created_at' => '2000-01-01 00:00:00.000',
        ]);

        return $id;
    }
}
