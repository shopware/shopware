<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\Adapter\FactoryHelper\EntityLayoutResolver;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutAssigner;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutDeleter;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('framework')]
class LayoutAssignerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    /**
     * The key of the template for all sales channels in {@see self::productTemplates()}.
     */
    private const ALL_SALES_CHANNELS = '';

    private IdsCollection $ids;

    private LayoutOverviewFixtures $fixtures;

    private Context $context;

    private LayoutAssigner $assigner;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer(), $this->ids);
        $this->context = Context::createDefaultContext();
        $this->assigner = static::getContainer()->get(LayoutAssigner::class);
        $this->connection = static::getContainer()->get(Connection::class);
    }

    #[TestDox('assigns products to a product template for all sales channels')]
    public function testAssignsProductsForAllSalesChannels(): void
    {
        $templateId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        [$wallpaper, $brush] = $this->createProducts('Ida Wallpaper', 'Pinsel Pro Brush');

        $this->assigner->changeAssignments($templateId, [$wallpaper, $brush], [], $this->context);

        static::assertSame([
            $wallpaper => [self::ALL_SALES_CHANNELS => $templateId],
            $brush => [self::ALL_SALES_CHANNELS => $templateId],
        ], $this->productTemplates($wallpaper, $brush));
    }

    #[TestDox('changes a product from its previous template, and keeps the template it has in a single sales channel')]
    public function testChangesAProductFromItsPreviousTemplate(): void
    {
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $oldId = $this->fixtures->createLayout('Product Detail Old', 'product');
        $compactId = $this->fixtures->createLayout('Product Detail Compact', 'product');
        [$easel] = $this->createProducts('Easel');
        $this->assign('product', $easel, null, $oldId);
        $this->assign('product', $easel, TestDefaults::SALES_CHANNEL, $compactId);

        $this->assigner->changeAssignments($wideId, [$easel], [], $this->context);

        static::assertSame([
            $easel => [self::ALL_SALES_CHANNELS => $wideId, TestDefaults::SALES_CHANNEL => $compactId],
        ], $this->productTemplates($easel));
    }

    #[Group('spec:ES-MANAGE-041')]
    #[TestDox('keeps the template that a product has in a single sales channel, until a user deletes that template')]
    public function testATemplateOfASingleSalesChannelStaysUntilItIsDeleted(): void
    {
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $compactId = $this->fixtures->createLayout('Product Detail Compact', 'product');
        [$easel] = $this->createProducts('Easel');
        $this->assign('product', $easel, TestDefaults::SALES_CHANNEL, $compactId);
        $otherSalesChannelId = Uuid::randomHex();

        $this->assigner->changeAssignments($wideId, [$easel], [], $this->context);

        static::assertSame($wideId, $this->shownTemplate($easel, $otherSalesChannelId));
        static::assertSame($compactId, $this->shownTemplate($easel, TestDefaults::SALES_CHANNEL));
        $items = static::getContainer()->get(LayoutOverviewLoader::class)->loadPage(new LayoutOverviewQuery(), $this->context)['items'];
        static::assertSame(1, array_column($items, 'assignedCount', 'name')['Product Detail Compact']);

        static::getContainer()->get(LayoutDeleter::class)->delete($compactId, $this->context);

        static::assertSame($wideId, $this->shownTemplate($easel, TestDefaults::SALES_CHANNEL));
    }

    #[TestDox('ends only the assignments of the template for all sales channels')]
    public function testEndsOnlyTheAssignmentsForAllSalesChannels(): void
    {
        $templateId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $otherId = $this->fixtures->createLayout('Product Detail Old', 'product');
        [$wallpaper, $brush, $easel] = $this->createProducts('Ida Wallpaper', 'Pinsel Pro Brush', 'Easel');
        $this->assign('product', $wallpaper, null, $templateId);
        $this->assign('product', $brush, TestDefaults::SALES_CHANNEL, $templateId);
        $this->assign('product', $easel, null, $otherId);

        $this->assigner->changeAssignments($templateId, [], [$wallpaper, $brush, $easel], $this->context);

        static::assertSame([
            $brush => [TestDefaults::SALES_CHANNEL => $templateId],
            $easel => [self::ALL_SALES_CHANNELS => $otherId],
        ], $this->productTemplates($wallpaper, $brush, $easel));
    }

    #[TestDox('keeps the one assignment of a product that already has the template, and changes nothing')]
    public function testKeepsTheAssignmentOfAProductThatAlreadyHasTheTemplate(): void
    {
        $templateId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        [$easel] = $this->createProducts('Easel');
        $this->assign('product', $easel, null, $templateId);
        $rows = $this->fetchAssignmentRows($easel);

        $this->assigner->changeAssignments($templateId, [$easel], [], $this->context);

        static::assertCount(1, $rows);
        static::assertSame($rows, $this->fetchAssignmentRows($easel));
    }

    #[TestDox('changes nothing when a new assignment fails after the end of another one in the same change')]
    public function testAFailedChangeChangesNothing(): void
    {
        $templateId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        [$wallpaper, $easel] = $this->createProducts('Ida Wallpaper', 'Easel');
        $this->assign('product', $easel, null, $templateId);
        // The hook throws, so the new assignment fails after the assignment of the easel ended.
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            PreWriteValidationEvent::class,
            static function (PreWriteValidationEvent $event): void {
                foreach ($event->getCommands() as $command) {
                    if ($command instanceof InsertCommand && $command->getEntityName() === 'product_content_layout') {
                        throw new \RuntimeException('The assignment of "Ida Wallpaper" cannot be written.');
                    }
                }
            },
        );

        try {
            $this->assigner->changeAssignments($templateId, [$wallpaper], [$easel], $this->context);
            static::fail('The change did not fail.');
        } catch (\RuntimeException $exception) {
            static::assertSame('The assignment of "Ida Wallpaper" cannot be written.', $exception->getMessage());
        }

        static::assertSame([$easel => [self::ALL_SALES_CHANNELS => $templateId]], $this->productTemplates($wallpaper, $easel));
    }

    #[TestDox('assigns categories to a category template and ends the assignment of others in one change')]
    public function testAssignsAndUnassignsCategories(): void
    {
        $templateId = $this->fixtures->createLayout('Sale category', 'category');
        $shoes = $this->createCategory('Shoes');
        $hats = $this->createCategory('Hats');
        $this->assign('category', $hats, null, $templateId);

        $this->assigner->changeAssignments($templateId, [$shoes], [$hats], $this->context);

        $rows = static::getContainer()->get(Connection::class)->fetchAllKeyValue(
            'SELECT LOWER(HEX(`category_id`)), LOWER(HEX(`content_layout_id`)) FROM `category_content_layout` WHERE `sales_channel_id` IS NULL',
        );
        static::assertSame([$shoes => $templateId], $rows);
    }

    #[TestDox('skips the id of a product that does not exist')]
    public function testSkipsAProductThatDoesNotExist(): void
    {
        $templateId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        [$easel] = $this->createProducts('Easel');
        $deletedProductId = Uuid::randomHex();

        $this->assigner->changeAssignments($templateId, [$deletedProductId, $easel], [], $this->context);

        static::assertSame([$easel => [self::ALL_SALES_CHANNELS => $templateId]], $this->productTemplates($easel, $deletedProductId));
    }

    #[TestDox('assigns nothing to a page, because shoppers open a page through its landing pages')]
    public function testAssignsNothingToAPage(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        [$easel] = $this->createProducts('Easel');

        $this->expectExceptionObject(ContentSystemException::layoutNotAssignable($pageId, 'landing_page'));

        $this->assigner->changeAssignments($pageId, [$easel], [], $this->context);
    }

    #[TestDox('assigns nothing when no layout has the id')]
    public function testUnknownLayoutIsNotFound(): void
    {
        $id = Uuid::randomHex();

        $this->expectExceptionObject(ContentSystemException::contentLayoutNotFound($id));

        $this->assigner->changeAssignments($id, [Uuid::randomHex()], [], $this->context);
    }

    #[TestDox('changes nothing and names each missing privilege of the changes it would make')]
    public function testChangesNothingWithoutThePrivileges(): void
    {
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $oldId = $this->fixtures->createLayout('Product Detail Old', 'product');
        [$wallpaper, $brush, $easel] = $this->createProducts('Ida Wallpaper', 'Pinsel Pro Brush', 'Easel');
        $this->assign('product', $brush, null, $oldId);
        $this->assign('product', $easel, null, $wideId);

        try {
            $this->assigner->changeAssignments($wideId, [$wallpaper, $brush], [$easel], LayoutOverviewFixtures::createRestrictedContext(['content_layout:read', 'product_content_layout:create']));
            static::fail('The assignments changed without the privileges.');
        } catch (MissingPrivilegeException $exception) {
            static::assertStringNotContainsString('product_content_layout:create', $exception->getMessage());
            static::assertStringContainsString('product_content_layout:update', $exception->getMessage());
            static::assertStringContainsString('product_content_layout:delete', $exception->getMessage());
        }

        static::assertSame([
            $brush => [self::ALL_SALES_CHANNELS => $oldId],
            $easel => [self::ALL_SALES_CHANNELS => $wideId],
        ], $this->productTemplates($wallpaper, $brush, $easel));
    }

    #[TestDox('rejects a caller who can change no assignment before it locks a category')]
    public function testACallerWhoCanChangeNoAssignmentLocksNothing(): void
    {
        $templateId = $this->fixtures->createLayout('Sale category', 'category');
        // The category must be committed, so a second connection sees it: the one the default sales channel starts from.
        $categoryId = (string) $this->connection->fetchOne(
            'SELECT LOWER(HEX(`navigation_category_id`)) FROM `sales_channel` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)],
        );

        try {
            $this->assigner->changeAssignments($templateId, [$categoryId], [], LayoutOverviewFixtures::createRestrictedContext(['content_layout:read']));
            static::fail('A caller who can change no assignment was not rejected.');
        } catch (MissingPrivilegeException $exception) {
            static::assertSame(
                ['category_content_layout:create', 'category_content_layout:update'],
                json_decode($exception->getMessage(), true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges'],
            );
        }

        static::assertTrue($this->canLockFromAnotherConnection('category', $categoryId), 'The rejected change still holds the lock of the category.');
    }

    #[TestDox('changes the assignments with the privileges of the editor role')]
    public function testChangesWithThePrivilegesOfTheEditorRole(): void
    {
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $oldId = $this->fixtures->createLayout('Product Detail Old', 'product');
        [$wallpaper, $brush, $easel] = $this->createProducts('Ida Wallpaper', 'Pinsel Pro Brush', 'Easel');
        $this->assign('product', $brush, null, $oldId);
        $this->assign('product', $easel, null, $wideId);
        $context = LayoutOverviewFixtures::createRestrictedContext([
            'content_layout:read',
            'product_content_layout:create',
            'product_content_layout:update',
            'product_content_layout:delete',
        ]);

        $this->assigner->changeAssignments($wideId, [$wallpaper, $brush], [$easel], $context);

        static::assertSame([
            $wallpaper => [self::ALL_SALES_CHANNELS => $wideId],
            $brush => [self::ALL_SALES_CHANNELS => $wideId],
        ], $this->productTemplates($wallpaper, $brush, $easel));
    }

    /**
     * @return list<string>
     */
    private function createProducts(string ...$names): array
    {
        $products = array_map(fn (string $name): array => (new ProductBuilder($this->ids, $name))->name($name)->price(10)->build(), array_values($names));

        static::getContainer()->get('product.repository')->create($products, $this->context);

        return array_column($products, 'id');
    }

    private function createCategory(string $name): string
    {
        $id = $this->ids->get($name);
        static::getContainer()->get('category.repository')->create([['id' => $id, 'name' => $name]], $this->context);

        return $id;
    }

    /**
     * The template that the storefront of the sales channel shows the product with.
     */
    private function shownTemplate(string $productId, string $salesChannelId): ?string
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $repository = static::getContainer()->get('product_content_layout.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        return (new EntityLayoutResolver())->findLayoutId(
            'productId',
            $productId,
            Generator::generateSalesChannelContext(baseContext: $this->context, salesChannel: $salesChannel),
            $repository,
        );
    }

    private function assign(string $entity, string $entityId, ?string $salesChannelId, string $layoutId): void
    {
        $repository = static::getContainer()->get($entity . '_content_layout.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        $repository->create([
            [$entity . 'Id' => $entityId, 'salesChannelId' => $salesChannelId, 'contentLayoutId' => $layoutId],
        ], $this->context);
    }

    /**
     * @return array<string, array<string, string>> the template of each product, keyed by product id and then by
     *                                              sales channel id, with {@see self::ALL_SALES_CHANNELS} for all sales channels
     */
    private function productTemplates(string ...$productIds): array
    {
        $rows = static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT LOWER(HEX(`product_id`)) AS `product`, LOWER(HEX(`sales_channel_id`)) AS `sales_channel`, LOWER(HEX(`content_layout_id`)) AS `layout`
            FROM `product_content_layout` WHERE `product_id` IN (:ids) ORDER BY `sales_channel_id` IS NOT NULL',
            ['ids' => Uuid::fromHexToBytesList(array_values($productIds))],
            ['ids' => ArrayParameterType::BINARY],
        );

        $templates = [];
        foreach ($productIds as $productId) {
            foreach ($rows as $row) {
                if ($row['product'] === $productId) {
                    $templates[$productId][(string) $row['sales_channel']] = (string) $row['layout'];
                }
            }
        }

        return $templates;
    }

    /**
     * @return list<array<string, mixed>> the id and the last change of each assignment of the product
     */
    private function fetchAssignmentRows(string $productId): array
    {
        return static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT LOWER(HEX(`id`)) AS `id`, `updated_at` FROM `product_content_layout` WHERE `product_id` = :id',
            ['id' => Uuid::fromHexToBytes($productId)],
        );
    }

    /**
     * Whether a second connection locks the row at once. The transaction of the test keeps each row lock taken in it,
     * also the lock of a change whose savepoint was rolled back, so a row the change locked stays locked here.
     */
    private function canLockFromAnotherConnection(string $table, string $id): bool
    {
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $other->beginTransaction();

        try {
            $other->fetchOne(\sprintf('SELECT 1 FROM `%s` WHERE `id` = :id FOR UPDATE', $table), ['id' => Uuid::fromHexToBytes($id)]);

            return true;
        } catch (LockWaitTimeoutException) {
            return false;
        } finally {
            $other->rollBack();
            $other->close();
        }
    }
}
