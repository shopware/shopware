<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Hasher;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1795424732FixGoogleProductExportTemplatePrice extends MigrationStep
{
    /**
     * Hasher::hash() (xxh128) of every Google body template that Shopware shipped with `product.calculatedPrices.last`:
     * all versions of `product-export-templates/google-product-search-de/body.xml.twig` and
     * `agentic-product-export-templates/google/body.xml.twig` in the Administration on trunk and the 6.5, 6.6 and 6.7 release branches,
     * and `Fixtures/productComparison-export-profiles/new-template-google.xml.twig`, which Migration1635230747UpdateProductExportTemplate wrote.
     * A stored body with one of these hashes is an unmodified shipped template. Any other body was edited and is not changed.
     */
    private const SHIPPED_TEMPLATE_HASHES = [
        '016c2dd5e2931c21fbb4f6bc42d36c5e',
        '0d6a37891f36366ce62da7cb3239fcb1',
        '10ef8801c2a9525aa6f8ef8d50e4deb1',
        '1903a00835a813c258b71cbdbba8f5e4',
        '31490d4f5edeac34a943c2ce546eca85',
        '323d71f5975053b46d1cc63666666b91',
        '4cf6de75cd4827a2c26f5dac4b3118bc',
        '4ebe7f38f90990f23e3e036ba3ce165f',
        '554dd5e1e3a32d91be2d628924969f53',
        '563a9e1c69e79f209b90ba54e89c97bb',
        '687cfb2270bc7636a95121ccf43cab8a',
        'af7eca6ddffb88c3ab57581b2992bc69',
        'afe64cd89423b7a6b8a5aa6ec59d8f88',
        'ba9db824aea5f6022ccdfe4845a9995b',
        'ddbc349cbab9e323626337bcb80b3130',
        'ea9345191fac8519dc0a410f35e799cf',
        'f7ef939246bd0e714c9c6b379d27f444',
    ];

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
            if (!\in_array(Hasher::hash($template), self::SHIPPED_TEMPLATE_HASHES, true)) {
                continue;
            }

            $connection->update(
                'product_export',
                [
                    'body_template' => str_replace(array_keys(self::PRICE_STATEMENTS), array_values(self::PRICE_STATEMENTS), $template),
                    'updated_at' => $now,
                ],
                ['id' => $id],
            );
        }
    }
}
