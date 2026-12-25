<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

#[Package('inventory')]
class KeywordLoader
{
    private const UNKNOWN_INDEX_ERROR = 1176;

    private const KEYWORD_LENGTH = 500;

    private const LOWEST_CHARACTER = "\t";

    private const HIGHEST_CHARACTER = "\u{10FFFF}";

    /**
     * @internal
     */
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param array<array{normal: list<string>, reversed: list<string>}> $tokenSlops
     *
     * @return list<list<string>>
     */
    public function fetch(array $tokenSlops, Context $context): array
    {
        $keywordSlops = array_filter(array_column($tokenSlops, 'normal'));
        $reversedSlops = array_filter(array_column($tokenSlops, 'reversed'));

        if ($reversedSlops === [] || $this->filterFullScans($reversedSlops) !== []) {
            return $this->fetchByTableScan($tokenSlops, $context);
        }

        try {
            return $this->fetchByIndexes($keywordSlops, $reversedSlops, \count($tokenSlops), $context);
        } catch (DriverException $e) {
            if ($e->getCode() !== self::UNKNOWN_INDEX_ERROR) {
                throw $e;
            }

            return $this->fetchByTableScan($tokenSlops, $context);
        }
    }

    /**
     * @param array<int, non-empty-list<string>> $keywordSlops
     * @param array<int, non-empty-list<string>> $reversedSlops
     *
     * @return list<list<string>>
     */
    private function fetchByIndexes(array $keywordSlops, array $reversedSlops, int $tokenCount, Context $context): array
    {
        $params = ['language' => Uuid::fromHexToBytes($context->getLanguageId())];

        $selects = [];
        foreach ($this->groupByScan($keywordSlops) as $slops) {
            $selects[] = $this->buildSelect('uniq.language_id_keyword', 'keyword', 'keyword', $slops, $params);
        }
        foreach ($reversedSlops as $token => $slops) {
            $selects[] = $this->buildSelect('idx.product_keyword_dictionary.language_id_reversed', 'reversed', 'REVERSE(reversed)', [$token => $slops], $params);
        }

        /** @var \Traversable<int, array{string, string, string}> $matches */
        $matches = $this->connection->iterateNumeric(
            '-- search::detect-keywords' . \PHP_EOL . implode(' UNION ALL ', $selects),
            $params
        );

        $noTokens = array_fill(0, $tokenCount, '0');
        $rows = [];
        foreach ($matches as [$sortKey, $keyword, $tokens]) {
            $rows[$sortKey] ??= [$keyword, ...$noTokens];
            foreach (explode(',', $tokens) as $token) {
                $rows[$sortKey][(int) $token + 1] = '1';
            }
        }
        ksort($rows, \SORT_STRING);

        return array_map(array_values(...), array_values($rows));
    }

    /**
     * @param non-empty-array<int, non-empty-list<string>> $slops
     * @param array<string, string> $params
     */
    private function buildSelect(string $index, string $column, string $keyword, array $slops, array &$params): string
    {
        $conditions = [];
        foreach ($slops as $token => $tokenSlops) {
            $likes = [];
            foreach ($tokenSlops as $slop) {
                $likes[] = $column . ' LIKE ' . $this->addParameter($slop, $params);
            }
            $conditions[$token] = implode(' OR ', $likes);
        }

        $token = array_key_first($slops);
        $tokens = '\'' . $token . '\'';
        $where = '(' . implode(' OR ', $conditions) . ')';

        if (\count($slops) > 1) {
            $flags = [];
            foreach ($conditions as $conditionToken => $condition) {
                $flags[] = \sprintf('IF (%s, \'%d\', NULL)', $condition, $conditionToken);
            }
            $tokens = 'CONCAT_WS(\',\', ' . implode(', ', $flags) . ')';
        }

        $prefix = \count($slops) === 1 ? $this->getLiteralPrefix($slops[$token]) : '';
        if ($prefix !== '') {
            $where = $this->buildRange($column, $prefix, $params) . ' AND IF (' . $where . ', 1, 0)';
        }

        return \sprintf(
            'SELECT WEIGHT_STRING(CONCAT(%1$s, \' \')), %1$s, %2$s FROM product_keyword_dictionary FORCE INDEX (`%3$s`) WHERE language_id = :language AND %4$s',
            $keyword,
            $tokens,
            $index,
            $where
        );
    }

    /**
     * @param array<string, string> $params
     */
    private function buildRange(string $column, string $prefix, array &$params): string
    {
        $padding = max(0, self::KEYWORD_LENGTH - mb_strlen($prefix));

        return \sprintf(
            '%s BETWEEN %s AND %s',
            $column,
            $this->addParameter($prefix . str_repeat(self::LOWEST_CHARACTER, $padding), $params),
            $this->addParameter($prefix . str_repeat(self::HIGHEST_CHARACTER, $padding), $params)
        );
    }

    /**
     * @param array<string, string> $params
     */
    private function addParameter(string $value, array &$params): string
    {
        $name = 'param' . \count($params);
        $params[$name] = $value;

        return ':' . $name;
    }

    /**
     * @param array<int, non-empty-list<string>> $slops
     *
     * @return list<non-empty-array<int, non-empty-list<string>>>
     */
    private function groupByScan(array $slops): array
    {
        $fullScans = $this->filterFullScans($slops);

        $groups = $fullScans === [] ? [] : [$fullScans];
        foreach (array_diff_key($slops, $fullScans) as $token => $tokenSlops) {
            $groups[] = [$token => $tokenSlops];
        }

        return $groups;
    }

    /**
     * @param array<int, non-empty-list<string>> $slops
     *
     * @return array<int, non-empty-list<string>>
     */
    private function filterFullScans(array $slops): array
    {
        return array_filter($slops, fn (array $tokenSlops): bool => $this->getLiteralPrefix($tokenSlops) === '');
    }

    /**
     * @param non-empty-list<string> $slops
     */
    private function getLiteralPrefix(array $slops): string
    {
        $prefix = substr($slops[0], 0, strcspn($slops[0], '%_\\'));
        foreach ($slops as $slop) {
            while (!str_starts_with($slop, $prefix)) {
                $prefix = mb_substr($prefix, 0, -1);
            }
        }

        return $prefix;
    }

    /**
     * @param array<array{normal: list<string>, reversed: list<string>}> $tokenSlops
     *
     * @return list<list<string>>
     */
    private function fetchByTableScan(array $tokenSlops, Context $context): array
    {
        $query = new QueryBuilder($this->connection);
        $query->select('keyword');
        $query->from('product_keyword_dictionary');

        $query->setTitle('search::detect-keywords');

        $counter = 0;
        $wheres = [];
        $index = 0;

        foreach ($tokenSlops as $slops) {
            $slopsWheres = [];
            foreach ($slops['normal'] as $slop) {
                ++$counter;
                $slopsWheres[] = 'keyword LIKE :reg' . $counter;
                $query->setParameter('reg' . $counter, $slop);
            }
            foreach ($slops['reversed'] as $slop) {
                ++$counter;
                $slopsWheres[] = 'reversed LIKE :reg' . $counter;
                $query->setParameter('reg' . $counter, $slop);
            }
            $query->addSelect('IF (' . implode(' OR ', $slopsWheres) . ', 1, 0) as \'' . $index++ . '\'');
            $wheres = array_merge($wheres, $slopsWheres);
        }

        $query->andWhere('language_id = :language');
        $query->andWhere('(' . implode(' OR ', $wheres) . ')');
        $query->addOrderBy('keyword', 'ASC');

        $query->setParameter('language', Uuid::fromHexToBytes($context->getLanguageId()));

        return $query->executeQuery()->fetchAllNumeric();
    }
}
