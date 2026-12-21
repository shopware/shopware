<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Order\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Rule\PaymentMethodRule;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Checkout\Customer\SalesChannel\AccountService;
use Shopware\Core\Checkout\Customer\Service\GuestAuthenticator;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Event\OrderCriteriaEvent;
use Shopware\Core\Checkout\Order\Exception\GuestNotAuthenticatedException;
use Shopware\Core\Checkout\Order\Exception\WrongGuestCredentialsException;
use Shopware\Core\Checkout\Order\Extension\OrderRouteExtension;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Order\SalesChannel\OrderPromotionPaymentChecker;
use Shopware\Core\Checkout\Order\SalesChannel\OrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\OrderRouteResponse;
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Checkout\Promotion\PromotionDefinition;
use Shopware\Core\Checkout\Promotion\PromotionEntity;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SuffixFilter;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\Framework\Rule\Container\OrRule;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(OrderRoute::class)]
class OrderRouteTest extends TestCase
{
    public function testNotLoggedIn(): void
    {
        $this->expectException(OrderException::class);

        $route = new OrderRoute(
            static::createStub(EntityRepository::class),
            new OrderPromotionPaymentChecker(static::createStub(EntityRepository::class)),
            static::createStub(RateLimiter::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(AccountService::class),
            new GuestAuthenticator(),
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher())
        );

        $route->load(new Request(), static::createStub(SalesChannelContext::class), new Criteria());
    }

    public function testLoadCustomerOrder(): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());

        $context = static::createStub(SalesChannelContext::class);
        $context
            ->method('getCustomer')
            ->willReturn($customer);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function (object $event): object {
                static::assertInstanceOf(OrderCriteriaEvent::class, $event);

                return $event;
            });

        $searchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $orderRepository = $this->createMock(EntityRepository::class);
        $orderRepository
            ->expects($this->once())
            ->method('search')
            ->willReturn($searchResult);

        $route = new OrderRoute(
            $orderRepository,
            new OrderPromotionPaymentChecker(static::createStub(EntityRepository::class)),
            static::createStub(RateLimiter::class),
            $eventDispatcher,
            static::createStub(AccountService::class),
            new GuestAuthenticator(),
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher())
        );

        $responseOrder = $route->load(new Request(), $context, new Criteria())->getOrders()->getEntities()->first();

        static::assertNotNull($responseOrder);
        static::assertSame($order->getId(), $responseOrder->getId());
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    #[DataProvider('checkPromotionProvider')]
    public function testCheckPromotion(array $query, array $body, bool $expectPaymentChangeable): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());

        $context = static::createStub(SalesChannelContext::class);
        $context
            ->method('getCustomer')
            ->willReturn($customer);

        $orderRepository = static::createStub(EntityRepository::class);
        $orderRepository
            ->method('search')
            ->willReturn(new EntitySearchResult(
                OrderDefinition::ENTITY_NAME,
                1,
                new OrderCollection([$order]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            ));

        $route = new OrderRoute(
            $orderRepository,
            new OrderPromotionPaymentChecker(static::createStub(EntityRepository::class)),
            static::createStub(RateLimiter::class),
            new EventDispatcher(),
            static::createStub(AccountService::class),
            new GuestAuthenticator(),
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher())
        );

        $response = $route->load(new Request($query, $body), $context, new Criteria());

        $expected = $expectPaymentChangeable ? [$order->getId() => true] : [];
        static::assertSame($expected, $response->getPaymentsChangeable());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}>
     */
    public static function checkPromotionProvider(): iterable
    {
        yield 'not requested' => [[], [], false];
        yield 'query parameter' => [['checkPromotion' => 'true'], [], true];
        yield 'request body' => [[], ['checkPromotion' => true], true];
        yield 'request body false' => [[], ['checkPromotion' => false], false];
        yield 'query parameter wins over request body' => [['checkPromotion' => 'false'], ['checkPromotion' => true], false];
    }

    /**
     * @param ?class-string<\Throwable> $exception
     */
    #[DataProvider('customerDataProvider')]
    public function testValidateGuestCustomer(?bool $isGuest, ?string $mail, ?string $postalCode, ?string $exception, bool $login = false): void
    {
        $this->assertGuestOrderAccess($isGuest, $mail, $postalCode, $exception, $login, false);
    }

    /**
     * @deprecated tag:v6.8.0 - remove together with OrderRoute::checkGuestAuth()
     *
     * @param ?class-string<\Throwable> $exception
     */
    #[DataProvider('legacyCustomerDataProvider')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testValidateGuestCustomerWithoutGuestAuthenticator(?bool $isGuest, mixed $mail, mixed $postalCode, ?string $exception, bool $login = false, bool $credentialsInQuery = false, string $storedEmail = 'test@example.com'): void
    {
        $this->assertGuestOrderAccess($isGuest, $mail, $postalCode, $exception, $login, $credentialsInQuery, $storedEmail);
    }

    /**
     * @return iterable<string, array{?bool, ?string, ?string, ?class-string<\Throwable>, 4?: bool}>
     */
    public static function customerDataProvider(): iterable
    {
        yield 'no customer' => [null, 'test@example.com', 'AA-345', CustomerException::class];
        yield 'no guest customer' => [false, 'test@example.com', 'AA-345', CustomerException::class];
        yield 'no request e-mail' => [true, null, 'AA-345', GuestNotAuthenticatedException::class];
        yield 'no request postal code' => [true, 'test@example.com', null, GuestNotAuthenticatedException::class];
        yield 'wrong e-mail' => [true, 'false@example.com', 'AA-345', WrongGuestCredentialsException::class];
        yield 'wrong postal code' => [true, 'test@example.com', '12345', WrongGuestCredentialsException::class];
        yield 'valid guest' => [true, 'test@example.com', 'AA-345', null];
        yield 'valid guest uppercase email' => [true, 'Test@Example.Com', 'AA-345', null];
        yield 'valid guest lowercase postal code' => [true, 'Test@Example.Com', 'aa-345', null];
        yield 'valid guest with login' => [true, 'Test@Example.Com', 'aa-345', null, true];
    }

    /**
     * @deprecated tag:v6.8.0 - remove together with OrderRoute::checkGuestAuth()
     *
     * @return iterable<string, array{?bool, mixed, mixed, ?class-string<\Throwable>, 4?: bool, 5?: bool, 6?: string}>
     */
    public static function legacyCustomerDataProvider(): iterable
    {
        yield 'no customer' => [null, 'test@example.com', 'AA-345', CartException::class];
        yield 'no guest customer' => [false, 'test@example.com', 'AA-345', CartException::class];
        yield 'no request e-mail' => [true, null, 'AA-345', GuestNotAuthenticatedException::class];
        yield 'no request postal code' => [true, 'test@example.com', null, GuestNotAuthenticatedException::class];
        yield 'wrong e-mail' => [true, 'false@example.com', 'AA-345', WrongGuestCredentialsException::class];
        yield 'wrong postal code' => [true, 'test@example.com', '12345', WrongGuestCredentialsException::class];
        yield 'valid guest' => [true, 'test@example.com', 'AA-345', null];
        yield 'valid guest uppercase email' => [true, 'Test@Example.Com', 'AA-345', null];
        yield 'valid guest lowercase postal code' => [true, 'Test@Example.Com', 'aa-345', null];
        yield 'valid guest with login' => [true, 'Test@Example.Com', 'aa-345', null, true];
        yield 'valid guest with credentials in query' => [true, 'test@example.com', 'AA-345', null, false, true];
        yield 'wrong e-mail in query' => [true, 'false@example.com', 'AA-345', WrongGuestCredentialsException::class, false, true];
        yield 'no request e-mail in query' => [true, null, 'AA-345', GuestNotAuthenticatedException::class, false, true];
        yield 'int postal code' => [true, 'test@example.com', 345, WrongGuestCredentialsException::class];
        yield 'array postal code in query' => [true, 'test@example.com', ['AA-345'], WrongGuestCredentialsException::class, false, true];
        yield 'bool e-mail' => [true, true, 'AA-345', WrongGuestCredentialsException::class];
        yield 'Unicode domain matches stored ASCII domain' => [true, 'test@exämple.com', 'AA-345', null, false, false, 'test@xn--exmple-cua.com'];
        yield 'ASCII domain matches stored Unicode domain' => [true, 'test@xn--exmple-cua.com', 'AA-345', null, false, false, 'test@exämple.com'];
    }

    #[DataProvider('deeplinkFilterProvider')]
    public function testWronglyDeeplinkFilter(Filter $filter): void
    {
        $this->expectException(OrderException::class);

        $route = new OrderRoute(
            static::createStub(EntityRepository::class),
            new OrderPromotionPaymentChecker(static::createStub(EntityRepository::class)),
            static::createStub(RateLimiter::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(AccountService::class),
            new GuestAuthenticator(),
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher())
        );

        $route->load(new Request(), static::createStub(SalesChannelContext::class), (new Criteria())->addFilter($filter));
    }

    /**
     * @return iterable<string, array{Filter}>
     */
    public static function deeplinkFilterProvider(): iterable
    {
        yield 'deeplink equalsAny' => [new EqualsAnyFilter('deepLinkCode', ['deepLinkCode'])];
        yield 'deeplink multi' => [new MultiFilter(MultiFilter::CONNECTION_OR, [new EqualsFilter('deepLinkCode', 'deepLinkCode')])];
        yield 'deeplink not' => [new NotFilter(MultiFilter::CONNECTION_OR, [new EqualsFilter('deepLinkCode', 'deepLinkCode')])];
        yield 'deeplink suffix' => [new SuffixFilter('deepLinkCode', 'Code')];
        yield 'deeplink prefix' => [new PrefixFilter('deepLinkCode', 'deep')];
    }

    #[DataProvider('deeplinkExpireDaysProvider')]
    public function testDeeplinkFilterExpireDays(int $createdDaysAgo, int $expireDays, bool $expectedFiltered): void
    {
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setEmail('test@example.com');
        $orderCustomer->setCustomerId(Uuid::randomHex());

        $guestCustomer = new CustomerEntity();
        $guestCustomer->setId($orderCustomer->getId());
        $guestCustomer->setGuest(true);
        $orderCustomer->setCustomer($guestCustomer);

        $billingAddress = new OrderAddressEntity();
        $billingAddress->setZipcode('AA-345');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setCreatedAt(new \DateTime("-{$createdDaysAgo} days"));
        $order->setUpdatedAt(new \DateTime("-{$createdDaysAgo} days"));
        $order->setOrderCustomer($orderCustomer);
        $order->setBillingAddress($billingAddress);

        $context = static::createStub(SalesChannelContext::class);
        $context
            ->method('getCustomer')
            ->willReturn(null);

        $searchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $orderRepository = static::createStub(EntityRepository::class);
        $orderRepository
            ->method('search')
            ->willReturn($searchResult);

        $route = new OrderRoute(
            $orderRepository,
            new OrderPromotionPaymentChecker(static::createStub(EntityRepository::class)),
            static::createStub(RateLimiter::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(AccountService::class),
            new GuestAuthenticator(),
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher()),
            $expireDays,
        );

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('deepLinkCode', 'someDeepLinkCode'));

        $request = new Request();
        $request->request->set('email', 'test@example.com');
        $request->request->set('zipcode', 'AA-345');

        if ($expectedFiltered) {
            $this->expectException(OrderException::class);
        }

        $response = $route->load($request, $context, $criteria);

        if (!$expectedFiltered) {
            static::assertSame($order->getId(), $response->getOrders()->getEntities()->first()?->getId());
        }
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function deeplinkExpireDaysProvider(): iterable
    {
        yield 'order within limit' => [10, 30, false];
        yield 'order beyond limit' => [31, 30, true];
        yield 'order beyond default, within custom limit' => [40, 60, false];
        yield 'order beyond custom limit' => [61, 60, true];
    }

    public function testPublishesExtension(): void
    {
        $request = new Request();
        $context = Generator::generateSalesChannelContext();
        $criteria = new Criteria();
        $response = static::createStub(OrderRouteResponse::class);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('order-route.load.pre', static function (OrderRouteExtension $extension) use ($request, $context, $criteria, $response): void {
            static::assertSame(['request' => $request, 'context' => $context, 'criteria' => $criteria], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new OrderRoute(
            static::createStub(EntityRepository::class),
            new OrderPromotionPaymentChecker(static::createStub(EntityRepository::class)),
            static::createStub(RateLimiter::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(AccountService::class),
            static::createStub(GuestAuthenticator::class),
            static::createStub(ClockInterface::class),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->load($request, $context, $criteria));
    }

    /**
     * @param list<'cartRules'|'orderRules'|'personaRules'|'customerGroup'|null> $paymentRuleFields
     */
    #[DataProvider('paymentChangeablePromotionProvider')]
    public function testPaymentChangeableWithPromotions(array $paymentRuleFields, bool $expectedChangeable): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());

        $lineItems = new OrderLineItemCollection();
        $promotions = new PromotionCollection();
        foreach ($paymentRuleFields as $paymentRuleField) {
            $promotion = new PromotionEntity();
            $promotion->setId(Uuid::randomHex());
            $promotion->setCartRules(new RuleCollection());

            if ($paymentRuleField !== null) {
                $rule = new RuleEntity();
                $rule->setId(Uuid::randomHex());
                $rule->setPayload(new AndRule([new OrRule([new AndRule([
                    $paymentRuleField === 'customerGroup' ? new CustomerGroupRule(Rule::OPERATOR_EQ, [Uuid::randomHex()]) : new PaymentMethodRule(),
                ])])]));
                $promotion->assign([($paymentRuleField === 'customerGroup' ? 'cartRules' : $paymentRuleField) => new RuleCollection([$rule])]);
            }

            $promotions->add($promotion);

            $lineItem = new OrderLineItemEntity();
            $lineItem->setId(Uuid::randomHex());
            $lineItem->setPayload(['promotionId' => $promotion->getId()]);
            $lineItems->add($lineItem);
        }

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setLineItems($lineItems);

        $context = static::createStub(SalesChannelContext::class);
        $context
            ->method('getCustomer')
            ->willReturn($customer);

        $route = new OrderRoute(
            new StaticEntityRepository([new OrderCollection([$order])], new OrderDefinition()),
            new OrderPromotionPaymentChecker(new StaticEntityRepository([
                static function (Criteria $criteria) use ($promotions): PromotionCollection {
                    static::assertTrue($criteria->hasAssociation('cartRules'));
                    static::assertTrue($criteria->hasAssociation('orderRules'));
                    static::assertTrue($criteria->hasAssociation('personaRules'));

                    return $promotions;
                },
            ], new PromotionDefinition())),
            static::createStub(RateLimiter::class),
            new EventDispatcher(),
            static::createStub(AccountService::class),
            new GuestAuthenticator(),
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher())
        );

        $response = $route->load(new Request(['checkPromotion' => true]), $context, new Criteria());

        static::assertSame([$order->getId() => $expectedChangeable], $response->getPaymentsChangeable());
    }

    /**
     * @return iterable<string, array{list<'cartRules'|'orderRules'|'personaRules'|'customerGroup'|null>, bool}>
     */
    public static function paymentChangeablePromotionProvider(): iterable
    {
        yield 'no promotion' => [[], true];
        yield 'only plain promotion' => [[null], true];
        yield 'only payment bound promotion' => [['cartRules'], false];
        yield 'payment bound promotion first' => [['cartRules', null], false];
        yield 'plain promotion first' => [[null, 'cartRules'], false];
        yield 'plain promotion with customer group rule' => [['customerGroup'], true];
        yield 'customer group rule promotion first' => [['customerGroup', 'cartRules'], false];
        yield 'payment rule in order rules' => [[null, 'orderRules'], false];
        yield 'payment rule in persona rules' => [[null, 'personaRules'], false];
    }

    /**
     * @param ?class-string<\Throwable> $exception
     */
    private function assertGuestOrderAccess(?bool $isGuest, mixed $mail, mixed $postalCode, ?string $exception, bool $login, bool $credentialsInQuery, string $storedEmail = 'test@example.com'): void
    {
        if ($exception !== null) {
            $this->expectException($exception);
        }

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setEmail($storedEmail);
        $orderCustomer->setCustomerId(Uuid::randomHex());

        if ($isGuest !== null) {
            $customer = new CustomerEntity();
            $customer->setId($orderCustomer->getId());
            $customer->setGuest($isGuest);

            $orderCustomer->setCustomer($customer);
        }

        $billingAddress = new OrderAddressEntity();
        $billingAddress->setZipcode('AA-345');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setCreatedAt(new \DateTime());
        $order->setOrderCustomer($orderCustomer);
        $order->setBillingAddress($billingAddress);

        $context = static::createStub(SalesChannelContext::class);
        $context
            ->method('getCustomer')
            ->willReturn(null);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function (object $event): object {
                static::assertInstanceOf(OrderCriteriaEvent::class, $event);

                return $event;
            });

        $searchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $orderRepository = $this->createMock(EntityRepository::class);
        $orderRepository
            ->expects($this->once())
            ->method('search')
            ->willReturn($searchResult);

        $accountService = $this->createMock(AccountService::class);
        $accountService->expects($login ? $this->once() : $this->never())
            ->method('loginById')
            ->with($orderCustomer->getCustomerId())
            ->willReturn('newContextToken');

        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAccepted')
            ->with(RateLimiter::GUEST_LOGIN, RateLimitKey::getIdentifierKey('deeplinkcode') . '-127.0.0.1');
        $rateLimiter->expects($exception === null ? $this->once() : $this->never())->method('reset')
            ->with(RateLimiter::GUEST_LOGIN, RateLimitKey::getIdentifierKey('deeplinkcode') . '-127.0.0.1');

        $route = new OrderRoute(
            $orderRepository,
            new OrderPromotionPaymentChecker(static::createStub(EntityRepository::class)),
            $rateLimiter,
            $eventDispatcher,
            $accountService,
            new GuestAuthenticator(),
            new NativeClock(),
            new ExtensionDispatcher(new EventDispatcher())
        );

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('deepLinkCode', "DEEPLINKCODE \u{00A0}\u{3000}"));

        $request = new Request(server: ['REMOTE_ADDR' => '127.0.0.1']);
        $credentials = $credentialsInQuery ? $request->query : $request->request;
        $credentials->set('email', $mail);
        $credentials->set('zipcode', $postalCode);
        $request->request->set('login', $login);

        $response = $route->load($request, $context, $criteria);
        $responseOrder = $response->getOrders()->getEntities()->first();

        static::assertNotNull($responseOrder);
        static::assertSame($order->getId(), $responseOrder->getId());
        static::assertSame($login ? 'newContextToken' : null, $response->headers->get('sw-context-token'));
    }
}
