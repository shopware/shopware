<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductException;
use Shopware\Core\Content\ProductStream\Aggregate\ProductStreamFilter\ProductStreamFilterDefinition;
use Shopware\Core\Content\ProductStream\DataAbstractionLayer\ProductStreamWriteResultHelper;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\RepositoryIterator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\UnmappedFieldException as DeprecatedUnmappedFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\FetchModeHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\SearchRequestException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\UnmappedFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexer;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\ManyToManyIdFieldUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\QueryStringParser;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Messenger\MessageBusInterface;

#[Package('framework')]
class ProductStreamUpdater extends AbstractProductStreamUpdater
{
    public const INDEXER_NAME = 'product_stream_mapping.indexer';

    private const SEARCH_PAGE_SIZE = 50000;

    private readonly int $searchPageSize;

    /**
     * @internal
     *
     * @param EntityRepository<ProductCollection> $repository
     * @param EntityRepository<LanguageCollection> $languageRepository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ProductDefinition $productDefinition,
        private readonly EntityRepository $repository,
        private readonly MessageBusInterface $messageBus,
        private readonly ManyToManyIdFieldUpdater $manyToManyIdFieldUpdater,
        private readonly EntityRepository $languageRepository,
        private readonly bool $indexingEnabled,
        ?ParameterBagInterface $parameterBag = null,
    ) {
        $maxResultWindow = self::SEARCH_PAGE_SIZE;
        if ($parameterBag?->has('elasticsearch.enabled') && $parameterBag->get('elasticsearch.enabled')) {
            $maxResultWindow = (int) $parameterBag->get('elasticsearch.index_settings.max_result_window');
        }

        if ($maxResultWindow < 1) {
            throw ProductException::invalidStreamResultWindow($maxResultWindow);
        }

        $this->searchPageSize = min(self::SEARCH_PAGE_SIZE, $maxResultWindow);
    }

    public function getName(): string
    {
        return self::INDEXER_NAME;
    }

    public function iterate(?array $offset): ?EntityIndexingMessage
    {
        // in full index, the product indexer will call the `updateProducts` method
        return null;
    }

    public function handle(EntityIndexingMessage $message): void
    {
        if (!$message instanceof ProductStreamMappingIndexingMessage) {
            return;
        }

        $streamId = $message->getData();
        if (!\is_string($streamId)) {
            return;
        }

        /** @var array{invalid: int|string, api_filter: string|null}|false $stream */
        $stream = $this->connection->fetchAssociative(
            'SELECT invalid, api_filter FROM product_stream WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($streamId)]
        );
        // the stream is gone, its mappings went with it through the foreign key
        if ($stream === false) {
            return;
        }

        // an invalid stream, or one left without filters, has nothing to match against
        $criteria = null;
        if ((int) $stream['invalid'] === 0 && $stream['api_filter'] !== null) {
            $filter = json_decode((string) $stream['api_filter'], true, 512, \JSON_THROW_ON_ERROR);

            if (\is_array($filter)) {
                $criteria = $this->getCriteria($filter);
            }
        }

        $criteria?->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $binaryStreamId = Uuid::fromHexToBytes($streamId);

        /** @var list<string> $oldMatches */
        $oldMatches = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(product_id)) FROM product_stream_mapping WHERE product_stream_id = :id',
            ['id' => $binaryStreamId],
        );

        if ($criteria === null) {
            // nothing left to match against, so every mapping the stream still holds has to go
            $newMatches = [];
        } else {
            try {
                $newMatches = $this->collectMatchingIdsInLanguageContexts($this->getLanguageContexts($message->getContext()), $criteria);
            } catch (UnmappedFieldException|DeprecatedUnmappedFieldException) {
                // @deprecated tag:v6.8.0 - drop DeprecatedUnmappedFieldException, unmappedField() only returns UnmappedFieldException then
                // invalid filter, remove all mappings
                $newMatches = [];
            }
        }

        $toBeAdded = array_values(array_diff($newMatches, $oldMatches));
        $toBeDeleted = array_values(array_diff($oldMatches, $newMatches));

        if ($toBeAdded !== []) {
            RetryableTransaction::retryable($this->connection, function () use ($toBeAdded, $binaryStreamId): void {
                $this->insertMappings($toBeAdded, $binaryStreamId);
            });
        }

        if ($toBeDeleted !== []) {
            RetryableTransaction::retryable($this->connection, function () use ($toBeDeleted, $binaryStreamId): void {
                $this->connection->executeStatement(
                    'DELETE FROM product_stream_mapping WHERE product_id IN (:ids) AND product_stream_id = :streamId',
                    [
                        'ids' => Uuid::fromHexToBytesList($toBeDeleted),
                        'streamId' => $binaryStreamId,
                    ],
                    ['ids' => ArrayParameterType::BINARY],
                );
            });
        }

        $ids = array_unique([...$toBeAdded, ...$toBeDeleted]);

        foreach (array_chunk($ids, 250) as $chunkedIds) {
            $this->manyToManyIdFieldUpdater->update(
                ProductDefinition::ENTITY_NAME,
                $chunkedIds,
                $message->getContext(),
                'streamIds'
            );
        }
    }

    public function update(EntityWrittenContainerEvent $event): ?EntityIndexingMessage
    {
        if (!$this->indexingEnabled) {
            return null;
        }

        if ($event->getEventByEntityName(ProductStreamFilterDefinition::ENTITY_NAME) === null) {
            return null;
        }

        $ids = ProductStreamWriteResultHelper::getAffectedStreamIds($event);

        if ($ids === []) {
            return null;
        }

        foreach ($ids as $id) {
            $message = new ProductStreamMappingIndexingMessage($id);
            $message->setIndexer($this->getName());
            $this->messageBus->dispatch($message);
        }

        return null;
    }

    /**
     * @param string[] $ids
     */
    public function updateProducts(array $ids, Context $context): void
    {
        if (!$this->indexingEnabled) {
            return;
        }

        $streams = $this->connection->fetchAllAssociative('SELECT id, api_filter FROM product_stream WHERE invalid = 0 AND api_filter IS NOT NULL');

        $languageContexts = $streams === [] ? [] : $this->getLanguageContexts($context);

        /** @var array<string, list<string>> $matchesByStream */
        $matchesByStream = [];

        foreach ($streams as $stream) {
            $filter = json_decode((string) $stream['api_filter'], true, 512, \JSON_THROW_ON_ERROR);
            if (!\is_array($filter) || $filter === []) {
                continue;
            }

            $criteria = $this->getCriteria($filter, $ids);

            if ($criteria === null) {
                continue;
            }

            try {
                $matchedIds = $this->collectMatchingIdsInLanguageContexts($languageContexts, $criteria);
            } catch (UnmappedFieldException|DeprecatedUnmappedFieldException) {
                // @deprecated tag:v6.8.0 - drop DeprecatedUnmappedFieldException, unmappedField() only returns UnmappedFieldException then
                // skip if filter field is not found
                continue;
            }

            $matchesByStream[(string) $stream['id']] = $matchedIds;
        }

        if ($this->diffMappings($ids, $matchesByStream) === ['inserts' => [], 'deletes' => []]) {
            return;
        }

        // deleting and inserting in one transaction keeps readers from seeing a product that is
        // temporarily missing from a stream it still belongs to
        RetryableTransaction::retryable($this->connection, function () use ($ids, $matchesByStream): void {
            $this->lockProducts($ids);

            ['inserts' => $inserts, 'deletes' => $deletes] = $this->diffMappings($ids, $matchesByStream);

            foreach ($deletes as $streamId => $productIds) {
                $this->connection->executeStatement(
                    'DELETE FROM product_stream_mapping WHERE product_id IN (:ids) AND product_stream_id = :streamId',
                    [
                        'ids' => $productIds,
                        'streamId' => (string) $streamId,
                    ],
                    ['ids' => ArrayParameterType::BINARY],
                );
            }

            foreach ($inserts as $streamId => $productIds) {
                $this->insertMappings($productIds, (string) $streamId);
            }
        });
    }

    public function getTotal(): int
    {
        // full index will be done over product indexer
        return 0;
    }

    public function getDecorated(): EntityIndexer
    {
        throw new DecorationPatternException(static::class);
    }

    /**
     * @param string[] $ids
     * @param array<string, list<string>> $matchesByStream
     *
     * @return array{inserts: array<string, list<string>>, deletes: array<string, array<string>>}
     */
    private function diffMappings(array $ids, array $matchesByStream): array
    {
        // Every existing mapping of these products, across all streams: mappings of streams that were
        // not evaluated (invalid, deleted, unparsable filter) have to be removed as well.
        /** @var list<array<string, string>> $result */
        $result = $this->connection->fetchAllAssociative(
            'SELECT product_stream_id, LOWER(HEX(product_id)) as product_id FROM product_stream_mapping WHERE product_id IN (:productIds) AND product_version_id = :version',
            ['productIds' => Uuid::fromHexToBytesList($ids), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['productIds' => ArrayParameterType::BINARY]
        );

        $oldMatches = FetchModeHelper::group(
            $result,
            static fn (array $row): string => (string) $row['product_id']
        );

        $inserts = [];
        $deletes = [];

        foreach ($matchesByStream as $streamId => $matchedIds) {
            $oldMatchesOfStream = $oldMatches[$streamId] ?? [];

            $toBeAdded = array_values(array_diff($matchedIds, $oldMatchesOfStream));
            $toBeDeleted = array_values(array_diff($oldMatchesOfStream, $matchedIds));

            if ($toBeAdded !== []) {
                $inserts[$streamId] = $toBeAdded;
            }

            if ($toBeDeleted !== []) {
                $deletes[$streamId] = Uuid::fromHexToBytesList($toBeDeleted);
            }
        }

        // mappings of streams that were not evaluated no longer apply to any of the products
        foreach (array_keys(array_diff_key($oldMatches, $matchesByStream)) as $obsoleteStreamId) {
            $deletes[$obsoleteStreamId] = Uuid::fromHexToBytesList($ids);
        }

        return ['inserts' => $inserts, 'deletes' => $deletes];
    }

    /**
     * Locks the products before the mapping rows are touched, as a concurrent product delete takes the same
     * locks in that order through its cascade. Sorted ids keep parallel runs in one order.
     *
     * @param string[] $productIds
     */
    private function lockProducts(array $productIds): void
    {
        $ids = Uuid::fromHexToBytesList($productIds);
        sort($ids);

        foreach (array_chunk($ids, 250) as $chunk) {
            $this->connection->executeStatement(
                'SELECT id FROM product WHERE id IN (:ids) AND version_id = :version ORDER BY id FOR UPDATE',
                [
                    'ids' => $chunk,
                    'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                ],
                ['ids' => ArrayParameterType::BINARY],
            );
        }
    }

    /**
     * Selecting from `product` keeps the existence check in the insert, as the ids come from a search that
     * ran before the write, so a product may be deleted by now.
     *
     * @param list<string> $productIds
     */
    private function insertMappings(array $productIds, string $binaryStreamId): void
    {
        foreach (array_chunk($productIds, 250) as $chunk) {
            $this->connection->executeStatement(
                'INSERT IGNORE INTO product_stream_mapping (product_id, product_version_id, product_stream_id)
                 SELECT product.id, product.version_id, :streamId
                 FROM product
                 WHERE product.id IN (:ids) AND product.version_id = :version',
                [
                    'streamId' => $binaryStreamId,
                    'ids' => Uuid::fromHexToBytesList($chunk),
                    'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                ],
                ['ids' => ArrayParameterType::BINARY],
            );
        }
    }

    /**
     * @return list<Context>
     */
    private function getLanguageContexts(Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new NotEqualsFilter('salesChannels.id', null));
        $languages = $this->languageRepository->search($criteria, Context::createDefaultContext())->getEntities();

        return array_values($languages->map(
            fn (LanguageEntity $language): Context => $this->createLanguageContext($context, $language)
        ));
    }

    private function createLanguageContext(Context $context, LanguageEntity $language): Context
    {
        $languageContext = clone $context;
        $languageContext->assign([
            'languageIdChain' => array_values(array_unique(array_filter([$language->getId(), $language->getParentId(), Defaults::LANGUAGE_SYSTEM]))),
        ]);

        return $languageContext;
    }

    /**
     * @param list<Context> $languageContexts
     *
     * @return list<string>
     */
    private function collectMatchingIdsInLanguageContexts(array $languageContexts, Criteria $criteria): array
    {
        /** @var array<string, true> $matches */
        $matches = [];

        if (\count($languageContexts) > 1 && !$this->hasLanguageDependentFilters($criteria)) {
            $languageContexts = [$languageContexts[0]];
        }

        foreach ($languageContexts as $languageContext) {
            $languageMatches = $languageContext->enableInheritance(
                fn (Context $context): array => $this->searchIds($criteria, $context)
            );

            foreach ($languageMatches as $id) {
                $matches[$id] = true;
            }
        }

        return array_keys($matches);
    }

    private function hasLanguageDependentFilters(Criteria $criteria): bool
    {
        try {
            foreach ($criteria->getFilters() as $filter) {
                foreach ($filter->getFields() as $accessor) {
                    $fields = EntityDefinitionQueryHelper::getFieldsOfAccessor($this->productDefinition, $accessor, false);
                    $path = EntityDefinitionQueryHelper::removeExtensionPathSegments($accessor, $this->productDefinition);
                    $segments = explode('.', $path);
                    if ($segments[0] === ProductDefinition::ENTITY_NAME) {
                        array_shift($segments);
                    }
                    // An unresolved segment may use a custom accessor. Preserve the per-language search.
                    if (\count($fields) !== \count($segments)) {
                        return true;
                    }
                    foreach ($fields as $field) {
                        if ($field instanceof TranslatedField) {
                            return true;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // Let the searcher resolve extension fields or report the original error.
            return true;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function searchIds(Criteria $criteria, Context $context): array
    {
        if (!$criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE)) {
            return $this->repository->searchIds($criteria, $context)->getIds();
        }

        $iterator = new RepositoryIterator($this->repository, $context, (clone $criteria)->setLimit($this->searchPageSize));

        $ids = [];
        do {
            /** @var list<string> $page */
            $page = $iterator->fetchIds() ?? [];
            array_push($ids, ...$page);
        } while (\count($page) === $this->searchPageSize);

        return $ids;
    }

    /**
     * @param array<int, array<string, mixed>> $filters
     * @param string[]|null $ids
     */
    private function getCriteria(array $filters, ?array $ids = null): ?Criteria
    {
        $exception = new SearchRequestException();

        $filters = $this->replaceCheapestPriceFilters($filters);
        $parsed = [];
        foreach ($filters as $filter) {
            $parsed[] = QueryStringParser::fromArray($this->productDefinition, $filter, $exception, '');
        }

        if ($filters === []) {
            return null;
        }

        $criteria = new Criteria();
        $criteria->addFilter(...$parsed);

        if ($ids !== null) {
            $criteria->addFilter(new EqualsAnyFilter('id', $ids));
        }

        return $criteria;
    }

    /**
     * @param array<int, array<string, mixed>> $filters
     *
     * @return array<int, array<string, mixed>>
     */
    private function replaceCheapestPriceFilters(array $filters): array
    {
        foreach ($filters as $key => $filter) {
            $queries = $filter['queries'] ?? null;
            if (\is_array($queries) && $queries !== []) {
                /** @var non-empty-array<int, array<string, mixed>> $queries */
                $filters[$key]['queries'] = $this->replaceCheapestPriceFilters($queries);
            }

            if (!$priceQueries = $this->getPriceQueries($filter)) {
                continue;
            }

            $filters[$key] = [
                'type' => 'multi',
                'operator' => 'OR',
                'queries' => $priceQueries,
            ];
        }

        return $filters;
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function getPriceQueries(array $filter): ?array
    {
        if (!\array_key_exists('field', $filter)) {
            return null;
        }

        $fieldName = $filter['field'];

        $prefix = $this->productDefinition->getEntityName() . '.';
        if (str_starts_with((string) $fieldName, $prefix)) {
            $fieldName = substr((string) $fieldName, \strlen($prefix));
        }

        $accessors = explode('.', (string) $fieldName);
        if (($accessors[0] ?? '') !== 'cheapestPrice') {
            return null;
        }

        $accessors[0] = '';
        $accessors = implode('.', $accessors);

        $defaultPriceQuery = [...$filter, ...['field' => $prefix . 'price' . $accessors]];
        $advancedPriceQuery = [...$filter, ...['field' => $prefix . 'prices.price' . $accessors]];

        if (!$this->isEmptyQuery($filter)) {
            return [$defaultPriceQuery, $advancedPriceQuery];
        }

        // a product without advanced prices has no value on that side either, so "is empty" would match every such product
        return [
            $defaultPriceQuery,
            [
                'type' => 'multi',
                'operator' => 'AND',
                'queries' => [
                    $advancedPriceQuery,
                    [
                        'type' => 'not',
                        'operator' => 'AND',
                        'queries' => [
                            ['type' => 'equals', 'field' => $prefix . 'prices.id', 'value' => null],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function isEmptyQuery(array $filter): bool
    {
        return ($filter['type'] ?? null) === 'equals'
            && \array_key_exists('value', $filter)
            && $filter['value'] === null;
    }
}
