<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1795424732FixGoogleProductExportTemplatePrice extends MigrationStep
{
    private const PRICE_STATEMENTS = [
        '{% set price = product.calculatedPrices.last %}' => '{% set price = product.calculatedPrices.first %}',
        '{%- set price = product.calculatedPrices.last -%}' => '{%- set price = product.calculatedPrices.first -%}',
    ];

    public function getCreationTimestamp(): int
    {
        return 1795424732;
    }

    public function update(Connection $connection): void
    {
        /** @var array<string, string> $templates */
        $templates = $connection->fetchAllKeyValue(
            'SELECT id, body_template FROM product_export WHERE body_template LIKE :googlePrice',
            ['googlePrice' => '%<g:price>%'],
        );

        $now = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        foreach ($templates as $id => $template) {
            $fixed = str_replace(array_keys(self::PRICE_STATEMENTS), array_values(self::PRICE_STATEMENTS), $template);

            if ($fixed === $template) {
                continue;
            }

            $connection->update(
                'product_export',
                ['body_template' => $fixed, 'updated_at' => $now],
                ['id' => $id],
            );
        }
    }
}
