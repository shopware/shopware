<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutDefaultReader;
use Shopware\Core\Framework\ContentSystem\Adapter\FactoryHelper\EntityLayoutResolver;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutRowLock;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutCreator;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutDeleter;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class LayoutDeleterTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private IdsCollection $ids;

    private LayoutOverviewFixtures $fixtures;

    private Context $context;

    private LayoutDeleter $deleter;

    private SystemConfigService $systemConfigService;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer(), $this->ids);
        $this->context = Context::createDefaultContext();
        $this->deleter = static::getContainer()->get(LayoutDeleter::class);
        $this->systemConfigService = static::getContainer()->get(SystemConfigService::class);
    }

    protected function tearDown(): void
    {
        // The system config cache outlives the rolled back transaction, so the defaults are unset explicitly.
        foreach ([null, TestDefaults::SALES_CHANNEL] as $salesChannelId) {
            $this->systemConfigService->delete(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $salesChannelId);
            $this->systemConfigService->delete(CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $salesChannelId);
        }
    }

    #[TestDox('deletes a layout with its revisions, its drafts and its labels')]
    public function testDeletesALayoutWithItsRevisionsDraftsAndLabels(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        static::getContainer()->get(LayoutRevisionService::class)->createDraft($layoutId, $this->context);
        $labelManager = static::getContainer()->get(LayoutLabelManager::class);
        $labelId = $labelManager->createLabel('Legal', 'grey')['id'];
        $labelManager->assignLabel($labelId, [$layoutId]);

        $this->deleter->delete($layoutId, $this->context);

        static::assertSame(0, $this->countRows('content_layout', 'id', $layoutId));
        static::assertSame(0, $this->countRows('content_layout_revision', 'content_layout_id', $layoutId));
        static::assertSame(0, $this->countRows('content_layout_draft', 'content_layout_id', $layoutId));
        static::assertSame(0, $this->countRows('content_layout_label_mapping', 'content_layout_id', $layoutId));
        static::assertSame(1, $this->countRows('content_layout_label', 'id', $labelId));
    }

    #[TestDox('deletes the assignments of a template, so its products and categories fall back to the default')]
    public function testDeletesTheAssignmentsOfATemplate(): void
    {
        $productTemplateId = $this->fixtures->createLayout('Product detail', 'product');
        $categoryTemplateId = $this->fixtures->createLayout('Category page', 'category');
        $productIds = $this->createProducts(2);
        $categoryId = $this->createCategory();
        static::getContainer()->get('product_content_layout.repository')->create([
            ['productId' => $productIds[0], 'salesChannelId' => null, 'contentLayoutId' => $productTemplateId],
            ['productId' => $productIds[1], 'salesChannelId' => TestDefaults::SALES_CHANNEL, 'contentLayoutId' => $productTemplateId],
        ], $this->context);
        static::getContainer()->get('category_content_layout.repository')->create([
            ['categoryId' => $categoryId, 'salesChannelId' => null, 'contentLayoutId' => $categoryTemplateId],
        ], $this->context);

        $this->deleter->delete($productTemplateId, $this->context);
        $this->deleter->delete($categoryTemplateId, $this->context);

        static::assertSame(0, $this->countRows('product_content_layout', 'content_layout_id', $productTemplateId));
        static::assertSame(0, $this->countRows('category_content_layout', 'content_layout_id', $categoryTemplateId));
        static::assertSame(2, $this->countRows('product', 'id', ...$productIds));
        static::assertSame(1, $this->countRows('category', 'id', $categoryId));
    }

    #[Group('spec:ES-MANAGE-012')]
    #[TestDox('deletes the assignments of a used template, and the default and its assignments stay')]
    public function testDeletesAUsedTemplateAndKeepsTheDefault(): void
    {
        $defaultId = $this->fixtures->createLayout('Product Detail', 'product');
        $templateId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $this->systemConfigService->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $defaultId);
        $productIds = $this->createProducts(3);
        static::getContainer()->get('product_content_layout.repository')->create([
            ['productId' => $productIds[0], 'salesChannelId' => null, 'contentLayoutId' => $templateId],
            ['productId' => $productIds[1], 'salesChannelId' => null, 'contentLayoutId' => $templateId],
            ['productId' => $productIds[2], 'salesChannelId' => null, 'contentLayoutId' => $defaultId],
        ], $this->context);

        $this->deleter->delete($templateId, $this->context);

        static::assertSame(0, $this->countRows('content_layout', 'id', $templateId));
        static::assertSame(0, $this->countRows('product_content_layout', 'product_id', $productIds[0], $productIds[1]));
        static::assertSame(1, $this->countRows('product_content_layout', 'content_layout_id', $defaultId));
        static::assertSame($defaultId, $this->systemConfigService->get(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT));
    }

    #[Group('spec:ES-MANAGE-027')]
    #[TestDox('deletes a page together with all landing pages that show it')]
    public function testDeletesAPageTogetherWithAllItsLandingPages(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $landingPageIds = [$this->createLandingPage('Summer sale DE'), $this->createLandingPage('Summer sale AT')];
        static::getContainer()->get('landing_page_content_layout.repository')->create(array_map(
            static fn (string $landingPageId): array => ['landingPageId' => $landingPageId, 'salesChannelId' => null, 'contentLayoutId' => $pageId],
            $landingPageIds,
        ), $this->context);

        $this->deleter->delete($pageId, $this->context);

        static::assertSame(0, $this->countRows('content_layout', 'id', $pageId));
        static::assertSame(0, $this->countRows('landing_page', 'id', ...$landingPageIds));
    }

    #[Group('spec:ES-MANAGE-037')]
    #[TestDox('changes nothing when the delete of one of the landing pages of a page fails')]
    public function testAFailedDeleteChangesNothing(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $landingPageIds = [$this->createLandingPage('Summer sale DE'), $this->createLandingPage('Summer sale AT')];
        static::getContainer()->get('landing_page_content_layout.repository')->create(array_map(
            static fn (string $landingPageId): array => ['landingPageId' => $landingPageId, 'salesChannelId' => null, 'contentLayoutId' => $pageId],
            $landingPageIds,
        ), $this->context);
        $this->fixtures->createWorkspace('Campaigns', ['Summer sale']);
        $blockedId = Uuid::fromHexToBytes($landingPageIds[1]);
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            PreWriteValidationEvent::class,
            static function (PreWriteValidationEvent $event) use ($blockedId): void {
                foreach ($event->getCommands() as $command) {
                    if ($command instanceof DeleteCommand && $command->getEntityName() === 'landing_page' && $command->getPrimaryKey()['id'] === $blockedId) {
                        throw new \RuntimeException('The landing page "Summer sale AT" cannot be deleted.');
                    }
                }
            },
        );

        try {
            $this->deleter->delete($pageId, $this->context);
            static::fail('The delete did not fail.');
        } catch (\RuntimeException $exception) {
            static::assertSame('The landing page "Summer sale AT" cannot be deleted.', $exception->getMessage());
        }

        static::assertSame(1, $this->countRows('content_layout', 'id', $pageId));
        static::assertSame(2, $this->countRows('landing_page', 'id', ...$landingPageIds));
        static::assertSame(2, $this->countRows('landing_page_content_layout', 'content_layout_id', $pageId));
        static::assertSame([$pageId], $this->frameLayoutIds('Campaigns'));
    }

    /**
     * The landing page has the different page of a single sales channel to show, so the delete of its page for all
     * sales channels keeps it, as rule R8 says.
     */
    #[TestDox('keeps a landing page that shows a different page in a single sales channel when the delete removes its page for all sales channels')]
    public function testKeepsALandingPageWithADifferentPageInASingleSalesChannel(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $otherPageId = $this->fixtures->createLayout('Winter sale', 'landing_page');
        $landingPageId = $this->createLandingPage('Summer sale');
        $otherLandingPageId = $this->createLandingPage('Winter sale');
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $landingPageId, 'salesChannelId' => null, 'contentLayoutId' => $pageId],
            ['landingPageId' => $landingPageId, 'salesChannelId' => TestDefaults::SALES_CHANNEL, 'contentLayoutId' => $otherPageId],
            ['landingPageId' => $otherLandingPageId, 'salesChannelId' => null, 'contentLayoutId' => $otherPageId],
        ], $this->context);

        $this->deleter->delete($pageId, LayoutOverviewFixtures::createRestrictedContext(['content_layout:delete']));

        static::assertSame(0, $this->countRows('content_layout', 'id', $pageId));
        static::assertSame(2, $this->countRows('landing_page', 'id', $landingPageId, $otherLandingPageId));
        static::assertSame(2, $this->countRows('landing_page_content_layout', 'content_layout_id', $otherPageId));
        static::assertSame($otherPageId, $this->findShownPage($landingPageId, TestDefaults::SALES_CHANNEL));
        static::assertNull($this->findShownPage($landingPageId, Uuid::randomHex()));
    }

    #[Group('spec:ES-MANAGE-048')]
    #[TestDox('keeps a landing page that shows a different page for all sales channels, which it then shows in all sales channels')]
    public function testKeepsALandingPageThatShowsADifferentPageForAllSalesChannels(): void
    {
        $summerSalePageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $austriaSpecialId = $this->fixtures->createLayout('Austria special', 'landing_page');
        $austria = TestDefaults::SALES_CHANNEL;
        $summerSaleId = $this->createLandingPage('Summer sale');
        $austriaOffersId = $this->createLandingPage('Austria offers');
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $summerSaleId, 'salesChannelId' => null, 'contentLayoutId' => $summerSalePageId],
            ['landingPageId' => $summerSaleId, 'salesChannelId' => $austria, 'contentLayoutId' => $austriaSpecialId],
            ['landingPageId' => $austriaOffersId, 'salesChannelId' => null, 'contentLayoutId' => $austriaSpecialId],
        ], $this->context);
        static::assertSame($austriaSpecialId, $this->findShownPage($summerSaleId, $austria));

        $this->deleter->delete($austriaSpecialId, $this->context);

        static::assertSame(0, $this->countRows('content_layout', 'id', $austriaSpecialId));
        static::assertSame(0, $this->countRows('landing_page', 'id', $austriaOffersId));
        static::assertSame(0, $this->countRows('landing_page_content_layout', 'landing_page_id', $austriaOffersId));
        static::assertSame(1, $this->countRows('landing_page', 'id', $summerSaleId));
        static::assertSame(1, $this->countRows('landing_page_content_layout', 'landing_page_id', $summerSaleId));
        static::assertSame($summerSalePageId, $this->findShownPage($summerSaleId, $austria));
        static::assertSame($summerSalePageId, $this->findShownPage($summerSaleId, Uuid::randomHex()));
    }

    /**
     * The roles of the Experience Studio grant no `landing_page:delete`: the delete must not remove a landing page that
     * still shows a different page, also when a different user assigned the deleted page to it.
     */
    #[Group('spec:ES-MANAGE-053')]
    #[TestDox('keeps a landing page that shows a different page in a single sales channel, and removes only the row of the deleted page')]
    public function testKeepsALandingPageThatShowsADifferentPageInADifferentSalesChannel(): void
    {
        $summerDeId = $this->fixtures->createLayout('Summer DE', 'landing_page');
        $summerAtId = $this->fixtures->createLayout('Summer AT', 'landing_page');
        $madamePinselDe = TestDefaults::SALES_CHANNEL;
        $austria = $this->createStorefront('Austria');
        $summerSaleId = $this->createLandingPage('Summer sale');
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $summerSaleId, 'salesChannelId' => $madamePinselDe, 'contentLayoutId' => $summerDeId],
            ['landingPageId' => $summerSaleId, 'salesChannelId' => $austria, 'contentLayoutId' => $summerAtId],
        ], $this->context);

        $this->deleter->delete($summerDeId, LayoutOverviewFixtures::createRestrictedContext(['content_layout:delete']));

        static::assertSame(0, $this->countRows('content_layout', 'id', $summerDeId));
        static::assertSame(1, $this->countRows('landing_page', 'id', $summerSaleId));
        static::assertSame(1, $this->countRows('landing_page_content_layout', 'landing_page_id', $summerSaleId));
        static::assertSame($summerAtId, $this->findShownPage($summerSaleId, $austria));
        static::assertNull($this->findShownPage($summerSaleId, $madamePinselDe));
    }

    #[Group('spec:ES-MANAGE-050')]
    #[TestDox('keeps a landing page with a Shopping Experiences layout, which it then shows')]
    public function testKeepsALandingPageWithAShoppingExperiencesLayout(): void
    {
        $springSpecialId = $this->fixtures->createLayout('Spring special', 'landing_page');
        $springLayoutId = $this->createShoppingExperiencesLayout('Spring layout');
        $springCampaignId = $this->createLandingPage('Spring campaign', $springLayoutId);
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $springCampaignId, 'salesChannelId' => null, 'contentLayoutId' => $springSpecialId],
        ], $this->context);
        static::assertSame($springSpecialId, $this->findShownPage($springCampaignId, TestDefaults::SALES_CHANNEL));

        $this->deleter->delete($springSpecialId, $this->context);

        static::assertSame(0, $this->countRows('content_layout', 'id', $springSpecialId));
        static::assertSame(0, $this->countRows('landing_page_content_layout', 'landing_page_id', $springCampaignId));
        static::assertNull($this->findShownPage($springCampaignId, TestDefaults::SALES_CHANNEL));
        static::assertSame($springLayoutId, $this->findShoppingExperiencesLayout($springCampaignId));
    }

    /**
     * The roles of the Experience Studio grant no `landing_page:delete`, so the landing pages of a page are deleted in
     * the system scope. The delete of a page must not reach a landing page of the shop that a user assigned the page
     * to.
     */
    #[Group('spec:ES-MANAGE-051')]
    #[TestDox('does not delete a landing page of the shop with a Shopping Experiences layout that a user without the privileges for landing pages assigned the page to')]
    public function testUserWithoutTheLandingPagePrivilegesDeletesNoLandingPageOfTheShop(): void
    {
        $pageId = $this->fixtures->createLayout('Winter sale', 'landing_page');
        $imprintId = $this->createLandingPage('Imprint', $this->createShoppingExperiencesLayout('Imprint layout'));
        $context = LayoutOverviewFixtures::createRestrictedContext([
            'content_layout:delete',
            'landing_page_content_layout:create',
            'landing_page_content_layout:delete',
        ]);
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $imprintId, 'salesChannelId' => null, 'contentLayoutId' => $pageId],
        ], $context);

        $this->deleter->delete($pageId, $context);

        static::assertSame(0, $this->countRows('content_layout', 'id', $pageId));
        static::assertSame(1, $this->countRows('landing_page', 'id', $imprintId));

        $this->expectException(MissingPrivilegeException::class);

        static::getContainer()->get('landing_page.repository')->delete([['id' => $imprintId]], $context);
    }

    #[TestDox('deletes a landing page that shows the page in a single sales channel and no page for all sales channels')]
    public function testDeletesALandingPageWithoutAPageForAllSalesChannels(): void
    {
        $pageId = $this->fixtures->createLayout('Austria special', 'landing_page');
        $landingPageId = $this->createLandingPage('Austria offers');
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $landingPageId, 'salesChannelId' => TestDefaults::SALES_CHANNEL, 'contentLayoutId' => $pageId],
        ], $this->context);

        $this->deleter->delete($pageId, $this->context);

        static::assertSame(0, $this->countRows('landing_page', 'id', $landingPageId));
    }

    #[TestDox('deletes a page whose landing pages all stay without the privilege to delete landing pages')]
    public function testDeletesAPageWhoseLandingPagesStayWithoutTheLandingPageDeletePrivilege(): void
    {
        $summerSalePageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $austriaSpecialId = $this->fixtures->createLayout('Austria special', 'landing_page');
        $landingPageId = $this->createLandingPage('Summer sale');
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $landingPageId, 'salesChannelId' => null, 'contentLayoutId' => $summerSalePageId],
            ['landingPageId' => $landingPageId, 'salesChannelId' => TestDefaults::SALES_CHANNEL, 'contentLayoutId' => $austriaSpecialId],
        ], $this->context);

        $this->deleter->delete($austriaSpecialId, LayoutOverviewFixtures::createRestrictedContext(['content_layout:delete', 'landing_page_content_layout:delete']));

        static::assertSame(0, $this->countRows('content_layout', 'id', $austriaSpecialId));
        static::assertSame(1, $this->countRows('landing_page', 'id', $landingPageId));
    }

    #[Group('spec:ES-WORKSPACES-009')]
    #[TestDox('removes the layout from the canvas of each workspace and keeps the other items there')]
    public function testRemovesTheLayoutFromEachWorkspace(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $otherLayoutId = $this->fixtures->createLayout('Winter sale', 'landing_page');
        $this->fixtures->createWorkspace('Campaigns', ['Summer sale', 'Winter sale', 'Summer sale']);
        $this->fixtures->createWorkspace('Drafts', ['Summer sale']);
        $this->fixtures->createWorkspace('Archive', ['Winter sale']);

        $this->deleter->delete($layoutId, $this->context);

        static::assertSame([$otherLayoutId], $this->frameLayoutIds('Campaigns'));
        static::assertSame([], $this->frameLayoutIds('Drafts'));
        static::assertSame([$otherLayoutId], $this->frameLayoutIds('Archive'));
    }

    #[DataProvider('defaultProvider')]
    #[TestDox('keeps a template that is the default $_dataName')]
    public function testKeepsADefaultTemplate(string $configKey, string $rootSource, ?string $salesChannelId): void
    {
        $layoutId = $this->fixtures->createLayout('Default template', $rootSource);
        $this->fixtures->createWorkspace('Campaigns', ['Default template']);
        $this->systemConfigService->set($configKey, $layoutId, $salesChannelId);

        try {
            $this->deleter->delete($layoutId, $this->context);
            static::fail('The default template was deleted.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_IS_DEFAULT, $exception->getErrorCode());
        }

        static::assertSame(1, $this->countRows('content_layout', 'id', $layoutId));
        static::assertSame([$layoutId], $this->frameLayoutIds('Campaigns'));
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function defaultProvider(): iterable
    {
        yield 'of products for all sales channels' => [ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'product', null];
        yield 'of products for one sales channel' => [ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'product', TestDefaults::SALES_CHANNEL];
        yield 'of categories for all sales channels' => [CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'category', null];
        yield 'of categories for one sales channel' => [CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, 'category', TestDefaults::SALES_CHANNEL];
    }

    #[TestDox('keeps a template that becomes the default while the delete runs, with the same error as a default before the delete')]
    public function testKeepsATemplateThatBecomesTheDefaultWhileTheDeleteRuns(): void
    {
        $templateId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $productId = $this->createProducts(1)[0];
        static::getContainer()->get('product_content_layout.repository')->create([
            ['productId' => $productId, 'salesChannelId' => null, 'contentLayoutId' => $templateId],
        ], $this->context);
        $systemConfigService = $this->systemConfigService;
        // A different user makes the template the default after the deleter checked the defaults.
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            PreWriteValidationEvent::class,
            static function (PreWriteValidationEvent $event) use ($systemConfigService, $templateId): void {
                foreach ($event->getCommands() as $command) {
                    if ($command instanceof DeleteCommand && $command->getEntityName() === 'product_content_layout') {
                        $systemConfigService->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $templateId);
                    }
                }
            },
        );

        try {
            $this->deleter->delete($templateId, $this->context);
            static::fail('The default template was deleted.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_IS_DEFAULT, $exception->getErrorCode());
            static::assertSame(Response::HTTP_CONFLICT, $exception->getStatusCode());
        }

        static::assertSame(1, $this->countRows('content_layout', 'id', $templateId));
        static::assertSame(1, $this->countRows('product_content_layout', 'product_id', $productId));
    }

    #[TestDox('keeps a template that a different request made the default while the delete waited for the lock of the layout')]
    public function testKeepsATemplateThatBecomesTheDefaultWhileTheDeleteWaitsForTheLock(): void
    {
        $templateId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $systemConfigService = $this->systemConfigService;
        $rowLock = static::getContainer()->get(LayoutRowLock::class);
        $waitingRowLock = static::createStub(LayoutRowLock::class);
        $waitingRowLock->method('run')->willReturnCallback(
            static function (string $layoutId, \Closure $operation) use ($rowLock, $systemConfigService, $templateId): mixed {
                // The request that held the lock made the template the default.
                $systemConfigService->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $templateId);

                return $rowLock->run($layoutId, static fn (): mixed => $operation());
            }
        );

        try {
            $this->createDeleter($waitingRowLock)->delete($templateId, $this->context);
            static::fail('The default template was deleted.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_IS_DEFAULT, $exception->getErrorCode());
        }

        static::assertSame(1, $this->countRows('content_layout', 'id', $templateId));
    }

    /**
     * A deleted landing page leaves its assignment rows, because `landing_page_id` has no foreign key. The Overview
     * counts no landing page for such a row, so the delete must count none either.
     */
    #[TestDox('deletes a page whose landing page was deleted, with the assignment row the landing page left')]
    public function testDeletesAPageWhoseLandingPageWasDeleted(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $landingPageId = $this->createLandingPage('Summer sale');
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $landingPageId, 'salesChannelId' => null, 'contentLayoutId' => $pageId],
        ], $this->context);
        static::getContainer()->get('landing_page.repository')->delete([['id' => $landingPageId]], $this->context);
        static::assertSame(1, $this->countRows('landing_page_content_layout', 'content_layout_id', $pageId));

        $this->deleter->delete($pageId, $this->context, 0);

        static::assertSame(0, $this->countRows('content_layout', 'id', $pageId));
        static::assertSame(0, $this->countRows('landing_page_content_layout', 'content_layout_id', $pageId));
    }

    #[TestDox('deletes a page only when the number of landing pages it removes is the number the caller confirmed')]
    public function testRefusesThePageWhenItsNumberOfLandingPagesChanged(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $landingPageIds = [$this->createLandingPage('Summer sale DE'), $this->createLandingPage('Summer sale AT')];
        static::getContainer()->get('landing_page_content_layout.repository')->create(array_map(
            static fn (string $landingPageId): array => ['landingPageId' => $landingPageId, 'salesChannelId' => null, 'contentLayoutId' => $pageId],
            $landingPageIds,
        ), $this->context);

        try {
            // The caller showed one landing page, and a different user assigned the page to a second one since.
            $this->deleter->delete($pageId, $this->context, 1);
            static::fail('The page was deleted with a landing page the caller did not confirm.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_LANDING_PAGES_CHANGED, $exception->getErrorCode());
            static::assertSame(Response::HTTP_CONFLICT, $exception->getStatusCode());
        }

        static::assertSame(1, $this->countRows('content_layout', 'id', $pageId));
        static::assertSame(2, $this->countRows('landing_page', 'id', ...$landingPageIds));

        $this->deleter->delete($pageId, $this->context, 2);

        static::assertSame(0, $this->countRows('content_layout', 'id', $pageId));
        static::assertSame(0, $this->countRows('landing_page', 'id', ...$landingPageIds));
    }

    #[TestDox('deletes nothing and names the missing privilege when the user may not delete layouts, also when the user may delete the assignments')]
    public function testDeletesNothingWithoutThePrivileges(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $landingPageId = $this->createLandingPage('Summer sale');
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $landingPageId, 'salesChannelId' => null, 'contentLayoutId' => $pageId],
        ], $this->context);
        $this->fixtures->createWorkspace('Campaigns', ['Summer sale']);

        try {
            $this->deleter->delete($pageId, LayoutOverviewFixtures::createRestrictedContext(['landing_page_content_layout:delete', 'landing_page:delete']));
            static::fail('The page was deleted without the privileges.');
        } catch (MissingPrivilegeException $exception) {
            static::assertSame(['content_layout:delete'], json_decode($exception->getMessage(), true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
        }

        static::assertSame(1, $this->countRows('landing_page_content_layout', 'landing_page_id', $landingPageId));

        static::assertSame(1, $this->countRows('content_layout', 'id', $pageId));
        static::assertSame(1, $this->countRows('landing_page', 'id', $landingPageId));
        static::assertSame([$pageId], $this->frameLayoutIds('Campaigns'));
    }

    #[Group('spec:ES-MANAGE-051')]
    #[Group('spec:ES-MANAGE-052')]
    #[TestDox('deletes a page with the landing page the Overview created with it, and a template with its assignments, with the privileges of the deleter role, which has none for assignments, landing pages and workspaces')]
    public function testDeletesWithThePrivilegesOfTheDeleterRole(): void
    {
        ['id' => $pageId, 'landingPageId' => $landingPageId] = static::getContainer()->get(LayoutCreator::class)
            ->createPage('Summer sale', 'summer-sale', [TestDefaults::SALES_CHANNEL], $this->context);
        $this->ids->set('Summer sale', $pageId);
        $templateId = $this->fixtures->createLayout('Product detail', 'product');
        $productId = $this->createProducts(1)[0];
        static::getContainer()->get('product_content_layout.repository')->create([
            ['productId' => $productId, 'salesChannelId' => null, 'contentLayoutId' => $templateId],
        ], $this->context);
        $this->fixtures->createWorkspace('Campaigns', ['Summer sale', 'Product detail']);
        $context = LayoutOverviewFixtures::createRestrictedContext(['content_layout:delete', 'content_workspace:delete']);

        $this->deleter->delete($pageId, $context);
        $this->deleter->delete($templateId, $context);

        static::assertSame(0, $this->countRows('content_layout', 'id', $pageId, $templateId));
        static::assertSame(0, $this->countRows('landing_page', 'id', $landingPageId));
        static::assertSame(0, $this->countRows('product_content_layout', 'product_id', $productId));
        static::assertSame([], $this->frameLayoutIds('Campaigns'));
    }

    /**
     * The editor role may assign any page to any landing page, so the assignments alone do not tell which landing pages
     * belong to a page: only the landing page that the Overview created with the page does.
     */
    #[Group('spec:ES-MANAGE-054')]
    #[TestDox('deletes a landing page that the Overview did not create with the page only with the privilege to delete landing pages')]
    public function testDeletesALandingPageTheOverviewDidNotCreateOnlyWithTheLandingPagePrivilege(): void
    {
        $springSpecialId = $this->fixtures->createLayout('Spring special', 'landing_page');
        $springCampaignId = $this->createLandingPage('Spring campaign');
        static::getContainer()->get('landing_page_content_layout.repository')->create([
            ['landingPageId' => $springCampaignId, 'salesChannelId' => null, 'contentLayoutId' => $springSpecialId],
        ], $this->context);
        $allRoles = [
            'content_layout:delete',
            'content_workspace:delete',
            'landing_page_content_layout:create',
            'landing_page_content_layout:update',
            'landing_page_content_layout:delete',
        ];

        try {
            $this->deleter->delete($springSpecialId, LayoutOverviewFixtures::createRestrictedContext($allRoles), 1);
            static::fail('The landing page was deleted without the privilege to delete landing pages.');
        } catch (MissingPrivilegeException $exception) {
            static::assertSame(['landing_page:delete'], json_decode($exception->getMessage(), true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
        }

        static::assertSame(1, $this->countRows('content_layout', 'id', $springSpecialId));
        static::assertSame(1, $this->countRows('landing_page', 'id', $springCampaignId));
        static::assertSame(1, $this->countRows('landing_page_content_layout', 'landing_page_id', $springCampaignId));

        $this->deleter->delete($springSpecialId, LayoutOverviewFixtures::createRestrictedContext([...$allRoles, 'landing_page:delete']), 1);

        static::assertSame(0, $this->countRows('content_layout', 'id', $springSpecialId));
        static::assertSame(0, $this->countRows('landing_page', 'id', $springCampaignId));
    }

    /**
     * A landing page that the Overview created with a different page belongs to that page.
     */
    #[TestDox('deletes no landing page that the Overview created with a different page without the privilege to delete landing pages')]
    public function testDeletesNoLandingPageOfADifferentPageWithoutTheLandingPagePrivilege(): void
    {
        ['landingPageId' => $winterSaleLandingPageId] = static::getContainer()->get(LayoutCreator::class)
            ->createPage('Winter sale', 'winter-sale', [TestDefaults::SALES_CHANNEL], $this->context);
        $springSpecialId = $this->fixtures->createLayout('Spring special', 'landing_page');
        $repository = static::getContainer()->get('landing_page_content_layout.repository');
        $repository->delete(array_map(
            static fn (string $id): array => ['id' => $id],
            $repository->searchIds((new Criteria())->addFilter(new EqualsFilter('landingPageId', $winterSaleLandingPageId)), $this->context)->getIds(),
        ), $this->context);
        $repository->create([
            ['landingPageId' => $winterSaleLandingPageId, 'salesChannelId' => null, 'contentLayoutId' => $springSpecialId],
        ], $this->context);

        $this->expectException(MissingPrivilegeException::class);

        $this->deleter->delete($springSpecialId, LayoutOverviewFixtures::createRestrictedContext(['content_layout:delete']), 1);
    }

    #[TestDox('deletes nothing when no layout has the id')]
    public function testUnknownLayoutIsNotFound(): void
    {
        $id = Uuid::randomHex();

        $this->expectExceptionObject(ContentSystemException::contentLayoutNotFound($id));

        $this->deleter->delete($id, $this->context);
    }

    private function createDeleter(LayoutRowLock $rowLock): LayoutDeleter
    {
        $container = static::getContainer();

        return new LayoutDeleter(
            $container->get(Connection::class),
            $container->get(DefinitionInstanceRegistry::class),
            $container->get(ContentLayoutAssignableIndex::class),
            $container->get(ContentLayoutDefaultReader::class),
            $container->get('content_layout.repository'),
            $container->get('landing_page.repository'),
            $container->get('content_workspace.repository'),
            $rowLock,
        );
    }

    /**
     * @return list<string>
     */
    private function frameLayoutIds(string $workspaceName): array
    {
        $configuration = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT `configuration` FROM `content_workspace` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($this->ids->get($workspaceName))],
        );
        static::assertIsString($configuration);

        return array_column(json_decode($configuration, true, 512, \JSON_THROW_ON_ERROR)['frames'], 'layoutId');
    }

    /**
     * @return list<string>
     */
    private function createProducts(int $count): array
    {
        $products = [];
        for ($i = 0; $i < $count; ++$i) {
            $products[] = (new ProductBuilder($this->ids, 'product-' . $i))->price(10)->build();
        }

        static::getContainer()->get('product.repository')->create($products, $this->context);

        return array_column($products, 'id');
    }

    private function createCategory(): string
    {
        $id = Uuid::randomHex();
        static::getContainer()->get('category.repository')->create([['id' => $id, 'name' => 'Shoes']], $this->context);

        return $id;
    }

    private function createLandingPage(string $name, ?string $cmsPageId = null): string
    {
        $id = Uuid::randomHex();

        static::getContainer()->get('landing_page.repository')->create([[
            'id' => $id,
            'name' => $name,
            'url' => $id,
            'active' => true,
            'cmsPageId' => $cmsPageId,
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
        ]], $this->context);

        return $id;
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

    private function createShoppingExperiencesLayout(string $name): string
    {
        $id = Uuid::randomHex();

        static::getContainer()->get('cms_page.repository')->create([
            ['id' => $id, 'name' => $name, 'type' => 'landingpage'],
        ], $this->context);

        return $id;
    }

    private function findShoppingExperiencesLayout(string $landingPageId): ?string
    {
        $cmsPageId = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(`cms_page_id`)) FROM `landing_page` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($landingPageId)],
        );

        return \is_string($cmsPageId) ? $cmsPageId : null;
    }

    /**
     * The page that the storefront of the sales channel shows the landing page with.
     */
    private function findShownPage(string $landingPageId, string $salesChannelId): ?string
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $repository = static::getContainer()->get('landing_page_content_layout.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        return (new EntityLayoutResolver())->findLayoutId(
            'landingPageId',
            $landingPageId,
            Generator::generateSalesChannelContext(baseContext: $this->context, salesChannel: $salesChannel),
            $repository,
        );
    }

    private function countRows(string $table, string $column, string ...$ids): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            \sprintf('SELECT COUNT(*) FROM `%s` WHERE `%s` IN (:ids)', $table, $column),
            ['ids' => Uuid::fromHexToBytesList(array_values($ids))],
            ['ids' => ArrayParameterType::BINARY],
        );
    }
}
