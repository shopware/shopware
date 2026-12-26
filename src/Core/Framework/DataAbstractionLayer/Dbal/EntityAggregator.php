<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\BucketAggregation;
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
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\EntityScoreQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchTermInterpreter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Allows to execute aggregated queries for all entities in the system
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorTest
 */
#[Package('framework')]
class EntityAggregator implements EntityAggregatorInterface
{
    /**
     * @var array{class-string<PriceField>, class-string<FloatField>, class-string<IntField>}
     */
    private static array $allowedRangeAggregationFields = [
        PriceField::class,
        FloatField::class,
        IntField::class,
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityDefinitionQueryHelper $queryHelper,
        private readonly DefinitionInstanceRegistry $registry,
        private readonly CriteriaQueryBuilder $criteriaQueryBuilder,
        private readonly bool $timeZoneSupportEnabled,
        private readonly SearchTermInterpreter $interpreter,
        private readonly EntityScoreQueryBuilder $scoreBuilder
    ) {
    }

    public function aggregate(
        EntityDefinition $definition,
        Criteria $criteria,
        Context $context
    ): AggregationResultCollection {
        $aggregations = new AggregationResultCollection();

        if ($criteria->getAggregations() === []) {
            return $aggregations;
        }

        $filterCriteria = clone $criteria;
        $filterCriteria->resetAggregations();
        $filterCriteria->resetAssociations();
        $filterCriteria->setExtensions([]);
        $filterCriteria->resetSorting();
        $filterCriteria->resetPostFilters();
        $filterCriteria->resetGroupFields();

        // Early resolve terms to extract score queries
        if ($filterCriteria->getTerm()) {
            $pattern = $this->interpreter->interpret((string) $criteria->getTerm());
            $queries = $this->scoreBuilder->buildScoreQueries($pattern, $definition, $definition->getEntityName(), $context);
            $filterCriteria->addQuery(...$queries);
            $filterCriteria->setTerm(null);
        }

        $scoreCriteria = clone $filterCriteria;
        $filterCriteria->resetQueries();

        foreach ($criteria->getAggregations() as $aggregation) {
            $result = $this->fetchAggregation($aggregation, $definition, $criteria, clone $filterCriteria, clone $scoreCriteria, $context);
            $aggregations->add($result);
        }

        return $aggregations;
    }

    /**
     * @param DateHistogramAggregation::PER_* $interval
     */
    public static function formatDate(string $interval, \DateTime $date): string
    {
        switch ($interval) {
            case DateHistogramAggregation::PER_MINUTE:
                return $date->format('Y-m-d H:i:00');
            case DateHistogramAggregation::PER_HOUR:
                return $date->format('Y-m-d H:00:00');
            case DateHistogramAggregation::PER_DAY:
                return $date->format('Y-m-d 00:00:00');
            case DateHistogramAggregation::PER_WEEK:
                return $date->format('Y W');
            case DateHistogramAggregation::PER_MONTH:
                return $date->format('Y-m-01 00:00:00');
            case DateHistogramAggregation::PER_QUARTER:
                $month = (int) $date->format('m');

                return $date->format('Y') . ' ' . ceil($month / 3);
            case DateHistogramAggregation::PER_YEAR:
                return $date->format('Y-01-01 00:00:00');
            default:
                throw DataAbstractionLayerException::invalidDateFormat($interval, DateHistogramAggregation::ALLOWED_INTERVALS);
        }
    }

    private function validateAggregation(Aggregation $aggregation): void
    {
        if (!EntityDefinitionQueryHelper::isValidIdentifier($aggregation->getName())) {
            throw DataAbstractionLayerException::invalidAggregationName($aggregation->getName());
        }

        if ($aggregation instanceof BucketAggregation && $aggregation->getAggregation()) {
            $this->validateAggregation($aggregation->getAggregation());
        }
    }

    private function fetchAggregation(
        Aggregation $aggregation,
        EntityDefinition $definition,
        Criteria $criteria,
        Criteria $filterCriteria,
        Criteria $scoreCriteria,
        Context $context
    ): AggregationResult {
        $this->validateAggregation($aggregation);

        $counts = [];
        $keys = null;
        foreach ($this->getBucketsCountedSeparately($aggregation, $definition) as $depth => $bucket) {
            $countAggregation = $this->withoutChildren($aggregation, $bucket);
            $counts[$depth] = $this->fetchRows($countAggregation, $definition, $criteria, clone $filterCriteria, clone $scoreCriteria, $context, $keys, true);

            if ($depth === 0 && $this->isLimited($bucket)) {
                $restrict = $bucket->getName() . '.restrict';
                $key = $bucket->getName() . '.key';
                $keys = array_map(static fn (array $row): mixed => \array_key_exists($restrict, $row) ? $row[$restrict] : $row[$key], $counts[$depth]);
            }
        }

        $rows = $this->fetchRows($aggregation, $definition, $criteria, $filterCriteria, $scoreCriteria, $context, $keys, false);

        return $this->hydrateResult($aggregation, $definition, $rows, $context, $counts);
    }

    /**
     * @param list<mixed>|null $keys
     *
     * @return list<array<string, mixed>>
     */
    private function fetchRows(
        Aggregation $aggregation,
        EntityDefinition $definition,
        Criteria $criteria,
        Criteria $filterCriteria,
        Criteria $scoreCriteria,
        Context $context,
        ?array $keys,
        bool $countQuery
    ): array {
        $query = new QueryBuilder($this->connection);

        // If an aggregation is to be created on a to-many association that is already stored as a filter.
        // The association is therefore referenced twice in the query and would have to be created as a sub-join in each case.
        // But since only the filters are considered, the association is referenced only once.
        // In this case we add the aggregation field as path to the criteria builder and the join group builder will consider this path for the sub-join logic
        $paths = array_filter([$this->findToManyPath($aggregation, $definition)]);

        $query = $this->criteriaQueryBuilder->build($query, $definition, $filterCriteria, $context, $paths);
        $query->resetOrderBy();

        if ($criteria->getTitle()) {
            $query->setTitle($criteria->getTitle() . '::aggregation::' . $aggregation->getName());
        }

        $this->queryHelper->addIdCondition($criteria, $definition, $query);

        $table = $definition->getEntityName();

        if ($scoreCriteria->getQueries() !== []) {
            $escapedTable = EntityDefinitionQueryHelper::escape($table);
            $scoreQuery = new QueryBuilder($this->connection);

            $scoreQuery = $this->criteriaQueryBuilder->build($scoreQuery, $definition, $scoreCriteria, $context, $paths);
            // @phpstan-ignore argument.type (Phpstan can't correctly infer the type in the map function, as the StorageAware is an interface not directly implemented by the Field class)
            $pks = $definition->getFields()->filterByFlag(PrimaryKey::class)->filterInstance(StorageAware::class)->map(static fn (StorageAware $f): string => $f->getStorageName());

            $join = '';
            foreach ($pks as $pk) {
                $scoreQuery->addGroupBy($pk);

                $pk = EntityDefinitionQueryHelper::escape($pk);
                $scoreQuery->addSelect($escapedTable . '.' . $pk);

                $join .= \sprintf('score_table.%s = %s.%s AND ', $pk, $escapedTable, $pk);
            }

            // Remove remaining AND
            $join = substr($join, 0, -4);

            foreach ($scoreQuery->getParameters() as $key => $value) {
                $query->setParameter($key, $value, $scoreQuery->getParameterType($key));
            }

            $query->join(
                EntityDefinitionQueryHelper::escape($table),
                '(' . $scoreQuery->getSQL() . ')',
                'score_table',
                $join
            );
        }

        foreach ($aggregation->getFields() as $fieldName) {
            $this->queryHelper->resolveAccessor($fieldName, $definition, $table, $query, $context, $aggregation);
        }

        $query->resetGroupBy();

        $this->extendQuery($aggregation, $query, $definition, $context, [], $countQuery);

        if ($keys !== null) {
            $this->restrictToKeys($aggregation, $keys, $query, $definition, $context);
            $query->setMaxResults($this->getNestedLimit($aggregation));
        }

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * @return array<int, TermsAggregation|DateHistogramAggregation>
     */
    private function getBucketsCountedSeparately(Aggregation $aggregation, EntityDefinition $definition): array
    {
        $buckets = [];
        $groupFields = [];
        $bucket = $this->skipFilters($aggregation);

        for ($depth = 0; $bucket instanceof TermsAggregation || $bucket instanceof DateHistogramAggregation; ++$depth) {
            $groupFields[] = $bucket->getField();
            $child = $this->skipFilters($bucket->getAggregation());

            $limited = $depth === 0 && $this->isLimited($bucket);
            if ($this->isBucketing($child) && ($limited || $this->addsToManyAssociation($bucket->getAggregation(), $groupFields, $definition))) {
                $buckets[$depth] = $bucket;
            }

            $bucket = $child;
        }

        return $buckets;
    }

    private function withoutChildren(Aggregation $aggregation, BucketAggregation $bucket): Aggregation
    {
        \assert($aggregation instanceof BucketAggregation);

        if ($aggregation !== $bucket) {
            $child = $aggregation->getAggregation();
            \assert($child !== null);

            return $this->copyBucket($aggregation, $this->withoutChildren($child, $bucket));
        }

        $filters = [];
        $child = $bucket->getAggregation();
        while ($child instanceof BucketAggregation) {
            if ($child instanceof FilterAggregation) {
                $filters = [...$filters, ...$child->getFilter()];
            }

            $child = $child->getAggregation();
        }

        $copy = $this->copyBucket($bucket, null);

        return $filters === [] ? $copy : new FilterAggregation($bucket->getName(), $copy, $filters);
    }

    private function copyBucket(BucketAggregation $aggregation, ?Aggregation $child): BucketAggregation
    {
        return match (true) {
            $aggregation instanceof TermsAggregation => new TermsAggregation($aggregation->getName(), $aggregation->getField(), $aggregation->getLimit(), $aggregation->getSorting(), $child),
            $aggregation instanceof DateHistogramAggregation => new DateHistogramAggregation($aggregation->getName(), $aggregation->getField(), $aggregation->getInterval(), $aggregation->getSorting(), $child, $aggregation->getFormat(), $aggregation->getTimeZone()),
            $aggregation instanceof FilterAggregation && $child !== null => new FilterAggregation($aggregation->getName(), $child, $aggregation->getFilter()),
            default => throw DataAbstractionLayerException::invalidAggregationQuery(\sprintf('Aggregation of type %s not supported', $aggregation::class)),
        };
    }

    /**
     * @param list<mixed> $keys
     */
    private function restrictToKeys(Aggregation $aggregation, array $keys, QueryBuilder $query, EntityDefinition $definition, Context $context): void
    {
        $bucket = $this->skipFilters($aggregation);
        \assert($bucket !== null);

        $accessor = $this->queryHelper->getFieldAccessor($bucket->getField(), $definition, $definition->getEntityName(), $context);
        $field = $this->queryHelper::getField($bucket->getField(), $definition, $definition->getEntityName());
        if ($field instanceof FloatField || $field instanceof ListField) {
            $accessor = 'CAST(' . $accessor . ' AS CHAR)';
        }

        $values = [];
        $conditions = [];
        foreach ($keys as $key) {
            if ($key === null) {
                $conditions[] = $accessor . ' IS NULL';

                continue;
            }

            \assert(\is_scalar($key));
            $values[] = (string) $key;
        }

        if ($values !== []) {
            if ($field instanceof FkField || $field instanceof IdField) {
                $query->setParameter('bucketKeys', Uuid::fromHexToBytesList($values), ArrayParameterType::BINARY);
            } else {
                $query->setParameter('bucketKeys', $values, ArrayParameterType::STRING);
            }

            $conditions[] = $accessor . ' IN (:bucketKeys)';
        }

        if ($conditions !== []) {
            $query->andWhere('(' . implode(' OR ', $conditions) . ')');
        }
    }

    private function skipFilters(?Aggregation $aggregation): ?Aggregation
    {
        while ($aggregation instanceof FilterAggregation) {
            $aggregation = $aggregation->getAggregation();
        }

        return $aggregation;
    }

    /**
     * @phpstan-assert-if-true TermsAggregation $aggregation
     */
    private function isLimited(?Aggregation $aggregation): bool
    {
        return $aggregation instanceof TermsAggregation && $aggregation->getLimit();
    }

    private function getNestedLimit(Aggregation $aggregation): ?int
    {
        $limit = null;
        $bucket = $this->skipFilters($aggregation);
        while ($bucket instanceof BucketAggregation) {
            $bucket = $this->skipFilters($bucket->getAggregation());
            if ($this->isLimited($bucket)) {
                $limit = $bucket->getLimit();
            }
        }

        return $limit;
    }

    private function isBucketing(?Aggregation $aggregation): bool
    {
        return $aggregation instanceof TermsAggregation
            || $aggregation instanceof DateHistogramAggregation
            || $aggregation instanceof EntityAggregation;
    }

    /**
     * @param list<string> $groupFields
     */
    private function addsToManyAssociation(?Aggregation $child, array $groupFields, EntityDefinition $definition): bool
    {
        if ($child === null) {
            return false;
        }

        $added = array_diff_key(
            $this->getToManyAssociations(array_values($child->getFields()), $definition),
            $this->getToManyAssociations($groupFields, $definition)
        );

        return $added !== [];
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, ManyToManyAssociationField|OneToManyAssociationField>
     */
    private function getToManyAssociations(array $fields, EntityDefinition $definition): array
    {
        $associations = [];
        foreach ($fields as $field) {
            $path = $definition->getEntityName();
            foreach (EntityDefinitionQueryHelper::getFieldsOfAccessor($definition, $field, false) as $part) {
                if (!$part instanceof AssociationField) {
                    break;
                }

                $path .= '.' . $part->getPropertyName();
                if ($part instanceof ManyToManyAssociationField || $part instanceof OneToManyAssociationField) {
                    $associations[$path] = $part;
                }
            }
        }

        return $associations;
    }

    /**
     * @param list<string> $groupFields
     */
    private function getCountAccessor(BucketAggregation $aggregation, array $groupFields, EntityDefinition $definition, Context $context): string
    {
        $root = $definition->getEntityName();
        $accessors = [$this->queryHelper->getFieldAccessor('id', $definition, $root, $context)];

        $child = $aggregation->getAggregation();
        if ($this->isBucketing($this->skipFilters($child)) || !$this->addsToManyAssociation($child, $groupFields, $definition)) {
            return \sprintf('COUNT(%s)', $accessors[0]);
        }

        foreach ($this->getToManyAssociations($groupFields, $definition) as $path => $association) {
            $reference = $association instanceof ManyToManyAssociationField ? $association->getToManyReferenceDefinition() : $association->getReferenceDefinition();
            foreach ($reference->getPrimaryKeys() as $primaryKey) {
                $accessors[] = \sprintf('IFNULL(%s, \'\')', $this->queryHelper->getFieldAccessor($path . '.' . $primaryKey->getPropertyName(), $definition, $root, $context));
            }
        }

        return \sprintf('COUNT(DISTINCT %s)', implode(', ', $accessors));
    }

    private function findToManyPath(Aggregation $aggregation, EntityDefinition $definition): ?string
    {
        $fields = EntityDefinitionQueryHelper::getFieldsOfAccessor($definition, $aggregation->getField(), false);

        if ($fields === []) {
            return null;
        }

        // contains later the path to the first to many association
        $path = [$definition->getEntityName()];

        $found = false;

        foreach ($fields as $field) {
            if (!$field instanceof AssociationField) {
                break;
            }

            // if to many not already detected, continue with path building
            $path[] = $field->getPropertyName();

            if ($field instanceof ManyToManyAssociationField || $field instanceof OneToManyAssociationField) {
                $found = true;
            }
        }

        if ($found) {
            return implode('.', $path);
        }

        return null;
    }

    /**
     * @param list<string> $groupFields
     */
    private function extendQuery(
        Aggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context,
        array $groupFields = [],
        bool $countQuery = false
    ): void {
        match (true) {
            $aggregation instanceof DateHistogramAggregation => $this->parseDateHistogramAggregation($aggregation, $query, $definition, $context, $groupFields, $countQuery),
            $aggregation instanceof TermsAggregation => $this->parseTermsAggregation($aggregation, $query, $definition, $context, $groupFields, $countQuery),
            $aggregation instanceof FilterAggregation => $this->parseFilterAggregation($aggregation, $query, $definition, $context, $groupFields, $countQuery),
            $aggregation instanceof AvgAggregation => $this->parseAvgAggregation($aggregation, $query, $definition, $context),
            $aggregation instanceof SumAggregation => $this->parseSumAggregation($aggregation, $query, $definition, $context),
            $aggregation instanceof MaxAggregation => $this->parseMaxAggregation($aggregation, $query, $definition, $context),
            $aggregation instanceof MinAggregation => $this->parseMinAggregation($aggregation, $query, $definition, $context),
            $aggregation instanceof CountAggregation => $this->parseCountAggregation($aggregation, $query, $definition, $context),
            $aggregation instanceof StatsAggregation => $this->parseStatsAggregation($aggregation, $query, $definition, $context),
            $aggregation instanceof EntityAggregation => $this->parseEntityAggregation($aggregation, $query, $definition, $context),
            $aggregation instanceof RangeAggregation => $this->parseRangeAggregation($aggregation, $query, $definition, $context),
            default => throw DataAbstractionLayerException::invalidAggregationQuery(\sprintf('Aggregation of type %s not supported', $aggregation::class)),
        };
    }

    /**
     * @param list<string> $groupFields
     */
    private function parseFilterAggregation(
        FilterAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context,
        array $groupFields,
        bool $countQuery
    ): void {
        if ($aggregation->getFilter() !== []) {
            $this->criteriaQueryBuilder->addFilter($definition, new MultiFilter(MultiFilter::CONNECTION_AND, $aggregation->getFilter()), $query, $context);
        }

        $aggregationStruct = $aggregation->getAggregation();
        \assert($aggregationStruct !== null, 'FilterAggregation always have an aggregation');

        $this->extendQuery($aggregationStruct, $query, $definition, $context, $groupFields, $countQuery);
    }

    /**
     * @param list<string> $groupFields
     */
    private function parseDateHistogramAggregation(
        DateHistogramAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context,
        array $groupFields,
        bool $countQuery
    ): void {
        $groupFields[] = $aggregation->getField();
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);

        // @deprecated tag:v6.8.0 - time zone support always enabled, remove if, but keep content
        if (($this->timeZoneSupportEnabled || Feature::isActive('v6.8.0.0')) && $aggregation->getTimeZone()) {
            $accessor = 'CONVERT_TZ(' . $accessor . ', "UTC", "' . $aggregation->getTimeZone() . '")';
        }

        $groupBy = match ($aggregation->getInterval()) {
            DateHistogramAggregation::PER_MINUTE => 'DATE_FORMAT(' . $accessor . ', \'%Y-%m-%d %H:%i\')',
            DateHistogramAggregation::PER_HOUR => 'DATE_FORMAT(' . $accessor . ', \'%Y-%m-%d %H\')',
            DateHistogramAggregation::PER_DAY => 'DATE_FORMAT(' . $accessor . ', \'%Y-%m-%d\')',
            DateHistogramAggregation::PER_WEEK => 'DATE_FORMAT(' . $accessor . ', \'%Y-%v\')',
            DateHistogramAggregation::PER_MONTH => 'DATE_FORMAT(' . $accessor . ', \'%Y-%m\')',
            DateHistogramAggregation::PER_QUARTER => 'CONCAT(DATE_FORMAT(' . $accessor . ', \'%Y\'), \'-\', QUARTER(' . $accessor . '))',
            DateHistogramAggregation::PER_YEAR => 'DATE_FORMAT(' . $accessor . ', \'%Y\')',
            default => throw throw DataAbstractionLayerException::invalidDateFormat($aggregation->getInterval(), DateHistogramAggregation::ALLOWED_INTERVALS),
        };
        $query->addGroupBy($groupBy);

        $key = $aggregation->getName() . '.key';
        $query->addSelect(\sprintf('MIN(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($key)));

        $key = $aggregation->getName() . '.count';
        $countAccessor = $this->getCountAccessor($aggregation, $groupFields, $definition, $context);
        $query->addSelect(\sprintf('%s as %s', $countAccessor, EntityDefinitionQueryHelper::escape($key)));

        if ($aggregation->getSorting()) {
            $this->addSorting($aggregation->getSorting(), $countAccessor, $definition, $query, $context);
        } else {
            $query->addOrderBy($accessor);
        }

        if ($aggregation->getAggregation()) {
            $this->extendQuery($aggregation->getAggregation(), $query, $definition, $context, $groupFields, $countQuery);
        }
    }

    /**
     * @param list<string> $groupFields
     */
    private function parseTermsAggregation(
        TermsAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context,
        array $groupFields,
        bool $countQuery
    ): void {
        $groupFields[] = $aggregation->getField();
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);
        $query->addGroupBy($accessor);

        $key = $aggregation->getName() . '.key';

        $field = $this->queryHelper::getField($aggregation->getField(), $definition, $definition->getEntityName());
        $keyAccessor = $field instanceof FkField || $field instanceof IdField ? 'LOWER(HEX(' . $accessor . '))' : $accessor;

        $query->addSelect(\sprintf('%s as %s', $keyAccessor, EntityDefinitionQueryHelper::escape($key)));

        if (($countQuery || $this->isBucketing($this->skipFilters($aggregation->getAggregation()))) && $this->isText($field)) {
            $query->addSelect(\sprintf('HEX(WEIGHT_STRING(RTRIM(MIN(%s)))) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName() . '.match')));
        }

        if ($countQuery && ($field instanceof FloatField || $field instanceof ListField)) {
            $length = $field instanceof FloatField ? '(64)' : '';
            $query->addSelect(\sprintf('MIN(CAST(%s AS CHAR%s)) as %s', $accessor, $length, EntityDefinitionQueryHelper::escape($aggregation->getName() . '.restrict')));
        }

        $key = $aggregation->getName() . '.count';

        $countAccessor = $this->getCountAccessor($aggregation, $groupFields, $definition, $context);
        $query->addSelect(\sprintf('%s as %s', $countAccessor, EntityDefinitionQueryHelper::escape($key)));

        if ($aggregation->getLimit()) {
            $query->setMaxResults($aggregation->getLimit());
        }

        if ($aggregation->getSorting()) {
            $this->addSorting($aggregation->getSorting(), $countAccessor, $definition, $query, $context);
        }

        if ($aggregation->getAggregation()) {
            $this->extendQuery($aggregation->getAggregation(), $query, $definition, $context, $groupFields, $countQuery);
        }
    }

    private function parseAvgAggregation(
        AvgAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context
    ): void {
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);

        $query->addSelect(\sprintf('AVG(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName())));
    }

    private function parseSumAggregation(
        SumAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context
    ): void {
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);

        $query->addSelect(\sprintf('SUM(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName())));
    }

    private function parseMaxAggregation(
        MaxAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context
    ): void {
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);

        $query->addSelect(\sprintf('MAX(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName())));
    }

    private function parseMinAggregation(
        MinAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context
    ): void {
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);

        $query->addSelect(\sprintf('MIN(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName())));
    }

    private function parseCountAggregation(
        CountAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context
    ): void {
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);

        $query->addSelect(\sprintf('COUNT(DISTINCT %s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName())));
    }

    private function parseStatsAggregation(
        StatsAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context
    ): void {
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);

        if ($aggregation->fetchAvg()) {
            $query->addSelect(\sprintf('AVG(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName() . '.avg')));
        }
        if ($aggregation->fetchMin()) {
            $query->addSelect(\sprintf('MIN(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName() . '.min')));
        }
        if ($aggregation->fetchMax()) {
            $query->addSelect(\sprintf('MAX(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName() . '.max')));
        }
        if ($aggregation->fetchSum()) {
            $query->addSelect(\sprintf('SUM(%s) as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName() . '.sum')));
        }
    }

    private function parseRangeAggregation(
        RangeAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context
    ): void {
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);
        $field = $this->queryHelper::getField($aggregation->getField(), $definition, $definition->getEntityName());
        if ($field === null) {
            return;
        }

        if (!\in_array($field::class, self::$allowedRangeAggregationFields, true)) {
            throw DataAbstractionLayerException::notSupportedFieldForAggregation(RangeAggregation::class, $aggregation->getField(), $field::class, self::$allowedRangeAggregationFields);
        }
        // build SUM() with range criteria for each range and add it to select
        foreach ($aggregation->getRanges() as $range) {
            $id = $range['key'] ?? (($range['from'] ?? '*') . '-' . ($range['to'] ?? '*'));
            $sum = '1';
            if (isset($range['from'])) {
                $sum .= \sprintf(' AND %s >= %s', $accessor, (string) $range['from']);
            }
            if (isset($range['to'])) {
                $sum .= \sprintf(' AND %s < %s', $accessor, (string) $range['to']);
            }

            $query->addSelect(\sprintf('SUM(%s) as %s', $sum, EntityDefinitionQueryHelper::escape($aggregation->getName() . '.' . $id)));
        }
    }

    private function parseEntityAggregation(
        EntityAggregation $aggregation,
        QueryBuilder $query,
        EntityDefinition $definition,
        Context $context
    ): void {
        $accessor = $this->queryHelper->getFieldAccessor($aggregation->getField(), $definition, $definition->getEntityName(), $context);
        $query->addGroupBy($accessor);

        $accessor = 'LOWER(HEX(' . $accessor . '))';
        $query->addSelect(\sprintf('%s as %s', $accessor, EntityDefinitionQueryHelper::escape($aggregation->getName())));
    }

    /**
     * @param array<array<string, mixed>> $rows
     * @param array<int, list<array<string, mixed>>> $counts
     */
    private function hydrateResult(
        Aggregation $aggregation,
        EntityDefinition $definition,
        array $rows,
        Context $context,
        array $counts = []
    ): AggregationResult {
        $name = $aggregation->getName();

        switch (true) {
            case $aggregation instanceof DateHistogramAggregation:
                return $this->hydrateDateHistogramAggregation($aggregation, $definition, $rows, $context, $counts);

            case $aggregation instanceof TermsAggregation:
                return $this->hydrateTermsAggregation($aggregation, $definition, $rows, $context, $counts);

            case $aggregation instanceof FilterAggregation:
                $aggregationStruct = $aggregation->getAggregation();
                \assert($aggregationStruct !== null, 'FilterAggregation always have an aggregation');

                return $this->hydrateResult($aggregationStruct, $definition, $rows, $context, $counts);

            case $aggregation instanceof AvgAggregation:
                $value = isset($rows[0]) ? $rows[0][$name] : 0;

                return new AvgResult($aggregation->getName(), (float) $value);

            case $aggregation instanceof SumAggregation:
                $value = isset($rows[0]) ? $rows[0][$name] : 0;

                return new SumResult($aggregation->getName(), (float) $value);

            case $aggregation instanceof MaxAggregation:
                $value = isset($rows[0]) ? $rows[0][$name] : 0;

                return new MaxResult($aggregation->getName(), $value);

            case $aggregation instanceof MinAggregation:
                $value = isset($rows[0]) ? $rows[0][$name] : 0;

                return new MinResult($aggregation->getName(), $value);

            case $aggregation instanceof CountAggregation:
                $value = isset($rows[0]) ? $rows[0][$name] : 0;

                return new CountResult($aggregation->getName(), (int) $value);

            case $aggregation instanceof StatsAggregation:
                if ($rows === []) {
                    return new StatsResult($aggregation->getName(), 0, 0, 0.0, 0.0);
                }

                $min = $rows[0][$name . '.min'] ?? null;
                $max = $rows[0][$name . '.max'] ?? null;
                $avg = isset($rows[0][$name . '.avg']) ? (float) $rows[0][$name . '.avg'] : null;
                $sum = isset($rows[0][$name . '.sum']) ? (float) $rows[0][$name . '.sum'] : null;

                return new StatsResult($aggregation->getName(), $min, $max, $avg, $sum);

            case $aggregation instanceof EntityAggregation:
                return $this->hydrateEntityAggregation($aggregation, $rows, $context);
            case $aggregation instanceof RangeAggregation:
                return $this->hydrateRangeAggregation($aggregation, $rows);
            default:
                throw DataAbstractionLayerException::invalidAggregationQuery(\sprintf('Aggregation of type %s not supported', $aggregation::class));
        }
    }

    /**
     * @param array<array<string, mixed>> $rows
     */
    private function hydrateEntityAggregation(
        EntityAggregation $aggregation,
        array $rows,
        Context $context
    ): EntityResult {
        $ids = array_filter(array_column($rows, $aggregation->getName()));

        if ($ids === []) {
            return new EntityResult($aggregation->getName(), new EntityCollection());
        }

        $repository = $this->registry->getRepository($aggregation->getEntity());

        $criteria = new Criteria($ids);
        $criteria->setTitle($aggregation->getName() . '-aggregation');

        $entities = $repository->search($criteria, $context);

        return new EntityResult($aggregation->getName(), $entities->getEntities());
    }

    /**
     * @param array<array<string, mixed>> $rows
     * @param array<int, list<array<string, mixed>>> $counts
     */
    private function hydrateDateHistogramAggregation(
        DateHistogramAggregation $aggregation,
        EntityDefinition $definition,
        array $rows,
        Context $context,
        array $counts
    ): DateHistogramResult {
        $buckets = [];
        foreach ($this->groupBuckets($aggregation, $rows, $counts) as $bucketKey => $group) {
            $nested = null;

            if ($aggregation->getAggregation()) {
                $nested = $this->hydrateResult($aggregation->getAggregation(), $definition, $group['buckets'], $context, $group['counts']);
            }

            $key = $aggregation->getFormat() && \is_string($group['value']) ? (new \DateTime($group['value']))->format($aggregation->getFormat()) : (string) $bucketKey;

            $buckets[] = new Bucket($key, $group['count'], $nested);
        }

        return new DateHistogramResult($aggregation->getName(), $buckets);
    }

    /**
     * @param array<array<string, mixed>> $rows
     * @param array<int, list<array<string, mixed>>> $counts
     */
    private function hydrateTermsAggregation(
        TermsAggregation $aggregation,
        EntityDefinition $definition,
        array $rows,
        Context $context,
        array $counts
    ): TermsResult {
        $buckets = [];
        foreach ($this->groupBuckets($aggregation, $rows, $counts) as $group) {
            $nested = null;

            if ($aggregation->getAggregation()) {
                $nested = $this->hydrateResult($aggregation->getAggregation(), $definition, $group['buckets'], $context, $group['counts']);
            }

            $buckets[] = new Bucket((string) $group['value'], $group['count'], $nested);
        }

        return new TermsResult($aggregation->getName(), $buckets);
    }

    private function addSorting(
        FieldSorting $sorting,
        string $countAccessor,
        EntityDefinition $definition,
        QueryBuilder $query,
        Context $context
    ): void {
        if ($sorting->getField() !== '_count') {
            $this->criteriaQueryBuilder->addSortings($definition, new Criteria(), [$sorting], $query, $context);

            return;
        }

        $direction = $sorting->getDirection() === FieldSorting::ASCENDING ? FieldSorting::ASCENDING : FieldSorting::DESCENDING;

        $query->addOrderBy($countAccessor, $direction);
    }

    /**
     * @param array<array<string, mixed>> $rows
     * @param array<int, list<array<string, mixed>>> $counts
     *
     * @return array<array{value: mixed, count: int, buckets: list<array<string, mixed>>, counts: array<int, list<array<string, mixed>>>}>
     */
    private function groupBuckets(TermsAggregation|DateHistogramAggregation $aggregation, array $rows, array $counts): array
    {
        $valueKey = $aggregation->getName() . '.key';
        $countKey = $aggregation->getName() . '.count';

        $grouped = [];
        foreach ($rows as $row) {
            $key = $this->getGroupKey($aggregation, $row);
            if ($key === null) {
                continue;
            }

            $grouped[$key] ??= ['value' => $row[$valueKey], 'count' => 0, 'buckets' => [], 'counts' => []];
            $grouped[$key]['count'] += (int) $row[$countKey];

            if ($aggregation instanceof DateHistogramAggregation) {
                $grouped[$key]['value'] = min($grouped[$key]['value'], $row[$valueKey]);
            }

            if ($aggregation->getAggregation()) {
                $grouped[$key]['buckets'][] = $row;
            }
        }

        $totals = [];
        foreach ($counts as $depth => $countRows) {
            foreach ($countRows as $row) {
                $key = $this->getGroupKey($aggregation, $row);
                if ($key === null || !isset($grouped[$key])) {
                    continue;
                }

                if ($depth === 0) {
                    $totals[$key] = ($totals[$key] ?? 0) + (int) $row[$countKey];
                } else {
                    $grouped[$key]['counts'][$depth - 1][] = $row;
                }
            }
        }

        foreach ($grouped as $key => $group) {
            $grouped[$key]['count'] = $totals[$key] ?? $group['count'];
        }

        $sorting = $aggregation->getSorting();
        if ($sorting !== null && $sorting->getField() === '_count') {
            $direction = $sorting->getDirection() === FieldSorting::ASCENDING ? 1 : -1;
            uasort($grouped, static fn (array $a, array $b): int => $direction * ($a['count'] <=> $b['count']));
        }

        return $grouped;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function getGroupKey(TermsAggregation|DateHistogramAggregation $aggregation, array $row): ?string
    {
        $value = $row[$aggregation->getName() . '.key'];

        if ($aggregation instanceof DateHistogramAggregation) {
            return \is_string($value) ? self::formatDate($aggregation->getInterval(), new \DateTime($value)) : null;
        }

        $value = $row[$aggregation->getName() . '.match'] ?? $value;
        \assert($value === null || \is_scalar($value));

        // A bucket without a value is keyed by an empty string, null is deprecated as an array offset.
        return (string) $value;
    }

    private function isText(?Field $field): bool
    {
        return $field instanceof StringField
            || $field instanceof LongTextField
            || ($field instanceof JsonField && !$field instanceof ListField);
    }

    /**
     * @param array<array<string, string>> $rows
     */
    private function hydrateRangeAggregation(RangeAggregation $aggregation, array $rows): RangeResult
    {
        $ranges = [];

        $row = array_shift($rows);
        if ($row) {
            foreach ($aggregation->getRanges() as $range) {
                $ranges[(string) $range['key']] = (int) $row[\sprintf('%s.%s', $aggregation->getName(), (string) $range['key'])];
            }
        }

        return new RangeResult($aggregation->getName(), $ranges);
    }
}
