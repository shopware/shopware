<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

#[Package('inventory')]
class KeywordLoader
{
    private const TITLE = '-- search::detect-keywords' . \PHP_EOL;

    private const KEYWORD_LENGTH = 500;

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
        $params = ['language' => Uuid::fromHexToBytes($context->getLanguageId())];
        $keywordSlops = array_column($tokenSlops, 'normal');
        $reversedSlops = array_column($tokenSlops, 'reversed');

        if (array_filter($reversedSlops) === []) {
            $select = $this->buildSelect('keyword', 'keyword', $keywordSlops, $params);

            return $this->connection->fetchAllNumeric(self::TITLE . $select . ' ORDER BY keyword', $params);
        }

        $matches = $this->connection->iterateNumeric(
            self::TITLE
            . $this->buildSelect('keyword', 'WEIGHT_STRING(CONCAT(keyword, \' \')), keyword', $keywordSlops, $params)
            . ' UNION ALL '
            . $this->buildSelect('reversed', 'WEIGHT_STRING(CONCAT(REVERSE(reversed), \' \')), REVERSE(reversed)', $reversedSlops, $params),
            $params
        );

        $rows = [];
        foreach ($matches as $row) {
            $sortKey = array_shift($row);
            $rows[$sortKey] = isset($rows[$sortKey]) ? array_map(max(...), $rows[$sortKey], $row) : $row;
        }
        ksort($rows, \SORT_STRING);

        return array_values($rows);
    }

    /**
     * @param list<list<string>> $tokenSlops
     * @param array<string, string> $params
     */
    private function buildSelect(string $column, string $fields, array $tokenSlops, array &$params): string
    {
        $ranges = [];
        $conditions = [];
        foreach ($tokenSlops as $token => $slops) {
            if ($slops === []) {
                $conditions[] = 'FALSE';
                continue;
            }

            $likes = [];
            foreach ($slops as $i => $slop) {
                $likes[] = \sprintf('%s LIKE :%1$s_%d_%d', $column, $token, $i);
                $params[$column . '_' . $token . '_' . $i] = $slop;
            }
            $condition = '(' . implode(' OR ', $likes) . ')';

            $range = 'TRUE';
            $prefix = $this->getLiteralPrefix($slops);
            if ($prefix !== '') {
                $range = \sprintf('%s BETWEEN :%1$s_%d_from AND :%1$s_%2$d_to', $column, $token);
                $params[$column . '_' . $token . '_from'] = $prefix . str_repeat("\t", self::KEYWORD_LENGTH);
                $params[$column . '_' . $token . '_to'] = $prefix . str_repeat("\u{10FFFF}", self::KEYWORD_LENGTH);
                $condition = '(' . $range . ' AND ' . $condition . ')';
            }

            $ranges[] = $range;
            $conditions[] = $condition;
        }

        return \sprintf(
            'SELECT %s, %s FROM product_keyword_dictionary %s WHERE language_id = :language AND (%s) AND IF (%s, 1, 0)',
            $fields,
            implode(', ', $conditions),
            $column === 'keyword' ? 'FORCE INDEX (`uniq.language_id_keyword`)' : '',
            implode(' OR ', $ranges),
            implode(' OR ', $conditions)
        );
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
}
