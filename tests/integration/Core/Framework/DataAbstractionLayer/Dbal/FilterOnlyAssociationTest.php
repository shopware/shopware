<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\CriteriaQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearcherInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SingleFieldFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\DataAbstractionLayerFieldTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('framework')]
class FilterOnlyAssociationTest extends TestCase
{
    use DataAbstractionLayerFieldTestBehaviour {
        tearDown as private tearDownDefinitions;
    }
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement('DROP TEMPORARY TABLE IF EXISTS `_test_unversioned_product_reference`');
        $this->tearDownDefinitions();
    }

    public function testExportEligibilityUsesExistsAndNotExistsAcrossKeysetPages(): void
    {
        $products = [
            (new ProductBuilder($this->ids, 'unrestricted'))->price(10)->visibility()->build(),
            (new ProductBuilder($this->ids, 'allowed'))->price(10)->visibility()->tag('allowed-rule')->tag('other-rule')->build(),
            (new ProductBuilder($this->ids, 'denied'))->price(10)->visibility()->tag('other-rule')->build(),
            (new ProductBuilder($this->ids, 'hidden'))->price(10)->tag('allowed-rule')->build(),
            (new ProductBuilder($this->ids, 'parent'))->price(10)->visibility()->tag('allowed-rule')->build(),
            (new ProductBuilder($this->ids, 'inherited'))->parent('parent')->build(),
            (new ProductBuilder($this->ids, 'overridden'))->parent('parent')->tag('other-rule')->build(),
            (new ProductBuilder($this->ids, 'free-parent'))->price(10)->visibility()->build(),
            (new ProductBuilder($this->ids, 'free-child'))->parent('free-parent')->build(),
            (new ProductBuilder($this->ids, 'restricted-allowed'))->price(10)->stock(2)->visibility()->category('export-channel')->build(),
            (new ProductBuilder($this->ids, 'restricted-denied'))->price(10)->stock(2)->visibility()->category('other-channel')->build(),
        ];
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create($products, $context);
        $context->setConsiderInheritance(true);

        // Tags stand in for the extension's rule association; the Boolean structure is the export's filter.
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('id', $this->ids->getList([
            'unrestricted', 'allowed', 'denied', 'hidden', 'parent', 'inherited', 'overridden', 'free-parent', 'free-child',
            'restricted-allowed', 'restricted-denied',
        ])));
        $criteria->addFilter(new ProductAvailableFilter(TestDefaults::SALES_CHANNEL));
        // A scalar discriminator plus a second membership association mirrors the bundle-channel restriction.
        $criteria->addFilter(new OrFilter([
            new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('stock', 2)]),
            new AndFilter([
                new EqualsFilter('stock', 2),
                new EqualsFilter('categories.id', $this->ids->get('export-channel')),
            ]),
        ]));
        $criteria->addFilter(new OrFilter([
            new AndFilter([
                new EqualsAnyFilter('parent.tags.id', [$this->ids->get('allowed-rule')]),
                new EqualsFilter('tags.id', null),
            ]),
            new EqualsAnyFilter('tags.id', [$this->ids->get('allowed-rule')]),
            new AndFilter([
                new EqualsFilter('parent.tags.id', null),
                new EqualsFilter('tags.id', null),
            ]),
        ]));
        $criteria->addSorting(new FieldSorting('autoIncrement'));
        $criteria->setLimit(2);

        $query = $this->buildQuery(clone $criteria, $context);
        static::assertFalse($query->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertStringContainsString('NOT EXISTS (', $query->getSQL());
        static::assertStringNotContainsString('GROUP BY', $query->getSQL());
        static::assertStringNotContainsString('MIN(', $query->getSQL());
        static::assertSame([['`product`.`auto_increment`', 'ASC']], $query->getOrderByPairs());

        $found = [];
        do {
            $page = static::getContainer()->get('product.repository')->searchIds($criteria, $context);
            $found = array_merge($found, $page->getIds());
            if ($page->getIds() !== []) {
                $data = $page->getData();
                $last = array_pop($data);
                static::assertNotNull($last);
                $criteria->setFilter('cursor', new RangeFilter('autoIncrement', [RangeFilter::GT => $last['autoIncrement']]));
            }
        } while ($page->getIds() !== []);

        static::assertEqualsCanonicalizing(array_values($this->ids->getList([
            'unrestricted', 'allowed', 'parent', 'inherited', 'free-parent', 'free-child', 'restricted-allowed',
        ])), $found);

        $criteria->setFilter('cursor', new RangeFilter('autoIncrement', [RangeFilter::GT => 0]));
        $criteria->addFilter(new EqualsFilter('parentId', null));
        $criteria->setLimit(10);
        static::assertEqualsCanonicalizing(array_values($this->ids->getList([
            'unrestricted', 'allowed', 'parent', 'free-parent', 'restricted-allowed',
        ])), array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));

        $criteria->resetFilters();
        $criteria->addFilter(new EqualsAnyFilter('id', $this->ids->getList(['inherited', 'overridden'])));
        $criteria->addFilter(new EqualsFilter('tags.id', $this->ids->get('allowed-rule')));
        static::assertSame([$this->ids->get('inherited')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));
    }

    public function testAssociationSortingCanBeAddedAfterAFilterOnlySearch(): void
    {
        $context = Context::createDefaultContext();
        $repository = static::getContainer()->get('product.repository');
        $repository->create([
            (new ProductBuilder($this->ids, 'last'))->price(10)->tag('z')->build(),
            (new ProductBuilder($this->ids, 'first'))->price(10)->tag('a')->build(),
            (new ProductBuilder($this->ids, 'excluded'))->price(10)->tag('other')->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['last', 'first', 'excluded']));
        $criteria->addFilter(new EqualsAnyFilter('tags.name', ['a', 'z']));
        $searcher = static::getContainer()->get(EntitySearcherInterface::class);
        $definition = static::getContainer()->get(ProductDefinition::class);

        static::assertEqualsCanonicalizing(
            array_values($this->ids->getList(['first', 'last'])),
            array_values($searcher->search($definition, $criteria, $context)->getIds())
        );

        $criteria->addSorting(new FieldSorting('tags.name'));

        static::assertSame(
            array_values($this->ids->getList(['first', 'last'])),
            array_values($searcher->search($definition, $criteria, $context)->getIds())
        );

        $criteria->resetSorting();

        static::assertEqualsCanonicalizing(
            array_values($this->ids->getList(['first', 'last'])),
            array_values($searcher->search($definition, $criteria, $context)->getIds())
        );
    }

    public function testToManyFilterUsesTheCustomVersionFieldOfAToOneAncestor(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'navigation-product'))->price(10)->category('navigation')->build(),
            (new ProductBuilder($this->ids, 'other-product'))->price(10)->category('other')->build(),
        ], $context);
        $repository = static::getContainer()->get('sales_channel.repository');
        $repository->update([[
            'id' => TestDefaults::SALES_CHANNEL,
            'navigationCategoryId' => $this->ids->get('navigation'),
            'navigationCategoryVersionId' => Defaults::LIVE_VERSION,
        ]], $context);
        $criteria = new Criteria([TestDefaults::SALES_CHANNEL]);
        $criteria->addFilter(new EqualsFilter('navigationCategory.products.id', $this->ids->get('navigation-product')));

        static::assertSame([TestDefaults::SALES_CHANNEL], $repository->searchIds($criteria, $context)->getIds());

        $criteria->resetFilters();
        $criteria->addFilter(new EqualsFilter('navigationCategory.products.id', $this->ids->get('other-product')));

        static::assertSame([], $repository->searchIds($criteria, $context)->getIds());
    }

    public function testPreResolvedScalarFiltersRemainUsable(): void
    {
        $context = Context::createDefaultContext();
        $repository = static::getContainer()->get('product.repository');
        $repository->create([
            (new ProductBuilder($this->ids, 'matching'))->price(10)->build(),
            (new ProductBuilder($this->ids, 'other'))->price(10)->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['matching', 'other']));
        $criteria->addFilter(new PreResolvedProductNumberFilter());

        static::assertSame([$this->ids->get('matching')], $repository->searchIds($criteria, $context)->getIds());
    }

    public function testVisibilityPredicatesMustMatchTheSameRow(): void
    {
        $context = Context::createDefaultContext();
        $connection = static::getContainer()->get(Connection::class);
        $salesChannel = $connection->fetchAssociative('SELECT * FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)]);
        static::assertIsArray($salesChannel);
        $salesChannel['id'] = Uuid::fromHexToBytes($this->ids->get('other-channel'));
        $salesChannel['access_key'] = $this->ids->get('other-access-key');
        $connection->insert('sales_channel', $salesChannel);

        $product = (new ProductBuilder($this->ids, 'visibility'))
            ->price(10)
            ->visibility(visibility: 10)
            ->visibility($this->ids->get('other-channel'), visibility: 30)
            ->build();
        static::getContainer()->get('product.repository')->create([$product], $context);
        $criteria = new Criteria([$this->ids->get('visibility')]);
        $criteria->addFilter(new ProductAvailableFilter(TestDefaults::SALES_CHANNEL, visibility: 30));

        $query = $this->buildQuery(clone $criteria, $context);
        static::assertFalse($query->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([], static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds());
    }

    public function testExplicitParentFallbackRequiresNoOwnAssignment(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'parent'))->price(10)->tag('allowed')->build(),
            (new ProductBuilder($this->ids, 'fallback'))->parent('parent')->build(),
            (new ProductBuilder($this->ids, 'override'))->parent('parent')->tag('denied')->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['fallback', 'override']));
        $criteria->addFilter(new AndFilter([
            new EqualsAnyFilter('parent.tags.id', [$this->ids->get('allowed')]),
            new EqualsFilter('tags.id', null),
        ]));

        static::assertFalse($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('fallback')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));
    }

    public function testNullChecksAndTheirNegationKeepUnassignedProducts(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'empty'))->price(10)->build(),
            (new ProductBuilder($this->ids, 'tagged'))->price(10)->tag('tag')->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['empty', 'tagged']));
        $criteria->addFilter(new EqualsFilter('tags.id', null));
        static::assertSame([$this->ids->get('empty')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));

        $criteria->addSorting(new FieldSorting('tags.name'));
        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('empty')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));
        $criteria->resetSorting();

        $criteria->resetFilters();
        $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('tags.id', null)]));
        static::assertSame([$this->ids->get('tagged')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));
    }

    public function testNullableAssociationValuesKeepTheirLeftJoin(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'empty'))->price(10)->build(),
            (new ProductBuilder($this->ids, 'tagged'))->price(10)->tag('tag')->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['empty', 'tagged']));
        $criteria->addFilter(new EqualsFilter('tags.createdAt', null));
        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('empty')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));

        $criteria->resetFilters();
        $criteria->addFilter(new EqualsFilter('tags.updatedAt', null));
        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertCount(2, static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds());

        $criteria->resetFilters();
        $criteria->addFilter(new EqualsAnyFilter('tags.id', [null, $this->ids->get('tag')]));
        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertCount(2, static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds());
    }

    public function testNullBelowAToManyAssociationKeepsIndividualMissingRows(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'parent'))->price(10)->build(),
            (new ProductBuilder($this->ids, 'without-manufacturer'))->parent('parent')->build(),
            (new ProductBuilder($this->ids, 'with-manufacturer'))->parent('parent')->manufacturer('manufacturer')->tag('assigned')->build(),
        ], $context);
        $criteria = new Criteria([$this->ids->get('parent')]);
        $criteria->addFilter(new EqualsFilter('children.manufacturer.id', null));

        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('parent')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));

        $criteria->resetFilters();
        $criteria->addFilter(new EqualsFilter('children.tags.id', null));
        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('parent')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));
    }

    public function testOneToManyAbsenceDoesNotMatchAssignedProducts(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'empty'))->price(10)->build(),
            (new ProductBuilder($this->ids, 'visible'))->price(10)->visibility()->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['empty', 'visible']));
        $criteria->addFilter(new EqualsFilter('visibilities.id', null));

        static::assertFalse($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('empty')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));
    }

    public function testChildrenFiltersUseTheParentReferenceVersion(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'parent'))->price(10)->build(),
            (new ProductBuilder($this->ids, 'child'))->parent('parent')->build(),
            (new ProductBuilder($this->ids, 'standalone'))->price(10)->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['parent', 'standalone']));
        $criteria->addFilter(new EqualsFilter('children.id', $this->ids->get('child')));

        static::assertFalse($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('parent')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));

        $criteria->resetFilters();
        $criteria->addFilter(new EqualsFilter('children.id', null));
        static::assertFalse($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('standalone')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));
    }

    public function testAbsenceIgnoresAssociationsInAnotherProductVersion(): void
    {
        $context = Context::createDefaultContext();
        $repository = static::getContainer()->get('product.repository');
        $repository->create([
            (new ProductBuilder($this->ids, 'versioned'))->price(10)->tag('draft-tag')->build(),
        ], $context);
        $versionId = $repository->createVersion($this->ids->get('versioned'), $context);
        static::getContainer()->get('product_tag.repository')->delete([[
            'productId' => $this->ids->get('versioned'),
            'productVersionId' => Defaults::LIVE_VERSION,
            'tagId' => $this->ids->get('draft-tag'),
        ]], $context);
        static::getContainer()->get('product_visibility.repository')->create([[
            'productId' => $this->ids->get('versioned'),
            'productVersionId' => $versionId,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'visibility' => 30,
        ]], $context->createWithVersionId($versionId));

        $criteria = new Criteria([$this->ids->get('versioned')]);
        $criteria->addFilter(new EqualsFilter('tags.id', null));
        $criteria->addFilter(new EqualsFilter('visibilities.id', null));
        static::assertSame([$this->ids->get('versioned')], array_values($repository->searchIds($criteria, $context)->getIds()));

        $criteria->resetFilters();
        $criteria->addFilter(new EqualsFilter('tags.id', $this->ids->get('draft-tag')));
        static::assertSame([], $repository->searchIds($criteria, $context)->getIds());
        $criteria->addFilter(new EqualsFilter('visibilities.salesChannelId', TestDefaults::SALES_CHANNEL));
        static::assertSame([$this->ids->get('versioned')], array_values($repository->searchIds($criteria, $context->createWithVersionId($versionId))->getIds()));
    }

    public function testDraftSearchKeepsTheLiveParentFallback(): void
    {
        $context = Context::createDefaultContext();
        $repository = static::getContainer()->get('product.repository');
        $repository->create([
            (new ProductBuilder($this->ids, 'parent'))->price(10)->tag('allowed')->build(),
            (new ProductBuilder($this->ids, 'child'))->parent('parent')->build(),
        ], $context);
        $versionId = $repository->createVersion($this->ids->get('child'), $context);
        $criteria = new Criteria([$this->ids->get('child')]);
        $criteria->addFilter(new EqualsFilter('parent.tags.id', $this->ids->get('allowed')));

        static::assertSame([$this->ids->get('child')], array_values($repository->searchIds($criteria, $context->createWithVersionId($versionId))->getIds()));
    }

    public function testReverseInheritedProductsUseTheirInheritedManufacturer(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'parent'))->price(10)->manufacturer('manufacturer')->build(),
            (new ProductBuilder($this->ids, 'child'))->parent('parent')->build(),
        ], $context);
        $context->setConsiderInheritance(true);
        $criteria = new Criteria([$this->ids->get('manufacturer')]);
        $criteria->addFilter(new EqualsFilter('products.id', $this->ids->get('child')));

        $query = $this->buildQuery(clone $criteria, $context, static::getContainer()->get(ProductManufacturerDefinition::class));
        static::assertStringContainsString('EXISTS (', $query->getSQL());
        static::assertFalse($query->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('manufacturer')], array_values(static::getContainer()->get('product_manufacturer.repository')->searchIds($criteria, $context)->getIds()));
    }

    public function testUnversionedProductReferencesOnlyMatchLiveAssociations(): void
    {
        $context = Context::createDefaultContext();
        $repository = static::getContainer()->get('product.repository');
        $repository->create([
            (new ProductBuilder($this->ids, 'live'))->price(10)->category('live-category')->build(),
            (new ProductBuilder($this->ids, 'draft-only'))->price(10)->category('draft-category')->build(),
        ], $context);
        $repository->createVersion($this->ids->get('draft-only'), $context);
        static::getContainer()->get('product_category.repository')->delete([[
            'productId' => $this->ids->get('draft-only'),
            'productVersionId' => Defaults::LIVE_VERSION,
            'categoryId' => $this->ids->get('draft-category'),
        ]], $context);

        $definition = $this->registerDefinition(UnversionedProductReferenceDefinition::class);
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('CREATE TEMPORARY TABLE `_test_unversioned_product_reference` (
            `id` BINARY(16) NOT NULL PRIMARY KEY,
            `product_id` BINARY(16) NOT NULL
        )');
        foreach (['live', 'draft-only'] as $product) {
            $connection->insert($definition->getEntityName(), [
                'id' => Uuid::fromHexToBytes($this->ids->get($product . '-reference')),
                'product_id' => Uuid::fromHexToBytes($this->ids->get($product)),
            ]);
        }

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('product.categories.id', $this->ids->getList(['live-category', 'draft-category'])));
        $query = $this->buildQuery($criteria, $context, $definition);

        static::assertStringContainsString('EXISTS (', $query->getSQL());
        static::assertFalse($query->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([Uuid::fromHexToBytes($this->ids->get('live-reference'))], $query->executeQuery()->fetchFirstColumn());
    }

    public function testAssociationSortingGroupingAndScoringKeepTheirJoin(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'many'))->price(10)->tag('a')->tag('z')->build(),
            (new ProductBuilder($this->ids, 'one'))->price(10)->tag('m')->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['many', 'one']));
        $criteria->addFilter(new EqualsAnyFilter('tags.name', ['a', 'm']));
        $criteria->addSorting(new FieldSorting('tags.name', FieldSorting::DESCENDING));
        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame(array_values($this->ids->getList(['one', 'many'])), array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));

        $criteria->resetSorting();
        $criteria->addGroupField(new FieldGrouping('tags.id'));
        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));

        $scored = new Criteria($this->ids->getList(['many', 'one']));
        $scored->addFilter(new EqualsFilter('tags.name', 'a'));
        $scored->addQuery(new ScoreQuery(new EqualsFilter('tags.name', 'a'), 10));
        static::assertTrue($this->buildQuery(clone $scored, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('many')], array_values(static::getContainer()->get('product.repository')->searchIds($scored, $context)->getIds()));

        $criteria->resetGroupFields();
        $criteria->addAggregation(new TermsAggregation('tags', 'tags.name'));
        $result = static::getContainer()->get('product.repository')->aggregate($criteria, $context)->get('tags');
        static::assertInstanceOf(TermsResult::class, $result);
        static::assertEqualsCanonicalizing(['a', 'm', 'z'], $result->getKeys());
    }

    public function testXorKeepsRowLevelSemantics(): void
    {
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'both'))->price(10)->tag('a')->tag('b')->build(),
            (new ProductBuilder($this->ids, 'empty'))->price(10)->build(),
        ], $context);
        $criteria = new Criteria($this->ids->getList(['both', 'empty']));
        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_XOR, [
            new EqualsFilter('tags.id', $this->ids->get('a')),
            new EqualsFilter('tags.id', $this->ids->get('b')),
        ]));

        static::assertTrue($this->buildQuery(clone $criteria, $context)->hasState(EntityDefinitionQueryHelper::HAS_TO_MANY_JOIN));
        static::assertSame([$this->ids->get('both')], array_values(static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds()));
    }

    private function buildQuery(Criteria $criteria, Context $context, ?EntityDefinition $definition = null): QueryBuilder
    {
        $definition ??= static::getContainer()->get(ProductDefinition::class);
        $root = $definition->getEntityName();
        $query = new QueryBuilder(static::getContainer()->get(Connection::class));
        $query->addSelect('`' . $root . '`.`id`');
        static::getContainer()->get(CriteriaQueryBuilder::class)->build($query, $definition, $criteria, $context);
        static::getContainer()->get(EntityDefinitionQueryHelper::class)->addGroupBy($definition, $criteria, $context, $query, $root);

        return $query;
    }
}

/**
 * @internal
 */
class UnversionedProductReferenceDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return '_test_unversioned_product_reference';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new FkField('product_id', 'productId', ProductDefinition::class))->addFlags(new Required()),
            new ManyToOneAssociationField('product', 'product_id', ProductDefinition::class),
        ]);
    }
}

/**
 * @internal
 */
class PreResolvedProductNumberFilter extends SingleFieldFilter
{
    public function __construct()
    {
        $this->setResolved('`product`.`product_number` = \'matching\'');
    }

    public function getField(): string
    {
        return 'productNumber';
    }

    public function getFields(): array
    {
        return [$this->getField()];
    }
}
