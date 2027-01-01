<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Payment\Cart;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerRegistry;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentRecurringProcessor;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStructFactory;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\Loader\InitialStateIdLoader;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PaymentRecurringProcessor::class)]
class PaymentRecurringProcessorTest extends TestCase
{
    public function testOrderTransactionNotFoundException(): void
    {
        $order = new OrderEntity();
        $order->setId('foo');

        $processor = new PaymentRecurringProcessor(
            $this->getOrderTransactionRepository(false),
            static::createStub(InitialStateIdLoader::class),
            static::createStub(OrderTransactionStateHandler::class),
            static::createStub(PaymentHandlerRegistry::class),
            new PaymentTransactionStructFactory(),
            new NullLogger(),
        );

        $this->expectExceptionObject(PaymentException::invalidOrder('foo'));

        $processor->processRecurring('foo', Context::createDefaultContext());
    }

    public function testPaymentHandlerNotFoundException(): void
    {
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId('foo');
        $paymentMethod->setHandlerIdentifier('foo_recurring_handler');

        $transaction = new OrderTransactionEntity();
        $transaction->setId('foo');
        $transaction->setStateId('initial_state_id');
        $transaction->setPaymentMethodId('foo');
        $transaction->setPaymentMethod($paymentMethod);

        $transactions = new OrderTransactionCollection([$transaction]);

        $order = new OrderEntity();
        $order->setId('foo');
        $order->setTransactions($transactions);

        $stateLoader = $this->createMock(InitialStateIdLoader::class);
        $stateLoader
            ->expects($this->once())
            ->method('get')
            ->with(OrderTransactionStates::STATE_MACHINE)
            ->willReturn('initial_state_id');

        $registry = $this->createMock(PaymentHandlerRegistry::class);
        $registry
            ->expects($this->once())
            ->method('getPaymentMethodHandler')
            ->with('bar')
            ->willReturn(null);

        $processor = new PaymentRecurringProcessor(
            $this->getOrderTransactionRepository(true),
            $stateLoader,
            static::createStub(OrderTransactionStateHandler::class),
            $registry,
            new PaymentTransactionStructFactory(),
            new NullLogger(),
        );

        $this->expectExceptionObject(PaymentException::unknownPaymentMethodById('bar'));

        $processor->processRecurring('foo', Context::createDefaultContext());
    }

    public function testPaymentHandlerNotSupportedException(): void
    {
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId('foo');
        $paymentMethod->setHandlerIdentifier('foo_recurring_handler');

        $transaction = new OrderTransactionEntity();
        $transaction->setId('foo');
        $transaction->setStateId('initial_state_id');
        $transaction->setPaymentMethodId('foo');
        $transaction->setPaymentMethod($paymentMethod);

        $transactions = new OrderTransactionCollection([$transaction]);

        $order = new OrderEntity();
        $order->setId('foo');
        $order->setTransactions($transactions);

        $stateLoader = $this->createMock(InitialStateIdLoader::class);
        $stateLoader
            ->expects($this->once())
            ->method('get')
            ->with(OrderTransactionStates::STATE_MACHINE)
            ->willReturn('initial_state_id');

        $handler = $this->createMock(AbstractPaymentHandler::class);
        $handler
            ->expects($this->once())
            ->method('supports')
            ->with(PaymentHandlerType::RECURRING, 'bar', Context::createDefaultContext())
            ->willReturn(false);

        $registry = $this->createMock(PaymentHandlerRegistry::class);
        $registry
            ->expects($this->once())
            ->method('getPaymentMethodHandler')
            ->with('bar')
            ->willReturn($handler);

        $processor = new PaymentRecurringProcessor(
            $this->getOrderTransactionRepository(true),
            $stateLoader,
            static::createStub(OrderTransactionStateHandler::class),
            $registry,
            new PaymentTransactionStructFactory(),
            new NullLogger(),
        );

        $this->expectExceptionObject(PaymentException::paymentTypeUnsupported('bar', PaymentHandlerType::RECURRING));

        $processor->processRecurring('foo', Context::createDefaultContext());
    }

    public function testThrowingPaymentHandlerWillSetTransactionStateToFailed(): void
    {
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId('foo');
        $paymentMethod->setHandlerIdentifier('foo_recurring_handler');

        $transaction = new OrderTransactionEntity();
        $transaction->setId('foo');
        $transaction->setStateId('initial_state_id');
        $transaction->setPaymentMethodId('foo');
        $transaction->setPaymentMethod($paymentMethod);

        $transactions = new OrderTransactionCollection([$transaction]);

        $order = new OrderEntity();
        $order->setId('foo');
        $order->setTransactions($transactions);

        $stateLoader = $this->createMock(InitialStateIdLoader::class);
        $stateLoader
            ->expects($this->once())
            ->method('get')
            ->with(OrderTransactionStates::STATE_MACHINE)
            ->willReturn('initial_state_id');

        $struct = new PaymentTransactionStruct($transaction->getId());

        $handler = $this->createMock(AbstractPaymentHandler::class);
        $handler
            ->expects($this->once())
            ->method('supports')
            ->with(PaymentHandlerType::RECURRING, 'bar', Context::createDefaultContext())
            ->willReturn(true);
        $handler
            ->expects($this->once())
            ->method('recurring')
            ->with($struct, Context::createDefaultContext())
            ->willThrowException(PaymentException::recurringInterrupted($transaction->getId(), 'error_foo'));

        $registry = $this->createMock(PaymentHandlerRegistry::class);
        $registry
            ->expects($this->once())
            ->method('getPaymentMethodHandler')
            ->with('bar')
            ->willReturn($handler);

        $stateHandler = $this->createMock(OrderTransactionStateHandler::class);
        $stateHandler
            ->expects($this->once())
            ->method('fail')
            ->with($transaction->getId(), Context::createDefaultContext());

        $processor = new PaymentRecurringProcessor(
            $this->getOrderTransactionRepository(true),
            $stateLoader,
            $stateHandler,
            $registry,
            new PaymentTransactionStructFactory(),
            new NullLogger(),
        );

        $this->expectExceptionObject(PaymentException::recurringInterrupted($transaction->getId(), 'error_foo'));

        $processor->processRecurring('foo', Context::createDefaultContext());
    }

    #[DataProvider('orderModeProvider')]
    public function testTheHandlerRunsInTheModeOfTheOrder(bool $isTestOrder): void
    {
        $order = new OrderEntity();
        $order->setId('foo');
        $order->setIsTest($isTestOrder);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('foo');
        $transaction->setPaymentMethodId('bar');
        $transaction->setOrder($order);

        $repository = new StaticEntityRepository([new OrderTransactionCollection([$transaction])]);

        $handler = $this->createMock(AbstractPaymentHandler::class);
        $handler->method('supports')->willReturn(true);
        $handler
            ->expects($this->once())
            ->method('recurring')
            ->with(static::anything(), static::callback(static fn (Context $context): bool => $context->hasState(CheckoutTestMode::STATE) === $isTestOrder));

        $registry = static::createStub(PaymentHandlerRegistry::class);
        $registry->method('getPaymentMethodHandler')->willReturn($handler);

        $processor = new PaymentRecurringProcessor(
            $repository,
            static::createStub(InitialStateIdLoader::class),
            static::createStub(OrderTransactionStateHandler::class),
            $registry,
            new PaymentTransactionStructFactory(),
            new NullLogger(),
        );

        $context = Context::createDefaultContext();
        if (!$isTestOrder) {
            $context->addState(CheckoutTestMode::STATE);
        }

        $processor->processRecurring('foo', $context);

        static::assertTrue($repository->searchedCriteria[0]->hasAssociation('order'), 'the order decides about test mode, so it has to be loaded');
        static::assertNotSame($isTestOrder, $context->hasState(CheckoutTestMode::STATE), 'the caller keeps its own mode');
    }

    /**
     * @return \Generator<string, array{isTestOrder: bool}>
     */
    public static function orderModeProvider(): \Generator
    {
        yield 'a test order, started in live mode' => ['isTestOrder' => true];
        yield 'a live order, started in test mode' => ['isTestOrder' => false];
    }

    /**
     * @return StaticEntityRepository<OrderTransactionCollection>
     */
    private function getOrderTransactionRepository(bool $returnEntity): StaticEntityRepository
    {
        $entity = new OrderTransactionEntity();
        $entity->setId('foo');
        $entity->setPaymentMethodId('bar');

        return new StaticEntityRepository([
            new OrderTransactionCollection($returnEntity ? [$entity] : []),
        ]);
    }
}
