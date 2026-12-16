<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Category\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\DataAbstractionLayer\CategoryBreadcrumbUpdater;
use Shopware\Core\Content\Category\DataAbstractionLayer\CategoryIndexer;
use Shopware\Core\Content\Category\DataAbstractionLayer\CategoryIndexingMessage;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\ChildCountUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\Telemetry\IndexerMetricsInstrumentor;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\TreeUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CategoryIndexer::class)]
class CategoryIndexerTest extends TestCase
{
    private CategoryIndexer $indexer;

    /**
     * @var Connection&Stub
     */
    private Connection $connectionMock;

    protected function setUp(): void
    {
        $this->connectionMock = static::createStub(Connection::class);

        $this->indexer = new CategoryIndexer(
            $this->connectionMock,
            static::createStub(IteratorFactory::class),
            static::createStub(EntityRepository::class),
            static::createStub(ChildCountUpdater::class),
            static::createStub(TreeUpdater::class),
            static::createStub(CategoryBreadcrumbUpdater::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(MessageBusInterface::class),
            static::createStub(ProductIndexer::class),
            static::createStub(EntityIndexerRegistry::class),
        );
    }

    /**
     * @param array<string, mixed> $categoryPayload
     * @param array<string, mixed>|null $translationPayload
     * @param list<string>|null $expectedSkips
     */
    #[DataProvider('selectiveIndexingCases')]
    public function testSelectiveIndexing(
        array $categoryPayload,
        ?array $translationPayload,
        string $categoryOperation,
        ?array $expectedSkips,
    ): void {
        $this->connectionMock->method('fetchFirstColumn')->willReturn([]);

        $containerEvent = $this->createCategoryWrittenEvent($categoryPayload, $categoryOperation, $translationPayload);
        $message = $this->indexer->update($containerEvent);

        if ($expectedSkips === null) {
            static::assertNull($message);

            return;
        }

        static::assertNotNull($message);
        static::assertEqualsCanonicalizing(array_values($expectedSkips), array_values($message->getSkip()));
    }

    /**
     * @return \Generator<string, array{categoryPayload: array<string, mixed>, translationPayload: array<string, mixed>|null, categoryOperation: string, expectedSkips: list<string>|null}>
     */
    public static function selectiveIndexingCases(): \Generator
    {
        yield 'translation: metaDescription only - all updaters skipped' => [
            'categoryPayload' => ['updatedAt' => new \DateTimeImmutable()],
            'translationPayload' => ['metaDescription' => 'new desc'],
            'categoryOperation' => EntityWriteResult::OPERATION_UPDATE,
            'expectedSkips' => null,
        ];

        yield 'translation: name change - breadcrumb only' => [
            'categoryPayload' => ['updatedAt' => new \DateTimeImmutable()],
            'translationPayload' => ['name' => 'New Name'],
            'categoryOperation' => EntityWriteResult::OPERATION_UPDATE,
            'expectedSkips' => [CategoryIndexer::CHILD_COUNT_UPDATER, CategoryIndexer::TREE_UPDATER],
        ];

        yield 'category: parentId change - tree and breadcrumb updaters' => [
            'categoryPayload' => ['parentId' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4'],
            'translationPayload' => null,
            'categoryOperation' => EntityWriteResult::OPERATION_UPDATE,
            'expectedSkips' => [],
        ];

        yield 'category: active state change - at least update seo url' => [
            'categoryPayload' => ['active' => true],
            'translationPayload' => null,
            'categoryOperation' => EntityWriteResult::OPERATION_UPDATE,
            'expectedSkips' => [CategoryIndexer::BREADCRUMB_UPDATER, CategoryIndexer::CHILD_COUNT_UPDATER, CategoryIndexer::TREE_UPDATER],
        ];

        yield 'INSERT - all updaters' => [
            'categoryPayload' => ['parentId' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4'],
            'translationPayload' => null,
            'categoryOperation' => EntityWriteResult::OPERATION_INSERT,
            'expectedSkips' => [],
        ];

        yield 'DELETE - all updaters' => [
            'categoryPayload' => ['id' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4'],
            'translationPayload' => null,
            'categoryOperation' => EntityWriteResult::OPERATION_DELETE,
            'expectedSkips' => [],
        ];
    }

    public function testParentIsNotHandedToTheRecursiveTreeUpdater(): void
    {
        $treeUpdateIds = [];
        $treeUpdater = static::createStub(TreeUpdater::class);
        $treeUpdater->method('batchUpdate')->willReturnCallback(
            function (array $ids) use (&$treeUpdateIds): void {
                $treeUpdateIds = array_merge($treeUpdateIds, $ids);
            }
        );

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure) => $closure($connection));

        $indexer = new CategoryIndexer(
            $connection,
            static::createStub(IteratorFactory::class),
            static::createStub(EntityRepository::class),
            static::createStub(ChildCountUpdater::class),
            $treeUpdater,
            static::createStub(CategoryBreadcrumbUpdater::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(MessageBusInterface::class),
            static::createStub(ProductIndexer::class),
            static::createStub(EntityIndexerRegistry::class),
        );

        $parentId = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';
        $event = $this->createCategoryWrittenEvent(['parentId' => $parentId], EntityWriteResult::OPERATION_INSERT);

        $message = $indexer->update($event);
        static::assertNotNull($message);
        $indexer->handle($message);

        // The parent is required only for child-count recomputation; handing it to
        // the recursive tree updater would walk its entire subtree of siblings.
        static::assertNotContains($parentId, $treeUpdateIds, 'Parent id leaked into the tree updater.');
    }

    public function testOnlySelectedUpdatersRunForQueuedCategoriesAndProductsAfterAMove(): void
    {
        $children = array_map(static fn (): string => Uuid::randomHex(), range(1, 50));
        $this->connectionMock->method('fetchFirstColumn')->willReturn([Uuid::randomHex()], $children);
        $decorator = static::createStub(CategoryIndexer::class);
        $decorator->method('getOptions')->willReturn([...$this->indexer->getOptions(), 'category.plugin']);
        $decorator->method('getName')->willReturn('category.indexer');
        $registry = new EntityIndexerRegistry(
            [$decorator],
            static::createStub(MessageBusInterface::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(IndexerMetricsInstrumentor::class),
        );
        $this->connectionMock->method('transactional')->willReturnCallback(fn (\Closure $closure) => $closure($this->connectionMock));
        $productIndexer = static::createStub(ProductIndexer::class);
        $productIndexer->method('getOptions')->willReturn([ProductIndexer::STOCK_UPDATER, ProductIndexer::STREAM_UPDATER, ProductIndexer::CATEGORY_DENORMALIZER_UPDATER]);
        $messages = [];
        $bus = static::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$messages): Envelope {
            $messages[$message::class] = $message;

            return new Envelope($message);
        });
        $indexer = new CategoryIndexer(
            $this->connectionMock,
            static::createStub(IteratorFactory::class),
            static::createStub(EntityRepository::class),
            static::createStub(ChildCountUpdater::class),
            static::createStub(TreeUpdater::class),
            static::createStub(CategoryBreadcrumbUpdater::class),
            static::createStub(EventDispatcherInterface::class),
            $bus,
            $productIndexer,
            $registry,
        );
        $event = $this->createCategoryWrittenEvent(['parentId' => Uuid::randomHex()], EntityWriteResult::OPERATION_UPDATE);
        $event->getContext()->addExtension(EntityIndexerRegistry::EXTENSION_INDEXER_ONLY, new ArrayEntity([
            'onlies' => [CategoryIndexer::TREE_UPDATER, ProductIndexer::STREAM_UPDATER, ProductIndexer::STOCK_UPDATER],
        ]));
        $indexer->update($event);

        $category = $messages[CategoryIndexingMessage::class] ?? null;
        static::assertInstanceOf(CategoryIndexingMessage::class, $category);
        static::assertEqualsCanonicalizing(
            [CategoryIndexer::BREADCRUMB_UPDATER, CategoryIndexer::CHILD_COUNT_UPDATER, 'category.plugin'],
            array_values($category->getSkip())
        );

        $product = $messages[ProductIndexingMessage::class] ?? null;
        static::assertInstanceOf(ProductIndexingMessage::class, $product);
        static::assertEqualsCanonicalizing(
            [ProductIndexer::STOCK_UPDATER, ProductIndexer::CATEGORY_DENORMALIZER_UPDATER],
            array_values($product->getSkip())
        );
    }

    public function testMovedCategoryQueuesItsProductsWithOnlyTheCategoryRelatedUpdaters(): void
    {
        $productId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([$productId]);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure) => $closure($connection));

        $productIndexer = static::createStub(ProductIndexer::class);
        $productIndexer->method('getOptions')->willReturn([
            ProductIndexer::STOCK_UPDATER,
            ProductIndexer::CATEGORY_DENORMALIZER_UPDATER,
            ProductIndexer::STREAM_UPDATER,
            ProductIndexer::MANY_TO_MANY_ID_FIELD_UPDATER,
            'product.added-later',
        ]);

        $messages = [];
        $messageBus = static::createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$messages): Envelope {
                $messages[] = $message;

                return new Envelope($message);
            }
        );

        $indexer = new CategoryIndexer(
            $connection,
            static::createStub(IteratorFactory::class),
            static::createStub(EntityRepository::class),
            static::createStub(ChildCountUpdater::class),
            static::createStub(TreeUpdater::class),
            static::createStub(CategoryBreadcrumbUpdater::class),
            static::createStub(EventDispatcherInterface::class),
            $messageBus,
            $productIndexer,
            static::createStub(EntityIndexerRegistry::class),
        );

        $indexer->update($this->createCategoryWrittenEvent(
            ['parentId' => Uuid::randomHex()],
            EntityWriteResult::OPERATION_UPDATE
        ));

        $productMessages = array_values(array_filter(
            $messages,
            static fn (object $message): bool => $message instanceof ProductIndexingMessage
        ));

        static::assertCount(1, $productMessages);
        static::assertSame([$productId], $productMessages[0]->getData());
        static::assertSame('product.indexer', $productMessages[0]->getIndexer());
        static::assertEqualsCanonicalizing(
            [ProductIndexer::STOCK_UPDATER, 'product.added-later'],
            array_values($productMessages[0]->getSkip())
        );
    }

    /**
     * @param array<string, mixed> $categoryPayload
     * @param array<string, mixed>|null $translationPayload
     */
    private function createCategoryWrittenEvent(
        array $categoryPayload,
        string $operation,
        ?array $translationPayload = null,
    ): EntityWrittenContainerEvent {
        $uuid = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $categoryPayload['id'] = $uuid;

        $events = new NestedEventCollection();
        $events->add($this->createCategoryEntityWrittenEvent($uuid, $categoryPayload, $operation, $context));

        if ($translationPayload !== null) {
            $events->add($this->createTranslationEntityWrittenEvent($uuid, $translationPayload, $context));
        }

        return new EntityWrittenContainerEvent($context, $events, []);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createCategoryEntityWrittenEvent(
        string $uuid,
        array $payload,
        string $operation,
        Context $context,
    ): EntityWrittenEvent {
        $existence = new EntityExistence(
            CategoryDefinition::ENTITY_NAME,
            ['id' => $uuid],
            $operation !== EntityWriteResult::OPERATION_INSERT,
            false,
            false,
            [],
        );

        $result = new EntityWriteResult(
            $uuid,
            $payload,
            CategoryDefinition::ENTITY_NAME,
            $operation,
            $existence,
        );

        return new EntityWrittenEvent(CategoryDefinition::ENTITY_NAME, [$result], $context);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createTranslationEntityWrittenEvent(
        string $categoryId,
        array $payload,
        Context $context,
    ): EntityWrittenEvent {
        $languageId = Uuid::randomHex();
        $payload['categoryId'] = $categoryId;
        $payload['languageId'] = $languageId;

        $result = new EntityWriteResult(
            ['categoryId' => $categoryId, 'languageId' => $languageId],
            $payload,
            'category_translation',
            EntityWriteResult::OPERATION_UPDATE,
        );

        return new EntityWrittenEvent(CategoryTranslationDefinition::ENTITY_NAME, [$result], $context);
    }
}
