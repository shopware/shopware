<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutDefaultReader;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionStore;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

/**
 * Lists one page of the Layout overview of the Experience Studio: the items of a workspace, a label or a view that match
 * the search and the filters, in the sort order, see {@see LayoutOverviewQuery}. The database searches, filters, sorts
 * and pages the layouts with the SQL of {@see LayoutOverviewStatement}, and only the items of the page are read in
 * full, in a fixed number of statements however many layouts, products and categories the shop has. The number of
 * statements is fixed, not their work: the counts of the views run over every layout, a sort by usage counts the
 * assignments of every listed layout, and every workspace is read for the left panel, though only with the layout ids
 * of its frames.
 *
 * It reads through the connection: the revision tables are no entities, and the usage is an aggregate. Nothing is
 * cached, so each call answers the state of the database. The default layouts come from
 * {@see ContentLayoutDefaultReader}, which reads them the way resolution does. The workspaces come from
 * {@see LayoutOverviewWorkspaceLoader}.
 *
 * The privileges of the caller hold back the names of the sales channels a layout is the default for, and what
 * {@see LayoutOverviewWorkspaceLoader} holds back of the workspaces, but never the usage: a caller who may not read
 * products or categories still gets the usage of each template, which is a number of assignments. No product or
 * category is in the answer, whatever the privileges.
 *
 * The kinds are the ones of {@see LayoutOverviewKind}. The tables and the default config key of a template kind come
 * from its assignment definition in {@see ContentLayoutAssignableIndex}.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoaderTest
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewListingTest
 *
 * @phpstan-type OverviewItem array{id: string, name: string, kind: string|null, status: string, lastEditedAt: string, createdAt: string, usage: int|null, assignedCount: int, keptLandingPageCount: int, unused: bool, default: bool, defaultSalesChannels: list<array{id: string, name: string|null}>, workspaces: list<array{id: string, name: string, change: string|null}>, labelIds: list<string>}
 * @phpstan-type OverviewWorkspace array{id: string, name: string, itemCount: int, createdAt: string, createdBy: array{id: string, name: string, avatarUrl: string|null}|null}
 * @phpstan-type OverviewPage array{
 *     items: list<OverviewItem>,
 *     total: int,
 *     totalWithoutSearch: int,
 *     page: int,
 *     selected: OverviewItem|null,
 *     views: array<string, int>,
 *     defaults: array<string, string|null>,
 *     workspaces: list<OverviewWorkspace>,
 * }
 *
 * @phpstan-import-type StoredDefaults from ContentLayoutDefaultReader
 * @phpstan-import-type OverviewWorkspaceSource from LayoutOverviewWorkspaceLoader
 * @phpstan-import-type TemplateTables from LayoutOverviewStatement
 */
#[Package('framework')]
readonly class LayoutOverviewLoader
{
    public const STATUS_PUBLISHED = 'published';

    public const STATUS_UNPUBLISHED_CHANGES = 'unpublished_changes';

    private const SALES_CHANNEL_READ_PRIVILEGE = SalesChannelDefinition::ENTITY_NAME . ':read';

    public function __construct(
        private Connection $connection,
        private LayoutOverviewWorkspaceLoader $workspaceLoader,
        private ClockInterface $clock,
        private ContentLayoutAssignableIndex $assignableIndex,
        private ContentLayoutDefaultReader $defaultReader,
    ) {
    }

    /**
     * @return OverviewPage `views` has the number of items of each view and `defaults` the default layout of each
     *                      template kind for all sales channels, both over all items
     */
    public function loadPage(LayoutOverviewQuery $query, Context $context): array
    {
        $salesChannelNames = $this->fetchSalesChannelNames($context);
        $defaults = $this->readTemplateDefaults($salesChannelNames);
        $sources = $this->workspaceLoader->load($context);
        $existingLayouts = $this->fetchRootSources([
            ...array_merge([], ...array_column($sources, 'layoutIds')),
            ...array_column($defaults, 'global'),
        ]);

        $statement = $this->createStatement($query, $defaults, $sources);
        $counts = $this->fetchCounts($statement);
        $limit = $query->limit;
        $selectedId = $query->selectedId;
        $position = $selectedId !== null ? $this->fetchPosition($statement, $selectedId) : null;
        // A page after the last one lists the last page.
        $page = $query->showSelected && $position !== null
            ? intdiv($position - 1, $limit) + 1
            : max(1, min($query->page, (int) ceil($counts['found'] / $limit)));

        $pageIds = $counts['found'] > 0 ? $this->fetchPageIds($statement, $page, $limit) : [];
        $items = $this->fetchItems(
            array_values(array_unique([...$pageIds, ...($selectedId !== null && $position !== null ? [$selectedId] : [])])),
            $statement,
            $defaults,
            // A caller who may not read the sales channels learns where a layout is the default, but not their names.
            $context->isAllowed(self::SALES_CHANNEL_READ_PRIVILEGE) ? $salesChannelNames : array_fill_keys(array_keys($salesChannelNames), null),
            $this->groupWorkspacesByLayout($sources),
        );

        $defaultLayouts = [];
        foreach ($defaults as $kind => $default) {
            $global = $default['global'];
            $defaultLayouts[$kind] = $global !== null && ($existingLayouts[$global] ?? null) === $kind ? $global : null;
        }

        return [
            'items' => array_values(array_intersect_key($items, array_flip($pageIds))),
            'total' => $counts['found'],
            'totalWithoutSearch' => $counts['listed'],
            'page' => $page,
            'selected' => $selectedId !== null && $position !== null ? $items[$selectedId] ?? null : null,
            'views' => $counts['views'],
            'defaults' => $defaultLayouts,
            'workspaces' => array_map(static fn (array $source): array => [
                'id' => $source['id'],
                'name' => $source['name'],
                'itemCount' => \count(array_intersect_key(array_flip($source['layoutIds']), $existingLayouts)),
                'createdAt' => $source['createdAt'],
                'createdBy' => $source['createdBy'],
            ], $sources),
        ];
    }

    /**
     * @param array<string, StoredDefaults> $defaults
     * @param list<OverviewWorkspaceSource> $sources
     */
    private function createStatement(LayoutOverviewQuery $query, array $defaults, array $sources): LayoutOverviewStatement
    {
        $workspace = null;
        foreach ($sources as $source) {
            if ($source['id'] === $query->workspaceId) {
                $workspace = $source;
            }
        }

        // A workspace, a label or an item that does not exist is ignored like one that a user deleted.
        $labelIds = $this->fetchLabelIds([...($query->labelId !== null ? [$query->labelId] : []), ...$query->labelIds]);
        $scopeLabelId = $workspace === null && \in_array($query->labelId, $labelIds, true) ? $query->labelId : null;

        $defaultIds = [];
        foreach ($defaults as $kind => $default) {
            $defaultIds[$kind] = array_values(array_unique(array_filter([$default['global'], ...array_values($default['salesChannels'])], 'is_string')));
        }

        return new LayoutOverviewStatement(
            $query,
            $this->templateTables(),
            $defaultIds,
            $workspace !== null ? self::validIds($workspace['layoutIds']) : null,
            $scopeLabelId,
            self::validIds(array_merge([], ...array_column($sources, 'layoutIds'))),
            array_values(array_intersect($query->labelIds, $labelIds)),
            $this->clock->now(),
        );
    }

    /**
     * The tables of each template kind, as its assignment definition names them.
     *
     * @return array<string, TemplateTables> keyed by the kind
     */
    private function templateTables(): array
    {
        $tables = [];
        foreach ($this->assignableIndex->getDefinitions() as $kind => $definition) {
            if (LayoutOverviewKind::tryFrom($kind)?->isTemplate() !== true) {
                continue;
            }

            $tables[$kind] = [
                'assignmentTable' => $definition->getEntityName(),
                'entityTable' => $definition->getContentLayoutEntityType(),
                'entityIdColumn' => $definition->getContentLayoutEntityIdColumn(),
            ];
        }

        return $tables;
    }

    /**
     * @return array{found: int, listed: int, views: array<string, int>}
     */
    private function fetchCounts(LayoutOverviewStatement $statement): array
    {
        $kinds = '';
        foreach (LayoutOverviewKind::values() as $kind) {
            $kinds .= \sprintf('COALESCE(SUM(`layout`.`root_source` = \'%1$s\'), 0) AS `%1$s`, ', $kind);
        }

        $row = $this->connection->fetchAssociative(
            <<<SQL
                SELECT COUNT(*) AS `all`,
                    {$kinds}
                    COALESCE(SUM({$statement->unused}), 0) AS `unused`,
                    COALESCE(SUM({$statement->listed}), 0) AS `listed`,
                    COALESCE(SUM(({$statement->listed}) AND ({$statement->found})), 0) AS `found`
                FROM `content_layout` `layout`
                SQL,
            $statement->params(),
            $statement->types(),
        ) ?: [];

        $views = [];
        foreach (LayoutOverviewQuery::views() as $view) {
            $views[$view] = (int) ($row[$view] ?? 0);
        }

        return ['found' => (int) ($row['found'] ?? 0), 'listed' => (int) ($row['listed'] ?? 0), 'views' => $views];
    }

    /**
     * @return int|null the position of the layout in the list, from 1, or `null` when the list does not have it
     */
    private function fetchPosition(LayoutOverviewStatement $statement, string $layoutId): ?int
    {
        $position = $this->connection->fetchOne(
            <<<SQL
                SELECT `ranked`.`position`
                FROM (
                    SELECT `listed`.`id`, ROW_NUMBER() OVER (ORDER BY {$statement->order}) AS `position`
                    FROM ({$statement->listedLayouts()}) `listed`
                ) `ranked`
                WHERE `ranked`.`id` = :selectedId
                SQL,
            [...$statement->params(), 'selectedId' => Uuid::fromHexToBytes($layoutId)],
            $statement->types(),
        );

        return $position === false ? null : (int) $position;
    }

    /**
     * @return list<string>
     */
    private function fetchPageIds(LayoutOverviewStatement $statement, int $page, int $limit): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            \sprintf(
                'SELECT LOWER(HEX(`listed`.`id`)) FROM (%s) `listed` ORDER BY %s LIMIT %d OFFSET %d',
                $statement->listedLayouts(),
                $statement->order,
                $limit,
                ($page - 1) * $limit,
            ),
            $statement->params(),
            $statement->types(),
        ));
    }

    /**
     * @param list<string> $layoutIds
     * @param array<string, StoredDefaults> $defaults
     * @param array<string, string|null> $salesChannelNames `null` for each name the caller may not read
     * @param array<string, list<array{id: string, name: string, change: string|null}>> $workspacesByLayout
     *
     * @return array<string, OverviewItem> keyed by layout id
     */
    private function fetchItems(array $layoutIds, LayoutOverviewStatement $statement, array $defaults, array $salesChannelNames, array $workspacesByLayout): array
    {
        if ($layoutIds === []) {
            return [];
        }

        $lastEditedAt = LayoutRevisionStore::LAST_EDITED_AT;
        $hasUnpublishedChanges = LayoutRevisionStore::HAS_UNPUBLISHED_CHANGES;
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT LOWER(HEX(`layout`.`id`)) AS `id`,
                    `layout`.`name`,
                    `layout`.`root_source`,
                    `layout`.`created_at`,
                    {$lastEditedAt} AS `last_edited_at`,
                    {$hasUnpublishedChanges} AS `has_unpublished_changes`,
                    {$statement->usage} AS `usage_count`,
                    {$statement->landingPageCount} AS `landing_page_count`,
                    {$statement->keptLandingPageCount} AS `kept_landing_page_count`,
                    {$statement->unused} AS `unused`
                FROM `content_layout` `layout`
                WHERE `layout`.`id` IN (:layoutIds)
                SQL,
            [...$statement->params(), 'layoutIds' => Uuid::fromHexToBytesList($layoutIds)],
            [...$statement->types(), 'layoutIds' => ArrayParameterType::BINARY],
        );
        $labelIdsByLayout = $this->fetchLabelIdsOfLayouts($layoutIds);

        $items = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $rootSource = (string) $row['root_source'];
            $default = $defaults[$rootSource] ?? null;
            $isDefault = $default !== null && $default['global'] === $id;
            $usage = $row['usage_count'] !== null ? (int) $row['usage_count'] : null;

            $items[$id] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'kind' => LayoutOverviewKind::tryFrom($rootSource)?->value,
                'status' => (bool) $row['has_unpublished_changes'] ? self::STATUS_UNPUBLISHED_CHANGES : self::STATUS_PUBLISHED,
                'lastEditedAt' => LayoutOverviewValues::formatDate((string) $row['last_edited_at']),
                'createdAt' => LayoutOverviewValues::formatDate((string) $row['created_at']),
                'usage' => $usage,
                'assignedCount' => $usage ?? (int) $row['landing_page_count'],
                'keptLandingPageCount' => (int) $row['kept_landing_page_count'],
                'unused' => (bool) $row['unused'],
                'default' => $isDefault,
                'defaultSalesChannels' => $default !== null && !$isDefault
                    ? $this->nameDefaultSalesChannels($default['salesChannels'], $id, $salesChannelNames)
                    : [],
                'workspaces' => $workspacesByLayout[$id] ?? [],
                'labelIds' => $labelIdsByLayout[$id] ?? [],
            ];
        }

        // The rows come in no particular order, so the items keep the order of the ids.
        $ordered = [];
        foreach ($layoutIds as $layoutId) {
            if (isset($items[$layoutId])) {
                $ordered[$layoutId] = $items[$layoutId];
            }
        }

        return $ordered;
    }

    /**
     * @param non-empty-list<string> $layoutIds
     *
     * @return array<string, list<string>> the labels of each layout, in the order of the label list, keyed by layout id
     */
    private function fetchLabelIdsOfLayouts(array $layoutIds): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(`mapping`.`content_layout_id`)) AS `layout_id`, LOWER(HEX(`mapping`.`content_layout_label_id`)) AS `label_id`
             FROM `content_layout_label_mapping` `mapping`
             INNER JOIN `content_layout_label` `label` ON `label`.`id` = `mapping`.`content_layout_label_id`
             WHERE `mapping`.`content_layout_id` IN (:layoutIds)
             ORDER BY `label`.`name` COLLATE utf8mb4_unicode_ci ASC, `label`.`name` ASC, `label`.`id` ASC',
            ['layoutIds' => Uuid::fromHexToBytesList($layoutIds)],
            ['layoutIds' => ArrayParameterType::BINARY],
        );

        $labelIds = [];
        foreach ($rows as $row) {
            $labelIds[(string) $row['layout_id']][] = (string) $row['label_id'];
        }

        return $labelIds;
    }

    /**
     * The workspaces of each layout, in the order of the workspaces. `change` tells what a workspace does to the
     * item. It is always `null`: a draft is not tied to a workspace, so nothing stored tells whether a workspace
     * changed an item or created it.
     *
     * @param list<OverviewWorkspaceSource> $sources
     *
     * @return array<string, list<array{id: string, name: string, change: string|null}>> keyed by layout id
     */
    private function groupWorkspacesByLayout(array $sources): array
    {
        $workspacesByLayout = [];
        foreach ($sources as $source) {
            foreach ($source['layoutIds'] as $layoutId) {
                $workspacesByLayout[$layoutId][] = ['id' => $source['id'], 'name' => $source['name'], 'change' => null];
            }
        }

        return $workspacesByLayout;
    }

    /**
     * @param list<string|null> $layoutIds
     *
     * @return array<string, string> the root source of each of the layouts that exist, keyed by layout id
     */
    private function fetchRootSources(array $layoutIds): array
    {
        $layoutIds = self::validIds($layoutIds);

        if ($layoutIds === []) {
            return [];
        }

        /** @var array<string, string> $rootSources */
        $rootSources = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(`id`)), `root_source` FROM `content_layout` WHERE `id` IN (:layoutIds)',
            ['layoutIds' => Uuid::fromHexToBytesList($layoutIds)],
            ['layoutIds' => ArrayParameterType::BINARY],
        );

        return $rootSources;
    }

    /**
     * @param list<string> $labelIds
     *
     * @return list<string> the labels of `$labelIds` that exist
     */
    private function fetchLabelIds(array $labelIds): array
    {
        $labelIds = array_values(array_unique($labelIds));

        if ($labelIds === []) {
            return [];
        }

        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(`id`)) FROM `content_layout_label` WHERE `id` IN (:labelIds)',
            ['labelIds' => Uuid::fromHexToBytesList($labelIds)],
            ['labelIds' => ArrayParameterType::BINARY],
        ));
    }

    /**
     * The defaults of each template kind that has a default config key, in the order of {@see LayoutOverviewKind}. Only
     * the sales channels that exist count.
     *
     * @param array<string, string> $salesChannelNames
     *
     * @return array<string, StoredDefaults> keyed by template kind
     */
    private function readTemplateDefaults(array $salesChannelNames): array
    {
        $defaultsByEntityType = $this->defaultReader->getDefaultsByEntityType();

        $defaults = [];
        foreach (LayoutOverviewKind::templateValues() as $kind) {
            if (isset($defaultsByEntityType[$kind])) {
                $defaults[$kind] = [
                    'global' => $defaultsByEntityType[$kind]['global'],
                    'salesChannels' => array_intersect_key($defaultsByEntityType[$kind]['salesChannels'], $salesChannelNames),
                ];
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
     * @param array<string, string|null> $salesChannelDefaults
     * @param array<string, string|null> $names
     *
     * @return list<array{id: string, name: string|null}> the sales channels whose default is `$layoutId`, by name and
     *                                                    then by id
     */
    private function nameDefaultSalesChannels(array $salesChannelDefaults, string $layoutId, array $names): array
    {
        $salesChannels = [];
        foreach ($salesChannelDefaults as $salesChannelId => $defaultLayoutId) {
            if ($defaultLayoutId === $layoutId) {
                $salesChannels[] = ['id' => (string) $salesChannelId, 'name' => $names[$salesChannelId] ?? null];
            }
        }

        usort($salesChannels, static fn (array $a, array $b): int => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);

        return $salesChannels;
    }

    /**
     * @param list<string|null> $ids
     *
     * @return list<string> the ids that can name a row, each once
     */
    private static function validIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn (?string $id): bool => $id !== null && Uuid::isValid($id))));
    }
}
