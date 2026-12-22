<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutDraft;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * The layouts, workspaces, labels, defaults and assignments the integration tests of the Layout overview list. A layout,
 * a workspace and a label get the id of their name in {@see self::$ids}. {@see self::$fixtures} creates the layouts and
 * the workspaces.
 *
 * The using class must use `KernelTestBehaviour`, `DatabaseTransactionBehaviour`, `SalesChannelApiTestBehaviour` and
 * `ClockSensitiveTrait`, call {@see self::setUpOverviewFixtures()} in `setUp()` and {@see self::unsetDefaults()} in
 * `tearDown()`.
 *
 * @internal
 *
 * @phpstan-import-type OverviewPage from LayoutOverviewLoader
 */
#[Package('framework')]
trait LayoutOverviewFixtureBehaviour
{
    private IdsCollection $ids;

    private Context $context;

    private LayoutOverviewFixtures $fixtures;

    /**
     * @var list<string>
     */
    private array $defaultSalesChannelIds = [];

    private function setUpOverviewFixtures(): void
    {
        $this->ids = new IdsCollection();
        $this->context = Context::createDefaultContext();
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer(), $this->ids);
    }

    /**
     * The system config cache outlives the rolled back transaction, so the defaults are unset explicitly.
     */
    private function unsetDefaults(): void
    {
        $systemConfigService = static::getContainer()->get(SystemConfigService::class);

        foreach ([null, ...$this->defaultSalesChannelIds] as $salesChannelId) {
            $systemConfigService->delete(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $salesChannelId);
            $systemConfigService->delete(CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $salesChannelId);
        }
    }

    /**
     * @return OverviewPage
     */
    private function loadPage(LayoutOverviewQuery $query = new LayoutOverviewQuery(limit: 100)): array
    {
        return static::getContainer()->get(LayoutOverviewLoader::class)->loadPage($query, $this->context);
    }

    /**
     * @param OverviewPage $page
     *
     * @return list<string>
     */
    private static function names(array $page): array
    {
        return array_column($page['items'], 'name');
    }

    /**
     * Gives the layout a draft with a change that is not published, made at `$at`, which is then its last edit.
     */
    private function changeWithoutPublishing(string $layoutName, string $at = '2026-12-01 09:00:00'): void
    {
        static::mockTime(new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
        $layoutId = $this->ids->get($layoutName);
        $this->removeLastElement($layoutId, static::getContainer()->get(LayoutRevisionService::class)->createDraft($layoutId, $this->context));
    }

    private function changeAndPublish(string $layoutId, string $at): void
    {
        $revisionService = static::getContainer()->get(LayoutRevisionService::class);

        static::mockTime(new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
        $draft = $this->removeLastElement($layoutId, $revisionService->createDraft($layoutId, $this->context));
        $revisionService->publish($layoutId, $draft->id, $draft->head, $this->context);
    }

    private function removeLastElement(string $layoutId, LayoutDraft $draft): LayoutDraft
    {
        return static::getContainer()->get(LayoutRevisionService::class)->appendRevision(
            $layoutId,
            $draft->id,
            $draft->head,
            /** @param list<StoredElement> $head */
            static fn (array $head): StoredTree => new StoredTree(\array_slice($head, 0, -1)),
            $this->context,
        )['draft'];
    }

    /**
     * @param list<string> $layoutNames
     */
    private function createLabel(string $name, array $layoutNames): void
    {
        $labelManager = static::getContainer()->get(LayoutLabelManager::class);
        $label = $labelManager->createLabel($name, '#189eff');
        $this->ids->set($name, $label['id']);

        $labelManager->assignLabel($label['id'], array_map(fn (string $layoutName): string => $this->ids->get($layoutName), $layoutNames));
    }

    private function setDefault(string $configKey, string $layoutName, ?string $salesChannelId = null): void
    {
        if ($salesChannelId !== null) {
            $this->defaultSalesChannelIds[] = $salesChannelId;
        }

        static::getContainer()->get(SystemConfigService::class)->set($configKey, $this->ids->get($layoutName), $salesChannelId);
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

    private function assignNewCategory(string $categoryName, string $layoutName, bool $active = true): void
    {
        $this->getRepository('category.repository')->create([
            ['id' => $this->ids->get($categoryName), 'name' => $categoryName, 'active' => $active],
        ], $this->context);

        $this->getRepository('category_content_layout.repository')->create([[
            'categoryId' => $this->ids->get($categoryName),
            'contentLayoutId' => $this->ids->get($layoutName),
        ]], $this->context);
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
