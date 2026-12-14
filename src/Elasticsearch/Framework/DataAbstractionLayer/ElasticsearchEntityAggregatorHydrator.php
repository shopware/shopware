<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\DataAbstractionLayer;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityAggregator;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\AvgAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\EntityAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MaxAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\MinAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\RangeAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\SumAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\DateHistogramResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\AvgResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\CountResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\EntityResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MaxResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MinResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\RangeResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\StatsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\SumResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Elasticsearch\ElasticsearchException;

#[Package('framework')]
class ElasticsearchEntityAggregatorHydrator extends AbstractElasticsearchAggregationHydrator
{
    /**
     * @internal
     */
    public function __construct(private readonly DefinitionInstanceRegistry $registry)
    {
    }

    public function getDecorated(): AbstractElasticsearchAggregationHydrator
    {
        throw new DecorationPatternException(self::class);
    }

    /**
     * @param array<string, mixed> $result
     */
    public function hydrate(EntityDefinition $definition, Criteria $criteria, Context $context, array $result): AggregationResultCollection
    {
        if (!isset($result['aggregations'])) {
            return new AggregationResultCollection();
        }

        $aggregations = new AggregationResultCollection();

        foreach ($result['aggregations'] as $name => $aggResult) {
            $aggregation = $criteria->getAggregation($name);

            if (!$aggregation) {
                continue;
            }

            $hydration = $this->hydrateAggregation($aggregation, $aggResult, $context);
            if ($hydration) {
                $aggregations->add(
                    $hydration
                );
            }
        }

        return $aggregations;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function hydrateAggregation(Aggregation $aggregation, array $result, Context $context): ?AggregationResult
    {
        $metricResult = $this->hydrateMetricAggregation($aggregation, $result);
        if ($metricResult !== null) {
            return $metricResult;
        }

        switch (true) {
            case $aggregation instanceof EntityAggregation:
                return $this->hydrateEntityAggregation($aggregation, $result, $context);

            case $aggregation instanceof FilterAggregation:
                $nested = $aggregation->getAggregation();

                if (!$nested) {
                    throw ElasticsearchException::nestedAggregationMissingInFilterAggregation($aggregation->getName());
                }
                $nestedResult = $result;

                while (isset($nestedResult[$aggregation->getName()])) {
                    $nestedResult = $nestedResult[$aggregation->getName()];
                }

                if (isset($nestedResult[$nested->getName()])) {
                    $nestedResult = $nestedResult[$nested->getName()];
                }

                return $this->hydrateAggregation($nested, $nestedResult, $context);

            case $aggregation instanceof DateHistogramAggregation:
                return $this->hydrateDateHistogram($aggregation, $result, $context);

            case $aggregation instanceof TermsAggregation:
                return $this->hydrateTermsAggregation($aggregation, $result, $context);

            case $aggregation instanceof RangeAggregation:
                return $this->hydrateRangeAggregation($aggregation, $result);

            default:
                throw ElasticsearchException::unsupportedAggregation($aggregation::class);
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    private function hydrateMetricAggregation(Aggregation $aggregation, array $result): ?AggregationResult
    {
        $nestedResult = $result[$aggregation->getName()] ?? null;
        if (\is_array($nestedResult)) {
            $result = $nestedResult;
        }

        return match (true) {
            $aggregation instanceof StatsAggregation => new StatsResult($aggregation->getName(), $result['min'], $result['max'], $result['avg'], $result['sum']),
            $aggregation instanceof AvgAggregation => new AvgResult($aggregation->getName(), $result['value']),
            $aggregation instanceof CountAggregation => new CountResult($aggregation->getName(), $result['value']),
            $aggregation instanceof MaxAggregation => new MaxResult($aggregation->getName(), $result['value']),
            $aggregation instanceof MinAggregation => new MinResult($aggregation->getName(), $result['value']),
            $aggregation instanceof SumAggregation => new SumResult($aggregation->getName(), $result['value']),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function hydrateEntityAggregation(EntityAggregation $aggregation, array $result, Context $context): EntityResult
    {
        if (\array_key_exists($aggregation->getName(), $result)) {
            $result = $result[$aggregation->getName()];
        }

        $ids = array_column($result['buckets'], 'key');

        if ($ids === []) {
            $definition = $this->registry->getByEntityName($aggregation->getEntity());
            /** @var class-string<EntityCollection<Entity>> $class */
            $class = $definition->getCollectionClass();

            return new EntityResult($aggregation->getName(), new $class());
        }
        $repository = $this->registry->getRepository($aggregation->getEntity());

        $entities = $repository->search(new Criteria($ids), $context);

        return new EntityResult($aggregation->getName(), $entities->getEntities());
    }

    /**
     * @param array<string, mixed> $result
     */
    private function hydrateDateHistogram(DateHistogramAggregation $aggregation, array $result, Context $context): ?DateHistogramResult
    {
        if (isset($result[$aggregation->getName()])) {
            $result = $result[$aggregation->getName()];
        }

        if (!isset($result['buckets'])) {
            return null;
        }

        $buckets = [];

        $nestedAggregation = $aggregation->getAggregation();

        foreach ($result['buckets'] as $bucket) {
            $nested = null;

            if ($nestedAggregation) {
                $nested = $this->hydrateAggregation($nestedAggregation, $bucket[$nestedAggregation->getName()], $context);
            }

            $key = $bucket['key'][$aggregation->getName() . '.key'];

            $date = new \DateTime($key);

            if ($dateFormat = $aggregation->getFormat()) {
                $value = $date->format($dateFormat);
            } else {
                $value = EntityAggregator::formatDate($aggregation->getInterval(), $date);
            }

            $buckets[] = new Bucket($value, $bucket['doc_count'], $nested);
        }

        return new DateHistogramResult($aggregation->getName(), $buckets);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function hydrateTermsAggregation(TermsAggregation $aggregation, array $result, Context $context): ?TermsResult
    {
        $missing = $result[$aggregation->getName() . '.missing'] ?? null;

        $terms = $aggregation->getSorting()
            ? $this->hydrateSortedTermsAggregation($aggregation, $result, $context)
            : $this->hydrateUnsortedTermsAggregation($aggregation, $result, $context);

        if ($terms === null || !\is_array($missing) || $missing['doc_count'] === 0) {
            return $terms;
        }

        return $this->addMissingValueBucket($aggregation, $terms, $missing, $context);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function hydrateUnsortedTermsAggregation(TermsAggregation $aggregation, array $result, Context $context): ?TermsResult
    {
        if (isset($result[$aggregation->getName()])) {
            $result = $result[$aggregation->getName()];
        }

        $key = $aggregation->getName() . '.key';
        if (isset($result[$key])) {
            $result = $result[$key];
        }

        if (!isset($result['buckets'])) {
            return null;
        }

        $buckets = [];
        $nestedAggregation = $aggregation->getAggregation();

        foreach ($result['buckets'] as $bucket) {
            $nested = null;

            if ($nestedAggregation) {
                $nested = $this->hydrateAggregation(
                    $nestedAggregation,
                    $bucket[$nestedAggregation->getName()],
                    $context
                );
            }

            $buckets[] = new Bucket((string) $bucket['key'], $bucket['doc_count'], $nested);
        }

        return new TermsResult($aggregation->getName(), $buckets);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function hydrateRangeAggregation(RangeAggregation $aggregation, array $result): ?RangeResult
    {
        if (isset($result[$aggregation->getName()])) {
            $result = $result[$aggregation->getName()];
        }

        $key = $aggregation->getName() . '.key';
        if (isset($result[$key])) {
            $result = $result[$key];
        }

        if (!isset($result['buckets'])) {
            return null;
        }

        $ranges = [];
        foreach ($result['buckets'] as $bucket) {
            $ranges[(string) $bucket['key']] = (int) $bucket['doc_count'];
        }

        return new RangeResult($aggregation->getName(), $ranges);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function hydrateSortedTermsAggregation(TermsAggregation $aggregation, array $result, Context $context): ?TermsResult
    {
        if (isset($result[$aggregation->getName()])) {
            $result = $result[$aggregation->getName()];
        }

        if (!isset($result['buckets'])) {
            return null;
        }

        $buckets = [];
        $nestedAggregation = $aggregation->getAggregation();

        foreach ($result['buckets'] as $bucket) {
            $nested = null;

            if ($nestedAggregation) {
                $nested = $this->hydrateAggregation(
                    $nestedAggregation,
                    $bucket[$nestedAggregation->getName()],
                    $context
                );
            }

            $key = $bucket['key'][$aggregation->getName() . '.key'];

            $buckets[] = new Bucket((string) $key, $bucket['doc_count'], $nested);
        }

        return new TermsResult($aggregation->getName(), $buckets);
    }

    /**
     * @param array<string, mixed> $missing
     */
    private function addMissingValueBucket(TermsAggregation $aggregation, TermsResult $terms, array $missing, Context $context): TermsResult
    {
        $nested = null;
        $nestedAggregation = $aggregation->getAggregation();
        if ($nestedAggregation) {
            $nested = $this->hydrateAggregation($nestedAggregation, $missing[$nestedAggregation->getName()], $context);
        }

        $count = (int) $missing['doc_count'];
        $bucket = new Bucket('', $count, $nested);
        $buckets = $terms->getBuckets();

        $sorting = $aggregation->getSorting();
        if ($sorting !== null) {
            $position = $sorting->getDirection() === FieldSorting::DESCENDING ? \count($buckets) : 0;
        } else {
            $position = \count($buckets);
            foreach ($buckets as $index => $existing) {
                if ($existing->getCount() <= $count) {
                    $position = $index;

                    break;
                }
            }
        }

        array_splice($buckets, $position, 0, [$bucket]);

        if ($aggregation->getLimit()) {
            $buckets = \array_slice($buckets, 0, $aggregation->getLimit());
        }

        return new TermsResult($aggregation->getName(), $buckets);
    }
}
