<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutDraft;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * @internal
 */
#[Package('framework')]
class LayoutOverviewLoaderTest extends TestCase
{
    use ClockSensitiveTrait;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private IdsCollection $ids;

    private Context $context;

    private LayoutOverviewLoader $loader;

    private LayoutRevisionService $revisionService;

    private SystemConfigService $systemConfigService;

    /**
     * @var list<string>
     */
    private array $defaultSalesChannelIds = [];

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->context = Context::createDefaultContext();
        $this->loader = static::getContainer()->get(LayoutOverviewLoader::class);
        $this->revisionService = static::getContainer()->get(LayoutRevisionService::class);
        $this->systemConfigService = static::getContainer()->get(SystemConfigService::class);
    }

    protected function tearDown(): void
    {
        // The system config cache outlives the rolled back transaction, so the defaults are unset explicitly.
        foreach ([null, ...$this->defaultSalesChannelIds] as $salesChannelId) {
            $this->systemConfigService->delete(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $salesChannelId);
            $this->systemConfigService->delete(CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $salesChannelId);
        }
    }

    #[Group('spec:ES-OVERVIEW-006')]
    #[TestDox('counts the products that fall back to the default into the usage of the default template')]
    public function testUsageIncludesTheProductsThatUseTheDefault(): void
    {
        $this->createLayout('Product Detail', 'product');
        $this->createLayout('Product Detail Wide', 'product');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');
        $productIds = $this->createProducts(255);
        $this->assignProducts(\array_slice($productIds, 0, 68), 'Product Detail Wide');
        $this->assignProducts(\array_slice($productIds, 68, 7), 'Product Detail');

        $items = $this->loadItemsByName();

        static::assertSame(187, $items['Product Detail']['usage']);
        static::assertSame(68, $items['Product Detail Wide']['usage']);
        static::assertSame(7, $items['Product Detail']['assignedCount']);
        static::assertSame(68, $items['Product Detail Wide']['assignedCount']);
    }

    #[Group('spec:ES-OVERVIEW-031')]
    #[TestDox('counts a product once for each template a sales channel resolves for it and names the sales channels of a sales channel default')]
    public function testProductCountsForEachTemplateASalesChannelUsesForIt(): void
    {
        $this->createStorefront('Madame Pinsel');
        $b2bId = $this->createStorefront('Madame Pinsel B2B');
        foreach (['Product Detail', 'Product Detail B2B', 'Product Detail Wide', 'Product Detail Compact'] as $name) {
            $this->createLayout($name, 'product');
        }
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail B2B', $b2bId);
        $productIds = $this->createProducts(10);
        $easelId = $productIds[0];
        $this->assignProducts([$easelId], 'Product Detail Wide');
        $this->assignProducts([$easelId], 'Product Detail Compact', $b2bId);

        $items = $this->loadItemsByName();

        static::assertSame(9, $items['Product Detail']['usage']);
        static::assertSame(9, $items['Product Detail B2B']['usage']);
        static::assertSame(1, $items['Product Detail Wide']['usage']);
        static::assertSame(1, $items['Product Detail Compact']['usage']);

        static::assertTrue($items['Product Detail']['default']);
        static::assertSame([], $items['Product Detail']['defaultSalesChannels']);
        static::assertFalse($items['Product Detail B2B']['default']);
        static::assertSame([['id' => $b2bId, 'name' => 'Madame Pinsel B2B']], $items['Product Detail B2B']['defaultSalesChannels']);
        static::assertFalse($items['Product Detail Wide']['default']);
        static::assertSame([], $items['Product Detail Wide']['defaultSalesChannels']);

        static::assertSame([false, false, false, false], array_column($items, 'unused'));
    }

    #[Group('spec:ES-OVERVIEW-032')]
    #[TestDox('counts inactive products into the usage, so their template is not unused')]
    public function testUsageIncludesInactiveProducts(): void
    {
        $this->createLayout('Christmas Special', 'product');
        $this->assignProducts($this->createProducts(12, active: false), 'Christmas Special');

        $item = $this->loadItemsByName()['Christmas Special'];

        static::assertSame(12, $item['usage']);
        static::assertFalse($item['unused']);
    }

    #[Group('spec:ES-OVERVIEW-033')]
    #[TestDox('answers the usage at the time of the call, so a new assignment shows on the next load')]
    public function testUsageIsCurrentOnTheNextLoad(): void
    {
        $this->createLayout('Product Detail Old', 'product');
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
        $this->createLayout('Summer sale', 'landing_page');
        $this->createLayout('Black Week', 'landing_page');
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
        $this->createLayout('Black Week', 'landing_page');
        $this->createLayout('Old campaign', 'landing_page');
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

    #[Group('spec:ES-OVERVIEW-043')]
    #[TestDox('reports unpublished changes as soon as one of several drafts has changes')]
    public function testEachDraftCountsForTheStatus(): void
    {
        $layoutId = $this->createLayout('Summer sale', 'landing_page', createdAt: '2026-11-20 08:00:00');
        static::mockTime(new \DateTimeImmutable('2026-12-01 08:00:00', new \DateTimeZone('UTC')));
        $firstDraft = $this->revisionService->createDraft($layoutId, $this->context, 'First');
        $secondDraft = $this->revisionService->createDraft($layoutId, $this->context, 'Second');

        static::assertSame('published', $this->loadItemsByName()['Summer sale']['status']);

        static::mockTime(new \DateTimeImmutable('2026-12-10 09:30:00', new \DateTimeZone('UTC')));
        $firstDraft = $this->removeLastElement($layoutId, $firstDraft);

        $item = $this->loadItemsByName()['Summer sale'];
        static::assertSame('unpublished_changes', $item['status']);
        static::assertSame('2026-12-10T09:30:00+00:00', $item['lastEditedAt']);

        static::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00', new \DateTimeZone('UTC')));
        $this->revisionService->publish($layoutId, $firstDraft->id, $firstDraft->head, $this->context);

        static::assertSame('published', $this->loadItemsByName()['Summer sale']['status']);

        $this->removeLastElement($layoutId, $secondDraft);

        static::assertSame('unpublished_changes', $this->loadItemsByName()['Summer sale']['status']);
    }

    #[Group('spec:ES-OVERVIEW-042')]
    #[TestDox('moves the last edit with an unpublished change and keeps it when the change is published')]
    public function testLastEditIncludesUnpublishedChangesAndIgnoresThePublish(): void
    {
        $summerSaleId = $this->createLayout('Summer sale', 'landing_page', createdAt: '2026-11-20 08:00:00');
        $inspirationId = $this->createLayout('Inspiration', 'landing_page', createdAt: '2026-11-20 08:00:00');
        $this->changeAndPublish($summerSaleId, '2026-12-01 08:00:00');
        $this->changeAndPublish($inspirationId, '2026-12-05 08:00:00');

        $items = $this->loadItemsByName();
        static::assertSame('2026-12-01T08:00:00+00:00', $items['Summer sale']['lastEditedAt']);
        static::assertSame('2026-12-05T08:00:00+00:00', $items['Inspiration']['lastEditedAt']);

        static::mockTime(new \DateTimeImmutable('2026-12-10 09:30:00', new \DateTimeZone('UTC')));
        $draft = $this->removeLastElement($summerSaleId, $this->revisionService->createDraft($summerSaleId, $this->context));

        $items = $this->loadItemsByName();
        static::assertSame('unpublished_changes', $items['Summer sale']['status']);
        static::assertSame('2026-12-10T09:30:00+00:00', $items['Summer sale']['lastEditedAt']);
        static::assertGreaterThan($items['Inspiration']['lastEditedAt'], $items['Summer sale']['lastEditedAt']);

        static::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00', new \DateTimeZone('UTC')));
        $this->revisionService->publish($summerSaleId, $draft->id, $draft->head, $this->context);

        $items = $this->loadItemsByName();
        static::assertSame('published', $items['Summer sale']['status']);
        static::assertSame('2026-12-10T09:30:00+00:00', $items['Summer sale']['lastEditedAt']);
    }

    #[TestDox('dates the last edit of a layout without a revision from the layout row and answers its time of creation')]
    public function testLastEditOfALayoutWithoutARevisionIsItsLastWrite(): void
    {
        $this->createLayout('Summer sale', 'landing_page', createdAt: '2026-11-20 08:00:00');

        $item = $this->loadItemsByName()['Summer sale'];

        static::assertSame('2026-11-20T08:00:00+00:00', $item['createdAt']);
        static::assertSame('2026-11-20T08:00:00+00:00', $item['lastEditedAt']);
    }

    #[TestDox('answers a layout for another root source without a kind, without a usage and never as unused')]
    public function testLayoutForAnotherRootSourceHasNoKind(): void
    {
        $layoutId = $this->createLayout('Blog post', 'none');

        $item = $this->loadItemsByName()['Blog post'];

        static::assertSame($layoutId, $item['id']);
        static::assertNull($item['kind']);
        static::assertNull($item['usage']);
        static::assertSame(0, $item['assignedCount']);
        static::assertFalse($item['unused']);
        static::assertFalse($item['default']);
        static::assertSame('published', $item['status']);
    }

    #[TestDox('counts every category into the usage of the default category template')]
    public function testCategoryUsageIncludesTheCategoriesThatUseTheDefault(): void
    {
        $this->createLayout('Category', 'category');
        $this->createLayout('Category Sale', 'category');
        $this->setDefault(CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Category');
        $existingCategories = (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM `category`');
        $this->getRepository('category.repository')->create([
            ['id' => $this->ids->get('sale'), 'name' => 'Sale', 'active' => false],
            ['id' => $this->ids->get('new'), 'name' => 'New'],
        ], $this->context);
        $this->getRepository('category_content_layout.repository')->create([[
            'categoryId' => $this->ids->get('sale'),
            'contentLayoutId' => $this->ids->get('Category Sale'),
        ]], $this->context);

        $items = $this->loadItemsByName();

        static::assertSame('category', $items['Category']['kind']);
        static::assertSame($existingCategories + 1, $items['Category']['usage']);
        static::assertSame(1, $items['Category Sale']['usage']);
        static::assertSame(1, $items['Category Sale']['assignedCount']);
        static::assertTrue($items['Category']['default']);
    }

    #[TestDox('resolves a variant through its own assignment, then its parent\'s, and counts it with its parent product')]
    public function testVariantCountsWithItsParentProduct(): void
    {
        $this->createLayout('Product Detail', 'product');
        $this->createLayout('Product Detail Wide', 'product');
        $this->createLayout('Product Detail Compact', 'product');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');
        [$parentId] = $this->createProducts(2);
        $variantIds = $this->createProducts(3, parentId: $parentId);
        $this->assignProducts([$parentId], 'Product Detail Wide');
        $this->assignProducts([$variantIds[0]], 'Product Detail Compact');

        $items = $this->loadItemsByName();

        static::assertSame(1, $items['Product Detail']['usage'], 'Only the other product falls back to the default.');
        static::assertSame(1, $items['Product Detail Wide']['usage'], 'The parent and its two unassigned variants are one product.');
        static::assertSame(1, $items['Product Detail Compact']['usage']);
    }

    #[TestDox('lets a sales channel default replace the default for all sales channels only in that sales channel')]
    public function testDefaultOfEverySalesChannelLeavesTheGlobalDefaultUnused(): void
    {
        $this->createLayout('Product Detail', 'product');
        $this->createLayout('Product Detail B2B', 'product');
        $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail');
        $this->createProducts(2);
        foreach (static::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT LOWER(HEX(`id`)) FROM `sales_channel`') as $salesChannelId) {
            $this->setDefault(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'Product Detail B2B', $salesChannelId);
        }

        $items = $this->loadItemsByName();

        static::assertSame(0, $items['Product Detail']['usage']);
        static::assertTrue($items['Product Detail']['unused']);
        static::assertTrue($items['Product Detail']['default']);
        static::assertSame(2, $items['Product Detail B2B']['usage']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadItemsByName(): array
    {
        return array_column($this->loader->load($this->context), null, 'name');
    }

    private function createLayout(string $name, string $rootSource, ?string $createdAt = null): string
    {
        $id = $this->ids->get($name);

        $this->getRepository('content_layout.repository')->create([[
            'id' => $id,
            'name' => $name,
            'version' => '1.0.0',
            'rootSource' => $rootSource,
            'layout' => array_map(
                static fn (string $elementId): array => ['id' => $elementId, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []],
                ['first', 'second', 'third'],
            ),
        ]], $this->context);

        if ($createdAt !== null) {
            static::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE `content_layout` SET `created_at` = :createdAt, `updated_at` = NULL WHERE `id` = :id',
                ['createdAt' => $createdAt . '.000', 'id' => Uuid::fromHexToBytes($id)],
            );
        }

        return $id;
    }

    private function changeAndPublish(string $layoutId, string $at): void
    {
        static::mockTime(new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
        $draft = $this->removeLastElement($layoutId, $this->revisionService->createDraft($layoutId, $this->context));
        $this->revisionService->publish($layoutId, $draft->id, $draft->head, $this->context);
    }

    private function removeLastElement(string $layoutId, LayoutDraft $draft): LayoutDraft
    {
        return $this->revisionService->appendRevision(
            $layoutId,
            $draft->id,
            $draft->head,
            /** @param list<StoredElement> $head */
            static fn (array $head): StoredTree => new StoredTree(\array_slice($head, 0, -1)),
            $this->context,
        )['draft'];
    }

    private function setDefault(string $configKey, string $layoutName, ?string $salesChannelId = null): void
    {
        if ($salesChannelId !== null) {
            $this->defaultSalesChannelIds[] = $salesChannelId;
        }

        $this->systemConfigService->set($configKey, $this->ids->get($layoutName), $salesChannelId);
    }

    private function createStorefront(string $name): string
    {
        $id = Uuid::randomHex();

        $this->createSalesChannel([
            'id' => $id,
            'name' => $name,
            'domains' => [[
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                'url' => 'http://' . $id . '.test',
            ]],
        ]);

        return $id;
    }

    /**
     * @return list<string>
     */
    private function createProducts(int $count, bool $active = true, ?string $parentId = null): array
    {
        $taxId = $this->getValidTaxId();
        $products = [];

        for ($i = 0; $i < $count; ++$i) {
            $id = Uuid::randomHex();
            $products[] = [
                'id' => $id,
                'parentId' => $parentId,
                'productNumber' => $id,
                'name' => 'Product ' . $id,
                'stock' => 1,
                'active' => $active,
                'taxId' => $taxId,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false]],
            ];
        }

        $this->getRepository('product.repository')->create($products, $this->context);

        return array_column($products, 'id');
    }

    /**
     * @param list<string> $productIds
     */
    private function assignProducts(array $productIds, string $layoutName, ?string $salesChannelId = null): void
    {
        $this->getRepository('product_content_layout.repository')->create(array_map(
            fn (string $productId): array => [
                'productId' => $productId,
                'salesChannelId' => $salesChannelId,
                'contentLayoutId' => $this->ids->get($layoutName),
            ],
            $productIds,
        ), $this->context);
    }

    private function createLandingPage(string $name, bool $active, string $salesChannelId = TestDefaults::SALES_CHANNEL): string
    {
        $id = Uuid::randomHex();

        $this->getRepository('landing_page.repository')->create([[
            'id' => $id,
            'name' => $name,
            'url' => $id,
            'active' => $active,
            'salesChannels' => [['id' => $salesChannelId]],
        ]], $this->context);

        return $id;
    }

    private function assignLandingPage(string $landingPageId, string $layoutName, ?string $salesChannelId = null): void
    {
        $this->getRepository('landing_page_content_layout.repository')->create([[
            'landingPageId' => $landingPageId,
            'salesChannelId' => $salesChannelId,
            'contentLayoutId' => $this->ids->get($layoutName),
        ]], $this->context);
    }

    /**
     * @return EntityRepository<EntityCollection<Entity>>
     */
    private function getRepository(string $serviceId): EntityRepository
    {
        $repository = static::getContainer()->get($serviceId);
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
