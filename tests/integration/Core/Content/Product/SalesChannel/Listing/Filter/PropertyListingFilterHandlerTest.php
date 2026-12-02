<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SalesChannel\Listing\Filter;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\Listing\Filter\PropertyListingFilterHandler;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('inventory')]
class PropertyListingFilterHandlerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testReduceAggregationsBuildGroupBucketsOnlyForTheWayProductsUseFilterableGroups(): void
    {
        $ids = new IdsCollection();

        (new ProductBuilder($ids, 'shirt'))
            ->price(10)
            ->property('cotton', 'material')
            ->property('blue', 'color')
            ->property('linen', 'fabric')
            ->variant((new ProductBuilder($ids, 'shirt-xl'))->option('xl', 'size')->option('red', 'color')->build())
            ->write(static::getContainer());

        $groupRepository = static::getContainer()->get('property_group.repository');
        $groupRepository->update([['id' => $ids->get('fabric'), 'filterable' => false]], Context::createDefaultContext());
        $groupRepository->create([
            ['id' => $ids->get('pattern'), 'name' => 'pattern', 'options' => [['id' => $ids->get('striped'), 'name' => 'striped']]],
        ], Context::createDefaultContext());

        $request = new Request([], [
            'properties' => $ids->get('cotton') . '|' . $ids->get('linen') . '|' . $ids->get('xl') . '|' . $ids->get('red') . '|' . $ids->get('striped'),
            'reduce-aggregations' => '1',
        ]);
        $request->setMethod(Request::METHOD_POST);

        $filter = static::getContainer()->get(PropertyListingFilterHandler::class)
            ->create($request, static::createStub(SalesChannelContext::class));

        static::assertNotNull($filter);
        static::assertEqualsCanonicalizing(
            [
                'properties-base',
                'options-base',
                'properties-group-' . $ids->get('material'),
                'options-group-' . $ids->get('size'),
                'properties-group-' . $ids->get('color'),
                'options-group-' . $ids->get('color'),
            ],
            array_map(static fn (Aggregation $aggregation): string => $aggregation->getName(), $filter->getAggregations())
        );
    }
}
