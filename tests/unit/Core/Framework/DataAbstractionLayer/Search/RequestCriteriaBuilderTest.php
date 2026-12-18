<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductOption\ProductOptionDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidFilterQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidLimitQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidPageQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidSortQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\SearchRequestException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\ApiCriteriaValidator;
use Shopware\Core\Framework\DataAbstractionLayer\Search\CompressedCriteriaDecoder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\CriteriaArrayConverter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\AggregationParser;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\CountSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Feature\Triggerer;
use Shopware\Core\Framework\FrameworkException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Util\Base64;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateDefinition;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RequestCriteriaBuilder::class)]
class RequestCriteriaBuilderTest extends TestCase
{
    use EnvTestBehaviour;

    private RequestCriteriaBuilder $requestCriteriaBuilder;

    private StaticDefinitionInstanceRegistry $staticDefinitionRegistry;

    protected function setUp(): void
    {
        $aggregationParser = new AggregationParser();

        $this->staticDefinitionRegistry = new StaticDefinitionInstanceRegistry(
            [
                new ProductDefinition(),
                new ProductOptionDefinition(),
                new PropertyGroupOptionDefinition(),
                new ProductPriceDefinition(),
                new ProductCategoryDefinition(),
                new CategoryDefinition(),
                new ApiAwareAssociationDefinition(),
                new ApiAwareReferenceDefinition(),
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $this->requestCriteriaBuilder = new RequestCriteriaBuilder(
            $aggregationParser,
            new ApiCriteriaValidator($this->staticDefinitionRegistry),
            new CriteriaArrayConverter($aggregationParser),
            new CompressedCriteriaDecoder(),
        );
    }

    public function testQueryCriteriaAreReadFromTheBody(): void
    {
        $request = Request::create('/api/search/product?limit=10', 'QUERY', ['limit' => 2, 'page' => 3]);

        $criteria = $this->requestCriteriaBuilder->handleRequest($request, new Criteria(), new ProductDefinition(), Context::createDefaultContext());

        static::assertSame(2, $criteria->getLimit());
        static::assertSame(4, $criteria->getOffset());
    }

    /**
     * @return iterable<string, array{int|null, int|null, int|null, bool}>
     */
    public static function maxApiLimitProvider(): iterable
    {
        yield 'Test null max limit' => [10000, null, 10000, false];
        yield 'Test null max limit and null limit' => [null, null, null, false];
        yield 'Test max limit with null limit' => [null, 100, 100, false];
        yield 'Test max limit with higher limit' => [200, 100, 100, true];
        yield 'Test max limit with lower limit' => [50, 100, 50, false];
    }

    #[DataProvider('maxApiLimitProvider')]
    public function testMaxApiLimit(?int $limit, ?int $max, ?int $expected, bool $exception = false): void
    {
        $body = ['limit' => $limit];

        $aggregationParser = new AggregationParser();

        $builder = new RequestCriteriaBuilder(
            $aggregationParser,
            new ApiCriteriaValidator($this->staticDefinitionRegistry),
            new CriteriaArrayConverter($aggregationParser),
            new CompressedCriteriaDecoder(),
            $max
        );

        $request = new Request([], $body);
        $request->setMethod(Request::METHOD_POST);

        try {
            $criteria = $builder->handleRequest($request, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
            static::assertSame($expected, $criteria->getLimit());
        } catch (SearchRequestException) {
            static::assertTrue($exception);
        }

        $request = new Request($body);
        $request->setMethod(Request::METHOD_GET);

        try {
            $criteria = $builder->handleRequest($request, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
            static::assertSame($expected, $criteria->getLimit());
        } catch (SearchRequestException) {
            static::assertTrue($exception);
        }
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function invalidCriteriaIdsProvider(): iterable
    {
        yield 'non string list' => [[123, 456]];
        yield 'non string key values' => [[[['foo'], ['bar']]]];
        yield 'non string values' => [[[['pk-1' => 123], ['pk-2' => 456]]]];
    }

    /**
     * @param array<mixed> $ids
     */
    #[DataProvider('invalidCriteriaIdsProvider')]
    public function testInvalidCriteriaIds(array $ids): void
    {
        $body = ['ids' => $ids];

        $request = new Request([], $body);
        $request->setMethod(Request::METHOD_POST);

        $postExceptionThrown = false;

        try {
            $this->requestCriteriaBuilder->handleRequest($request, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (DataAbstractionLayerException $e) {
            static::assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
            static::assertSame('FRAMEWORK__INVALID_API_CRITERIA_IDS', $e->getErrorCode());
            $postExceptionThrown = true;
        }

        $request = new Request($body);
        $request->setMethod(Request::METHOD_GET);

        $getExceptionThrown = false;

        try {
            $this->requestCriteriaBuilder->handleRequest($request, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (DataAbstractionLayerException $e) {
            static::assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
            static::assertSame('FRAMEWORK__INVALID_API_CRITERIA_IDS', $e->getErrorCode());
            $getExceptionThrown = true;
        }

        static::assertTrue($postExceptionThrown);
        static::assertTrue($getExceptionThrown);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function validCriteriaIdsProvider(): iterable
    {
        yield 'plain id list' => [['id1', 'id2'], ['id1', 'id2']];
        yield 'plain id' => ['id1', ['id1']];
        yield 'string concatenated id list' => ['id1|id2', ['id1', 'id2']];
        yield 'multiple pks' => [[['pk-1' => 'id1.1', 'pk-2' => 'id1.2'], ['pk-1' => 'id2.1', 'pk-2' => 'id2.2']], [['pk-1' => 'id1.1', 'pk-2' => 'id1.2'], ['pk-1' => 'id2.1', 'pk-2' => 'id2.2']]];
    }

    /**
     * @param string|array<mixed> $idPayload
     * @param array<string>|array<int, array<string>> $expectedIds
     */
    #[DataProvider('validCriteriaIdsProvider')]
    public function testValidCriteriaIds(array|string $idPayload, array $expectedIds): void
    {
        $body = ['ids' => $idPayload];

        $request = new Request([], $body);
        $request->setMethod(Request::METHOD_POST);

        $criteria = $this->requestCriteriaBuilder->handleRequest($request, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        static::assertSame($expectedIds, $criteria->getIds());

        $request = new Request($body);
        $request->setMethod(Request::METHOD_GET);

        $criteria = $this->requestCriteriaBuilder->handleRequest($request, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        static::assertSame($expectedIds, $criteria->getIds());
    }

    public function testAssociationsAddedToCriteria(): void
    {
        $body = [
            'limit' => 10,
            'page' => 1,
            'associations' => [
                'prices' => [
                    'limit' => 25,
                    'page' => 1,
                    'filter' => [
                        ['type' => 'equals', 'field' => 'quantityStart', 'value' => 1],
                    ],
                    'sort' => [
                        ['field' => 'quantityStart'],
                    ],
                ],
            ],
        ];

        $request = new Request([], $body, [], [], []);
        $request->setMethod(Request::METHOD_POST);

        $criteria = new Criteria();
        $this->requestCriteriaBuilder->handleRequest(
            $request,
            $criteria,
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        static::assertTrue($criteria->hasAssociation('prices'));
        $nested = $criteria->getAssociation('prices');

        static::assertCount(1, $nested->getFilters());
        static::assertCount(1, $nested->getSorting());
    }

    public function testAggregationOnAssociationIdUsesForeignKeyColumn(): void
    {
        $request = new Request([], [
            'aggregations' => [
                ['name' => 'rules', 'type' => 'terms', 'field' => 'prices.rule.id'],
            ],
            'associations' => [
                'prices' => [
                    'aggregations' => [
                        ['name' => 'products', 'type' => 'terms', 'field' => 'product.id'],
                    ],
                ],
            ],
        ]);
        $request->setMethod(Request::METHOD_POST);

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        $rules = $criteria->getAggregation('rules');
        static::assertInstanceOf(TermsAggregation::class, $rules);
        static::assertSame('product.prices.ruleId', $rules->getField());

        $products = $criteria->getAssociation('prices')->getAggregation('products');
        static::assertInstanceOf(TermsAggregation::class, $products);
        static::assertSame('product_price.product.id', $products->getField());
    }

    public function testCriteriaToArray(): void
    {
        $criteria = (new Criteria())
            ->addSorting(new FieldSorting('order.createdAt', FieldSorting::DESCENDING))
            ->addSorting(new CountSorting('transactions.id', CountSorting::ASCENDING))
            ->addAssociation('transactions.paymentMethod')
            ->addAssociation('deliveries.shippingMethod')
            ->setLimit(1)
            ->setOffset((1 - 1) * 1)
            ->setTotalCountMode(100);

        $criteria->getAssociation('transaction')->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));

        $criteriaArray = $this->requestCriteriaBuilder->toArray($criteria);

        $testArray = [
            'total-count-mode' => 100,
            'limit' => 1,
            'associations' => [
                'transactions' => [
                    'total-count-mode' => 0,
                    'associations' => [
                        'paymentMethod' => [
                            'total-count-mode' => 0,
                        ],
                    ],
                ],
                'deliveries' => [
                    'total-count-mode' => 0,
                    'associations' => [
                        'shippingMethod' => [
                            'total-count-mode' => 0,
                        ],
                    ],
                ],
                'transaction' => [
                    'total-count-mode' => 0,
                    'sort' => [
                        [
                            'field' => 'createdAt',
                            'naturalSorting' => false,
                            'extensions' => [],
                            'order' => 'DESC',
                        ],
                    ],
                ],
            ],
            'sort' => [
                [
                    'field' => 'order.createdAt',
                    'naturalSorting' => false,
                    'extensions' => [],
                    'order' => 'DESC',
                ],
                [
                    'field' => 'transactions.id',
                    'naturalSorting' => false,
                    'extensions' => [],
                    'order' => 'ASC',
                    'type' => 'count',
                ],
            ],
        ];

        static::assertEquals($testArray, $criteriaArray);
    }

    /**
     * @param array<string, mixed> $sortingPayload
     * @param list<FieldSorting> $expectedParsedSortings
     */
    #[DataProvider('sortingCaseProvider')]
    public function testSorting(array $sortingPayload, array $expectedParsedSortings): void
    {
        $request = new Request([], $sortingPayload, [], [], []);
        $request->setMethod(Request::METHOD_POST);

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        $sorting = $criteria->getSorting();
        static::assertCount(\count($expectedParsedSortings), $sorting);
        foreach ($expectedParsedSortings as $index => $expectedParsedSorting) {
            static::assertInstanceOf($expectedParsedSorting::class, $sorting[$index]);
            static::assertSame($expectedParsedSorting->getField(), $sorting[$index]->getField());
            static::assertSame($expectedParsedSorting->getDirection(), $sorting[$index]->getDirection());
            static::assertSame($expectedParsedSorting->getNaturalSorting(), $sorting[$index]->getNaturalSorting());
        }
    }

    public static function sortingCaseProvider(): \Generator
    {
        yield 'manual score sorting' => [
            [
                'sort' => [
                    [
                        'field' => '_score',
                    ],
                ],
            ],
            [
                new FieldSorting('_score'),
            ],
        ];

        yield 'multiple sortings' => [
            [
                'sort' => [
                    [
                        'field' => 'id',
                        'order' => 'ASC',
                        'naturalSorting' => true,
                    ],
                    [
                        'field' => 'price',
                        'order' => 'DESC',
                    ],
                ],
            ],
            [
                new FieldSorting('product.id', FieldSorting::ASCENDING, true),
                new FieldSorting('product.price', FieldSorting::DESCENDING),
            ],
        ];

        yield 'count sorting' => [
            [
                'sort' => [
                    [
                        'field' => 'id',
                        'type' => 'count',
                    ],
                ],
            ],
            [
                new CountSorting('product.id'),
            ],
        ];

        yield 'simple sorting' => [
            [
                'sort' => 'id',
            ],
            [
                new FieldSorting('product.id'),
            ],
        ];

        yield 'multiple simple sortings' => [
            [
                'sort' => 'id,-price',
            ],
            [
                new FieldSorting('product.id'),
                new FieldSorting('product.price', FieldSorting::DESCENDING),
            ],
        ];

        yield 'empty array sorting' => [
            [
                'sort' => [],
            ],
            [],
        ];

        yield 'association id sorting uses the foreign key column' => [
            [
                'sort' => [
                    [
                        'field' => 'prices.rule.id',
                    ],
                ],
            ],
            [
                new FieldSorting('product.prices.ruleId'),
            ],
        ];

        yield 'simple association id sorting uses the foreign key column' => [
            [
                'sort' => '-prices.rule.id',
            ],
            [
                new FieldSorting('product.prices.ruleId', FieldSorting::DESCENDING),
            ],
        ];

        yield 'invalid order option falls back to ascending' => [
            [
                'sort' => [
                    [
                        'field' => 'id',
                        'order' => 'invalid',
                    ],
                ],
            ],
            [
                new FieldSorting('product.id'),
            ],
        ];

        yield 'true-ish naturals sort option' => [
            [
                'sort' => [
                    [
                        'field' => 'id',
                        'naturalSorting' => '1',
                    ],
                ],
            ],
            [
                new FieldSorting('product.id', FieldSorting::ASCENDING, true),
            ],
        ];

        yield 'false-ish naturals sort option' => [
            [
                'sort' => [
                    [
                        'field' => 'id',
                        'naturalSorting' => '0',
                    ],
                ],
            ],
            [
                new FieldSorting('product.id'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $sortingPayload
     */
    #[DataProvider('invalidSortingCaseProvider')]
    public function testInvalidSorting(array $sortingPayload, InvalidSortQueryException $expected): void
    {
        $request = new Request([], $sortingPayload, [], [], []);
        $request->setMethod(Request::METHOD_POST);

        $wasThrown = false;

        try {
            $this->requestCriteriaBuilder->handleRequest(
                $request,
                new Criteria(),
                $this->staticDefinitionRegistry->get(ProductDefinition::class),
                Context::createDefaultContext()
            );
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, (string) $expected->getParameter('path'));

            $wasThrown = true;
        }

        static::assertTrue($wasThrown);
    }

    public static function invalidSortingCaseProvider(): \Generator
    {
        yield 'empty string sorting' => [
            [
                'sort' => '',
            ],
            DataAbstractionLayerException::invalidSortQuery('The "sort" parameter needs to be a sorting array or a comma separated list of fields', '/sort'),
        ];

        yield 'boolean sorting' => [
            [
                'sort' => true,
            ],
            DataAbstractionLayerException::invalidSortQuery('The "sort" parameter needs to be a sorting array or a comma separated list of fields', '/sort'),
        ];

        yield 'numeric sorting' => [
            [
                'sort' => 5,
            ],
            DataAbstractionLayerException::invalidSortQuery('The "sort" parameter needs to be a sorting array or a comma separated list of fields', '/sort'),
        ];

        yield 'empty array sorting' => [
            [
                'sort' => [[]],
            ],
            DataAbstractionLayerException::invalidSortQuery('The "sort" array needs to be an associative array at least containing a field name', '/sort/0'),
        ];

        yield 'non nested array' => [
            [
                'sort' => ['id'],
            ],
            DataAbstractionLayerException::invalidSortQuery('The "sort" array needs to be an associative array at least containing a field name', '/sort/0'),
        ];

        yield 'field is not a string' => [
            [
                'sort' => [['field' => 1]],
            ],
            DataAbstractionLayerException::invalidSortQuery('The "sort" array needs to be an associative array at least containing a field name', '/sort/0'),
        ];

        yield 'array invalid second sorting' => [
            [
                'sort' => [['field' => 'id'], []],
            ],
            DataAbstractionLayerException::invalidSortQuery('The "sort" array needs to be an associative array at least containing a field name', '/sort/1'),
        ];
    }

    public function testMaxLimitForAssociations(): void
    {
        $aggregationParser = new AggregationParser();
        $builder = new RequestCriteriaBuilder(
            $aggregationParser,
            new ApiCriteriaValidator($this->staticDefinitionRegistry),
            new CriteriaArrayConverter($aggregationParser),
            new CompressedCriteriaDecoder(),
            100
        );

        $payload = [
            'associations' => [
                'options' => ['limit' => 101],
                'prices' => ['limit' => null],
                'categories' => [],
            ],
        ];

        $criteria = $builder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());

        static::assertTrue($criteria->hasAssociation('options'));
        static::assertTrue($criteria->hasAssociation('categories'));

        static::assertSame(100, $criteria->getLimit());
        static::assertSame(101, $criteria->getAssociation('options')->getLimit());
        static::assertNull($criteria->getAssociation('prices')->getLimit());
        static::assertNull($criteria->getAssociation('categories')->getLimit());
    }

    public function testInvalidAssociations(): void
    {
        $payload = [
            'associations' => [
                1 => [],
            ],
        ];

        $this->expectExceptionObject(FrameworkException::associationNotFound('1'));

        $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function protectedAssociationPayloadProvider(): iterable
    {
        yield 'association without ApiAware' => [
            ['associations' => ['hidden' => []]],
            'hidden',
        ];

        yield 'association restricted to the admin api' => [
            ['associations' => ['adminOnly' => []]],
            'adminOnly',
        ];

        yield 'nested association without ApiAware' => [
            ['associations' => ['exposed' => ['associations' => ['hidden' => []]]]],
            'hidden',
        ];

        yield 'association without ApiAware in fields' => [
            ['fields' => ['hidden.id']],
            'hidden',
        ];

        yield 'association restricted to the admin api in fields' => [
            ['fields' => ['adminOnly.id']],
            'adminOnly',
        ];

        yield 'nested association without ApiAware in fields' => [
            ['fields' => ['exposed.hidden.id']],
            'hidden',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @deprecated tag:v6.8.0 - Remove with the compatibility feature flag.
     */
    #[DataProvider('protectedAssociationPayloadProvider')]
    public function testProtectedAssociationIsRejectedForStoreApi(array $payload, string $expectedAccessor): void
    {
        $this->expectExceptionObject(DataAbstractionLayerException::accessorNotAllowedInApiScope($expectedAccessor));

        $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testIgnoredAssociationEmitsDeprecationBeforeNextMajor(): void
    {
        $triggerer = $this->createMock(Triggerer::class);
        $triggerer->expects($this->once())->method('deprecation')->with(
            '',
            '',
            'Requesting the association "api_aware_association_test.hidden" is deprecated because it is not available in the current API scope. It is ignored in 6.7 and will be rejected with HTTP 400 and FRAMEWORK__ACCESSOR_NOT_ALLOWED in 6.8. Remove it from the requested associations.',
        );
        $previousTriggerer = Feature::$triggerer;
        $previousEmitDeprecations = Feature::$emitDeprecations;
        $this->setEnvVars(['TESTS_RUNNING' => false]);
        Feature::$triggerer = $triggerer;
        Feature::$emitDeprecations = true;

        try {
            $criteria = $this->requestCriteriaBuilder->fromArray([
                'associations' => ['hidden' => []],
            ], new Criteria(), $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

            static::assertFalse($criteria->hasAssociation('hidden'));
        } finally {
            Feature::$triggerer = $previousTriggerer;
            Feature::$emitDeprecations = $previousEmitDeprecations;
        }
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testNonVisibleRequestedAssociationsAreIgnoredBeforeNextMajor(): void
    {
        $criteria = new Criteria();
        $payload = [
            'associations' => [
                'hidden' => ['associations' => ['doesNotExist' => []]],
                'adminOnly' => [],
                'exposed' => [
                    'associations' => [
                        'hidden' => ['associations' => ['doesNotExist' => []]],
                        'exposed' => [],
                    ],
                ],
            ],
        ];

        $criteria = $this->requestCriteriaBuilder->fromArray($payload, $criteria, $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

        static::assertFalse($criteria->hasAssociation('hidden'));
        static::assertFalse($criteria->hasAssociation('adminOnly'));
        static::assertFalse($criteria->getAssociation('exposed')->hasAssociation('hidden'));
        static::assertTrue($criteria->getAssociation('exposed')->hasAssociation('exposed'));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testClientCannotRemoveOrModifyServerAddedAssociationsBeforeNextMajor(): void
    {
        $criteria = (new Criteria())->addAssociations(['hidden.exposed', 'adminOnly', 'exposed.hidden.exposed']);
        $hidden = $criteria->getAssociation('hidden')->setLimit(7);
        $filter = new EqualsFilter('id', Uuid::randomHex());
        $hidden->addFilter($filter);
        $nestedHidden = $criteria->getAssociation('exposed')->getAssociation('hidden')->setLimit(9);
        $request = Request::create('/', Request::METHOD_POST, [
            'associations' => [
                'hidden' => [
                    'limit' => 1,
                    'associations' => ['doesNotExist' => []],
                    'filter' => [['type' => 'invalid']],
                ],
                'adminOnly' => [],
                'exposed' => ['associations' => ['hidden' => ['limit' => 1, 'fields' => ['doesNotExist']]]],
            ],
        ]);

        $result = $this->requestCriteriaBuilder->handleRequest($request, $criteria, $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

        static::assertSame($criteria, $result);
        static::assertSame($hidden, $result->getAssociation('hidden'));
        static::assertSame(7, $hidden->getLimit());
        static::assertSame([$filter], $hidden->getFilters());
        static::assertTrue($hidden->hasAssociation('exposed'));
        static::assertFalse($hidden->hasAssociation('doesNotExist'));
        static::assertTrue($result->hasAssociation('adminOnly'));
        static::assertSame($nestedHidden, $result->getAssociation('exposed')->getAssociation('hidden'));
        static::assertSame(9, $nestedHidden->getLimit());
        static::assertTrue($nestedHidden->hasAssociation('exposed'));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testNonVisibleAssociationsInFieldsAreIgnoredBeforeNextMajor(): void
    {
        $criteria = (new Criteria())->addFields(['exposed.id', 'hidden.id']);

        $result = $this->requestCriteriaBuilder->fromArray([
            'fields' => ['id', 'hidden.id', 'adminOnly.id', 'exposed.hidden.id', 'exposed.exposed.id'],
            'associations' => ['exposed' => ['fields' => ['id', 'hidden.id']]],
        ], $criteria, $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

        static::assertSame($criteria, $result);
        static::assertSame(['exposed.id', 'hidden.id', 'id', 'exposed.exposed.id'], $result->getFields());
        static::assertSame(['id'], $result->getAssociation('exposed')->getFields());
        static::assertFalse($result->hasAssociation('hidden'));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testOnlyNonVisibleAssociationFieldsAreIgnoredBeforeNextMajor(): void
    {
        $criteria = $this->requestCriteriaBuilder->fromArray([
            'fields' => ['hidden.id'],
        ], new Criteria(), $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

        static::assertSame([], $criteria->getFields());
        static::assertFalse($criteria->hasAssociation('hidden'));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testIgnoredFieldSelectionEmitsDeprecationBeforeNextMajor(): void
    {
        $triggerer = $this->createMock(Triggerer::class);
        $triggerer->expects($this->once())->method('deprecation')->with(
            '',
            '',
            'Requesting the field "api_aware_association_test.exposed.hidden.id" is deprecated because it traverses an association that is not available in the current API scope. It is ignored in 6.7 and will be rejected with HTTP 400 and FRAMEWORK__ACCESSOR_NOT_ALLOWED in 6.8. Remove it from the requested fields.',
        );
        $previousTriggerer = Feature::$triggerer;
        $previousEmitDeprecations = Feature::$emitDeprecations;
        $this->setEnvVars(['TESTS_RUNNING' => false]);
        Feature::$triggerer = $triggerer;
        Feature::$emitDeprecations = true;

        try {
            $criteria = $this->requestCriteriaBuilder->fromArray([
                'fields' => ['exposed.hidden.id'],
            ], new Criteria(), $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

            static::assertSame([], $criteria->getFields());
        } finally {
            Feature::$triggerer = $previousTriggerer;
            Feature::$emitDeprecations = $previousEmitDeprecations;
        }
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testNonVisibleAssociationFilterIsStillRejectedBeforeNextMajor(): void
    {
        $this->expectExceptionObject(DataAbstractionLayerException::accessorNotAllowedInApiScope('api_aware_association_test.hidden.exposedId'));

        $this->requestCriteriaBuilder->fromArray([
            'filter' => [['type' => 'equals', 'field' => 'hidden.exposedId', 'value' => Uuid::randomHex()]],
        ], new Criteria(), $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());
    }

    public function testApiAwareAssociationIsAcceptedForStoreApi(): void
    {
        $payload = [
            'associations' => [
                'exposed' => [
                    'associations' => ['exposed' => []],
                ],
            ],
        ];

        $criteria = $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

        static::assertTrue($criteria->hasAssociation('exposed'));
        static::assertTrue($criteria->getAssociation('exposed')->hasAssociation('exposed'));
    }

    public function testAssociationAddedServerSideIsNotRejected(): void
    {
        $criteria = new Criteria();
        $criteria->addAssociation('hidden');

        $criteria = $this->requestCriteriaBuilder->fromArray(['limit' => 1], $criteria, $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

        static::assertTrue($criteria->hasAssociation('hidden'));
    }

    public function testAssociationWithoutApiAwareIsAcceptedForAdminApi(): void
    {
        $payload = ['associations' => ['hidden' => []]];

        $context = new Context(new AdminApiSource(Uuid::randomHex()));

        $criteria = $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->getApiAwareAssociationDefinition(), $context);

        static::assertTrue($criteria->hasAssociation('hidden'));
    }

    public function testApiAwareAssociationInFieldsIsAcceptedForStoreApi(): void
    {
        $criteria = $this->requestCriteriaBuilder->fromArray(['fields' => ['id', 'exposed.exposed.id']], new Criteria(), $this->getApiAwareAssociationDefinition(), $this->createStoreApiContext());

        static::assertSame(['id', 'exposed.exposed.id'], $criteria->getFields());
    }

    public function testAssociationInFieldsWithoutApiAwareIsAcceptedForAdminApi(): void
    {
        $context = new Context(new AdminApiSource(Uuid::randomHex()));

        $criteria = $this->requestCriteriaBuilder->fromArray(['fields' => ['hidden.id']], new Criteria(), $this->getApiAwareAssociationDefinition(), $context);

        static::assertSame(['hidden.id'], $criteria->getFields());
    }

    /**
     * Partial loading turns `stateMachineState.orders` into a loaded association, which the `associations`
     * parameter already rejects for the Store API.
     */
    public function testOrdersOfAnOrderStateCannotBeLoadedThroughFields(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [new OrderDefinition(), new StateMachineStateDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $aggregationParser = new AggregationParser();
        $builder = new RequestCriteriaBuilder(
            $aggregationParser,
            new ApiCriteriaValidator($registry),
            new CriteriaArrayConverter($aggregationParser),
            new CompressedCriteriaDecoder(),
        );

        $this->expectExceptionObject(DataAbstractionLayerException::accessorNotAllowedInApiScope('orders'));

        $builder->fromArray(['fields' => ['stateMachineState.orders.orderNumber']], new Criteria(), $registry->get(OrderDefinition::class), $this->createStoreApiContext());
    }

    public function testInvalidAssociationsCriteria(): void
    {
        $payload = [
            'associations' => [
                'prices' => 'invalid',
            ],
        ];

        $criteria = $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());

        static::assertCount(0, $criteria->getAssociations());
    }

    #[DataProvider('providerTotalCount')]
    public function testDifferentTotalCount(mixed $totalCountMode, int $expectedMode): void
    {
        $payload = [
            'total-count-mode' => $totalCountMode,
        ];

        $criteria = $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        static::assertSame($expectedMode, $criteria->getTotalCountMode());
    }

    /**
     * @return iterable<array{string, int}>
     */
    public static function providerTotalCount(): iterable
    {
        yield [
            '0',
            Criteria::TOTAL_COUNT_MODE_NONE,
        ];

        yield [
            '1',
            Criteria::TOTAL_COUNT_MODE_EXACT,
        ];

        yield [
            '2',
            Criteria::TOTAL_COUNT_MODE_NEXT_PAGES,
        ];

        yield [
            '3',
            Criteria::TOTAL_COUNT_MODE_NONE,
        ];

        yield [
            '-3',
            Criteria::TOTAL_COUNT_MODE_NONE,
        ];

        yield [
            'none',
            Criteria::TOTAL_COUNT_MODE_NONE,
        ];

        yield [
            'none-2',
            Criteria::TOTAL_COUNT_MODE_NONE,
        ];

        yield [
            'exact',
            Criteria::TOTAL_COUNT_MODE_EXACT,
        ];

        yield [
            'next-pages',
            Criteria::TOTAL_COUNT_MODE_NEXT_PAGES,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('maxLimitTotalCountModeProvider')]
    public function testMaxLimitTotalCountMode(array $payload, int $expectedMode): void
    {
        $criteria = $this->createMaxLimitBuilder()->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());

        static::assertSame($expectedMode, $criteria->getTotalCountMode());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function maxLimitTotalCountModeProvider(): iterable
    {
        yield 'max limit applied without a requested mode' => [[], Criteria::TOTAL_COUNT_MODE_EXACT];
        yield 'max limit applied with the requested mode none' => [['total-count-mode' => 'none'], Criteria::TOTAL_COUNT_MODE_NONE];
        yield 'max limit applied with the requested mode next-pages' => [['total-count-mode' => 'next-pages'], Criteria::TOTAL_COUNT_MODE_NEXT_PAGES];
        yield 'requested limit without a requested mode' => [['limit' => 10], Criteria::TOTAL_COUNT_MODE_NONE];
        yield 'requested limit and page without a requested mode' => [['limit' => 10, 'page' => 2], Criteria::TOTAL_COUNT_MODE_NONE];
    }

    public function testMaxLimitKeepsTheTotalCountModeOfTheGivenCriteria(): void
    {
        $criteria = (new Criteria())->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NEXT_PAGES);

        $criteria = $this->createMaxLimitBuilder()->fromArray([], $criteria, $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());

        static::assertSame(Criteria::TOTAL_COUNT_MODE_NEXT_PAGES, $criteria->getTotalCountMode());
    }

    public function testWithoutMaxLimitTheTotalCountModeStaysNone(): void
    {
        $criteria = $this->requestCriteriaBuilder->fromArray([], new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());

        static::assertNull($criteria->getLimit());
        static::assertSame(Criteria::TOTAL_COUNT_MODE_NONE, $criteria->getTotalCountMode());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testMaxLimitKeepsTheTotalCountModeNoneBeforeTheMajor(): void
    {
        $criteria = $this->createMaxLimitBuilder()->fromArray([], new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());

        static::assertSame(100, $criteria->getLimit());
        static::assertSame(Criteria::TOTAL_COUNT_MODE_NONE, $criteria->getTotalCountMode());
    }

    /**
     * @param array<string, mixed> $pagingPayload
     */
    #[DataProvider('providerPaging')]
    public function testPaging(array $pagingPayload, ?int $expectedOffset, ?int $expectedLimit): void
    {
        $criteria = $this->requestCriteriaBuilder->fromArray($pagingPayload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        static::assertSame($expectedOffset, $criteria->getOffset());
        static::assertSame($expectedLimit, $criteria->getLimit());
    }

    public function testPageOffsetUsesFallbackLimitWhenRequestHasNoLimit(): void
    {
        $aggregationParser = new AggregationParser();
        $maxLimit = 500;

        $builder = new RequestCriteriaBuilder(
            $aggregationParser,
            new ApiCriteriaValidator($this->staticDefinitionRegistry),
            new CriteriaArrayConverter($aggregationParser),
            new CompressedCriteriaDecoder(),
            $maxLimit
        );

        $criteria = $builder->fromArray(
            ['page' => 2],
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        static::assertSame($maxLimit, $criteria->getLimit());
        static::assertSame($maxLimit, $criteria->getOffset());
    }

    public static function providerPaging(): \Generator
    {
        yield 'offset correctly calculated' => [
            ['page' => 3, 'limit' => 10],
            20,
            10,
        ];

        yield 'no page' => [
            ['limit' => 10],
            null,
            10,
        ];

        yield 'no limit' => [
            ['page' => '3'],
            0,
            null,
        ];

        yield 'no paging info' => [
            [],
            null,
            null,
        ];
    }

    /**
     * @param array<string, mixed> $pagingPayload
     */
    #[DataProvider('providerInvalidPaging')]
    public function testInvalidPaging(array $pagingPayload, InvalidPageQueryException|InvalidLimitQueryException $expected, string $pointer): void
    {
        $wasThrown = false;

        try {
            $this->requestCriteriaBuilder->fromArray($pagingPayload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            $wasThrown = true;
        }

        static::assertTrue($wasThrown);
    }

    public static function providerInvalidPaging(): \Generator
    {
        yield 'empty page' => [
            ['page' => '', 'limit' => 10],
            new InvalidPageQueryException('(empty)'),
            '/page',
        ];

        yield 'negative page' => [
            ['page' => '-3', 'limit' => 10],
            new InvalidPageQueryException(-3),
            '/page',
        ];

        yield 'page overflows the offset' => [
            ['page' => \PHP_INT_MAX, 'limit' => 10],
            new InvalidPageQueryException(\PHP_INT_MAX),
            '/page',
        ];

        yield 'numeric string page overflows the offset' => [
            ['page' => '1e30', 'limit' => 10],
            new InvalidPageQueryException(\PHP_INT_MAX),
            '/page',
        ];

        yield 'page is string' => [
            ['page' => 'foo', 'limit' => 10],
            new InvalidPageQueryException('foo'),
            '/page',
        ];

        yield 'negative limit' => [
            ['page' => '3', 'limit' => '-10'],
            new InvalidLimitQueryException(-10),
            '/limit',
        ];

        yield 'empty limit' => [
            ['page' => '3', 'limit' => ''],
            new InvalidLimitQueryException('(empty)'),
            '/limit',
        ];

        yield 'limit is string' => [
            ['page' => '3', 'limit' => 'foo'],
            new InvalidLimitQueryException('foo'),
            '/limit',
        ];
    }

    /**
     * @param array<string, mixed> $aggregation
     */
    #[DataProvider('invalidAggregationProvider')]
    public function testInvalidAggregation(array $aggregation, string $message, string $pointer): void
    {
        try {
            $this->requestCriteriaBuilder->fromArray(
                ['aggregations' => [['name' => 'agg'] + $aggregation]],
                new Criteria(),
                $this->staticDefinitionRegistry->get(ProductDefinition::class),
                Context::createDefaultContext()
            );
        } catch (SearchRequestException $e) {
            $errors = iterator_to_array($e->getErrors(), false);
            static::assertCount(1, $errors);
            static::assertSame($message, $errors[0]['detail']);
            static::assertSame($pointer, $errors[0]['source']['pointer']);

            return;
        }

        static::fail('Expected a SearchRequestException');
    }

    public static function invalidAggregationProvider(): \Generator
    {
        $missingField = 'The aggregation should contain a "field".';
        $missingFilter = 'The aggregation should contain an array of filters in property "filter".';

        yield 'missing field' => [['type' => 'terms'], $missingField, '/aggregations/0/terms/field'];
        yield 'empty field' => [['type' => 'terms', 'field' => ''], $missingField, '/aggregations/0/terms/field'];
        yield 'non string field' => [['type' => 'terms', 'field' => 5], $missingField, '/aggregations/0/terms/field'];
        yield 'missing filter' => [['type' => 'filter', 'aggregation' => ['name' => 'nested', 'type' => 'count', 'field' => 'id']], $missingFilter, '/aggregations/0/filter/field'];
        yield 'non array filter' => [['type' => 'filter', 'filter' => 'name', 'aggregation' => ['name' => 'nested', 'type' => 'count', 'field' => 'id']], $missingFilter, '/aggregations/0/filter/field'];
        yield 'missing nested aggregation' => [['type' => 'filter', 'filter' => [['type' => 'equals', 'field' => 'name', 'value' => 'foo']]], $missingFilter, '/aggregations/0/filter/field'];
        yield 'non array nested aggregation' => [['type' => 'filter', 'filter' => [['type' => 'equals', 'field' => 'name', 'value' => 'foo']], 'aggregation' => 'count'], $missingFilter, '/aggregations/0/filter/field'];
    }

    public function testSimpleFilterAddsExceptionWithBlankKey(): void
    {
        $payload = [
            'filter' => [
                'name' => 'test',
                '' => 'test',
            ],
        ];

        $pointer = '/filter/1';
        $expected = DataAbstractionLayerException::invalidFilterQuery('The key for filter at position "1" must not be blank.', $pointer);
        static::assertInstanceOf(InvalidFilterQueryException::class, $expected);

        $this->expectExceptionObject(new SearchRequestException([$pointer => [$expected]]));

        try {
            $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            throw $e;
        }
    }

    public function testSimpleFilterAddsExceptionWithBlankValue(): void
    {
        $field = 'name';
        $payload = [
            'filter' => [
                $field => '',
            ],
        ];

        $pointer = '/filter/' . $field;
        $expected = DataAbstractionLayerException::invalidFilterQuery(\sprintf('The value for filter "%s" must not be blank.', $field), $pointer);
        static::assertInstanceOf(InvalidFilterQueryException::class, $expected);

        $this->expectExceptionObject(new SearchRequestException([$pointer => [$expected]]));

        try {
            $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            throw $e;
        }
    }

    public function testSimpleFilterAddsExceptionWithArrayInValue(): void
    {
        $field = 'name';
        $payload = [
            'filter' => [
                $field => ['test'],
            ],
        ];

        $pointer = '/filter/' . $field;
        $expected = DataAbstractionLayerException::invalidFilterQuery(\sprintf('The value for filter "%s" must be scalar.', $field), $pointer);
        static::assertInstanceOf(InvalidFilterQueryException::class, $expected);

        $this->expectExceptionObject(new SearchRequestException([$pointer => [$expected]]));

        try {
            $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            throw $e;
        }
    }

    public function testFilterElementIsInvalid(): void
    {
        $payload = [
            'filter' => [
                0 => 'test',
            ],
        ];

        $pointer = '/filter/0';
        $expected = DataAbstractionLayerException::invalidFilterQuery('The filter parameter has to be an array.', $pointer);
        static::assertInstanceOf(InvalidFilterQueryException::class, $expected);

        $this->expectExceptionObject(new SearchRequestException([$pointer => [$expected]]));

        try {
            $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            throw $e;
        }
    }

    public function testGroupingIsNotArray(): void
    {
        $this->expectExceptionObject(DataAbstractionLayerException::expectedArrayWithType('grouping', 'string'));

        $this->requestCriteriaBuilder->fromArray(['grouping' => 'name'], new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidGroupingFieldProvider(): iterable
    {
        yield 'null' => [null];
        yield 'integer' => [1];
        yield 'array' => [['name']];
        yield 'empty string' => [''];
    }

    #[DataProvider('invalidGroupingFieldProvider')]
    public function testGroupingFieldIsNotAFieldName(mixed $field): void
    {
        $this->expectExceptionObject(DataAbstractionLayerException::invalidGroupingQuery('The "grouping" parameter needs to be a list of field names', '/grouping/1'));

        $this->requestCriteriaBuilder->fromArray(['grouping' => ['name', $field]], new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
    }

    public function testFilterElementIsNotArray(): void
    {
        $payload = [
            'filter' => 123,
        ];

        $pointer = '/filter';
        $expected = DataAbstractionLayerException::invalidFilterQuery('The filter parameter has to be a list of filters.', $pointer);
        static::assertInstanceOf(InvalidFilterQueryException::class, $expected);

        $this->expectExceptionObject(new SearchRequestException([$pointer => [$expected]]));

        try {
            $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            throw $e;
        }
    }

    public function testSimplePostFilterAddsExceptionWithArrayInValue(): void
    {
        $field = 'name';
        $payload = [
            'post-filter' => [
                $field => ['test'],
            ],
        ];

        $pointer = '/post-filter/' . $field;
        $expected = DataAbstractionLayerException::invalidFilterQuery(\sprintf('The value for post-filter "%s" must be scalar.', $field), $pointer);
        static::assertInstanceOf(InvalidFilterQueryException::class, $expected);

        $this->expectExceptionObject(new SearchRequestException([$pointer => [$expected]]));

        try {
            $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            throw $e;
        }
    }

    public function testPostFilterElementIsInvalid(): void
    {
        $payload = [
            'post-filter' => [
                0 => 'test',
            ],
        ];

        $pointer = '/post-filter/0';
        $expected = DataAbstractionLayerException::invalidFilterQuery('The post-filter parameter has to be an array.', $pointer);
        static::assertInstanceOf(InvalidFilterQueryException::class, $expected);

        $this->expectExceptionObject(new SearchRequestException([$pointer => [$expected]]));

        try {
            $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            throw $e;
        }
    }

    public function testPostFilterElementIsNotArray(): void
    {
        $payload = [
            'post-filter' => 123,
        ];

        $pointer = '/post-filter';
        $expected = DataAbstractionLayerException::invalidFilterQuery('The post-filter parameter has to be a list of filters.', $pointer);
        static::assertInstanceOf(InvalidFilterQueryException::class, $expected);

        $this->expectExceptionObject(new SearchRequestException([$pointer => [$expected]]));

        try {
            $this->requestCriteriaBuilder->fromArray($payload, new Criteria(), $this->staticDefinitionRegistry->get(ProductDefinition::class), Context::createDefaultContext());
        } catch (SearchRequestException $e) {
            self::assertSingleInnerException($e, $expected, $pointer);

            throw $e;
        }
    }

    public function testIncludesArrayValidation(): void
    {
        $payload = [
            'includes' => ['product', 'category'],
        ];

        $request = new Request([], $payload, [], [], []);
        $request->setMethod(Request::METHOD_POST);

        $criteria = new Criteria();

        $this->requestCriteriaBuilder->handleRequest(
            $request,
            $criteria,
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        $payload['includes'] = 'string_instead_of_array';

        $request = new Request(request: $payload);
        $request->setMethod(Request::METHOD_POST);

        $this->expectExceptionObject(DataAbstractionLayerException::expectedArrayWithType('includes', 'string'));

        $this->requestCriteriaBuilder->handleRequest(
            $request,
            $criteria,
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );
    }

    public function testExcludesArrayValidation(): void
    {
        $payload = [
            'excludes' => ['product', 'category'],
        ];

        $request = new Request(request: $payload);
        $request->setMethod(Request::METHOD_POST);

        $criteria = new Criteria();

        $this->requestCriteriaBuilder->handleRequest(
            $request,
            $criteria,
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        $payload['excludes'] = 'string_instead_of_array';

        $request = new Request([], $payload, [], [], []);
        $request->setMethod(Request::METHOD_POST);

        $this->expectExceptionObject(DataAbstractionLayerException::expectedArrayWithType('excludes', 'string'));

        $this->requestCriteriaBuilder->handleRequest(
            $request,
            $criteria,
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('searchInfoHeaderProvider')]
    public function testIncludeSearchInfoHeader(array $data, bool $expectedState): void
    {
        $request = new Request();
        $request->setMethod(Request::METHOD_POST);

        if (isset($data['headerValue'])) {
            $request->headers->set(PlatformRequest::HEADER_INCLUDE_SEARCH_INFO, $data['headerValue']);
        }

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        static::assertSame($expectedState, $criteria->hasState(Criteria::STATE_DISABLE_SEARCH_INFO));
    }

    /**
     * @return iterable<string, array{data: array{headerValue?: string}, expectedState: bool}>
     */
    public static function searchInfoHeaderProvider(): iterable
    {
        yield 'no header set (default behavior)' => [
            'data' => [],
            'expectedState' => false,
        ];

        yield 'header set to 1 (enable search info)' => [
            'data' => ['headerValue' => '1'],
            'expectedState' => false,
        ];

        yield 'header set to 0 (disable search info)' => [
            'data' => ['headerValue' => '0'],
            'expectedState' => true,
        ];

        yield 'header set to other value (enable search info)' => [
            'data' => ['headerValue' => 'anything'],
            'expectedState' => false,
        ];
    }

    public function testIncludeSearchInfoHeaderIsReadWithCompressedCriteria(): void
    {
        $request = new Request([
            '_criteria' => self::gzipAndBase64UrlEncode(json_encode(['limit' => 5], \JSON_THROW_ON_ERROR)),
        ]);
        $request->setMethod(Request::METHOD_GET);
        $request->headers->set(PlatformRequest::HEADER_INCLUDE_SEARCH_INFO, '0');

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        static::assertSame(5, $criteria->getLimit());
        static::assertTrue($criteria->hasState(Criteria::STATE_DISABLE_SEARCH_INFO));
    }

    public function testCompressedCriteriaParameter(): void
    {
        $criteriaData = [
            'limit' => 25,
            'page' => 2,
            'filter' => [
                ['type' => 'equals', 'field' => 'active', 'value' => true],
            ],
            'sort' => [
                ['field' => 'id', 'order' => 'ASC'],
            ],
            'includes' => ['product', 'category'],
        ];

        // Compress and encode the criteria data
        $jsonData = json_encode($criteriaData, \JSON_THROW_ON_ERROR);
        $encodedCriteria = self::gzipAndBase64UrlEncode($jsonData);

        $request = new Request(['_criteria' => $encodedCriteria]);
        $request->setMethod(Request::METHOD_GET);

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        static::assertSame(25, $criteria->getLimit());
        static::assertSame(25, $criteria->getOffset()); // page 2 with limit 25 = offset 25
        static::assertCount(1, $criteria->getFilters());
        static::assertCount(1, $criteria->getSorting());
        static::assertSame(['product', 'category'], $criteria->getIncludes());
    }

    public function testCompressedCriteriaParameterTakesPrecedenceOverIndividualParameters(): void
    {
        $criteriaData = [
            'limit' => 50,
            'page' => 1,
            'filter' => [
                ['type' => 'equals', 'field' => 'active', 'value' => true],
            ],
        ];

        // Compress and encode the criteria data
        $jsonData = json_encode($criteriaData, \JSON_THROW_ON_ERROR);
        $encodedCriteria = self::gzipAndBase64UrlEncode($jsonData);

        // Add conflicting individual parameters
        $request = new Request([
            '_criteria' => $encodedCriteria,
            'limit' => 10, // This should be ignored
            'page' => 3,   // This should be ignored
            'filter' => [  // This should be ignored
                ['type' => 'equals', 'field' => 'name', 'value' => 'test'],
            ],
        ]);
        $request->setMethod(Request::METHOD_GET);

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        // Should use values from _criteria parameter, not individual parameters
        static::assertSame(50, $criteria->getLimit());
        static::assertSame(0, $criteria->getOffset()); // page 1 with limit 50 = offset 0
        static::assertCount(1, $criteria->getFilters());

        // Verify the filter is from _criteria, not individual parameter
        $filter = $criteria->getFilters()[0];
        static::assertSame(['product.active'], $filter->getFields());
    }

    public function testIndividualParametersAreKeptNextToCompressedCriteria(): void
    {
        $encodedCriteria = self::gzipAndBase64UrlEncode(json_encode([
            'filter' => [
                ['type' => 'equals', 'field' => 'active', 'value' => true],
            ],
        ], \JSON_THROW_ON_ERROR));

        $request = new Request([
            '_criteria' => $encodedCriteria,
            'limit' => '10',
            'page' => '2',
        ]);
        $request->setMethod(Request::METHOD_GET);

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        static::assertSame(10, $criteria->getLimit());
        static::assertSame(10, $criteria->getOffset());
        static::assertCount(1, $criteria->getFilters());
    }

    public function testCompressedCriteriaFieldReplacesTheIndividualParameterAsAWhole(): void
    {
        $encodedCriteria = self::gzipAndBase64UrlEncode(json_encode([
            'filter' => [
                ['type' => 'equals', 'field' => 'active', 'value' => true],
            ],
        ], \JSON_THROW_ON_ERROR));

        $request = new Request([
            '_criteria' => $encodedCriteria,
            'filter' => [
                ['type' => 'equals', 'field' => 'name', 'value' => 'test'],
                ['type' => 'equals', 'field' => 'stock', 'value' => '1'],
            ],
        ]);
        $request->setMethod(Request::METHOD_GET);

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        static::assertCount(1, $criteria->getFilters(), 'The filters of both sources must not be mixed');
        static::assertSame(['product.active'], $criteria->getFilters()[0]->getFields());
    }

    #[WithoutErrorHandler]
    public function testInvalidCompressedCriteriaParameterThrowsException(): void
    {
        // Test integration with invalid base64 - detailed unit tests are in CompressedCriteriaDecoderTest
        $invalidBase64 = 'invalid-base64-format-with-special-chars!@#$%';

        $request = new Request(['_criteria' => $invalidBase64]);
        $request->setMethod(Request::METHOD_GET);

        $this->expectException(DataAbstractionLayerException::class);

        $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );
    }

    public function testCompressedCriteriaParameterPreparedInJS(): void
    {
        // This is a real-world example of encoded criteria
        $encodedCriteria = 'H4sIAHfzwmgAA31UTW_bMAz9LzrnsO2Y25ChWLEVKNbuNBQGI7M2UVny9JHMK_rfR0qu7CRdT5Yp8j3q8UnPytBAUW0_ftioETpU208bRVab1GJQ22elh9DIRhOM47xfilq1UXEakT85tlF74_TTtcS1s4_U8aKFCLID-qnzLtn2BluCG9dK2VlUPXDhK03GEh7BDgtVpl0Kd844_wYU94Q6krO3LpB8T8DnvXqMy-pMv6IN9Jdsl_teAVUAC0POKrirulkIrhm9a5PO0g0zyRz6gQfCoxTNMCy59jTmFjfKQ2Tqzwf0wsiQYHQyELHd9QgjhnjrSZ_u_CciHEvoOwVBrrmOKaQr8GhjHmOZsQcbcgH_uNzVdStI3P6IPlKGHcCmR9Ax-QwS0P30JvN5F8IdGsNU8g8HIAN7g3dRJswJKUQ3XBGajMo_OTxghHuKRlqT9ZcTUSTyDaej86WV5HUPgTFxDCu1myJ11Zx3aiT2adhbbkYAjtTGnr89UteLl5M3NbupqVInO28UsFbijKpuM2ZdpcBSHdHvBDZSnHhpWP4SXvUrLhybonJ1Vw6eTyJ75bxyuZjvpQozTyPfLscD5KWMwcvcr8hE9CIJGhw4kOUtzitvBI-oFJ1Oc4lFF0Ekgq7z2LF75UYUevHL9F6r5eTru0BhNDDdy3W6wFgJdXng2b5aXoiv-GdX3pzXu1d6WDtlbeBzQDaveHLBfXh5-Qd2KWaANAUAAA';
        $request = new Request(['_criteria' => $encodedCriteria]);
        $request->setMethod(Request::METHOD_GET);

        $criteria = $this->requestCriteriaBuilder->handleRequest(
            $request,
            new Criteria(),
            $this->staticDefinitionRegistry->get(ProductDefinition::class),
            Context::createDefaultContext()
        );

        // Verify basic criteria properties
        static::assertSame(10, $criteria->getLimit());
        static::assertSame(10, $criteria->getOffset());

        // Verify includes are properly set
        $includes = $criteria->getIncludes();
        static::assertIsArray($includes);
        static::assertArrayHasKey('product', $includes);
        static::assertArrayHasKey('media', $includes);
        static::assertArrayHasKey('product_media', $includes);
        static::assertArrayHasKey('calculated_price', $includes);

        // Verify specific includes contain expected fields
        static::assertContains('name', $includes['product']);
        static::assertContains('description', $includes['product']);
        static::assertContains('ratingAverage', $includes['product']);
        static::assertContains('url', $includes['media']);
        static::assertContains('width', $includes['media']);
        static::assertContains('height', $includes['media']);
    }

    private static function assertSingleInnerException(
        SearchRequestException $exception,
        InvalidFilterQueryException|InvalidSortQueryException|InvalidLimitQueryException|InvalidPageQueryException $expected,
        string $pointer
    ): void {
        $errors = iterator_to_array($exception->getErrors(), false);
        static::assertCount(1, $errors);

        $error = $errors[0];

        static::assertSame($expected->getErrorCode(), $error['code']);
        static::assertSame($expected->getMessage(), $error['detail']);
        static::assertSame((string) $expected->getStatusCode(), $error['status']);
        static::assertSame($pointer, $error['source']['pointer']);
    }

    private static function gzipAndBase64UrlEncode(string $data): string
    {
        $gzippedData = gzencode($data);
        static::assertNotFalse($gzippedData, 'Gzip compressing failed');

        return Base64::urlEncode($gzippedData);
    }

    private function getApiAwareAssociationDefinition(): EntityDefinition
    {
        return $this->staticDefinitionRegistry->get(ApiAwareAssociationDefinition::class);
    }

    private function createStoreApiContext(): Context
    {
        return new Context(new SalesChannelApiSource(Uuid::randomHex()));
    }

    private function createMaxLimitBuilder(): RequestCriteriaBuilder
    {
        $aggregationParser = new AggregationParser();

        return new RequestCriteriaBuilder(
            $aggregationParser,
            new ApiCriteriaValidator($this->staticDefinitionRegistry),
            new CriteriaArrayConverter($aggregationParser),
            new CompressedCriteriaDecoder(),
            maxLimit: 100,
        );
    }
}

/**
 * @internal
 */
class ApiAwareAssociationDefinition extends EntityDefinition
{
    final public const ENTITY_NAME = 'api_aware_association_test';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required(), new ApiAware()),
            (new FkField('exposed_id', 'exposedId', ApiAwareReferenceDefinition::class))->addFlags(new ApiAware()),
            (new FkField('hidden_id', 'hiddenId', ApiAwareReferenceDefinition::class))->addFlags(new ApiAware()),
            (new FkField('admin_only_id', 'adminOnlyId', ApiAwareReferenceDefinition::class))->addFlags(new ApiAware()),
            (new ManyToOneAssociationField('exposed', 'exposed_id', ApiAwareReferenceDefinition::class, 'id', false))->addFlags(new ApiAware()),
            new ManyToOneAssociationField('hidden', 'hidden_id', ApiAwareReferenceDefinition::class, 'id', false),
            (new ManyToOneAssociationField('adminOnly', 'admin_only_id', ApiAwareReferenceDefinition::class, 'id', false))->addFlags(new ApiAware(AdminApiSource::class)),
        ]);
    }
}

/**
 * @internal
 */
class ApiAwareReferenceDefinition extends EntityDefinition
{
    final public const ENTITY_NAME = 'api_aware_reference_test';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required(), new ApiAware()),
            (new FkField('exposed_id', 'exposedId', self::class))->addFlags(new ApiAware()),
            (new FkField('hidden_id', 'hiddenId', self::class))->addFlags(new ApiAware()),
            (new ManyToOneAssociationField('exposed', 'exposed_id', self::class, 'id', false))->addFlags(new ApiAware()),
            new ManyToOneAssociationField('hidden', 'hidden_id', self::class, 'id', false),
        ]);
    }
}
