<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Traits;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Runtime of the generated default tax rate migrations, which are data-only subclasses.
 *
 * @internal
 *
 * @phpstan-type Rates array<string, array<string, int|float>>
 * @phpstan-type UpcomingRates array<string, array<string, array<string, int|float>>>
 */
#[Package('checkout')]
abstract class AbstractDefaultTaxRatesMigration extends MigrationStep
{
    /**
     * Shared class name suffix of all generated migrations, used to find the newest one that ran.
     */
    final public const CLASS_SUFFIX = 'DefaultTaxRates';

    private const ENTIRE_COUNTRY = 'entire_country';
    private const STANDARD_RATE = 'standard_rate';
    private const REDUCED_RATE = 'reduced_rate';
    private const REDUCED_RATE_2 = 'reduced_rate_2';

    final public function update(Connection $connection): void
    {
        $newerRan = $this->newerMigrationRan($connection);
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        if (!$newerRan) {
            $this->updateRates($connection, $now);
        }

        foreach ($this->insertedRates() as $iso => $rates) {
            // the standard rule has to exist before a reduced rule of the same country can be inserted
            uksort($rates, static fn (string $a, string $b): int => ($b === self::STANDARD_RATE) <=> ($a === self::STANDARD_RATE));
            foreach ($rates as $technicalName => $rate) {
                $this->insertRate($connection, $iso, $technicalName, $rate, $now);
            }
        }

        if ($newerRan) {
            return;
        }

        foreach ($this->insertedUpcoming() as $iso => $entries) {
            foreach ($entries as $activeFrom => $rates) {
                foreach ($rates as $technicalName => $rate) {
                    $this->insertUpcomingRate($connection, $iso, $technicalName, $activeFrom, $rate, $now);
                }
            }
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    /**
     * @return Rates ISO => technical name => current rate
     */
    abstract protected function rates(): array;

    /**
     * @return UpcomingRates ISO => 'Y-m-d' => technical name => announced rate
     */
    abstract protected function upcoming(): array;

    /**
     * @return Rates only the country and group pairs this migration introduces
     */
    abstract protected function insertedRates(): array;

    /**
     * @return UpcomingRates only the upcoming entries this migration introduces
     */
    abstract protected function insertedUpcoming(): array;

    private function newerMigrationRan(Connection $connection): bool
    {
        return (bool) $connection->fetchOne(
            'SELECT 1 FROM `migration`
            WHERE `class` LIKE :pattern
                AND `update` IS NOT NULL
                AND `creation_timestamp` > :timestamp
            LIMIT 1',
            [
                'pattern' => str_replace('\\', '\\\\', 'Shopware\\Core\\Migration\\') . '%' . self::CLASS_SUFFIX,
                'timestamp' => $this->getCreationTimestamp(),
            ]
        );
    }

    private function updateRates(Connection $connection, string $now): void
    {
        $upcoming = $this->upcoming();

        foreach ($this->rates() as $iso => $rates) {
            foreach ($rates as $technicalName => $rate) {
                $this->updateCurrentRate($connection, $iso, $technicalName, $rate, $this->upcomingDates($upcoming, $iso, $technicalName), $now);
            }
        }

        foreach ($upcoming as $iso => $entries) {
            foreach ($entries as $activeFrom => $rates) {
                foreach ($rates as $technicalName => $rate) {
                    $this->updateUpcomingRate($connection, $iso, $technicalName, $activeFrom, $rate, $now);
                }
            }
        }
    }

    /**
     * @param UpcomingRates $upcoming
     *
     * @return list<string>
     */
    private function upcomingDates(array $upcoming, string $iso, string $technicalName): array
    {
        $dates = [];
        foreach ($upcoming[$iso] ?? [] as $activeFrom => $rates) {
            if (isset($rates[$technicalName])) {
                $dates[] = (string) $activeFrom;
            }
        }

        return $dates;
    }

    /**
     * @param list<string> $upcomingDates
     */
    private function updateCurrentRate(Connection $connection, string $iso, string $technicalName, int|float $rate, array $upcomingDates, string $now): void
    {
        $this->convergeRows(
            $connection,
            $iso,
            $technicalName,
            $rate,
            $now,
            $upcomingDates === [] ? '' : 'AND (`active_from` IS NULL OR DATE(`active_from`) NOT IN (:upcomingDates))',
            $upcomingDates === [] ? [] : ['upcomingDates' => $upcomingDates],
        );
    }

    private function updateUpcomingRate(Connection $connection, string $iso, string $technicalName, string $activeFrom, int|float $rate, string $now): void
    {
        $this->convergeRows(
            $connection,
            $iso,
            $technicalName,
            $rate,
            $now,
            'AND DATE(`active_from`) = :activeFrom',
            ['activeFrom' => $activeFrom],
        );
    }

    /**
     * Sets the baseline of every owned row that differs from the target and moves `tax_rate` along where it still equals the old baseline.
     * The assignment of `tax_rate` has to stay before the one of `shipped_tax_rate`, a single-table UPDATE evaluates them from left to right.
     *
     * @param array<string, mixed> $ownership
     */
    private function convergeRows(Connection $connection, string $iso, string $technicalName, int|float $rate, string $now, string $ownershipCondition, array $ownership): void
    {
        $connection->executeStatement(
            'UPDATE `tax_rule`
            SET `tax_rate` = IF(ROUND(`tax_rate`, 3) = ROUND(`shipped_tax_rate`, 3), :rate, `tax_rate`),
                `shipped_tax_rate` = :rate,
                `shipped_at` = :now
            WHERE `tax_id` IN (SELECT `id` FROM `tax` WHERE `technical_name` = :technicalName)
                AND `country_id` IN (SELECT `id` FROM `country` WHERE `iso` = :iso)
                AND `tax_rule_type_id` IN (SELECT `id` FROM `tax_rule_type` WHERE `technical_name` = :ruleType)
                AND `shipped_tax_rate` IS NOT NULL
                AND ROUND(`shipped_tax_rate`, 3) <> ROUND(:rate, 3) '
                . $ownershipCondition,
            [
                'rate' => $rate,
                'now' => $now,
                'iso' => $iso,
                'technicalName' => $technicalName,
                'ruleType' => self::ENTIRE_COUNTRY,
            ] + $ownership,
            ['upcomingDates' => ArrayParameterType::STRING],
        );
    }

    private function insertRate(Connection $connection, string $iso, string $technicalName, int|float $rate, string $now): void
    {
        $needsStandardRule = \in_array($technicalName, [self::REDUCED_RATE, self::REDUCED_RATE_2], true);

        foreach ($this->fetchCountryIds($connection, $iso) as $countryId) {
            $connection->executeStatement(
                'INSERT INTO `tax_rule` (`id`, `tax_id`, `tax_rule_type_id`, `country_id`, `tax_rate`, `shipped_tax_rate`, `shipped_at`, `created_at`)
                SELECT :id, `tax`.`id`, `tax_rule_type`.`id`, :countryId, :rate, :rate, :now, :now
                FROM `tax`
                    INNER JOIN `tax_rule_type` ON `tax_rule_type`.`technical_name` = :ruleType
                WHERE `tax`.`technical_name` = :technicalName
                    AND NOT EXISTS (
                        SELECT 1
                        FROM `tax_rule` AS `existing_rule`
                        WHERE `existing_rule`.`country_id` = :countryId
                            AND `existing_rule`.`tax_id` = `tax`.`id`
                    )'
                . ($needsStandardRule ? '
                    AND EXISTS (
                        SELECT 1
                        FROM `tax_rule` AS `standard_rule`
                            INNER JOIN `tax` AS `standard_tax` ON `standard_tax`.`id` = `standard_rule`.`tax_id`
                        WHERE `standard_rule`.`country_id` = :countryId
                            AND `standard_tax`.`technical_name` = :standardTechnicalName
                    )' : '') . '
                LIMIT 1',
                [
                    'id' => Uuid::randomBytes(),
                    'countryId' => $countryId,
                    'rate' => $rate,
                    'now' => $now,
                    'ruleType' => self::ENTIRE_COUNTRY,
                    'technicalName' => $technicalName,
                ] + ($needsStandardRule ? ['standardTechnicalName' => self::STANDARD_RATE] : []),
            );
        }
    }

    /**
     * @return list<string>
     */
    private function fetchCountryIds(Connection $connection, string $iso): array
    {
        return array_values($connection->fetchFirstColumn('SELECT `id` FROM `country` WHERE `iso` = :iso', ['iso' => $iso]));
    }

    private function insertUpcomingRate(Connection $connection, string $iso, string $technicalName, string $activeFrom, int|float $rate, string $now): void
    {
        $dates = $this->upcomingDates($this->upcoming(), $iso, $technicalName);
        $dates = $dates === [] ? [$activeFrom] : $dates;

        foreach ($this->fetchCountryIds($connection, $iso) as $countryId) {
            $connection->executeStatement(
                'INSERT INTO `tax_rule` (`id`, `tax_id`, `tax_rule_type_id`, `country_id`, `tax_rate`, `active_from`, `shipped_tax_rate`, `shipped_at`, `created_at`)
                SELECT :id, `tax`.`id`, `tax_rule_type`.`id`, :countryId, :rate, :activeFromTime, :rate, :now, :now
                FROM `tax`
                    INNER JOIN `tax_rule_type` ON `tax_rule_type`.`technical_name` = :ruleType
                WHERE `tax`.`technical_name` = :technicalName
                    AND NOT EXISTS (
                        SELECT 1
                        FROM `tax_rule` AS `dated_rule`
                        WHERE `dated_rule`.`country_id` = :countryId
                            AND `dated_rule`.`tax_id` = `tax`.`id`
                            AND DATE(`dated_rule`.`active_from`) = :activeFrom
                    )
                    AND EXISTS (
                        SELECT 1
                        FROM `tax_rule` AS `current_rule`
                        WHERE `current_rule`.`country_id` = :countryId
                            AND `current_rule`.`tax_id` = `tax`.`id`
                            AND `current_rule`.`tax_rule_type_id` = `tax_rule_type`.`id`
                            AND `current_rule`.`shipped_tax_rate` IS NOT NULL
                            AND ROUND(`current_rule`.`tax_rate`, 3) = ROUND(`current_rule`.`shipped_tax_rate`, 3)
                            AND (`current_rule`.`active_from` IS NULL OR DATE(`current_rule`.`active_from`) NOT IN (:upcomingDates))
                    )
                LIMIT 1',
                [
                    'id' => Uuid::randomBytes(),
                    'countryId' => $countryId,
                    'rate' => $rate,
                    'now' => $now,
                    'ruleType' => self::ENTIRE_COUNTRY,
                    'technicalName' => $technicalName,
                    'activeFrom' => $activeFrom,
                    'activeFromTime' => $activeFrom . ' 00:00:00.000',
                    'upcomingDates' => $dates,
                ],
                ['upcomingDates' => ArrayParameterType::STRING],
            );
        }
    }
}
