<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_6;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * No upcoming rates exist at authoring time, so every owned row belongs to the current rate.
 *
 * @internal
 */
#[Package('checkout')]
class Migration1797947753ClassifyShippedTaxRules extends MigrationStep
{
    private const ENTIRE_COUNTRY = 'entire_country';

    /**
     * Country ISO => tax technical name => rate that is current
     *
     * @var array<string, array<string, int|float>>
     */
    private const RATES = [
        'AT' => ['standard_rate' => 20, 'reduced_rate' => 13, 'reduced_rate_2' => 10],
        'BE' => ['standard_rate' => 21, 'reduced_rate' => 12, 'reduced_rate_2' => 6],
        'BG' => ['standard_rate' => 20, 'reduced_rate' => 9],
        'CY' => ['standard_rate' => 19, 'reduced_rate' => 9, 'reduced_rate_2' => 5],
        'CZ' => ['standard_rate' => 21, 'reduced_rate' => 12, 'reduced_rate_2' => 12],
        'DE' => ['standard_rate' => 19, 'reduced_rate' => 7],
        'DK' => ['standard_rate' => 25],
        'EE' => ['standard_rate' => 24, 'reduced_rate' => 9],
        'ES' => ['standard_rate' => 21, 'reduced_rate' => 10, 'reduced_rate_2' => 4],
        'FI' => ['standard_rate' => 25.5, 'reduced_rate' => 13.5, 'reduced_rate_2' => 10],
        'FR' => ['standard_rate' => 20, 'reduced_rate' => 10, 'reduced_rate_2' => 5.5],
        'GB' => ['standard_rate' => 20, 'reduced_rate' => 5],
        'GR' => ['standard_rate' => 24, 'reduced_rate' => 13, 'reduced_rate_2' => 6],
        'HR' => ['standard_rate' => 25, 'reduced_rate' => 13, 'reduced_rate_2' => 5],
        'HU' => ['standard_rate' => 27, 'reduced_rate' => 18, 'reduced_rate_2' => 5],
        'IE' => ['standard_rate' => 23, 'reduced_rate' => 13.5, 'reduced_rate_2' => 9],
        'IT' => ['standard_rate' => 22, 'reduced_rate' => 10, 'reduced_rate_2' => 5],
        'LT' => ['standard_rate' => 21, 'reduced_rate' => 5, 'reduced_rate_2' => 5],
        'LU' => ['standard_rate' => 17, 'reduced_rate' => 8, 'reduced_rate_2' => 3],
        'LV' => ['standard_rate' => 21, 'reduced_rate' => 12, 'reduced_rate_2' => 5],
        'MT' => ['standard_rate' => 18, 'reduced_rate' => 7, 'reduced_rate_2' => 5],
        'NL' => ['standard_rate' => 21, 'reduced_rate' => 9],
        'PL' => ['standard_rate' => 23, 'reduced_rate' => 8, 'reduced_rate_2' => 5],
        'PT' => ['standard_rate' => 23, 'reduced_rate' => 13, 'reduced_rate_2' => 6],
        'RO' => ['standard_rate' => 21, 'reduced_rate' => 11, 'reduced_rate_2' => 11],
        'SE' => ['standard_rate' => 25, 'reduced_rate' => 12, 'reduced_rate_2' => 6],
        'SI' => ['standard_rate' => 22, 'reduced_rate' => 9.5, 'reduced_rate_2' => 5],
        'SK' => ['standard_rate' => 23, 'reduced_rate' => 5, 'reduced_rate_2' => 5],
    ];

    public function getCreationTimestamp(): int
    {
        return 1797947753;
    }

    public function update(Connection $connection): void
    {
        $shippedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        foreach (self::RATES as $iso => $rates) {
            foreach ($rates as $technicalName => $rate) {
                $this->classify($connection, $iso, $technicalName, $rate, $shippedAt);
            }
        }
    }

    private function classify(Connection $connection, string $iso, string $technicalName, int|float $rate, string $shippedAt): void
    {
        $connection->executeStatement(
            'UPDATE `tax_rule`
                INNER JOIN `tax` ON `tax`.`id` = `tax_rule`.`tax_id`
                INNER JOIN `country` ON `country`.`id` = `tax_rule`.`country_id`
                INNER JOIN `tax_rule_type` ON `tax_rule_type`.`id` = `tax_rule`.`tax_rule_type_id`
            SET `tax_rule`.`shipped_tax_rate` = :rate, `tax_rule`.`shipped_at` = :shippedAt
            WHERE `country`.`iso` = :iso
                AND `tax`.`technical_name` = :technicalName
                AND `tax_rule_type`.`technical_name` = :ruleType',
            [
                'rate' => $rate,
                'shippedAt' => $shippedAt,
                'iso' => $iso,
                'technicalName' => $technicalName,
                'ruleType' => self::ENTIRE_COUNTRY,
            ]
        );
    }
}
