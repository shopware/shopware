<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

#[Package('inventory')]
class KeywordLoader
{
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
        $query = new QueryBuilder($this->connection);
        $query->select('keyword');
        $query->from('product_keyword_dictionary');

        $query->setTitle('search::detect-keywords');

        $counter = 0;
        $wheres = [];
        $index = 0;

        foreach ($tokenSlops as $slops) {
            $slopsWheres = [];
            foreach (['keyword' => $slops['normal'], 'reversed' => $slops['reversed']] as $column => $patterns) {
                if ($patterns === []) {
                    continue;
                }

                $likes = [];
                foreach ($patterns as $pattern) {
                    ++$counter;
                    $likes[] = $column . ' LIKE :reg' . $counter;
                    $query->setParameter('reg' . $counter, $pattern);
                }
                $condition = '(' . implode(' OR ', $likes) . ')';

                // Comparing each keyword of the dictionary with all patterns is expensive. A single comparison excludes most
                // of them, as the patterns of a token differ only after the first character.
                $prefix = $this->getCommonFirstCharacter($patterns);
                if ($prefix !== null) {
                    ++$counter;
                    $condition = '(' . $column . ' LIKE :reg' . $counter . ' AND ' . $condition . ')';
                    $query->setParameter('reg' . $counter, $prefix . '%');
                }

                $slopsWheres[] = $condition;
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

    /**
     * @param non-empty-list<string> $patterns
     */
    private function getCommonFirstCharacter(array $patterns): ?string
    {
        if (\count($patterns) === 1) {
            return null;
        }

        $first = mb_substr($patterns[0], 0, 1);
        // The backslash escapes the next character of the pattern, and a wildcard does not exclude any keyword
        if (\in_array($first, ['', '\\', '%', '_'], true)) {
            return null;
        }

        foreach ($patterns as $pattern) {
            if (!str_starts_with($pattern, $first)) {
                return null;
            }
        }

        return $first;
    }
}
