<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingLanguageLoader;
use Shopware\Core\Content\Product\DataAbstractionLayer\SearchKeywordUpdater;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SearchKeyword\AnalyzedKeyword;
use Shopware\Core\Content\Product\SearchKeyword\AnalyzedKeywordCollection;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchKeywordAnalyzer;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchKeywordAnalyzerInterface;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1775460999AddParentNameToProductSearchConfig;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
class SearchKeywordUpdaterTest extends TestCase
{
    use IntegrationTestBehaviour;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $productRepository;

    /**
     * @var EntityRepository<EntityCollection<Entity>>
     */
    private EntityRepository $salesChannelLanguageRepository;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->productRepository = static::getContainer()->get('product.repository');
        $this->salesChannelLanguageRepository = static::getContainer()->get('sales_channel_language.repository');
        $this->connection = static::getContainer()->get(Connection::class);

        // Guarantees a clean state for assertDictionary(), assertKeywords(), assertLanguageHasNoDictionary
        $this->connection->executeStatement('DELETE FROM product');
        $this->connection->executeStatement('DELETE FROM product_search_keyword');
        $this->connection->executeStatement('DELETE FROM product_keyword_dictionary');
    }

    /**
     * @param array<mixed> $productData
     * @param string[] $englishKeywords
     * @param string[] $germanKeywords
     * @param string[] $additionalDictionaries
     */
    #[DataProvider('productKeywordProvider')]
    public function testItUpdatesKeywordsAndDictionary(array $productData, IdsCollection $ids, array $englishKeywords, array $germanKeywords, array $additionalDictionaries = []): void
    {
        $this->productRepository->create([$productData], Context::createDefaultContext());

        $this->assertKeywords($ids->get('1000'), Defaults::LANGUAGE_SYSTEM, $englishKeywords);
        $this->assertKeywords($ids->get('1000'), $this->getDeDeLanguageId(), $germanKeywords);

        $expectedDictionary = array_merge($englishKeywords, $additionalDictionaries);
        sort($expectedDictionary);
        $this->assertDictionary(Defaults::LANGUAGE_SYSTEM, $expectedDictionary);
        $expectedDictionary = array_merge($germanKeywords, $additionalDictionaries);
        sort($expectedDictionary);
        $this->assertDictionary($this->getDeDeLanguageId(), $expectedDictionary);
    }

    /**
     * @param array<mixed> $productData
     * @param string[] $englishKeywords
     * @param string[] $germanKeywords
     * @param string[] $additionalDictionaries
     */
    #[DataProvider('productKeywordProvider')]
    public function testItUpdatesKeywordsForAvailableLanguagesOnly(array $productData, IdsCollection $ids, array $englishKeywords, array $germanKeywords, array $additionalDictionaries = []): void
    {
        $context = Context::createDefaultContext();

        /** @var Criteria<array<string, string>> $criteria */
        $criteria = new Criteria();

        // Delete sales channel de-DE language associations to ensure only default language is used to create keywords.
        $criteria->addFilter(new EqualsFilter('languageId', $this->getDeDeLanguageId()));

        $salesChannelLanguageIds = $this->salesChannelLanguageRepository->searchIds($criteria, $context)->getIds();
        $this->salesChannelLanguageRepository->delete($salesChannelLanguageIds, $context);

        $this->productRepository->create([$productData], Context::createDefaultContext());

        $this->assertKeywords($ids->get('1000'), Defaults::LANGUAGE_SYSTEM, $englishKeywords);

        $expectedDictionary = array_merge($englishKeywords, $additionalDictionaries);
        sort($expectedDictionary);
        $this->assertDictionary(Defaults::LANGUAGE_SYSTEM, $expectedDictionary);

        $this->assertLanguageHasNoKeywords($this->getDeDeLanguageId());
        $this->assertLanguageHasNoDictionary($this->getDeDeLanguageId());
    }

    public function testRebuildingSharedKeywordPreservesEachProductsKeywordId(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);
        $this->productRepository->create([
            (new ProductBuilder($ids, 'first'))->name('shared')->price(10)->build(),
            (new ProductBuilder($ids, 'second'))->name('shared')->price(10)->build(),
        ], $context);

        $productIds = $ids->getList(['first', 'second']);
        $updater = static::getContainer()->get(SearchKeywordUpdater::class);
        $context = Context::createDefaultContext();
        $updater->update($productIds, $context);

        $sql = 'SELECT product_id, id FROM product_search_keyword WHERE language_id = :language AND keyword = :keyword ORDER BY product_id';
        $params = ['language' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM), 'keyword' => 'shared'];
        $before = $this->connection->fetchAllKeyValue($sql, $params);
        static::assertCount(2, array_unique($before));

        $this->connection->executeStatement('DELETE FROM product_search_keyword');
        $updater->update($productIds, $context);

        static::assertSame($before, $this->connection->fetchAllKeyValue($sql, $params));
    }

    public function testPreservesKeywordsWrittenBeforeTheProductLockIsAcquired(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);
        $this->productRepository->create([(new ProductBuilder($ids, 'concurrent'))->price(10)->build()], $context);

        $keywordId = Uuid::randomBytes();
        $analyzer = static::createStub(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->method('analyze')->willReturnCallback(function (ProductEntity $product, Context $context) use ($keywordId): AnalyzedKeywordCollection {
            if ($context->getLanguageId() !== Defaults::LANGUAGE_SYSTEM) {
                return new AnalyzedKeywordCollection();
            }

            // Another worker publishes the same result after the unlocked read.
            $this->connection->insert('product_search_keyword', [
                'id' => $keywordId,
                'version_id' => Uuid::fromHexToBytes($context->getVersionId()),
                'product_id' => Uuid::fromHexToBytes($product->getId()),
                'product_version_id' => Uuid::fromHexToBytes($context->getVersionId()),
                'language_id' => Uuid::fromHexToBytes($context->getLanguageId()),
                'keyword' => 'concurrent',
                'ranking' => 500,
                'created_at' => '2026-01-01 00:00:00.000',
            ]);

            return new AnalyzedKeywordCollection([new AnalyzedKeyword('concurrent', 500)]);
        });

        $updater = new SearchKeywordUpdater(
            $this->connection,
            new ProductIndexingLanguageLoader(static::getContainer()->get('language.repository')),
            $this->productRepository,
            $analyzer,
            new MockClock()
        );
        $updater->update([$ids->get('concurrent')], Context::createDefaultContext());

        static::assertSame($keywordId, $this->connection->fetchOne(
            'SELECT id FROM product_search_keyword WHERE product_id = ? AND language_id = ?',
            [Uuid::fromHexToBytes($ids->get('concurrent')), Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
        ));
        $this->assertDictionary(Defaults::LANGUAGE_SYSTEM, ['concurrent']);
    }

    public function testRollsBackKeywordDeletionWhenInsertionFails(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);
        $this->productRepository->create([(new ProductBuilder($ids, 'rollback'))->price(10)->build()], $context);
        $this->createUpdaterWithKeywords(new AnalyzedKeywordCollection([new AnalyzedKeyword('before', 500)]))
            ->update([$ids->get('rollback')], Context::createDefaultContext());

        $before = $this->connection->fetchAllAssociative('SELECT * FROM product_search_keyword ORDER BY id');
        static::assertCount(1, $before);

        $failure = new \RuntimeException('Keyword insertion failed');
        $connection = static::createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturnCallback($this->connection->createQueryBuilder(...));
        $connection->method('fetchAllAssociative')->willReturnCallback($this->connection->fetchAllAssociative(...));
        $connection->method('fetchAllKeyValue')->willReturnCallback($this->connection->fetchAllKeyValue(...));
        $connection->method('fetchFirstColumn')->willReturnCallback($this->connection->fetchFirstColumn(...));
        $connection->method('getTransactionNestingLevel')->willReturnCallback($this->connection->getTransactionNestingLevel(...));
        $connection->method('transactional')->willReturnCallback($this->connection->transactional(...));
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params = [], array $types = []) use ($failure): int|string {
            if (str_contains($sql, 'INTO `product_search_keyword`')) {
                throw $failure;
            }

            return $this->connection->executeStatement($sql, $params, $types);
        });

        $analyzer = static::createStub(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->method('analyze')->willReturn(new AnalyzedKeywordCollection([new AnalyzedKeyword('after', 750)]));
        $updater = new SearchKeywordUpdater(
            $connection,
            new ProductIndexingLanguageLoader(static::getContainer()->get('language.repository')),
            $this->productRepository,
            $analyzer,
            new MockClock()
        );

        try {
            $updater->update([$ids->get('rollback')], Context::createDefaultContext());
            static::fail('The keyword insert must fail.');
        } catch (\RuntimeException $exception) {
            static::assertSame($failure, $exception);
        }

        static::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM product_search_keyword ORDER BY id'));
    }

    public function testCustomFields(): void
    {
        $ids = new IdsCollection();
        $products = [
            (new ProductBuilder($ids, 'p1'))->price(100)->build(),
            (new ProductBuilder($ids, 'p2'))->price(100)->build(),
        ];

        $context = Context::createDefaultContext();
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);

        static::getContainer()->get('product.repository')
            ->create($products, $context);

        $id = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT LOWER(HEX(id)) FROM product_search_config WHERE language_id = :id', ['id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]);

        $fields = [
            ['searchConfigId' => $id, 'searchable' => true, 'field' => 'customFields.field1', 'tokenize' => true, 'ranking' => 100, 'language_id' => Defaults::LANGUAGE_SYSTEM],
            ['searchConfigId' => $id, 'searchable' => true, 'field' => 'manufacturer.customFields.field1', 'tokenize' => true, 'ranking' => 100, 'language_id' => Defaults::LANGUAGE_SYSTEM],
        ];

        static::getContainer()->get('product_search_config_field.repository')
            ->create($fields, Context::createDefaultContext());

        static::getContainer()->get(SearchKeywordUpdater::class)
            ->update($ids->getList(['p1', 'p2']), Context::createDefaultContext());

        // Products should still get keywords from the default searchable fields (name, productNumber)
        // even when custom fields are configured but have no values
        $this->assertKeywords($ids->get('p1'), Defaults::LANGUAGE_SYSTEM, ['p1']);
        $this->assertKeywords($ids->get('p2'), Defaults::LANGUAGE_SYSTEM, ['p2']);
    }

    #[DataProvider('existingDictionaryEntriesProvider')]
    public function testDictionaryPreservesExistingEntriesAcrossBatches(int $existingCount): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);
        $this->productRepository->create([(new ProductBuilder($ids, 'dictionary-batches'))->price(10)->build()], $context);

        $languageId = Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM);
        $otherLanguageId = Uuid::fromHexToBytes($this->getDeDeLanguageId());
        $otherDictionaryId = Uuid::randomBytes();
        $this->connection->insert('product_keyword_dictionary', [
            'id' => $otherDictionaryId,
            'language_id' => $otherLanguageId,
            'keyword' => 'term0000',
        ]);

        $keywords = new AnalyzedKeywordCollection();
        $expectedIds = [];
        $queue = new MultiInsertQueryQueue($this->connection, 500);
        for ($i = 0; $i < 1001; ++$i) {
            $keyword = \sprintf('term%04d', $i);
            $keywords->add(new AnalyzedKeyword($keyword, 100));
            if ($i < $existingCount) {
                $expectedIds[$keyword] = Uuid::randomBytes();
                $queue->addInsert('product_keyword_dictionary', [
                    'id' => $expectedIds[$keyword],
                    'language_id' => $languageId,
                    'keyword' => $keyword,
                ]);
            }
        }
        $queue->execute();

        $updater = $this->createUpdaterWithKeywords($keywords);
        $updater->update([$ids->get('dictionary-batches')], Context::createDefaultContext());

        $dictionary = $this->connection->fetchAllKeyValue(
            'SELECT keyword, id FROM product_keyword_dictionary WHERE language_id = :languageId ORDER BY keyword',
            ['languageId' => $languageId]
        );
        static::assertCount(1001, $dictionary);
        static::assertSame($expectedIds, array_intersect_key($dictionary, $expectedIds));
        static::assertSame($otherDictionaryId, $this->connection->fetchOne(
            'SELECT id FROM product_keyword_dictionary WHERE language_id = :languageId AND keyword = :keyword',
            ['languageId' => $otherLanguageId, 'keyword' => 'term0000']
        ));
        $this->assertKeywords($ids->get('dictionary-batches'), Defaults::LANGUAGE_SYSTEM, array_keys($dictionary));

        $updater->update([$ids->get('dictionary-batches')], Context::createDefaultContext());

        static::assertSame($dictionary, $this->connection->fetchAllKeyValue(
            'SELECT keyword, id FROM product_keyword_dictionary WHERE language_id = :languageId ORDER BY keyword',
            ['languageId' => $languageId]
        ));
    }

    public static function existingDictionaryEntriesProvider(): \Generator
    {
        yield 'all terms are missing' => [0];
        yield 'existing and missing terms span batches' => [501];
        yield 'all terms already exist' => [1001];
    }

    public function testDictionaryDeduplicatesCaseVariantsAcrossInsertBatches(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);
        $this->productRepository->create([(new ProductBuilder($ids, 'case-variants'))->price(10)->build()], $context);

        // In binary order the two spellings fall on opposite sides of the 500-row boundary.
        $keywords = new AnalyzedKeywordCollection([new AnalyzedKeyword('SKU', 1000)]);
        for ($i = 0; $i < 499; ++$i) {
            $keywords->add(new AnalyzedKeyword(\sprintf('aa%04d', $i), 100));
        }
        $keywords->add(new AnalyzedKeyword('sku', 700));

        $updater = $this->createUpdaterWithKeywords($keywords);
        $productIds = [$ids->get('case-variants')];
        $context = Context::createDefaultContext();
        $updater->update($productIds, $context);
        $this->connection->executeStatement('DELETE FROM product_keyword_dictionary');

        // Only the dictionary needs rebuilding. Count attempted inserts, including ignored duplicates.
        $before = $this->sessionInsertCount();
        $updater->update($productIds, $context);
        static::assertSame($before + 1, $this->sessionInsertCount());
        static::assertSame(500, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product_keyword_dictionary'));

        $updater->update($productIds, $context);
        static::assertSame($before + 1, $this->sessionInsertCount());
        $rankings = $this->connection->fetchAllKeyValue(
            'SELECT keyword, ranking FROM product_search_keyword WHERE product_id = ? AND language_id = ? AND keyword = ? ORDER BY BINARY keyword',
            [Uuid::fromHexToBytes($productIds[0]), Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM), 'sku']
        );
        static::assertSame(['SKU' => 1000.0, 'sku' => 700.0], array_map(floatval(...), $rankings));
    }

    /**
     * Tests that associations without a direct FK field (like ManyToMany) don't cause errors.
     * Categories is a ManyToMany association without a categoriesId FK field on product.
     * This test verifies that the buildCriteria method correctly handles associations
     * that don't have a corresponding FK field by not attempting to filter on non-existent fields.
     */
    public function testAssociationWithoutFkFieldDoesNotThrowError(): void
    {
        $ids = new IdsCollection();

        $context = Context::createDefaultContext();
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);

        // Create product with category
        $products = [
            (new ProductBuilder($ids, 'p1'))
                ->price(100)
                ->name('Test product')
                ->categories(['testcategory'])
                ->build(),
        ];

        static::getContainer()->get('product.repository')->create($products, $context);

        // Enable categories.name as a searchable field (ManyToMany without FK field)
        $rowsAffected = $this->connection->executeStatement(
            'UPDATE product_search_config_field SET searchable = 1, tokenize = 1, ranking = 100
             WHERE field = :field',
            [
                'field' => 'categories.name',
            ]
        );

        static::assertGreaterThan(0, $rowsAffected, 'categories.name field should exist and be updated');

        static::getContainer()->get(SearchKeywordUpdater::class)->reset();

        // This should not throw an error even though 'categoriesId' FK field doesn't exist
        static::getContainer()->get(SearchKeywordUpdater::class)
            ->update([$ids->get('p1')], Context::createDefaultContext());

        // Basic keywords from product name and number should still be generated
        $this->assertKeywords($ids->get('p1'), Defaults::LANGUAGE_SYSTEM, [
            'p1',
            'product',
            'test',
            'test product',
        ]);
    }

    public function testItUpdatesVariantKeywordsWithParentNameWhenConfigured(): void
    {
        $ids = new IdsCollection();
        $languageRepository = static::getContainer()->get('language.repository');
        static::assertInstanceOf(EntityRepository::class, $languageRepository);

        $analyzer = static::getContainer()->get(ProductSearchKeywordAnalyzer::class);
        static::assertInstanceOf(ProductSearchKeywordAnalyzer::class, $analyzer);

        $searchKeywordUpdater = new SearchKeywordUpdater(
            $this->connection,
            new ProductIndexingLanguageLoader($languageRepository),
            $this->productRepository,
            $analyzer,
            new MockClock()
        );

        $originalParentNameSearchState = $this->enableParentNameSearch();

        try {
            $this->productRepository->create([
                (new ProductBuilder($ids, 'parent-name-keyword'))
                    ->name('Parent Searchable')
                    ->price(10)
                    ->variant(
                        (new ProductBuilder($ids, 'child-name-keyword'))
                            ->name('Child Variant')
                            ->number('childnumber')
                            ->price(11)
                            ->build()
                    )
                    ->build(),
            ], Context::createDefaultContext());

            $searchKeywordUpdater->reset();
            $searchKeywordUpdater->update([
                $ids->get('child-name-keyword'),
            ], Context::createDefaultContext());

            $keywords = $this->connection->fetchFirstColumn(
                'SELECT `keyword`
                FROM `product_search_keyword`
                WHERE `product_id` = :productId AND language_id = :languageId
                ORDER BY `keyword` ASC',
                [
                    'productId' => Uuid::fromHexToBytes($ids->get('child-name-keyword')),
                    'languageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
                ]
            );

            static::assertContains('parent', $keywords);
            static::assertContains('parent searchable', $keywords);
            static::assertContains('searchable', $keywords);
        } finally {
            $this->restoreParentNameSearch($originalParentNameSearchState);
            $searchKeywordUpdater->reset();
        }
    }

    public function testItSkipsKeywordGenerationForNotUsedLanguages(): void
    {
        $ids = new IdsCollection();
        $esLocale = $this->getLocaleIdByIsoCode('es-ES');

        $languageRepo = static::getContainer()->get('language.repository');
        $languageRepo->create([
            [
                'id' => $ids->get('language'),
                'name' => 'Español',
                'localeId' => $esLocale,
                'active' => true,
                'translationCodeId' => $esLocale,
            ],
        ], Context::createDefaultContext());

        $this->productRepository->create(
            [
                (new ProductBuilder($ids, '1000'))
                    ->price(10)
                    ->name('Test product')
                    ->translation($ids->get('language'), 'name', 'Test produkt')
                    ->build(),
            ],
            Context::createDefaultContext()
        );

        $this->assertKeywords(
            $ids->get('1000'),
            Defaults::LANGUAGE_SYSTEM,
            [
                '1000', // productNumber
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ]
        );
        $this->assertKeywords($ids->get('1000'), $ids->get('language'), []);
    }

    public function testLongKeywordsCanBeWrittenThroughDal(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $keyword = str_repeat('ä', 499) . 'b';

        $this->productRepository->create([
            (new ProductBuilder($ids, 'product'))->price(10)->name('Product')->build(),
        ], $context);

        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);

        static::getContainer()->get('product_search_keyword.repository')->create([[
            'id' => $ids->get('keyword'),
            'productId' => $ids->get('product'),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'keyword' => $keyword,
            'ranking' => 100,
        ]], $context);

        static::getContainer()->get('product_keyword_dictionary.repository')->create([[
            'id' => $ids->get('dictionary'),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'keyword' => $keyword,
        ]], $context);

        static::assertSame($keyword, $this->connection->fetchOne('SELECT keyword FROM product_search_keyword WHERE id = ?', [Uuid::fromHexToBytes($ids->get('keyword'))]));
        $dictionary = static::getContainer()->get('product_keyword_dictionary.repository')->search(new Criteria([['id' => $ids->get('dictionary'), 'languageId' => Defaults::LANGUAGE_SYSTEM]]), $context)->getEntities()->first();
        static::assertNotNull($dictionary);
        static::assertSame($keyword, $dictionary->get('keyword'));
        static::assertSame('b' . str_repeat('ä', 499), $dictionary->get('reversed'));
    }

    public function testReindexUsesFallbackAfterTranslationIsDeleted(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $productId = $ids->get('product');

        $this->connection->executeStatement('UPDATE product_search_config_field SET searchable = 0 WHERE field <> ?', ['name']);
        $germanId = $this->getDeDeLanguageId();
        $this->productRepository->create([
            (new ProductBuilder($ids, 'product'))->price(10)->name('English name')->translation($germanId, 'name', 'Deutscher name')->build(),
        ], $context);

        $updater = static::getContainer()->get(SearchKeywordUpdater::class);
        $updater->reset();
        $updater->update([$productId], $context);
        $this->assertKeywords($productId, $germanId, ['deutscher', 'deutscher name', 'name']);

        $translationRepository = static::getContainer()->get('product_translation.repository');
        $translationRepository->delete([[
            'productId' => $productId,
            'productVersionId' => Defaults::LIVE_VERSION,
            'languageId' => $germanId,
        ]], $context);

        $updater->update([$productId], $context);
        $this->assertKeywords($productId, $germanId, ['english', 'english name', 'name']);
    }

    public function testReindexAfterProductDeletionLeavesNoKeywords(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $productId = $ids->get('product');

        $this->productRepository->create([
            (new ProductBuilder($ids, 'product'))->price(10)->name('Deleted product')->build(),
        ], $context);

        $updater = static::getContainer()->get(SearchKeywordUpdater::class);
        $updater->update([$productId], $context);
        static::assertGreaterThan(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product_search_keyword WHERE product_id = ?', [Uuid::fromHexToBytes($productId)]));

        $this->productRepository->delete([['id' => $productId]], $context);
        static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product_search_keyword WHERE product_id = ?', [Uuid::fromHexToBytes($productId)]));

        $updater->update([$productId], $context);
        static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product_search_keyword WHERE product_id = ?', [Uuid::fromHexToBytes($productId)]));
    }

    /**
     * Regression test for #13330: a sales channel language (de-CH) that inherits from a parent
     * language (de-DE) which is itself not assigned to any sales channel. Products that only have a
     * translation in the parent language were missing from product_search_keyword for the inheriting
     * language, so they could not be found in the storefront search.
     */
    public function testItGeneratesKeywordsForLanguageInheritingFromUnindexedParent(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $deDeId = $this->getDeDeLanguageId();

        $analyzer = static::getContainer()->get(ProductSearchKeywordAnalyzer::class);
        static::assertInstanceOf(ProductSearchKeywordAnalyzer::class, $analyzer);

        // Create de-CH inheriting from de-DE
        $languageRepository = static::getContainer()->get('language.repository');
        static::assertInstanceOf(EntityRepository::class, $languageRepository);
        $languageRepository->create([
            [
                'id' => $ids->get('de-CH'),
                'name' => 'German (Switzerland)',
                'localeId' => $this->getLocaleIdByIsoCode('de-CH'),
                'parentId' => $deDeId,
                'active' => true,
            ],
        ], $context);

        // Make de-CH a sales channel language and remove de-DE from sales channels, so the parent
        // language (de-DE) is never indexed on its own and cannot provide carried-over keywords.
        $this->salesChannelLanguageRepository->create([
            ['salesChannelId' => TestDefaults::SALES_CHANNEL, 'languageId' => $ids->get('de-CH')],
        ], $context);

        /** @var Criteria<array<string, string>> $deDeSalesChannelLanguageCriteria */
        $deDeSalesChannelLanguageCriteria = new Criteria();
        $deDeSalesChannelLanguageCriteria->addFilter(new EqualsFilter('languageId', $deDeId));
        $deDeSalesChannelLanguageIds = $this->salesChannelLanguageRepository->searchIds($deDeSalesChannelLanguageCriteria, $context)->getIds();
        $this->salesChannelLanguageRepository->delete($deDeSalesChannelLanguageIds, $context);

        // Only search the plain translated product fields. This removes the association based
        // "manufacturerId IS NULL" branch in buildCriteria() (added for a different edge case), so the
        // product is only fetched when the translation language filter matches the inheritance chain.
        $this->connection->executeStatement(
            'UPDATE product_search_config_field SET searchable = 0 WHERE field = \'manufacturer.name\''
        );

        // Product only has a de-DE translation besides the required system default name. Indexing is
        // left enabled so the product is fully indexed, which the inheritance-aware fetch relies on.
        $this->productRepository->create([
            (new ProductBuilder($ids, '1000'))
                ->price(10)
                ->name('Test product')
                ->translation($deDeId, 'name', 'Test produkt')
                ->build(),
        ], $context);

        $searchKeywordUpdater = new SearchKeywordUpdater(
            $this->connection,
            new ProductIndexingLanguageLoader($languageRepository),
            $this->productRepository,
            $analyzer,
            new MockClock()
        );
        $searchKeywordUpdater->reset();
        $searchKeywordUpdater->update([$ids->get('1000')], Context::createDefaultContext());

        // de-CH inherits the de-DE translation, so its keywords must be derived from "Test produkt".
        $this->assertKeywords($ids->get('1000'), $ids->get('de-CH'), [
            '1000', // productNumber
            'produkt', // part of inherited de-DE name
            'test', // part of inherited de-DE name
            'test produkt', // inherited de-DE name
        ]);
    }

    /**
     * @return iterable<string, array<int, mixed>>
     */
    public static function productKeywordProvider(): iterable
    {
        $idsCollection = new IdsCollection();

        yield 'translated product name creates language specific keywords' => [
            (new ProductBuilder($idsCollection, '1000'))
                ->price(10)
                ->name('Test product')
                ->translation('de-DE', 'name', 'Test produkt')
                ->build(),
            $idsCollection,
            [
                '1000', // productNumber
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ],
            [
                '1000', // productNumber
                'produkt', // part of name
                'test', // part of name
                'test produkt', // product name
            ],
        ];
        yield 'missing translation falls back to parent language keywords' => [
            (new ProductBuilder($idsCollection, '1000'))
                ->price(10)
                ->name('Test product')
                ->build(),
            $idsCollection,
            [
                '1000', // productNumber
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ],
            [
                '1000', // productNumber
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ],
        ];
        yield 'translated manufacturer name creates language specific keywords' => [
            (new ProductBuilder($idsCollection, '1000'))
                ->price(10)
                ->name('Test product')
                ->manufacturer('manufacturer', ['de-DE' => ['name' => 'Hersteller']])
                ->build(),
            $idsCollection,
            [
                '1000', // productNumber
                'manufacturer', // manufacturer name
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ],
            [
                '1000', // productNumber
                'Hersteller', // manufacturer name
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ],
        ];
        yield 'variant inherits translated product name from parent' => [
            (new ProductBuilder($idsCollection, '1001'))
                ->name('Test product')
                ->translation('de-DE', 'name', 'Test produkt')
                ->price(5)
                ->variant(
                    (new ProductBuilder($idsCollection, '1000'))
                        ->price(10)
                        ->name(null)
                        ->build()
                )
                ->build(),
            $idsCollection,
            [
                '1000', // productNumber
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ],
            [
                '1000', // productNumber
                'produkt', // part of name
                'test', // part of name
                'test produkt', // product name
            ],
            ['1001'],
        ];
        yield 'variant inherits translated manufacturer name from parent' => [
            (new ProductBuilder($idsCollection, '1001'))
                ->name('Test product')
                ->manufacturer('manufacturer', ['de-DE' => ['name' => 'Hersteller']])
                ->price(5)
                ->variant(
                    (new ProductBuilder($idsCollection, '1000'))
                        ->price(10)
                        ->name(null)
                        ->build()
                )
                ->build(),
            $idsCollection,
            [
                '1000', // productNumber
                'manufacturer', // manufacturer name
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ],
            [
                '1000', // productNumber
                'Hersteller', // manufacturer name
                'product', // part of name
                'test', // part of name
                'test product', // product name
            ],
            ['1001'],
        ];
    }

    public function testGetConfigFieldsFiltersCustomFieldsBySearchable(): void
    {
        $customFieldName = 'searchable_field';
        $this->createCustomFieldWithSearchConfig($customFieldName, active: true, searchable: true);

        $configFields = $this->queryConfigFieldsDirectly();
        $customFieldFields = array_filter($configFields, static fn (array $field): bool => str_starts_with($field['field'] ?? '', 'customFields.' . $customFieldName));
        static::assertCount(1, $customFieldFields);

        $includedField = reset($customFieldFields);
        static::assertSame('customFields.' . $customFieldName, $includedField['field']);
    }

    private function sessionInsertCount(): int
    {
        return (int) $this->connection->fetchAllKeyValue('SHOW SESSION STATUS LIKE \'Com_insert\'')['Com_insert'];
    }

    private function createUpdaterWithKeywords(AnalyzedKeywordCollection $keywords): SearchKeywordUpdater
    {
        $analyzer = static::createStub(ProductSearchKeywordAnalyzerInterface::class);
        $analyzer->method('analyze')->willReturnCallback(
            static fn (ProductEntity $product, Context $context): AnalyzedKeywordCollection => $context->getLanguageId() === Defaults::LANGUAGE_SYSTEM ? $keywords : new AnalyzedKeywordCollection()
        );

        return new SearchKeywordUpdater(
            $this->connection,
            new ProductIndexingLanguageLoader(static::getContainer()->get('language.repository')),
            $this->productRepository,
            $analyzer,
            new MockClock()
        );
    }

    /**
     * @param string[] $expectedKeywords
     */
    private function assertKeywords(string $productId, string $languageId, array $expectedKeywords): void
    {
        $keywords = $this->connection->fetchFirstColumn(
            'SELECT `keyword`
            FROM `product_search_keyword`
            WHERE `product_id` = :productId AND language_id = :languageId
            ORDER BY `keyword` ASC',
            [
                'productId' => Uuid::fromHexToBytes($productId),
                'languageId' => Uuid::fromHexToBytes($languageId),
            ]
        );

        static::assertEquals($expectedKeywords, $keywords, 'no match: ' . print_r($keywords, true));
    }

    private function assertLanguageHasNoKeywords(string $languageId): void
    {
        $keywords = $this->connection->fetchFirstColumn(
            'SELECT `keyword`
            FROM `product_search_keyword`
            WHERE language_id = :languageId
            ORDER BY `keyword` ASC',
            [
                'languageId' => Uuid::fromHexToBytes($languageId),
            ]
        );

        static::assertCount(0, $keywords);
    }

    /**
     * @param string[] $expectedKeywords
     */
    private function assertDictionary(string $languageId, array $expectedKeywords): void
    {
        $dictionary = $this->connection->fetchFirstColumn(
            'SELECT `keyword`
            FROM `product_keyword_dictionary`
            WHERE language_id = :languageId
            ORDER BY `keyword` ASC',
            [
                'languageId' => Uuid::fromHexToBytes($languageId),
            ]
        );

        static::assertSame($expectedKeywords, $dictionary);
    }

    private function assertLanguageHasNoDictionary(string $languageId): void
    {
        $dictionary = $this->connection->fetchFirstColumn(
            'SELECT `keyword`
            FROM `product_keyword_dictionary`
            WHERE language_id = :languageId
            ORDER BY `keyword` ASC',
            [
                'languageId' => Uuid::fromHexToBytes($languageId),
            ]
        );

        static::assertCount(0, $dictionary);
    }

    private function getLocaleIdByIsoCode(string $iso): string
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('code', $iso));

        $firstId = static::getContainer()->get('locale.repository')
            ->searchIds($criteria, Context::createDefaultContext())
            ->firstId();

        static::assertIsString($firstId);

        return $firstId;
    }

    private function createCustomFieldWithSearchConfig(string $fieldName, bool $active = true, bool $searchable = true): string
    {
        $customFieldSetId = Uuid::randomHex();
        $this->connection->executeStatement(
            'INSERT INTO custom_field_set (id, name, config, active, created_at)
            VALUES (:id, :name, :config, 1, NOW())',
            [
                'id' => Uuid::fromHexToBytes($customFieldSetId),
                'name' => 'test_set',
                'config' => json_encode([]),
            ]
        );

        $this->connection->executeStatement(
            'INSERT INTO custom_field_set_relation (id, set_id, entity_name, created_at)
            VALUES (:id, :setId, :entityName, NOW())',
            [
                'id' => Uuid::randomBytes(),
                'setId' => Uuid::fromHexToBytes($customFieldSetId),
                'entityName' => 'product',
            ]
        );

        $customFieldId = Uuid::randomHex();
        $this->connection->executeStatement(
            'INSERT INTO custom_field (id, name, type, config, active, set_id, created_at, include_in_search)
            VALUES (:id, :name, :type, :config, :active, :setId, NOW(), :includeInSearch)',
            [
                'id' => Uuid::fromHexToBytes($customFieldId),
                'name' => $fieldName,
                'type' => 'text',
                'config' => json_encode([]),
                'active' => $active ? 1 : 0,
                'setId' => Uuid::fromHexToBytes($customFieldSetId),
                'includeInSearch' => $searchable ? 1 : 0,
            ]
        );

        $searchConfigId = $this->connection->fetchOne(
            'SELECT id FROM product_search_config WHERE language_id = :languageId',
            ['languageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
        );

        $this->connection->executeStatement(
            'INSERT INTO product_search_config_field (id, product_search_config_id, field, searchable, tokenize, ranking, custom_field_id, created_at)
            VALUES (:id, :configId, :field, 1, 0, 1000, :customFieldId, NOW())',
            [
                'id' => Uuid::randomBytes(),
                'configId' => $searchConfigId,
                'field' => 'customFields.' . $fieldName,
                'customFieldId' => Uuid::fromHexToBytes($customFieldId),
            ]
        );

        return $customFieldId;
    }

    /**
     * @return array<string, string>
     */
    private function enableParentNameSearch(): array
    {
        /** @var array<string, string> $originalState */
        $originalState = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), searchable FROM product_search_config_field WHERE field = :field',
            ['field' => 'parent.name']
        );

        (new Migration1775460999AddParentNameToProductSearchConfig())->update($this->connection);

        $this->connection->executeStatement(
            'UPDATE product_search_config_field SET searchable = 1 WHERE field = :field',
            ['field' => 'parent.name']
        );

        return $originalState;
    }

    /**
     * @param array<string, string> $originalState
     */
    private function restoreParentNameSearch(array $originalState): void
    {
        $parentNameConfigIds = array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                'SELECT LOWER(HEX(id)) FROM product_search_config_field WHERE field = :field',
                ['field' => 'parent.name']
            )
        );

        $addedConfigIds = array_values(array_diff($parentNameConfigIds, array_keys($originalState)));
        if ($addedConfigIds !== []) {
            $this->connection->executeStatement(
                'DELETE FROM product_search_config_field WHERE id IN (:ids)',
                ['ids' => Uuid::fromHexToBytesList($addedConfigIds)],
                ['ids' => ArrayParameterType::BINARY]
            );
        }

        foreach ($originalState as $id => $searchable) {
            $this->connection->executeStatement(
                'UPDATE product_search_config_field SET searchable = :searchable WHERE id = :id',
                [
                    'id' => Uuid::fromHexToBytes($id),
                    'searchable' => (int) $searchable,
                ]
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function queryConfigFieldsDirectly(): array
    {
        $query = $this->connection->createQueryBuilder();
        $query->select('configField.field', 'configField.tokenize', 'configField.ranking', 'LOWER(HEX(config.language_id)) as language_id');
        $query->from('product_search_config', 'config');
        $query->join('config', 'product_search_config_field', 'configField', 'config.id = configField.product_search_config_id');
        $query->andWhere('config.language_id IN (:languageIds)');
        $query->andWhere('configField.searchable = 1');

        $query->setParameter('languageIds', Uuid::fromHexToBytesList([Defaults::LANGUAGE_SYSTEM]), ArrayParameterType::BINARY);

        return $query->executeQuery()->fetchAllAssociative();
    }
}
