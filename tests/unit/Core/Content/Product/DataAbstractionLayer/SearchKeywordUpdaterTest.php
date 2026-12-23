<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationDefinition;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingLanguageLoader;
use Shopware\Core\Content\Product\DataAbstractionLayer\SearchKeywordUpdater;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SearchKeyword\AnalyzedKeyword;
use Shopware\Core\Content\Product\SearchKeyword\AnalyzedKeywordCollection;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchKeywordAnalyzerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityWriterGateway;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SearchKeywordUpdater::class)]
class SearchKeywordUpdaterTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $rewrittenProductIds = [];

    /**
     * @var list<string>
     */
    private array $insertedKeywords = [];

    /**
     * @var list<int|null>
     */
    private array $writeTransactions = [];

    public function testDisabledIndexingSkipsUpdate(): void
    {
        $languageRepository = StaticEntityRepository::of(LanguageCollection::class);
        $productRepository = $this->createMock(EntityRepository::class);
        $analyzer = $this->createMock(ProductSearchKeywordAnalyzerInterface::class);

        $productRepository->expects($this->never())->method('search');
        $analyzer->expects($this->never())->method('analyze');

        $updater = new SearchKeywordUpdater(
            static::createStub(Connection::class),
            new ProductIndexingLanguageLoader($languageRepository),
            $productRepository,
            $analyzer,
            new MockClock(),
            false
        );

        $updater->update(['f70db8f6eb884b1ea2a691da3f74dc93'], Context::createDefaultContext());

        static::assertSame([], $languageRepository->searchedCriteria);
    }

    public function testUpdateHydratesParentNameForVariants(): void
    {
        $parentId = Uuid::randomHex();
        $childId = Uuid::randomHex();
        $standaloneId = Uuid::randomHex();

        $child = $this->createProduct($childId, $parentId);
        $standalone = $this->createProduct($standaloneId, null);

        $parent = $this->createProduct($parentId, null);
        $parent->setName('Parent product');
        $parent->setTranslated(['name' => 'Parent product']);

        $productRepository = new StaticEntityRepository([
            new ProductCollection([$child, $standalone]),
            // parent products, hydrated for the `parent.name` config field
            new ProductCollection([$parent]),
        ], $this->createProductDefinition());

        $analyzedProducts = [];
        $analyzer = $this->createMock(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->expects($this->exactly(2))
            ->method('analyze')
            ->willReturnCallback(function (ProductEntity $product) use (&$analyzedProducts): AnalyzedKeywordCollection {
                $analyzedProducts[$product->getId()] = $product;

                return new AnalyzedKeywordCollection();
            });

        $updater = $this->createUpdater(
            $productRepository,
            $this->createConnection([$this->createConfigField('parent.name')]),
            $analyzer
        );

        $updater->update([$childId, $standaloneId], Context::createDefaultContext());

        // the analyzer must see the variant with its parent name available for indexing
        static::assertArrayHasKey($childId, $analyzedProducts);
        $analyzedChild = $analyzedProducts[$childId]->getParent();
        static::assertInstanceOf(ProductEntity::class, $analyzedChild);
        static::assertSame('Parent product', $analyzedChild->getName());

        // products without a parent are left untouched
        static::assertArrayHasKey($standaloneId, $analyzedProducts);
        static::assertNull($analyzedProducts[$standaloneId]->getParent());
    }

    public function testUpdateRewritesOnlyProductsWithChangedKeywords(): void
    {
        $productId = Uuid::randomHex();

        $analyzer = static::createStub(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->method('analyze')->willReturn(new AnalyzedKeywordCollection([
            new AnalyzedKeyword('unchanged', 500.0),
            new AnalyzedKeyword('reranked', 750.0),
            new AnalyzedKeyword('added', 500.0),
        ]));

        $connection = $this->createConnection([$this->createConfigField('name')]);
        // keywords already stored for that product: `removed` is gone, `reranked` has a new ranking
        $connection->method('fetchAllAssociative')->willReturn([
            ['product_id' => $productId, 'keyword' => 'unchanged', 'ranking' => '500'],
            ['product_id' => $productId, 'keyword' => 'reranked', 'ranking' => '250'],
            ['product_id' => $productId, 'keyword' => 'removed', 'ranking' => '500'],
        ]);
        // the dictionary already knows every analyzed keyword
        $connection->method('fetchFirstColumn')->willReturn([]);

        $this->captureWrittenKeywords($connection, ['unchanged', 'reranked', 'added', 'removed']);

        $updater = $this->createUpdater(
            new StaticEntityRepository([
                new ProductCollection([$this->createProduct($productId, null)]),
                new ProductCollection(),
            ], $this->createProductDefinition()),
            $connection,
            $analyzer
        );

        $updater->update([$productId], Context::createDefaultContext());

        // the product is rewritten as a whole, in a single delete
        static::assertSame([$productId], $this->rewrittenProductIds);

        sort($this->insertedKeywords);
        static::assertSame(['added', 'reranked', 'unchanged'], $this->insertedKeywords);
        static::assertNotContains(null, $this->writeTransactions);
        static::assertCount(1, array_unique($this->writeTransactions));
    }

    public function testUpdateRestoresMissingDictionaryRowsOfUnchangedProducts(): void
    {
        $productId = Uuid::randomHex();

        $analyzer = static::createStub(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->method('analyze')->willReturn(new AnalyzedKeywordCollection([
            new AnalyzedKeyword('unchanged', 500.0),
        ]));

        $connection = $this->createConnection([$this->createConfigField('name')]);
        // the product's own keyword rows are up to date …
        $connection->method('fetchAllAssociative')->willReturn([
            ['product_id' => $productId, 'keyword' => 'unchanged', 'ranking' => '500'],
        ]);
        // … while the dictionary lost its row, as a migration truncating it would leave things
        $connection->method('fetchFirstColumn')->willReturn(['unchanged']);

        $this->captureWrittenKeywords($connection, ['unchanged']);

        $updater = $this->createUpdater(
            new StaticEntityRepository([
                new ProductCollection([$this->createProduct($productId, null)]),
                new ProductCollection(),
            ], $this->createProductDefinition()),
            $connection,
            $analyzer
        );

        $updater->update([$productId], Context::createDefaultContext());

        // the keyword rows are left alone, only the missing dictionary row is written
        static::assertSame([], $this->rewrittenProductIds);
        static::assertSame(['unchanged'], $this->insertedKeywords);
    }

    public function testUpdateWritesNothingWhenAllKeywordsAreUnchanged(): void
    {
        $productId = Uuid::randomHex();

        $analyzer = static::createStub(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->method('analyze')->willReturn(new AnalyzedKeywordCollection([
            new AnalyzedKeyword('unchanged', 500.0),
        ]));

        $connection = $this->createConnection([$this->createConfigField('name')]);
        $connection->method('fetchAllAssociative')->willReturn([
            ['product_id' => $productId, 'keyword' => 'unchanged', 'ranking' => '500'],
        ]);
        $connection->method('fetchFirstColumn')->willReturn([]);

        $this->captureWrittenKeywords($connection, ['unchanged']);

        $updater = $this->createUpdater(
            new StaticEntityRepository([
                new ProductCollection([$this->createProduct($productId, null)]),
                new ProductCollection(),
            ], $this->createProductDefinition()),
            $connection,
            $analyzer
        );

        $updater->update([$productId], Context::createDefaultContext());

        static::assertSame([], $this->rewrittenProductIds);
        static::assertSame([], $this->insertedKeywords);
    }

    public function testUpdateRewritesProductsWithDuplicatedKeywordRows(): void
    {
        $productId = Uuid::randomHex();

        $analyzer = static::createStub(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->method('analyze')->willReturn(new AnalyzedKeywordCollection([
            new AnalyzedKeyword('unchanged', 500.0),
        ]));

        $connection = $this->createConnection([$this->createConfigField('name')]);
        $connection->method('fetchAllAssociative')->willReturn([
            ['product_id' => $productId, 'keyword' => 'unchanged', 'ranking' => '500'],
            ['product_id' => $productId, 'keyword' => 'unchanged', 'ranking' => '500'],
        ]);
        $connection->method('fetchFirstColumn')->willReturn([]);

        $this->captureWrittenKeywords($connection, ['unchanged']);

        $updater = $this->createUpdater(
            new StaticEntityRepository([
                new ProductCollection([$this->createProduct($productId, null)]),
                new ProductCollection(),
            ], $this->createProductDefinition()),
            $connection,
            $analyzer
        );

        $updater->update([$productId], Context::createDefaultContext());

        static::assertSame([$productId], $this->rewrittenProductIds);
        static::assertSame(['unchanged'], $this->insertedKeywords);
    }

    public function testUpdateDoesNotLoadParentProductsWhenFieldIsNotConfigured(): void
    {
        $childId = Uuid::randomHex();
        $child = $this->createProduct($childId, Uuid::randomHex());

        $productRepository = new StaticEntityRepository([
            new ProductCollection([$child]),
        ], $this->createProductDefinition());

        $updater = $this->createUpdater(
            $productRepository,
            $this->createConnection([
                $this->createConfigField('name'),
                $this->createConfigField('description'),
            ])
        );

        $updater->update([$childId], Context::createDefaultContext());

        static::assertNull($child->getParent());
    }

    /**
     * @param positive-int $batchSize
     */
    #[DataProvider('indexingBatchSizes')]
    public function testUpdateReadsRemainingIdsAfterEmptyChunk(int $batchSize): void
    {
        $ids = [];
        for ($i = 0; $i <= $batchSize; ++$i) {
            $ids[] = Uuid::randomHex();
        }
        $product = $this->createProduct($ids[$batchSize], null);
        $repository = StaticEntityRepository::of(ProductCollection::class, [
            static function (Criteria $criteria) use ($ids, $batchSize): ProductCollection {
                static::assertSame(\array_slice($ids, 0, $batchSize), $criteria->getIds());

                return new ProductCollection();
            },
            static function (Criteria $criteria) use ($product): ProductCollection {
                static::assertSame([$product->getId()], $criteria->getIds());

                return new ProductCollection([$product]);
            },
        ], $this->createProductDefinition());
        $analyzer = $this->createMock(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->expects($this->once())->method('analyze')->with($product)->willReturn(new AnalyzedKeywordCollection());

        $this->createUpdater($repository, analyzer: $analyzer, indexingBatchSize: $batchSize)->update($ids, Context::createDefaultContext());
    }

    /**
     * @return \Generator<string, array{positive-int}>
     */
    public static function indexingBatchSizes(): \Generator
    {
        yield 'configured read batch' => [2];
        yield 'default read batch' => [500];
    }

    public function testUpdateFiltersTranslationsByLanguageChain(): void
    {
        $languageId = Uuid::randomHex();
        $parentLanguageId = Uuid::randomHex();

        $criteria = null;
        $productRepository = StaticEntityRepository::of(ProductCollection::class, [
            function (Criteria $searchCriteria) use (&$criteria): ProductCollection {
                $criteria = $searchCriteria;

                return new ProductCollection();
            },
        ], $this->createProductDefinition());

        $updater = $this->createUpdater(
            $productRepository,
            languageRepository: new StaticEntityRepository([
                new LanguageCollection([$this->createLanguage($languageId, $parentLanguageId)]),
            ])
        );

        $updater->update([Uuid::randomHex()], Context::createDefaultContext());

        static::assertInstanceOf(Criteria::class, $criteria);

        $translationFilters = [];
        foreach ($this->flattenFilters($criteria->getFilters()) as $filter) {
            if ($filter instanceof EqualsAnyFilter
                && \in_array($filter->getField(), ['translations.languageId', 'parent.translations.languageId'], true)) {
                $translationFilters[$filter->getField()] = $filter->getValue();
            }
        }

        // both the product and the parent translations must be matched against the full
        // language inheritance chain, not just the current sales channel language
        $chain = [$languageId, $parentLanguageId, Defaults::LANGUAGE_SYSTEM];
        static::assertArrayHasKey('translations.languageId', $translationFilters);
        static::assertArrayHasKey('parent.translations.languageId', $translationFilters);
        static::assertSame($chain, $translationFilters['translations.languageId']);
        static::assertSame($chain, $translationFilters['parent.translations.languageId']);
    }

    /**
     * @param EntityRepository<ProductCollection> $productRepository
     * @param EntityRepository<LanguageCollection>|null $languageRepository
     * @param positive-int $indexingBatchSize
     */
    private function createUpdater(
        EntityRepository $productRepository,
        ?Connection $connection = null,
        ?ProductSearchKeywordAnalyzerInterface $analyzer = null,
        ?EntityRepository $languageRepository = null,
        int $indexingBatchSize = 500,
    ): SearchKeywordUpdater {
        if ($analyzer === null) {
            $analyzer = static::createStub(ProductSearchKeywordAnalyzerInterface::class);
            $analyzer->method('analyze')->willReturn(new AnalyzedKeywordCollection());
        }

        return new SearchKeywordUpdater(
            $connection ?? $this->createConnection(),
            new ProductIndexingLanguageLoader($languageRepository ?? new StaticEntityRepository([
                new LanguageCollection([$this->createLanguage(Defaults::LANGUAGE_SYSTEM)]),
            ])),
            $productRepository,
            $analyzer,
            new MockClock(),
            indexingBatchSize: $indexingBatchSize
        );
    }

    /**
     * The decision what to write is only observable through the executed statements, so the writes
     * are captured into `$rewrittenProductIds` / `$insertedKeywords` and asserted in terms of the
     * affected products and keywords.
     *
     * @param list<string> $candidates the keywords the calling test cares about
     */
    private function captureWrittenKeywords(Connection&Stub $connection, array $candidates): void
    {
        $transaction = new KeywordTransactionState();
        $connection->method('getTransactionNestingLevel')->willReturnCallback(static fn (): int => $transaction->depth);
        // the insert queue writes inside a transaction, without invoking the closure nothing runs
        $connection->method('transactional')->willReturnCallback(
            static function (\Closure $closure) use ($connection, $transaction): mixed {
                if ($transaction->depth === 0) {
                    ++$transaction->number;
                }
                ++$transaction->depth;
                try {
                    return $closure($connection);
                } finally {
                    --$transaction->depth;
                }
            }
        );

        $connection->method('executeStatement')->willReturnCallback(
            function (string $query, array $params = [], array $types = []) use ($candidates, $transaction): int {
                $this->writeTransactions[] = $transaction->depth > 0 ? $transaction->number : null;
                // the batched delete passes the products to rewrite as a named parameter
                if (isset($params['ids']) && \is_array($params['ids'])) {
                    foreach (array_values($params['ids']) as $productId) {
                        $this->rewrittenProductIds[] = bin2hex((string) $productId);
                    }

                    return \count($params['ids']);
                }

                // the insert queue passes all row values as a positional list
                foreach (array_intersect($params, $candidates) as $keyword) {
                    if (!\in_array((string) $keyword, $this->insertedKeywords, true)) {
                        $this->insertedKeywords[] = (string) $keyword;
                    }
                }

                return \count($params);
            }
        );
    }

    /**
     * The searchable fields are configured in `product_search_config_field`, so the
     * config rows have to be provided through the connection.
     *
     * @param list<array{field: string, tokenize: '1'|'0', ranking: numeric-string, language_id: string}> $configFields
     */
    private function createConnection(array $configFields = []): Connection&Stub
    {
        $result = static::createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($configFields);

        $queryBuilder = static::createStub(QueryBuilder::class);
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connection = static::createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilder);
        $connection->method('fetchAllKeyValue')->willReturnCallback(
            static fn (string $query, array $params): array => array_combine(array_map(bin2hex(...), $params['ids']), $params['ids'])
        );

        return $connection;
    }

    /**
     * @return array{field: string, tokenize: '1'|'0', ranking: numeric-string, language_id: string}
     */
    private function createConfigField(string $field, string $languageId = Defaults::LANGUAGE_SYSTEM): array
    {
        return [
            'field' => $field,
            'tokenize' => '1',
            'ranking' => '500',
            'language_id' => $languageId,
        ];
    }

    /**
     * The searchable fields are resolved through the product definition, so the translation
     * definition has to be registered as well to resolve accessors like `name`.
     */
    private function createProductDefinition(): ProductDefinition
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class, ProductTranslationDefinition::class],
            Validation::createValidator(),
            new StaticEntityWriterGateway()
        );

        $definition = $registry->getByEntityName(ProductDefinition::ENTITY_NAME);
        static::assertInstanceOf(ProductDefinition::class, $definition);

        return $definition;
    }

    private function createLanguage(string $id, ?string $parentId = null): LanguageEntity
    {
        $language = new LanguageEntity();
        $language->setId($id);
        $language->setUniqueIdentifier($id);
        $language->setParentId($parentId);

        return $language;
    }

    private function createProduct(string $id, ?string $parentId): ProductEntity
    {
        $product = new ProductEntity();
        $product->setUniqueIdentifier($id);
        $product->setId($id);
        $product->setAutoIncrement(1);
        $product->setParentId($parentId);

        return $product;
    }

    /**
     * @param Filter[] $filters
     *
     * @return Filter[]
     */
    private function flattenFilters(array $filters): array
    {
        $result = [];
        foreach ($filters as $filter) {
            $result[] = $filter;
            if ($filter instanceof MultiFilter) {
                $result = array_merge($result, $this->flattenFilters($filter->getQueries()));
            }
        }

        return $result;
    }
}

/**
 * @internal
 */
class KeywordTransactionState
{
    public int $depth = 0;

    public int $number = 0;
}
