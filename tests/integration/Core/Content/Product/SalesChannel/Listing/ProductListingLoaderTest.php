<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SalesChannel\Listing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\Events\ProductListingResolvePreviewEvent;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Search\ResolvedCriteriaProductSearchRoute;
use Shopware\Core\Content\Product\SalesChannel\Suggest\ProductSuggestRoute;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\TaxAddToSalesChannelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\CallableClass;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('inventory')]
class ProductListingLoaderTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;
    use TaxAddToSalesChannelTestBehaviour;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $productRepository;

    private ProductListingLoader $productListingLoader;

    private SalesChannelContext $salesChannelContext;

    private SystemConfigService $systemConfigService;

    private ?string $productId = null;

    private ?string $mainVariantId = null;

    /**
     * @var array<string>
     */
    private array $optionIds = [];

    /**
     * @var array<string>
     */
    private array $variantIds = [];

    /**
     * @var array<string>
     */
    private array $groupIds = [];

    protected function setUp(): void
    {
        $this->productRepository = static::getContainer()->get('product.repository');
        $this->productListingLoader = static::getContainer()->get(ProductListingLoader::class);
        $this->salesChannelContext = $this->createSalesChannelContext();
        $this->systemConfigService = static::getContainer()->get(SystemConfigService::class);

        parent::setUp();
    }

    public function testResolvePreviewEvent(): void
    {
        $ids = new IdsCollection();
        $product = (new ProductBuilder($ids, 'p1'))
            ->price(100)
            ->visibility()
            ->build();
        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $listener = $this->createMock(CallableClass::class);
        $listener->expects($this->once())->method('__invoke');
        EventHookDispatcher::fromContainer(static::getContainer())->on(ProductListingResolvePreviewEvent::class, $listener);
        $context = static::getContainer()->get(SalesChannelContextFactory::class)->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        $criteria = new Criteria($ids->getList(['p1']));
        $this->productListingLoader->load($criteria, $context);
    }

    public function testMainVariant(): void
    {
        $this->createProduct([], true);

        $listing = $this->fetchListing();

        static::assertSame(1, $listing->getTotal());

        $mainVariant = $listing->getEntities()->first();
        static::assertNotNull($mainVariant);

        static::assertSame($this->mainVariantId, $mainVariant->getId());
        static::assertContains($this->optionIds['red'], $mainVariant->getOptionIds() ?: []);
        static::assertContains($this->optionIds['l'], $mainVariant->getOptionIds() ?: []);
        static::assertTrue($mainVariant->hasExtension('search'));

        static::assertTrue($listing->getCriteria()->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));
    }

    public function testMainVariantInactive(): void
    {
        $this->createProduct([], true);

        // update main variant to be inactive
        $this->productRepository->update([[
            'id' => $this->mainVariantId,
            'active' => false,
        ]], $this->salesChannelContext->getContext());

        $listing = $this->fetchListing();

        // another random variant of the product should be displayed
        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);
        $variantId = $firstVariant->getId();

        static::assertNotSame($this->mainVariantId, $variantId);
        static::assertContains($variantId, $this->variantIds);
        static::assertTrue($firstVariant->hasExtension('search'));
    }

    public function testMainVariantRemoved(): void
    {
        $this->createProduct([], true);

        $this->productRepository->delete([['id' => $this->mainVariantId]], $this->salesChannelContext->getContext());

        $listing = $this->fetchListing();

        // another random variant of the product should be displayed
        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);
        $variantId = $firstVariant->getId();

        static::assertNotSame($this->mainVariantId, $variantId);
        static::assertContains($variantId, $this->variantIds);
        static::assertTrue($firstVariant->hasExtension('search'));
    }

    public function testMainVariantOutOfStock(): void
    {
        $this->createProduct([], true);

        $this->systemConfigService->set(
            'core.listing.hideCloseoutProductsWhenOutOfStock',
            true,
            $this->salesChannelContext->getSalesChannelId()
        );

        // update main variant to be out of stock
        $this->productRepository->update([[
            'id' => $this->mainVariantId,
            'stock' => 0,
            'isCloseout' => true,
        ]], $this->salesChannelContext->getContext());

        $listing = $this->fetchListing();

        // another random variant of the product should be displayed
        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);
        $variantId = $firstVariant->getId();

        static::assertNotSame($this->mainVariantId, $variantId);
        static::assertContains($variantId, $this->variantIds);
        static::assertTrue($firstVariant->hasExtension('search'));
    }

    public function testChangeProductConfigToSingleVariant(): void
    {
        // no main variant will be set initially
        $this->createProduct(['color', 'size'], false);

        // update product with a main variant
        $this->productRepository->update([[
            'id' => $this->productId,
            'variantListingConfig' => [
                'displayParent' => false,
                'mainVariantId' => $this->mainVariantId,
                'configuratorGroupConfig' => [],
            ],
        ]], $this->salesChannelContext->getContext());

        $listing = $this->fetchListing();

        static::assertSame(1, $listing->getTotal());

        // only main variant should be returned
        $mainVariant = $listing->getEntities()->first();
        static::assertNotNull($mainVariant);

        $optionIds = $mainVariant->getOptionIds();
        static::assertNotNull($optionIds);
        static::assertSame($this->mainVariantId, $mainVariant->getId());
        static::assertContains($this->optionIds['red'], $optionIds);
        static::assertContains($this->optionIds['l'], $optionIds);
        static::assertTrue($mainVariant->hasExtension('search'));
    }

    public function testChangeProductConfigToMainProduct(): void
    {
        // no main variant will be set initially
        $this->createProduct(['color', 'size'], false);

        // update product with a main variant
        $this->productRepository->update([
            [
                'id' => $this->productId,
                'variantListingConfig' => [
                    'displayParent' => true,
                    'mainVariantId' => $this->mainVariantId,
                    'configuratorGroupConfig' => [],
                ],
            ],
        ], $this->salesChannelContext->getContext());

        $listing = $this->fetchListing();

        static::assertSame(1, $listing->getTotal());

        // only main product should be returned
        $mainProduct = $listing->getEntities()->first();
        static::assertNotNull($mainProduct);

        static::assertSame($this->productId, $mainProduct->getId());
        static::assertSame($this->mainVariantId, $mainProduct->getVariantListingConfig()?->getMainVariantId());
        static::assertTrue($mainProduct->hasExtension('search'));
    }

    public function testMainProductIsHiddenIfVariantsOutOfStock(): void
    {
        $this->createProduct([]);

        $this->systemConfigService->set(
            'core.listing.hideCloseoutProductsWhenOutOfStock',
            true,
            $this->salesChannelContext->getSalesChannelId()
        );

        $this->productRepository->update([[
            'id' => $this->productId,
            'displayParent' => true,
            'mainVariantId' => $this->mainVariantId,
            'configuratorGroupConfig' => [],
            'isCloseout' => true,
        ]], $this->salesChannelContext->getContext());

        $variants = array_values(\array_map(static fn (string $item): array => ['id' => $item, 'stock' => 0], $this->variantIds));

        $this->productRepository->update($variants, $this->salesChannelContext->getContext());

        $listing = $this->fetchListing();
        static::assertSame(0, $listing->getTotal());
    }

    public function testMainProductIsHiddenIfAllVariantsDisabled(): void
    {
        $this->createProduct([]);

        $this->productRepository->update([[
            'id' => $this->productId,
            'displayParent' => true,
            'mainVariantId' => $this->mainVariantId,
            'configuratorGroupConfig' => [],
        ]], $this->salesChannelContext->getContext());

        $variants = array_values(\array_map(static fn (string $item): array => ['id' => $item, 'active' => false], $this->variantIds));

        $this->productRepository->update($variants, $this->salesChannelContext->getContext());

        $listing = $this->fetchListing();
        static::assertSame(0, $listing->getTotal());
    }

    public function testNoListConfig(): void
    {
        $this->createProduct([]);

        $this->productRepository->update([[
            'id' => $this->productId,
            'displayParent' => null,
            'mainVariantId' => null,
            'configuratorGroupConfig' => null,
        ]], $this->salesChannelContext->getContext());

        $firstVariant = $this->fetchListing()->getEntities()->first();
        static::assertNotNull($firstVariant);
        $variantId = $firstVariant->getId();

        static::assertContains($variantId, $this->variantIds);
    }

    public function testChangeProductConfigToVariantGroups(): void
    {
        // main variant will be set initially
        $this->createProduct([], true);

        // update product with no main variant
        $this->productRepository->update([[
            'id' => $this->productId,
            'variantListingConfig' => [
                'mainVariantId' => null,
                'configuratorGroupConfig' => $this->getListingConfiguration(['color', 'size']),
            ],
        ]], $this->salesChannelContext->getContext());

        $listing = $this->fetchListing();

        // all variants should be returned
        static::assertSame(4, $listing->getTotal());

        $variants = $listing->getEntities()->getIds();

        static::assertContains($this->variantIds['redXl'], $variants);
        static::assertContains($this->variantIds['redL'], $variants);
        static::assertContains($this->variantIds['greenL'], $variants);
        static::assertContains($this->variantIds['greenXl'], $variants);

        foreach ($listing->getEntities() as $variant) {
            static::assertInstanceOf(ProductEntity::class, $variant);
            static::assertTrue($variant->hasExtension('search'));
        }
    }

    public function testMainVariantAndVariantGroups(): void
    {
        // main variant and variant groups be set initially
        $this->createProduct(['color', 'size'], true);

        $listing = $this->fetchListing();

        // only the main variant should be returned
        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);
        $variantId = $firstVariant->getId();

        static::assertSame($this->mainVariantId, $variantId);
        static::assertTrue($firstVariant->hasExtension('search'));
    }

    public function testMainVariantAndVariantGroupsWithFilterOnOptions(): void
    {
        // main variant and variant groups be set initially
        $this->createProduct(['color', 'size'], true);

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('product.options.id', $this->optionIds['green']));
        $listing = $this->fetchListing($criteria);

        // only the main variant should be returned
        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);
        $variantId = $firstVariant->getId();

        static::assertSame($this->mainVariantId, $variantId);
        static::assertTrue($firstVariant->hasExtension('search'));
    }

    public function testDisplayAsGroupFalseReturnsAllMatchingVariantsFromSameDisplayGroup(): void
    {
        $this->createProduct([], true);

        $criteria = new Criteria();
        $criteria->addState(ProductListingLoader::STATE_SKIP_ADD_GROUPING);
        $criteria->addFilter(new EqualsFilter('product.options.id', $this->optionIds['green']));
        $listing = $this->fetchListing($criteria);

        static::assertSame(2, $listing->getTotal());
        static::assertEqualsCanonicalizing([$this->variantIds['greenL'], $this->variantIds['greenXl']], array_values($listing->getEntities()->getIds()));
    }

    public function testDisplayAsGroupFalseSkipsPreviewRemapping(): void
    {
        $this->createProduct([], true);

        $criteria = new Criteria();
        $criteria->addState(ProductListingLoader::STATE_SKIP_ADD_GROUPING);
        $criteria->addFilter(new EqualsFilter('product.options.id', $this->optionIds['green']));
        $listing = $this->fetchListing($criteria);

        static::assertSame(2, $listing->getTotal());
        static::assertEqualsCanonicalizing([$this->variantIds['greenL'], $this->variantIds['greenXl']], array_values($listing->getEntities()->getIds()));
    }

    /**
     * @param list<string> $expectedVariantKeys
     */
    #[DataProvider('mainVariantPostFilterProvider')]
    public function testMainVariantAndVariantGroupsWithPostFilterOnOptions(bool $findBestVariant, string $filterOptionKey, array $expectedVariantKeys): void
    {
        $this->createProduct(['color', 'size'], true);

        $this->systemConfigService->set(
            'core.listing.findBestVariant',
            $findBestVariant,
            $this->salesChannelContext->getSalesChannelId()
        );

        $criteria = new Criteria();
        $criteria->addPostFilter(new EqualsFilter('product.options.id', $this->optionIds[$filterOptionKey]));
        $listing = $this->fetchListing($criteria);

        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);

        $expectedVariants = array_map(fn (string $key) => $this->variantIds[$key], $expectedVariantKeys);
        static::assertContains($firstVariant->getId(), $expectedVariants);
        static::assertTrue($firstVariant->hasExtension('search'));
    }

    public static function mainVariantPostFilterProvider(): \Generator
    {
        yield 'findBestVariant off, main variant matches filter' => [false, 'l', ['redL']];
        yield 'findBestVariant off, main variant does not match filter' => [false, 'green', ['greenL', 'greenXl']];
        yield 'findBestVariant on, main variant matches filter' => [true, 'l', ['redL']];
        yield 'findBestVariant on, main variant does not match filter' => [true, 'green', ['greenL', 'greenXl']];
    }

    /**
     * @param list<string> $filterOptionKeys
     */
    #[DataProvider('storefrontPropertyFilterProvider')]
    public function testMainVariantWithStorefrontPropertyFilter(array $filterOptionKeys, string $expectedVariantKey): void
    {
        $this->createProduct(['color', 'size'], true);

        $filters = array_map(fn (string $key): OrFilter => new OrFilter([
            new EqualsAnyFilter('product.optionIds', [$this->optionIds[$key]]),
            new EqualsAnyFilter('product.propertyIds', [$this->optionIds[$key]]),
        ]), $filterOptionKeys);

        $criteria = new Criteria();
        $criteria->addPostFilter(new AndFilter($filters));
        $listing = $this->fetchListing($criteria);

        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);
        static::assertSame($this->variantIds[$expectedVariantKey], $firstVariant->getId());
    }

    public static function storefrontPropertyFilterProvider(): \Generator
    {
        yield 'main variant matches all groups' => [['red', 'l'], 'redL'];
        yield 'main variant matches one of two groups' => [['green', 'l'], 'greenL'];
    }

    public function testMainVariantAndParentWithPostFilterOnOptions(): void
    {
        $this->createProduct(['color', 'size'], true);

        $ids = new IdsCollection();
        $parentProduct = (new ProductBuilder($ids, 'parent-product'))
            ->price(10)
            ->visibility($this->salesChannelContext->getSalesChannelId())
            ->variantListingConfig(['displayParent' => true])
            ->variant(['id' => $ids->get('parent-product.green'), 'productNumber' => 'parent-product.green', 'stock' => 10, 'options' => [['id' => $this->optionIds['green']]]])
            ->variant(['id' => $ids->get('parent-product.red'), 'productNumber' => 'parent-product.red', 'stock' => 10, 'options' => [['id' => $this->optionIds['red']]]])
            ->build();
        $this->productRepository->create([$parentProduct], $this->salesChannelContext->getContext());

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('product.parentId', [$this->productId, $ids->get('parent-product')]));
        $criteria->addPostFilter(new EqualsFilter('product.options.id', $this->optionIds['green']));
        $context = static::getContainer()->get(SalesChannelContextFactory::class)->create(Uuid::randomHex(), $this->salesChannelContext->getSalesChannelId());
        $listing = $this->productListingLoader->load($criteria, $context);

        static::assertSame(2, $listing->getTotal());

        $foundIds = array_values($listing->getEntities()->getIds());
        static::assertContains($ids->get('parent-product'), $foundIds);
        static::assertNotContains($this->mainVariantId, $foundIds);
        static::assertCount(1, array_intersect([$this->variantIds['greenL'], $this->variantIds['greenXl']], $foundIds));
    }

    public function testMainVariantWithPriceFilter(): void
    {
        $this->createProduct(['color', 'size'], true);

        $this->productRepository->update([
            [
                'id' => $this->variantIds['greenL'],
                'price' => [
                    ['currencyId' => Defaults::CURRENCY, 'gross' => 50, 'net' => 42, 'linked' => true],
                ],
            ],
        ], $this->salesChannelContext->getContext());

        $criteria = new Criteria();
        $criteria->addPostFilter(new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 40]));
        $listing = $this->fetchListing($criteria);

        static::assertSame(1, $listing->getTotal());
        static::assertSame($this->variantIds['greenL'], $listing->getEntities()->first()?->getId());
    }

    #[DataProvider('findBestVariantProvider')]
    public function testMainProductAndVariantGroupsWithPostFilterOnOptionsShowsParent(bool $findBestVariant): void
    {
        $this->createProduct(['color', 'size'], false);

        $this->productRepository->update([
            [
                'id' => $this->productId,
                'variantListingConfig' => [
                    'displayParent' => true,
                    'mainVariantId' => $this->mainVariantId,
                    'configuratorGroupConfig' => [],
                ],
            ],
        ], $this->salesChannelContext->getContext());

        $this->systemConfigService->set(
            'core.listing.findBestVariant',
            $findBestVariant,
            $this->salesChannelContext->getSalesChannelId()
        );

        $criteria = new Criteria();
        $criteria->addPostFilter(new EqualsFilter('product.options.id', $this->optionIds['green']));
        $listing = $this->fetchListing($criteria);

        static::assertSame(1, $listing->getTotal());

        $foundProduct = $listing->getEntities()->first();
        static::assertNotNull($foundProduct);
        static::assertSame($this->productId, $foundProduct->getId());
        static::assertTrue($foundProduct->hasExtension('search'));
    }

    public static function findBestVariantProvider(): \Generator
    {
        yield 'findBestVariant off' => [false];
        yield 'findBestVariant on' => [true];
    }

    public function testPostFilterOnOptionsWithoutMainVariantShowsFilteredVariant(): void
    {
        $this->createProduct([], false);

        $criteria = new Criteria();
        $criteria->addPostFilter(new EqualsFilter('product.options.id', $this->optionIds['green']));
        $listing = $this->fetchListing($criteria);

        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);
        $variantId = $firstVariant->getId();

        $expectedVariants = [$this->variantIds['greenL'], $this->variantIds['greenXl']];
        static::assertContains($variantId, $expectedVariants);
        static::assertTrue($firstVariant->hasExtension('search'));
    }

    public static function searchStatesProvider(): \Generator
    {
        yield [ResolvedCriteriaProductSearchRoute::STATE];
        yield [ProductSuggestRoute::STATE];
    }

    #[DataProvider('searchStatesProvider')]
    public function testVariantOnSearchResult(string $state): void
    {
        $this->createProduct([], true);

        $criteria = new Criteria();
        $criteria->addState($state);

        $this->systemConfigService->set(
            'core.listing.findBestVariant',
            true,
            $this->salesChannelContext->getSalesChannelId()
        );

        $listing = $this->fetchListing($criteria, 'greenL');

        // only the main variant should be returned
        static::assertSame(1, $listing->getTotal());

        $firstVariant = $listing->getEntities()->first();
        static::assertNotNull($firstVariant);
        $variantId = $firstVariant->getId();

        static::assertNotSame($this->variantIds['greenL'], $this->mainVariantId);
        static::assertSame($this->variantIds['greenL'], $variantId);
        static::assertTrue($firstVariant->hasExtension('search'));
    }

    #[DataProvider('searchStatesProvider')]
    public function testPostFilterOnOptionsOnSearchResultRespectsFindBestVariantConfig(string $state): void
    {
        $this->createProduct(['color', 'size'], true);

        $this->systemConfigService->set(
            'core.listing.findBestVariant',
            false,
            $this->salesChannelContext->getSalesChannelId()
        );

        $listing = $this->fetchListing($this->createSearchCriteriaWithOptionFilter($state, 'l'), 'greenL');

        static::assertSame(1, $listing->getTotal());

        $foundProduct = $listing->getEntities()->first();
        static::assertInstanceOf(SalesChannelProductEntity::class, $foundProduct);
        static::assertSame($this->mainVariantId, $foundProduct->getId());
        static::assertTrue($foundProduct->hasExtension('search'));

        $listing = $this->fetchListing($this->createSearchCriteriaWithOptionFilter($state, 'green'), 'greenL');

        static::assertSame(1, $listing->getTotal());

        $foundProduct = $listing->getEntities()->first();
        static::assertInstanceOf(SalesChannelProductEntity::class, $foundProduct);
        static::assertContains($foundProduct->getId(), [$this->variantIds['greenL'], $this->variantIds['greenXl']]);
        static::assertTrue($foundProduct->hasExtension('search'));

        $this->systemConfigService->set(
            'core.listing.findBestVariant',
            true,
            $this->salesChannelContext->getSalesChannelId()
        );

        $listing = $this->fetchListing($this->createSearchCriteriaWithOptionFilter($state, 'l'), 'greenL');

        static::assertSame(1, $listing->getTotal());

        $foundProduct = $listing->getEntities()->first();
        static::assertInstanceOf(SalesChannelProductEntity::class, $foundProduct);
        static::assertSame($this->variantIds['greenL'], $foundProduct->getId());
        static::assertTrue($foundProduct->hasExtension('search'));
    }

    public function testLoadPreviewsOnSearchPage(): void
    {
        $this->systemConfigService->set(
            'core.listing.findBestVariant',
            false,
            $this->salesChannelContext->getSalesChannelId()
        );

        // no main variant will be set initially
        $this->createProduct(['color', 'size']);

        // update product with a main variant
        $this->productRepository->update([
            [
                'id' => $this->productId,
                'variantListingConfig' => [
                    'displayParent' => true,
                    'mainVariantId' => $this->mainVariantId,
                    'configuratorGroupConfig' => [],
                ],
            ],
        ], $this->salesChannelContext->getContext());

        $criteria = new Criteria();
        $criteria->addState(ResolvedCriteriaProductSearchRoute::STATE);
        $listing = $this->fetchListing($criteria, 'greenL');

        $foundProduct = $listing->getEntities()->first();

        static::assertSame(1, $listing->getTotal());

        static::assertInstanceOf(SalesChannelProductEntity::class, $foundProduct);
        static::assertSame($this->productId, $foundProduct->getId());
        static::assertSame($this->mainVariantId, $foundProduct->getVariantListingConfig()?->getMainVariantId());
        static::assertTrue($foundProduct->hasExtension('search'));

        $this->systemConfigService->set(
            'core.listing.findBestVariant',
            true,
            $this->salesChannelContext->getSalesChannelId()
        );

        $listing = $this->fetchListing($criteria, 'greenL');

        static::assertSame(1, $listing->getTotal());

        $foundProduct = $listing->getEntities()->first();

        static::assertInstanceOf(SalesChannelProductEntity::class, $foundProduct);
        static::assertSame($this->variantIds['greenL'], $foundProduct->getId());
        static::assertSame($this->mainVariantId, $foundProduct->getVariantListingConfig()?->getMainVariantId());
        static::assertTrue($foundProduct->hasExtension('search'));
    }

    public function testAllVariants(): void
    {
        $this->createProduct(['size', 'color'], false);

        $listing = $this->fetchListing();

        // all variants should be returned
        static::assertSame(4, $listing->getTotal());

        $variants = $listing->getEntities()->getIds();

        static::assertContains($this->variantIds['redXl'], $variants);
        static::assertContains($this->variantIds['redL'], $variants);
        static::assertContains($this->variantIds['greenL'], $variants);
        static::assertContains($this->variantIds['greenXl'], $variants);

        foreach ($listing->getEntities() as $variant) {
            static::assertTrue($variant->hasExtension('search'));
        }
    }

    public function testMainVariantHasScoreInSearchExtension(): void
    {
        $this->createProduct([], true);

        $listing = $this->fetchListing();

        static::assertSame(1, $listing->getTotal());

        $mainVariant = $listing->getEntities()->first();
        static::assertNotNull($mainVariant);

        static::assertSame($this->mainVariantId, $mainVariant->getId());
        static::assertContains($this->optionIds['red'], $mainVariant->getOptionIds() ?: []);
        static::assertContains($this->optionIds['l'], $mainVariant->getOptionIds() ?: []);
        static::assertTrue($mainVariant->hasExtension('search'));

        $searchData = $mainVariant->get('search');
        static::assertInstanceOf(ArrayEntity::class, $searchData);
        static::assertTrue($searchData->get('_score') > 0);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('priceSortingProvider')]
    public function testPriceSortingDisplaysTheVariantWhichPositionsTheGroup(string $direction, array $expected): void
    {
        $ids = $this->createPriceSortingProducts(['mainVariantId' => 'expensive']);

        $criteria = $this->createPriceSortingCriteria($ids, $direction);

        static::assertSame(array_values($ids->getList($expected)), $this->loadListingIds($criteria));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function priceSortingProvider(): iterable
    {
        yield 'ascending, positioned and displayed by the cheapest variant' => [FieldSorting::ASCENDING, ['cheap', 'single']];
        yield 'descending, positioned and displayed by the most expensive variant' => [FieldSorting::DESCENDING, ['expensive', 'single']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('priceSortingProvider')]
    public function testPriceSortingOnSearchResultsIgnoresTheScore(string $direction, array $expected): void
    {
        $ids = $this->createPriceSortingProducts(['mainVariantId' => 'expensive']);

        $criteria = $this->createPriceSortingCriteria($ids, $direction);
        $criteria->addState(ResolvedCriteriaProductSearchRoute::STATE);
        $criteria->addQuery(new ScoreQuery(new ContainsFilter('product.productNumber', ''), 100));
        $criteria->addQuery(new ScoreQuery(new EqualsFilter('product.productNumber', 'mid'), 500));

        static::assertSame(array_values($ids->getList($expected)), $this->loadListingIds($criteria));
    }

    public function testPriceSortingDisplaysTheVariantMatchingTheFilters(): void
    {
        $ids = $this->createPriceSortingProducts(['mainVariantId' => 'expensive']);

        $criteria = $this->createPriceSortingCriteria($ids, FieldSorting::DESCENDING);
        $criteria->addPostFilter(new RangeFilter('product.cheapestPrice', [RangeFilter::LTE => 70]));

        static::assertSame(array_values($ids->getList(['mid', 'single'])), $this->loadListingIds($criteria));
    }

    public function testPriceSortingIgnoresTheParentPreview(): void
    {
        $ids = $this->createPriceSortingProducts(['displayParent' => true]);

        $criteria = $this->createPriceSortingCriteria($ids, FieldSorting::ASCENDING);

        static::assertSame(array_values($ids->getList(['cheap', 'single'])), $this->loadListingIds($criteria));
    }

    public function testOtherSortingsDisplayTheMainVariant(): void
    {
        $ids = $this->createPriceSortingProducts(['mainVariantId' => 'expensive']);

        $criteria = $this->createPriceSortingCriteria($ids, FieldSorting::ASCENDING);
        $criteria->resetSorting();
        $criteria->addSorting(new FieldSorting('productNumber', FieldSorting::ASCENDING));

        static::assertSame(array_values($ids->getList(['expensive', 'single'])), $this->loadListingIds($criteria));
    }

    public function testPriceSortingDisplaysTheMainVariantWithoutTheSetting(): void
    {
        $ids = $this->createPriceSortingProducts(['mainVariantId' => 'expensive'], false);

        $criteria = $this->createPriceSortingCriteria($ids, FieldSorting::ASCENDING);

        static::assertSame(array_values($ids->getList(['expensive', 'single'])), $this->loadListingIds($criteria));
    }

    /**
     * @param array{mainVariantId?: string, displayParent?: bool} $listingConfig
     */
    private function createPriceSortingProducts(array $listingConfig, bool $ignoreMainVariant = true): IdsCollection
    {
        $this->systemConfigService->set('core.listing.ignoreMainVariantOnPriceSorting', $ignoreMainVariant);

        $ids = new IdsCollection();

        if (isset($listingConfig['mainVariantId'])) {
            $listingConfig['mainVariantId'] = $ids->get($listingConfig['mainVariantId']);
        }

        $parent = (new ProductBuilder($ids, 'parent'))
            ->price(100)
            ->visibility($this->salesChannelContext->getSalesChannelId())
            ->variantListingConfig($listingConfig);

        foreach (['cheap' => 10, 'mid' => 60, 'expensive' => 100] as $key => $price) {
            $parent->variant((new ProductBuilder($ids, $key))->price($price)->build());
        }

        $single = (new ProductBuilder($ids, 'single'))
            ->price(50)
            ->visibility($this->salesChannelContext->getSalesChannelId());

        $products = [$parent->build(), $single->build()];
        $this->productRepository->create($products, Context::createDefaultContext());
        $this->addTaxDataToSalesChannel($this->salesChannelContext, $products[0]['tax']);

        return $ids;
    }

    private function createPriceSortingCriteria(IdsCollection $ids, string $direction): Criteria
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('product.id', $ids->getList(['parent', 'cheap', 'mid', 'expensive', 'single'])));
        $criteria->addSorting(new FieldSorting('cheapestPrice', $direction));

        return $criteria;
    }

    /**
     * @return list<string>
     */
    private function loadListingIds(Criteria $criteria): array
    {
        return array_values($this->productListingLoader->load($criteria, $this->salesChannelContext)->getEntities()->getIds());
    }

    private function createSearchCriteriaWithOptionFilter(string $state, string $optionKey): Criteria
    {
        $criteria = new Criteria();
        $criteria->addState($state);
        $criteria->addPostFilter(new EqualsFilter('product.options.id', $this->optionIds[$optionKey]));

        return $criteria;
    }

    /**
     * @return EntitySearchResult<ProductCollection>
     */
    private function fetchListing(?Criteria $criteria = null, string $term = 'example'): EntitySearchResult
    {
        if (!$criteria instanceof Criteria) {
            $criteria = new Criteria();
        }

        $criteria->addFilter(new EqualsFilter('product.parentId', $this->productId));
        $criteria->setTerm($term);

        return $this->productListingLoader->load($criteria, $this->salesChannelContext);
    }

    /**
     * @param array<string> $listingProperties
     */
    private function createProduct(array $listingProperties, bool $hasMainVariant = false): void
    {
        $this->productId = Uuid::randomHex();

        $this->optionIds = [
            'red' => Uuid::randomHex(),
            'green' => Uuid::randomHex(),
            'xl' => Uuid::randomHex(),
            'l' => Uuid::randomHex(),
        ];

        $this->variantIds = [
            'redXl' => Uuid::randomHex(),
            'greenXl' => Uuid::randomHex(),
            'redL' => Uuid::randomHex(),
            'greenL' => Uuid::randomHex(),
        ];

        $this->variantIds['mainVariantId'] = $this->variantIds['redL'];

        $this->groupIds = [
            'color' => Uuid::randomHex(),
            'size' => Uuid::randomHex(),
        ];

        $this->mainVariantId = $this->variantIds['redL'];

        $config = $this->getListingConfiguration($listingProperties);

        $tax = ['id' => Uuid::randomHex(), 'name' => '19', 'taxRate' => 19];

        $data = [
            [
                'id' => $this->productId,
                'variantListingConfig' => [
                    'displayParent' => null,
                    'mainVariantId' => null,
                    'configuratorGroupConfig' => $config,
                ],
                'productNumber' => 'a.0',
                'manufacturer' => ['name' => 'test'],
                'tax' => $tax,
                'stock' => 10,
                'name' => 'example',
                'active' => true,
                'type' => ProductDefinition::TYPE_PHYSICAL,
                'price' => [
                    ['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => true],
                ],
                'configuratorSettings' => [
                    [
                        'option' => [
                            'id' => $this->optionIds['red'],
                            'name' => 'Red',
                            'group' => [
                                'id' => $this->groupIds['color'],
                                'name' => 'Color',
                            ],
                        ],
                    ],
                    [
                        'option' => [
                            'id' => $this->optionIds['green'],
                            'name' => 'Green',
                            'group' => [
                                'id' => $this->groupIds['color'],
                                'name' => 'Color',
                            ],
                        ],
                    ],
                    [
                        'option' => [
                            'id' => $this->optionIds['xl'],
                            'name' => 'XL',
                            'group' => [
                                'id' => $this->groupIds['size'],
                                'name' => 'size',
                            ],
                        ],
                    ],
                    [
                        'option' => [
                            'id' => $this->optionIds['l'],
                            'name' => 'L',
                            'group' => [
                                'id' => $this->groupIds['size'],
                                'name' => 'size',
                            ],
                        ],
                    ],
                ],
                'visibilities' => [
                    [
                        'salesChannelId' => $this->salesChannelContext->getSalesChannelId(),
                        'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
                    ],
                ],
            ],
            [
                'id' => $this->variantIds['redXl'],
                'productNumber' => 'a.1',
                'stock' => 10,
                'name' => 'example redXl',
                'active' => true,
                'parentId' => $this->productId,
                'options' => [
                    ['id' => $this->optionIds['red']],
                    ['id' => $this->optionIds['xl']],
                ],
            ],
            [
                'id' => $this->variantIds['greenXl'],
                'productNumber' => 'a.3',
                'stock' => 10,
                'name' => 'example greenXl',
                'active' => true,
                'parentId' => $this->productId,
                'options' => [
                    ['id' => $this->optionIds['green']],
                    ['id' => $this->optionIds['xl']],
                ],
            ],
            [
                'id' => $this->variantIds['redL'],
                'productNumber' => 'a.5',
                'stock' => 10,
                'name' => 'example redL',
                'active' => true,
                'parentId' => $this->productId,
                'options' => [
                    ['id' => $this->optionIds['red']],
                    ['id' => $this->optionIds['l']],
                ],
            ],
            [
                'id' => $this->variantIds['greenL'],
                'productNumber' => 'a.7',
                'stock' => 10,
                'name' => 'example greenL',
                'active' => true,
                'parentId' => $this->productId,
                'options' => [
                    ['id' => $this->optionIds['green']],
                    ['id' => $this->optionIds['l']],
                ],
            ],
        ];

        $this->addTaxDataToSalesChannel($this->salesChannelContext, $tax);

        $this->productRepository->create($data, $this->salesChannelContext->getContext());

        if ($hasMainVariant) {
            // Update parent product, configure to use selected mainVariantId in listing config
            $this->productRepository->update([
                [
                    'id' => $this->productId,
                    'variantListingConfig' => [
                        'displayParent' => null,
                        'mainVariantId' => $this->mainVariantId,
                        'configuratorGroupConfig' => $config,
                    ],
                ],
            ], $this->salesChannelContext->getContext());
        }
    }

    /**
     * @param array<string> $listingProperties
     *
     * @return array<int, array<string, string|true>>
     */
    private function getListingConfiguration(array $listingProperties): array
    {
        $config = [];

        foreach ($listingProperties as $groupName) {
            $config[] = [
                'id' => $this->groupIds[$groupName],
                'expressionForListings' => true,
                'representation' => 'box', // box, select, image, color
            ];
        }

        return $config;
    }
}
