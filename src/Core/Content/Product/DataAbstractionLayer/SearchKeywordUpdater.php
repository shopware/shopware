<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Content\Product\Aggregate\ProductKeywordDictionary\ProductKeywordDictionaryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductSearchKeyword\ProductSearchKeywordDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchKeywordAnalyzerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NandFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @phpstan-type ConfigField array{field: string, tokenize: '1'|'0', ranking: numeric-string, language_id: string}
 */
#[Package('framework')]
class SearchKeywordUpdater implements ResetInterface
{
    private const BATCH_SIZE = 500;

    /**
     * @var array<string, array<int, ConfigField>>
     */
    private array $config = [];

    /**
     * @internal
     *
     * @param EntityRepository<LanguageCollection> $languageRepository
     * @param EntityRepository<ProductCollection> $productRepository
     * @param positive-int $indexingBatchSize
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $languageRepository,
        private readonly EntityRepository $productRepository,
        private readonly ProductSearchKeywordAnalyzerInterface $analyzer,
        private readonly ClockInterface $clock,
        private readonly bool $searchKeywordIndexingEnabled = true,
        private readonly int $indexingBatchSize = ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE,
    ) {
    }

    /**
     * @param array<string> $ids
     */
    public function update(array $ids, Context $context): void
    {
        if (!$this->searchKeywordIndexingEnabled) {
            return;
        }

        if ($ids === []) {
            return;
        }

        $criteria = new Criteria();
        $criteria->addFilter(new NandFilter([new EqualsFilter('salesChannels.id', null)]));
        $languages = $this->languageRepository->search($criteria, Context::createDefaultContext())->getEntities();

        $languages = $this->sortLanguages($languages);

        $products = [];
        foreach ($languages as $language) {
            $languageContext = new Context(
                new SystemSource(),
                [],
                Defaults::CURRENCY,
                array_values(array_filter([$language->getId(), $language->getParentId(), Defaults::LANGUAGE_SYSTEM])),
                $context->getVersionId()
            );

            $existingProducts = $products[$language->getParentId() ?? Defaults::LANGUAGE_SYSTEM] ?? [];

            $products[$language->getId()] = $this->updateLanguage($ids, $languageContext, $existingProducts);
        }
    }

    public function reset(): void
    {
        $this->config = [];
    }

    /**
     * @param array<string> $ids
     * @param ProductEntity[] $existingProducts
     *
     * @return ProductEntity[]
     */
    private function updateLanguage(array $ids, Context $context, array $existingProducts): array
    {
        $configFields = $this->getConfigFields($context->getLanguageId());

        $versionId = Uuid::fromHexToBytes($context->getVersionId());
        $languageId = Uuid::fromHexToBytes($context->getLanguageId());

        $now = $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $context->setConsiderInheritance(true);
        $criteria = new Criteria();
        $this->buildCriteria(array_column($configFields, 'field'), $criteria, $context);

        foreach (array_chunk($ids, $this->indexingBatchSize) as $chunk) {
            $criteria->setIds($chunk);
            $products = $this->productRepository->search($criteria, $context);
            foreach ($products->getEntities() as $product) {
                // overwrite fetched products if translations for that product exists
                // otherwise we use the already fetched product from the parent language
                $existingProducts[$product->getId()] = $product;
            }
        }

        $this->assignParentProducts($existingProducts, $configFields, $context);

        $stored = $this->fetchStoredKeywords(array_keys($existingProducts), $languageId, $versionId);
        $analyzedByProductId = [];
        $analyzedKeywordPool = [];

        foreach ($existingProducts as $product) {
            $analyzed = $this->analyzer->analyze($product, $context, $configFields);

            $analyzedKeywords = [];
            foreach ($analyzed as $keyword) {
                $analyzedKeywords[$keyword->getKeyword()] = $keyword->getRanking();
            }

            // collected for every product, also the ones skipped below: a keyword needs its
            // dictionary row regardless of whether the product's own rows are up to date
            $analyzedKeywordPool += $analyzedKeywords;
            $analyzedByProductId[$product->getId()] = $analyzedKeywords;
        }

        $changes = $this->diffKeywords($analyzedByProductId, $stored);
        if ($changes !== []) {
            // Serialize complete replacements, then recheck the rows another worker may have changed.
            RetryableTransaction::retryable($this->connection, function () use ($changes, $languageId, $versionId, $now): void {
                $lockedIds = $this->lockProducts(array_keys($changes), $versionId);
                $rewrite = $this->diffKeywords(
                    array_intersect_key($changes, array_flip($lockedIds)),
                    $this->fetchStoredKeywords($lockedIds, $languageId, $versionId)
                );

                $keywords = [];
                foreach ($rewrite as $productId => $analyzedKeywords) {
                    $productId = Uuid::fromHexToBytes($productId);
                    foreach ($analyzedKeywords as $keyword => $ranking) {
                        $keywords[] = [
                            'id' => Hasher::hashBinary($productId . $versionId . $languageId . $keyword, 'md5'),
                            'version_id' => $versionId,
                            'product_version_id' => $versionId,
                            'language_id' => $languageId,
                            'product_id' => $productId,
                            'keyword' => (string) $keyword,
                            'ranking' => $ranking,
                            'created_at' => $now,
                        ];
                    }
                }

                $this->deleteKeywords(array_values(Uuid::fromHexToBytesList(array_keys($rewrite))), $languageId, $versionId);
                $this->insertKeywords($keywords);
            });
        }

        // The dictionary is part of what a rebuild used to write, so it is part of what has to be
        // compared: only the rows that are actually absent are written, which also repairs a
        // dictionary that was emptied out of band (migrations do exactly that and then reindex).
        $missingKeywords = $this->fetchMissingDictionaryKeywords(
            array_map(strval(...), array_keys($analyzedKeywordPool)),
            $languageId
        );

        $dictionary = [];
        foreach ($missingKeywords as $missingKeyword) {
            $dictionary[$missingKeyword] = [
                'id' => Uuid::randomBytes(),
                'language_id' => $languageId,
                'keyword' => $missingKeyword,
            ];
        }

        $this->insertDictionary($dictionary);

        return $existingProducts;
    }

    /**
     * @param array<string, array<int|string, float>> $analyzed
     * @param array<string, list<array{keyword: string, ranking: float|string}>> $stored
     *
     * @return array<string, array<int|string, float>>
     */
    private function diffKeywords(array $analyzed, array $stored): array
    {
        $changes = [];
        foreach ($analyzed as $productId => $keywords) {
            $storedRows = $stored[$productId] ?? [];
            $storedKeywords = [];
            foreach ($storedRows as $row) {
                $storedKeywords[$row['keyword']] = (float) $row['ranking'];
            }

            ksort($storedKeywords);
            ksort($keywords);

            if ($storedKeywords !== $keywords || \count($storedRows) !== \count($keywords)) {
                $changes[$productId] = $keywords;
            }
        }

        return $changes;
    }

    /**
     * @param list<string> $productIds
     *
     * @return array<string, list<array{keyword: string, ranking: float|string}>>
     */
    private function fetchStoredKeywords(array $productIds, string $languageId, string $versionId): array
    {
        if ($productIds === []) {
            return [];
        }

        /** @var list<array{product_id: string, keyword: string, ranking: float|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(product_id)) as product_id, keyword, ranking FROM product_search_keyword WHERE language_id = :languageId AND product_id IN (:productIds) AND product_version_id = :version',
            ['languageId' => $languageId, 'productIds' => Uuid::fromHexToBytesList($productIds), 'version' => $versionId],
            ['productIds' => ArrayParameterType::BINARY]
        );

        $stored = [];
        foreach ($rows as $row) {
            $stored[$row['product_id']][] = ['keyword' => $row['keyword'], 'ranking' => $row['ranking']];
        }

        return $stored;
    }

    /**
     * @param list<string> $productIds
     *
     * @return list<string>
     */
    private function lockProducts(array $productIds, string $versionId): array
    {
        $ids = Uuid::fromHexToBytesList($productIds);
        sort($ids);

        $locked = [];
        foreach (array_chunk($ids, $this->indexingBatchSize) as $chunk) {
            $locked = [...$locked, ...array_keys($this->connection->fetchAllKeyValue(
                'SELECT LOWER(HEX(id)), id FROM product WHERE id IN (:ids) AND version_id = :version ORDER BY id FOR UPDATE',
                ['ids' => $chunk, 'version' => $versionId],
                ['ids' => ArrayParameterType::BINARY]
            ))];
        }

        return $locked;
    }

    /**
     * @param list<string> $keywords
     *
     * @return list<string>
     */
    private function fetchMissingDictionaryKeywords(array $keywords, string $languageId): array
    {
        if ($keywords === []) {
            return [];
        }

        return $this->connection->fetchFirstColumn(
            <<<'SQL'
            SELECT DISTINCT candidate.term
            FROM JSON_TABLE(:terms, '$[*]' COLUMNS (
                term VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$'
            )) AS candidate
            WHERE NOT EXISTS (
                SELECT 1 FROM product_keyword_dictionary d
                WHERE d.language_id = :language AND d.keyword = candidate.term
            )
            ORDER BY candidate.term
            SQL,
            ['terms' => json_encode($keywords, \JSON_THROW_ON_ERROR), 'language' => $languageId],
        );
    }

    /**
     * Products whose keywords changed are rewritten as a whole, so their stored rows are removed in
     * a single statement instead of one per product.
     *
     * @param list<string> $productIds
     */
    private function deleteKeywords(array $productIds, string $languageId, string $versionId): void
    {
        if ($productIds === []) {
            return;
        }

        RetryableQuery::retryable($this->connection, function () use ($productIds, $languageId, $versionId): void {
            $this->connection->executeStatement(
                'DELETE FROM product_search_keyword WHERE product_id IN (:ids) AND language_id = :languageId AND product_version_id = :versionId',
                [
                    'ids' => $productIds,
                    'languageId' => $languageId,
                    'versionId' => $versionId,
                ],
                [
                    'ids' => ArrayParameterType::BINARY,
                ]
            );
        });
    }

    /**
     * @param list<array{id: string, version_id: string, product_version_id: string, language_id: string, product_id: string, keyword: string, ranking: float, created_at: string}> $keywords
     */
    private function insertKeywords(array $keywords): void
    {
        $queue = new MultiInsertQueryQueue($this->connection, self::BATCH_SIZE, ignoreErrors: true);
        foreach ($keywords as $insert) {
            $queue->addInsert(ProductSearchKeywordDefinition::ENTITY_NAME, $insert);
        }
        $queue->execute();
    }

    /**
     * @param array<string, array{id: string, language_id: string, keyword: string}> $dictionary
     */
    private function insertDictionary(array $dictionary): void
    {
        $queue = new MultiInsertQueryQueue($this->connection, self::BATCH_SIZE, ignoreErrors: true);

        foreach ($dictionary as $insert) {
            $queue->addInsert(ProductKeywordDictionaryDefinition::ENTITY_NAME, $insert);
        }
        $queue->execute();
    }

    /**
     * @param list<string> $accessors
     */
    private function buildCriteria(array $accessors, Criteria $criteria, Context $context): void
    {
        $definition = $this->productRepository->getDefinition();

        // Filter for products that have translations anywhere in the language inheritance chain
        // (current language, its parent and the system default). A sales channel language may
        // inherit from a parent language that is not itself indexed (e.g. de-CH inheriting de-DE),
        // in which case the carried-over keywords of the parent language are not available and the
        // product must be fetched here so its inherited translation can be indexed.
        $filters = [
            new EqualsAnyFilter('translations.languageId', $context->getLanguageIdChain()),
            new EqualsAnyFilter('parent.translations.languageId', $context->getLanguageIdChain()),
        ];

        foreach ($accessors as $accessor) {
            $fields = EntityDefinitionQueryHelper::getFieldsOfAccessor($definition, $accessor);

            $fields = array_filter($fields, static fn (Field $field): bool => $field instanceof AssociationField);

            if ($fields === []) {
                continue;
            }

            $lastAssociationField = $fields[\count($fields) - 1];

            $path = array_map(static fn (Field $field): string => $field->getPropertyName(), $fields);

            $association = implode('.', $path);
            if ($association === 'parent') {
                // Product parent associations cannot be loaded inline and must be fetched separately.
                continue;
            }

            if ($criteria->hasAssociation($association)) {
                continue;
            }

            $criteria->addAssociation($association);

            $translationField = $lastAssociationField->getReferenceDefinition()->getTranslationField();
            if (!$translationField) {
                continue;
            }

            // filter the associations that have no translations in given language,
            // as we automatically use the parent languages keywords for those
            // Also include products where the association is NULL (not assigned)
            $translationLanguageAccessor = \sprintf(
                '%s.%s.languageId',
                $association,
                $translationField->getPropertyName()
            );

            // Check if FK field exists (e.g., 'manufacturerId' for 'manufacturer')
            $foreignKeyField = $association . 'Id';
            $fkField = EntityDefinitionQueryHelper::getField($foreignKeyField, $definition, $definition->getEntityName());

            if (!$fkField instanceof FkField) {
                $filters[] = new EqualsFilter($translationLanguageAccessor, $context->getLanguageId());
                continue;
            }

            $filters[] = new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter($foreignKeyField, null),
                new EqualsFilter($translationLanguageAccessor, $context->getLanguageId()),
            ]);
        }

        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, $filters));
    }

    /**
     * @param array<string, ProductEntity> $existingProducts
     * @param array<int, ConfigField> $configFields
     */
    private function assignParentProducts(array $existingProducts, array $configFields, Context $context): void
    {
        if (!\in_array('parent.name', array_column($configFields, 'field'), true)) {
            return;
        }

        /** @var array<string, list<ProductEntity>> $productsByParentId */
        $productsByParentId = [];
        foreach ($existingProducts as $product) {
            $parentId = $product->getParentId();
            if ($parentId === null) {
                continue;
            }

            $productsByParentId[$parentId][] = $product;
        }

        $this->hydrateParentProducts($productsByParentId, $context);
    }

    /**
     * @param array<string, list<ProductEntity>> $productsByParentId
     */
    private function hydrateParentProducts(array $productsByParentId, Context $context): void
    {
        if ($productsByParentId === []) {
            return;
        }

        $criteria = new Criteria();
        $criteria->addFields(['name']);

        foreach (array_chunk(array_keys($productsByParentId), $this->indexingBatchSize) as $chunk) {
            $criteria->setIds($chunk);
            $parentProducts = $this->productRepository->search($criteria, $context);
            foreach ($parentProducts->getEntities() as $parent) {
                $parentProduct = new ProductEntity();
                $parentProduct->setId($parent->getId());
                $parentProduct->setTranslated($parent->getTranslated());

                $name = $parent->get('name');
                $parentProduct->setName(\is_string($name) ? $name : null);

                foreach ($productsByParentId[$parentProduct->getId()] ?? [] as $product) {
                    $product->setParent($parentProduct);
                }
            }
        }
    }

    /**
     * @return array<int, ConfigField>
     */
    private function getConfigFields(string $languageId): array
    {
        if (isset($this->config[$languageId])) {
            return $this->config[$languageId];
        }

        $query = $this->connection->createQueryBuilder();
        $query->select('configField.field', 'configField.tokenize', 'configField.ranking', 'LOWER(HEX(config.language_id)) as language_id');
        $query->from('product_search_config', 'config');
        $query->join('config', 'product_search_config_field', 'configField', 'config.id = configField.product_search_config_id');
        $query->andWhere('config.language_id IN (:languageIds)');
        $query->andWhere('configField.searchable = 1');

        $query->setParameter('languageIds', Uuid::fromHexToBytesList([$languageId, Defaults::LANGUAGE_SYSTEM]), ArrayParameterType::BINARY);

        /** @var list<ConfigField> $all */
        $all = $query->executeQuery()->fetchAllAssociative();

        $fields = array_filter($all, static fn (array $field): bool => $field['language_id'] === $languageId);

        if ($fields !== []) {
            $this->config[$languageId] = $fields;

            return $fields;
        }

        $fields = array_filter($all, static fn (array $field): bool => $field['language_id'] === Defaults::LANGUAGE_SYSTEM);
        $this->config[$languageId] = $fields;

        return $fields;
    }

    /**
     * Sort languages so default language comes first, then languages that don't inherit and last inherited languages
     *
     * @return LanguageEntity[]
     */
    private function sortLanguages(LanguageCollection $languages): array
    {
        $defaultLanguage = $languages->get(Defaults::LANGUAGE_SYSTEM);
        $languages->remove(Defaults::LANGUAGE_SYSTEM);

        return array_filter(array_merge(
            [$defaultLanguage],
            $languages->filterByProperty('parentId', null)->getElements(),
            $languages->filter(static fn (LanguageEntity $language): bool => $language->getParentId() !== null)->getElements()
        ));
    }
}
