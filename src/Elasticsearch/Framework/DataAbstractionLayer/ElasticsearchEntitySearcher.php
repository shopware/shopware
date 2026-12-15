<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearch\Client;
use OpenSearch\Exception\HttpExceptionInterface;
use OpenSearchDSL\Aggregation\AbstractAggregation;
use OpenSearchDSL\Aggregation\Bucketing\FilterAggregation;
use OpenSearchDSL\Aggregation\Metric\CardinalityAggregation;
use OpenSearchDSL\Collapse\Collapse;
use OpenSearchDSL\Search;
use OpenSearchDSL\SearchEndpoint\CollapseEndpoint;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearcherInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchEvent;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntitySearcherSearchedEvent;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntitySearcherSearchEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Exception\EmptyQueryException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ListenerProvider;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('framework')]
class ElasticsearchEntitySearcher implements EntitySearcherInterface
{
    /**
     * @deprecated tag:v6.8.0 - Will be removed, use \Shopware\Core\Framework\Context::ELASTICSEARCH_EXPLAIN_MODE instead.
     */
    final public const EXPLAIN_MODE = Context::ELASTICSEARCH_EXPLAIN_MODE;
    final public const MAX_LIMIT = 10000;
    final public const RESULT_STATE = 'loaded-by-elastic';

    /**
     * @internal
     */
    public function __construct(
        private readonly Client $client,
        private readonly EntitySearcherInterface $decorated,
        private readonly ElasticsearchHelper $helper,
        private readonly CriteriaParser $criteriaParser,
        private readonly AbstractElasticsearchSearchHydrator $hydrator,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly string $timeout,
        private readonly string $searchType,
        private readonly ?int $precisionThreshold = null
    ) {
    }

    public function search(EntityDefinition $definition, Criteria $criteria, Context $context): IdSearchResult
    {
        if (!$this->helper->allowSearch($definition, $context, $criteria)) {
            return $this->decorated->search($definition, $criteria, $context);
        }

        if ($criteria->getLimit() === 0) {
            return new IdSearchResult(0, [], $criteria, $context);
        }

        try {
            $search = $this->createSearch($criteria, $definition, $context);

            $this->eventDispatcher->dispatch(
                new ElasticsearchEntitySearcherSearchEvent(
                    $search,
                    $definition,
                    $criteria,
                    $context
                )
            );

            $params = [
                'index' => $this->helper->getIndexName($definition),
                'search_type' => $this->searchType,
                'body' => $this->convertSearch($criteria, $definition, $context, $search),
            ];

            $prefetched = null;
            if ($this->canBatchListing($definition, $criteria, $context)) {
                [$response, $prefetched] = $this->searchListing($params, $definition, $criteria, $context);
            } else {
                if ($context->hasState(Context::ELASTICSEARCH_EXPLAIN_MODE)) {
                    $params['include_named_queries_score'] = true;
                    $params['track_scores'] = true;
                }

                $response = $this->client->search($params);
            }

            $result = $this->hydrator->hydrate($definition, $criteria, $context, $response);

            $this->eventDispatcher->dispatch(new ElasticsearchEntitySearcherSearchedEvent(
                $result,
                $search,
                $definition,
                $criteria,
                $context,
                $response,
            ));

            $result->addState(self::RESULT_STATE);
            if ($prefetched !== null) {
                $result->addExtension(ProductListingLoader::LISTING_AGGREGATIONS, $prefetched);
            }

            return $result;
        } catch (\Throwable $e) {
            if ($e instanceof EmptyQueryException) {
                return new IdSearchResult(0, [], $criteria, $context);
            }

            $this->helper->logAndThrowException($e);

            return $this->decorated->search($definition, $criteria, $context);
        }
    }

    private function canBatchListing(EntityDefinition $definition, Criteria $criteria, Context $context): bool
    {
        // Custom search listeners can change the query scope or rely on the raw hit total.
        return $definition instanceof ProductDefinition
            && $criteria->hasState(ProductListingLoader::LISTING_AGGREGATIONS)
            && $criteria->getTotalCountMode() === Criteria::TOTAL_COUNT_MODE_EXACT
            && \count($criteria->getGroupFields()) === 1
            && $criteria->getGroupFields()[0]->getField() === 'displayGroup'
            && !$context->hasState(Context::ELASTICSEARCH_EXPLAIN_MODE)
            && $this->eventDispatcher instanceof ListenerProvider
            && !$this->eventDispatcher->hasListeners(ElasticsearchEntitySearcherSearchEvent::class)
            && !$this->eventDispatcher->hasListeners(ElasticsearchEntitySearcherSearchedEvent::class)
            && !$this->eventDispatcher->hasListeners(ElasticsearchEntityAggregatorSearchEvent::class);
    }

    /**
     * @param array{index: string, search_type: string, body: array<string, mixed>} $params
     *
     * @return array{array<string, mixed>, ?ListingAggregations}
     */
    private function searchListing(array $params, EntityDefinition $definition, Criteria $criteria, Context $context): array
    {
        $header = ['index' => $params['index'], 'search_type' => $this->searchType];
        $page = $params['body'];
        $count = $page;
        // Post-filters are already part of the grouped cardinality aggregation.
        unset($count['from'], $count['sort'], $count['collapse'], $count['post_filter']);
        $count['size'] = 0;
        $count['track_total_hits'] = false;
        $page['track_total_hits'] = false;
        // Keep concurrent segment search in OpenSearch's auto mode for scripted price sorts.
        $page['aggregations'] = ['parallel_search_trigger' => ['filter' => ['match_none' => new \stdClass()]]];
        $body = [$header + ['request_cache' => false], $page, $header + ['request_cache' => true], $count];

        if ($criteria->getAggregations() !== []) {
            $filters = ElasticsearchEntityAggregator::createSearch($this->helper, $definition, clone $criteria, $context)->toArray();
            $filters['timeout'] = $this->timeout;
            $body[] = $header + ['request_cache' => true];
            $body[] = $filters;
        }

        try {
            $responses = $this->client->msearch(['body' => $body, 'max_concurrent_searches' => isset($filters) ? 3 : 2])['responses'] ?? [];
        } catch (HttpExceptionInterface $exception) {
            // Proxies may allow indexed searches but reject the multi-search endpoint.
            if (!\in_array($exception->getStatusCode(), [403, 404, 405, 501], true)) {
                throw $exception;
            }

            return [$this->client->search($params), null];
        }

        $total = $criteria->getPostFilters()
            ? $responses[1]['aggregations']['total-filtered-count']['total-count']['value'] ?? null
            : $responses[1]['aggregations']['total-count']['value'] ?? null;
        if (!isset($responses[0]['hits']['hits'], $total) || !$this->isComplete($responses[0]) || !$this->isComplete($responses[1])) {
            return [$this->client->search($params), null];
        }

        $result = $responses[0];
        $result['aggregations'] = $responses[1]['aggregations'];
        $prefetched = null;
        if (isset($filters, $responses[2]['aggregations']) && $this->isComplete($responses[2])) {
            $prefetched = new ListingAggregations([
                'index' => $params['index'],
                'body' => $filters,
                'search_type' => $this->searchType,
            ], $responses[2]);
        }

        return [$result, $prefetched];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function isComplete(array $response): bool
    {
        return !isset($response['error']) && !($response['timed_out'] ?? false) && ($response['_shards']['failed'] ?? 0) === 0;
    }

    private function createSearch(Criteria $criteria, EntityDefinition $definition, Context $context): Search
    {
        $search = new Search();

        $this->helper->handleIds($definition, $criteria, $search, $context);
        $this->helper->addFilters($definition, $criteria, $search, $context);
        $this->helper->addPostFilters($definition, $criteria, $search, $context);
        $this->helper->addQueries($definition, $criteria, $search, $context);
        $this->helper->addSortings($definition, $criteria, $search, $context);
        $this->helper->addTerm($criteria, $search, $context, $definition);

        $search->setSize(self::MAX_LIMIT);
        $limit = $criteria->getLimit();
        if ($limit !== null) {
            $search->setSize($limit);
        }
        $search->setFrom((int) $criteria->getOffset());
        $search->setTrackTotalHits($criteria->getTotalCountMode() === Criteria::TOTAL_COUNT_MODE_EXACT);

        return $search;
    }

    /**
     * @return array<string, mixed>
     */
    private function convertSearch(Criteria $criteria, EntityDefinition $definition, Context $context, Search $search): array
    {
        if ($context->hasState(Context::ELASTICSEARCH_EXPLAIN_MODE)) {
            $search->setExplain(true);
        }

        if (!$criteria->getGroupFields()) {
            $array = $search->toArray();
            $array['timeout'] = $this->timeout;

            return $array;
        }

        if ($criteria->getTotalCountMode() === Criteria::TOTAL_COUNT_MODE_EXACT) {
            $aggregation = $this->buildTotalCountAggregation($criteria, $definition, $context);

            $search->addAggregation($aggregation);
        }

        $search->getEndpoint(CollapseEndpoint::NAME)->add(
            $this->parseGrouping($criteria->getGroupFields(), $definition, $context)
        );

        $array = $search->toArray();
        $array['timeout'] = $this->timeout;

        return $array;
    }

    /**
     * @param FieldGrouping[] $groupings
     */
    private function parseGrouping(array $groupings, EntityDefinition $definition, Context $context): Collapse
    {
        /** @var FieldGrouping $grouping */
        $grouping = array_shift($groupings);

        $accessor = $this->criteriaParser->buildAccessor($definition, $grouping->getField(), $context);
        $collapse = new Collapse($accessor);

        if ($groupings === []) {
            return $collapse;
        }

        $collapse->addParameter('inner_hits', [
            [
                'name' => 'inner',
                'collapse' => $this->parseGrouping($groupings, $definition, $context)->toArray(),
            ],
        ]);

        return $collapse;
    }

    private function buildTotalCountAggregation(Criteria $criteria, EntityDefinition $definition, Context $context): AbstractAggregation
    {
        $groupings = $criteria->getGroupFields();

        if (\count($groupings) === 1) {
            $first = array_shift($groupings);

            $accessor = $this->criteriaParser->buildAccessor($definition, $first->getField(), $context);

            $aggregation = new CardinalityAggregation('total-count');
            $aggregation->setField($accessor);
            if ($this->precisionThreshold !== null) {
                $aggregation->addParameter('precision_threshold', $this->precisionThreshold);
            }

            return $this->addPostFilterAggregation($criteria, $definition, $context, $aggregation);
        }

        $fields = [];
        foreach ($groupings as $grouping) {
            $fields[] = $this->criteriaParser->buildAccessor($definition, $grouping->getField(), $context);
        }

        $script = '
            def value = \'\';

            for (def field : params.fields) {
                if (doc[field].size()==0) {
                    value = value + \'empty\';
                } else {
                    value = value + doc[field].value;
                }
            }

            return value;
        ';

        $aggregation = new CardinalityAggregation('total-count');
        $aggregation->addParameter('script', [
            'source' => $script,
            'params' => ['fields' => $fields],
        ]);
        if ($this->precisionThreshold !== null) {
            $aggregation->addParameter('precision_threshold', $this->precisionThreshold);
        }

        return $this->addPostFilterAggregation($criteria, $definition, $context, $aggregation);
    }

    private function addPostFilterAggregation(Criteria $criteria, EntityDefinition $definition, Context $context, CardinalityAggregation $aggregation): AbstractAggregation
    {
        if (!$criteria->getPostFilters()) {
            return $aggregation;
        }

        $query = $this->criteriaParser->parseFilter(
            new MultiFilter(MultiFilter::CONNECTION_AND, $criteria->getPostFilters()),
            $definition,
            $definition->getEntityName(),
            $context
        );

        $filterAgg = new FilterAggregation('total-filtered-count', $query);
        $filterAgg->addAggregation($aggregation);

        return $filterAgg;
    }
}
