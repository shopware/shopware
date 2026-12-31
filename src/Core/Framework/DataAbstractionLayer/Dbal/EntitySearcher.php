<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AutoIncrementField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearcherInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\CountSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\NumberRange\DataAbstractionLayer\NumberRangeField;

/**
 * Used for all search operations in the system.
 * The dbal entity searcher only joins and select fields which defined in sorting, filter or query classes.
 * Fields which are not necessary to determines which ids are affected are not fetched.
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Search\EntitySearcherTest
 *
 * @internal
 */
#[Package('framework')]
class EntitySearcher implements EntitySearcherInterface
{
    private const WINDOW_TOTAL = '_total';

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityDefinitionQueryHelper $queryHelper,
        private readonly CriteriaQueryBuilder $criteriaQueryBuilder
    ) {
    }

    public function search(EntityDefinition $definition, Criteria $criteria, Context $context): IdSearchResult
    {
        if ($criteria->getLimit() === 0) {
            return new IdSearchResult(0, [], $criteria, $context);
        }

        $table = $definition->getEntityName();

        $query = new QueryBuilder($this->connection);

        $fields = [];
        foreach ($definition->getFields() as $field) {
            if (!$field instanceof StorageAware || $field instanceof ReferenceVersionField || $field instanceof VersionField) {
                continue;
            }
            if ($field instanceof NumberRangeField) {
                $fields[$field->getStorageName()] = $field;

                continue;
            }
            if ($field instanceof AutoIncrementField) {
                $fields[$field->getStorageName()] = $field;

                continue;
            }
            if ($field->is(PrimaryKey::class)) {
                $fields[$field->getStorageName()] = $field;
            }
        }

        foreach ($fields as $field) {
            $query->addSelect(
                EntityDefinitionQueryHelper::escape($table) . '.' . EntityDefinitionQueryHelper::escape($field->getStorageName())
            );
        }

        $query = $this->criteriaQueryBuilder->build($query, $definition, $criteria, $context);

        if ($criteria->getIds() !== []) {
            $this->queryHelper->addIdCondition($criteria, $definition, $query);
        }

        $scored = $query->hasState(Criteria::SCORE_FIELD);
        $hasGroupBy = $criteria->getGroupFields() !== [] || $query->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN);
        $isSortingRanked = !$scored
            && $criteria->getGroupFields() !== []
            && $criteria->hasState(Criteria::STATE_SORTING_RANKED_GROUPING);

        if ($scored && $criteria->getGroupFields() !== []) {
            $query = $this->buildScoreRankedQuery($query, $definition, $criteria, $context, $table, $fields);
        } else {
            $this->queryHelper->addGroupBy($definition, $criteria, $context, $query, $table);
        }

        $groupColumns = [];
        if ($isSortingRanked) {
            $groupColumns = $this->addGroupSelects($query, $definition, $criteria, $context, $table);
        }

        $countQuery = clone $query;
        if (($scored || ($hasGroupBy && $this->hasUniqueSorting($criteria, $definition)))
            && $criteria->getTotalCountMode() === Criteria::TOTAL_COUNT_MODE_EXACT
            && $criteria->getLimit() !== null) {
            $columns = array_keys($fields);
            if ($scored) {
                $columns[] = Criteria::SCORE_FIELD;
            }

            $query = $this->buildWindowTotalQuery($query, [...$columns, ...$groupColumns]);
        }

        // add pagination
        if ($criteria->getOffset() !== null) {
            $query->setFirstResult($criteria->getOffset());
        }
        if ($criteria->getLimit() !== null) {
            $query->setMaxResults($criteria->getLimit());
        }

        $this->addTotalCountMode($criteria, $query);

        if ($criteria->getTitle()) {
            $query->setTitle($criteria->getTitle() . '::search-ids');
            $countQuery->setTitle($criteria->getTitle() . '::search-ids');
        }

        // execute and fetch ids
        $rows = $query->executeQuery()->fetchAllAssociative();

        $total = $this->getTotalCount($criteria, $countQuery, $rows, $hasGroupBy);

        if ($criteria->getTotalCountMode() === Criteria::TOTAL_COUNT_MODE_NEXT_PAGES) {
            $rows = \array_slice($rows, 0, $criteria->getLimit());
        }

        if ($isSortingRanked) {
            $rows = $this->selectFirstEntityOfGroups($rows, $definition, $criteria, $context, $table, $fields);
        }

        $converted = [];

        foreach ($rows as $row) {
            $pk = [];
            $data = [];

            foreach ($row as $storageName => $value) {
                $field = $fields[$storageName] ?? null;

                if (!$field) {
                    $data[$storageName] = $value;

                    continue;
                }

                $value = $field->getSerializer()->decode($field, $value);

                $data[$field->getPropertyName()] = $value;

                if (!$field->is(PrimaryKey::class)) {
                    continue;
                }

                $pk[$field->getPropertyName()] = $value;
            }

            unset($data[self::WINDOW_TOTAL]);

            $arrayKey = implode('-', $pk);

            if (\count($pk) === 1) {
                $pk = array_shift($pk);
            }

            $converted[$arrayKey] = [
                'primaryKey' => $pk,
                'data' => $data,
            ];
        }

        if ($criteria->useIdSorting()) {
            $converted = $this->sortByIdArray($criteria->getIds(), $converted);
        }

        return new IdSearchResult($total, $converted, $criteria, $context);
    }

    /**
     * Wraps a scored query with ROW_NUMBER() OVER(PARTITION BY ... ORDER BY _score DESC)
     * to guarantee the highest-scoring row is selected for each group.
     *
     * Grouping the scored query directly would aggregate the score over all entities of a group instead, so that
     * a group would score higher the more entities it contains - product variants grouped by `displayGroup` for
     * example, where a product with three variants scored three times as high as a comparable single product.
     *
     * With `Criteria::STATE_SORTING_RANKED_GROUPING`, the row is selected by the first sorting instead of the score.
     *
     * @param array<string, Field> $fields keyed by storage name
     */
    private function buildScoreRankedQuery(QueryBuilder $query, EntityDefinition $definition, Criteria $criteria, Context $context, string $table, array $fields): QueryBuilder
    {
        $rankingOrder = [];
        foreach ($fields as $storageName => $field) {
            if (!$field->is(PrimaryKey::class)) {
                continue;
            }

            $rankingOrder[] = 'inner_q.' . EntityDefinitionQueryHelper::escape($storageName) . ' ASC';
            $query->addGroupBy(
                EntityDefinitionQueryHelper::escape($table) . '.' . EntityDefinitionQueryHelper::escape($storageName)
            );
        }

        $partitionColumns = [];
        foreach (array_values($criteria->getGroupFields()) as $i => $grouping) {
            $accessor = $this->queryHelper->getFieldAccessor($grouping->getField(), $definition, $table, $context);
            $alias = '_group_' . $i;
            $query->addSelect($accessor . ' as `' . $alias . '`');
            $partitionColumns[] = 'inner_q.`' . $alias . '`';
        }

        $ranking = 'inner_q._score DESC';
        $firstSorting = $query->getOrderByPairs()[0] ?? null;
        if ($firstSorting !== null && $criteria->hasState(Criteria::STATE_SORTING_RANKED_GROUPING)) {
            [$expression, $direction] = $firstSorting;
            // createOuterQuery() selects the first sorting as `_sort_0`
            $column = $expression === Criteria::SCORE_FIELD ? Criteria::SCORE_FIELD : '_sort_0';
            $ranking = 'inner_q.' . EntityDefinitionQueryHelper::escape($column) . ' ' . $direction;
        }

        $outer = $this->createOuterQuery($query, [...array_keys($fields), Criteria::SCORE_FIELD], 'ranked');

        $innerSql = $query->getSQL();

        $outer->from(\sprintf(
            '(SELECT inner_q.*, ROW_NUMBER() OVER(PARTITION BY %s ORDER BY %s, %s) as _rn FROM (%s) inner_q)',
            implode(', ', $partitionColumns),
            $ranking,
            implode(', ', $rankingOrder),
            $innerSql
        ), 'ranked')->andWhere('ranked._rn = 1');

        $outer->setParameters($query->getParameters(), $query->getParameterTypes());

        return $outer;
    }

    private function hasUniqueSorting(Criteria $criteria, EntityDefinition $definition): bool
    {
        foreach ($criteria->getSorting() as $sorting) {
            if (!$sorting instanceof CountSorting && \in_array($sorting->getField(), ['id', $definition->getEntityName() . '.id'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $columns
     */
    private function buildWindowTotalQuery(QueryBuilder $query, array $columns): QueryBuilder
    {
        $outer = $this->createOuterQuery($query, [...$columns, self::WINDOW_TOTAL], 'counted');
        $query->orderBy('NULL');

        $outer->from(\sprintf(
            '(SELECT matched.*, COUNT(*) OVER() AS %s FROM (%s) matched)',
            EntityDefinitionQueryHelper::escape(self::WINDOW_TOTAL),
            $query->getSQL()
        ), 'counted')
            ->setParameters($query->getParameters(), $query->getParameterTypes());

        return $outer;
    }

    /**
     * @param list<string> $columns
     */
    private function createOuterQuery(QueryBuilder $query, array $columns, string $alias): QueryBuilder
    {
        $outer = new QueryBuilder($this->connection);

        foreach ($query->getOrderByPairs() as $i => [$expression, $direction]) {
            // the outer query cannot reach the table aliases the expression is built from, so it travels as a column
            $column = Criteria::SCORE_FIELD;
            if ($expression !== Criteria::SCORE_FIELD) {
                $column = '_sort_' . $i;
                $query->addSelect($expression . ' as ' . EntityDefinitionQueryHelper::escape($column));
            }

            $outer->addOrderBy($alias . '.' . EntityDefinitionQueryHelper::escape($column), $direction);
        }

        $query->resetOrderBy();

        foreach ($columns as $column) {
            $outer->addSelect($alias . '.' . EntityDefinitionQueryHelper::escape($column));
        }

        return $outer;
    }

    /**
     * @return list<string>
     */
    private function addGroupSelects(QueryBuilder $query, EntityDefinition $definition, Criteria $criteria, Context $context, string $table): array
    {
        $columns = [];
        foreach (array_values($criteria->getGroupFields()) as $i => $grouping) {
            $accessor = $this->queryHelper->getFieldAccessor($grouping->getField(), $definition, $table, $context);
            $column = '_group_' . $i;
            $query->addSelect($accessor . ' as `' . $column . '`');
            $columns[] = $column;
        }

        return $columns;
    }

    /**
     * Replaces the arbitrary entity MySQL returns for each group of the page with the first entity of the group in sorting order.
     * Only the groups of the page are queried.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, Field> $fields keyed by storage name
     *
     * @return list<array<string, mixed>>
     */
    private function selectFirstEntityOfGroups(array $rows, EntityDefinition $definition, Criteria $criteria, Context $context, string $table, array $fields): array
    {
        if ($rows === []) {
            return $rows;
        }

        $entities = clone $criteria;
        $entities->resetGroupFields();

        $query = new QueryBuilder($this->connection);
        foreach ($fields as $storageName => $field) {
            $query->addSelect(EntityDefinitionQueryHelper::escape($table) . '.' . EntityDefinitionQueryHelper::escape($storageName));
        }

        $query = $this->criteriaQueryBuilder->build($query, $definition, $entities, $context);

        if ($criteria->getIds() !== []) {
            $this->queryHelper->addIdCondition($criteria, $definition, $query);
        }

        $this->queryHelper->addGroupBy($definition, $entities, $context, $query, $table);

        $groupColumns = [];
        foreach (array_values($criteria->getGroupFields()) as $i => $grouping) {
            $accessor = $this->queryHelper->getFieldAccessor($grouping->getField(), $definition, $table, $context);
            $alias = '_group_' . $i;
            $groupColumns[] = $alias;

            $query->addSelect($accessor . ' as `' . $alias . '`');
            $query->andWhere($accessor . ' IN (:' . $alias . ')');
            $query->setParameter($alias, array_values(array_unique(array_column($rows, $alias))), ArrayParameterType::STRING);
        }

        foreach ($fields as $storageName => $field) {
            if ($field->is(PrimaryKey::class)) {
                $query->addOrderBy(EntityDefinitionQueryHelper::escape($table) . '.' . EntityDefinitionQueryHelper::escape($storageName));
            }
        }

        $first = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $entity) {
            $first[$this->getGroupKey($entity, $groupColumns)] ??= $entity;
        }

        $helperColumns = array_flip($groupColumns);

        return array_map(
            fn (array $row): array => array_diff_key($first[$this->getGroupKey($row, $groupColumns)] ?? $row, $helperColumns),
            $rows
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $groupColumns
     */
    private function getGroupKey(array $row, array $groupColumns): string
    {
        return implode('-', array_map(static fn (string $column): string => (string) $row[$column], $groupColumns));
    }

    private function addTotalCountMode(Criteria $criteria, QueryBuilder $query): void
    {
        if ($criteria->getTotalCountMode() !== Criteria::TOTAL_COUNT_MODE_NEXT_PAGES || $criteria->getLimit() === null) {
            return;
        }

        $query->setMaxResults($criteria->getNextPagesLimit());
    }

    /**
     * @param list<array<string, mixed>> $data
     */
    private function getTotalCount(Criteria $criteria, QueryBuilder $query, array $data, bool $grouped): int
    {
        if ($criteria->getTotalCountMode() !== Criteria::TOTAL_COUNT_MODE_EXACT
            && ($criteria->getTotalCountMode() !== Criteria::TOTAL_COUNT_MODE_NEXT_PAGES || $criteria->getLimit() !== null)) {
            return \count($data);
        }

        if (isset($data[0][self::WINDOW_TOTAL])) {
            return (int) $data[0][self::WINDOW_TOTAL];
        }

        $offset = $criteria->getOffset() ?? 0;
        $isPartialPage = $criteria->getLimit() === null || \count($data) < $criteria->getLimit();
        // A partial page is the last page, so the fetched rows already determine the exact total and no separate
        // COUNT(*) query is needed. An empty page with an offset does not: the total could be anything up to the
        // offset, so fall through to the count query for that case.
        if ($isPartialPage && ($data !== [] || $offset === 0)) {
            return $offset + \count($data);
        }

        if ($grouped) {
            $query->orderBy('NULL');
        } else {
            $query->resetOrderBy();
        }
        $query->setMaxResults(null);
        $query->setFirstResult(0);

        $total = new QueryBuilder($this->connection);
        $total->select('COUNT(*)')
            ->from(\sprintf('(%s) total', $query->getSQL()))
            ->setParameters($query->getParameters(), $query->getParameterTypes());

        return (int) $total->executeQuery()->fetchOne();
    }

    /**
     * @param array<string>|array<array<string, string>> $ids
     * @param array<string, array{primaryKey: string|array<string, string>, data: array<string, mixed>}> $data
     *
     * @return array<string, array{primaryKey: string|array<string, string>, data: array<string, mixed>}>
     */
    private function sortByIdArray(array $ids, array $data): array
    {
        $sorted = [];

        foreach ($ids as $id) {
            if (\is_array($id)) {
                $id = implode('-', $id);
            }

            if (\array_key_exists($id, $data)) {
                $sorted[$id] = $data[$id];
            }
        }

        return $sorted;
    }
}
