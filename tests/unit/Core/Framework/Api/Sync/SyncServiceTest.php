<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Sync;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Api\Acl\AclCriteriaValidator;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Sync\SyncBehavior;
use Shopware\Core\Framework\Api\Sync\SyncFkResolver;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Api\Sync\SyncResult;
use Shopware\Core\Framework\Api\Sync\SyncService;
use Shopware\Core\Framework\Api\Sync\Telemetry\SyncMetricsInstrumentor;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntitySearcher;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\ApiCriteriaValidator;
use Shopware\Core\Framework\DataAbstractionLayer\Search\CompressedCriteriaDecoder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\CriteriaArrayConverter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearcherInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\AggregationParser;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriterInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteResult;
use Shopware\Core\Framework\Event\NestedEventDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\DryRunScope;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SyncService::class)]
class SyncServiceTest extends TestCase
{
    public function testSyncSingleOperation(): void
    {
        $writeResult = new WriteResult(
            [
                'product' => [new EntityWriteResult('deleted-id', [], 'product', EntityWriteResult::OPERATION_DELETE)],
            ],
            [],
            [
                'product' => [new EntityWriteResult('created-id', [], 'product', EntityWriteResult::OPERATION_INSERT)],
            ]
        );

        $writer = $this->createMock(EntityWriterInterface::class);
        $writer
            ->expects($this->once())
            ->method('sync')
            ->willReturn($writeResult);

        $service = new SyncService(
            $writer,
            static::createStub(EventDispatcherInterface::class),
            new StaticDefinitionInstanceRegistry(
                [ProductDefinition::class],
                static::createStub(ValidatorInterface::class),
                static::createStub(EntityWriteGatewayInterface::class),
            ),
            static::createStub(EntitySearcherInterface::class),
            static::createStub(RequestCriteriaBuilder::class),
            static::createStub(AclCriteriaValidator::class),
            static::createStub(SyncFkResolver::class),
            $this->createSyncMetricsStub(),
        );

        $upsert = new SyncOperation('foo', 'product', SyncOperation::ACTION_UPSERT, [
            ['id' => '1', 'name' => 'foo'],
            ['id' => '2', 'name' => 'bar'],
        ]);

        $delete = new SyncOperation('delete-foo', 'product', SyncOperation::ACTION_DELETE, [
            ['id' => '1'],
            ['id' => '2'],
        ]);

        $behavior = new SyncBehavior('disable-indexing', ['product.indexer']);
        $result = $service->sync([$upsert, $delete], Context::createDefaultContext(), $behavior);

        static::assertSame([
            'product' => [
                'deleted-id',
            ],
        ], $result->getDeleted());

        static::assertSame([
            'product' => [
                'created-id',
            ],
        ], $result->getData());

        static::assertSame([], $result->getNotFound());
    }

    #[DataProvider('dryRunProvider')]
    public function testADryRunHandsTheWrittenEventOverButDoesNotDispatchIt(bool $dryRun): void
    {
        $writer = static::createStub(EntityWriterInterface::class);
        $writer->method('sync')->willReturn(new WriteResult(
            [],
            [],
            ['product' => [new EntityWriteResult('created-id', [], 'product', EntityWriteResult::OPERATION_INSERT)]],
        ));

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($dryRun ? $this->never() : $this->once())->method('dispatch');

        $service = new SyncService(
            $writer,
            $dispatcher,
            new StaticDefinitionInstanceRegistry(
                [ProductDefinition::class],
                static::createStub(ValidatorInterface::class),
                static::createStub(EntityWriteGatewayInterface::class),
            ),
            static::createStub(EntitySearcherInterface::class),
            static::createStub(RequestCriteriaBuilder::class),
            static::createStub(AclCriteriaValidator::class),
            static::createStub(SyncFkResolver::class),
            $this->createSyncMetricsStub(),
        );

        $context = Context::createDefaultContext();
        if ($dryRun) {
            $context->addState(Context::DRY_RUN);
        }

        $handedOver = null;
        $result = $service->sync(
            [new SyncOperation('foo', 'product', SyncOperation::ACTION_UPSERT, [['id' => '1', 'name' => 'foo']])],
            $context,
            new SyncBehavior(writtenCallback: static function (EntityWrittenContainerEvent $event) use (&$handedOver): void {
                $handedOver = $event;
            }),
        );

        static::assertSame(['product' => ['created-id']], $result->getData());
        static::assertInstanceOf(EntityWrittenContainerEvent::class, $handedOver);
        static::assertSame(EntityWriteResult::OPERATION_INSERT, $handedOver->getEventByEntityName('product')?->getWriteResults()[0]->getOperation());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function dryRunProvider(): iterable
    {
        yield 'a write dispatches the event' => [false];
        yield 'a dry run does not' => [true];
    }

    public function testCriteriaGetsNoLimit(): void
    {
        $ids = new IdsCollection();
        $operations = [
            new SyncOperation(
                key: 'foo',
                entity: 'product_category',
                action: SyncOperation::ACTION_DELETE,
                payload: [],
                criteria: [['type' => 'equals', 'field' => 'productId', 'value' => $ids->get('foo')]]
            ),
        ];

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('product_category.productId', $ids->get('foo')));

        $registry = new StaticDefinitionInstanceRegistry(
            [ProductCategoryDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $searcher = $this->createMock(EntitySearcher::class);
        $searcher
            ->expects($this->once())
            ->method('search')
            ->with($registry->get(ProductCategoryDefinition::class), $criteria);

        $service = new SyncService(
            static::createStub(EntityWriter::class),
            new EventDispatcher(),
            $registry,
            $searcher,
            new RequestCriteriaBuilder(
                new AggregationParser(),
                static::createStub(ApiCriteriaValidator::class),
                new CriteriaArrayConverter(new AggregationParser()),
                new CompressedCriteriaDecoder(),
                100
            ),
            static::createStub(AclCriteriaValidator::class),
            static::createStub(SyncFkResolver::class),
            $this->createSyncMetricsStub(),
        );

        $service->sync($operations, Context::createCLIContext(), new SyncBehavior());
    }

    public function testCriteriaDeleteDoesNotSearchWithoutReadPrivileges(): void
    {
        $filter = [['type' => 'equals', 'field' => 'productNumber', 'value' => 'product-number']];
        $criteria = (new Criteria())->addFilter(new EqualsFilter('productNumber', 'product-number'));

        $criteriaBuilder = $this->createMock(RequestCriteriaBuilder::class);
        $criteriaBuilder->expects($this->once())
            ->method('fromArray')
            ->with(['filter' => $filter])
            ->willReturn($criteria);

        $criteriaValidator = $this->createMock(AclCriteriaValidator::class);
        $criteriaValidator->expects($this->once())
            ->method('validate')
            ->willReturn(['product:read']);

        $searcher = $this->createMock(EntitySearcherInterface::class);
        $searcher->expects($this->never())->method('search');

        $service = new SyncService(
            static::createStub(EntityWriterInterface::class),
            static::createStub(EventDispatcherInterface::class),
            new StaticDefinitionInstanceRegistry(
                [ProductDefinition::class],
                static::createStub(ValidatorInterface::class),
                static::createStub(EntityWriteGatewayInterface::class),
            ),
            $searcher,
            $criteriaBuilder,
            $criteriaValidator,
            static::createStub(SyncFkResolver::class),
            $this->createSyncMetricsStub(),
        );

        $this->expectExceptionObject(ApiException::missingPrivileges(['product:read']));

        $service->sync([
            new SyncOperation('delete-products', 'product', SyncOperation::ACTION_DELETE, [], $filter),
        ], Context::createDefaultContext(), new SyncBehavior());
    }

    public function testWrittenEventsAreDispatchedInSystemScopeWithOriginalSource(): void
    {
        $writer = $this->createMock(EntityWriterInterface::class);
        $writer
            ->expects($this->once())
            ->method('sync')
            ->willReturn(new WriteResult([], [], [
                'product' => [new EntityWriteResult('created-id', [], 'product', EntityWriteResult::OPERATION_INSERT)],
            ]));

        $dispatcher = new EventDispatcher();
        $eventDispatcher = new NestedEventDispatcher($dispatcher);

        $source = new AdminApiSource('user-id');
        $context = Context::createDefaultContext($source);

        $containerListenerWasCalled = false;
        $dispatcher->addListener(EntityWrittenContainerEvent::class, static function (EntityWrittenContainerEvent $event) use (&$containerListenerWasCalled, $source): void {
            $containerListenerWasCalled = true;
            $eventSource = $event->getContext()->getSource();

            static::assertSame(Context::SYSTEM_SCOPE, $event->getContext()->getScope());
            static::assertTrue($event->getContext()->hasState(Context::SYSTEM_SCOPE_DAL_WRITE_EVENT));
            static::assertInstanceOf(AdminApiSource::class, $eventSource);
            static::assertSame($source->getUserId(), $eventSource->getUserId());
        });

        $nestedListenerWasCalled = false;
        $dispatcher->addListener('product.written', static function (EntityWrittenEvent $event) use (&$nestedListenerWasCalled, $source): void {
            $nestedListenerWasCalled = true;
            $eventSource = $event->getContext()->getSource();

            static::assertSame(Context::SYSTEM_SCOPE, $event->getContext()->getScope());
            static::assertTrue($event->getContext()->hasState(Context::SYSTEM_SCOPE_DAL_WRITE_EVENT));
            static::assertInstanceOf(AdminApiSource::class, $eventSource);
            static::assertSame($source->getUserId(), $eventSource->getUserId());
        });

        $service = new SyncService(
            $writer,
            $eventDispatcher,
            new StaticDefinitionInstanceRegistry(
                [ProductDefinition::class],
                static::createStub(ValidatorInterface::class),
                static::createStub(EntityWriteGatewayInterface::class),
            ),
            static::createStub(EntitySearcherInterface::class),
            static::createStub(RequestCriteriaBuilder::class),
            static::createStub(AclCriteriaValidator::class),
            static::createStub(SyncFkResolver::class),
            $this->createSyncMetricsStub(),
        );

        $service->sync(
            [new SyncOperation('delete-product', 'product', SyncOperation::ACTION_DELETE, [['id' => 'created-id']])],
            $context,
            new SyncBehavior()
        );

        static::assertTrue($containerListenerWasCalled);
        static::assertTrue($nestedListenerWasCalled);
        static::assertSame(Context::USER_SCOPE, $context->getScope());
        static::assertFalse($context->hasState(Context::SYSTEM_SCOPE_DAL_WRITE_EVENT));
    }

    public function testDryRunDispatchesNoWrittenEvents(): void
    {
        $contextWithState = Context::createDefaultContext();
        $contextWithState->addState(Context::DRY_RUN);

        // a fresh context inside the scope carries no state, like the one a pre-write subscriber creates
        foreach ([$contextWithState, Context::createDefaultContext()] as $context) {
            $writer = static::createStub(EntityWriterInterface::class);
            $writer->method('sync')->willReturn(new WriteResult([], [], [
                'product' => [new EntityWriteResult('created-id', [], 'product', EntityWriteResult::OPERATION_INSERT)],
            ]));

            $dispatcher = new EventDispatcher();
            $called = false;
            $dispatcher->addListener(EntityWrittenContainerEvent::class, static function () use (&$called): void {
                $called = true;
            });

            $service = new SyncService(
                $writer,
                new NestedEventDispatcher($dispatcher),
                new StaticDefinitionInstanceRegistry(
                    [ProductDefinition::class],
                    static::createStub(ValidatorInterface::class),
                    static::createStub(EntityWriteGatewayInterface::class),
                ),
                static::createStub(EntitySearcherInterface::class),
                static::createStub(RequestCriteriaBuilder::class),
                static::createStub(AclCriteriaValidator::class),
                static::createStub(SyncFkResolver::class),
                $this->createSyncMetricsStub(),
            );

            $operations = [new SyncOperation('write-product', 'product', SyncOperation::ACTION_UPSERT, [['id' => 'created-id']])];
            $result = $context->hasState(Context::DRY_RUN)
                ? $service->sync($operations, $context, new SyncBehavior())
                : DryRunScope::run(Context::createDefaultContext(), static fn (): SyncResult => $service->sync($operations, $context, new SyncBehavior()));

            static::assertFalse($called, 'A dry-run is rolled back, so no written event is dispatched');
            static::assertSame(['product' => ['created-id']], $result->getData());
        }
    }

    public function testWildcardDeleteForMappingEntities(): void
    {
        $writer = $this->createMock(EntityWriterInterface::class);
        $writer
            ->expects($this->once())
            ->method('sync')
            ->willReturnCallback(static function ($operations): WriteResult {
                static::assertCount(1, $operations);
                static::assertInstanceOf(SyncOperation::class, $operations[0]);

                $operation = $operations[0];

                static::assertCount(4, $operation->getPayload());

                $map = \array_map(static function (array $payload): string {
                    return $payload['productId'] . '-' . $payload['categoryId'];
                }, $operation->getPayload());

                static::assertContains('product-1-category-1', $map);
                static::assertContains('product-1-category-2', $map);
                static::assertContains('product-2-category-1', $map);
                static::assertContains('product-2-category-2', $map);

                return new WriteResult([]);
            });

        $searcher = $this->createMock(EntitySearcherInterface::class);

        $criteriaBuilder = $this->createMock(RequestCriteriaBuilder::class);

        $filter = [
            ['type' => 'equalsAny', 'field' => 'productId', 'value' => ['product-1', 'product-2']],
        ];

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('productId', ['product-1', 'product-2']));

        $criteriaBuilder->expects($this->once())
            ->method('fromArray')
            ->with(['filter' => $filter])
            ->willReturn($criteria);

        $data = [
            'product-1-category-1' => ['primaryKey' => ['productId' => 'product-1', 'categoryId' => 'category-1'], 'data' => []],
            'product-1-category-2' => ['primaryKey' => ['productId' => 'product-1', 'categoryId' => 'category-2'], 'data' => []],
            'product-2-category-1' => ['primaryKey' => ['productId' => 'product-2', 'categoryId' => 'category-1'], 'data' => []],
            'product-2-category-2' => ['primaryKey' => ['productId' => 'product-2', 'categoryId' => 'category-2'], 'data' => []],
        ];

        $ids = new IdSearchResult(4, $data, new Criteria(), Context::createDefaultContext());

        $searcher->expects($this->once())
            ->method('search')
            ->willReturn($ids);

        $service = new SyncService(
            $writer,
            static::createStub(EventDispatcherInterface::class),
            new StaticDefinitionInstanceRegistry(
                [ProductCategoryDefinition::class],
                static::createStub(ValidatorInterface::class),
                static::createStub(EntityWriteGatewayInterface::class),
            ),
            $searcher,
            $criteriaBuilder,
            static::createStub(AclCriteriaValidator::class),
            static::createStub(SyncFkResolver::class),
            $this->createSyncMetricsStub(),
        );

        $delete = new SyncOperation(
            'delete-mapping',
            'product_category',
            SyncOperation::ACTION_DELETE,
            [],
            $filter
        );

        $behavior = new SyncBehavior('disable-indexing', ['product.indexer']);

        $service->sync([$delete], Context::createDefaultContext(), $behavior);
    }

    private function createSyncMetricsStub(): SyncMetricsInstrumentor
    {
        $syncMetrics = static::createStub(SyncMetricsInstrumentor::class);
        $syncMetrics
            ->method('measure')
            ->willReturnCallback(static fn (array $operations, SyncBehavior $behavior, \Closure $callback): SyncResult => $callback());

        return $syncMetrics;
    }
}
