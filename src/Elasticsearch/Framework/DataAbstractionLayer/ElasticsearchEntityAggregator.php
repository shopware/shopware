<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearch\Client;
use OpenSearch\Common\Exceptions\BadRequest400Exception;
use OpenSearch\Common\Exceptions\Forbidden403Exception;
use OpenSearch\Exception\BadRequestHttpException;
use OpenSearch\Exception\ForbiddenHttpException;
use OpenSearchDSL\Query\Compound\BoolQuery;
use OpenSearchDSL\Search;
use OpenSearchDSL\Sort\FieldSort;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchedEvent;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Exception\EmptyQueryException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('framework')]
class ElasticsearchEntityAggregator implements EntityAggregatorInterface
{
    final public const RESULT_STATE = 'loaded-by-elastic';

    /**
     * @internal
     */
    public function __construct(
        private readonly ElasticsearchHelper $helper,
        private readonly Client $client,
        private readonly EntityAggregatorInterface $decorated,
        private readonly AbstractElasticsearchAggregationHydrator $hydrator,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly string $timeout,
        private readonly string $searchType,
        private readonly CriteriaParser $criteriaParser,
    ) {
    }

    public function aggregate(EntityDefinition $definition, Criteria $criteria, Context $context): AggregationResultCollection
    {
        try {
            if (!$this->helper->allowSearch($definition, $context, $criteria)) {
                return $this->decorated->aggregate($definition, $criteria, $context);
            }

            if ($criteria->getAggregations() === []) {
                return new AggregationResultCollection();
            }

            $search = $this->createSearch($definition, $criteria, $context);

            $this->eventDispatcher->dispatch(
                new ElasticsearchEntityAggregatorSearchEvent($search, $definition, $criteria, $context)
            );

            $searchArray = $search->toArray();
            $searchArray['timeout'] = $this->timeout;

            $params = [
                'index' => $this->helper->getIndexName($definition),
                'body' => $searchArray,
                'search_type' => $this->searchType,
            ];

            $result = $this->aggregateByCheapestPriceScore($params['index'], $searchArray, $search, $definition, $criteria, $context)
                ?? $this->client->search($params);

            $result = $this->hydrator->hydrate($definition, $criteria, $context, $result);

            $this->eventDispatcher->dispatch(new ElasticsearchEntityAggregatorSearchedEvent($result, $search, $definition, $criteria, $context));

            $result->addState(self::RESULT_STATE);

            return $result;
        } catch (\Throwable $e) {
            if ($e instanceof EmptyQueryException) {
                return new AggregationResultCollection();
            }

            $this->helper->logAndThrowException($e);

            return $this->decorated->aggregate($definition, $criteria, $context);
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>|null
     */
    private function aggregateByCheapestPriceScore(string $index, array $body, Search $search, EntityDefinition $definition, Criteria $criteria, Context $context): ?array
    {
        $ranges = isset($body['min_score']) ? [] : $this->getCheapestPriceRanges($body, $definition, $criteria, $context);

        if ($ranges === []) {
            return null;
        }

        $header = ['index' => $index, 'search_type' => $this->searchType];
        $searches = [];

        foreach ($ranges as $range) {
            unset($body['aggregations'][$range['name']]);

            $query = new BoolQuery();
            if (isset($body['query'])) {
                $query->add($search->getQueries());
            }
            foreach ($range['filters'] as $filter) {
                $query->add($this->criteriaParser->parseFilter($filter, $definition, $definition->getEntityName(), $context), BoolQuery::FILTER);
            }

            foreach ([FieldSort::ASC, FieldSort::DESC] as $order) {
                $hit = $this->criteriaParser->buildCheapestPriceSearch($query, $order, $context);

                if ($hit === null) {
                    return null;
                }

                $searches[] = $header + ['request_cache' => true];
                $searches[] = $hit->toArray() + ['timeout' => $this->timeout];
            }
        }

        if ($body['aggregations'] !== []) {
            $searches[] = $header;
            $searches[] = $body;
        }

        try {
            $responses = $this->client->msearch(['body' => $searches])['responses'];
        } catch (BadRequestHttpException|ForbiddenHttpException|BadRequest400Exception|Forbidden403Exception) { // @phpstan-ignore catch.deprecatedClass, catch.deprecatedClass (the client for multiple hosts throws the two deprecated exceptions until it is removed in v6.8.0)
            return null;
        }

        foreach ($responses as $item) {
            if (isset($item['error']) || $this->criteriaParser->isCheapestPriceScoreRejected($item)) {
                return null;
            }
        }

        $response = $body['aggregations'] !== [] ? array_pop($responses) : [];

        foreach ($ranges as $position => $range) {
            $stats = ['avg' => null, 'sum' => null];

            foreach (['min', 'max'] as $offset => $key) {
                $hit = $responses[2 * $position + $offset]['hits']['hits'][0] ?? null;
                $stats[$key] = $hit === null ? null : $this->criteriaParser->readCheapestPrice($hit, $context);
            }

            $response['aggregations'][$range['name']] = array_reduce(
                array_reverse($range['path']),
                static fn (array $result, int|string $key): array => [$key => $result],
                $stats
            );
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array{name: int|string, filters: array<Filter>, path: list<int|string>}>
     */
    private function getCheapestPriceRanges(array $body, EntityDefinition $definition, Criteria $criteria, Context $context): array
    {
        $ranges = [];

        foreach ($criteria->getAggregations() as $name => $aggregation) {
            $stats = $aggregation;
            $filters = [];
            while ($stats instanceof FilterAggregation) {
                $filters = [...$filters, ...$stats->getFilter()];
                $stats = $stats->getAggregation();
            }

            if (!$stats instanceof StatsAggregation || $stats->fetchAvg() || $stats->fetchSum()) {
                continue;
            }

            $node = $this->criteriaParser->parseAggregation($aggregation, $definition, $context)?->toArray();

            if (json_encode($node) !== json_encode($body['aggregations'][$name] ?? null)) {
                continue;
            }

            $path = [];
            while (\count($node['aggregations'] ?? []) === 1) {
                $path[] = array_key_first($node['aggregations']);
                $node = current($node['aggregations']);
            }

            if ($this->criteriaParser->isCheapestPriceScript($node['stats']['script'] ?? null, $context)) {
                $ranges[] = ['name' => $name, 'filters' => $filters, 'path' => $path];
            }
        }

        return $ranges;
    }

    private function createSearch(EntityDefinition $definition, Criteria $criteria, Context $context): Search
    {
        $search = new Search();
        $this->helper->addFilters($definition, $criteria, $search, $context);
        $this->helper->addQueries($definition, $criteria, $search, $context);
        $this->helper->addAggregations($definition, $criteria, $search, $context);
        $this->helper->addTerm($criteria, $search, $context, $definition);
        $this->helper->handleIds($definition, $criteria, $search, $context);
        $search->setSize(0);
        $search->setTrackTotalHits(false);

        return $search;
    }
}
