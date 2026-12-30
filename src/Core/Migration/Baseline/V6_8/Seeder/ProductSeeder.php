<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class ProductSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        $manufacturerId = $this->id();
        $this->insert($connection, 'product_manufacturer', ['id' => $manufacturerId, 'version_id' => $this->liveVersion()]);
        $this->translate($connection, 'product_manufacturer_translation', ['product_manufacturer_id' => $manufacturerId, 'product_manufacturer_version_id' => $this->liveVersion()], [
            self::LOCALE_SYSTEM => ['name' => 'shopware AG'],
            'de-DE' => ['name' => 'shopware AG'],
        ]);

        $featureSetId = $this->id();
        $this->insert($connection, 'product_feature_set', [
            'id' => $featureSetId,
            'features' => [['id' => 'd45b40f6a99c4c2abe66c410369b9d3c', 'name' => 'referencePrice', 'type' => 'referencePrice', 'position' => 1]],
        ]);
        $this->translate($connection, 'product_feature_set_translation', ['product_feature_set_id' => $featureSetId], [
            self::LOCALE_SYSTEM => ['name' => 'Default', 'description' => 'Default template displaying the product\'s price per scale unit'],
            'de-DE' => ['name' => 'Standard', 'description' => 'Standardtemplate, hebt den Grundpreis des Produkts hervor'],
        ]);

        $this->insertEntities($connection, 'product_sorting', 'url_key', $this->load('product_sorting'));

        $languageIds = $this->getLanguageIds($connection);
        foreach ($this->load('product_search_config') as $locale => $config) {
            $fields = $config['fields'];
            unset($config['fields']);

            $configId = $this->id();
            $this->insert($connection, 'product_search_config', ['id' => $configId, 'language_id' => $languageIds[$locale], ...$config]);

            foreach ($fields as $field => $settings) {
                $this->insert($connection, 'product_search_config_field', ['id' => $this->id(), 'product_search_config_id' => $configId, 'field' => $field, ...$settings]);
            }
        }

        foreach ($this->load('measurement_system') as $technicalName => $system) {
            $systemId = $this->insertEntities($connection, 'measurement_system', 'technical_name', [$technicalName => ['translations' => $system['translations']]])[$technicalName];

            foreach ($system['units'] as $shortName => $unit) {
                $this->insertEntities($connection, 'measurement_display_unit', 'short_name', [$shortName => ['measurement_system_id' => $systemId, ...$unit]]);
            }
        }

        $this->insertEntities($connection, 'import_export_profile', 'technical_name', $this->load('import_export_profile'));
    }
}
