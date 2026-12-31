<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\Sync;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Sync\SyncBehavior;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Api\Sync\SyncResult;
use Shopware\Core\Framework\Api\Sync\SyncService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidForeignKeyReferenceException;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\CallableClass;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Assert\WriteViolations;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @internal
 */
#[Package('framework')]
class SyncServiceTest extends TestCase
{
    use IntegrationTestBehaviour;

    private SyncService $service;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = static::getContainer()->get(SyncService::class);
        $this->connection = static::getContainer()->get(Connection::class);
    }

    public function testDeleteViaCriteria(): void
    {
        $ids = new IdsCollection();

        $products = [
            (new ProductBuilder($ids, 'p1'))
                ->price(100)
                ->category('c1')
                ->build(),
            (new ProductBuilder($ids, 'p2'))
                ->price(100)
                ->category('c2')
                ->build(),
        ];

        static::getContainer()->get('product.repository')->create($products, Context::createDefaultContext());

        $operations = [
            new SyncOperation(
                'delete-products',
                'product',
                SyncOperation::ACTION_DELETE,
                [],
                [['type' => 'equals', 'field' => 'categories.id', 'value' => $ids->get('c1')]]
            ),
        ];

        $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());

        $existing = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM product WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($ids->getList(['p1', 'p2']))],
            ['ids' => ArrayParameterType::BINARY]
        );

        static::assertCount(1, $existing);
        static::assertContains($ids->get('p2'), $existing);
    }

    public function testSendNoneExistingId(): void
    {
        $ids = new IdsCollection();

        $operations = [
            new SyncOperation('delete-price', 'product_price', 'delete', [['id' => $ids->get('not-existing-price')]]),
        ];

        $result = $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());

        static::assertSame([], $result->getDeleted());

        $expected = ['product_price' => [$ids->get('not-existing-price')]];

        static::assertSame($expected, $result->getNotFound());
    }

    public function testDeleteProductMediaAndUpdateProduct(): void
    {
        $ids = new IdsCollection();
        $product = (new ProductBuilder($ids, 'p1'))
            ->price(100)
            ->media('media-1')
            ->media('media-2')
            ->media('media-3')
            ->build();

        static::getContainer()->get('product.repository')
            ->create([$product], Context::createDefaultContext());

        $operations = [
            new SyncOperation('delete-media', 'product_media', 'delete', [['id' => $ids->get('media-2')]]),
            new SyncOperation('update-product', 'product', 'upsert', [['id' => $ids->get('p1'), 'media' => [['id' => $ids->get('media-3'), 'position' => 10]]]]),
        ];

        $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());
        $exists = $this->connection->fetchAllAssociative(
            'SELECT id FROM product_media WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($ids->getList(['media-2']))],
            ['ids' => ArrayParameterType::BINARY]
        );
        static::assertCount(0, $exists);
    }

    public function testDeletingAProductAndThenItsCoverReportsTheProductAsDeleted(): void
    {
        $ids = new IdsCollection();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'cover-product'))->price(100)->cover('cover-media')->build(),
        ], Context::createDefaultContext());

        $result = $this->service->sync([
            new SyncOperation('delete-product', 'product', SyncOperation::ACTION_DELETE, [['id' => $ids->get('cover-product')]]),
            new SyncOperation('delete-cover', 'product_media', SyncOperation::ACTION_DELETE, [['id' => $ids->get('cover-media')]]),
        ], Context::createDefaultContext(), new SyncBehavior());

        static::assertSame([$ids->get('cover-product')], $result->getDeleted()['product'] ?? []);
        static::assertArrayNotHasKey('product', $result->getData());
    }

    public function testDeletingAProductAndThenItsPriceReportsTheProductAsDeleted(): void
    {
        $ids = new IdsCollection();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'priced-product'))->price(100)->prices('price-rule', 50)->build(),
        ], Context::createDefaultContext());

        $priceId = $this->connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM product_price WHERE product_id = :productId',
            ['productId' => Uuid::fromHexToBytes($ids->get('priced-product'))]
        );
        static::assertIsString($priceId);

        $result = $this->service->sync([
            new SyncOperation('delete-product', 'product', SyncOperation::ACTION_DELETE, [['id' => $ids->get('priced-product')]]),
            new SyncOperation('delete-price', 'product_price', SyncOperation::ACTION_DELETE, [['id' => $priceId]]),
        ], Context::createDefaultContext(), new SyncBehavior());

        static::assertSame([$ids->get('priced-product')], $result->getDeleted()['product'] ?? []);
        static::assertArrayNotHasKey('product', $result->getData());
    }

    public function testSingleOperationWithDeletesAndWrites(): void
    {
        $ids = new IdsCollection();

        $currency = [
            'name' => 'test',
            'factor' => 2,
            'symbol' => '€',
            'itemRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.01, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
            'totalRounding' => json_decode(json_encode(new CashRoundingConfig(2, 0.01, true), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR),
            'shortName' => 'TEST',
        ];

        static::getContainer()->get('currency.repository')->create(
            [
                array_merge($currency, ['id' => $ids->get('currency-1'), 'isoCode' => 'xx']),
                array_merge($currency, ['id' => $ids->get('currency-2'), 'isoCode' => 'xy']),
            ],
            Context::createDefaultContext()
        );

        $product = (new ProductBuilder($ids, 'test', 1, 'tax-1'))->price(100);

        $operations = [
            new SyncOperation('write', 'product_manufacturer', SyncOperation::ACTION_UPSERT, [
                ['id' => $ids->create('m1'), 'name' => 'first manufacturer'],
                ['id' => $ids->create('m2'), 'name' => 'second manufacturer'],
            ]),
            new SyncOperation('write-tax', 'tax', SyncOperation::ACTION_UPSERT, [
                ['id' => $ids->create('t1'), 'name' => 'first tax', 'taxRate' => 10],
                ['id' => $ids->create('t2'), 'name' => 'second tax', 'taxRate' => 10],
            ]),
            new SyncOperation('write', 'country', SyncOperation::ACTION_UPSERT, [
                ['id' => $ids->create('c1'), 'name' => 'first country'],
                ['id' => $ids->create('c2'), 'name' => 'second country'],
            ]),
            new SyncOperation('multi-pk', 'product', SyncOperation::ACTION_UPSERT, [
                $product->build(),
            ]),
            new SyncOperation('not-found', 'product', SyncOperation::ACTION_DELETE, [
                ['id' => $ids->get('p1')],
                ['id' => $ids->get('p2')],
                ['id' => $ids->get('p3')],
            ]),
            new SyncOperation('delete-currencies', 'currency', SyncOperation::ACTION_DELETE, [
                ['id' => $ids->get('currency-1')],
                ['id' => $ids->get('currency-2')],
            ]),
        ];

        $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());

        $createListener = $this->createMock(CallableClass::class);

        $createListener->expects($this->once())
            ->method('__invoke');

        $deleteListener = $this->createMock(CallableClass::class);

        $deleteListener->expects($this->exactly(3))
            ->method('__invoke');

        EventHookDispatcher::fromContainer(static::getContainer())->on(EntityWrittenContainerEvent::class, $createListener);
        EventHookDispatcher::fromContainer(static::getContainer())->on('tax.deleted', $deleteListener);
        EventHookDispatcher::fromContainer(static::getContainer())->on('country.deleted', $deleteListener);
        EventHookDispatcher::fromContainer(static::getContainer())->on('country_translation.deleted', $deleteListener);

        $operations = [
            new SyncOperation('manufacturers', 'product_manufacturer', SyncOperation::ACTION_UPSERT, [
                ['id' => $ids->create('m3'), 'name' => 'third manufacturer'],
                ['id' => $ids->create('m4'), 'name' => 'fourth manufacturer'],
            ]),
            new SyncOperation('taxes', 'tax', SyncOperation::ACTION_DELETE, [
                ['id' => $ids->get('t1')],
                ['id' => $ids->get('t2')],
            ]),
            new SyncOperation('countries', 'country', SyncOperation::ACTION_DELETE, [
                ['id' => $ids->get('c1')],
                ['id' => $ids->get('c2')],
            ]),
        ];

        $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());

        $exists = $this->connection->fetchAllAssociative(
            'SELECT id FROM product_manufacturer WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($ids->getList(['m1', 'm2', 'm3', 'm4']))],
            ['ids' => ArrayParameterType::BINARY]
        );
        static::assertCount(4, $exists);

        $exists = $this->connection->fetchAllAssociative(
            'SELECT id FROM tax WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($ids->getList(['t1', 't2']))],
            ['ids' => ArrayParameterType::BINARY]
        );
        static::assertCount(0, $exists);

        $exists = $this->connection->fetchAllAssociative(
            'SELECT id FROM country WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($ids->getList(['c1', 'c2']))],
            ['ids' => ArrayParameterType::BINARY]
        );
        static::assertCount(0, $exists);
    }

    public function testSingleOperationParameter(): void
    {
        $ids = new IdsCollection();

        $listener = $this->createMock(CallableClass::class);

        $listener->expects($this->once())
            ->method('__invoke');

        EventHookDispatcher::fromContainer(static::getContainer())->on(EntityWrittenContainerEvent::class, $listener);

        $operations = [
            new SyncOperation('write', 'product_manufacturer', SyncOperation::ACTION_UPSERT, [
                ['id' => $ids->create('m1'), 'name' => 'first manufacturer'],
                ['id' => $ids->create('m2'), 'name' => 'second manufacturer'],
            ]),
            new SyncOperation('write', 'tax', SyncOperation::ACTION_UPSERT, [
                ['id' => $ids->create('t1'), 'name' => 'first tax', 'taxRate' => 10],
                ['id' => $ids->create('t2'), 'name' => 'second tax', 'taxRate' => 10],
            ]),
            new SyncOperation('write', 'country', SyncOperation::ACTION_UPSERT, [
                ['id' => $ids->create('c1'), 'name' => 'first country'],
                ['id' => $ids->create('c2'), 'name' => 'second country'],
            ]),
        ];

        $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());
    }

    public function testError(): void
    {
        $id1 = Uuid::randomHex();
        $id2 = Uuid::randomHex();

        $operation = new SyncOperation(
            'manufacturers',
            'product_manufacturer',
            SyncOperation::ACTION_UPSERT,
            [
                ['id' => $id1, 'name' => 'first manufacturer'],
                ['id' => $id2],
                ['id' => Uuid::randomHex()],
                ['id' => Uuid::randomHex()],
                ['id' => Uuid::randomHex()],
            ]
        );

        WriteViolations::assertRejectedAt(
            [
                '/manufacturers/1/translations/' . Defaults::LANGUAGE_SYSTEM . '/name' => NotBlank::IS_BLANK_ERROR,
                '/manufacturers/2/translations/' . Defaults::LANGUAGE_SYSTEM . '/name' => NotBlank::IS_BLANK_ERROR,
                '/manufacturers/3/translations/' . Defaults::LANGUAGE_SYSTEM . '/name' => NotBlank::IS_BLANK_ERROR,
                '/manufacturers/4/translations/' . Defaults::LANGUAGE_SYSTEM . '/name' => NotBlank::IS_BLANK_ERROR,
            ],
            fn (): SyncResult => $this->service->sync([$operation], Context::createDefaultContext(), new SyncBehavior())
        );
    }

    public function testInvalidProductCategoryReferenceIsReportedWithAFieldSpecificWriteError(): void
    {
        $ids = new IdsCollection();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'product'))->price(100)->build(),
        ], Context::createDefaultContext());

        $operation = new SyncOperation('mapping', 'product_category', SyncOperation::ACTION_UPSERT, [[
            'productId' => $ids->get('product'),
            'categoryId' => Uuid::randomHex(),
        ]]);

        $exception = null;
        try {
            $this->service->sync([$operation], Context::createDefaultContext(), new SyncBehavior());
        } catch (InvalidForeignKeyReferenceException $exception) {
        }

        static::assertInstanceOf(InvalidForeignKeyReferenceException::class, $exception, 'The invalid reference should be reported as a write error.');
        $error = $exception->getErrors()->current();
        static::assertSame(InvalidForeignKeyReferenceException::ERROR_CODE, $error['code']);
        static::assertSame('/categoryId', $error['source']['pointer']);
        static::assertStringContainsString('product_category', (string) $error['detail']);
        static::assertStringContainsString('category', (string) $error['detail']);
        static::assertStringContainsString('Integrity constraint violation: 1452', (string) $error['detail']);
    }

    public function testDeleteWithWildCards(): void
    {
        $ids = new IdsCollection();

        $products = [
            (new ProductBuilder($ids, 'p1'))
                ->price(100)
                ->category('c1')
                ->category('c2')
                ->build(),
            (new ProductBuilder($ids, 'p2'))
                ->price(100)
                ->category('c1')
                ->category('c3')
                ->build(),
            (new ProductBuilder($ids, 'p3'))
                ->price(100)
                ->category('c4')
                ->build(),
        ];

        static::getContainer()->get('product.repository')->create($products, Context::createDefaultContext());

        $operations = [
            new SyncOperation('delete-mapping', 'product_category', SyncOperation::ACTION_DELETE, [], [
                ['type' => 'or', 'queries' => [
                    ['type' => 'equals',    'field' => 'categoryId', 'value' => $ids->get('c4')],
                    ['type' => 'equalsAny', 'field' => 'productId',  'value' => $ids->getList(['p1', 'p2'])],
                ]],
            ]),
            new SyncOperation('new-mapping', 'product_category', SyncOperation::ACTION_UPSERT, [
                ['productId' => $ids->get('p1'), 'categoryId' => $ids->get('c1')],
                ['productId' => $ids->get('p2'), 'categoryId' => $ids->get('c1')],
                ['productId' => $ids->get('p3'), 'categoryId' => $ids->get('c1')],
            ]),
        ];

        $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());

        $existing = $this->connection->fetchFirstColumn(
            'SELECT CONCAT(LOWER(HEX(product_id)), \'-\', LOWER(HEX(category_id))) FROM product_category WHERE product_id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($ids->getList(['p1', 'p2', 'p3']))],
            ['ids' => ArrayParameterType::BINARY]
        );

        static::assertCount(3, $existing);

        static::assertContains($ids->get('p1') . '-' . $ids->get('c1'), $existing);
        static::assertContains($ids->get('p2') . '-' . $ids->get('c1'), $existing);
        static::assertContains($ids->get('p3') . '-' . $ids->get('c1'), $existing);
    }

    public function testResolveForeignKeys(): void
    {
        $ids = new IdsCollection();

        $products = [
            (new ProductBuilder($ids, 'p1'))
                ->price(100)
                ->build(),
        ];

        static::getContainer()->get('product.repository')->create($products, Context::createDefaultContext());

        $categories = [
            ['id' => $ids->create('c1'), 'name' => 'c1'],
            ['id' => $ids->create('c2'), 'name' => 'c2'],
        ];

        static::getContainer()->get('category.repository')->create($categories, Context::createDefaultContext());

        $operations = [
            new SyncOperation(
                'map-categories',
                'product_category',
                SyncOperation::ACTION_UPSERT,
                [
                    [
                        'categoryId' => $ids->get('c1'),
                        'productId' => ['resolver' => 'product.number', 'value' => 'p1'],
                    ],
                    [
                        'categoryId' => $ids->get('c2'),
                        'productId' => ['resolver' => 'product.number', 'value' => 'p1'],
                    ],
                ]
            ),
        ];

        $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());

        $existing = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(category_id)) FROM product_category WHERE product_id = :id',
            ['id' => $ids->getBytes('p1')]
        );

        static::assertCount(2, $existing);
        static::assertContains($ids->get('c1'), $existing);
        static::assertContains($ids->get('c2'), $existing);
    }

    public function testResolvesProductNumberWithDifferentCase(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'SW-ABC1'))->price(100)->build(),
        ], $context);

        static::getContainer()->get('category.repository')->create([
            ['id' => $ids->create('category'), 'name' => 'category'],
        ], $context);

        $this->service->sync([
            new SyncOperation('map-categories', 'product_category', SyncOperation::ACTION_UPSERT, [
                [
                    'categoryId' => $ids->get('category'),
                    'productId' => ['resolver' => 'product.number', 'value' => 'sw-abc1'],
                ],
            ]),
        ], $context, new SyncBehavior());

        $productIds = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(product_id)) FROM product_category WHERE category_id = :id',
            ['id' => $ids->getBytes('category')]
        );

        static::assertSame([$ids->get('SW-ABC1')], $productIds);
    }

    public function testOrderOfActionsFromDeleteInsertUpdateSameId(): void
    {
        $ids = new IdsCollection();

        $products = [
            (new ProductBuilder($ids, 'p1'))
                ->price(100)
                ->build(),
        ];

        static::getContainer()->get('product.repository')->create($products, Context::createDefaultContext());

        $operations = [
            new SyncOperation('delete', 'product', SyncOperation::ACTION_DELETE, [
                ['id' => $ids->get('p1')],
            ]),
            new SyncOperation('create', 'product', SyncOperation::ACTION_UPSERT, [
                [
                    'id' => $ids->get('p1'),
                    'price' => [
                        ['currencyId' => Defaults::CURRENCY, 'gross' => 200, 'net' => 200, 'linked' => true],
                    ],
                    'tax' => ['id' => $ids->create('tax'), 'name' => 'test', 'taxRate' => 0],
                    'productNumber' => 'test',
                    'stock' => 10,
                    'name' => 'test',
                ],
            ]),
            new SyncOperation('update', 'product', SyncOperation::ACTION_UPSERT, [
                [
                    'id' => $ids->get('p1'),
                    'price' => [
                        ['currencyId' => Defaults::CURRENCY, 'gross' => 300, 'net' => 300, 'linked' => true],
                    ],
                ],
            ]),
        ];

        $this->service->sync($operations, Context::createDefaultContext(), new SyncBehavior());

        $productPrice = $this->connection->fetchOne(
            'SELECT price FROM product WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($ids->get('p1'))]
        );

        static::assertIsString($productPrice);
        $productPrice = json_decode($productPrice, true);
        $productPrice = array_shift($productPrice);
        static::assertSame(300.0, $productPrice['gross']);
    }
}
