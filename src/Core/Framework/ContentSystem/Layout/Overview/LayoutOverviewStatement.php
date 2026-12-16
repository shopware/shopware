<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\ArrayParameterType;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The SQL of one request of the Layout overview: which layouts the list has, which of them the search finds, and the
 * order of the list, see {@see LayoutOverviewQuery}. Each fragment names the layout `layout` and binds its values to
 * {@see self::$params}, so {@see LayoutOverviewLoader} puts the fragments into its statements as they are.
 *
 * The usage of a template is the number of products or categories assigned to it, for all sales channels or for one.
 * The products and categories that use a default because they have no layout of their own do not count, so a template
 * is unused when nothing is assigned to it and it is no default for any sales channel. A page is unused when no active
 * landing page shows it.
 *
 * The tables of each template kind come from its assignment definition, see {@see LayoutOverviewLoader}. An assigned
 * entity counts only in its live version, so the entity of a template kind has versions.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewListingTest
 *
 * @phpstan-type TemplateTables array{assignmentTable: string, entityTable: string, entityIdColumn: string}
 */
#[Package('framework')]
final class LayoutOverviewStatement
{
    /**
     * The newest revision of the layout: a draft edit and a live edit each store one, while publishing a draft moves
     * the live pointer onto the draft head without storing one. A layout that no write through the revision service
     * touched yet has no revision and dates from its row.
     */
    public const LAST_EDITED_AT = 'COALESCE(
        (SELECT MAX(`revision`.`created_at`) FROM `content_layout_revision` `revision` WHERE `revision`.`content_layout_id` = `layout`.`id`),
        `layout`.`updated_at`,
        `layout`.`created_at`
    )';

    /**
     * A draft has changes once its head left the revision it was opened from.
     */
    public const HAS_UNPUBLISHED_CHANGES = 'EXISTS(
        SELECT 1 FROM `content_layout_draft` `draft`
        WHERE `draft`.`content_layout_id` = `layout`.`id` AND `draft`.`head_revision_id` <> `draft`.`base_revision_id`
    )';

    private const LANDING_PAGES = '
        FROM `landing_page_content_layout` `assignment`
        INNER JOIN `landing_page`
            ON `landing_page`.`id` = `assignment`.`landing_page_id` AND `landing_page`.`version_id` = :liveVersion
        WHERE `assignment`.`content_layout_id` = `layout`.`id`';

    /**
     * The number of entities assigned to a template, and `null` for every other layout.
     */
    public readonly string $usage;

    /**
     * The number of landing pages that show a page and that its delete deletes, and `null` for every other layout.
     */
    public readonly string $landingPageCount;

    /**
     * The number of landing pages that show a page in at least one sales channel and have something else to show, a
     * different page for all sales channels or a Shopping Experiences layout, so the delete of the page keeps them, and
     * `null` for every other layout, see {@see LayoutDeleter}.
     */
    public readonly string $keptLandingPageCount;

    /**
     * Whether nothing uses the layout, see the class description.
     */
    public readonly string $unused;

    /**
     * The layouts of the workspace, the label or the view that match the filters.
     */
    public readonly string $listed;

    /**
     * The layouts whose name has the search text.
     */
    public readonly string $found;

    /**
     * The value of a layout that the list sorts by, as `sort_key` of {@see self::listedLayouts()}.
     */
    public readonly string $sortKey;

    /**
     * The order of the list over {@see self::listedLayouts()}, named `listed`.
     */
    public readonly string $order;

    /**
     * @var array<string, mixed>
     */
    private array $params;

    /**
     * @var array<string, ArrayParameterType>
     */
    private array $types = [];

    /**
     * @param array<string, TemplateTables> $templateTables the tables of each template kind, keyed by the kind
     * @param array<string, list<string>> $defaultIds the layouts that are a default, for all sales channels or for one,
     *                                                keyed by template kind
     * @param list<string>|null $workspaceLayoutIds the layouts of the workspace the list starts from, `null` without one
     * @param string|null $scopeLabelId the label the list starts from, when it starts from no workspace
     * @param list<string> $layoutIdsInWorkspaces the layouts that are in at least one workspace
     * @param list<string> $filterLabelIds the labels of the label filter that exist
     */
    public function __construct(
        LayoutOverviewQuery $query,
        private array $templateTables,
        array $defaultIds,
        ?array $workspaceLayoutIds,
        ?string $scopeLabelId,
        array $layoutIdsInWorkspaces,
        array $filterLabelIds,
        \DateTimeInterface $now,
    ) {
        $this->params = ['liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)];
        $this->usage = $this->buildUsage();
        $this->landingPageCount = self::countLandingPages('NOT ' . LayoutDeleter::LANDING_PAGE_HAS_OTHER_CONTENT);
        $this->keptLandingPageCount = self::countLandingPages(LayoutDeleter::LANDING_PAGE_HAS_OTHER_CONTENT);
        $this->unused = $this->buildUnused($defaultIds);

        $conditions = [];
        $view = LayoutOverviewQuery::VIEW_ALL;
        if ($workspaceLayoutIds !== null) {
            $conditions[] = $this->idIn('workspaceLayoutIds', $workspaceLayoutIds);
        } elseif ($scopeLabelId !== null) {
            $conditions[] = '`layout`.`id` IN (SELECT `content_layout_id` FROM `content_layout_label_mapping` WHERE `content_layout_label_id` = :scopeLabelId)';
            $this->params['scopeLabelId'] = Uuid::fromHexToBytes($scopeLabelId);
        } else {
            $view = $query->view;
            $conditions[] = match ($view) {
                LayoutOverviewQuery::VIEW_ALL => 'TRUE',
                LayoutOverviewQuery::VIEW_UNUSED => $this->unused,
                default => '`layout`.`root_source` = ' . $this->bind('view', $view),
            };
        }

        $this->listed = $this->buildListed($conditions, $query, $layoutIdsInWorkspaces, $filterLabelIds, $now);

        $term = trim($query->term);
        $this->found = $term === '' ? 'TRUE' : '`layout`.`name` LIKE ' . $this->bind('term', '%' . addcslashes($term, '\\%_') . '%');

        $field = $query->sort ?? LayoutOverviewQuery::SORT_LAST_EDIT;
        // Each view starts with the latest edit at the top, and Unused with the oldest edit.
        $ascending = $query->sort === null
            ? $view === LayoutOverviewQuery::VIEW_UNUSED
            : $query->direction !== LayoutOverviewQuery::DIRECTION_DESC;
        $direction = $ascending ? 'ASC' : 'DESC';

        $this->sortKey = match ($field) {
            LayoutOverviewQuery::SORT_NAME => '`layout`.`name`',
            LayoutOverviewQuery::SORT_KIND => $this->buildKindRank(),
            LayoutOverviewQuery::SORT_STATUS => self::HAS_UNPUBLISHED_CHANGES,
            // A page and a layout without a kind have no usage, and come before a usage of 0 in the ascending order.
            LayoutOverviewQuery::SORT_USAGE => 'COALESCE(' . $this->usage . ', -1)',
            default => self::LAST_EDITED_AT,
        };

        // Layouts that are equal in the sort field keep the order of their names, in both directions.
        $this->order = $field === LayoutOverviewQuery::SORT_NAME
            ? "`listed`.`sort_key` {$direction}, `listed`.`id` {$direction}"
            : "`listed`.`sort_key` {$direction}, `listed`.`name` ASC, `listed`.`id` ASC";
    }

    /**
     * @return array<string, mixed> the values the fragments bind
     */
    public function params(): array
    {
        return $this->params;
    }

    /**
     * @return array<string, ArrayParameterType> the types of the values the fragments bind as lists
     */
    public function types(): array
    {
        return $this->types;
    }

    /**
     * The layouts the search finds, with the columns {@see self::$order} sorts by.
     */
    public function listedLayouts(): string
    {
        return <<<SQL
            SELECT `layout`.`id`, `layout`.`name`, {$this->sortKey} AS `sort_key`
            FROM `content_layout` `layout`
            WHERE ({$this->listed}) AND ({$this->found})
            SQL;
    }

    /**
     * @param list<string> $conditions
     * @param list<string> $layoutIdsInWorkspaces
     * @param list<string> $filterLabelIds
     */
    private function buildListed(array $conditions, LayoutOverviewQuery $query, array $layoutIdsInWorkspaces, array $filterLabelIds, \DateTimeInterface $now): string
    {
        if ($query->kinds !== []) {
            $conditions[] = '`layout`.`root_source` IN (' . $this->bind('kinds', $query->kinds, ArrayParameterType::STRING) . ')';
        }

        $statuses = array_values(array_unique($query->statuses));
        if (\count($statuses) === 1) {
            $conditions[] = ($statuses[0] === LayoutOverviewLoader::STATUS_UNPUBLISHED_CHANGES ? '' : 'NOT ') . self::HAS_UNPUBLISHED_CHANGES;
        }

        if ($query->recent) {
            $editedSince = \DateTimeImmutable::createFromInterface($now)
                ->setTimezone(new \DateTimeZone('UTC'))
                ->sub(new \DateInterval(\sprintf('P%dD', LayoutOverviewQuery::RECENT_DAYS)));
            $conditions[] = self::LAST_EDITED_AT . ' >= ' . $this->bind('editedSince', $editedSince->format('Y-m-d H:i:s.v'));
        }

        if ($query->unused) {
            $conditions[] = $this->unused;
        }

        if ($query->inWorkspace) {
            $conditions[] = $this->idIn('layoutIdsInWorkspaces', $layoutIdsInWorkspaces);
        }

        // A label that a user deleted is no filter any more, also when a saved view still names it.
        if ($filterLabelIds !== []) {
            $conditions[] = '`layout`.`id` IN (SELECT `content_layout_id` FROM `content_layout_label_mapping` WHERE `content_layout_label_id` IN ('
                . $this->bind('filterLabelIds', Uuid::fromHexToBytesList($filterLabelIds), ArrayParameterType::BINARY) . '))';
        }

        return '(' . implode(') AND (', $conditions) . ')';
    }

    private function buildUsage(): string
    {
        $cases = [];
        foreach ($this->templateTables as $kind => $tables) {
            $cases[] = \sprintf(
                'WHEN \'%s\' THEN (SELECT COUNT(DISTINCT `assignment`.`%s`) %s)',
                $kind,
                $tables['entityIdColumn'],
                $this->assignments($tables),
            );
        }

        return 'CASE `layout`.`root_source` ' . implode(' ', $cases) . ' END';
    }

    /**
     * @param array<string, list<string>> $defaultIds
     */
    private function buildUnused(array $defaultIds): string
    {
        $cases = [];
        foreach ($this->templateTables as $kind => $tables) {
            $condition = 'NOT EXISTS(SELECT 1 ' . $this->assignments($tables) . ')';

            if (($defaultIds[$kind] ?? []) !== []) {
                $condition .= ' AND `layout`.`id` NOT IN ('
                    . $this->bind($kind . 'DefaultIds', Uuid::fromHexToBytesList($defaultIds[$kind]), ArrayParameterType::BINARY) . ')';
            }

            $cases[] = \sprintf('WHEN \'%s\' THEN %s', $kind, $condition);
        }

        $cases[] = \sprintf('WHEN \'%s\' THEN NOT EXISTS(SELECT 1 %s AND `landing_page`.`active` = 1)', LayoutOverviewKind::Page->value, self::LANDING_PAGES);

        return 'CASE `layout`.`root_source` ' . implode(' ', $cases) . ' ELSE FALSE END';
    }

    /**
     * The rank of each kind in the order of {@see LayoutOverviewKind}; a layout without a kind is last.
     */
    private function buildKindRank(): string
    {
        $kinds = LayoutOverviewKind::values();
        $cases = [];
        foreach ($kinds as $rank => $kind) {
            $cases[] = \sprintf('WHEN \'%s\' THEN %d', $kind, $rank);
        }

        return \sprintf('CASE `layout`.`root_source` %s ELSE %d END', implode(' ', $cases), \count($kinds));
    }

    /**
     * The number of landing pages in the live version that show a page and meet the condition, and `null` for every
     * other layout.
     */
    private static function countLandingPages(string $condition): string
    {
        return \sprintf(
            'CASE `layout`.`root_source` WHEN \'%s\' THEN (SELECT COUNT(DISTINCT `landing_page`.`id`) %s AND %s) END',
            LayoutOverviewKind::Page->value,
            self::LANDING_PAGES,
            $condition,
        );
    }

    /**
     * The assignments of the layout whose entity exists in the live version.
     *
     * @param TemplateTables $tables
     */
    private function assignments(array $tables): string
    {
        return <<<SQL
            FROM `{$tables['assignmentTable']}` `assignment`
            INNER JOIN `{$tables['entityTable']}` `entity`
                ON `entity`.`id` = `assignment`.`{$tables['entityIdColumn']}` AND `entity`.`version_id` = :liveVersion
            WHERE `assignment`.`content_layout_id` = `layout`.`id`
            SQL;
    }

    /**
     * @param list<string> $ids
     */
    private function idIn(string $name, array $ids): string
    {
        if ($ids === []) {
            return 'FALSE';
        }

        return '`layout`.`id` IN (' . $this->bind($name, Uuid::fromHexToBytesList($ids), ArrayParameterType::BINARY) . ')';
    }

    private function bind(string $name, mixed $value, ?ArrayParameterType $type = null): string
    {
        $this->params[$name] = $value;

        if ($type !== null) {
            $this->types[$name] = $type;
        }

        return ':' . $name;
    }
}
