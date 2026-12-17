<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewKind;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * What the Layout overview answers of each item and workspace. {@see LayoutOverviewListingTest} covers which items
 * a page lists and in which order.
 *
 * @internal
 *
 * @phpstan-import-type OverviewItem from LayoutOverviewLoader
 */
#[Package('framework')]
class LayoutOverviewLoaderTest extends TestCase
{
    use ClockSensitiveTrait;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use LayoutOverviewFixtureBehaviour;
    use SalesChannelApiTestBehaviour;

    protected function setUp(): void
    {
        $this->setUpOverviewFixtures();
    }

    protected function tearDown(): void
    {
        $this->unsetDefaults();
    }

    #[Group('spec:ES-OVERVIEW-006')]
    #[TestDox('counts only the products assigned to the default template, and not the products that fall back to it')]
    public function testUsageOfTheDefaultCountsOnlyItsAssignments(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');
        $productIds = $this->createProducts(255);
        $this->assignProducts(\array_slice($productIds, 0, 68), 'Product Detail Wide');
        $this->assignProducts(\array_slice($productIds, 68, 7), 'Product Detail');

        $items = $this->loadItemsByName();

        static::assertSame(7, $items['Product Detail']['usage']);
        static::assertTrue($items['Product Detail']['default']);
        static::assertSame(68, $items['Product Detail Wide']['usage']);
        static::assertSame(7, $items['Product Detail']['assignedCount']);
        static::assertSame(68, $items['Product Detail Wide']['assignedCount']);
    }

    /**
     * Verifies the usage half of the example: the loader counts the assigned products also for a caller who may not
     * read products. That the details of the template do not list the products is the half of the Administration,
     * which its own tests cover.
     */
    #[Group('spec:ES-OVERVIEW-048')]
    #[TestDox('answers the usage of a template to a caller who may read layouts but not products')]
    public function testUsageIsAnsweredWithoutTheReadPrivilegeOfProducts(): void
    {
        $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->assignProducts($this->createProducts(68), 'Product Detail Wide');
        $viewer = LayoutOverviewFixtures::createRestrictedContext(['content_layout:read']);
        static::assertFalse($viewer->isAllowed('product:read'));

        $page = static::getContainer()->get(LayoutOverviewLoader::class)->loadPage(
            new LayoutOverviewQuery(view: LayoutOverviewKind::Product->value, limit: 100),
            $viewer,
        );

        $item = array_column($page['items'], null, 'name')['Product Detail Wide'];
        static::assertSame(68, $item['usage']);
        static::assertSame(68, $item['assignedCount']);
        static::assertFalse($item['unused']);
    }

    #[Group('spec:ES-OVERVIEW-031')]
    #[TestDox('counts a product once for each template it is assigned to, and reports no default as unused')]
    public function testProductCountsForEachTemplateItIsAssignedTo(): void
    {
        $this->createStorefront('Madame Pinsel');
        $b2bId = $this->createStorefront('Madame Pinsel B2B');
        foreach (['Product Detail', 'Product Detail B2B', 'Product Detail Wide', 'Product Detail Compact'] as $name) {
            $this->fixtures->createLayout($name, 'product');
        }
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail B2B', $b2bId);
        $productIds = $this->createProducts(10);
        $easelId = $productIds[0];
        $this->assignProducts([$easelId], 'Product Detail Wide');
        $this->assignProducts([$easelId], 'Product Detail Compact', $b2bId);

        $page = $this->loadPage();
        $items = array_column($page['items'], null, 'name');

        static::assertSame(1, $items['Product Detail Wide']['usage']);
        static::assertSame(1, $items['Product Detail Compact']['usage']);
        static::assertSame(0, $items['Product Detail']['usage']);
        static::assertSame(0, $items['Product Detail B2B']['usage']);

        static::assertTrue($items['Product Detail']['default']);
        static::assertSame([], $items['Product Detail']['defaultSalesChannels']);
        static::assertFalse($items['Product Detail B2B']['default']);
        static::assertSame([['id' => $b2bId, 'name' => 'Madame Pinsel B2B']], $items['Product Detail B2B']['defaultSalesChannels']);
        static::assertFalse($items['Product Detail Wide']['default']);
        static::assertSame([], $items['Product Detail Wide']['defaultSalesChannels']);

        static::assertSame([false, false, false, false], array_column($items, 'unused'));
        static::assertSame(0, $page['views']['unused']);
    }

    #[Group('spec:ES-OVERVIEW-032')]
    #[TestDox('counts inactive products into the usage, so their template is not unused')]
    public function testUsageIncludesInactiveProducts(): void
    {
        $this->fixtures->createLayout('Christmas Special', 'product');
        $this->assignProducts($this->createProducts(12, active: false), 'Christmas Special');

        $item = $this->loadItemsByName()['Christmas Special'];

        static::assertSame(12, $item['usage']);
        static::assertFalse($item['unused']);
    }

    #[Group('spec:ES-OVERVIEW-033')]
    #[TestDox('answers the usage at the time of the call, so a new assignment shows on the next load')]
    public function testUsageIsCurrentOnTheNextLoad(): void
    {
        $this->fixtures->createLayout('Product Detail Old', 'product');
        [$easelId] = $this->createProducts(1);

        $before = $this->loadItemsByName()['Product Detail Old'];
        static::assertSame(0, $before['usage']);
        static::assertTrue($before['unused']);

        $this->assignProducts([$easelId], 'Product Detail Old');

        $after = $this->loadItemsByName()['Product Detail Old'];
        static::assertSame(1, $after['usage']);
        static::assertFalse($after['unused']);
    }

    #[Group('spec:ES-OVERVIEW-005')]
    #[TestDox('reports a page without an active landing page as unused, without a usage and still published')]
    public function testPageWithoutAnActiveLandingPageIsUnusedAndKeepsItsStatus(): void
    {
        $storefrontId = $this->createStorefront('Madame Pinsel');
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Black Week', 'landing_page');
        $this->assignLandingPage($this->createLandingPage('Summer sale', active: true, salesChannelId: $storefrontId), 'Summer sale', $storefrontId);
        $this->assignLandingPage($this->createLandingPage('Black Week', active: false), 'Black Week');

        $items = $this->loadItemsByName();

        static::assertSame('published', $items['Summer sale']['status']);
        static::assertSame('published', $items['Black Week']['status']);
        static::assertNull($items['Summer sale']['usage']);
        static::assertNull($items['Black Week']['usage']);
        static::assertFalse($items['Summer sale']['unused']);
        static::assertTrue($items['Black Week']['unused']);
    }

    #[Group('spec:ES-OVERVIEW-034')]
    #[TestDox('reports a page as unused only when none of its landing pages is active')]
    public function testPageIsUnusedOnlyWhenNoneOfItsLandingPagesIsActive(): void
    {
        $this->fixtures->createLayout('Black Week', 'landing_page');
        $this->fixtures->createLayout('Old campaign', 'landing_page');
        $activeLandingPageId = $this->createLandingPage('Black Week DE', active: true);
        $this->assignLandingPage($activeLandingPageId, 'Black Week');
        $this->assignLandingPage($this->createLandingPage('Black Week AT', active: false), 'Black Week');

        $items = $this->loadItemsByName();
        static::assertFalse($items['Black Week']['unused']);
        static::assertTrue($items['Old campaign']['unused']);
        static::assertSame(2, $items['Black Week']['assignedCount']);

        $this->getRepository('landing_page.repository')->update([['id' => $activeLandingPageId, 'active' => false]], $this->context);

        $items = $this->loadItemsByName();
        static::assertTrue($items['Black Week']['unused']);
        static::assertTrue($items['Old campaign']['unused']);
    }

    #[Group('spec:ES-MANAGE-048')]
    #[TestDox('counts the landing pages the delete of a page deletes, and apart from them the landing pages that stay because they show a different page')]
    public function testCountsTheLandingPagesTheDeleteOfAPageDeletesAndKeeps(): void
    {
        $austriaId = $this->createStorefront('Austria');
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Austria special', 'landing_page');
        $summerSaleId = $this->createLandingPage('Summer sale', active: true);
        $this->assignLandingPage($summerSaleId, 'Summer sale');
        $this->assignLandingPage($summerSaleId, 'Austria special', $austriaId);
        $this->assignLandingPage($this->createLandingPage('Austria offers', active: true), 'Austria special');

        $items = $this->loadItemsByName();

        static::assertSame(1, $items['Austria special']['assignedCount']);
        static::assertSame(1, $items['Austria special']['keptLandingPageCount']);
        static::assertSame(0, $items['Summer sale']['assignedCount']);
        static::assertSame(1, $items['Summer sale']['keptLandingPageCount']);
    }

    #[Group('spec:ES-MANAGE-053')]
    #[TestDox('counts a landing page that shows a different page in a single sales channel as one that the delete of its page keeps')]
    public function testCountsALandingPageWithADifferentPageInASingleSalesChannelAsKept(): void
    {
        $austriaId = $this->createStorefront('Austria');
        $this->fixtures->createLayout('Summer DE', 'landing_page');
        $this->fixtures->createLayout('Summer AT', 'landing_page');
        $summerSaleId = $this->createLandingPage('Summer sale', active: true);
        $this->assignLandingPage($summerSaleId, 'Summer DE', TestDefaults::SALES_CHANNEL);
        $this->assignLandingPage($summerSaleId, 'Summer AT', $austriaId);

        $items = $this->loadItemsByName();

        static::assertSame(0, $items['Summer DE']['assignedCount']);
        static::assertSame(1, $items['Summer DE']['keptLandingPageCount']);
    }

    #[Group('spec:ES-MANAGE-050')]
    #[TestDox('counts a landing page with a Shopping Experiences layout as one that the delete of its page keeps')]
    public function testCountsALandingPageWithAShoppingExperiencesLayoutAsKept(): void
    {
        $this->fixtures->createLayout('Spring special', 'landing_page');
        $springLayoutId = Uuid::randomHex();
        $this->getRepository('cms_page.repository')->create([
            ['id' => $springLayoutId, 'name' => 'Spring layout', 'type' => 'landingpage'],
        ], $this->context);
        $springCampaignId = $this->createLandingPage('Spring campaign', active: true);
        $this->getRepository('landing_page.repository')->update([
            ['id' => $springCampaignId, 'cmsPageId' => $springLayoutId],
        ], $this->context);
        $this->assignLandingPage($springCampaignId, 'Spring special');

        $items = $this->loadItemsByName();

        static::assertSame(0, $items['Spring special']['assignedCount']);
        static::assertSame(1, $items['Spring special']['keptLandingPageCount']);
    }

    #[Group('spec:ES-OVERVIEW-043')]
    #[TestDox('reports unpublished changes as soon as one of several drafts has changes')]
    public function testEachDraftCountsForTheStatus(): void
    {
        $revisionService = static::getContainer()->get(LayoutRevisionService::class);
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page', createdAt: '2026-11-20 08:00:00');
        static::mockTime(new \DateTimeImmutable('2026-12-01 08:00:00', new \DateTimeZone('UTC')));
        $firstDraft = $revisionService->createDraft($layoutId, $this->context, 'First');
        $secondDraft = $revisionService->createDraft($layoutId, $this->context, 'Second');

        static::assertSame('published', $this->loadItemsByName()['Summer sale']['status']);

        static::mockTime(new \DateTimeImmutable('2026-12-10 09:30:00', new \DateTimeZone('UTC')));
        $firstDraft = $this->removeLastElement($layoutId, $firstDraft);

        $item = $this->loadItemsByName()['Summer sale'];
        static::assertSame('unpublished_changes', $item['status']);
        static::assertSame('2026-12-10T09:30:00+00:00', $item['lastEditedAt']);

        static::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00', new \DateTimeZone('UTC')));
        $revisionService->publish($layoutId, $firstDraft->id, $firstDraft->head, $this->context);

        static::assertSame('published', $this->loadItemsByName()['Summer sale']['status']);

        $this->removeLastElement($layoutId, $secondDraft);

        static::assertSame('unpublished_changes', $this->loadItemsByName()['Summer sale']['status']);
    }

    #[Group('spec:ES-OVERVIEW-042')]
    #[TestDox('moves the last edit with an unpublished change and keeps it when the change is published')]
    public function testLastEditIncludesUnpublishedChangesAndIgnoresThePublish(): void
    {
        $revisionService = static::getContainer()->get(LayoutRevisionService::class);
        $summerSaleId = $this->fixtures->createLayout('Summer sale', 'landing_page', createdAt: '2026-11-20 08:00:00');
        $inspirationId = $this->fixtures->createLayout('Inspiration', 'landing_page', createdAt: '2026-11-20 08:00:00');
        $this->changeAndPublish($summerSaleId, '2026-12-01 08:00:00');
        $this->changeAndPublish($inspirationId, '2026-12-05 08:00:00');

        $items = $this->loadItemsByName();
        static::assertSame('2026-12-01T08:00:00+00:00', $items['Summer sale']['lastEditedAt']);
        static::assertSame('2026-12-05T08:00:00+00:00', $items['Inspiration']['lastEditedAt']);

        static::mockTime(new \DateTimeImmutable('2026-12-10 09:30:00', new \DateTimeZone('UTC')));
        $draft = $this->removeLastElement($summerSaleId, $revisionService->createDraft($summerSaleId, $this->context));

        $items = $this->loadItemsByName();
        static::assertSame('unpublished_changes', $items['Summer sale']['status']);
        static::assertSame('2026-12-10T09:30:00+00:00', $items['Summer sale']['lastEditedAt']);
        static::assertGreaterThan($items['Inspiration']['lastEditedAt'], $items['Summer sale']['lastEditedAt']);

        static::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00', new \DateTimeZone('UTC')));
        $revisionService->publish($summerSaleId, $draft->id, $draft->head, $this->context);

        $items = $this->loadItemsByName();
        static::assertSame('published', $items['Summer sale']['status']);
        static::assertSame('2026-12-10T09:30:00+00:00', $items['Summer sale']['lastEditedAt']);
    }

    #[TestDox('dates the last edit of a layout without a revision from the layout row and answers its time of creation')]
    public function testLastEditOfALayoutWithoutARevisionIsItsLastWrite(): void
    {
        $this->fixtures->createLayout('Summer sale', 'landing_page', createdAt: '2026-11-20 08:00:00');

        $item = $this->loadItemsByName()['Summer sale'];

        static::assertSame('2026-11-20T08:00:00+00:00', $item['createdAt']);
        static::assertSame('2026-11-20T08:00:00+00:00', $item['lastEditedAt']);
    }

    #[TestDox('answers a layout for another root source without a kind, without a usage and never as unused')]
    public function testLayoutForAnotherRootSourceHasNoKind(): void
    {
        $layoutId = $this->fixtures->createLayout('Blog post', 'none');

        $item = $this->loadItemsByName()['Blog post'];

        static::assertSame($layoutId, $item['id']);
        static::assertNull($item['kind']);
        static::assertNull($item['usage']);
        static::assertSame(0, $item['assignedCount']);
        static::assertFalse($item['unused']);
        static::assertFalse($item['default']);
        static::assertSame('published', $item['status']);
    }

    #[TestDox('counts only the assigned categories into the usage of a category template, and never reports the default as unused')]
    public function testCategoryUsageCountsTheAssignedCategories(): void
    {
        $this->fixtures->createLayout('Category', 'category');
        $this->fixtures->createLayout('Category Sale', 'category');
        $this->setDefault(CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Category');
        $this->assignNewCategory('Sale', 'Category Sale', active: false);

        $items = $this->loadItemsByName();

        static::assertSame('category', $items['Category']['kind']);
        static::assertSame(0, $items['Category']['usage']);
        static::assertTrue($items['Category']['default']);
        static::assertFalse($items['Category']['unused']);
        static::assertSame(1, $items['Category Sale']['usage']);
        static::assertSame(1, $items['Category Sale']['assignedCount']);
    }

    #[TestDox('counts a variant with an assignment of its own as a product of its own, and no variant that inherits')]
    public function testVariantCountsWithItsOwnAssignment(): void
    {
        $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->fixtures->createLayout('Product Detail Compact', 'product');
        [$parentId] = $this->createProducts(2);
        $variantIds = $this->createProducts(3, parentId: $parentId);
        $this->assignProducts([$parentId], 'Product Detail Wide');
        $this->assignProducts([$variantIds[0], $variantIds[1]], 'Product Detail Compact');

        $items = $this->loadItemsByName();

        static::assertSame(1, $items['Product Detail Wide']['usage'], 'The variants without an assignment of their own do not count.');
        static::assertSame(2, $items['Product Detail Compact']['usage']);
    }

    #[TestDox('never reports a default as unused, also when every sales channel has a default of its own')]
    public function testDefaultIsNeverUnused(): void
    {
        $this->fixtures->createLayout('Product Detail', 'product');
        $this->fixtures->createLayout('Product Detail B2B', 'product');
        $this->fixtures->createLayout('Product Detail Old', 'product');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');
        foreach (static::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT LOWER(HEX(`id`)) FROM `sales_channel`') as $salesChannelId) {
            $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail B2B', (string) $salesChannelId);
        }

        $items = $this->loadItemsByName();

        static::assertTrue($items['Product Detail']['default']);
        static::assertFalse($items['Product Detail']['unused']);
        static::assertNotSame([], $items['Product Detail B2B']['defaultSalesChannels']);
        static::assertFalse($items['Product Detail B2B']['unused']);
        static::assertTrue($items['Product Detail Old']['unused']);
    }

    #[Group('spec:ES-WORKSPACES-010')]
    #[TestDox('lists for a workspace the items that its canvas shows')]
    public function testWorkspaceHasTheItemsOfItsCanvas(): void
    {
        foreach (['Colour family', 'Inspiration', 'Summer sale'] as $name) {
            $this->fixtures->createLayout($name, 'landing_page');
        }
        $this->fixtures->createWorkspace('Spring collection 2027', ['Colour family', 'Inspiration', 'Colour family']);

        $page = $this->loadPage();

        $springCollection = ['id' => $this->ids->get('Spring collection 2027'), 'name' => 'Spring collection 2027', 'change' => null];
        $items = array_column($page['items'], null, 'name');
        static::assertSame([$springCollection], $items['Colour family']['workspaces']);
        static::assertSame([$springCollection], $items['Inspiration']['workspaces']);
        static::assertSame([], $items['Summer sale']['workspaces']);
        static::assertSame(['Spring collection 2027'], array_column($page['workspaces'], 'name'));
        static::assertSame(2, $page['workspaces'][0]['itemCount']);
    }

    #[TestDox('names each workspace of an item by name, and no workspace for an item that is in none')]
    public function testItemNamesEachOfItsWorkspaces(): void
    {
        foreach (['Shipping', 'Community', 'Summer sale'] as $name) {
            $this->fixtures->createLayout($name, 'landing_page');
        }
        $this->fixtures->createWorkspace('Service pages', ['Shipping']);
        $this->fixtures->createWorkspace('Spring collection 2027', ['Community']);
        $this->fixtures->createWorkspace('Hero ideas', ['Community']);

        $items = $this->loadItemsByName();

        static::assertSame(['Service pages'], array_column($items['Shipping']['workspaces'], 'name'));
        static::assertSame(['Hero ideas', 'Spring collection 2027'], array_column($items['Community']['workspaces'], 'name'));
        static::assertSame([], $items['Summer sale']['workspaces']);
    }

    #[TestDox('names the labels of each item in the order of the label list, and no label for an item that has none')]
    public function testItemNamesItsLabels(): void
    {
        foreach (['Imprint', 'Community', 'Summer sale'] as $name) {
            $this->fixtures->createLayout($name, 'landing_page');
        }
        $this->createLabel('Legal', ['Imprint', 'Community']);
        $this->createLabel('Autumn 2026', ['Community']);

        $items = $this->loadItemsByName();

        static::assertSame([$this->ids->get('Legal')], $items['Imprint']['labelIds']);
        static::assertSame([$this->ids->get('Autumn 2026'), $this->ids->get('Legal')], $items['Community']['labelIds']);
        static::assertSame([], $items['Summer sale']['labelIds']);
    }

    #[TestDox('lists a workspace without items, and counts no frame whose layout does not exist any more')]
    public function testWorkspaceCountsOnlyTheLayoutsThatExist(): void
    {
        $this->fixtures->createLayout('Community', 'landing_page');
        $this->fixtures->createWorkspace('Autumn 2026', []);
        $this->fixtures->createWorkspace('Hero ideas', ['Community', 'Old campaign']);

        $workspaces = array_column($this->loadPage()['workspaces'], null, 'name');

        static::assertSame(['Autumn 2026', 'Hero ideas'], array_keys($workspaces));
        static::assertSame(0, $workspaces['Autumn 2026']['itemCount']);
        static::assertSame(1, $workspaces['Hero ideas']['itemCount']);
        static::assertSame(['id', 'name', 'itemCount', 'createdAt', 'createdBy'], array_keys($workspaces['Hero ideas']));
    }

    #[TestDox('lists the workspaces of a shop without layouts')]
    public function testShopWithoutLayoutsListsItsWorkspaces(): void
    {
        $this->fixtures->createWorkspace('Easter 2027', []);

        $page = $this->loadPage();

        static::assertSame([], $page['items']);
        static::assertSame(0, $page['total']);
        static::assertSame(['Easter 2027'], array_column($page['workspaces'], 'name'));
    }

    /**
     * @return array<string, OverviewItem>
     */
    private function loadItemsByName(): array
    {
        return array_column($this->loadPage()['items'], null, 'name');
    }
}
