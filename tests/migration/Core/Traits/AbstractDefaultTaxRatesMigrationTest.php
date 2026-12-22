<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\Traits;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\Traits\AbstractDefaultTaxRatesMigration;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleCollection;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleEntity;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AbstractDefaultTaxRatesMigration::class)]
class AbstractDefaultTaxRatesMigrationTest extends TestCase
{
    use MigrationTestTrait;

    private const OLD_SHIPPED_AT = '2000-01-01 00:00:00.000';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        $this->connection->executeStatement('UPDATE `tax_rule` SET `shipped_tax_rate` = NULL, `shipped_at` = NULL');
        $this->connection->executeStatement('DELETE FROM `migration` WHERE `class` LIKE \'%DefaultTaxRates\'');
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1800000000, (new DefaultTaxRatesMigrationFixture())->getCreationTimestamp());
    }

    public function testShopwareRowIsUpdatedWithItsBaseline(): void
    {
        $id = $this->baselineRule('DE', 'standard_rate', 19, 19);

        $this->migrate(['DE' => ['standard_rate' => 20]]);

        $row = $this->fetchRule($id);
        static::assertEqualsWithDelta(20.0, (float) $row['tax_rate'], 0.0001);
        static::assertEqualsWithDelta(20.0, (float) $row['shipped_tax_rate'], 0.0001);
        static::assertNotSame(self::OLD_SHIPPED_AT, $row['shipped_at']);
    }

    public function testModifiedRowKeepsItsRateButTheBaselineMoves(): void
    {
        $id = $this->baselineRule('DE', 'standard_rate', 18, 19);

        $this->migrate(['DE' => ['standard_rate' => 20]]);

        $row = $this->fetchRule($id);
        static::assertEqualsWithDelta(18.0, (float) $row['tax_rate'], 0.0001);
        static::assertEqualsWithDelta(20.0, (float) $row['shipped_tax_rate'], 0.0001);
    }

    public function testYoursRowAndZipCodeRuleAreNotWritten(): void
    {
        $yours = $this->fetchRuleId('DE', 'standard_rate');
        $zipCode = $this->insertRule('DE', 'standard_rate', 'zip_code', 5, null, null);
        $before = [$this->fetchRule($yours), $this->fetchRule($zipCode)];

        $this->migrate(['DE' => ['standard_rate' => 20]]);

        static::assertSame($before, [$this->fetchRule($yours), $this->fetchRule($zipCode)]);
    }

    public function testRowMatchingTheTargetIsNotWritten(): void
    {
        $decimal = $this->baselineRule('FI', 'standard_rate', 25.5, 25.5);
        $integer = $this->baselineRule('DE', 'standard_rate', 20, 20);
        $before = [$this->fetchRule($decimal), $this->fetchRule($integer)];

        $this->migrate(['FI' => ['standard_rate' => 25.5], 'DE' => ['standard_rate' => 20]]);

        static::assertSame($before, [$this->fetchRule($decimal), $this->fetchRule($integer)]);
        static::assertSame(self::OLD_SHIPPED_AT, $this->fetchRule($decimal)['shipped_at']);
    }

    public function testRerunIsIdempotent(): void
    {
        $this->baselineRule('DE', 'standard_rate', 19, 19);
        $this->baselineRule('DE', 'reduced_rate', 6, 7);

        $this->migrate(['DE' => ['standard_rate' => 20, 'reduced_rate' => 7]]);
        $first = $this->snapshot();
        $this->migrate(['DE' => ['standard_rate' => 20, 'reduced_rate' => 7]]);

        static::assertSame($first, $this->snapshot());
    }

    public function testNewerExecutedMigrationSkipsUpdatesAndUpcomingInsertsButNotUndatedInserts(): void
    {
        $this->connection->executeStatement('DELETE FROM `tax_rule` WHERE `country_id` = :id', ['id' => $this->fetchCountryId('US')]);
        $id = $this->baselineRule('DE', 'standard_rate', 19, 19);
        $this->registerExecutedMigration('Migration1900000000DefaultTaxRates', 1900000000);

        (new DefaultTaxRatesMigrationFixture(
            ['DE' => ['standard_rate' => 20]],
            [],
            ['US' => ['standard_rate' => 7]],
            ['DE' => ['2099-01-01' => ['standard_rate' => 21]]],
        ))->update($this->connection);

        $row = $this->fetchRule($id);
        static::assertEqualsWithDelta(19.0, (float) $row['tax_rate'], 0.0001);
        static::assertEqualsWithDelta(19.0, (float) $row['shipped_tax_rate'], 0.0001);
        static::assertSame(1, $this->countRules('DE', 'standard_rate', 'entire_country'));
        static::assertSame(1, $this->countRules('US', 'standard_rate', 'entire_country'));
    }

    public function testNewerMigrationOfAnotherNamespaceDoesNotSkipTheUpdate(): void
    {
        $id = $this->baselineRule('DE', 'standard_rate', 19, 19);
        $this->connection->insert('migration', [
            'class' => 'Swag\\Plugin\\Migration\\Migration1900000000DefaultTaxRates',
            'creation_timestamp' => 1900000000,
            '`update`' => '2030-01-01 00:00:00.000000',
        ]);

        $this->migrate(['DE' => ['standard_rate' => 20]]);

        static::assertEqualsWithDelta(20.0, (float) $this->fetchRule($id)['tax_rate'], 0.0001);
    }

    public function testOlderOrUnexecutedMigrationsDoNotSkipTheUpdate(): void
    {
        $id = $this->baselineRule('DE', 'standard_rate', 19, 19);
        $this->registerExecutedMigration('Migration1700000000DefaultTaxRates', 1700000000);
        $this->registerExecutedMigration('Migration1900000001DefaultTaxRates', 1900000001, false);

        $this->migrate(['DE' => ['standard_rate' => 20]]);

        static::assertEqualsWithDelta(20.0, (float) $this->fetchRule($id)['tax_rate'], 0.0001);
    }

    public function testUndatedInsertCreatesRuleWithBaselineWhereCountryHoldsNoRuleOfTheGroup(): void
    {
        $this->connection->executeStatement('DELETE FROM `tax_rule` WHERE `country_id` = :id', ['id' => $this->fetchCountryId('US')]);

        $this->migrate([], [], ['US' => ['standard_rate' => 7, 'reduced_rate' => 3.5]]);

        $standard = $this->fetchRuleId('US', 'standard_rate');
        $reduced = $this->fetchRuleId('US', 'reduced_rate');
        foreach ([[$standard, 7.0], [$reduced, 3.5]] as [$id, $rate]) {
            $row = $this->fetchRule($id);
            static::assertEqualsWithDelta($rate, (float) $row['tax_rate'], 0.0001);
            static::assertEqualsWithDelta($rate, (float) $row['shipped_tax_rate'], 0.0001);
            static::assertNotNull($row['shipped_at']);
            static::assertNull($row['active_from']);
        }
    }

    public function testUndatedInsertOrderDoesNotMatterForReducedRatesListedFirst(): void
    {
        $this->connection->executeStatement('DELETE FROM `tax_rule` WHERE `country_id` = :id', ['id' => $this->fetchCountryId('US')]);

        $this->migrate([], [], ['US' => ['reduced_rate_2' => 2, 'reduced_rate' => 3, 'standard_rate' => 7]]);

        static::assertSame(1, $this->countRules('US', 'standard_rate', 'entire_country'));
        static::assertSame(1, $this->countRules('US', 'reduced_rate', 'entire_country'));
        static::assertSame(1, $this->countRules('US', 'reduced_rate_2', 'entire_country'));
    }

    public function testUndatedInsertIsBlockedByAnExistingRuleOfTheGroup(): void
    {
        $this->insertRule('DE', 'standard_rate', 'zip_code', 5, null, null);

        $this->migrate([], [], ['DE' => ['standard_rate' => 20]]);

        static::assertSame(1, $this->countRules('DE', 'standard_rate', 'entire_country'));
        static::assertSame(1, $this->countRules('DE', 'standard_rate', 'zip_code'));
    }

    public function testUndatedReducedInsertNeedsAStandardRule(): void
    {
        $this->connection->executeStatement('DELETE FROM `tax_rule` WHERE `country_id` = :id', ['id' => $this->fetchCountryId('US')]);

        $this->migrate([], [], ['US' => ['reduced_rate' => 3, 'reduced_rate_2' => 2]]);

        static::assertSame(0, $this->countRules('US', 'reduced_rate', 'entire_country'));
        static::assertSame(0, $this->countRules('US', 'reduced_rate_2', 'entire_country'));

        $this->migrate([], [], ['US' => ['standard_rate' => 7]]);
        $this->migrate([], [], ['US' => ['reduced_rate' => 3, 'reduced_rate_2' => 2]]);

        static::assertSame(1, $this->countRules('US', 'reduced_rate', 'entire_country'));
        static::assertSame(1, $this->countRules('US', 'reduced_rate_2', 'entire_country'));
    }

    public function testDeletedRuleIsNotReinstatedUnlessTheMigrationInsertsIt(): void
    {
        $this->baselineRule('DE', 'standard_rate', 19, 19);
        $this->connection->executeStatement('DELETE FROM `tax_rule` WHERE `id` = :id', ['id' => $this->fetchRuleId('DE', 'reduced_rate')]);

        $this->migrate(['DE' => ['standard_rate' => 20, 'reduced_rate' => 7]]);

        static::assertSame(0, $this->countRules('DE', 'reduced_rate', 'entire_country'));
    }

    public function testUpcomingInsertCreatesDatedRuleWithBaseline(): void
    {
        $current = $this->baselineRule('DE', 'standard_rate', 19, 19);
        $upcoming = ['DE' => ['2099-01-01' => ['standard_rate' => 21]]];

        $this->migrate(['DE' => ['standard_rate' => 19]], $upcoming, [], $upcoming);

        $dated = $this->fetchDatedRules('DE', 'standard_rate');
        static::assertCount(1, $dated);
        static::assertSame('2099-01-01 00:00:00.000', $dated[0]['active_from']);
        static::assertEqualsWithDelta(21.0, (float) $dated[0]['tax_rate'], 0.0001);
        static::assertEqualsWithDelta(21.0, (float) $dated[0]['shipped_tax_rate'], 0.0001);
        static::assertNotNull($dated[0]['shipped_at']);
        static::assertEqualsWithDelta(19.0, (float) $this->fetchRule($current)['tax_rate'], 0.0001);
    }

    public function testUpcomingInsertIsBlockedByAnExistingDatedRule(): void
    {
        $this->baselineRule('DE', 'standard_rate', 19, 19);
        $upcoming = ['DE' => ['2099-01-01' => ['standard_rate' => 21]]];

        $this->migrate(['DE' => ['standard_rate' => 19]], $upcoming, [], $upcoming);
        $this->migrate(['DE' => ['standard_rate' => 19]], $upcoming, [], $upcoming);

        static::assertCount(1, $this->fetchDatedRules('DE', 'standard_rate'));
    }

    public function testUpcomingInsertIsBlockedByAnEditedOrMissingCurrentRule(): void
    {
        $upcoming = ['DE' => ['2099-01-01' => ['standard_rate' => 21]]];
        $this->baselineRule('DE', 'standard_rate', 18, 19);

        $this->migrate(['DE' => ['standard_rate' => 19]], $upcoming, [], $upcoming);

        static::assertSame([], $this->fetchDatedRules('DE', 'standard_rate'));

        $this->connection->executeStatement('DELETE FROM `tax_rule` WHERE `id` = :id', ['id' => $this->fetchRuleId('DE', 'standard_rate')]);

        $this->migrate(['DE' => ['standard_rate' => 19]], $upcoming, [], $upcoming);

        static::assertSame([], $this->fetchDatedRules('DE', 'standard_rate'));
    }

    public function testUpcomingEntryAmendedBeforeItsDateIsCorrectedInPlace(): void
    {
        $this->baselineRule('DE', 'standard_rate', 19, 19);
        $dated = $this->insertRule('DE', 'standard_rate', 'entire_country', 21, 21, '2099-01-01 00:00:00.000');
        $edited = $this->insertRule('DE', 'standard_rate', 'entire_country', 22, 21, '2099-02-01 00:00:00.000');

        $this->migrate(
            ['DE' => ['standard_rate' => 19]],
            ['DE' => ['2099-01-01' => ['standard_rate' => 22], '2099-02-01' => ['standard_rate' => 23]]],
        );

        static::assertEqualsWithDelta(22.0, (float) $this->fetchRule($dated)['tax_rate'], 0.0001);
        static::assertEqualsWithDelta(22.0, (float) $this->fetchRule($dated)['shipped_tax_rate'], 0.0001);
        static::assertEqualsWithDelta(22.0, (float) $this->fetchRule($edited)['tax_rate'], 0.0001);
        static::assertEqualsWithDelta(23.0, (float) $this->fetchRule($edited)['shipped_tax_rate'], 0.0001);
    }

    public function testMigrationStillCarryingTheEntryAsUpcomingLeavesTheDatedRowAlone(): void
    {
        $current = $this->baselineRule('DE', 'standard_rate', 19, 19);
        $dated = $this->insertRule('DE', 'standard_rate', 'entire_country', 21, 21, '2000-01-01 00:00:00.000', self::OLD_SHIPPED_AT);
        $before = $this->fetchRule($dated);

        $this->migrate(['DE' => ['standard_rate' => 19]], ['DE' => ['2000-01-01' => ['standard_rate' => 21]]]);

        static::assertSame($before, $this->fetchRule($dated));
        static::assertEqualsWithDelta(19.0, (float) $this->fetchRule($current)['tax_rate'], 0.0001);
    }

    public function testLaterMigrationCarryingTheEntryAsCurrentRateConvergesTheResolvedRate(): void
    {
        $this->baselineRule('DE', 'standard_rate', 19, 19);
        $this->insertRule('DE', 'standard_rate', 'entire_country', 21, 21, '2000-01-01 00:00:00.000', self::OLD_SHIPPED_AT);
        static::assertEqualsWithDelta(21.0, $this->resolvedRate('DE', 'standard_rate'), 0.0001);

        $this->migrate(['DE' => ['standard_rate' => 22]]);

        static::assertEqualsWithDelta(22.0, $this->resolvedRate('DE', 'standard_rate'), 0.0001);
        foreach ($this->fetchAllEntireCountryRules('DE', 'standard_rate') as $row) {
            static::assertEqualsWithDelta(22.0, (float) $row['tax_rate'], 0.0001);
            static::assertEqualsWithDelta(22.0, (float) $row['shipped_tax_rate'], 0.0001);
        }
    }

    /**
     * @param array<string, array<string, int|float>> $rates
     * @param array<string, array<string, array<string, int|float>>> $upcoming
     * @param array<string, array<string, int|float>> $insertedRates
     * @param array<string, array<string, array<string, int|float>>> $insertedUpcoming
     */
    private function migrate(array $rates, array $upcoming = [], array $insertedRates = [], array $insertedUpcoming = []): void
    {
        (new DefaultTaxRatesMigrationFixture($rates, $upcoming, $insertedRates, $insertedUpcoming))->update($this->connection);
    }

    private function registerExecutedMigration(string $class, int $timestamp, bool $executed = true): void
    {
        $this->connection->insert('migration', [
            'class' => 'Shopware\\Core\\Migration\\V6_9\\' . $class,
            'creation_timestamp' => $timestamp,
            '`update`' => $executed ? '2030-01-01 00:00:00.000000' : null,
        ]);
    }

    private function baselineRule(string $iso, string $technicalName, int|float $taxRate, int|float $shippedTaxRate): string
    {
        $id = $this->fetchRuleId($iso, $technicalName);
        $this->connection->executeStatement(
            'UPDATE `tax_rule` SET `tax_rate` = :taxRate, `shipped_tax_rate` = :shipped, `shipped_at` = :shippedAt WHERE `id` = :id',
            ['taxRate' => $taxRate, 'shipped' => $shippedTaxRate, 'shippedAt' => self::OLD_SHIPPED_AT, 'id' => $id]
        );

        return $id;
    }

    private function insertRule(string $iso, string $technicalName, string $type, int|float $taxRate, int|float|null $shipped, ?string $activeFrom, ?string $shippedAt = null): string
    {
        $typeId = $this->connection->fetchOne('SELECT `id` FROM `tax_rule_type` WHERE `technical_name` = :type', ['type' => $type]);
        static::assertIsString($typeId);
        $taxId = $this->connection->fetchOne('SELECT `id` FROM `tax` WHERE `technical_name` = :technicalName LIMIT 1', ['technicalName' => $technicalName]);
        static::assertIsString($taxId);

        $id = Uuid::randomBytes();
        $this->connection->insert('tax_rule', [
            'id' => $id,
            'tax_id' => $taxId,
            'tax_rule_type_id' => $typeId,
            'country_id' => $this->fetchCountryId($iso),
            'tax_rate' => $taxRate,
            'data' => $type === 'zip_code' ? '{"zipCode": "12345"}' : null,
            'active_from' => $activeFrom,
            'shipped_tax_rate' => $shipped,
            'shipped_at' => $shipped === null ? null : ($shippedAt ?? self::OLD_SHIPPED_AT),
            'created_at' => '2000-01-01 00:00:00.000',
        ]);

        return $id;
    }

    private function fetchRuleId(string $iso, string $technicalName): string
    {
        $rows = $this->fetchAllEntireCountryRules($iso, $technicalName);
        static::assertArrayHasKey(0, $rows);
        static::assertIsString($rows[0]['id']);

        return $rows[0]['id'];
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function fetchAllEntireCountryRules(string $iso, string $technicalName): array
    {
        /** @var list<array<string, string|null>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `tax_rule`.* FROM `tax_rule`
                INNER JOIN `tax` ON `tax`.`id` = `tax_rule`.`tax_id`
                INNER JOIN `country` ON `country`.`id` = `tax_rule`.`country_id`
                INNER JOIN `tax_rule_type` ON `tax_rule_type`.`id` = `tax_rule`.`tax_rule_type_id`
            WHERE `country`.`iso` = :iso AND `tax`.`technical_name` = :technicalName AND `tax_rule_type`.`technical_name` = \'entire_country\'
            ORDER BY `tax_rule`.`active_from` IS NOT NULL, `tax_rule`.`active_from`',
            ['iso' => $iso, 'technicalName' => $technicalName]
        );

        return $rows;
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function fetchDatedRules(string $iso, string $technicalName): array
    {
        return array_values(array_filter(
            $this->fetchAllEntireCountryRules($iso, $technicalName),
            static fn (array $row): bool => $row['active_from'] !== null
        ));
    }

    private function countRules(string $iso, string $technicalName, string $type): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `tax_rule`
                INNER JOIN `tax` ON `tax`.`id` = `tax_rule`.`tax_id`
                INNER JOIN `country` ON `country`.`id` = `tax_rule`.`country_id`
                INNER JOIN `tax_rule_type` ON `tax_rule_type`.`id` = `tax_rule`.`tax_rule_type_id`
            WHERE `country`.`iso` = :iso AND `tax`.`technical_name` = :technicalName AND `tax_rule_type`.`technical_name` = :type',
            ['iso' => $iso, 'technicalName' => $technicalName, 'type' => $type]
        );
    }

    private function resolvedRate(string $iso, string $technicalName): float
    {
        $collection = new TaxRuleCollection();
        foreach ($this->fetchAllEntireCountryRules($iso, $technicalName) as $row) {
            $rule = new TaxRuleEntity();
            $rule->setId(Uuid::fromBytesToHex((string) $row['id']));
            $rule->setTaxRate((float) $row['tax_rate']);
            $rule->setActiveFrom($row['active_from'] === null ? null : new \DateTimeImmutable($row['active_from'], new \DateTimeZone('UTC')));
            $collection->add($rule);
        }

        $resolved = $collection->latestActivationDate();
        static::assertNotNull($resolved);

        return $resolved->getTaxRate();
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRule(string $id): array
    {
        return $this->connection->fetchAssociative('SELECT * FROM `tax_rule` WHERE `id` = :id', ['id' => $id]) ?: [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshot(): array
    {
        return $this->connection->fetchAllAssociative('SELECT `id`, `tax_rate`, `shipped_tax_rate`, `active_from` FROM `tax_rule` ORDER BY `id`');
    }

    private function fetchCountryId(string $iso): string
    {
        $id = $this->connection->fetchOne('SELECT `id` FROM `country` WHERE `iso` = :iso', ['iso' => $iso]);
        static::assertIsString($id);

        return $id;
    }
}
