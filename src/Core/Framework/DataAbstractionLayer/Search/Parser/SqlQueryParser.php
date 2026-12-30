<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Parser;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SingleFieldFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SuffixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class SqlQueryParser
{
    /**
     * A date with an optional time, fraction of up to six digits and UTC offset.
     * Matches `2024-01-31`, `2024-01-31 12:00:00`, `2024-01-31T12:00:00.123Z` and `2024-01-31T12:00:00.123456+02:00`.
     */
    private const ISO_DATE_TIME_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}(?:[T ][0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})?)?\z/';

    /**
     * @internal
     */
    public function __construct(
        private readonly EntityDefinitionQueryHelper $queryHelper,
        private readonly Connection $connection
    ) {
    }

    /**
     * @param list<ScoreQuery> $queries
     */
    public function parseRanking(
        array $queries,
        EntityDefinition $definition,
        string $root,
        Context $context
    ): ParseResult {
        $result = new ParseResult();

        foreach ($queries as $query) {
            $parsed = $this->parse($query->getQuery(), $definition, $context, $root);

            foreach ($parsed->getWheres() as $where) {
                if ($query->getScoreField()) {
                    $field = $this->queryHelper->getFieldAccessor(
                        $query->getScoreField(),
                        $definition,
                        $root,
                        $context
                    );

                    $result->addWhere(
                        \sprintf('IF(%s , %s * %s, 0)', $where, $this->connection->quote((string) $query->getScore()), $field)
                    );

                    continue;
                }

                $result->addWhere(
                    \sprintf('IF(%s , %s, 0)', $where, $this->connection->quote((string) $query->getScore()))
                );
            }

            foreach ($parsed->getParameters() as $key => $parameter) {
                $result->addParameter($key, $parameter, $parsed->getType($key));
            }
        }

        return $result;
    }

    public function parse(
        Filter $query,
        EntityDefinition $definition,
        Context $context,
        ?string $root = null,
        bool $negated = false
    ): ParseResult {
        if ($root === null) {
            $root = $definition->getEntityName();
        }

        if ($query instanceof SingleFieldFilter && $query->getResolved()) {
            $result = new ParseResult();
            $result->addWhere($query->getResolved());

            return $result;
        }

        return match (true) {
            $query instanceof EqualsFilter => $this->parseEqualsFilter($query, $definition, $root, $context, $negated),
            $query instanceof EqualsAnyFilter => $this->parseEqualsAnyFilter($query, $definition, $root, $context, $negated),
            $query instanceof ContainsFilter => $this->parseContainsFilter($query, $definition, $root, $context, $negated),
            $query instanceof PrefixFilter => $this->parsePrefixFilter($query, $definition, $root, $context, $negated),
            $query instanceof SuffixFilter => $this->parseSuffixFilter($query, $definition, $root, $context, $negated),
            $query instanceof RangeFilter => $this->parseRangeFilter($query, $definition, $root, $context, $negated),
            $query instanceof NotFilter => $this->parseNotFilter($query, $definition, $root, $context),
            $query instanceof MultiFilter => $this->parseMultiFilter($query, $definition, $root, $context, $negated),
            default => throw DataAbstractionLayerException::unsupportedQueryFilter($query::class),
        };
    }

    private function parseRangeFilter(
        RangeFilter $query,
        EntityDefinition $definition,
        string $root,
        Context $context,
        bool $negated
    ): ParseResult {
        $result = new ParseResult();

        $key = $this->getKey();

        [$field, $isJsonDateTime] = $this->queryHelper->getFieldAccessorForComparison($query->getField(), $definition, $root, $context);

        $where = [];

        if ($query->hasParameter(RangeFilter::GT)) {
            $placeholder = $this->addComparisonParameter($result, $key, $query->getParameter(RangeFilter::GT), $isJsonDateTime);
            $where[] = $field . ' > ' . $placeholder;
        } elseif ($query->hasParameter(RangeFilter::GTE)) {
            $placeholder = $this->addComparisonParameter($result, $key, $query->getParameter(RangeFilter::GTE), $isJsonDateTime);
            $where[] = $field . ' >= ' . $placeholder;
        }

        $key = $this->getKey();

        if ($query->hasParameter(RangeFilter::LT)) {
            $placeholder = $this->addComparisonParameter($result, $key, $query->getParameter(RangeFilter::LT), $isJsonDateTime);
            $where[] = $field . ' < ' . $placeholder;
        } elseif ($query->hasParameter(RangeFilter::LTE)) {
            $placeholder = $this->addComparisonParameter($result, $key, $query->getParameter(RangeFilter::LTE), $isJsonDateTime);
            $where[] = $field . ' <= ' . $placeholder;
        }

        $where = '(' . implode(' AND ', $where) . ')';
        $result->addWhere($this->buildNullSafeCondition($field, $where, $negated));

        return $result;
    }

    private function parseContainsFilter(ContainsFilter $query, EntityDefinition $definition, string $root, Context $context, bool $negated): ParseResult
    {
        $key = $this->getKey();

        $field = $this->queryHelper->getFieldAccessor($query->getField(), $definition, $root, $context);

        $result = new ParseResult();
        $result->addWhere($this->buildNullSafeCondition($field, $field . ' LIKE :' . $key, $negated));

        $escaped = addcslashes((string) $query->getValue(), '\\_%');
        $result->addParameter($key, '%' . $escaped . '%');

        return $result;
    }

    private function parsePrefixFilter(PrefixFilter $query, EntityDefinition $definition, string $root, Context $context, bool $negated): ParseResult
    {
        $key = $this->getKey();

        $field = $this->queryHelper->getFieldAccessor($query->getField(), $definition, $root, $context);

        $result = new ParseResult();
        $result->addWhere($this->buildNullSafeCondition($field, $field . ' LIKE :' . $key, $negated));

        $escaped = addcslashes($query->getValue(), '\\_%');
        $result->addParameter($key, $escaped . '%');

        return $result;
    }

    private function parseSuffixFilter(SuffixFilter $query, EntityDefinition $definition, string $root, Context $context, bool $negated): ParseResult
    {
        $key = $this->getKey();

        $field = $this->queryHelper->getFieldAccessor($query->getField(), $definition, $root, $context);

        $result = new ParseResult();
        $result->addWhere($this->buildNullSafeCondition($field, $field . ' LIKE :' . $key, $negated));

        $escaped = addcslashes($query->getValue(), '\\_%');
        $result->addParameter($key, '%' . $escaped);

        return $result;
    }

    private function parseEqualsAnyFilter(EqualsAnyFilter $query, EntityDefinition $definition, string $root, Context $context, bool $negated): ParseResult
    {
        $key = $this->getKey();
        $select = $this->queryHelper->getFieldAccessor($query->getField(), $definition, $root, $context);
        $field = $this->queryHelper->getField($query->getField(), $definition, $root);

        $result = new ParseResult();

        if ($field instanceof ListField) {
            $where = [];

            foreach ($query->getValue() as $value) {
                $key = $this->getKey();
                $where[] = \sprintf('JSON_CONTAINS(%s, JSON_ARRAY(%s))', $select, ':' . $key);
                $result->addParameter($key, $value);
            }

            if ($where === []) {
                $result->addWhere('1 = 0');

                return $result;
            }

            $result->addWhere($this->buildNullSafeCondition($select, '(' . implode(' OR ', $where) . ')', $negated));

            return $result;
        }

        $hasNulls = false;
        $value = [];
        foreach ($query->getValue() as $v) {
            if ($v === null) {
                $hasNulls = true;
                continue;
            }
            $value[] = $v;
        }
        if ($field instanceof IdField || $field instanceof FkField) {
            $value = array_filter(array_map(static fn (bool|float|int|string $id): string => Uuid::fromHexToBytes((string) $id), $value));
        }

        $where = [];
        if ($value !== []) {
            $result->addParameter($key, $value, ArrayParameterType::STRING);

            $where[] = $this->buildNullSafeCondition($select, $select . ' IN (:' . $key . ')', $negated && !$hasNulls);
        }

        if ($hasNulls) {
            $where[] = $select . ' IS NULL';
        }

        if ($where === []) {
            $result->addWhere('1 = 0');

            return $result;
        }

        $result->addWhere('(' . implode(' OR ', $where) . ')');

        return $result;
    }

    private function parseEqualsFilter(EqualsFilter $query, EntityDefinition $definition, string $root, Context $context, bool $negated): ParseResult
    {
        $key = $this->getKey();
        [$select, $isJsonDateTime] = $this->queryHelper->getFieldAccessorForComparison($query->getField(), $definition, $root, $context);
        $field = $this->queryHelper->getField($query->getField(), $definition, $root);

        $result = new ParseResult();

        if ($field instanceof ListField) {
            if ($query->getValue() === null) {
                $result->addWhere($select . ' IS NULL');

                return $result;
            }
            $result->addWhere($this->buildNullSafeCondition($select, 'JSON_CONTAINS(' . $select . ', JSON_ARRAY(:' . $key . '))', $negated));
            $result->addParameter($key, $query->getValue());

            return $result;
        }

        $value = $query->getValue();
        $operator = $negated || $value === null ? ' <=> ' : ' = ';
        if ($value !== null && ($field instanceof IdField || $field instanceof FkField)) {
            $value = Uuid::fromHexToBytes((string) $value);
        }

        $placeholder = $this->addComparisonParameter($result, $key, $value, $isJsonDateTime);
        $result->addWhere($select . $operator . $placeholder);

        return $result;
    }

    private function parseMultiFilter(MultiFilter $query, EntityDefinition $definition, string $root, Context $context, bool $negated): ParseResult
    {
        $result = $this->iterateNested($query, $definition, $root, $context, $negated);

        $wheres = $result->getWheres();

        $result->resetWheres();

        $glue = ' ' . $query->getOperator() . ' ';
        if ($wheres !== []) {
            $result->addWhere('(' . implode($glue, $wheres) . ')');
        }

        return $result;
    }

    private function parseNotFilter(NotFilter $query, EntityDefinition $definition, string $root, Context $context): ParseResult
    {
        $result = $this->iterateNested($query, $definition, $root, $context, true);

        $wheres = $result->getWheres();

        $result->resetWheres();

        $glue = ' ' . $query->getOperator() . ' ';

        if ($wheres !== []) {
            $result->addWhere('NOT (' . implode($glue, $wheres) . ')');
        }

        return $result;
    }

    private function iterateNested(MultiFilter $query, EntityDefinition $definition, string $root, Context $context, bool $negated): ParseResult
    {
        $result = new ParseResult();
        foreach ($query->getQueries() as $multiFilter) {
            $result = $result->merge(
                $this->parse($multiFilter, $definition, $context, $root, $negated)
            );
        }

        return $result;
    }

    private function buildNullSafeCondition(string $field, string $condition, bool $negated): string
    {
        return $negated ? '(' . $field . ' IS NOT NULL AND ' . $condition . ')' : $condition;
    }

    private function addComparisonParameter(ParseResult $result, string $key, string|bool|float|int|null $value, bool $isJsonDateTime): string
    {
        if ($isJsonDateTime && \is_string($value)) {
            $value = $this->normalizeDateTime($value);
        }

        $result->addParameter($key, $value);

        // Keep sub-millisecond bounds distinct from the millisecond precision of the JSON accessor.
        return $isJsonDateTime ? 'CAST(:' . $key . ' AS datetime(6))' : ':' . $key;
    }

    private function normalizeDateTime(string $value): string
    {
        if (!preg_match(self::ISO_DATE_TIME_PATTERN, $value)) {
            return $value;
        }

        // The DAL writes datetimes in UTC, so the filter value must use the same time zone.
        $utc = new \DateTimeZone('UTC');

        try {
            $date = new \DateTimeImmutable($value, $utc);
        } catch (\Exception) {
            return $value;
        }

        if (\DateTimeImmutable::getLastErrors() !== false) {
            return $value;
        }

        return $date->setTimezone($utc)->format('Y-m-d H:i:s.u');
    }

    private function getKey(): string
    {
        return 'param_' . Uuid::randomHex();
    }
}
