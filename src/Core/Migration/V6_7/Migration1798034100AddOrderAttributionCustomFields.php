<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1798034100AddOrderAttributionCustomFields extends MigrationStep
{
    private const SET_NAME = 'sw_order_attribution';

    private const FIELDS = [
        'sw_referral_source' => ['en-GB' => 'Source', 'de-DE' => 'Quelle'],
        'sw_utm_source' => ['en-GB' => 'UTM source', 'de-DE' => 'UTM-Quelle'],
        'sw_utm_medium' => ['en-GB' => 'UTM medium', 'de-DE' => 'UTM-Medium'],
        'sw_utm_campaign' => ['en-GB' => 'UTM campaign', 'de-DE' => 'UTM-Kampagne'],
        'sw_utm_term' => ['en-GB' => 'UTM term', 'de-DE' => 'UTM-Suchbegriff'],
        'sw_utm_content' => ['en-GB' => 'UTM content', 'de-DE' => 'UTM-Inhalt'],
        'sw_referrer' => ['en-GB' => 'Referring website', 'de-DE' => 'Verweisende Website'],
    ];

    public function getCreationTimestamp(): int
    {
        return 1798034100;
    }

    public function update(Connection $connection): void
    {
        $setId = $connection->fetchOne('SELECT `id` FROM `custom_field_set` WHERE `name` = :name', ['name' => self::SET_NAME]);
        if ($setId !== false) {
            return;
        }

        $connection->transactional(function (Connection $connection): void {
            $this->createCustomFieldSet($connection);
        });
    }

    private function createCustomFieldSet(Connection $connection): void
    {
        $createdAt = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $setId = Uuid::randomBytes();

        $connection->insert('custom_field_set', [
            'id' => $setId,
            'name' => self::SET_NAME,
            'config' => Json::encode(['label' => ['en-GB' => 'Order source', 'de-DE' => 'Herkunft der Bestellung'], 'translated' => true]),
            'global' => 1,
            'created_at' => $createdAt,
        ]);

        $connection->insert('custom_field_set_relation', [
            'id' => Uuid::randomBytes(),
            'set_id' => $setId,
            'entity_name' => 'order',
            'created_at' => $createdAt,
        ]);

        $position = 0;
        foreach (self::FIELDS as $name => $label) {
            ++$position;

            if ($connection->fetchOne('SELECT 1 FROM `custom_field` WHERE `name` = :name', ['name' => $name]) !== false) {
                continue;
            }

            $connection->insert('custom_field', [
                'id' => Uuid::randomBytes(),
                'name' => $name,
                'type' => 'text',
                'config' => Json::encode([
                    'type' => 'text',
                    'label' => $label,
                    'componentName' => 'sw-field',
                    'customFieldType' => 'text',
                    'customFieldPosition' => $position,
                ]),
                'store_api_aware' => 0,
                'set_id' => $setId,
                'created_at' => $createdAt,
            ]);
        }
    }
}
