<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationDefinition;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingLanguageLoader;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamMappingIndexingMessage;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductException;
use Shopware\Core\Content\ProductStream\Aggregate\ProductStreamFilter\ProductStreamFilterDefinition;
use Shopware\Core\Content\ProductStream\ProductStreamDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\ManyToManyIdFieldUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityWriterGateway;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ProductStreamUpdater::class)]
class ProductStreamUpdaterTest extends TestCase
{
    public function testUpdaterCanBeDisabled(): void
    {
        $connectionMock = $this->createMock(Connection::class);
        $connectionMock->expects($this->never())->method(static::anything());

        $messageBusMock = $this->createMock(MessageBusInterface::class);
        $messageBusMock->expects($this->never())->method(static::anything());

        $repo = new StaticEntityRepository([]);

        $languageLoader = new ProductIndexingLanguageLoader(new StaticEntityRepository([]));

        $updater = new ProductStreamUpdater(
            $connectionMock,
            new ProductDefinition(),
            $repo,
            $messageBusMock,
            static::createStub(ManyToManyIdFieldUpdater::class),
            $languageLoader,
            false,
        );

        $containerEvent = new EntityWrittenContainerEvent(
            Context::createCLIContext(),
            new NestedEventCollection([
                new EntityWrittenEvent('product_stream', [
                    new EntityWriteResult('product-1', [], 'test', EntityWriteResult::OPERATION_UPDATE),
                ], Context::createCLIContext()),
            ]),
            []
        );

        $updater->updateProducts(['1', '2'], Context::createDefaultContext());
        $updater->update($containerEvent);
    }

    public function testUpdaterWithFilterChange(): void
    {
        $updatedStreamId = Uuid::randomHex();
        $deletedStreamId = Uuid::randomHex();
        $connectionMock = static::createStub(Connection::class);
        $messageBusMock = $this->createMock(MessageBusInterface::class);
        $expectedMessages = [$updatedStreamId, $deletedStreamId];
        $matcher = $this->exactly(\count($expectedMessages));
        $messageBusMock->expects($matcher)->method('dispatch')->willReturnCallback(static function ($message) use ($matcher, $expectedMessages): Envelope {
            static::assertInstanceOf(ProductStreamMappingIndexingMessage::class, $message);
            static::assertSame($expectedMessages[$matcher->numberOfInvocations() - 1], $message->getData());
            static::assertSame('product_stream_mapping.indexer', $message->getIndexer());

            return new Envelope($message);
        });

        $repo = new StaticEntityRepository([]);

        $languageLoader = new ProductIndexingLanguageLoader(new StaticEntityRepository([]));

        $updater = new ProductStreamUpdater(
            $connectionMock,
            new ProductDefinition(),
            $repo,
            $messageBusMock,
            static::createStub(ManyToManyIdFieldUpdater::class),
            $languageLoader,
            true,
        );

        $containerEvent = new EntityWrittenContainerEvent(
            Context::createCLIContext(),
            new NestedEventCollection([
                new EntityWrittenEvent(ProductStreamFilterDefinition::ENTITY_NAME, [
                    new EntityWriteResult('product-stream-filter-1', [
                        'productStreamId' => $updatedStreamId,
                        'operator' => 'and',
                    ], ProductStreamFilterDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE),
                    new EntityWriteResult('product-stream-filter-2', [], ProductStreamFilterDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_DELETE, new EntityExistence(
                        ProductStreamFilterDefinition::ENTITY_NAME,
                        ['id' => Uuid::fromHexToBytes(Uuid::randomHex())],
                        true,
                        false,
                        false,
                        ['product_stream_id' => Uuid::fromHexToBytes($deletedStreamId)]
                    )),
                ], Context::createCLIContext()),
            ]),
            []
        );

        $updater->update($containerEvent);
    }

    public function testUpdaterWithoutFilterChange(): void
    {
        $connectionMock = static::createStub(Connection::class);

        $messageBusMock = $this->createMock(MessageBusInterface::class);
        $messageBusMock->expects($this->never())->method('dispatch');

        $repo = new StaticEntityRepository([]);

        $languageLoader = new ProductIndexingLanguageLoader(new StaticEntityRepository([]));

        $updater = new ProductStreamUpdater(
            $connectionMock,
            new ProductDefinition(),
            $repo,
            $messageBusMock,
            static::createStub(ManyToManyIdFieldUpdater::class),
            $languageLoader,
            true,
        );

        $containerEvent = new EntityWrittenContainerEvent(
            Context::createCLIContext(),
            new NestedEventCollection([
                new EntityWrittenEvent(ProductStreamDefinition::ENTITY_NAME, [
                    new EntityWriteResult('product-1', [], 'test', EntityWriteResult::OPERATION_UPDATE),
                ], Context::createCLIContext()),
            ]),
            []
        );

        static::assertNull($updater->update($containerEvent));
    }

    /**
     * @param string[] $ids
     * @param array<int, array<string, bool|string>> $filters
     */
    #[DataProvider('filterProvider')]
    public function testCriteriaWithUpdateProducts(array $ids, array $filters, Criteria $criteria): void
    {
        $context = Context::createDefaultContext();

        $connection = $this->createMock(Connection::class);
        // first call fetches the streams, second one the existing mappings of the given products
        $connection
            ->expects($this->exactly(2))
            ->method('fetchAllAssociative')
            ->willReturnOnConsecutiveCalls($filters, []);

        $criteria->addFilter(new EqualsAnyFilter('id', $ids));

        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (Criteria $actualCriteria, Context $context) use ($criteria, $ids): array {
                static::assertEquals($criteria, $actualCriteria);

                return $ids;
            },
        ]);

        $updater = new ProductStreamUpdater(
            $connection,
            new ProductDefinition(),
            $repository,
            static::createStub(MessageBusInterface::class),
            static::createStub(ManyToManyIdFieldUpdater::class),
            $this->createDefaultLanguageLoader(),
            true,
        );

        $updater->updateProducts($ids, $context);
    }

    /**
     * @param string[] $ids
     * @param array<int, array<string, bool|string>> $filters
     */
    #[DataProvider('filterProvider')]
    public function testCriteriaWithHandle(array $ids, array $filters, Criteria $criteria): void
    {
        $message = new ProductStreamMappingIndexingMessage(Uuid::randomHex());

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['invalid' => 0, 'api_filter' => current(array_column($filters, 'api_filter'))]);

        $connection
            ->expects($this->once())
            ->method('fetchFirstColumn')
            ->willReturn($ids);

        $connection
            ->expects($this->exactly(2))
            ->method('transactional')
            ->withAnyParameters();

        $definition = new ProductDefinition();
        $newMatches = [Uuid::randomHex(), Uuid::randomHex()];
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (Criteria $actualCriteria, Context $context) use ($criteria, $newMatches): array {
                static::assertTrue($actualCriteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));

                static::assertEquals(self::firstPageCriteria($criteria), $actualCriteria);

                return self::page($newMatches);
            },
            static fn (): array => [],
        ], $definition);

        $manyToManyFieldUpdater = $this->createMock(ManyToManyIdFieldUpdater::class);

        $ids = [...$newMatches, ...$ids];
        $manyToManyFieldUpdater
            ->expects($this->once())
            ->method('update')
            ->with($definition->getEntityName(), $ids, Context::createDefaultContext(), 'streamIds');

        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            $repository,
            static::createStub(MessageBusInterface::class),
            $manyToManyFieldUpdater,
            $this->createDefaultLanguageLoader(),
            true,
        );

        $updater->handle($message);
    }

    /**
     * @param string[] $oldMatches
     * @param string[] $newMatches
     * @param string[] $manyToManyUpdatedIds
     */
    #[DataProvider('transactionalProvider')]
    public function testTransactionalHandle(array $oldMatches, array $newMatches, array $manyToManyUpdatedIds, int $numOfTransactional): void
    {
        $message = new ProductStreamMappingIndexingMessage(Uuid::randomHex());

        $filters = json_encode([[
            'type' => 'equals',
            'field' => 'active',
            'value' => '1',
        ]]);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['invalid' => 0, 'api_filter' => $filters]);

        $connection
            ->expects($this->once())
            ->method('fetchFirstColumn')
            ->willReturn($oldMatches);

        $connection
            ->expects($this->exactly($numOfTransactional))
            ->method('transactional')
            ->withAnyParameters();

        $criteria = self::firstPageCriteria((new Criteria())->addFilter(new EqualsFilter('product.active', true)));

        $definition = new ProductDefinition();
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (Criteria $actualCriteria, Context $context) use ($criteria, $newMatches): array {
                static::assertEquals($criteria, $actualCriteria);

                return self::page($newMatches);
            },
            static fn (): array => [],
        ], $definition);

        $manyToManyFieldUpdater = $this->createMock(ManyToManyIdFieldUpdater::class);

        $manyToManyFieldUpdater
            ->expects($manyToManyUpdatedIds === [] ? $this->never() : $this->once())
            ->method('update')
            ->with($definition->getEntityName(), $manyToManyUpdatedIds, Context::createDefaultContext(), 'streamIds');

        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            $repository,
            static::createStub(MessageBusInterface::class),
            $manyToManyFieldUpdater,
            $this->createDefaultLanguageLoader(),
            true,
        );

        $updater->handle($message);
    }

    public function testHandleUsesConfiguredEntityBatchSize(): void
    {
        $ids = [Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex()];
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'invalid' => 0,
            'api_filter' => json_encode([['type' => 'equals', 'field' => 'active', 'value' => true]], \JSON_THROW_ON_ERROR),
        ]);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure($connection));
        $definition = new ProductDefinition();
        $repository = StaticEntityRepository::of(ProductCollection::class, [self::page($ids), []], $definition);
        $batches = [];
        $manyToManyUpdater = $this->createMock(ManyToManyIdFieldUpdater::class);
        $manyToManyUpdater->expects($this->exactly(2))->method('update')->willReturnCallback(
            static function (string $entity, array $ids) use (&$batches): void {
                $batches[] = $ids;
            }
        );
        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            $repository,
            static::createStub(MessageBusInterface::class),
            $manyToManyUpdater,
            $this->createDefaultLanguageLoader(),
            true,
            indexingBatchSize: 2,
        );

        $updater->handle(new ProductStreamMappingIndexingMessage(Uuid::randomHex()));

        static::assertSame([\array_slice($ids, 0, 2), [$ids[2]]], $batches);
    }

    public function testInvalidFilter(): void
    {
        $context = Context::createDefaultContext();

        $message = new ProductStreamMappingIndexingMessage(Uuid::randomHex(), null, $context);

        $filters = json_encode([[
            'type' => 'equals',
            'field' => 'active',
            'value' => '1',
        ]]);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['invalid' => 0, 'api_filter' => $filters]);

        $oldMatches = [Uuid::randomHex(), Uuid::randomHex()];
        $connection
            ->expects($this->once())
            ->method('fetchFirstColumn')
            ->willReturn($oldMatches);

        $connection
            ->expects($this->exactly(1)) // delete only
            ->method('transactional')
            ->withAnyParameters();

        $criteria = self::firstPageCriteria((new Criteria())->addFilter(new EqualsFilter('product.active', true)));

        $definition = new ProductDefinition();
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (Criteria $actualCriteria, Context $context) use ($criteria): array {
                static::assertEquals($criteria, $actualCriteria);

                throw DataAbstractionLayerException::unmappedField('non-existing-field', new ProductDefinition());
            },
            static fn (): array => [],
        ], $definition);

        $manyToManyFieldUpdater = $this->createMock(ManyToManyIdFieldUpdater::class);

        $manyToManyFieldUpdater
            ->expects($this->once())
            ->method('update')
            ->with($definition->getEntityName(), $oldMatches, $context, 'streamIds');

        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            $repository,
            static::createStub(MessageBusInterface::class),
            $manyToManyFieldUpdater,
            $this->createDefaultLanguageLoader(),
            true,
        );

        $updater->handle($message);
    }

    /**
     * @param positive-int $batchSize
     */
    #[DataProvider('searchPageSizeProvider')]
    public function testHandleLoadsStreamPageByPage(?bool $elasticsearchEnabled, ?int $maxResultWindow, int $pageSize, int $batchSize): void
    {
        $message = new ProductStreamMappingIndexingMessage(Uuid::randomHex());

        $filters = json_encode([[
            'type' => 'equals',
            'field' => 'active',
            'value' => '1',
        ]]);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['invalid' => 0, 'api_filter' => $filters]);

        $connection
            ->expects($this->once())
            ->method('fetchFirstColumn')
            ->willReturn([]);

        $connection
            ->expects($this->once())
            ->method('transactional')
            ->withAnyParameters()
            ->willReturnCallback(static fn (callable $operation) => $operation());

        $firstPage = [];
        for ($i = 1; $i <= $pageSize; ++$i) {
            $firstPage[] = \sprintf('%032x', $i);
        }
        $allMatches = [...$firstPage, \sprintf('%032x', $pageSize + 1)];

        $definition = new ProductDefinition();
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (Criteria $criteria) use ($firstPage, $pageSize): array {
                static::assertTrue($criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));
                static::assertSame($pageSize, $criteria->getLimit());

                return self::page($firstPage);
            },
            static function (Criteria $criteria) use ($allMatches, $pageSize): array {
                static::assertTrue($criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));
                static::assertEquals(new RangeFilter('autoIncrement', [RangeFilter::GT => $pageSize]), $criteria->getFilters()['increment']);

                return self::page([$allMatches[$pageSize]], $pageSize + 1);
            },
        ], $definition);

        $updatedIds = [];
        $manyToManyFieldUpdater = static::createStub(ManyToManyIdFieldUpdater::class);
        $manyToManyFieldUpdater
            ->method('update')
            ->willReturnCallback(static function (string $entity, array $ids) use (&$updatedIds): void {
                array_push($updatedIds, ...$ids);
            });

        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            $repository,
            static::createStub(MessageBusInterface::class),
            $manyToManyFieldUpdater,
            $this->createDefaultLanguageLoader(),
            true,
            parameterBag: new ParameterBag($elasticsearchEnabled === null ? [] : [
                'elasticsearch.enabled' => $elasticsearchEnabled,
                'elasticsearch.index_settings.max_result_window' => $maxResultWindow,
            ]),
            indexingBatchSize: $batchSize,
        );

        $updater->handle($message);

        static::assertSame($allMatches, $updatedIds);
    }

    /**
     * @return iterable<string, array{?bool, ?int, int, positive-int}>
     */
    public static function searchPageSizeProvider(): iterable
    {
        yield 'without OpenSearch the search page is capped at 50k' => [null, null, 50000, 500];
        yield 'disabled OpenSearch does not restrict search pages' => [false, 500, 50000, 500];
        yield 'small result windows are respected' => [true, 2, 2, 3];
        yield 'the default OpenSearch window limits the page to 10k' => [true, 10000, 10000, 500];
        yield 'larger OpenSearch windows do not exceed the 50k cap' => [true, 100000, 50000, 100000];
    }

    public function testRejectsAnEmptyResultWindow(): void
    {
        $this->expectExceptionObject(ProductException::invalidStreamResultWindow(0));

        new ProductStreamUpdater(
            static::createStub(Connection::class),
            new ProductDefinition(),
            StaticEntityRepository::of(ProductCollection::class, []),
            static::createStub(MessageBusInterface::class),
            static::createStub(ManyToManyIdFieldUpdater::class),
            $this->createDefaultLanguageLoader(),
            indexingEnabled: true,
            parameterBag: new ParameterBag([
                'elasticsearch.enabled' => true,
                'elasticsearch.index_settings.max_result_window' => 0,
            ]),
        );
    }

    public function testUpdateProductsSkipsInvalidFilter(): void
    {
        $context = Context::createDefaultContext();

        $apiFilter = json_encode([[
            'type' => 'equals',
            'field' => 'active',
            'value' => '1',
        ]]);

        $streamId = Uuid::randomBytes();

        $connection = $this->createMock(Connection::class);
        // first call fetches the streams, second one the existing mappings of the given products
        $connection
            ->expects($this->exactly(2))
            ->method('fetchAllAssociative')
            ->willReturnOnConsecutiveCalls(
                [['id' => $streamId, 'api_filter' => $apiFilter]],
                [['product_stream_id' => $streamId, 'product_id' => Uuid::randomHex()]],
            );

        // the stream could not be evaluated, so its stale mappings are removed in a transaction
        $connection
            ->expects($this->once())
            ->method('transactional');

        $definition = new ProductDefinition();
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (): array {
                throw DataAbstractionLayerException::unmappedField('non-existing-field', new ProductDefinition());
            },
        ], $definition);

        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            $repository,
            static::createStub(MessageBusInterface::class),
            static::createStub(ManyToManyIdFieldUpdater::class),
            $this->createDefaultLanguageLoader(),
            true,
        );

        $updater->updateProducts([Uuid::randomHex()], $context);
    }

    public function testUpdateProductsDiffsAgainstTheMappingsReadAfterLockingTheProducts(): void
    {
        $productId = Uuid::randomHex();
        $matchingStreamId = Uuid::randomBytes();
        $otherStreamId = Uuid::randomBytes();

        $apiFilter = json_encode([[
            'type' => 'equals',
            'field' => 'active',
            'value' => '1',
        ]]);

        /** @var list<array{sql: string, params: array<mixed>}> $statements */
        $statements = [];

        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure($connection));
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = ['sql' => $sql, 'params' => $params];

                return 1;
            }
        );
        $connection
            ->expects($this->exactly(3))
            ->method('fetchAllAssociative')
            ->willReturnOnConsecutiveCalls(
                [
                    ['id' => $matchingStreamId, 'api_filter' => $apiFilter],
                    ['id' => $otherStreamId, 'api_filter' => $apiFilter],
                ],
                [
                    ['product_stream_id' => $matchingStreamId, 'product_id' => $productId],
                    ['product_stream_id' => $otherStreamId, 'product_id' => $productId],
                ],
                [
                    ['product_stream_id' => $otherStreamId, 'product_id' => $productId],
                ],
            );

        $definition = new ProductDefinition();
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static fn (): array => [$productId],
            static fn (): array => [],
        ], $definition);

        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            $repository,
            static::createStub(MessageBusInterface::class),
            static::createStub(ManyToManyIdFieldUpdater::class),
            $this->createDefaultLanguageLoader(),
            true,
        );

        $updater->updateProducts([$productId], Context::createDefaultContext());

        $inserts = array_values(array_filter($statements, static fn (array $statement): bool => str_contains($statement['sql'], 'INSERT IGNORE INTO product_stream_mapping')));
        $deletes = array_values(array_filter($statements, static fn (array $statement): bool => str_starts_with($statement['sql'], 'DELETE FROM product_stream_mapping')));

        static::assertCount(1, $inserts);
        static::assertSame($matchingStreamId, $inserts[0]['params']['streamId']);

        static::assertCount(1, $deletes);
        static::assertSame($otherStreamId, $deletes[0]['params']['streamId']);
    }

    public function testUpdateProductsMapsTheLiveProductWhenOnlyADraftVersionIsMapped(): void
    {
        $productId = Uuid::randomHex();
        $streamId = Uuid::randomBytes();
        $liveVersion = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        $apiFilter = json_encode([[
            'type' => 'equals',
            'field' => 'active',
            'value' => '1',
        ]]);

        /** @var list<array{sql: string, params: array<mixed>}> $statements */
        $statements = [];

        $connection = static::createStub(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure($connection));
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = ['sql' => $sql, 'params' => $params];

                return 1;
            }
        );
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql, array $params = []) use ($streamId, $apiFilter, $productId, $liveVersion): array {
                if (str_starts_with($sql, 'SELECT id, api_filter FROM product_stream')) {
                    return [['id' => $streamId, 'api_filter' => $apiFilter]];
                }

                if (($params['version'] ?? null) === $liveVersion) {
                    return [];
                }

                return [['product_stream_id' => $streamId, 'product_id' => $productId]];
            }
        );

        $definition = new ProductDefinition();
        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            StaticEntityRepository::of(ProductCollection::class, [static fn (): array => [$productId]], $definition),
            static::createStub(MessageBusInterface::class),
            static::createStub(ManyToManyIdFieldUpdater::class),
            $this->createDefaultLanguageLoader(),
            true,
        );

        $updater->updateProducts([$productId], Context::createDefaultContext());

        $inserts = array_values(array_filter($statements, static fn (array $statement): bool => str_contains($statement['sql'], 'INSERT IGNORE INTO product_stream_mapping')));

        static::assertCount(1, $inserts);
        static::assertSame($streamId, $inserts[0]['params']['streamId']);
    }

    /**
     * Filters on non-translated fields match the same products in every language, so only
     * one language context has to be searched for them.
     */
    #[DataProvider('languageContextProvider')]
    public function testUpdateProductsSearchesLanguagesDependingOnTranslatedFields(string $field, int $expectedSearches): void
    {
        $connection = static::createStub(Connection::class);
        // first call fetches the streams, second one the existing mappings of the given products
        $connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
            [
                [
                    'id' => Uuid::randomBytes(),
                    'api_filter' => json_encode([[
                        'type' => 'equals',
                        'field' => $field,
                        'value' => '1',
                    ]]),
                ],
            ],
            [],
        );

        $registry = new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class, ProductTranslationDefinition::class],
            Validation::createValidator(),
            new StaticEntityWriterGateway()
        );
        $definition = $registry->getByEntityName(ProductDefinition::ENTITY_NAME);
        static::assertInstanceOf(ProductDefinition::class, $definition);

        $searches = 0;
        $searchClosure = static function () use (&$searches): array {
            ++$searches;

            return [];
        };

        $repository = StaticEntityRepository::of(ProductCollection::class, array_fill(0, $expectedSearches, $searchClosure), $definition);

        $updater = new ProductStreamUpdater(
            $connection,
            $definition,
            $repository,
            static::createStub(MessageBusInterface::class),
            static::createStub(ManyToManyIdFieldUpdater::class),
            $this->createTwoLanguagesLoader(),
            true,
        );

        $updater->updateProducts([Uuid::randomHex()], Context::createDefaultContext());

        static::assertSame($expectedSearches, $searches);
    }

    /**
     * @return iterable<string, array{field: string, expectedSearches: int}>
     */
    public static function languageContextProvider(): iterable
    {
        yield 'non-translated field is searched in one language' => [
            'field' => 'active',
            'expectedSearches' => 1,
        ];

        yield 'translated field is searched in every language' => [
            'field' => 'name',
            'expectedSearches' => 2,
        ];

        yield 'unresolved field is searched in every language' => [
            'field' => 'unknownField',
            'expectedSearches' => 2,
        ];
    }

    /**
     * @return iterable<string, array<int, array<int, array<string, bool|string>|string>|Criteria>>
     */
    public static function filterProvider(): iterable
    {
        $id = Uuid::randomHex();

        yield 'Active filter' => [
            [$id],
            [
                [
                    'id' => Uuid::randomHex(),
                    'api_filter' => json_encode([[
                        'type' => 'equals',
                        'field' => 'active',
                        'value' => '1',
                    ]]),
                ],
            ],
            (new Criteria())->addFilter(
                new EqualsFilter('product.active', true),
            ),
        ];

        yield 'Price filter' => [
            [$id],
            [
                [
                    'id' => Uuid::randomHex(),
                    'api_filter' => json_encode([[
                        'type' => 'range',
                        'field' => 'product.cheapestPrice',
                        'parameters' => [
                            'lte' => 50,
                        ],
                    ]]),
                ],
            ],
            (new Criteria())->addFilter(
                new MultiFilter(MultiFilter::CONNECTION_OR, [
                    new RangeFilter('product.price', [RangeFilter::LTE => 50]),
                    new RangeFilter('product.prices.price', [RangeFilter::LTE => 50]),
                ]),
            ),
        ];

        yield 'Nested price filter' => [
            [$id],
            [
                [
                    'id' => Uuid::randomHex(),
                    'api_filter' => json_encode([[
                        'type' => 'multi',
                        'operator' => 'AND',
                        'queries' => [[
                            'type' => 'range',
                            'field' => 'product.cheapestPrice',
                            'parameters' => [
                                'lte' => 50,
                            ],
                        ]],
                    ]]),
                ],
            ],
            (new Criteria())->addFilter(
                new MultiFilter(MultiFilter::CONNECTION_AND, [
                    new MultiFilter(MultiFilter::CONNECTION_OR, [
                        new RangeFilter('product.price', [RangeFilter::LTE => 50]),
                        new RangeFilter('product.prices.price', [RangeFilter::LTE => 50]),
                    ]),
                ]),
            ),
        ];

        yield 'Nested price percentage filter' => [
            [$id],
            [
                [
                    'id' => Uuid::randomHex(),
                    'api_filter' => json_encode([[
                        'type' => 'multi',
                        'operator' => 'AND',
                        'queries' => [[
                            'type' => 'range',
                            'field' => 'cheapestPrice.percentage',
                            'parameters' => [
                                'lte' => 50,
                            ],
                        ]],
                    ]]),
                ],
            ],
            (new Criteria())->addFilter(
                new MultiFilter(MultiFilter::CONNECTION_AND, [
                    new MultiFilter(MultiFilter::CONNECTION_OR, [
                        new RangeFilter('product.price.percentage', [RangeFilter::LTE => 50]),
                        new RangeFilter('product.prices.price.percentage', [RangeFilter::LTE => 50]),
                    ]),
                ]),
            ),
        ];
    }

    /**
     * @return iterable<string, array{oldMatches: list<string>, newMatches: list<string>, numOfTransactional: int, manyToManyUpdatedIds: list<string>}>
     */
    public static function transactionalProvider(): iterable
    {
        $productId1 = Uuid::randomHex();
        $productId2 = Uuid::randomHex();
        $productId3 = Uuid::randomHex();
        $productId4 = Uuid::randomHex();
        $productId5 = Uuid::randomHex();

        yield 'Both empty old and new matches' => [
            'oldMatches' => [],
            'newMatches' => [],
            'numOfTransactional' => 0, // no change
            'manyToManyUpdatedIds' => [],
        ];

        yield 'Empty old matches' => [
            'oldMatches' => [],
            'newMatches' => [$productId3, $productId4, $productId5],
            'numOfTransactional' => 1, // only add,
            'manyToManyUpdatedIds' => [$productId3, $productId4, $productId5],
        ];

        yield 'Empty new matches' => [
            'oldMatches' => [$productId1, $productId2],
            'newMatches' => [],
            'numOfTransactional' => 1, // only delete,
            'manyToManyUpdatedIds' => [$productId1, $productId2],
        ];

        yield 'Same old and new matches' => [
            'oldMatches' => [$productId1, $productId2],
            'newMatches' => [$productId1, $productId2],
            'numOfTransactional' => 0, // no change
            'manyToManyUpdatedIds' => [],
        ];

        yield 'Some old and new matches' => [
            'oldMatches' => [$productId1, $productId2],
            'newMatches' => [$productId2, $productId3],
            'numOfTransactional' => 2, // add and delete
            'manyToManyUpdatedIds' => [$productId3, $productId1],
        ];

        yield 'All different old and new matches' => [
            'oldMatches' => [$productId1, $productId2],
            'newMatches' => [$productId3, $productId4, $productId5],
            'numOfTransactional' => 2, // add and delete
            'manyToManyUpdatedIds' => [$productId3, $productId4, $productId5, $productId1, $productId2],
        ];
    }

    private static function firstPageCriteria(Criteria $criteria): Criteria
    {
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->setLimit(50000);
        $criteria->addSorting(new FieldSorting('autoIncrement', FieldSorting::ASCENDING));
        $criteria->setFilter('increment', new RangeFilter('autoIncrement', [RangeFilter::GTE => 0]));
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);

        return $criteria;
    }

    /**
     * @param string[] $ids
     *
     * @return array<string, array{primaryKey: string, data: array{autoIncrement: int}}>
     */
    private static function page(array $ids, int $autoIncrement = 1): array
    {
        $page = [];
        foreach ($ids as $id) {
            $page[$id] = ['primaryKey' => $id, 'data' => ['autoIncrement' => $autoIncrement++]];
        }

        return $page;
    }

    private function createDefaultLanguageLoader(): ProductIndexingLanguageLoader
    {
        $language = new LanguageEntity();
        $language->setId(Defaults::LANGUAGE_SYSTEM);

        return new ProductIndexingLanguageLoader(new StaticEntityRepository([new LanguageCollection([$language])]));
    }

    private function createTwoLanguagesLoader(): ProductIndexingLanguageLoader
    {
        $defaultLanguage = new LanguageEntity();
        $defaultLanguage->setId(Defaults::LANGUAGE_SYSTEM);
        $defaultLanguage->setUniqueIdentifier(Defaults::LANGUAGE_SYSTEM);

        $secondLanguageId = Uuid::randomHex();
        $secondLanguage = new LanguageEntity();
        $secondLanguage->setId($secondLanguageId);
        $secondLanguage->setUniqueIdentifier($secondLanguageId);

        return new ProductIndexingLanguageLoader(new StaticEntityRepository([new LanguageCollection([$defaultLanguage, $secondLanguage])]));
    }
}
