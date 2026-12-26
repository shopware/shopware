<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Cart\Order;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartSerializationCleaner;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\Order\OrderPersister;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Product\Stock\StockStorage;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Integration\Builder\Order\OrderBuilder;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('checkout')]
class OrderPersisterTransactionTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    private Connection $other;

    private string $productId;

    private string $productNumber;

    private string $orderId;

    private string $taxId;

    private string $variantId;

    private string $normalId;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        static::assertSame(0, $this->connection->getTransactionNestingLevel());
        $this->other = DriverManager::getConnection($this->connection->getParams());
        $this->other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $ids = new IdsCollection();
        $this->productNumber = Uuid::randomHex();
        $product = (new ProductBuilder($ids, $this->productNumber, stock: 1))->price(10)->closeout()->build();
        $this->productId = $ids->get($this->productNumber);
        $this->variantId = Uuid::randomHex();
        $this->normalId = Uuid::randomHex();
        $this->taxId = $ids->get('t1');
        $this->orderId = Uuid::randomHex();
        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());
    }

    protected function tearDown(): void
    {
        $this->other->close();
        $this->connection->delete('`order`', ['id' => Uuid::fromHexToBytes($this->orderId)]);
        $this->connection->delete('product', ['id' => Uuid::fromHexToBytes($this->variantId)]);
        $this->connection->delete('product', ['id' => Uuid::fromHexToBytes($this->normalId)]);
        $this->connection->delete('product', ['id' => Uuid::fromHexToBytes($this->productId)]);
        $this->connection->delete('tax', ['id' => Uuid::fromHexToBytes($this->taxId)]);
    }

    public function testLocksNormalProductsAndVariantsButLeavesUnorderedParentsAvailable(): void
    {
        $container = static::getContainer();
        $context = Generator::generateSalesChannelContext();
        $container->get('product.repository')->create([
            ['id' => $this->variantId, 'parentId' => $this->productId, 'productNumber' => Uuid::randomHex(), 'stock' => 0],
            [
                'id' => $this->normalId,
                'name' => 'Regular product',
                'productNumber' => Uuid::randomHex(),
                'stock' => 0,
                'isCloseout' => false,
                'taxId' => $this->taxId,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false]],
            ],
        ], Context::createDefaultContext());

        $storage = $container->get(StockStorage::class);
        $otherStorage = new StockStorage($this->other, EventHookDispatcher::fromContainer($container));
        $this->connection->transactional(function () use ($storage, $otherStorage, $context): void {
            $insufficient = $storage->lockForOrder([$this->variantId => 1, $this->normalId => 1], $context);
            static::assertSame([$this->variantId], $insufficient);

            $parent = $this->other->transactional(fn () => $otherStorage->lockForOrder([$this->productId => 1], $context));
            static::assertSame([], $parent);
            foreach ([$this->normalId, $this->variantId] as $id) {
                try {
                    $this->other->transactional(static fn () => $otherStorage->lockForOrder([$id => 1], $context));
                    static::fail('The ordered product must remain locked until commit.');
                } catch (LockWaitTimeoutException $e) {
                    static::assertSame(1205, $e->getCode());
                }
            }
        });
    }

    public function testOrderLocksStockBeforeInsertAndNotifiesListenersAfterCommit(): void
    {
        $container = static::getContainer();
        $hooks = EventHookDispatcher::fromContainer($container);
        $context = Generator::generateSalesChannelContext();
        $otherStorage = new StockStorage($this->other, $hooks);
        $blocked = false;
        $visibleOrders = [];
        $hooks->on(EntityWriteEvent::class, function (EntityWriteEvent $event) use ($context, $otherStorage, &$blocked): void {
            if ($event->getCommandsForEntity('order') === []) {
                return;
            }

            // Probe before the line item insert can acquire its own foreign key lock.
            try {
                $this->other->transactional(fn () => $otherStorage->lockForOrder([$this->productId => 1], $context));
            } catch (LockWaitTimeoutException) {
                $blocked = true;
            }
        });

        $hooks->on(EntityWrittenContainerEvent::class, function (EntityWrittenContainerEvent $event) use (&$visibleOrders): void {
            if ($event->getEventByEntityName('order') === null) {
                return;
            }

            $visibleOrders[] = $this->other->fetchOne(
                'SELECT LOWER(HEX(id)) FROM `order` WHERE id = ?',
                [Uuid::fromHexToBytes($this->orderId)]
            );
        });

        $cart = new Cart($context->getToken());
        $cart->add(new LineItem($this->productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $this->productId));
        $order = (new OrderBuilder(new IdsCollection(), Uuid::randomHex()))
            ->add('id', $this->orderId)
            ->addLineItem([
                'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
                'identifier' => $this->productId,
                'referencedId' => $this->productId,
                'productId' => $this->productId,
                'payload' => ['productNumber' => $this->productNumber],
                'label' => 'Last unit',
                'quantity' => 1,
                'position' => 1,
                'good' => true,
                'stackable' => true,
                'removable' => true,
                'price' => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()),
            ])->build();
        $converter = static::createStub(OrderConverter::class);
        $converter->method('convertToOrder')->willReturn($order);
        $persister = new OrderPersister(
            $container->get('order.repository'),
            $converter,
            $container->get(CartSerializationCleaner::class),
            $this->connection,
            $container->get(StockStorage::class),
        );

        $persister->persist($cart, $context);

        static::assertTrue($blocked, 'A competing checkout must wait for the product lock.');
        static::assertSame([$this->orderId], $visibleOrders, 'Listeners must see the committed order exactly once.');
        $insufficient = $this->other->transactional(fn () => $otherStorage->lockForOrder([$this->productId => 1], $context));
        static::assertSame([$this->productId], $insufficient);
    }
}
