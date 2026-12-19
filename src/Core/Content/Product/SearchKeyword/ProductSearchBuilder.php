<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SearchKeyword;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductException;
use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchPattern;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

#[Package('inventory')]
class ProductSearchBuilder implements ProductSearchBuilderInterface
{
    /**
     * @internal
     */
    public function __construct(
        private readonly ProductSearchTermInterpreterInterface $interpreter,
        private readonly LoggerInterface $logger,
        private readonly int $searchTermMaxLength,
        private readonly bool $searchKeywordIndexingEnabled = true,
    ) {
    }

    public function build(Request $request, Criteria $criteria, SalesChannelContext $context): void
    {
        $search = RequestParamHelper::get($request, 'search');

        if (\is_array($search)) {
            $term = implode(' ', $search);
        } else {
            $term = (string) $search;
        }

        $term = trim($term);
        if (mb_strlen($term) > $this->searchTermMaxLength) {
            $this->logger->notice(
                'The search term "{term}" was trimmed because it exceeded the maximum length of {maxLength} characters.',
                ['term' => $term, 'maxLength' => $this->searchTermMaxLength]
            );

            $term = mb_substr($term, 0, $this->searchTermMaxLength);
        }

        if ($term === '') {
            throw ProductException::missingRequestParameter('search');
        }

        if (!$this->searchKeywordIndexingEnabled) {
            $criteria->setTerm($term);

            return;
        }

        $pattern = $this->interpreter->interpret($term, $context->getContext());

        $queries = [];
        foreach ($pattern->getTerms() as $searchTerm) {
            $queries[] = new ScoreQuery(
                new EqualsFilter('product.searchKeywords.keyword', $searchTerm->getTerm()),
                $searchTerm->getScore(),
                'product.searchKeywords.ranking'
            );
        }
        $queries[] = new ScoreQuery(
            new OrFilter([
                new ContainsFilter('product.searchKeywords.keyword', $pattern->getOriginal()->getTerm()),
                new EqualsFilter('product.searchKeywords.keyword', $pattern->getOriginal()->getTerm()),
            ]),
            $pattern->getOriginal()->getScore(),
            'product.searchKeywords.ranking'
        );
        $criteria->addQuery(...$queries);

        if ($pattern->getBooleanClause() !== SearchPattern::BOOLEAN_CLAUSE_AND) {
            $keywordFilter = new AndFilter([
                new EqualsAnyFilter('product.searchKeywords.keyword', array_values($pattern->getAllTerms())),
                new EqualsFilter('product.searchKeywords.languageId', $context->getLanguageId()),
                new RangeFilter('product.searchKeywords.ranking', [RangeFilter::GTE => 1]),
            ]);
            $this->markScoredMatches($keywordFilter, $queries);

            $criteria->addFilter($keywordFilter);

            return;
        }

        foreach ($pattern->getTokenTerms() as $terms) {
            $criteria->addFilter(new AndFilter([
                new EqualsFilter('product.searchKeywords.languageId', $context->getLanguageId()),
                new EqualsAnyFilter('product.searchKeywords.keyword', $terms),
            ]));
        }
    }

    /**
     * @param list<ScoreQuery> $queries
     */
    private function markScoredMatches(AndFilter $keywordFilter, array $queries): void
    {
        $marker = new ScoredMatchesMarker(\count($queries));

        $keywordFilter->addExtension(ScoredMatchesMarker::EXTENSION_NAME, $marker);
        foreach ($queries as $query) {
            $query->addExtension(ScoredMatchesMarker::EXTENSION_NAME, $marker);
        }
    }
}
