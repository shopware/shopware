<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Product;

use OpenSearchDSL\BuilderInterface;
use OpenSearchDSL\Query\Compound\BoolQuery;
use OpenSearchDSL\Query\TermLevel\ExistsQuery;
use OpenSearchDSL\Query\TermLevel\RangeQuery;
use OpenSearchDSL\Query\TermLevel\TermQuery;
use OpenSearchDSL\Query\TermLevel\TermsQuery;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;

/**
 * @internal - This class is part of the internal API, optimized for read and should not be used directly.
 */
#[Package('inventory')]
class ProductCriteriaParser extends CriteriaParser
{
    public function __construct(
        EntityDefinitionQueryHelper $helper,
        CustomFieldService $customFieldService,
        private readonly AbstractKeyValueStorage $storage,
        private readonly CriteriaParser $decorated,
        ?int $precisionThreshold = null,
        private readonly ?DisplayGroupKeySwitch $displayGroupKeySwitch = null,
    ) {
        parent::__construct($helper, $customFieldService, $storage, $precisionThreshold);
    }

    // @deprecated tag:v6.8.0 - Remove this override and the switch once the product index rebuild is mandatory.
    public function buildAccessor(EntityDefinition $definition, string $fieldName, Context $context): string
    {
        $accessor = parent::buildAccessor($definition, $fieldName, $context);
        if ($accessor === 'displayGroupKey'
            && $definition instanceof ProductDefinition
            && !Feature::isActive('v6.8.0.0')
            && !$this->displayGroupKeySwitch?->isActive()
        ) {
            // Decorators extending this parser may still call the constructor without the switch.
            if ($this->displayGroupKeySwitch === null && $this->decorated instanceof self) {
                return $this->decorated->buildAccessor($definition, $fieldName, $context);
            }

            return 'displayGroup';
        }

        return $accessor;
    }

    public function parseFilter(Filter $filter, EntityDefinition $definition, string $root, Context $context): BuilderInterface
    {
        if (!$definition instanceof ProductDefinition) {
            return parent::parseFilter($filter, $definition, $root, $context);
        }

        if ($filter instanceof ProductAvailableFilter) {
            /**
             * @deprecated tag:v6.8.0 - this if statement will be always true
             */
            if (!Feature::isActive('v6.8.0.0') && !$this->storage->has(ElasticsearchOptimizeSwitch::FLAG)) {
                return $this->decorated->parseFilter($filter, $definition, $root, $context);
            }

            $query = new BoolQuery();

            // Shopware\Administration\Controller\AdminProductStreamController::productStreamPreview() add ProductAvailableFilter
            // but remove active filter, so we need to check if active filter is added to the query
            foreach ($filter->getQueries() as $subFilter) {
                if ($subFilter instanceof EqualsFilter && \in_array($subFilter->getField(), ['product.active', 'active'], true)) {
                    $query->add(
                        new TermQuery('active', true),
                    );

                    break;
                }
            }

            $query->add(
                new RangeQuery('visibility_' . $filter->getSalesChannelId(), [RangeFilter::GTE => $filter->getVisibility()]),
            );

            return $query;
        }

        if ($filter instanceof EqualsFilter && \str_contains($filter->getField(), 'categoriesRo.id')) {
            /**
             * @deprecated tag:v6.8.0 - this if statement will be always true
             */
            if (!Feature::isActive('v6.8.0.0') && !$this->storage->has(ElasticsearchOptimizeSwitch::FLAG)) {
                return $this->decorated->parseFilter($filter, $definition, $root, $context);
            }

            if ($filter->getValue() === null) {
                return new BoolQuery([
                    BoolQuery::MUST_NOT => new ExistsQuery('categoryTree'),
                ]);
            }

            return new TermQuery('categoryTree', $filter->getValue());
        }

        if ($filter instanceof EqualsAnyFilter && \str_contains($filter->getField(), 'categoriesRo.id')) {
            /**
             * @deprecated tag:v6.8.0 - this if statement will be always true
             */
            if (!Feature::isActive('v6.8.0.0') && !$this->storage->has(ElasticsearchOptimizeSwitch::FLAG)) {
                return $this->decorated->parseFilter($filter, $definition, $root, $context);
            }

            return new TermsQuery('categoryTree', array_values($filter->getValue()));
        }

        return parent::parseFilter($filter, $definition, $root, $context);
    }
}
