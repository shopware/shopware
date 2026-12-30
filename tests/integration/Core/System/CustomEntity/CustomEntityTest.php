<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\CustomEntity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleEntity;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Lifecycle\AppLifecycle;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity as DALEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\MappingEntityClassesException;
use Shopware\Core\Framework\DataAbstractionLayer\Field as DAL;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolationException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\CustomEntity\Exception\CustomEntityXmlParsingException;
use Shopware\Core\System\CustomEntity\Schema\CustomEntityPersister;
use Shopware\Core\System\CustomEntity\Schema\CustomEntitySchemaUpdater;
use Shopware\Core\System\CustomEntity\Schema\SchemaUpdater;
use Shopware\Core\System\CustomEntity\Xml\CustomEntityXmlSchema;
use Shopware\Core\System\CustomEntity\Xml\Entities;
use Shopware\Core\System\CustomEntity\Xml\Entity;
use Shopware\Core\System\CustomEntity\Xml\Field\BoolField;
use Shopware\Core\System\CustomEntity\Xml\Field\DateField;
use Shopware\Core\System\CustomEntity\Xml\Field\EmailField;
use Shopware\Core\System\CustomEntity\Xml\Field\FloatField;
use Shopware\Core\System\CustomEntity\Xml\Field\IntField;
use Shopware\Core\System\CustomEntity\Xml\Field\JsonField;
use Shopware\Core\System\CustomEntity\Xml\Field\ManyToManyField;
use Shopware\Core\System\CustomEntity\Xml\Field\ManyToOneField;
use Shopware\Core\System\CustomEntity\Xml\Field\OneToManyField;
use Shopware\Core\System\CustomEntity\Xml\Field\OneToOneField;
use Shopware\Core\System\CustomEntity\Xml\Field\PriceField;
use Shopware\Core\System\CustomEntity\Xml\Field\StringField;
use Shopware\Core\System\CustomEntity\Xml\Field\TextField;
use Shopware\Core\Test\AppSystemTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;

/**
 * @internal
 */
#[Package('framework')]
class CustomEntityTest extends TestCase
{
    use AdminApiTestBehaviour;
    use AppSystemTestBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private const CATEGORY_TYPE = 'custom-entity-unit-test';

    /**
     * @var array<string, mixed>
     */
    private static array $defaults = [
        'position' => 1,
        'rating' => 2.2,
        'title' => 'Test',
        'content' => 'Test <123>',
        'display' => true,
        'payload' => ['foo' => 'Bar'],
        'email' => 'test@test.com',
    ];

    protected function tearDown(): void
    {
        static::getContainer()->get(SourceResolver::class)->reset();
    }

    #[AfterClass]
    public static function tearDownSomeOtherSharedFixtures(): void
    {
        $container = KernelLifecycleManager::bootKernel()->getContainer();

        self::cleanUp($container);

        foreach (['category', 'product'] as $entity) {
            $definition = $container->get(DefinitionInstanceRegistry::class)->getByEntityName($entity);

            foreach ($definition->getFields() as $field) {
                if (\str_starts_with($field->getPropertyName(), 'customEntity')) {
                    $definition->getFields()->remove($field->getPropertyName());
                }
            }
        }

        // ensure that the dal extensions are removed before continue with next test
        $categories = $container->get(Connection::class)->fetchAllAssociative('SELECT LOWER(HEX(id)), `type` FROM category WHERE `type` = :type', ['type' => self::CATEGORY_TYPE]);
        static::assertCount(0, $categories);

        $container->get(Connection::class)->executeStatement('DROP TABLE IF EXISTS `test_with_enum_column`');
    }

    /**
     * Cleanup, schema update and container initialisation costs much time, so we
     * only call this functions once and then execute all none schema updating tests
     * directly
     */
    public function testNoneSchemaChanges(): void
    {
        $container = $this->initBlogEntity();

        $ids = new IdsCollection();

        static::getContainer()->get(Connection::class)->beginTransaction();

        $this->testStorage($container);

        $this->testCreateFromXml();

        $this->testPersist();

        $this->testAutoPermissions();

        $this->testDefinition($container);

        $this->testRepository($ids, $container);

        $this->testEntityApi($ids);

        $this->testStoreApiAware($ids, $container);

        $this->testEventSystem($ids, $container);

        $this->testInheritance($ids, $container);

        $this->testAllowDisable(false);

        static::getContainer()->get(Connection::class)->rollBack();

        $this->cleanupAppData(static::getContainer());
    }

    public function testRestrictDeleteDoesNotPreventUninstallWhenEmpty(): void
    {
        $this->initBlogEntity();

        // allow disable is still false if it has entities with restrict delete
        // however you should still be able to uninstall the app if there are no entities
        $this->testAllowDisable(false);

        $appLifecycle = static::getContainer()->get(AppLifecycle::class);
        /** @var EntityRepository<AppCollection> $appRepository */
        $appRepository = static::getContainer()->get('app.repository');
        $context = Context::createDefaultContext();

        foreach ($appRepository->search(new Criteria(), $context)->getEntities() as $installedApp) {
            // we keep user data, uninstall with removing user data is tested in the cleanupAppData() method
            $appLifecycle->uninstall($installedApp->getName(), ['id' => $installedApp->getId()], $context, true);
        }

        // with keepUserData=true the custom entity schema is not removed during app uninstall,
        // therefore we need to clean up the custom entity schema manually
        self::cleanUp(static::getContainer());
    }

    public function testRestrictDeleteDoesPreventUninstallWhenDataIsStillThere(): void
    {
        $container = $this->initBlogEntity();

        $ids = new IdsCollection();
        $blog = self::blog('blog-2', $ids);
        $blog['topSellerRestrict'] = (new ProductBuilder($ids, 'top-seller-restrict'))->price(100)->build();

        $repository = $container->get('custom_entity_blog.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        $repository->create([$blog], Context::createDefaultContext());

        $appLifecycle = static::getContainer()->get(AppLifecycle::class);
        /** @var EntityRepository<AppCollection> $appRepository */
        $appRepository = static::getContainer()->get('app.repository');
        $context = Context::createDefaultContext();

        $exceptionThrown = false;
        try {
            foreach ($appRepository->search(new Criteria(), $context)->getEntities() as $installedApp) {
                $appLifecycle->uninstall($installedApp->getName(), ['id' => $installedApp->getId()], $context, true);
            }
        } catch (AppException $e) {
            static::assertSame(AppException::APP_RESTRICT_DELETE_PREVENTS_DEACTIVATION, $e->getErrorCode());
            $exceptionThrown = true;
        } finally {
            $this->cleanupAppData(static::getContainer());
        }

        static::assertTrue($exceptionThrown);
    }

    public function testSchemaUpdate(): void
    {
        $entities = CustomEntityXmlSchema::createFromXmlFile(__DIR__ . '/_fixtures/custom-entity-test/Resources/install.xml');

        static::getContainer()->get(CustomEntityPersister::class)->update($entities->toStorage());

        static::getContainer()->get(CustomEntitySchemaUpdater::class)->update();

        $schema = $this->getSchema();

        self::assertColumns($schema, 'custom_entity_blog', ['id', 'top_seller_id', 'author_id', 'created_at', 'updated_at', 'position', 'rating']);
        self::assertColumns($schema, 'ce_blog_comment', ['id', 'created_at', 'updated_at']);
        self::assertColumns($schema, 'custom_entity_to_remove', ['id', 'created_at', 'updated_at']);

        $entities = CustomEntityXmlSchema::createFromXmlFile(__DIR__ . '/_fixtures/custom-entity-test/Resources/update.xml');
        static::getContainer()
            ->get(CustomEntityPersister::class)
            ->update($entities->toStorage());

        static::getContainer()
            ->get(CustomEntitySchemaUpdater::class)
            ->update();

        $schema = $this->getSchema();

        self::assertColumns($schema, 'custom_entity_blog', ['id', 'created_at', 'updated_at', 'rating', 'payload', 'email']);
        self::assertColumns($schema, 'ce_blog_comment', ['id', 'created_at', 'updated_at', 'email']);

        static::assertFalse($schema->getTable('product')->hasColumn('ce_blog_comment_products_reverse_id'));
        static::assertFalse($schema->getTable('product')->hasColumn('custom_entity_to_remove_products_reverse_id'));

        static::assertFalse($schema->hasTable('custom_entity_blog_product'));
        static::assertFalse($schema->hasTable('custom_entity_to_remove'));

        self::cleanUp(static::getContainer());
    }

    public function testUpdateSkipsSchemaComparisonWhenEmpty(): void
    {
        self::cleanUp(static::getContainer());

        $schemaUpdater = $this->createMock(SchemaUpdater::class);
        $schemaUpdater->expects($this->never())->method('applyCustomEntities');

        $updater = new CustomEntitySchemaUpdater(
            static::getContainer()->get(Connection::class),
            static::getContainer()->get(LockFactory::class),
            $schemaUpdater,
        );

        $updater->update();
    }

    public function testUpdateIntrospectsOnlyRelevantTables(): void
    {
        self::cleanUp(static::getContainer());

        $entities = CustomEntityXmlSchema::createFromXmlFile(__DIR__ . '/_fixtures/custom-entity-test/Resources/install.xml');
        static::getContainer()->get(CustomEntityPersister::class)->update($entities->toStorage());

        $capturedCalls = [];
        $realSchemaUpdater = static::getContainer()->get(SchemaUpdater::class);
        $schemaUpdater = $this->createMock(SchemaUpdater::class);
        $schemaUpdater->expects($this->exactly(3))
            ->method('applyCustomEntities')
            ->willReturnCallback(static function (Schema $schema, array $tables) use ($realSchemaUpdater, &$capturedCalls): Schema {
                $capturedCalls[] = array_map(
                    static fn (Table $table): string => $table->getObjectName()->getUnqualifiedName()->getValue(),
                    $schema->getTables()
                );

                /** @var list<array{name: string, fields: string}> $tables */
                return $realSchemaUpdater->applyCustomEntities($schema, $tables);
            });

        $updater = new CustomEntitySchemaUpdater(
            static::getContainer()->get(Connection::class),
            static::getContainer()->get(LockFactory::class),
            $schemaUpdater,
        );

        // 1. Initial install: only referenced tables are introspected
        $updater->update();

        static::assertContains('product', $capturedCalls[0]);
        static::assertNotContains('order', $capturedCalls[0]);
        static::assertNotContains('customer', $capturedCalls[0]);
        static::assertNotContains('sales_channel', $capturedCalls[0]);

        $schemaManager = static::getContainer()->get(Connection::class)->createSchemaManager();
        $productAfterInstall = $schemaManager->introspectTableByQuotedName('product');
        static::assertTrue($productAfterInstall->hasColumn('ce_blog_comment_products_id'));
        static::assertTrue($productAfterInstall->hasColumn('custom_entity_to_remove_products_id'));
        static::assertTrue(TableHelper::tableExists(static::getContainer()->get(Connection::class), 'custom_entity_blog_products'));

        // 2. Idempotent re-run exercises the no-DDL path in applyNewSchema()
        $updater->update();

        // 3. Cleanup after emptying custom_entity: product is still discovered via COLUMNS/TABLE_CONSTRAINTS
        static::getContainer()->get(CustomEntityPersister::class)->update([]);
        $updater->update();

        static::assertContains('product', $capturedCalls[2]);
        static::assertNotContains('order', $capturedCalls[2]);
        static::assertNotContains('customer', $capturedCalls[2]);
        static::assertNotContains('sales_channel', $capturedCalls[2]);

        $productAfterCleanup = $schemaManager->introspectTableByQuotedName('product');
        static::assertFalse($productAfterCleanup->hasColumn('ce_blog_comment_products_id'));
        static::assertFalse($productAfterCleanup->hasColumn('custom_entity_to_remove_products_id'));
        foreach ($productAfterCleanup->getForeignKeys() as $foreignKey) {
            $fkName = $foreignKey->getObjectName()?->getIdentifier()->getValue() ?? '';
            static::assertStringStartsNotWith('fk_ce_', $fkName);
        }
        static::assertFalse(TableHelper::tableExists(static::getContainer()->get(Connection::class), 'custom_entity_blog_products'));
        static::assertFalse(TableHelper::tableExists(static::getContainer()->get(Connection::class), 'custom_entity_blog'));
    }

    public function testAllowDisableIsTrueIfNoRestrictDeleteIsUsed(): void
    {
        $this->loadAppsFromDir(__DIR__ . '/_fixtures/without-restrict-delete');

        $this->testAllowDisable(true);

        $this->cleanupAppData(static::getContainer());
    }

    public function testDoesNotRegisterCustomEntitiesIfAppIsInactive(): void
    {
        $this->loadAppsFromDir(__DIR__ . '/_fixtures/without-restrict-delete', false);

        $schema = $this->getSchema();

        static::assertFalse($schema->hasTable('custom_entity_blog_product'));
        static::assertFalse($schema->hasTable('custom_entity_to_remove'));

        $this->cleanupAppData(static::getContainer());
    }

    public function testInvalidDefaultTypesParsedCorrectly(): void
    {
        static::expectException(CustomEntityXmlParsingException::class);
        CustomEntityXmlSchema::createFromXmlFile(__DIR__ . '/_fixtures/default-value/custom-entity-test/Resources/invalid-default-value-entities.xml');
    }

    public function testDefaultValueIsRegistered(): void
    {
        $this->loadAppsFromDir(__DIR__ . '/_fixtures/default-value');
        $container = KernelLifecycleManager::bootKernel()->getContainer();

        $schema = $this->getSchema();
        static::assertTrue($schema->hasTable('ce_product_with_defaults'));
        $expectedDefaults = [
            'title' => 'default product title',
            'stock' => 10,
            'price' => 10.99,
            'active' => true,
            'releaseDate' => '2021-01-01 00:00:00',
            'email' => 'example@shopware.com',
            'description' => 'default product description',
        ];

        $context = Context::createDefaultContext();
        $repo = $container->get('ce_product_with_defaults.repository');
        static::assertInstanceOf(EntityRepository::class, $repo);
        $repo->create([['id' => Uuid::randomHex()]], $context);
        $entity = $repo->search(new Criteria(), $context)->getEntities()->first();
        static::assertInstanceOf(DALEntity::class, $entity);

        foreach ($expectedDefaults as $field => $defaultValue) {
            $entityValue = $entity->get($field);
            if ($field === 'releaseDate') {
                static::assertInstanceOf(\DateTimeImmutable::class, $entityValue);
                $entityValue = $entityValue->format('Y-m-d H:i:s');
            }

            static::assertSame($defaultValue, $entityValue);
        }

        $this->cleanupAppData(static::getContainer());
    }

    public function testPersistsCustomEntitiesIfSchemaContainsEnumColumns(): void
    {
        $connection = static::getContainer()->get(Connection::class);

        $connection->executeStatement('
            CREATE TABLE test_with_enum_column (
                id BINARY(16) NOT NULL PRIMARY KEY,
                enum_column ENUM(\'foo\', \'bar\') DEFAULT NULL
            )
        ');

        $columns = $connection->executeQuery('DESCRIBE test_with_enum_column')->fetchAllAssociative();

        $this->loadAppsFromDir(__DIR__ . '/_fixtures/custom-entity-test', false);

        $schema = $this->getSchema();
        static::assertTrue($schema->hasTable('test_with_enum_column'));
        static::assertTrue($schema->hasTable('custom_entity_blog'));
        static::assertTrue($schema->hasTable('ce_blog_comment'));
        static::assertSame($columns, $connection->executeQuery('DESCRIBE test_with_enum_column')->fetchAllAssociative());

        $this->cleanupAppData(static::getContainer());
    }

    private function testStorage(ContainerInterface $container): void
    {
        $schema = $container
            ->get(Connection::class)
            ->createSchemaManager()
            ->introspectSchema();

        self::assertColumns($schema, 'custom_entity_blog', ['id', 'top_seller_restrict_id', 'top_seller_restrict_version_id', 'top_seller_cascade_id', 'top_seller_cascade_version_id', 'top_seller_set_null_id', 'top_seller_set_null_version_id', 'link_product_restrict_id', 'link_product_restrict_version_id', 'link_product_cascade_id', 'link_product_cascade_version_id', 'link_product_set_null_id', 'link_product_set_null_version_id', 'inherited_top_seller_id', 'inherited_top_seller_version_id', 'created_at', 'updated_at', 'position', 'rating', 'payload', 'email']);
        self::assertColumns($schema, 'custom_entity_blog_translation', ['custom_entity_blog_id', 'language_id', 'created_at', 'updated_at', 'title', 'content', 'display']);
        self::assertColumns($schema, 'ce_blog_comment', ['id', 'recommendation_id', 'recommendation_version_id', 'created_at', 'updated_at', 'email']);
        self::assertColumns($schema, 'ce_blog_comment_translation', ['ce_blog_comment_id', 'language_id', 'created_at', 'updated_at', 'title', 'content']);
        self::assertColumns($schema, 'custom_entity_blog_products', ['custom_entity_blog_id', 'product_id', 'product_version_id']);
        self::assertColumns($schema, 'product', ['customEntityBlogInheritedProducts', 'customEntityBlogInheritedTopSeller']);
        self::assertColumns($schema, 'category', ['custom_entity_blog_links_restrict_id', 'custom_entity_blog_links_set_null_id']);
    }

    private function testEventSystem(IdsCollection $ids, ContainerInterface $container): void
    {
        $blogRepository = $container->get('custom_entity_blog.repository');
        static::assertInstanceOf(EntityRepository::class, $blogRepository);

        $blogRepository->create([self::blog('blog-4', $ids)], Context::createDefaultContext());

        $event = $blogRepository->delete([['id' => $ids->get('blog-4')]], Context::createDefaultContext());

        static::assertSame(EntityWrittenContainerEvent::class, $event::class);
        static::assertCount(1, $event->getPrimaryKeys('custom_entity_blog'));
        static::assertContains($ids->get('blog-4'), $event->getPrimaryKeys('custom_entity_blog'));

        $cascade = $event->getPrimaryKeys('custom_entity_blog_products');
        static::assertCount(2, $cascade);

        $cascade = $event->getPrimaryKeys('ce_blog_comment');
        static::assertCount(2, $cascade);

        $cascade = $event->getPrimaryKeys('ce_blog_comment_translation');
        static::assertCount(2, $cascade);

        $cascade = $event->getPrimaryKeys('custom_entity_blog_translation');
        static::assertCount(1, $cascade);

        $categories = $event->getEventByEntityName('category');

        static::assertInstanceOf(EntityWrittenEvent::class, $categories);
        static::assertContains($ids->get('blog-4-c-set-null-1'), $categories->getIds());
        static::assertContains($ids->get('blog-4-c-set-null-2'), $categories->getIds());

        foreach ($categories->getWriteResults() as $result) {
            static::assertArrayHasKey('customEntityBlogLinksSetNullId', $result->getPayload());
            static::assertNull($result->getProperty('customEntityBlogLinksSetNullId'));
        }

        $blog = self::blog('blog-5', $ids);
        $blog['topSellerRestrict'] = (new ProductBuilder($ids, 'top-seller-restrict'))->price(100)->build();
        $blog['linksRestrict'] = [['id' => $ids->get('category-restrict-delete'), 'name' => 'test', 'type' => self::CATEGORY_TYPE]];

        $blogRepository->create([$blog], Context::createDefaultContext());

        try {
            $container->get('product.repository')->delete([['id' => $ids->get('top-seller-restrict')]], Context::createDefaultContext());
            static::fail('Expected delete restricted exception');
        } catch (\Exception $e) {
            static::assertInstanceOf(RestrictDeleteViolationException::class, $e);
        }

        try {
            $blogRepository->delete([['id' => $ids->get('blog-5')]], Context::createDefaultContext());
            static::fail('Expected delete restricted exception');
        } catch (\Exception $e) {
            static::assertInstanceOf(RestrictDeleteViolationException::class, $e);
        }

        // test correct order
        $container->get('category.repository')->delete([['id' => $ids->get('category-restrict-delete')]], Context::createDefaultContext());
        $blogRepository->delete([['id' => $ids->get('blog-5')]], Context::createDefaultContext());
        $container->get('product.repository')->delete([['id' => $ids->get('top-seller-restrict')]], Context::createDefaultContext());

        $blogRepository->create([self::blog('blog-6', $ids)], Context::createDefaultContext());

        $event = $container->get('product.repository')->delete([['id' => $ids->get('blog-6-top-seller-set-null')]], Context::createDefaultContext());
        $blogs = $event->getEventByEntityName('custom_entity_blog');
        static::assertInstanceOf(EntityWrittenEvent::class, $blogs);
        static::assertCount(1, $blogs->getIds());
        static::assertCount(1, $blogs->getWriteResults());
        static::assertArrayHasKey('topSellerSetNullId', $blogs->getWriteResults()[0]->getPayload());
        static::assertNull($blogs->getWriteResults()[0]->getProperty('topSellerSetNullId'));

        $event = $container->get('product.repository')->delete([['id' => $ids->get('blog-6-link-product-set-null')]], Context::createDefaultContext());
        $blogs = $event->getEventByEntityName('custom_entity_blog');
        static::assertInstanceOf(EntityWrittenEvent::class, $blogs);
        static::assertCount(1, $blogs->getIds());
        static::assertCount(1, $blogs->getWriteResults());
        static::assertArrayHasKey('linkProductSetNullId', $blogs->getWriteResults()[0]->getPayload());
        static::assertNull($blogs->getWriteResults()[0]->getProperty('linkProductSetNullId'));
    }

    private function testInheritance(IdsCollection $ids, ContainerInterface $container): void
    {
        $this->testOneToOneInheritance($ids, $container);
        $this->testManyToManyInheritance($ids, $container);
        $this->testManyToOneInheritance($ids, $container);
    }

    private function testManyToManyInheritance(IdsCollection $ids, ContainerInterface $container): void
    {
        $blog1 = [...self::$defaults, ...['id' => $ids->get('inh.blog.1')]];
        $blog2 = [...self::$defaults, ...['id' => $ids->get('inh.blog.2')]];

        $product = (new ProductBuilder($ids, 'inheritance'))
            ->price(100)
            ->add('customEntityBlogInheritedProducts', [$blog1])
            ->variant(
                (new ProductBuilder($ids, 'v1'))
                    ->price(100)
                    ->build()
            )
            ->variant(
                (new ProductBuilder($ids, 'v2'))
                    ->price(100)
                    ->add('customEntityBlogInheritedProducts', [$blog2])
                    ->build()
            )
            ->build();

        unset($product['type']);

        $event = $container->get('product.repository')
            ->upsert([$product], Context::createDefaultContext());

        static::assertNotCount(0, $event->getPrimaryKeys('product'));
        static::assertNotCount(0, $event->getPrimaryKeys('custom_entity_blog'));
        static::assertNotCount(0, $event->getPrimaryKeys('custom_entity_blog_inherited_products'));

        static::assertContains($ids->get('inh.blog.1'), $event->getPrimaryKeys('custom_entity_blog'));
        static::assertContains($ids->get('inh.blog.2'), $event->getPrimaryKeys('custom_entity_blog'));

        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        $criteria = new Criteria($ids->getList(['v1', 'v2']));
        $criteria->addAssociation('customEntityBlogInheritedProducts');

        $products = $container->get('product.repository')->search($criteria, $context)->getEntities();

        static::assertCount(2, $products);
        $v1 = $products->get($ids->get('v1'));

        static::assertInstanceOf(ProductEntity::class, $v1);
        static::assertTrue($v1->hasExtension('customEntityBlogInheritedProducts'));
        $inheritedProductsExtension = $v1->getExtension('customEntityBlogInheritedProducts');
        static::assertInstanceOf(EntityCollection::class, $inheritedProductsExtension);
        static::assertCount(1, $inheritedProductsExtension);
        $blog = $inheritedProductsExtension->first();
        static::assertInstanceOf(ArrayEntity::class, $blog);
        static::assertSame($blog1['id'], $blog->getId());

        $v2 = $products->get($ids->get('v2'));
        static::assertInstanceOf(ProductEntity::class, $v2);
        static::assertTrue($v2->hasExtension('customEntityBlogInheritedProducts'));
        $inheritedProductsExtension = $v2->getExtension('customEntityBlogInheritedProducts');
        static::assertInstanceOf(EntityCollection::class, $inheritedProductsExtension);
        static::assertCount(1, $inheritedProductsExtension);
        $blog = $inheritedProductsExtension->first();
        static::assertInstanceOf(ArrayEntity::class, $blog);
        static::assertSame($blog2['id'], $blog->getId());

        $blogRepository = $container->get('custom_entity_blog.repository');
        static::assertInstanceOf(EntityRepository::class, $blogRepository);
        $blogRepository->delete([['id' => $ids->get('inh.blog.2')]], $context);

        $criteria = new Criteria($ids->getList(['v2']));
        $criteria->addAssociation('customEntityBlogInheritedProducts');
        $products = $container->get('product.repository')->search($criteria, $context)->getEntities();

        $v2 = $products->get($ids->get('v2'));
        static::assertInstanceOf(ProductEntity::class, $v2);
        static::assertTrue($v2->hasExtension('customEntityBlogInheritedProducts'));
        $inheritedProductsExtension = $v2->getExtension('customEntityBlogInheritedProducts');
        static::assertInstanceOf(EntityCollection::class, $inheritedProductsExtension);
        static::assertCount(1, $inheritedProductsExtension);
        $blog = $inheritedProductsExtension->first();
        static::assertInstanceOf(ArrayEntity::class, $blog);
        static::assertSame($blog1['id'], $blog->getId());
    }

    private function testOneToOneInheritance(IdsCollection $ids, ContainerInterface $container): void
    {
        $blog1 = [...self::$defaults, ...['id' => $ids->get('inh.one-to-one.1')]];
        $blog2 = [...self::$defaults, ...['id' => $ids->get('inh.one-to-one.2')]];

        $product = (new ProductBuilder($ids, 'inheritance'))
            ->price(100)
            ->add('customEntityBlogInheritedLinkProduct', $blog1)
            ->variant(
                (new ProductBuilder($ids, 'one-to-one-1'))->price(100)->build()
            )
            ->variant(
                (new ProductBuilder($ids, 'one-to-one-2'))
                    ->price(100)
                    ->add('customEntityBlogInheritedLinkProduct', $blog2)
                    ->build()
            )
            ->build();

        $event = $container->get('product.repository')
            ->upsert([$product], Context::createDefaultContext());

        static::assertNotCount(0, $event->getPrimaryKeys('product'));
        static::assertNotCount(0, $event->getPrimaryKeys('custom_entity_blog'));

        static::assertContains($ids->get('inh.one-to-one.1'), $event->getPrimaryKeys('custom_entity_blog'));
        static::assertContains($ids->get('inh.one-to-one.2'), $event->getPrimaryKeys('custom_entity_blog'));

        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        $criteria = new Criteria($ids->getList(['one-to-one-1', 'one-to-one-2']));
        $criteria->addAssociation('customEntityBlogInheritedLinkProduct');

        $products = $container->get('product.repository')->search($criteria, $context)->getEntities();

        static::assertCount(2, $products);
        $v1 = $products->get($ids->get('one-to-one-1'));

        static::assertInstanceOf(ProductEntity::class, $v1);
        static::assertTrue($v1->hasExtension('customEntityBlogInheritedLinkProduct'));
        static::assertInstanceOf(ArrayEntity::class, $v1->getExtension('customEntityBlogInheritedLinkProduct'));
        static::assertSame($blog1['id'], $v1->getExtension('customEntityBlogInheritedLinkProduct')->getId());

        $v2 = $products->get($ids->get('one-to-one-2'));
        static::assertInstanceOf(ProductEntity::class, $v2);
        static::assertTrue($v2->hasExtension('customEntityBlogInheritedLinkProduct'));
        static::assertInstanceOf(ArrayEntity::class, $v2->getExtension('customEntityBlogInheritedLinkProduct'));
        static::assertSame($blog2['id'], $v2->getExtension('customEntityBlogInheritedLinkProduct')->getId());

        $context->addState('debug');
        $blogRepository = $container->get('custom_entity_blog.repository');
        static::assertInstanceOf(EntityRepository::class, $blogRepository);
        $blogRepository->delete([['id' => $ids->get('inh.one-to-one.2')]], $context);

        $criteria = new Criteria($ids->getList(['one-to-one-2']));
        $criteria->addAssociation('customEntityBlogInheritedLinkProduct');
        $products = $container->get('product.repository')->search($criteria, $context)->getEntities();

        $v2 = $products->get($ids->get('one-to-one-2'));
        static::assertInstanceOf(ProductEntity::class, $v2);
        static::assertTrue($v1->hasExtension('customEntityBlogInheritedLinkProduct'));
        static::assertInstanceOf(ArrayEntity::class, $v2->getExtension('customEntityBlogInheritedLinkProduct'));
        static::assertSame($blog1['id'], $v2->getExtension('customEntityBlogInheritedLinkProduct')->getId());
    }

    private function testManyToOneInheritance(IdsCollection $ids, ContainerInterface $container): void
    {
        $blog1 = [...self::$defaults, ...['id' => $ids->get('inh.many-to-one.1')]];
        $blog2 = [...self::$defaults, ...['id' => $ids->get('inh.many-to-one.2')]];

        $product = (new ProductBuilder($ids, 'inheritance'))
            ->price(100)
            ->add('customEntityBlogInheritedTopSeller', [$blog1])
            ->variant(
                (new ProductBuilder($ids, 'many-to-one-1'))
                    ->price(100)
                    ->build()
            )
            ->variant(
                (new ProductBuilder($ids, 'many-to-one-2'))
                    ->price(100)
                    ->add('customEntityBlogInheritedTopSeller', [$blog2])
                    ->build()
            )
            ->build();

        unset($product['type']);

        $event = $container->get('product.repository')
            ->upsert([$product], Context::createDefaultContext());

        static::assertNotCount(0, $event->getPrimaryKeys('product'));
        static::assertNotCount(0, $event->getPrimaryKeys('custom_entity_blog'));

        static::assertContains($ids->get('inh.many-to-one.1'), $event->getPrimaryKeys('custom_entity_blog'));
        static::assertContains($ids->get('inh.many-to-one.2'), $event->getPrimaryKeys('custom_entity_blog'));

        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        $criteria = new Criteria($ids->getList(['many-to-one-1', 'many-to-one-2']));
        $criteria->addAssociation('customEntityBlogInheritedTopSeller');

        $products = $container->get('product.repository')->search($criteria, $context)->getEntities();

        static::assertCount(2, $products);
        $v1 = $products->get($ids->get('many-to-one-1'));

        static::assertInstanceOf(ProductEntity::class, $v1);
        static::assertTrue($v1->hasExtension('customEntityBlogInheritedTopSeller'));
        static::assertInstanceOf(EntityCollection::class, $v1->getExtension('customEntityBlogInheritedTopSeller'));
        static::assertCount(1, $v1->getExtension('customEntityBlogInheritedTopSeller'));
        static::assertInstanceOf(ArrayEntity::class, $v1->getExtension('customEntityBlogInheritedTopSeller')->first());
        static::assertSame($blog1['id'], $v1->getExtension('customEntityBlogInheritedTopSeller')->first()->getId());

        $v2 = $products->get($ids->get('many-to-one-2'));
        static::assertInstanceOf(ProductEntity::class, $v2);
        static::assertTrue($v2->hasExtension('customEntityBlogInheritedTopSeller'));
        static::assertInstanceOf(EntityCollection::class, $v2->getExtension('customEntityBlogInheritedTopSeller'));
        static::assertCount(1, $v2->getExtension('customEntityBlogInheritedTopSeller'));
        static::assertInstanceOf(ArrayEntity::class, $v2->getExtension('customEntityBlogInheritedTopSeller')->first());
        static::assertSame($blog2['id'], $v2->getExtension('customEntityBlogInheritedTopSeller')->first()->getId());

        $blogRepository = $container->get('custom_entity_blog.repository');
        static::assertInstanceOf(EntityRepository::class, $blogRepository);
        $blogRepository->delete([['id' => $ids->get('inh.many-to-one.2')]], $context);

        $criteria = new Criteria($ids->getList(['many-to-one-2']));
        $criteria->addAssociation('customEntityBlogInheritedTopSeller');
        $products = $container->get('product.repository')->search($criteria, $context)->getEntities();

        $v2 = $products->get($ids->get('many-to-one-2'));
        static::assertInstanceOf(ProductEntity::class, $v2);
        static::assertTrue($v1->hasExtension('customEntityBlogInheritedTopSeller'));
        static::assertInstanceOf(EntityCollection::class, $v2->getExtension('customEntityBlogInheritedTopSeller'));
        static::assertCount(1, $v2->getExtension('customEntityBlogInheritedTopSeller'));
        static::assertInstanceOf(ArrayEntity::class, $v2->getExtension('customEntityBlogInheritedTopSeller')->first());
        static::assertSame($blog1['id'], $v2->getExtension('customEntityBlogInheritedTopSeller')->first()->getId());
    }

    /**
     * @param list<string> $columns
     */
    private static function assertColumns(Schema $schema, string $table, array $columns): void
    {
        static::assertTrue($schema->hasTable($table), \sprintf('Table %s do not exists', $table));

        $table = $schema->getTable($table);

        foreach ($columns as $column) {
            static::assertTrue($table->hasColumn($column), 'Column ' . $column . ' not found in table ' . $table->getObjectName()->toString());
        }
    }

    private function testCreateFromXml(): void
    {
        $entities = CustomEntityXmlSchema::createFromXmlFile(__DIR__ . '/_fixtures/custom-entity-test/Resources/entities.xml');

        $expected = new CustomEntityXmlSchema(
            __DIR__ . '/_fixtures/custom-entity-test/Resources',
            Entities::fromArray([
                'entities' => [
                    Entity::fromArray([
                        'name' => 'custom_entity_blog',
                        'fields' => [
                            IntField::fromArray(['name' => 'position', 'storeApiAware' => true]),
                            FloatField::fromArray(['name' => 'rating', 'storeApiAware' => true]),
                            StringField::fromArray(['name' => 'title', 'storeApiAware' => true, 'required' => true, 'translatable' => true]),
                            TextField::fromArray(['name' => 'content', 'storeApiAware' => true, 'allowHtml' => true, 'translatable' => true]),
                            BoolField::fromArray(['name' => 'display', 'storeApiAware' => true, 'translatable' => true]),
                            JsonField::fromArray(['name' => 'payload', 'storeApiAware' => false]),
                            EmailField::fromArray(['name' => 'email', 'storeApiAware' => false]),
                            PriceField::fromArray(['name' => 'price', 'storeApiAware' => false]),
                            DateField::fromArray(['name' => 'my_date', 'storeApiAware' => false]),
                            ManyToManyField::fromArray(['name' => 'products', 'storeApiAware' => true, 'reference' => 'product', 'inherited' => false]),
                            ManyToOneField::fromArray(['name' => 'top_seller_restrict', 'storeApiAware' => true, 'reference' => 'product', 'required' => false, 'inherited' => false, 'onDelete' => 'restrict']),
                            ManyToOneField::fromArray(['name' => 'top_seller_cascade', 'storeApiAware' => true, 'reference' => 'product', 'required' => true, 'inherited' => false, 'onDelete' => 'cascade']),
                            ManyToOneField::fromArray(['name' => 'top_seller_set_null', 'storeApiAware' => true, 'reference' => 'product', 'inherited' => false, 'onDelete' => 'set-null']),
                            OneToOneField::fromArray(['name' => 'link_product_restrict', 'storeApiAware' => false, 'reference' => 'product', 'inherited' => false, 'onDelete' => 'restrict']),
                            OneToOneField::fromArray(['name' => 'link_product_cascade', 'storeApiAware' => false, 'reference' => 'product', 'inherited' => false, 'onDelete' => 'cascade']),
                            OneToOneField::fromArray(['name' => 'link_product_set_null', 'storeApiAware' => false, 'reference' => 'product', 'inherited' => false, 'onDelete' => 'set-null']),
                            OneToManyField::fromArray(['name' => 'links_restrict', 'storeApiAware' => true, 'reference' => 'category', 'onDelete' => 'restrict']),
                            OneToManyField::fromArray(['name' => 'links_set_null', 'storeApiAware' => true, 'reference' => 'category', 'onDelete' => 'set-null']),

                            OneToManyField::fromArray(['name' => 'comments', 'storeApiAware' => true, 'reference' => 'ce_blog_comment', 'onDelete' => 'cascade', 'reverseRequired' => true]),

                            ManyToManyField::fromArray(['name' => 'inherited_products', 'storeApiAware' => true, 'reference' => 'product', 'inherited' => true]),
                            ManyToOneField::fromArray(['name' => 'inherited_top_seller', 'storeApiAware' => true, 'reference' => 'product', 'required' => false, 'inherited' => true, 'onDelete' => 'set-null']),
                            OneToOneField::fromArray(['name' => 'inherited_link_product', 'storeApiAware' => true, 'reference' => 'product', 'required' => false, 'inherited' => true, 'onDelete' => 'set-null']),
                        ],
                    ]),
                    Entity::fromArray([
                        'name' => 'ce_blog_comment',
                        'fields' => [
                            StringField::fromArray(['name' => 'title', 'storeApiAware' => true, 'required' => true, 'translatable' => true]),
                            TextField::fromArray(['name' => 'content', 'storeApiAware' => true, 'allowHtml' => true, 'translatable' => true]),
                            EmailField::fromArray(['name' => 'email', 'storeApiAware' => false]),
                            ManyToOneField::fromArray(['name' => 'recommendation', 'reference' => 'product', 'storeApiAware' => true, 'required' => false, 'onDelete' => 'set-null']),
                        ],
                    ]),
                ],
            ])
        );

        static::assertEquals($expected, $entities);
    }

    private function testPersist(): void
    {
        $storage = static::getContainer()->get(Connection::class)
            ->fetchAllAssociative('SELECT * FROM custom_entity ORDER BY name DESC');

        static::assertCount(2, $storage);

        $fields = [
            ['name' => 'position', 'type' => 'int', 'storeApiAware' => true, 'required' => false, 'default' => null],
            ['name' => 'rating', 'type' => 'float', 'storeApiAware' => true, 'required' => false, 'default' => null],
            ['name' => 'title', 'type' => 'string', 'required' => true, 'translatable' => true, 'storeApiAware' => true, 'default' => null],
            ['name' => 'content', 'type' => 'text', 'allowHtml' => true, 'translatable' => true, 'storeApiAware' => true, 'required' => false, 'default' => null],
            ['name' => 'display', 'type' => 'bool', 'translatable' => true, 'storeApiAware' => true, 'required' => false, 'default' => null],
            ['name' => 'payload', 'type' => 'json', 'storeApiAware' => false, 'required' => false],
            ['name' => 'email', 'type' => 'email', 'storeApiAware' => false, 'required' => false, 'default' => null],
            ['name' => 'price', 'type' => 'price', 'storeApiAware' => false, 'required' => false],
            ['name' => 'my_date', 'type' => 'date', 'storeApiAware' => false, 'required' => false, 'default' => null],
            ['name' => 'products', 'type' => 'many-to-many', 'reference' => 'product', 'storeApiAware' => true, 'inherited' => false, 'onDelete' => 'cascade', 'required' => false],
            ['name' => 'top_seller_restrict', 'type' => 'many-to-one', 'required' => false, 'reference' => 'product', 'storeApiAware' => true, 'inherited' => false, 'onDelete' => 'restrict'],
            ['name' => 'top_seller_cascade', 'type' => 'many-to-one', 'required' => true, 'reference' => 'product', 'storeApiAware' => true, 'inherited' => false, 'onDelete' => 'cascade'],
            ['name' => 'top_seller_set_null', 'type' => 'many-to-one', 'required' => false, 'reference' => 'product', 'storeApiAware' => true, 'inherited' => false, 'onDelete' => 'set-null'],
            ['name' => 'link_product_restrict', 'type' => 'one-to-one', 'required' => false, 'reference' => 'product', 'storeApiAware' => false, 'inherited' => false, 'onDelete' => 'restrict'],
            ['name' => 'link_product_cascade', 'type' => 'one-to-one', 'required' => false, 'reference' => 'product', 'storeApiAware' => false, 'inherited' => false, 'onDelete' => 'cascade'],
            ['name' => 'link_product_set_null', 'type' => 'one-to-one', 'required' => false, 'reference' => 'product', 'storeApiAware' => false, 'inherited' => false, 'onDelete' => 'set-null'],
            ['name' => 'links_restrict', 'type' => 'one-to-many', 'reference' => 'category', 'storeApiAware' => true, 'inherited' => false, 'onDelete' => 'restrict', 'reverseRequired' => false],
            ['name' => 'links_set_null', 'type' => 'one-to-many', 'reference' => 'category', 'storeApiAware' => true, 'inherited' => false, 'onDelete' => 'set-null', 'reverseRequired' => false],
            ['name' => 'comments', 'type' => 'one-to-many', 'reference' => 'ce_blog_comment', 'storeApiAware' => true, 'inherited' => false, 'onDelete' => 'cascade', 'reverseRequired' => true],
            ['name' => 'inherited_products', 'type' => 'many-to-many', 'reference' => 'product', 'storeApiAware' => true, 'inherited' => true, 'onDelete' => 'cascade', 'required' => false],
            ['name' => 'inherited_top_seller', 'type' => 'many-to-one', 'required' => false, 'reference' => 'product', 'storeApiAware' => true, 'inherited' => true, 'onDelete' => 'set-null'],
            ['name' => 'inherited_link_product', 'type' => 'one-to-one', 'required' => false, 'reference' => 'product', 'storeApiAware' => true, 'inherited' => true, 'onDelete' => 'set-null'],
        ];

        static::assertSame('custom_entity_blog', $storage[0]['name']);
        static::assertEquals($fields, json_decode((string) $storage[0]['fields'], true, 512, \JSON_THROW_ON_ERROR));

        $fields = [
            ['name' => 'title', 'type' => 'string', 'required' => true, 'translatable' => true, 'storeApiAware' => true, 'default' => null],
            ['name' => 'content', 'type' => 'text', 'required' => false, 'allowHtml' => true, 'translatable' => true, 'storeApiAware' => true, 'default' => null],
            ['name' => 'email', 'type' => 'email', 'required' => false, 'storeApiAware' => false, 'default' => null],
            ['name' => 'recommendation', 'type' => 'many-to-one', 'reference' => 'product', 'storeApiAware' => true, 'required' => false, 'inherited' => false, 'onDelete' => 'set-null'],
        ];
        static::assertSame('ce_blog_comment', $storage[1]['name']);
        static::assertEquals($fields, json_decode((string) $storage[1]['fields'], true, 512, \JSON_THROW_ON_ERROR));

        static::assertNotNull($storage[0]['created_at']);
        static::assertNotNull($storage[1]['created_at']);

        $entities = CustomEntityXmlSchema::createFromXmlFile(__DIR__ . '/_fixtures/custom-entity-test/Resources/entities.xml');

        static::getContainer()
            ->get(CustomEntityPersister::class)
            ->update($entities->toStorage());

        $storage = static::getContainer()->get(Connection::class)
            ->fetchAllAssociative('SELECT * FROM custom_entity ORDER BY name');

        static::assertCount(2, $storage);
        static::assertNotNull($storage[0]['updated_at']);
        static::assertNotNull($storage[1]['updated_at']);
    }

    private function testRepository(IdsCollection $ids, ContainerInterface $container): void
    {
        $blogs = self::blog('blog-2', $ids);

        $repository = $container->get('custom_entity_blog.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        $manyToManyRepo = $container->get('custom_entity_blog_inherited_products.repository');
        static::assertInstanceOf(EntityRepository::class, $manyToManyRepo);

        $exceptionWasThrown = false;

        try {
            $manyToManyRepo->search(new Criteria(), Context::createDefaultContext());
        } catch (MappingEntityClassesException) {
            $exceptionWasThrown = true;
        } finally {
            static::assertTrue($exceptionWasThrown, 'Excepted exception to be thrown.');
        }

        $repository->create([$blogs], Context::createDefaultContext());

        $criteria = new Criteria($ids->getList(['blog-2']));
        $criteria->addAssociation('products');
        $criteria->addAssociation('comments');
        $criteria->addAssociation('topSellerCascade');
        $criteria->addAssociation('topSellerSetNull');
        $criteria->addAssociation('linkProductCascade');
        $criteria->addAssociation('linkProductSetNull');
        $criteria->addAssociation('linksSetNull');

        $blogs = $repository->search($criteria, Context::createDefaultContext())->getEntities();

        static::assertCount(1, $blogs);
        $blog = $blogs->first();

        static::assertInstanceOf(DALEntity::class, $blog);
        static::assertSame($ids->get('blog-2'), $blog->get('id'));
        static::assertSame(1, $blog->get('position'));
        static::assertSame(2.2, $blog->get('rating'));
        static::assertSame('blog-2', $blog->get('title'));
        static::assertSame('Test &lt;123&gt;', $blog->get('content'));
        static::assertTrue($blog->get('display'));
        static::assertSame(['foo' => 'Bar'], $blog->get('payload'));
        static::assertSame('test@test.com', $blog->get('email'));
        static::assertInstanceOf(\DateTimeImmutable::class, $blog->get('myDate'));
        static::assertEquals(new PriceCollection([new Price(Defaults::CURRENCY, 10, 10, false)]), $blog->get('price'));

        static::assertInstanceOf(ArrayEntity::class, $blog);
        static::assertSame($ids->get('blog-2'), $blog->getId());
        static::assertInstanceOf(ProductEntity::class, $blog->get('topSellerCascade'));
        static::assertInstanceOf(ProductEntity::class, $blog->get('topSellerSetNull'));
        static::assertInstanceOf(ProductEntity::class, $blog->get('linkProductCascade'));
        static::assertInstanceOf(ProductEntity::class, $blog->get('linkProductSetNull'));
        static::assertCount(2, $blog->get('products'));
        static::assertCount(2, $blog->get('comments'));
        static::assertCount(2, $blog->get('linksSetNull'));
    }

    private function testEntityApi(IdsCollection $ids): void
    {
        $client = $this->getBrowser();

        // create
        $client->jsonRequest('POST', '/api/custom-entity-blog', self::blog('blog-1', $ids));
        $response = $client->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), print_r((string) $response->getContent(), true));

        // update
        $client->jsonRequest(
            'PATCH',
            '/api/custom-entity-blog/' . $ids->get('blog-1'),
            ['id' => $ids->get('blog-1'), 'title' => 'update'],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $response = $client->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), print_r($response->getContent(), true));

        // list
        $client->request('GET', '/api/custom-entity-blog', ['ids' => [$ids->get('blog-1')]], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = $client->getResponse();
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), print_r($body, true));

        static::assertIsArray($body);
        static::assertArrayHasKey('total', $body);
        static::assertArrayHasKey('data', $body);
        static::assertArrayHasKey('aggregations', $body);
        static::assertCount(1, $body['data']);
        static::assertSame(1, $body['total']);
        static::assertSame('update', $body['data'][0]['title']);
        static::assertSame($ids->get('blog-1'), $body['data'][0]['id']);
        static::assertArrayHasKey('inheritedProducts', $body['data'][0]);
        static::assertNull($body['data'][0]['inheritedProducts']);

        // detail
        $client->request(
            'GET',
            '/api/custom-entity-blog/' . $ids->get('blog-1'),
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
            \json_encode(['ids' => [$ids->get('blog-1')]], \JSON_THROW_ON_ERROR)
        );
        $response = $client->getResponse();
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), print_r($body, true));

        static::assertIsArray($body);
        static::assertArrayHasKey('data', $body);
        static::assertSame('update', $body['data']['title']);
        static::assertSame($ids->get('blog-1'), $body['data']['id']);
        static::assertArrayHasKey('inheritedProducts', $body['data']);
        static::assertNull($body['data']['inheritedProducts']);

        // search
        $client->jsonRequest(
            'POST',
            '/api/search/custom-entity-blog',
            ['ids' => [$ids->get('blog-1')]],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $response = $client->getResponse();
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), print_r($body, true));

        static::assertIsArray($body);
        static::assertArrayHasKey('total', $body);
        static::assertArrayHasKey('data', $body);
        static::assertArrayHasKey('aggregations', $body);
        static::assertCount(1, $body['data']);
        static::assertSame(1, $body['total']);
        static::assertSame('update', $body['data'][0]['title']);
        static::assertSame($ids->get('blog-1'), $body['data'][0]['id']);
        static::assertArrayHasKey('inheritedProducts', $body['data'][0]);
        static::assertNull($body['data'][0]['inheritedProducts']);

        // search-ids
        $client->jsonRequest(
            'POST',
            '/api/search-ids/custom-entity-blog',
            ['ids' => [$ids->get('blog-1')]],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $response = $client->getResponse();
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), print_r($body, true));

        static::assertIsArray($body);
        static::assertArrayHasKey('total', $body);
        static::assertArrayHasKey('data', $body);
        static::assertCount(1, $body['data']);
        static::assertSame(1, $body['total']);
        static::assertSame($ids->get('blog-1'), $body['data'][0]);

        $client->jsonRequest(
            'DELETE',
            '/api/custom-entity-blog/' . $ids->get('blog-1'),
            ['ids' => [$ids->get('blog-1')]],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $response = $client->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), print_r($response->getContent(), true));
    }

    private function testStoreApiAware(IdsCollection $ids, ContainerInterface $container): void
    {
        $blogRepository = $container->get('custom_entity_blog.repository');
        static::assertInstanceOf(EntityRepository::class, $blogRepository);
        $blogRepository->create([self::blog('blog-3', $ids)], Context::createDefaultContext());

        $criteria = [
            'ids' => [$ids->get('blog-3')],
            'includes' => [
                'custom_entity_blog' => ['id', 'title', 'rating', 'content', 'email', 'comments', 'linkProductCascade', 'topSellerCascade', 'translated'],
                'ce_blog_comment' => ['title', 'content', 'email'],
                'product' => ['name', 'productNumber', 'price'],
                'dal_entity_search_result' => ['elements'],
            ],
            'associations' => [
                'topSellerCascade' => [],
                'linkProductCascade' => [],
                'comments' => [],
            ],
        ];

        $browser = $this->getSalesChannelBrowser();
        $browser->request('POST', '/store-api/script/blog', $criteria);

        $response = \json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $salesChannelId = $browser->getServerParameter('test-sales-channel-id');
        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($salesChannelId)]);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), print_r($response, true));

        $traces = $this->getScriptTraces($browser->getContainer());
        static::assertArrayHasKey('store-api-blog::response', $traces);
        static::assertCount(1, $traces['store-api-blog::response']);
        static::assertSame('some debug information', $traces['store-api-blog::response'][0]['output'][0]);

        $expected = [
            'apiAlias' => 'store_api_blog_response',
            'blogs' => [
                'apiAlias' => 'dal_entity_search_result',
                'elements' => [
                    [
                        'id' => $ids->get('blog-3'),
                        'rating' => 2.2,
                        'title' => 'blog-3',
                        'content' => 'Test &lt;123&gt;',
                        'translated' => [
                            'title' => 'blog-3',
                            'content' => 'Test &lt;123&gt;',
                        ],
                        'topSellerCascade' => [
                            'productNumber' => 'blog-3-top-seller-cascade',
                            'name' => 'blog-3-top-seller-cascade',
                            'apiAlias' => 'product',
                        ],
                        'comments' => [
                            ['title' => 'test', 'content' => 'test', 'apiAlias' => 'ce_blog_comment'],
                            ['title' => 'test', 'content' => 'test', 'apiAlias' => 'ce_blog_comment'],
                        ],
                        'apiAlias' => 'custom_entity_blog',
                    ],
                ],
            ],
        ];
        static::assertEquals($expected, $response);

        static::assertArrayNotHasKey('linkProductCascade', $response['blogs']['elements'][0]);
        static::assertArrayNotHasKey('price', $response['blogs']['elements'][0]['topSellerCascade']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function blog(string $key, IdsCollection $ids): array
    {
        return [
            'id' => $ids->get($key),
            'position' => 1,
            'rating' => 2.2,
            'title' => $key,
            'content' => 'Test &lt;123&gt;',
            'display' => true,
            'payload' => ['foo' => 'Bar'],
            'email' => 'test@test.com',
            'myDate' => (new \DateTime())->format(Defaults::STORAGE_DATE_FORMAT),
            'price' => [
                ['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 10, 'linked' => false],
            ],
            'comments' => [
                ['title' => 'test', 'content' => 'test', 'email' => 'test@test.com'],
                ['title' => 'test', 'content' => 'test', 'email' => 'test@test.com'],
            ],
            'linksSetNull' => [
                ['id' => $ids->get($key . '-c-set-null-1'), 'name' => 'test', 'type' => self::CATEGORY_TYPE],
                ['id' => $ids->get($key . '-c-set-null-2'), 'name' => 'test', 'type' => self::CATEGORY_TYPE],
            ],
            'topSellerCascade' => (new ProductBuilder($ids, $key . '-top-seller-cascade'))->price(100)->build(),
            'topSellerSetNull' => (new ProductBuilder($ids, $key . '-top-seller-set-null'))->price(100)->build(),
            'linkProductCascade' => (new ProductBuilder($ids, $key . '-link-product-cascade'))->price(100)->build(),
            'linkProductSetNull' => (new ProductBuilder($ids, $key . '-link-product-set-null'))->price(100)->build(),
            'products' => [
                (new ProductBuilder($ids, $key . '.products-1'))->price(100)->build(),
                (new ProductBuilder($ids, $key . '.products-2'))->price(100)->build(),
            ],
        ];
    }

    private function initBlogEntity(): ContainerInterface
    {
        $this->loadAppsFromDir(__DIR__ . '/_fixtures/custom-entity-test');

        $container = KernelLifecycleManager::bootKernel()->getContainer();

        // FYI: if this assertion fails, most likely because the app loading fails and the xml file is broken
        // the app system catch this error, and you didn't see any notice
        static::assertTrue($container->has('custom_entity_blog.repository'));

        return $container;
    }

    private function getSchema(): Schema
    {
        return static::getContainer()
            ->get(Connection::class)
            ->createSchemaManager()
            ->introspectSchema();
    }

    private static function cleanUp(ContainerInterface $container): void
    {
        $container->get(Connection::class)->executeStatement('DELETE FROM category WHERE `type` = :type', ['type' => self::CATEGORY_TYPE]);

        try {
            $container->get(Connection::class)->executeStatement('DELETE FROM custom_entity_blog');
        } catch (TableNotFoundException) {
        }

        $container->get(Connection::class)->executeStatement('DELETE FROM product');
        $container->get(Connection::class)->executeStatement('DELETE FROM custom_entity');
        $container->get(Connection::class)->executeStatement('DELETE FROM product');

        $container->get(Connection::class)->executeStatement(
            'DELETE FROM app WHERE name IN (:name)',
            ['name' => ['custom-entity-test', 'store-api-custom-entity-test']],
            ['name' => ArrayParameterType::STRING]
        );

        $container->get(CustomEntitySchemaUpdater::class)->update();
    }

    private function cleanupAppData(ContainerInterface $container): void
    {
        $appLifecycle = $container->get(AppLifecycle::class);
        /** @var EntityRepository<AppCollection> $appRepository */
        $appRepository = $container->get('app.repository');
        $context = Context::createDefaultContext();

        foreach ($appRepository->search(new Criteria(), $context)->getEntities() as $installedApp) {
            $appLifecycle->uninstall($installedApp->getName(), ['id' => $installedApp->getId()], $context);
        }

        $connection = $container->get(Connection::class);

        $count = $connection->fetchOne('SELECT COUNT(*) FROM custom_entity');
        static::assertSame('0', $count, 'Custom entity table should be empty after app uninstall');

        static::assertFalse(
            TableHelper::tableExists($connection, 'custom_entity_blog'),
            'Custom entity table should not exist after app uninstall'
        );

        $connection->executeStatement('DELETE FROM category WHERE `type` = :type', ['type' => self::CATEGORY_TYPE]);
        $connection->executeStatement('DELETE FROM product');
    }

    private function testDefinition(ContainerInterface $container): void
    {
        $expected = [
            'category' => [
                (new FkField('custom_entity_blog_links_set_null_id', 'customEntityBlogLinksSetNullId', 'custom_entity_blog', 'id'))->addFlags(new Extension()),
                (new ManyToOneAssociationField('customEntityBlogLinksSetNull', 'custom_entity_blog_links_set_null_id', 'custom_entity_blog', 'id'))->addFlags(new Extension()),

                (new FkField('custom_entity_blog_links_restrict_id', 'customEntityBlogLinksRestrictId', 'custom_entity_blog', 'id'))->addFlags(new Extension()),
                (new ManyToOneAssociationField('customEntityBlogLinksRestrict', 'custom_entity_blog_links_restrict_id', 'custom_entity_blog', 'id'))->addFlags(new Extension()),
            ],
            'custom_entity_blog' => [
                (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
                new DAL\FloatField('rating', 'rating'),
                new DAL\TranslatedField('title'),
                new DAL\TranslatedField('content'),
                new DAL\TranslatedField('display'),
                new DAL\JsonField('payload', 'payload'),
                new DAL\EmailField('email', 'email'),

                (new DAL\TranslationsAssociationField('custom_entity_blog_translation', 'custom_entity_blog_id', 'translations', 'id'))->addFlags(new Required()),

                (new ManyToManyAssociationField('products', 'product', 'custom_entity_blog_products', 'custom_entity_blog_id', 'product_id', 'id', 'id'))->addFlags(new DAL\Flag\CascadeDelete()),

                new DAL\OneToOneAssociationField('linkProductRestrict', 'link_product_restrict_id', 'id', 'product'),
                (new DAL\ReferenceVersionField('product', 'link_product_restrict_version_id'))->addFlags(new Required()),
                new FkField('link_product_restrict_id', 'linkProductRestrictId', 'product', 'id'),

                new DAL\OneToOneAssociationField('linkProductCascade', 'link_product_cascade_id', 'id', 'product'),
                (new DAL\ReferenceVersionField('product', 'link_product_cascade_version_id'))->addFlags(new Required()),
                new FkField('link_product_cascade_id', 'linkProductCascadeId', 'product', 'id'),

                new DAL\OneToOneAssociationField('linkProductSetNull', 'link_product_set_null_id', 'id', 'product'),
                (new DAL\ReferenceVersionField('product', 'link_product_set_null_version_id'))->addFlags(new Required()),
                new FkField('link_product_set_null_id', 'linkProductSetNullId', 'product', 'id'),

                new ManyToOneAssociationField('topSellerRestrict', 'top_seller_restrict_id', 'product', 'id'),
                (new DAL\ReferenceVersionField('product', 'top_seller_restrict_version_id'))->addFlags(new Required()),
                new FkField('top_seller_restrict_id', 'topSellerRestrictId', 'product', 'id'),

                new ManyToOneAssociationField('topSellerCascade', 'top_seller_cascade_id', 'product', 'id'),
                (new DAL\ReferenceVersionField('product', 'top_seller_cascade_version_id'))->addFlags(new Required()),
                (new FkField('top_seller_cascade_id', 'topSellerCascadeId', 'product', 'id'))->addFlags(new Required()),

                new ManyToOneAssociationField('topSellerSetNull', 'top_seller_set_null_id', 'product', 'id'),
                (new DAL\ReferenceVersionField('product', 'top_seller_set_null_version_id'))->addFlags(new Required()),
                new FkField('top_seller_set_null_id', 'topSellerSetNullId', 'product', 'id'),

                (new OneToManyAssociationField('linksRestrict', 'category', 'custom_entity_blog_links_restrict_id', 'id'))->addFlags(new DAL\Flag\RestrictDelete()),

                (new OneToManyAssociationField('linksSetNull', 'category', 'custom_entity_blog_links_set_null_id', 'id'))->addFlags(new DAL\Flag\SetNullOnDelete()),

                (new OneToManyAssociationField('comments', 'ce_blog_comment', 'custom_entity_blog_comments_id', 'id'))->addFlags(new DAL\Flag\CascadeDelete()),

                (new ManyToManyAssociationField('inheritedProducts', 'product', 'custom_entity_blog_inherited_products', 'custom_entity_blog_id', 'product_id', 'id', 'id'))->addFlags(new DAL\Flag\CascadeDelete(), new DAL\Flag\ReverseInherited('customEntityBlogInheritedProducts')),

                new FkField('inherited_top_seller_id', 'inheritedTopSellerId', 'product', 'id'),
                (new ManyToOneAssociationField('inheritedTopSeller', 'inherited_top_seller_id', 'product', 'id'))->addFlags(new DAL\Flag\ReverseInherited('customEntityBlogInheritedTopSeller')),
            ],
            'custom_entity_blog_translation' => [
                (new FkField('custom_entity_blog_id', 'customEntityBlogId', 'custom_entity_blog'))->addFlags(new Required(), new PrimaryKey()),
                (new FkField('language_id', 'languageId', 'language'))->addFlags(new Required(), new PrimaryKey()),
                (new DAL\StringField('title', 'title'))->addFlags(new Required()),
                (new DAL\LongTextField('content', 'content'))->addFlags(new DAL\Flag\AllowHtml()),
                new DAL\BoolField('display', 'display'),
            ],
            'product' => [
                (new ManyToManyAssociationField('customEntityBlogProducts', 'custom_entity_blog', 'custom_entity_blog_products', 'product_id', 'custom_entity_blog_id', 'id', 'id'))->addFlags(new DAL\Flag\CascadeDelete(), new Extension()),
                (new DAL\OneToOneAssociationField('customEntityBlogLinkProductRestrict', 'id', 'link_product_restrict_id', 'custom_entity_blog'))->addFlags(new DAL\Flag\RestrictDelete(), new Extension()),
                (new DAL\OneToOneAssociationField('customEntityBlogLinkProductCascade', 'id', 'link_product_cascade_id', 'custom_entity_blog'))->addFlags(new DAL\Flag\CascadeDelete(), new Extension()),
                (new DAL\OneToOneAssociationField('customEntityBlogLinkProductSetNull', 'id', 'link_product_set_null_id', 'custom_entity_blog'))->addFlags(new DAL\Flag\SetNullOnDelete(), new Extension()),
                (new OneToManyAssociationField('customEntityBlogTopSellerCascade', 'custom_entity_blog', 'top_seller_cascade_id'))->addFlags(new DAL\Flag\CascadeDelete(), new Extension()),
                (new OneToManyAssociationField('customEntityBlogTopSellerRestrict', 'custom_entity_blog', 'top_seller_restrict_id'))->addFlags(new DAL\Flag\RestrictDelete(), new Extension()),
                (new OneToManyAssociationField('customEntityBlogTopSellerSetNull', 'custom_entity_blog', 'top_seller_set_null_id'))->addFlags(new DAL\Flag\SetNullOnDelete(), new Extension()),
                (new ManyToManyAssociationField('customEntityBlogInheritedProducts', 'custom_entity_blog', 'custom_entity_blog_inherited_products', 'product_id', 'custom_entity_blog_id', 'id', 'id'))->addFlags(new DAL\Flag\CascadeDelete(), new Extension(), new DAL\Flag\Inherited()),
                (new OneToManyAssociationField('customEntityBlogInheritedTopSeller', 'custom_entity_blog', 'inherited_top_seller_id'))->addFlags(new DAL\Flag\SetNullOnDelete(), new DAL\Flag\Inherited(), new Extension()),
            ],
        ];

        foreach ($expected as $entity => $properties) {
            $definition = $container
                ->get(DefinitionInstanceRegistry::class)
                ->getByEntityName($entity);

            foreach ($properties as $field) {
                $field->compile($container->get(DefinitionInstanceRegistry::class));

                $name = $field->getPropertyName();
                $message = \sprintf('Assertion for field "%s" in entity "%s" failed', $name, $entity);

                static::assertTrue($definition->getFields()->has($name), $message . ' - field not found');

                $actual = $definition->getFields()->get($name);
                static::assertInstanceOf($field::class, $actual, $message . ' - wrong class');

                foreach ($field->getFlags() as $flag) {
                    static::assertTrue($actual->is($flag::class), $message . ' - actual is not : ' . $flag::class);
                }

                foreach ($actual->getFlags() as $flag) {
                    static::assertTrue($field->is($flag::class), $message . ' - flag not expected: ' . $flag::class);
                }

                if ($field instanceof StorageAware) {
                    static::assertInstanceOf(StorageAware::class, $actual, $message);
                    static::assertSame($field->getStorageName(), $actual->getStorageName(), $message);
                }

                if ($field instanceof OneToManyAssociationField) {
                    static::assertInstanceOf(OneToManyAssociationField::class, $actual, $message);
                    static::assertSame($field->getReferenceField(), $actual->getReferenceField(), $message);
                    static::assertSame($field->getLocalField(), $actual->getLocalField(), $message);
                    static::assertSame($field->getAutoload(), $actual->getAutoload(), $message);
                    static::assertSame($field->getReferenceEntity(), $actual->getReferenceEntity(), $message);
                }

                if ($field instanceof ManyToManyAssociationField) {
                    static::assertInstanceOf(ManyToManyAssociationField::class, $actual, $message);
                    static::assertSame($field->getReferenceField(), $actual->getReferenceField(), $message);
                    static::assertSame($field->getLocalField(), $actual->getLocalField(), $message);
                    static::assertSame($field->getAutoload(), $actual->getAutoload(), $message);
                    static::assertSame($field->getMappingLocalColumn(), $actual->getMappingLocalColumn(), $message);
                    static::assertSame($field->getMappingReferenceColumn(), $actual->getMappingReferenceColumn(), $message);
                    static::assertSame($field->getReferenceEntity(), $actual->getReferenceEntity(), $message);
                }

                if ($field instanceof ManyToOneAssociationField) {
                    static::assertInstanceOf(ManyToOneAssociationField::class, $actual, $message);
                    static::assertSame($field->getReferenceField(), $actual->getReferenceField(), $message);
                    static::assertSame($field->getStorageName(), $actual->getStorageName(), $message);
                    static::assertSame($field->getAutoload(), $actual->getAutoload(), $message);
                    static::assertSame($field->getReferenceEntity(), $actual->getReferenceEntity(), $message);
                }
            }
        }
    }

    private function testAutoPermissions(): void
    {
        $criteria = new Criteria();
        $criteria->addAssociation('aclRole');
        $criteria->addFilter(new EqualsFilter('name', 'custom-entity-test'));

        $app = static::getContainer()->get('app.repository')
            ->search($criteria, Context::createDefaultContext())->getEntities()
            ->first();

        static::assertInstanceOf(AppEntity::class, $app);

        $expected = [
            'tax:read',
            'product:read',
            'custom_entity_blog:read',
            'custom_entity_blog:create',
            'custom_entity_blog:update',
            'custom_entity_blog:delete',
            'ce_blog_comment:read',
            'ce_blog_comment:create',
            'ce_blog_comment:update',
            'ce_blog_comment:delete',
        ];

        static::assertInstanceOf(AclRoleEntity::class, $app->getAclRole());
        static::assertSame($expected, $app->getAclRole()->getPrivileges());
    }

    private function testAllowDisable(bool $expected): void
    {
        $allowed = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT allow_disable FROM app WHERE name = :name', ['name' => 'custom-entity-test']);

        static::assertSame($expected, (bool) $allowed);
    }
}
