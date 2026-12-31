<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class SalesChannelSeeder extends AbstractSeeder
{
    /**
     * The headless sales channel every installation starts with has the same id in every installation
     */
    public const DEFAULT_SALES_CHANNEL = '98432def39fc4624b33213a56b8c944d';

    private const ROOT_CATEGORY_LAYOUT = 'Default listing layout';

    public function seed(Connection $connection): void
    {
        foreach ($this->load('sales_channel_type') as $id => $type) {
            $translations = $type['translations'];
            unset($type['translations']);

            $typeId = Uuid::fromHexToBytes((string) $id);
            $this->insert($connection, 'sales_channel_type', ['id' => $typeId, ...$type]);
            $this->translate($connection, 'sales_channel_type_translation', ['sales_channel_type_id' => $typeId], $translations);
        }

        foreach ($this->load('seo_url_template') as $template) {
            $this->insert($connection, 'seo_url_template', ['id' => $this->id(), ...$template]);
        }

        $categoryId = $this->insertRootCategory($connection);
        $this->insertDefaultSalesChannel($connection, $categoryId);
    }

    private function insertRootCategory(Connection $connection): string
    {
        $version = $this->liveVersion();
        $layoutId = $this->resolveReferences($connection, '@cms_page:' . self::ROOT_CATEGORY_LAYOUT);
        \assert(\is_string($layoutId));

        $categoryId = $this->id();
        $this->insert($connection, 'category', [
            'id' => $categoryId,
            'version_id' => $version,
            'cms_page_id' => Uuid::fromHexToBytes($layoutId),
            'cms_page_version_id' => $version,
            'type' => 'page',
        ]);
        $this->translate($connection, 'category_translation', ['category_id' => $categoryId, 'category_version_id' => $version], [
            self::LOCALE_SYSTEM => ['name' => 'Home'],
            'de-DE' => ['name' => 'Home'],
        ]);

        return $categoryId;
    }

    private function insertDefaultSalesChannel(Connection $connection, string $categoryId): void
    {
        $salesChannelId = Uuid::fromHexToBytes(self::DEFAULT_SALES_CHANNEL);
        $languageIds = $this->getLanguageIds($connection);
        $currencyIds = $this->fetchIds($connection, 'currency', 'iso_code');
        $countryIds = $this->fetchIds($connection, 'country', 'iso');
        $paymentMethodIds = $this->fetchIds($connection, 'payment_method', 'technical_name');
        $shippingMethodIds = $this->fetchIds($connection, 'shipping_method', 'technical_name');

        $this->insert($connection, 'sales_channel', [
            'id' => $salesChannelId,
            'type_id' => Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_API),
            'access_key' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'active' => 1,
            'language_id' => $languageIds[self::LOCALE_SYSTEM],
            'currency_id' => $currencyIds['EUR'],
            'payment_method_id' => $paymentMethodIds['payment_cashpayment'],
            'shipping_method_id' => $shippingMethodIds['shipping_standard'],
            'country_id' => $countryIds['DE'],
            'navigation_category_id' => $categoryId,
            'navigation_category_version_id' => $this->liveVersion(),
            'customer_group_id' => Uuid::fromHexToBytes(CustomerSeeder::DEFAULT_CUSTOMER_GROUP),
        ]);
        $this->translate($connection, 'sales_channel_translation', ['sales_channel_id' => $salesChannelId], [
            self::LOCALE_SYSTEM => ['name' => 'Headless'],
            'de-DE' => ['name' => 'Headless'],
        ]);

        $assignments = [
            'sales_channel_language' => ['language_id', $languageIds, [self::LOCALE_SYSTEM, 'de-DE']],
            'sales_channel_currency' => ['currency_id', $currencyIds, ['EUR', 'USD', 'GBP']],
            'sales_channel_country' => ['country_id', $countryIds, ['DE', 'GB']],
            'sales_channel_payment_method' => ['payment_method_id', $paymentMethodIds, array_keys($paymentMethodIds)],
            'sales_channel_shipping_method' => ['shipping_method_id', $shippingMethodIds, array_keys($shippingMethodIds)],
        ];
        foreach ($assignments as $table => [$column, $ids, $keys]) {
            foreach ($keys as $key) {
                $this->insert($connection, $table, ['sales_channel_id' => $salesChannelId, $column => $ids[$key]], false);
            }
        }

        $this->insert($connection, 'sales_channel_domain', [
            'id' => $this->id(),
            'sales_channel_id' => $salesChannelId,
            'language_id' => $languageIds[self::LOCALE_SYSTEM],
            'url' => 'default.headless0',
            'currency_id' => $currencyIds['EUR'],
            'snippet_set_id' => $this->fetchIds($connection, 'snippet_set', 'iso')[self::LOCALE_SYSTEM],
        ]);

        $this->insert($connection, 'system_config', [
            'id' => $this->id(),
            'configuration_key' => 'core.newsletter.subscribeDomain',
            'configuration_value' => ['_value' => 'http://localhost'],
            'sales_channel_id' => $salesChannelId,
        ]);
    }
}
