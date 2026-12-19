<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutDeleter;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Which items one page of the Layout overview lists, and in which order: the database searches, filters, sorts and
 * pages the layouts. {@see LayoutOverviewLoaderTest} covers what the Overview answers of each item.
 *
 * @internal
 */
#[Package('framework')]
class LayoutOverviewListingTest extends TestCase
{
    use ClockSensitiveTrait;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use LayoutOverviewFixtureBehaviour;
    use SalesChannelApiTestBehaviour;

    private const NOW = '2026-12-15 12:00:00';

    protected function setUp(): void
    {
        $this->setUpOverviewFixtures();
    }

    protected function tearDown(): void
    {
        $this->unsetDefaults();
    }

    #[Group('spec:ES-OVERVIEW-001')]
    #[TestDox('lists each layout in All and in the view of its kind')]
    public function testViewsListTheItemsOfTheirKind(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Category', 'category');
        $this->fixtures->createLayout('Summer sale', 'landing_page');

        $page = $this->loadPage(new LayoutOverviewQuery(sort: LayoutOverviewQuery::SORT_NAME));

        static::assertSame(['all' => 3, 'product' => 1, 'category' => 1, 'landing_page' => 1], \array_slice($page['views'], 0, 4));
        static::assertSame(['Category', 'Product Detail', 'Summer sale'], self::names($page));
        static::assertSame(['Product Detail'], self::names($this->loadPage(new LayoutOverviewQuery(view: 'product'))));
        static::assertSame(['Category'], self::names($this->loadPage(new LayoutOverviewQuery(view: 'category'))));
        static::assertSame(['Summer sale'], self::names($this->loadPage(new LayoutOverviewQuery(view: 'landing_page'))));
    }

    #[Group('spec:ES-OVERVIEW-036')]
    #[TestDox('lists a layout without a kind only in All')]
    public function testLayoutWithoutKindIsOnlyInAll(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Category', 'category');
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Blog post', 'none');

        $page = $this->loadPage(new LayoutOverviewQuery());

        static::assertSame(['all' => 4, 'product' => 1, 'category' => 1, 'landing_page' => 1, 'unused' => 3], $page['views']);
        static::assertContains('Blog post', self::names($page));

        foreach (['product', 'category', 'landing_page', 'unused'] as $view) {
            static::assertNotContains('Blog post', self::names($this->loadPage(new LayoutOverviewQuery(view: $view))), $view);
        }
    }

    #[Group('spec:ES-OVERVIEW-002')]
    #[Group('spec:ES-OVERVIEW-004')]
    #[TestDox('counts and lists the unused items in Unused, and no default, and keeps each item published whatever its usage')]
    public function testUnusedListsTheUnusedItems(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->fixtures->createLayout('Product Detail Old', 'product');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');
        [$easelId, $brushId] = $this->createProducts(2);
        $this->assignProducts([$easelId], 'Product Detail Wide');

        $templates = $this->loadPage(new LayoutOverviewQuery(view: 'product', sort: 'name'))['items'];
        static::assertSame(
            ['Product Detail' => 'published', 'Product Detail Old' => 'published', 'Product Detail Wide' => 'published'],
            array_column($templates, 'status', 'name'),
        );
        static::assertSame(
            ['Product Detail' => false, 'Product Detail Old' => true, 'Product Detail Wide' => false],
            array_column($templates, 'unused', 'name'),
        );

        $page = $this->loadPage(new LayoutOverviewQuery(view: LayoutOverviewQuery::VIEW_UNUSED));

        static::assertSame(1, $page['views']['unused']);
        static::assertSame(['Product Detail Old'], self::names($page));

        $this->assignProducts([$brushId], 'Product Detail Old');

        static::assertSame(0, $this->loadPage(new LayoutOverviewQuery())['views']['unused']);
    }

    #[Group('spec:ES-OVERVIEW-007')]
    #[TestDox('searches the names of the items in the current view')]
    public function testSearchLooksInTheCurrentView(): void
    {
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Inspiration', 'landing_page');
        $this->fixtures->createLayout('Sale category', 'category');

        static::assertSame(['Summer sale'], self::names($this->loadPage(new LayoutOverviewQuery(view: 'landing_page', term: 'sale'))));

        $pages = $this->loadPage(new LayoutOverviewQuery(view: 'landing_page', term: 'category'));
        static::assertSame(0, $pages['total']);
        static::assertSame(2, $pages['totalWithoutSearch']);

        static::assertSame(['Sale category'], self::names($this->loadPage(new LayoutOverviewQuery(term: 'category'))));
    }

    #[TestDox('searches without regard to case and to the spaces around the search text, and finds wildcards as text')]
    public function testSearchIgnoresCaseAndSurroundingSpaces(): void
    {
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Inspiration', 'landing_page');
        $this->fixtures->createLayout('Sale 50%', 'landing_page');

        static::assertSame(['Summer sale'], self::names($this->loadPage(new LayoutOverviewQuery(term: '  SUMMER '))));
        static::assertCount(3, $this->loadPage(new LayoutOverviewQuery(term: '   '))['items']);
        static::assertSame(['Sale 50%'], self::names($this->loadPage(new LayoutOverviewQuery(term: '%'))));
        static::assertSame([], self::names($this->loadPage(new LayoutOverviewQuery(term: 'Summer_sale'))));
    }

    #[Group('spec:ES-OVERVIEW-011')]
    #[TestDox('starts each view with the latest edit and Unused with the oldest edit, and sorts by usage in both directions')]
    public function testViewsStartWithTheLatestEditAndUnusedWithTheOldest(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product', createdAt: '2026-12-01 09:00:00');
        $this->fixtures->createLayout('Product Detail Wide', 'product', createdAt: '2026-12-10 09:00:00');
        $this->fixtures->createLayout('Product Detail Old', 'product', createdAt: '2026-03-12 09:00:00');
        $this->fixtures->createLayout('Black Week', 'landing_page', createdAt: '2026-12-14 09:00:00');
        $productIds = $this->createProducts(5);
        $this->assignProducts(\array_slice($productIds, 0, 3), 'Product Detail');
        $this->assignProducts(\array_slice($productIds, 3, 2), 'Product Detail Wide');

        static::assertSame('Product Detail Wide', self::names($this->loadPage(new LayoutOverviewQuery(view: 'product')))[0]);
        static::assertSame(
            ['Product Detail', 'Product Detail Wide', 'Product Detail Old'],
            self::names($this->loadPage(new LayoutOverviewQuery(view: 'product', sort: 'usage', direction: 'desc'))),
        );
        static::assertSame(
            ['Product Detail Old', 'Product Detail Wide', 'Product Detail'],
            self::names($this->loadPage(new LayoutOverviewQuery(view: 'product', sort: 'usage', direction: 'asc'))),
        );
        static::assertSame(['Product Detail Old', 'Black Week'], self::names($this->loadPage(new LayoutOverviewQuery(view: 'unused'))));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function sortProvider(): iterable
    {
        yield 'names, with the numbers in them as text' => ['name', 'asc', ['Page 10', 'Page 2', 'Product Detail', 'Spring', 'Without kind']];
        yield 'names in reverse' => ['name', 'desc', ['Without kind', 'Spring', 'Product Detail', 'Page 2', 'Page 10']];
        yield 'kinds, then the names of equal kinds' => ['kind', 'asc', ['Product Detail', 'Spring', 'Page 10', 'Page 2', 'Without kind']];
        yield 'kinds in reverse, still by name for equal kinds' => ['kind', 'desc', ['Without kind', 'Page 10', 'Page 2', 'Spring', 'Product Detail']];
        yield 'statuses, published first' => ['status', 'asc', ['Page 2', 'Product Detail', 'Without kind', 'Page 10', 'Spring']];
        yield 'usage, without a usage below 0' => ['usage', 'asc', ['Page 10', 'Page 2', 'Without kind', 'Spring', 'Product Detail']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('sortProvider')]
    #[TestDox('sorts by $field $direction')]
    public function testSortsByEachField(string $field, string $direction, array $expected): void
    {
        $this->fixtures->createLayout('Spring', 'category');
        $this->fixtures->createLayout('Page 10', 'landing_page');
        $this->fixtures->createLayout('Without kind', 'none');
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Page 2', 'landing_page');
        $this->changeWithoutPublishing('Spring');
        $this->changeWithoutPublishing('Page 10');
        $this->assignProducts($this->createProducts(1), 'Product Detail');

        static::assertSame($expected, self::names($this->loadPage(new LayoutOverviewQuery(sort: $field, direction: $direction))));
    }

    #[TestDox('lists the items that match one value of each filter that is set')]
    #[Group('spec:ES-OVERVIEW-016')]
    public function testFiltersCombine(): void
    {
        foreach (['Summer sale', 'Inspiration', 'Black Week'] as $name) {
            $this->fixtures->createLayout($name, 'landing_page');
        }
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Blog post', 'none');
        $this->changeWithoutPublishing('Black Week');

        $query = static fn (array $kinds, array $statuses): LayoutOverviewQuery => new LayoutOverviewQuery(kinds: $kinds, statuses: $statuses, sort: 'name');

        static::assertSame(
            ['Black Week', 'Inspiration', 'Product Detail', 'Summer sale'],
            self::names($this->loadPage($query(['landing_page', 'product'], []))),
        );
        static::assertSame(
            ['Inspiration', 'Product Detail', 'Summer sale'],
            self::names($this->loadPage($query(['landing_page', 'product'], ['published']))),
        );
        static::assertSame(['Black Week'], self::names($this->loadPage($query([], ['unpublished_changes']))));
        static::assertSame(['Product Detail'], self::names($this->loadPage($query(['product'], ['published']))));
    }

    #[Group('spec:ES-OVERVIEW-026')]
    #[Group('spec:ES-OVERVIEW-040')]
    #[TestDox('lists the items of a view that match the search and the filter in the sort order, and answers the selected item')]
    public function testSearchFilterAndSortCombine(): void
    {
        $this->fixtures->createLayout('Summer sale', 'landing_page', createdAt: '2026-12-10 09:00:00');
        $this->fixtures->createLayout('Black Week Sale', 'landing_page');
        $this->fixtures->createLayout('Imprint', 'landing_page');
        $this->fixtures->createLayout('Sale category', 'category');
        $this->changeWithoutPublishing('Black Week Sale');
        $query = new LayoutOverviewQuery(view: 'landing_page', term: 'sale', statuses: ['published'], sort: 'name', selectedId: $this->ids->get('Summer sale'));

        $page = $this->loadPage($query);
        static::assertSame(['Summer sale'], self::names($page));
        static::assertSame('Summer sale', $page['selected']['name'] ?? null);

        $this->fixtures->createLayout('Autumn sale', 'landing_page', createdAt: '2026-12-01 09:00:00');

        static::assertSame(['Autumn sale', 'Summer sale'], self::names($this->loadPage($query)));
    }

    #[Group('spec:ES-OVERVIEW-039')]
    #[TestDox('starts a view with a filter with the latest edit, and lists all items of the view without the filter')]
    public function testFilteredViewStartsWithTheLatestEdit(): void
    {
        $this->fixtures->createLayout('Imprint', 'landing_page', createdAt: '2026-03-12 09:00:00');
        $this->fixtures->createLayout('Summer sale', 'landing_page', createdAt: '2026-12-10 09:00:00');
        $this->fixtures->createLayout('Black Week Sale', 'landing_page', createdAt: '2026-11-20 09:00:00');
        $this->changeWithoutPublishing('Black Week Sale', '2026-12-12 09:00:00');

        static::assertSame(['Summer sale', 'Imprint'], self::names($this->loadPage(new LayoutOverviewQuery(view: 'landing_page', statuses: ['published']))));
        static::assertSame(['Black Week Sale', 'Summer sale', 'Imprint'], self::names($this->loadPage(new LayoutOverviewQuery(view: 'landing_page'))));
    }

    #[TestDox('filters the items of the last 7 days, the unused items and the items in a workspace')]
    public function testFlagFilters(): void
    {
        $this->fixtures->createLayout('Edited a week ago', 'product', createdAt: '2026-12-08 12:00:00');
        $this->fixtures->createLayout('Edited before', 'product', createdAt: '2026-12-08 11:59:59');
        $this->fixtures->createLayout('In a workspace', 'category', createdAt: '2026-11-01 09:00:00');
        $this->assignProducts($this->createProducts(1), 'Edited a week ago');
        $this->assignNewCategory('Sale', 'In a workspace');
        $this->fixtures->createWorkspace('Spring collection', ['In a workspace']);
        static::mockTime(new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')));

        static::assertSame(['Edited a week ago'], self::names($this->loadPage(new LayoutOverviewQuery(recent: true))));
        static::assertSame(['Edited before'], self::names($this->loadPage(new LayoutOverviewQuery(unused: true))));
        static::assertSame(['In a workspace'], self::names($this->loadPage(new LayoutOverviewQuery(inWorkspace: true))));
    }

    #[Group('spec:ES-WORKSPACES-005')]
    #[TestDox('filters the items that any workspace shows, and names the workspaces of each item')]
    public function testWorkspaceFilterListsTheItemsOfEachWorkspace(): void
    {
        foreach (['Shipping', 'Community', 'Summer sale'] as $name) {
            $this->fixtures->createLayout($name, 'landing_page');
        }
        $this->fixtures->createWorkspace('Service pages', ['Shipping']);
        $this->fixtures->createWorkspace('Hero ideas', ['Community']);

        $items = $this->loadPage(new LayoutOverviewQuery(inWorkspace: true, sort: 'name'))['items'];

        static::assertSame(['Community', 'Shipping'], array_column($items, 'name'));
        static::assertSame(
            [['Hero ideas'], ['Service pages']],
            array_map(static fn (array $item): array => array_column($item['workspaces'], 'name'), $items),
        );
    }

    #[TestDox('filters by the labels that exist, and not at all when none of them exists')]
    public function testLabelFilterIgnoresDeletedLabels(): void
    {
        $this->fixtures->createLayout('Imprint', 'landing_page');
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->createLabel('Legal', ['Imprint']);
        $this->createLabel('Campaign', ['Summer sale']);

        $labelled = new LayoutOverviewQuery(labelIds: [$this->ids->get('Legal'), $this->ids->get('Campaign'), Uuid::randomHex()], sort: 'name');
        static::assertSame(['Imprint', 'Summer sale'], self::names($this->loadPage($labelled)));
        static::assertCount(3, $this->loadPage(new LayoutOverviewQuery(labelIds: [Uuid::randomHex()]))['items']);
    }

    #[Group('spec:ES-MANAGE-019')]
    #[TestDox('lists all pages for a saved view that filters by pages and by a label, after the label is deleted')]
    public function testSavedViewOfADeletedLabelFiltersOnlyByTheKind(): void
    {
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Autumn sale', 'landing_page');
        $this->fixtures->createLayout('Imprint', 'landing_page');
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Category', 'category');
        $this->createLabel('Autumn 2026', ['Summer sale', 'Autumn sale', 'Product Detail', 'Category']);
        $autumnCampaign = new LayoutOverviewQuery(kinds: ['landing_page'], labelIds: [$this->ids->get('Autumn 2026')], sort: 'name');
        static::assertSame(['Autumn sale', 'Summer sale'], self::names($this->loadPage($autumnCampaign)));

        static::getContainer()->get(LayoutLabelManager::class)->deleteLabel($this->ids->get('Autumn 2026'));

        static::assertSame(['Autumn sale', 'Imprint', 'Summer sale'], self::names($this->loadPage($autumnCampaign)));
    }

    #[TestDox('lists the items of all kinds of a workspace or a label, and the view when it does not exist')]
    public function testWorkspaceAndLabelListTheirItems(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Imprint', 'landing_page');
        $this->fixtures->createLayout('Category', 'category');
        $this->fixtures->createWorkspace('Spring collection', ['Product Detail', 'Summer sale']);
        $this->createLabel('Legal', ['Imprint', 'Category']);
        $list = fn (LayoutOverviewQuery $query): array => self::names($this->loadPage($query));

        static::assertSame(['Product Detail', 'Summer sale'], $list(new LayoutOverviewQuery(view: 'product', workspaceId: $this->ids->get('Spring collection'), sort: 'name')));
        static::assertSame(['Category', 'Imprint'], $list(new LayoutOverviewQuery(view: 'product', labelId: $this->ids->get('Legal'), sort: 'name')));
        static::assertSame(['Product Detail'], $list(new LayoutOverviewQuery(view: 'product', workspaceId: Uuid::randomHex(), labelId: Uuid::randomHex())));
    }

    #[TestDox('lists the page of the items, and the last page for a page after it')]
    public function testListsOnePage(): void
    {
        $this->createPages(30);

        $second = $this->loadPage(new LayoutOverviewQuery(sort: 'name', page: 2, limit: 25));
        static::assertSame(['Page 26', 'Page 27', 'Page 28', 'Page 29', 'Page 30'], self::names($second));
        static::assertSame(30, $second['total']);
        static::assertSame(2, $second['page']);

        $after = $this->loadPage(new LayoutOverviewQuery(sort: 'name', page: 9, limit: 10));
        static::assertSame(3, $after['page']);
        static::assertSame('Page 21', self::names($after)[0]);

        $empty = $this->loadPage(new LayoutOverviewQuery(term: 'Winter', page: 4));
        static::assertSame(1, $empty['page']);
        static::assertSame([], $empty['items']);
    }

    #[TestDox('answers the selected item on any page, lists its page on request, and answers none when the list does not have it')]
    public function testAnswersTheSelectedItem(): void
    {
        $this->createPages(30);
        $selectedId = $this->ids->get('Page 24');

        $page = $this->loadPage(new LayoutOverviewQuery(sort: 'name', limit: 10, selectedId: $selectedId));
        static::assertSame(1, $page['page']);
        static::assertSame('Page 24', $page['selected']['name'] ?? null);
        static::assertNotContains('Page 24', self::names($page));

        $shown = $this->loadPage(new LayoutOverviewQuery(sort: 'name', direction: 'desc', limit: 10, selectedId: $selectedId, showSelected: true));
        static::assertSame(1, $shown['page']);
        static::assertContains('Page 24', self::names($shown));

        $shown = $this->loadPage(new LayoutOverviewQuery(sort: 'name', limit: 10, selectedId: $selectedId, showSelected: true));
        static::assertSame(3, $shown['page']);
        static::assertContains('Page 24', self::names($shown));

        $searched = $this->loadPage(new LayoutOverviewQuery(term: 'Page 1', selectedId: $selectedId, showSelected: true));
        static::assertNull($searched['selected']);
        static::assertSame(1, $searched['page']);
    }

    #[Group('spec:ES-OVERVIEW-038')]
    #[TestDox('answers no selected item and does not list it after the item is deleted')]
    public function testAnswersNoSelectedItemAfterItIsDeleted(): void
    {
        $this->fixtures->createLayout('Old campaign', 'landing_page');
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $pages = new LayoutOverviewQuery(view: 'landing_page', selectedId: $this->ids->get('Old campaign'), showSelected: true);
        static::assertSame('Old campaign', $this->loadPage($pages)['selected']['name'] ?? null);

        static::getContainer()->get(LayoutDeleter::class)->delete($this->ids->get('Old campaign'), $this->context);

        $page = $this->loadPage($pages);
        static::assertNull($page['selected']);
        static::assertSame(['Summer sale'], self::names($page));
    }

    #[TestDox('answers the default layout of each template kind for all sales channels')]
    public function testAnswersTheDefaults(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->fixtures->createLayout('Category', 'category');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');

        static::assertSame(
            ['product' => $this->ids->get('Product Detail'), 'category' => null],
            $this->loadPage(new LayoutOverviewQuery(view: 'category'))['defaults'],
        );
    }

    /**
     * Creates the pages "Page 01" to "Page `$count`", which the sort by name lists in the order of their numbers.
     */
    private function createPages(int $count): void
    {
        foreach (range(1, $count) as $number) {
            $this->fixtures->createLayout(\sprintf('Page %02d', $number), 'landing_page');
        }
    }
}
