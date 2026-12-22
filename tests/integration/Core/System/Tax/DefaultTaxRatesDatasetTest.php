<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\Tax;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('checkout')]
class DefaultTaxRatesDatasetTest extends TestCase
{
    use KernelTestBehaviour;

    private const TAX_GROUPS = ['standard_rate', 'reduced_rate', 'reduced_rate_2'];

    public function testNothingIsUnresolved(): void
    {
        static::assertSame([], $this->loadDataset()['unresolved'] ?? null);
    }

    public function testDatasetMatchesTheRatesInForceOnTheMigratedDatabase(): void
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        $dataset = $this->loadDataset();
        unset($dataset['unresolved']);
        static::assertGreaterThan(0, \count($dataset));

        foreach ($dataset as $iso => $entry) {
            foreach (self::TAX_GROUPS as $technicalName) {
                if (!isset($entry[$technicalName])) {
                    continue;
                }

                $expected = $this->expectedRate($entry, $technicalName, $today);
                $actual = $this->resolveRate((string) $iso, $technicalName, $today);

                static::assertNotNull($actual, \sprintf('No rule in force for %s %s', $iso, $technicalName));
                static::assertEqualsWithDelta($expected, $actual, 0.0001, \sprintf('%s %s', $iso, $technicalName));
            }
        }
    }

    public function testResolverPrefersDatedInForceRuleOverUndatedRule(): void
    {
        $connection = $this->getContainer()->get(Connection::class);
        $connection->beginTransaction();

        try {
            $undated = $this->resolveRate('DE', 'standard_rate', '2999-01-01');
            static::assertNotNull($undated);

            $connection->executeStatement(
                'INSERT INTO `tax_rule` (`id`, `tax_id`, `tax_rule_type_id`, `country_id`, `tax_rate`, `active_from`, `created_at`)
                SELECT :id, `tax`.`id`, `tax_rule_type`.`id`, `country`.`id`, :rate, :activeFrom, NOW(3)
                FROM `tax`
                    INNER JOIN `country` ON `country`.`iso` = \'DE\'
                    INNER JOIN `tax_rule_type` ON `tax_rule_type`.`technical_name` = \'entire_country\'
                WHERE `tax`.`technical_name` = \'standard_rate\'',
                ['id' => Uuid::randomBytes(), 'rate' => $undated + 1, 'activeFrom' => '2000-01-01 00:00:00.000']
            );

            static::assertEqualsWithDelta($undated + 1, $this->resolveRate('DE', 'standard_rate', '2999-01-01'), 0.0001);
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDataset(): array
    {
        $json = file_get_contents(__DIR__ . '/../../../../../src/Core/System/Tax/default-tax-rates.json');
        static::assertIsString($json);

        $dataset = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($dataset);

        return $dataset;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function expectedRate(array $entry, string $technicalName, string $today): int|float
    {
        $rate = $entry[$technicalName];
        $latest = null;

        foreach ($entry['upcoming'] ?? [] as $upcoming) {
            if ($upcoming['activeFrom'] <= $today && isset($upcoming[$technicalName]) && ($latest === null || $upcoming['activeFrom'] > $latest)) {
                $latest = $upcoming['activeFrom'];
                $rate = $upcoming[$technicalName];
            }
        }

        return $rate;
    }

    private function resolveRate(string $iso, string $technicalName, string $today): ?float
    {
        $rules = $this->getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT `tax_rule`.`tax_rate`, `tax_rule`.`active_from`
            FROM `tax_rule`
                INNER JOIN `tax` ON `tax`.`id` = `tax_rule`.`tax_id`
                INNER JOIN `country` ON `country`.`id` = `tax_rule`.`country_id`
                INNER JOIN `tax_rule_type` ON `tax_rule_type`.`id` = `tax_rule`.`tax_rule_type_id`
            WHERE `country`.`iso` = :iso
                AND `tax`.`technical_name` = :technicalName
                AND `tax_rule_type`.`technical_name` = \'entire_country\'
                AND (`tax_rule`.`active_from` IS NULL OR DATE(`tax_rule`.`active_from`) <= :today)
            ORDER BY `tax_rule`.`active_from` IS NOT NULL DESC, `tax_rule`.`active_from` DESC',
            ['iso' => $iso, 'technicalName' => $technicalName, 'today' => $today]
        );

        return $rules === [] ? null : (float) $rules[0]['tax_rate'];
    }
}
