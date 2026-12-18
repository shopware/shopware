<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Adapter\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ConfigJsonField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reads the default layouts from the `system_config` rows of the default config keys that the assignment definitions
 * declare, see {@see ContentLayoutAssignableIndex::getDefaultConfigKeys()}. A key has a row for all sales channels,
 * and a sales channel can have a row of its own, which replaces the row for all sales channels in that sales channel,
 * also when it names no layout. Resolution reads a default the same way, through the `SystemConfigService`. The rows
 * are read only here, so a caller gets the defaults in the shape it needs and does not decode or rank a row itself.
 *
 * It reads the rows themselves, not the cached configuration, so each call answers the state of the database.
 *
 * @internal
 *
 * @phpstan-type StoredDefaults array{global: string|null, salesChannels: array<string, string|null>}
 */
#[Package('framework')]
readonly class ContentLayoutDefaultReader
{
    public function __construct(
        private ContentLayoutAssignableIndex $assignableIndex,
        private Connection $connection,
    ) {
    }

    /**
     * A layout that only the row for all sales channels names is a default also when every sales channel has a row of
     * its own: a sales channel that is created later, or that removes its own row, gets it again.
     *
     * @return list<string> the layouts that are a default, for all sales channels or for one, in lower case
     */
    public function getDefaultLayoutIds(): array
    {
        $layoutIds = [];
        foreach ($this->fetchRows(array_keys($this->assignableIndex->getDefaultConfigKeys())) as $row) {
            if ($row['layoutId'] !== null) {
                $layoutIds[$row['layoutId']] = $row['layoutId'];
            }
        }

        return array_values($layoutIds);
    }

    /**
     * The defaults of each entity type that has a default config key. `global` is the layout of the row for all sales
     * channels. `salesChannels` has the layout of each sales channel with a row of its own, keyed by the id of the
     * sales channel, and `null` where that row names no layout. Such a sales channel gets its own layout, or none,
     * instead of `global`.
     *
     * @return array<string, StoredDefaults> keyed by the entity type, also when it has no row, in the order of
     *                                       {@see ContentLayoutAssignableIndex::getDefaultConfigKeys()}
     */
    public function getDefaultsByEntityType(): array
    {
        $entityTypesByConfigKey = $this->assignableIndex->getDefaultConfigKeys();
        $globals = array_fill_keys(array_values($entityTypesByConfigKey), null);
        $salesChannels = array_fill_keys(array_values($entityTypesByConfigKey), []);

        foreach ($this->fetchRows(array_keys($entityTypesByConfigKey)) as $row) {
            $entityType = $entityTypesByConfigKey[$row['configKey']];

            if ($row['salesChannelId'] === null) {
                $globals[$entityType] = $row['layoutId'];
            } else {
                $salesChannels[$entityType][$row['salesChannelId']] = $row['layoutId'];
            }
        }

        $defaults = [];
        foreach ($globals as $entityType => $global) {
            $defaults[$entityType] = ['global' => $global, 'salesChannels' => $salesChannels[$entityType]];
        }

        return $defaults;
    }

    /**
     * The layouts that sales channels name as their own default of the entity type. Each of these sales channels keeps
     * its layout when the default for all sales channels changes.
     *
     * @return array<string, string> the layout of each sales channel whose own row names one, keyed by the id of the
     *                               sales channel. It is empty for an entity type without a default config key.
     */
    public function getSalesChannelDefaultLayoutIds(string $entityType): array
    {
        $configKey = $this->assignableIndex->getDefinition($entityType)?->getContentLayoutDefaultConfigKey();

        if ($configKey === null) {
            return [];
        }

        $layoutIds = [];
        foreach ($this->fetchRows([$configKey]) as $row) {
            if ($row['salesChannelId'] !== null && $row['layoutId'] !== null) {
                $layoutIds[$row['salesChannelId']] = $row['layoutId'];
            }
        }

        return $layoutIds;
    }

    /**
     * @param list<string> $configKeys
     *
     * @return list<array{configKey: string, salesChannelId: string|null, layoutId: string|null}> the layout of each row,
     *                                                                                            `null` when it names none
     */
    private function fetchRows(array $configKeys): array
    {
        if ($configKeys === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT `configuration_key`, LOWER(HEX(`sales_channel_id`)) AS `sales_channel_id`, `configuration_value`
                FROM `system_config`
                WHERE `configuration_key` IN (:keys)
                SQL,
            ['keys' => $configKeys],
            ['keys' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): array => [
            'configKey' => (string) $row['configuration_key'],
            'salesChannelId' => $row['sales_channel_id'] !== null ? (string) $row['sales_channel_id'] : null,
            'layoutId' => self::decodeLayoutId((string) $row['configuration_value']),
        ], $rows);
    }

    /**
     * @param string $configValue the `configuration_value` of a `system_config` row of a default layout
     *
     * @return string|null the id of the layout in lower case, or `null` when the value names no layout
     */
    private static function decodeLayoutId(string $configValue): ?string
    {
        $decoded = json_decode($configValue, true, 512, \JSON_THROW_ON_ERROR);
        $layoutId = \is_array($decoded) ? ($decoded[ConfigJsonField::STORAGE_KEY] ?? null) : null;

        if (!\is_string($layoutId)) {
            return null;
        }

        $layoutId = strtolower($layoutId);

        return Uuid::isValid($layoutId) ? $layoutId : null;
    }
}
