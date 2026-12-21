<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Context;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\CartPersister;
use Shopware\Core\Checkout\Cart\Event\BeforeCartMergeEvent;
use Shopware\Core\Checkout\Cart\Event\CartMergedEvent;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\SalesChannel\Context\CartRestorer;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Event\SalesChannelContextRestoredEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CartRestorer::class)]
class CartRestorerTest extends TestCase
{
    private MockObject&SalesChannelContextFactory $salesChannelContextFactory;

    private SalesChannelContextPersister&MockObject $persister;

    private CartService&Stub $cartService;

    private CartPersister&Stub $cartPersister;

    private EventDispatcher $eventDispatcher;

    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->salesChannelContextFactory = $this->createMock(SalesChannelContextFactory::class);
        $this->persister = $this->createMock(SalesChannelContextPersister::class);
        $this->cartService = static::createStub(CartService::class);
        $this->cartPersister = static::createStub(CartPersister::class);
        $this->eventDispatcher = new EventDispatcher();
        $this->requestStack = new RequestStack();
    }

    public function testRestoreByTokenWithoutExistingToken(): void
    {
        $token = 'myToken';
        $salesChannelContext = Generator::generateSalesChannelContext();
        $this->persister->expects($this->once())->method('load')->with($token, $salesChannelContext->getSalesChannelId())->willReturn([]);
        $this->persister->expects($this->once())->method('save');

        $customerContext = Generator::generateSalesChannelContext(token: $token);
        $this->salesChannelContextFactory->expects($this->once())
            ->method('create')
            ->with($token, $salesChannelContext->getSalesChannelId(), [
                SalesChannelContextService::CUSTOMER_ID => 'myCustomer',
                SalesChannelContextService::LANGUAGE_ID => $salesChannelContext->getLanguageId(),
                SalesChannelContextService::CURRENCY_ID => $salesChannelContext->getCurrencyId(),
                SalesChannelContextService::DOMAIN_ID => $salesChannelContext->getDomainId(),
            ])
            ->willReturn($customerContext);

        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator->expects($this->once())
            ->method('calculateByToken')
            ->with($token, $customerContext);

        $eventIsThrown = false;
        $this->eventDispatcher->addListener(
            SalesChannelContextRestoredEvent::class,
            static function () use (&$eventIsThrown): void {
                $eventIsThrown = true;
            }
        );

        $cartRestorer = new CartRestorer(
            $this->salesChannelContextFactory,
            $this->persister,
            $this->cartService,
            $cartCalculator,
            $this->cartPersister,
            $this->eventDispatcher,
            $this->requestStack
        );

        $result = $cartRestorer->restoreByToken($token, 'myCustomer', $salesChannelContext);
        static::assertSame($customerContext, $result);
        static::assertSame($token, $result->getToken());
        static::assertFalse($eventIsThrown);
    }

    public function testRestoreByToken(): void
    {
        $token = 'myToken';
        $salesChannelContext = Generator::generateSalesChannelContext();
        $this->persister->expects($this->once())->method('load')->with($token, $salesChannelContext->getSalesChannelId())->willReturn([
            'token' => $token,
            'expired' => false,
        ]);
        $this->persister->expects($this->never())->method('save');

        $this->salesChannelContextFactory->expects($this->once())->method('create')->willReturn(
            Generator::generateSalesChannelContext(token: $token)
        );

        $cartCalculator = static::createStub(CartCalculator::class);

        $eventIsThrown = false;
        $this->eventDispatcher->addListener(
            SalesChannelContextRestoredEvent::class,
            static function () use (&$eventIsThrown): void {
                $eventIsThrown = true;
            }
        );

        $cartRestorer = new CartRestorer(
            $this->salesChannelContextFactory,
            $this->persister,
            $this->cartService,
            $cartCalculator,
            $this->cartPersister,
            $this->eventDispatcher,
            $this->requestStack
        );

        $result = $cartRestorer->restoreByToken($token, 'myCustomer', $salesChannelContext);
        static::assertSame($token, $result->getToken());
        static::assertTrue($eventIsThrown);
    }

    public function testRestoreWithoutExistingCustomerContextCreatesCustomerContext(): void
    {
        $customerId = 'myCustomer';
        $newToken = 'newToken';
        $currentContext = Generator::generateSalesChannelContext();
        $currentContext->addState('foo');

        // No persisted customer context exists, e.g. because all customer tokens
        // were revoked after a password change.
        $this->persister->expects($this->once())
            ->method('load')
            ->with($currentContext->getToken(), $currentContext->getSalesChannelId(), $customerId)
            ->willReturn([
                'token' => $currentContext->getToken(),
                'expired' => false,
            ]);
        $this->persister->expects($this->once())->method('replace')->willReturn($newToken);
        $this->persister->expects($this->once())->method('save');

        $customerContext = Generator::generateSalesChannelContext(token: $newToken);
        $this->salesChannelContextFactory->expects($this->once())
            ->method('create')
            ->with($newToken, $currentContext->getSalesChannelId(), [
                SalesChannelContextService::CUSTOMER_ID => $customerId,
                SalesChannelContextService::LANGUAGE_ID => $currentContext->getLanguageId(),
                SalesChannelContextService::CURRENCY_ID => $currentContext->getCurrencyId(),
                SalesChannelContextService::DOMAIN_ID => $currentContext->getDomainId(),
            ])
            ->willReturn($customerContext);

        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator->expects($this->once())
            ->method('calculateByToken')
            ->with($newToken, $customerContext);

        $cartRestorer = new CartRestorer(
            $this->salesChannelContextFactory,
            $this->persister,
            $this->cartService,
            $cartCalculator,
            $this->cartPersister,
            $this->eventDispatcher,
            $this->requestStack
        );

        $result = $cartRestorer->restore($customerId, $currentContext);

        static::assertSame($customerContext, $result);
        static::assertTrue($result->hasState('foo'));
    }

    public function testRestoreWithStoredCustomerContextCalculatesItsCartWithTheStatesOfTheCurrentContext(): void
    {
        $currentContext = Generator::generateSalesChannelContext();
        $currentContext->addState('foo');

        $this->persister->expects($this->once())->method('load')->willReturn([
            'token' => 'customerToken',
            'expired' => false,
        ]);

        $customerContext = Generator::generateSalesChannelContext(token: 'customerToken');
        $this->salesChannelContextFactory->expects($this->once())->method('create')->willReturn($customerContext);

        $statesOfTheCalculation = null;
        $this->cartService->method('getCart')->willReturnCallback(static fn (string $token): Cart => new Cart($token));
        $this->cartService->method('recalculate')->willReturnCallback(
            static function (Cart $cart, SalesChannelContext $context) use (&$statesOfTheCalculation): Cart {
                $statesOfTheCalculation = $context->getStates();

                return $cart;
            }
        );

        $cartCalculator = static::createStub(CartCalculator::class);
        $cartCalculator->method('calculateByToken')->willReturnCallback(static fn (string $token): Cart => new Cart($token));

        $cartRestorer = new CartRestorer(
            $this->salesChannelContextFactory,
            $this->persister,
            $this->cartService,
            $cartCalculator,
            $this->cartPersister,
            $this->eventDispatcher,
            $this->requestStack
        );

        $result = $cartRestorer->restore('myCustomer', $currentContext);

        static::assertSame($customerContext, $result);
        static::assertSame(['foo'], $statesOfTheCalculation);
    }

    public function testRestoreWithSameCustomerInContextKeepsContext(): void
    {
        $currentContext = Generator::generateSalesChannelContext();
        $customer = $currentContext->getCustomer();
        static::assertNotNull($customer);

        $this->persister->expects($this->once())
            ->method('load')
            ->willReturn([
                'token' => $currentContext->getToken(),
                'expired' => false,
            ]);
        $this->persister->expects($this->once())->method('replace')->willReturn('newToken');
        $this->persister->expects($this->once())->method('save');

        $this->salesChannelContextFactory->expects($this->never())->method('create');
        $cartCalculator = $this->createMock(CartCalculator::class);
        $cartCalculator->expects($this->never())->method('calculateByToken');

        $cartRestorer = new CartRestorer(
            $this->salesChannelContextFactory,
            $this->persister,
            $this->cartService,
            $cartCalculator,
            $this->cartPersister,
            $this->eventDispatcher,
            $this->requestStack
        );

        $result = $cartRestorer->restore($customer->getId(), $currentContext);

        static::assertSame($currentContext, $result);
        static::assertSame('newToken', $result->getToken());
    }

    public function testRestoreByTokenWithExpiredToken(): void
    {
        $token = 'myToken';
        $salesChannelContext = Generator::generateSalesChannelContext();
        $this->persister->expects($this->once())->method('load')->with($token, $salesChannelContext->getSalesChannelId())->willReturn([
            'token' => $token,
            'expired' => true,
        ]);
        $this->persister->expects($this->once())->method('save');

        // The first call creates the context from the expired payload, the second one creates
        // the customer context, as the expired payload does not contain the customer anymore.
        $this->salesChannelContextFactory->expects($this->exactly(2))->method('create')->willReturnOnConsecutiveCalls(
            Generator::generateSalesChannelContext(token: $token),
            Generator::generateSalesChannelContext(token: $token)
        );

        $cartCalculator = static::createStub(CartCalculator::class);

        $eventIsThrown = false;
        $this->eventDispatcher->addListener(
            SalesChannelContextRestoredEvent::class,
            static function () use (&$eventIsThrown): void {
                $eventIsThrown = true;
            }
        );

        $cartRestorer = new CartRestorer(
            $this->salesChannelContextFactory,
            $this->persister,
            $this->cartService,
            $cartCalculator,
            $this->cartPersister,
            $this->eventDispatcher,
            $this->requestStack
        );

        $result = $cartRestorer->restoreByToken($token, 'myCustomer', $salesChannelContext);
        static::assertSame($token, $result->getToken());
        static::assertTrue($eventIsThrown);
    }

    /**
     * @param array<string, Struct> $guestExtensions
     * @param array<string, Struct> $customerExtensions
     * @param array<string, Struct> $expectedExtensions
     */
    #[DataProvider('extensionMergeProvider')]
    public function testMergeCarriesGuestCartExtensionsTheCustomerCartLacks(
        array $guestExtensions,
        array $customerExtensions,
        array $expectedExtensions,
    ): void {
        $guestCart = $this->createGuestCart();
        $guestCart->setExtensions($guestExtensions);

        $customerCart = new Cart('customerToken');
        $customerCart->setExtensions($customerExtensions);

        $mergedEvent = $this->restoreAndCaptureMergedEvent($guestCart, $customerCart);

        static::assertSame($expectedExtensions, $mergedEvent->getCart()->getExtensions());
        static::assertEquals($customerExtensions, $mergedEvent->getPreviousCart()->getExtensions());
    }

    public static function extensionMergeProvider(): \Generator
    {
        $guestChoice = new ArrayStruct(['shippingMethodId' => 'guest']);
        $customerChoice = new ArrayStruct(['shippingMethodId' => 'customer']);

        yield 'guest extension is added to the customer cart' => [
            ['delivery-choice' => $guestChoice],
            [],
            ['delivery-choice' => $guestChoice],
        ];

        yield 'customer extension is kept when the guest cart has none' => [
            [],
            ['delivery-choice' => $customerChoice],
            ['delivery-choice' => $customerChoice],
        ];

        yield 'customer value wins when both carts have the extension' => [
            ['delivery-choice' => $guestChoice],
            ['delivery-choice' => $customerChoice],
            ['delivery-choice' => $customerChoice],
        ];
    }

    public function testMergeSkipsGuestExtensionRemovedBeforeTheMerge(): void
    {
        $guestCart = $this->createGuestCart();
        $guestCart->addExtension('managed-carts', new ArrayStruct());

        $this->eventDispatcher->addListener(
            BeforeCartMergeEvent::class,
            static fn (BeforeCartMergeEvent $event) => $event->getGuestCart()->removeExtension('managed-carts'),
        );

        $mergedEvent = $this->restoreAndCaptureMergedEvent($guestCart, new Cart('customerToken'));

        static::assertFalse($mergedEvent->getCart()->hasExtension('managed-carts'));
    }

    private function createGuestCart(): Cart
    {
        $guestCart = new Cart('guestToken');
        $guestCart->add(new LineItem('guest-item', LineItem::PRODUCT_LINE_ITEM_TYPE));

        return $guestCart;
    }

    private function restoreAndCaptureMergedEvent(Cart $guestCart, Cart $customerCart): CartMergedEvent
    {
        $currentContext = Generator::generateSalesChannelContext(token: $guestCart->getToken());
        $this->persister->expects($this->once())->method('load')->willReturn([
            'token' => $customerCart->getToken(),
            'expired' => false,
        ]);
        $this->salesChannelContextFactory->expects($this->once())->method('create')->willReturn(
            Generator::generateSalesChannelContext(token: $customerCart->getToken())
        );

        $this->cartService->method('getCart')->willReturnCallback(
            static fn (string $token): Cart => $token === $guestCart->getToken() ? $guestCart : $customerCart
        );
        $this->cartService->method('add')->willReturnArgument(0);

        $mergedEvent = null;
        $this->eventDispatcher->addListener(
            CartMergedEvent::class,
            static function (CartMergedEvent $event) use (&$mergedEvent): void {
                $mergedEvent = $event;
            }
        );

        $cartRestorer = new CartRestorer(
            $this->salesChannelContextFactory,
            $this->persister,
            $this->cartService,
            static::createStub(CartCalculator::class),
            $this->cartPersister,
            $this->eventDispatcher,
            $this->requestStack
        );

        $cartRestorer->restore('myCustomer', $currentContext);

        static::assertInstanceOf(CartMergedEvent::class, $mergedEvent);

        return $mergedEvent;
    }
}
