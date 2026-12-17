<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearch\Client;
use OpenSearchDSL\Search;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchedEvent;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Exception\EmptyQueryException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ListenerProvider;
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
        private readonly string $searchType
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

            $prefetched = $criteria->getExtensionOfType(ProductListingLoader::LISTING_AGGREGATIONS, ListingAggregations::class);
            if ($prefetched !== null) {
                $criteria->removeExtension(ProductListingLoader::LISTING_AGGREGATIONS);
            }

            $search = self::createSearch($this->helper, $definition, $criteria, $context);

            $this->eventDispatcher->dispatch(
                new ElasticsearchEntityAggregatorSearchEvent($search, $definition, $criteria, $context)
            );

            $searchArray = $search->toArray();
            $searchArray['timeout'] = $this->timeout;

            $header = [
                'index' => $this->helper->getIndexName($definition),
                'search_type' => $this->searchType,
            ];
            $request = $header + ['body' => $searchArray];
            $result = $prefetched?->forRequest($request);
            if ($result === null && $criteria->getLimit() === 0
                && $criteria->hasState(ProductListingLoader::LISTING_AGGREGATIONS)
                && !$criteria->hasState(Criteria::STATE_DISABLE_ELASTICSEARCH_MULTI_SEARCH)
                && $definition instanceof ProductDefinition
                && $this->eventDispatcher instanceof ListenerProvider
                && !$this->eventDispatcher->hasListeners(ElasticsearchEntityAggregatorSearchEvent::class)
            ) {
                $result = ListingMultiSearch::execute($this->client, $header, $criteria, $searchArray)['filters'] ?? null;
            }
            $result ??= $this->client->search($request);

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
     * @internal
     */
    public static function createSearch(ElasticsearchHelper $helper, EntityDefinition $definition, Criteria $criteria, Context $context): Search
    {
        $search = new Search();
        $helper->addFilters($definition, $criteria, $search, $context);
        $helper->addQueries($definition, $criteria, $search, $context);
        $helper->addAggregations($definition, $criteria, $search, $context);
        $helper->addTerm($criteria, $search, $context, $definition);
        $helper->handleIds($definition, $criteria, $search, $context);
        $search->setSize(0);
        $search->setTrackTotalHits(false);

        return $search;
    }
}
