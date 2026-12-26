<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\Framework\Log\Package;

/**
 * Turns the default tax rates dataset into a data-only migration and its test.
 *
 * @internal
 *
 * @phpstan-type Rates array<string, array<string, int|float>>
 * @phpstan-type UpcomingRates array<string, array<string, array<string, int|float>>>
 * @phpstan-type Dataset array{rates: Rates, upcoming: UpcomingRates}
 */
#[Package('checkout')]
class DefaultTaxRatesMigrationGenerator
{
    final public const DATASET_PATH = 'src/Core/System/Tax/default-tax-rates.json';

    private const UNRESOLVED = 'unresolved';
    private const GROUPS = ['standard_rate', 'reduced_rate', 'reduced_rate_2'];
    private const INDENT = '    ';

    /**
     * @param array<mixed> $workingDataset
     * @param array<mixed> $baseDataset
     */
    public function generate(array $workingDataset, array $baseDataset, int $timestamp): ?GeneratedDefaultTaxRatesMigration
    {
        $working = $this->normalize($workingDataset);
        $base = $this->normalize($baseDataset);

        if ($working === $base) {
            return null;
        }

        $className = \sprintf('Migration%dDefaultTaxRates', $timestamp);

        return new GeneratedDefaultTaxRatesMigration(
            $className,
            $this->renderMigration(
                $className,
                $timestamp,
                $working['rates'],
                $working['upcoming'],
                $this->insertedRates($working['rates'], $base['rates']),
                $this->insertedUpcoming($working['upcoming'], $base['upcoming']),
            ),
            $this->renderTest($className, $timestamp, $working['rates']),
        );
    }

    /**
     * @param array<mixed> $dataset
     *
     * @return Dataset
     */
    private function normalize(array $dataset): array
    {
        $rates = [];
        $upcoming = [];

        foreach ($dataset as $iso => $entry) {
            $iso = (string) $iso;
            if ($iso === self::UNRESOLVED) {
                continue;
            }

            if (!\is_array($entry)) {
                throw TaxException::datasetInvalid(\sprintf('The entry "%s" is not an object.', $iso));
            }

            if (!isset($entry['standard_rate'])) {
                throw TaxException::datasetInvalid(\sprintf('The entry "%s" has no "standard_rate".', $iso));
            }

            $unknown = array_diff(array_keys($entry), [...self::GROUPS, 'publishedReducedRates', 'publishedParkingRates', 'upcoming']);
            if ($unknown !== []) {
                throw TaxException::datasetInvalid(\sprintf('The entry "%s" has the unknown keys "%s".', $iso, implode('", "', array_map(strval(...), $unknown))));
            }

            foreach (self::GROUPS as $group) {
                if (isset($entry[$group])) {
                    $rates[$iso][$group] = $this->rate($entry[$group], $iso . '.' . $group);
                }
            }

            foreach ($this->upcomingEntries($entry['upcoming'] ?? [], $iso) as $activeFrom => $groups) {
                $upcoming[$iso][$activeFrom] = ($upcoming[$iso][$activeFrom] ?? []) + $groups;
            }
        }

        ksort($rates);
        ksort($upcoming);
        foreach ($upcoming as &$dates) {
            ksort($dates);
        }
        unset($dates);

        return ['rates' => $rates, 'upcoming' => $upcoming];
    }

    /**
     * @return array<string, array<string, int|float>> 'Y-m-d' => technical name => rate
     */
    private function upcomingEntries(mixed $entries, string $iso): array
    {
        if (!\is_array($entries)) {
            throw TaxException::datasetInvalid(\sprintf('The "upcoming" of "%s" is not a list.', $iso));
        }

        $result = [];
        foreach ($entries as $index => $entry) {
            $path = \sprintf('%s.upcoming.%s', $iso, $index);
            $activeFrom = \is_array($entry) ? ($entry['activeFrom'] ?? null) : null;
            if (!\is_string($activeFrom) || !$this->isDate($activeFrom)) {
                throw TaxException::datasetInvalid(\sprintf('The "activeFrom" of "%s" is not a date of the format Y-m-d.', $path));
            }

            $groups = [];
            foreach (self::GROUPS as $group) {
                if (isset($entry[$group])) {
                    $groups[$group] = $this->rate($entry[$group], $path . '.' . $group);
                }
            }

            $unknown = array_diff(array_keys($entry), ['activeFrom', ...self::GROUPS]);
            if ($groups === [] || $unknown !== []) {
                throw TaxException::datasetInvalid(\sprintf('The entry "%s" has to hold a known tax group and nothing else but "activeFrom".', $path));
            }

            $duplicates = array_intersect_key($result[$activeFrom] ?? [], $groups);
            if ($duplicates !== []) {
                throw TaxException::datasetInvalid(\sprintf('The "upcoming" of "%s" holds "%s" more than once for %s.', $iso, implode('", "', array_keys($duplicates)), $activeFrom));
            }

            $result[$activeFrom] = ($result[$activeFrom] ?? []) + $groups;
        }

        return $result;
    }

    private function rate(mixed $rate, string $path): int|float
    {
        if ((!\is_int($rate) && !\is_float($rate)) || $rate < 0 || is_nan($rate)) {
            throw TaxException::datasetInvalid(\sprintf('The rate "%s" is not a non-negative number.', $path));
        }

        return \is_float($rate) && floor($rate) === $rate && abs($rate) < \PHP_INT_MAX ? (int) $rate : $rate;
    }

    private function isDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    /**
     * @param Rates $working
     * @param Rates $base
     *
     * @return Rates
     */
    private function insertedRates(array $working, array $base): array
    {
        $inserted = [];
        foreach ($working as $iso => $groups) {
            foreach ($groups as $group => $rate) {
                if (!isset($base[$iso][$group])) {
                    $inserted[$iso][$group] = $rate;
                }
            }
        }

        return $inserted;
    }

    /**
     * @param UpcomingRates $working
     * @param UpcomingRates $base
     *
     * @return UpcomingRates
     */
    private function insertedUpcoming(array $working, array $base): array
    {
        $inserted = [];
        foreach ($working as $iso => $dates) {
            foreach ($dates as $activeFrom => $groups) {
                foreach ($groups as $group => $rate) {
                    if (!isset($base[$iso][$activeFrom][$group])) {
                        $inserted[$iso][$activeFrom][$group] = $rate;
                    }
                }
            }
        }

        return $inserted;
    }

    /**
     * @param Rates $rates
     * @param UpcomingRates $upcoming
     * @param Rates $insertedRates
     * @param UpcomingRates $insertedUpcoming
     */
    private function renderMigration(string $className, int $timestamp, array $rates, array $upcoming, array $insertedRates, array $insertedUpcoming): string
    {
        return strtr(<<<'PHP'
<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_6;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Migration\Traits\AbstractDefaultTaxRatesMigration;

/**
 * @internal
 *
 * @phpstan-import-type Rates from AbstractDefaultTaxRatesMigration
 * @phpstan-import-type UpcomingRates from AbstractDefaultTaxRatesMigration
 */
#[Package('checkout')]
class __CLASS__ extends AbstractDefaultTaxRatesMigration
{
    public function getCreationTimestamp(): int
    {
        return __TIMESTAMP__;
    }

    /**
     * @return Rates
     */
    protected function rates(): array
    {
        return __RATES__;
    }

    /**
     * @return UpcomingRates
     */
    protected function upcoming(): array
    {
        return __UPCOMING__;
    }

    /**
     * @return Rates
     */
    protected function insertedRates(): array
    {
        return __INSERTED_RATES__;
    }

    /**
     * @return UpcomingRates
     */
    protected function insertedUpcoming(): array
    {
        return __INSERTED_UPCOMING__;
    }
}

PHP, [
            '__CLASS__' => $className,
            '__TIMESTAMP__' => (string) $timestamp,
            '__RATES__' => $this->export($rates, 2),
            '__UPCOMING__' => $this->export($upcoming, 2),
            '__INSERTED_RATES__' => $this->export($insertedRates, 2),
            '__INSERTED_UPCOMING__' => $this->export($insertedUpcoming, 2),
        ]);
    }

    /**
     * @param Rates $rates
     */
    private function renderTest(string $className, int $timestamp, array $rates): string
    {
        return strtr(<<<'PHP'
<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_6;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\Traits\AbstractDefaultTaxRatesMigration;
use Shopware\Core\Migration\V6_6\__CLASS__;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(__CLASS__::class)]
class __CLASS__Test extends TestCase
{
    use MigrationTestTrait;

    private const RATES = __RATES__;

    private Connection $connection;

    private __CLASS__ $migration;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new __CLASS__();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(__TIMESTAMP__, $this->migration->getCreationTimestamp());
    }

    public function testOwnedRulesCarryTheTargetRateAndTheUpdateIsRerunSafe(): void
    {
        // a newer generated migration on record would make the update skip, the rows come back with the rollback
        $this->connection->executeStatement(
            'DELETE FROM `migration` WHERE `class` LIKE :pattern AND `creation_timestamp` > :timestamp',
            [
                'pattern' => 'Shopware\\\\Core\\\\Migration\\\\%' . AbstractDefaultTaxRatesMigration::CLASS_SUFFIX,
                'timestamp' => $this->migration->getCreationTimestamp(),
            ]
        );

        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        $checked = 0;
        foreach (self::RATES as $iso => $groups) {
            foreach ($groups as $technicalName => $rate) {
                foreach ($this->fetchShippedTaxRates($iso, $technicalName) as $shippedTaxRate) {
                    static::assertEqualsWithDelta($rate, (float) $shippedTaxRate, 0.0001, \sprintf('%s %s', $iso, $technicalName));
                    ++$checked;
                }
            }
        }

        static::assertGreaterThan(0, $checked);
    }

    /**
     * @return list<mixed>
     */
    private function fetchShippedTaxRates(string $iso, string $technicalName): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT `tax_rule`.`shipped_tax_rate` FROM `tax_rule`
                INNER JOIN `tax` ON `tax`.`id` = `tax_rule`.`tax_id`
                INNER JOIN `country` ON `country`.`id` = `tax_rule`.`country_id`
                INNER JOIN `tax_rule_type` ON `tax_rule_type`.`id` = `tax_rule`.`tax_rule_type_id`
            WHERE `country`.`iso` = :iso
                AND `tax`.`technical_name` = :technicalName
                AND `tax_rule_type`.`technical_name` = \'entire_country\'
                AND `tax_rule`.`shipped_tax_rate` IS NOT NULL
                AND `tax_rule`.`active_from` IS NULL',
            ['iso' => $iso, 'technicalName' => $technicalName]
        );
    }
}

PHP, [
            '__CLASS__' => $className,
            '__TIMESTAMP__' => (string) $timestamp,
            '__RATES__' => $this->export($rates, 1),
        ]);
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function export(array $value, int $depth): string
    {
        if ($value === []) {
            return '[]';
        }

        $lines = [];
        foreach ($value as $key => $item) {
            $lines[] = str_repeat(self::INDENT, $depth + 1) . var_export($key, true) . ' => '
                . (\is_array($item) ? $this->export($item, $depth + 1) : var_export($item, true)) . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n" . str_repeat(self::INDENT, $depth) . ']';
    }
}
