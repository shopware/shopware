<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\ContentSystem\DataLoader;

use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Search\AbstractProductSearchRoute;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoader;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeyKind;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeySpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ContentDataLoaderResult;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderConfigSpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderInputs;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 *
 * @final
 *
 * @extends AbstractContentDataLoader<ProductListingResult>
 */
#[Package('inventory')]
class ProductSearchDataLoader extends AbstractContentDataLoader
{
    public const SOURCE = 'product_search';

    public function __construct(
        private readonly AbstractProductSearchRoute $searchRoute
    ) {
    }

    public static function getRequirementType(): string
    {
        return self::SOURCE;
    }

    public function configSpecification(): LoaderConfigSpecification
    {
        return new LoaderConfigSpecification([
            new ConfigKeySpecification('searchTermProperty', ConfigKeyKind::PropertyReference, 'string', required: false, hasDefault: true, default: 'searchTerm'),
            new ConfigKeySpecification('associations', ConfigKeyKind::Literal, 'list<string>', required: false, hasDefault: true, default: []),
            new ConfigKeySpecification('associationOverride', ConfigKeyKind::PropertyReference, 'string', required: false, hasDefault: true, default: 'associations', referencedType: 'list<string>', mergesInto: 'associations'),
        ]);
    }

    public function load(
        LoaderInputs $inputs,
        DataRequirement $requirement,
        SalesChannelContext $context,
        Request $request
    ): ContentDataLoaderResult {
        $searchTerm = $inputs->stringOrNull('searchTermProperty');

        if ($searchTerm === null || $searchTerm === '') {
            return ContentDataLoaderResult::noLookup();
        }

        $criteria = $this->buildCriteria($inputs);

        $searchRequest = new Request();
        $searchRequest->request->set('search', $searchTerm);

        // Any ShopwareHttpException degrades the element to failedExternally(); everything else, such as a \TypeError
        // or a database driver failure, propagates. Why the catch is the covering ancestor and never an
        // enumerated union: src/Core/Framework/ContentSystem/Hydration/DataLoader/README.md#degradation-boundary
        // Known local throws: a stored term that survives the empty-string check above ("0", or whitespace
        // ProductSearchBuilder trims to empty) throws ProductException or RoutingException depending on the
        // v6.8.0.0 flag, and a default sorting naming a deleted sorting entity surfaces as
        // ProductException::sortingNotFoundException() out of SortingListingProcessor.
        try {
            $response = $this->searchRoute->load($searchRequest, $context, $criteria);
        } catch (ShopwareHttpException) {
            return ContentDataLoaderResult::failedExternally();
        }

        return ContentDataLoaderResult::cachedExternally($response->getListingResult());
    }

    private function buildCriteria(LoaderInputs $inputs): Criteria
    {
        $criteria = new Criteria();

        foreach ($inputs->stringList('associations') as $association) {
            $criteria->addAssociation($association);
        }

        return $criteria;
    }
}
