<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationDefinition;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamMappingIndexingMessage;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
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
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityWriterGateway;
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

        $languageRepo = new StaticEntityRepository([]);

        $updater = new ProductStreamUpdater(
            $connectionMock,
            new ProductDefinition(),
            $repo,
            $messageBusMock,
            static::createStub(ManyToManyIdFieldUpdater::class),
            $languageRepo,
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
        $messageBusMock->expects($matcher)->method('dispatch')->willReturnCallback(static function ($message) use ($matcher, $expectedMessages) {
            static::assertInstanceOf(ProductStreamMappingIndexingMessage::class, $message);
            static::assertSame($expectedMessages[$matcher->numberOfInvocations() - 1], $message->getData());
            static::assertSame('product_stream_mapping.indexer', $message->getIndexer());

            return new Envelope($message);
        });

        $repo = new StaticEntityRepository([]);

        $languageRepo = new StaticEntityRepository([]);

        $updater = new ProductStreamUpdater(
            $connectionMock,
            new ProductDefinition(),
            $repo,
            $messageBusMock,
            static::createStub(ManyToManyIdFieldUpdater::class),
            $languageRepo,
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

        $languageRepo = new StaticEntityRepository([]);

        $updater = new ProductStreamUpdater(
            $connectionMock,
            new ProductDefinition(),
            $repo,
            $messageBusMock,
            static::createStub(ManyToManyIdFieldUpdater::class),
            $languageRepo,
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
            $this->createDefaultLanguageRepo(),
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
                $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

                static::assertEquals($criteria, $actualCriteria);

                return $newMatches;
            },
            static fn () => [],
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
            $this->createDefaultLanguageRepo(),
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

        $criteria = new Criteria();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addFilter(new EqualsFilter('product.active', true));

        $definition = new ProductDefinition();
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (Criteria $actualCriteria, Context $context) use ($criteria, $newMatches): array {
                static::assertEquals($criteria, $actualCriteria);

                return $newMatches;
            },
            static fn () => [],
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
            $this->createDefaultLanguageRepo(),
            true,
        );

        $updater->handle($message);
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

        $criteria = new Criteria();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addFilter(new EqualsFilter('product.active', true));

        $definition = new ProductDefinition();
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (Criteria $actualCriteria, Context $context) use ($criteria): array {
                static::assertEquals($criteria, $actualCriteria);

                throw DataAbstractionLayerException::unmappedField('non-existing-field', new ProductDefinition());
            },
            static fn () => [],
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
            $this->createDefaultLanguageRepo(),
            true,
        );

        $updater->handle($message);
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
            $this->createDefaultLanguageRepo(),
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
            $this->createDefaultLanguageRepo(),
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
            $this->createTwoLanguagesRepo(),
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

    /**
     * @return StaticEntityRepository<LanguageCollection>
     */
    private function createDefaultLanguageRepo(): StaticEntityRepository
    {
        $language = new LanguageEntity();
        $language->setId(Defaults::LANGUAGE_SYSTEM);

        $repo = new StaticEntityRepository([new LanguageCollection([$language])]);

        return $repo;
    }

    /**
     * @return StaticEntityRepository<LanguageCollection>
     */
    private function createTwoLanguagesRepo(): StaticEntityRepository
    {
        $defaultLanguage = new LanguageEntity();
        $defaultLanguage->setId(Defaults::LANGUAGE_SYSTEM);
        $defaultLanguage->setUniqueIdentifier(Defaults::LANGUAGE_SYSTEM);

        $secondLanguageId = Uuid::randomHex();
        $secondLanguage = new LanguageEntity();
        $secondLanguage->setId($secondLanguageId);
        $secondLanguage->setUniqueIdentifier($secondLanguageId);

        return new StaticEntityRepository([new LanguageCollection([$defaultLanguage, $secondLanguage])]);
    }
}
