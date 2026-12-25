<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart\Order;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\CartSerializationCleaner;
use Shopware\Core\Checkout\Cart\Error\GenericCartError;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Order\OrderConversionContext;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\Order\OrderPersister;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Checkout\Order\Exception\EmptyCartException;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\Stock\AbstractStockStorage;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(OrderPersister::class)]
class OrderPersisterTest extends TestCase
{
    public function testPersist(): void
    {
        $context = Generator::generateSalesChannelContext();

        $cart = new Cart('hatoken');
        $cart->add(new LineItem('hatoken', 'product'));

        $order = new OrderEntity();
        $order->assign([
            'id' => 'test-id',
        ]);

        $orderConverter = $this->createMock(OrderConverter::class);
        $orderConverter
            ->expects($this->once())
            ->method('convertToOrder')
            ->with($cart, $context, static::equalTo(new OrderConversionContext()))
            ->willReturn(['id' => $order->getId()]);

        $repo = $this->createMock(EntityRepository::class);
        $repo
            ->expects($this->once())
            ->method('createWithDeferredEvents')
            ->with([['id' => $order->getId()]], $context->getContext())
            ->willReturn(static function (): void {});

        $persister = new OrderPersister($repo, $orderConverter, static::createStub(CartSerializationCleaner::class), $this->createTransactionalConnection(), static::createStub(AbstractStockStorage::class));
        $id = $persister->persist($cart, $context);

        static::assertSame('test-id', $id);
    }

    public function testSkippingStockValidationStillLocksProducts(): void
    {
        $context = Generator::generateSalesChannelContext();
        $context->setPermissions([CheckoutPermissions::SKIP_PRODUCT_STOCK_VALIDATION => true]);
        $productId = 'a07b5464f9434b8cb75a6119d421f22b';
        $cart = new Cart('token');
        $cart->add(new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId));

        $storage = $this->createMock(AbstractStockStorage::class);
        $storage->expects($this->once())->method('lockForOrder')
            ->with([$productId => 1], $context)
            ->willReturn([$productId]);

        $converter = static::createStub(OrderConverter::class);
        $converter->method('convertToOrder')->willReturn(['id' => 'order-id']);
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())->method('createWithDeferredEvents')->willReturn(static function (): void {});

        $persister = new OrderPersister($repo, $converter, static::createStub(CartSerializationCleaner::class), $this->createTransactionalConnection(), $storage);
        static::assertSame('order-id', $persister->persist($cart, $context));
    }

    public function testWithBlockingCart(): void
    {
        $context = Generator::generateSalesChannelContext();

        $cart = new Cart('hatoken');
        $cart->add(new LineItem('hatoken', 'product'));
        $cart->addErrors(
            new GenericCartError(
                'test',
                'test',
                [],
                1,
                true,
                true,
                true
            )
        );

        $persister = new OrderPersister(
            static::createStub(EntityRepository::class),
            static::createStub(OrderConverter::class),
            static::createStub(CartSerializationCleaner::class),
            $this->createTransactionalConnection(),
            static::createStub(AbstractStockStorage::class),
        );

        $this->expectException(CartException::class);

        $persister->persist($cart, $context);
    }

    public function testPersistWithoutCustomer(): void
    {
        $context = Generator::generateSalesChannelContext();
        $context->assign(['customer' => null]);

        $cart = new Cart('hatoken');
        $cart->add(new LineItem('hatoken', 'product'));

        $persister = new OrderPersister(
            static::createStub(EntityRepository::class),
            static::createStub(OrderConverter::class),
            static::createStub(CartSerializationCleaner::class),
            $this->createTransactionalConnection(),
            static::createStub(AbstractStockStorage::class),
        );

        $this->expectExceptionObject(CartException::customerNotLoggedIn());

        $persister->persist($cart, $context);
    }

    public function testPersistWithEmptyCart(): void
    {
        $context = Generator::generateSalesChannelContext();

        $cart = new Cart('hatoken');

        $persister = new OrderPersister(
            static::createStub(EntityRepository::class),
            static::createStub(OrderConverter::class),
            static::createStub(CartSerializationCleaner::class),
            $this->createTransactionalConnection(),
            static::createStub(AbstractStockStorage::class),
        );

        $this->expectExceptionObject(new EmptyCartException());

        $persister->persist($cart, $context);
    }

    public function testPersistWithCartCleaner(): void
    {
        $context = Generator::generateSalesChannelContext();

        $lineItem = new LineItem('hatoken', 'product');
        $lineItem->setPayloadValue('customFields', ['test' => 'test']);

        $cart = new Cart('hatoken');
        $cart->add($lineItem);

        static::assertNotNull($cart->getLineItems()->first());

        static::assertSame($cart->getLineItems()->first()->getPayloadValue('customFields'), ['test' => 'test']);

        $order = new OrderEntity();
        $order->assign([
            'id' => 'test-id',
        ]);

        $cartSerializationCleaner = new CartSerializationCleaner(
            static::createStub(Connection::class),
            static::createStub(EventDispatcherInterface::class)
        );

        $orderConverter = $this->createMock(OrderConverter::class);
        $orderConverter
            ->expects($this->once())
            ->method('convertToOrder')
            ->willReturn(['id' => $order->getId()]);

        $repo = static::createStub(EntityRepository::class);
        $repo->method('createWithDeferredEvents')->willReturn(static function (): void {});
        $persister = new OrderPersister(
            $repo,
            $orderConverter,
            $cartSerializationCleaner,
            $this->createTransactionalConnection(),
            static::createStub(AbstractStockStorage::class),
        );

        $persister->persist($cart, $context);

        static::assertNotNull($cart->getLineItems()->first());

        static::assertSame($cart->getLineItems()->first()->getPayloadValue('customFields'), []);
    }

    private function createTransactionalConnection(): Connection
    {
        $connection = static::createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure) => $closure($connection));

        return $connection;
    }
}
