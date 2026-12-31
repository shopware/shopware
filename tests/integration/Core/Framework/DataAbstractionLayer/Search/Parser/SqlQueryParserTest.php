<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Search\Parser;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerCollection;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NandFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NorFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SuffixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\SqlQueryParser;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class SqlQueryParserTest extends TestCase
{
    use IntegrationTestBehaviour;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $repository;

    /**
     * @var EntityRepository<ProductManufacturerCollection>
     */
    private EntityRepository $manufacturerRepository;

    private Context $context;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->manufacturerRepository = static::getContainer()->get('product_manufacturer.repository');

        $this->context = Context::createDefaultContext();
        $this->repository = static::getContainer()->get('product.repository');

        $this->ids = new IdsCollection();

        $this->createProduct();

        parent::setUp();
    }

    public function testFindProductsWithoutCategory(): void
    {
        $criteria = new Criteria([
            $this->ids->get('product1-with-category'),
            $this->ids->get('product2-with-category'),
            $this->ids->get('product1-without-category'),
            $this->ids->get('product2-without-category'),
        ]);
        $criteria->addFilter(new EqualsFilter('categoryIds', null));

        $result = $this->repository->searchIds($criteria, $this->context);

        $productsWithoutCategory = [
            $this->ids->get('product1-without-category'),
            $this->ids->get('product2-without-category'),
        ];

        static::assertSame($productsWithoutCategory, $result->getIds());
    }

    public function testFindProductsWithCategory(): void
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('categoryIds', $this->ids->get('category1')));

        $result = $this->repository->searchIds($criteria, $this->context);

        $productsWithoutCategory = [
            $this->ids->get('product1-with-category'),
        ];

        static::assertSame($productsWithoutCategory, $result->getIds());
    }

    #[DataProvider('whenToUseNullSafeOperatorProvider')]
    public function testWhenToUseNullSafeOperator(Filter $filter, bool $expected): void
    {
        $parser = static::getContainer()->get(SqlQueryParser::class);

        $definition = static::getContainer()->get(ProductDefinition::class);

        $parsed = $parser->parse($filter, $definition, Context::createDefaultContext(), 'product');

        $has = false;
        foreach ($parsed->getWheres() as $where) {
            $has = $has || str_contains((string) $where, '<=>');
        }

        static::assertSame($expected, $has);
    }

    /**
     * @return iterable<array-key, array{0: Filter, 1: bool}>
     */
    public static function whenToUseNullSafeOperatorProvider()
    {
        yield 'Dont used for simple equals' => [new EqualsFilter('product.id', Uuid::randomHex()), false];
        yield 'Used for negated comparison' => [new NandFilter([new EqualsFilter('product.id', Uuid::randomHex())]), true];
        yield 'Used for negated null comparison' => [new NandFilter([new EqualsFilter('product.id', null)]), true];
        yield 'Used in nested negated comparison' => [new AndFilter([new NandFilter([new EqualsFilter('product.id', Uuid::randomHex())])]), true];
        yield 'Used for null comparison' => [new EqualsFilter('product.id', null), true];
    }

    public function testContainsFilterFindUnderscore(): void
    {
        $targetId = $this->createManufacturer(['link' => 'target_to_find']);
        $errournousId = $this->createManufacturer(['link' => 'target to find']);
        $criteria = (new Criteria())->addFilter(new ContainsFilter('link', 'target_to_find'));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($errournousId, $foundIds->getIds());
    }

    public function testContainsFilterFindPercentageSign(): void
    {
        $targetId = $this->createManufacturer(['link' => 'target%find']);
        $errournousId = $this->createManufacturer(['link' => 'target to find']);
        $criteria = (new Criteria())->addFilter(new ContainsFilter('link', 'target%find'));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($errournousId, $foundIds->getIds());
    }

    public function testContainsFilterFindBackslash(): void
    {
        $targetId = $this->createManufacturer(['link' => 'target \\ find']);
        $errournousId = $this->createManufacturer(['link' => 'target \\find']);
        $criteria = (new Criteria())->addFilter(new ContainsFilter('link', ' \\ '));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($errournousId, $foundIds->getIds());
    }

    public function testPrefixFilterFindUnderscore(): void
    {
        $targetId = $this->createManufacturer(['link' => 'target_to_find']);
        $erroneousId = $this->createManufacturer(['link' => 'target to find']);
        $criteria = (new Criteria())->addFilter(new PrefixFilter('link', 'target_to'));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($erroneousId, $foundIds->getIds());
    }

    public function testPrefixFilterFindPercentageSign(): void
    {
        $targetId = $this->createManufacturer(['link' => 'target%find']);
        $erroneousId = $this->createManufacturer(['link' => 'target to find']);
        $criteria = (new Criteria())->addFilter(new PrefixFilter('link', 'target%fi'));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($erroneousId, $foundIds->getIds());
    }

    public function testPrefixFilterFindBackslash(): void
    {
        $targetId = $this->createManufacturer(['link' => '\\ target find']);
        $erroneousId = $this->createManufacturer(['link' => '\\target find']);
        $criteria = (new Criteria())->addFilter(new PrefixFilter('link', '\\ '));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($erroneousId, $foundIds->getIds());
    }

    public function testSuffixFilterFindUnderscore(): void
    {
        $targetId = $this->createManufacturer(['link' => 'target_to_find']);
        $erroneousId = $this->createManufacturer(['link' => 'target to find']);
        $criteria = (new Criteria())->addFilter(new SuffixFilter('link', 'to_find'));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($erroneousId, $foundIds->getIds());
    }

    public function testSuffixFilterFindPercentageSign(): void
    {
        $targetId = $this->createManufacturer(['link' => 'target%find']);
        $erroneousId = $this->createManufacturer(['link' => 'target to find']);
        $criteria = (new Criteria())->addFilter(new SuffixFilter('link', 'et%find'));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($erroneousId, $foundIds->getIds());
    }

    public function testSuffixFilterFindBackslash(): void
    {
        $targetId = $this->createManufacturer(['link' => 'target find \\']);
        $erroneousId = $this->createManufacturer(['link' => 'target find\\']);
        $criteria = (new Criteria())->addFilter(new SuffixFilter('link', ' \\'));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext());

        static::assertContains($targetId, $foundIds->getIds());
        static::assertNotContains($erroneousId, $foundIds->getIds());
    }

    public function testEqualsAnyFilter(): void
    {
        $testIds = [
            'nullLink' => $this->createManufacturer([]), // null link
            'specialLink1' => $this->createManufacturer(['link' => 'specialLink1']),
            'specialLink2' => $this->createManufacturer(['link' => 'specialLink2']),
        ];

        // empty array
        $criteria = (new Criteria())->addFilter(new EqualsAnyFilter('link', []));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext())->getIds();
        static::assertCount(0, array_intersect($foundIds, $testIds));

        // string scenario
        $criteria = (new Criteria())->addFilter(new EqualsAnyFilter('link', ['specialLink2']));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext())->getIds();
        static::assertCount(1, array_intersect($foundIds, $testIds));
        static::assertContains($testIds['specialLink2'], $foundIds);

        // null scenario
        $criteria = (new Criteria())->addFilter(new EqualsAnyFilter('link', [null]));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext())->getIds();
        static::assertCount(1, array_intersect($foundIds, $testIds));
        static::assertContains($testIds['nullLink'], $foundIds);

        // combined scenario
        $criteria = (new Criteria())->addFilter(new EqualsAnyFilter('link', [null, 'specialLink1']));
        $foundIds = $this->manufacturerRepository->searchIds($criteria, Context::createDefaultContext())->getIds();
        static::assertCount(2, array_intersect($foundIds, $testIds));
        static::assertContains($testIds['nullLink'], $foundIds);
        static::assertContains($testIds['specialLink1'], $foundIds);
    }

    public function testNegatedEqualsAnyFilterKeepsProductsWithNullManufacturer(): void
    {
        $ids = new IdsCollection();

        $this->repository->create([
            (new ProductBuilder($ids, 'product-with-blocked-manufacturer'))
                ->manufacturer('blocked-manufacturer')
                ->price(10)
                ->build(),
            (new ProductBuilder($ids, 'product-with-other-manufacturer'))
                ->manufacturer('other-manufacturer')
                ->price(10)
                ->build(),
            (new ProductBuilder($ids, 'product-without-manufacturer'))
                ->price(10)
                ->build(),
        ], $this->context);

        $criteria = new Criteria($ids->getList([
            'product-with-blocked-manufacturer',
            'product-with-other-manufacturer',
            'product-without-manufacturer',
        ]));
        $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [
            new EqualsAnyFilter('manufacturerId', [$ids->get('blocked-manufacturer')]),
        ]));

        $foundIds = $this->repository->searchIds($criteria, $this->context)->getIds();

        static::assertEqualsCanonicalizing([
            $ids->get('product-with-other-manufacturer'),
            $ids->get('product-without-manufacturer'),
        ], array_values($foundIds));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('negatedFilterProvider')]
    public function testNegatedFilterKeepsProductsWithAnEmptyField(Filter $filter, array $expected): void
    {
        $ids = new IdsCollection();

        $this->repository->create([
            (new ProductBuilder($ids, 'match'))
                ->price(10)
                ->add('manufacturerNumber', 'ABC-1')
                ->add('metaTitle', 'first title')
                ->weight(5)
                ->build(),
            (new ProductBuilder($ids, 'other'))
                ->price(10)
                ->add('manufacturerNumber', 'XYZ-2')
                ->add('metaTitle', 'second title')
                ->weight(20)
                ->build(),
            (new ProductBuilder($ids, 'empty'))
                ->price(10)
                ->build(),
        ], $this->context);

        $criteria = new Criteria(array_values($ids->getList(['match', 'other', 'empty'])));
        $criteria->addFilter($filter);

        $foundIds = $this->repository->searchIds($criteria, $this->context)->getIds();

        static::assertEqualsCanonicalizing(array_values($ids->getList($expected)), $foundIds);
    }

    public static function negatedFilterProvider(): \Generator
    {
        yield 'does not contain' => [
            new NandFilter([new ContainsFilter('manufacturerNumber', 'BC-')]),
            ['other', 'empty'],
        ];
        yield 'does not start with' => [
            new NandFilter([new PrefixFilter('manufacturerNumber', 'ABC')]),
            ['other', 'empty'],
        ];
        yield 'does not end with' => [
            new NandFilter([new SuffixFilter('manufacturerNumber', '-1')]),
            ['other', 'empty'],
        ];
        yield 'is not in range' => [
            new NandFilter([new RangeFilter('weight', [RangeFilter::LT => 10])]),
            ['other', 'empty'],
        ];
        yield 'translated field does not contain' => [
            new NandFilter([new ContainsFilter('metaTitle', 'first')]),
            ['other', 'empty'],
        ];
        yield 'none of two conditions' => [
            new NorFilter([
                new ContainsFilter('manufacturerNumber', 'BC-'),
                new RangeFilter('weight', [RangeFilter::GT => 10]),
            ]),
            ['empty'],
        ];
        yield 'nested and filter' => [
            new NandFilter([new AndFilter([
                new ContainsFilter('manufacturerNumber', 'BC-'),
                new RangeFilter('weight', [RangeFilter::GTE => 1, RangeFilter::LTE => 10]),
            ])]),
            ['other', 'empty'],
        ];
        yield 'double negation finds only the match' => [
            new NandFilter([new NandFilter([new ContainsFilter('manufacturerNumber', 'BC-')])]),
            ['match'],
        ];
    }

    public function testNegatedEqualsFilterOnListFieldKeepsProductsWithAnEmptyList(): void
    {
        $criteria = new Criteria(array_values($this->ids->getList([
            'product1-with-category',
            'product2-with-category',
            'product1-without-category',
            'product2-without-category',
        ])));
        $criteria->addFilter(new NandFilter([
            new EqualsFilter('categoryIds', $this->ids->get('category1')),
        ]));

        $foundIds = $this->repository->searchIds($criteria, $this->context)->getIds();

        static::assertEqualsCanonicalizing(array_values($this->ids->getList([
            'product2-with-category',
            'product1-without-category',
            'product2-without-category',
        ])), $foundIds);
    }

    public function testNegatedEqualsAnyFilterOnListFieldKeepsProductsWithAnEmptyList(): void
    {
        $criteria = new Criteria(array_values($this->ids->getList([
            'product1-with-category',
            'product2-with-category',
            'product1-without-category',
            'product2-without-category',
        ])));
        $criteria->addFilter(new NandFilter([
            new EqualsAnyFilter('categoryIds', [$this->ids->get('category1'), $this->ids->get('category2')]),
        ]));

        $foundIds = $this->repository->searchIds($criteria, $this->context)->getIds();

        static::assertEqualsCanonicalizing(array_values($this->ids->getList([
            'product1-without-category',
            'product2-without-category',
        ])), $foundIds);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function createManufacturer(array $parameters = []): string
    {
        $id = Uuid::randomHex();

        $defaults = ['id' => $id, 'name' => 'Test'];

        $parameters = array_merge($defaults, $parameters);

        $this->manufacturerRepository->create([$parameters], Context::createDefaultContext());

        return $id;
    }

    private function createProduct(): void
    {
        $products = [
            (new ProductBuilder($this->ids, 'product1-with-category', 10))
                ->categories(['category1', 'category2'])
                ->visibility()
                ->price(10)
                ->build(),
            (new ProductBuilder($this->ids, 'product2-with-category', 12))
                ->category('category2')
                ->visibility()
                ->price(20)
                ->build(),
            (new ProductBuilder($this->ids, 'product1-without-category', 14))
                ->visibility()
                ->price(30)
                ->build(),
            (new ProductBuilder($this->ids, 'product2-without-category', 16))
                ->visibility()
                ->price(40)
                ->build(),
        ];

        $this->repository->create($products, Context::createDefaultContext());
    }
}
