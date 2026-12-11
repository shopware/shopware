<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ConfigJsonField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reads what the Layout overview of the Experience Studio shows of every content layout, in a fixed number of
 * statements however many layouts, products and categories the shop has. It reads through the connection: the
 * revision tables are no entities, and the usage is an aggregate over every product and category. Nothing is cached,
 * so each call answers the state of the database.
 *
 * The usage of a template is computed by {@see LayoutUsageCalculator}; the default layouts are read from the
 * `system_config` rows themselves, where a row of a sales channel replaces the row for all sales channels.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoaderTest
 *
 * @phpstan-type OverviewItem array{id: string, name: string, kind: string|null, status: string, lastEditedAt: string, createdAt: string, usage: int|null, assignedCount: int, unused: bool, default: bool, defaultSalesChannels: list<array{id: string, name: string}>}
 */
#[Package('framework')]
readonly class LayoutOverviewLoader
{
    public const STATUS_PUBLISHED = 'published';

    public const STATUS_UNPUBLISHED_CHANGES = 'unpublished_changes';

    /**
     * The templates: the kinds whose entities fall back to a default layout, so their usage is resolved. `variants`
     * names the kinds whose `parent_id` makes an entity a variant of another.
     */
    private const TEMPLATE_KINDS = [
        ProductContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE => [
            'assignmentTable' => ProductContentLayoutDefinition::ENTITY_NAME,
            'entityTable' => 'product',
            'variants' => true,
            'defaultConfigKey' => ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT,
        ],
        CategoryContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE => [
            'assignmentTable' => CategoryContentLayoutDefinition::ENTITY_NAME,
            'entityTable' => 'category',
            'variants' => false,
            'defaultConfigKey' => CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT,
        ],
    ];

    private const PAGE_KIND = LandingPageContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE;

    public function __construct(
        private Connection $connection,
        private LayoutUsageCalculator $usageCalculator,
    ) {
    }

    /**
     * @return list<OverviewItem> one item per content layout, by name
     */
    public function load(Context $context): array
    {
        $layouts = $this->fetchLayouts();

        if ($layouts === []) {
            return [];
        }

        $salesChannelNames = $this->fetchSalesChannelNames($context);
        $defaults = $this->fetchDefaults();
        $pages = $this->fetchLandingPageAssignments();

        $templates = [];
        foreach (self::TEMPLATE_KINDS as $kind => $template) {
            $assignments = $this->fetchAssignments($template['assignmentTable'], $template['entityTable'], $template['variants']);
            $default = $defaults[$template['defaultConfigKey']] ?? ['global' => null, 'salesChannels' => []];
            $salesChannelDefaults = array_intersect_key($default['salesChannels'], $salesChannelNames);

            $templates[$kind] = [
                'usage' => $this->usageCalculator->calculate(
                    array_map('strval', array_keys($salesChannelNames)),
                    $default['global'],
                    $salesChannelDefaults,
                    $assignments,
                    $this->fetchUnitCount($template['entityTable'], $template['variants']),
                ),
                'assigned' => $this->countAssignedEntities($assignments),
                'default' => $default['global'],
                'salesChannelDefaults' => $salesChannelDefaults,
            ];
        }

        $items = [];
        foreach ($layouts as $layout) {
            $id = (string) $layout['id'];
            $rootSource = (string) $layout['root_source'];
            $template = $templates[$rootSource] ?? null;
            $isPage = $rootSource === self::PAGE_KIND;

            $usage = $template !== null ? $template['usage'][$id] ?? 0 : null;
            $isDefault = $template !== null && $template['default'] === $id;

            $items[] = [
                'id' => $id,
                'name' => (string) $layout['name'],
                'kind' => $template !== null || $isPage ? $rootSource : null,
                'status' => (bool) $layout['has_unpublished_changes'] ? self::STATUS_UNPUBLISHED_CHANGES : self::STATUS_PUBLISHED,
                'lastEditedAt' => $this->formatDate((string) $layout['last_edited_at']),
                'createdAt' => $this->formatDate((string) $layout['created_at']),
                'usage' => $usage,
                'assignedCount' => $isPage ? $pages[$id]['assigned'] ?? 0 : ($template !== null ? $template['assigned'][$id] ?? 0 : 0),
                'unused' => $isPage ? !($pages[$id]['active'] ?? false) : $usage === 0,
                'default' => $isDefault,
                'defaultSalesChannels' => $template !== null && !$isDefault
                    ? $this->nameDefaultSalesChannels($template['salesChannelDefaults'], $id, $salesChannelNames)
                    : [],
            ];
        }

        return $items;
    }

    /**
     * The last edit is the newest revision of the layout: a draft edit and a live edit each store one, while
     * publishing a draft moves the live pointer onto the draft head without storing one. A layout that no write
     * through the revision service touched yet has no revision and dates from its row. A draft has changes once its
     * head left the revision it was opened from.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchLayouts(): array
    {
        return $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT LOWER(HEX(`layout`.`id`)) AS `id`,
                    `layout`.`name`,
                    `layout`.`root_source`,
                    `layout`.`created_at`,
                    COALESCE(
                        (SELECT MAX(`revision`.`created_at`) FROM `content_layout_revision` `revision` WHERE `revision`.`content_layout_id` = `layout`.`id`),
                        `layout`.`updated_at`,
                        `layout`.`created_at`
                    ) AS `last_edited_at`,
                    EXISTS(
                        SELECT 1 FROM `content_layout_draft` `draft`
                        WHERE `draft`.`content_layout_id` = `layout`.`id` AND `draft`.`head_revision_id` <> `draft`.`base_revision_id`
                    ) AS `has_unpublished_changes`
                FROM `content_layout` `layout`
                ORDER BY `layout`.`name`, `layout`.`id`
                SQL,
        );
    }

    /**
     * The assignments of the entities that exist in the live version; an entity of a kind without variants has no
     * parent.
     *
     * @return list<array{entityId: string, parentId: string|null, salesChannelId: string|null, layoutId: string}>
     */
    private function fetchAssignments(string $assignmentTable, string $entityTable, bool $variants): array
    {
        $parent = $variants ? 'LOWER(HEX(`entity`.`parent_id`))' : 'NULL';

        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT LOWER(HEX(`entity`.`id`)) AS `entity_id`,
                    {$parent} AS `parent_id`,
                    LOWER(HEX(`assignment`.`sales_channel_id`)) AS `sales_channel_id`,
                    LOWER(HEX(`assignment`.`content_layout_id`)) AS `layout_id`
                FROM `{$assignmentTable}` `assignment`
                INNER JOIN `{$entityTable}` `entity`
                    ON `entity`.`id` = `assignment`.`{$entityTable}_id` AND `entity`.`version_id` = :liveVersion
                SQL,
            ['liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );

        return array_map(static fn (array $row): array => [
            'entityId' => (string) $row['entity_id'],
            'parentId' => $row['parent_id'] !== null ? (string) $row['parent_id'] : null,
            'salesChannelId' => $row['sales_channel_id'] !== null ? (string) $row['sales_channel_id'] : null,
            'layoutId' => (string) $row['layout_id'],
        ], $rows);
    }

    /**
     * The number of entities a usage can count: a variant counts with its parent, see {@see LayoutUsageCalculator}.
     */
    private function fetchUnitCount(string $entityTable, bool $variants): int
    {
        $withoutParent = $variants ? 'AND `parent_id` IS NULL' : '';

        return (int) $this->connection->fetchOne(
            <<<SQL
                SELECT COUNT(*) FROM `{$entityTable}` WHERE `version_id` = :liveVersion {$withoutParent}
                SQL,
            ['liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );
    }

    /**
     * @return array<string, array{assigned: int, active: bool}> keyed by layout id
     */
    private function fetchLandingPageAssignments(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT LOWER(HEX(`assignment`.`content_layout_id`)) AS `layout_id`,
                    COUNT(DISTINCT `landing_page`.`id`) AS `assigned`,
                    MAX(`landing_page`.`active`) AS `active`
                FROM `landing_page_content_layout` `assignment`
                INNER JOIN `landing_page`
                    ON `landing_page`.`id` = `assignment`.`landing_page_id` AND `landing_page`.`version_id` = :liveVersion
                GROUP BY `assignment`.`content_layout_id`
                SQL,
            ['liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );

        $pages = [];
        foreach ($rows as $row) {
            $pages[(string) $row['layout_id']] = ['assigned' => (int) $row['assigned'], 'active' => (bool) $row['active']];
        }

        return $pages;
    }

    /**
     * The default layout of each config key as resolution reads it: the row of a sales channel replaces the row for
     * all sales channels, also when it names no layout.
     *
     * @return array<string, array{global: string|null, salesChannels: array<string, string|null>}> keyed by config key
     */
    private function fetchDefaults(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT `configuration_key`, LOWER(HEX(`sales_channel_id`)) AS `sales_channel_id`, `configuration_value`
                FROM `system_config`
                WHERE `configuration_key` IN (:keys)
                SQL,
            ['keys' => array_column(self::TEMPLATE_KINDS, 'defaultConfigKey')],
            ['keys' => ArrayParameterType::STRING],
        );

        $defaults = [];
        foreach ($rows as $row) {
            $key = (string) $row['configuration_key'];
            $value = json_decode((string) $row['configuration_value'], true, 512, \JSON_THROW_ON_ERROR)[ConfigJsonField::STORAGE_KEY] ?? null;
            $layoutId = \is_string($value) && $value !== '' ? $value : null;

            $defaults[$key] ??= ['global' => null, 'salesChannels' => []];

            if ($row['sales_channel_id'] === null) {
                $defaults[$key]['global'] = $layoutId;
            } else {
                $defaults[$key]['salesChannels'][(string) $row['sales_channel_id']] = $layoutId;
            }
        }

        return $defaults;
    }

    /**
     * @return array<string, string> the name of every sales channel in the first language of the context that has
     *                               one, keyed by sales channel id
     */
    private function fetchSalesChannelNames(Context $context): array
    {
        $languageChain = array_values(array_unique([...$context->getLanguageIdChain(), Defaults::LANGUAGE_SYSTEM]));

        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT LOWER(HEX(`sales_channel`.`id`)) AS `id`,
                    LOWER(HEX(`translation`.`language_id`)) AS `language_id`,
                    `translation`.`name`
                FROM `sales_channel`
                LEFT JOIN `sales_channel_translation` `translation`
                    ON `translation`.`sales_channel_id` = `sales_channel`.`id` AND `translation`.`language_id` IN (:languageIds)
                SQL,
            ['languageIds' => Uuid::fromHexToBytesList($languageChain)],
            ['languageIds' => ArrayParameterType::BINARY],
        );

        $priorities = array_flip($languageChain);
        $names = [];
        $found = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $priority = $row['name'] !== null ? $priorities[(string) $row['language_id']] : \PHP_INT_MAX;

            if (!isset($found[$id]) || $priority < $found[$id]) {
                $found[$id] = $priority;
                $names[$id] = (string) $row['name'];
            }
        }

        return $names;
    }

    /**
     * @param list<array{entityId: string, parentId: string|null, salesChannelId: string|null, layoutId: string}> $assignments
     *
     * @return array<string, int> the number of entities assigned to a layout in any sales channel, keyed by layout id
     */
    private function countAssignedEntities(array $assignments): array
    {
        $entities = [];
        foreach ($assignments as $assignment) {
            $entities[$assignment['layoutId']][$assignment['entityId']] = true;
        }

        return array_map(\count(...), $entities);
    }

    /**
     * @param array<string, string|null> $salesChannelDefaults
     * @param array<string, string> $names
     *
     * @return list<array{id: string, name: string}> the sales channels whose default is `$layoutId`, by name
     */
    private function nameDefaultSalesChannels(array $salesChannelDefaults, string $layoutId, array $names): array
    {
        $salesChannels = [];
        foreach ($salesChannelDefaults as $salesChannelId => $defaultLayoutId) {
            if ($defaultLayoutId === $layoutId) {
                $salesChannels[] = ['id' => (string) $salesChannelId, 'name' => $names[$salesChannelId] ?? ''];
            }
        }

        usort($salesChannels, static fn (array $a, array $b): int => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);

        return $salesChannels;
    }

    private function formatDate(string $value): string
    {
        return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }
}
