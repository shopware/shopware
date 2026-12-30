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

        if (array_filter(array_column($tokenSlops, 'reversed')) === []) {
            $select = $this->buildSelect('keyword', 'keyword', 'uniq.language_id_keyword', ['' => array_column($tokenSlops, 'normal')], $params);

            return $this->connection->fetchAllNumeric(self::TITLE . $select . ' ORDER BY keyword', $params);
        }

        $technicalSlops = $this->getTechnicalSlops($tokenSlops);
        $selects = [
            $this->buildSelect(
                'keyword',
                'WEIGHT_STRING(CONCAT(keyword, \' \')), keyword',
                'idx.product_keyword_dictionary.technical_keyword',
                ['is_technical = 0' => array_column($tokenSlops, 'normal'), 'is_technical = 1' => array_column($technicalSlops, 'normal')],
                $params
            ),
            $this->buildSelect(
                'reversed',
                'WEIGHT_STRING(CONCAT(REVERSE(reversed), \' \')), REVERSE(reversed)',
                'idx.product_keyword_dictionary.technical_reversed',
                ['is_technical = 0' => array_column($tokenSlops, 'reversed'), 'is_technical = 1' => array_column($technicalSlops, 'reversed')],
                $params
            ),
        ];

        $rows = [];
        foreach ($this->connection->iterateNumeric(self::TITLE . implode(' UNION ALL ', $selects), $params) as $row) {
            $sortKey = array_shift($row);
            $rows[$sortKey] = isset($rows[$sortKey]) ? array_map(max(...), $rows[$sortKey], $row) : $row;
        }
        ksort($rows, \SORT_STRING);

        return array_values($rows);
    }

    /**
     * @param array<array{normal: list<string>, reversed: list<string>}> $tokenSlops
     *
     * @return list<array{normal: list<string>, reversed: list<string>}>
     */
    private function getTechnicalSlops(array $tokenSlops): array
    {
        $technicalSlops = [];
        foreach ($tokenSlops as $token => $slops) {
            $technicalSlops[] = $slops['reversed'] === [] ? $slops : [
                'normal' => [$token . '%'],
                'reversed' => [implode('', array_reverse(mb_str_split((string) $token))) . '%'],
            ];
        }

        return $technicalSlops;
    }

    /**
     * @param array<string, list<list<string>>> $slopsByScope
     * @param array<string, string> $params
     */
    private function buildSelect(string $column, string $fields, string $index, array $slopsByScope, array &$params): string
    {
        $ranges = [];
        $conditions = [];
        foreach ($slopsByScope as $scope => $tokenSlops) {
            foreach ($tokenSlops as $token => $slops) {
                $conditions[$token] ??= [];
                if ($slops === []) {
                    continue;
                }

                $range = array_filter([$scope, $this->buildRange($column, $slops, $params)]);
                $likes = [];
                foreach ($slops as $slop) {
                    $likes[] = $column . ' LIKE ' . $this->addParameter($slop, $params);
                }

                $ranges[] = implode(' AND ', $range) ?: 'TRUE';
                $conditions[$token][] = implode(' AND ', [...$range, '(' . implode(' OR ', $likes) . ')']);
            }
        }
        $conditions = array_map(static fn (array $scopes): string => '(' . (implode(' OR ', $scopes) ?: 'FALSE') . ')', $conditions);

        $filter = '(' . implode(' OR ', $conditions) . ')';
        if (!\in_array('TRUE', $ranges, true)) {
            $filter = \sprintf('(%s) AND IF (%s, 1, 0)', implode(' OR ', $ranges), $filter);
        }

        return \sprintf(
            'SELECT %s, %s FROM product_keyword_dictionary FORCE INDEX (`%s`) WHERE language_id = :language AND %s',
            $fields,
            implode(', ', $conditions),
            $index,
            $filter
        );
    }

    /**
     * @param non-empty-list<string> $slops
     * @param array<string, string> $params
     */
    private function buildRange(string $column, array $slops, array &$params): string
    {
        $prefix = substr($slops[0], 0, strcspn($slops[0], '%_\\'));
        foreach ($slops as $slop) {
            while (!str_starts_with($slop, $prefix)) {
                $prefix = mb_substr($prefix, 0, -1);
            }
        }

        if ($prefix === '') {
            return '';
        }

        return \sprintf(
            '%s BETWEEN %s AND %s',
            $column,
            $this->addParameter($prefix . str_repeat("\t", self::KEYWORD_LENGTH), $params),
            $this->addParameter($prefix . str_repeat("\u{10FFFF}", self::KEYWORD_LENGTH), $params)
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
}
