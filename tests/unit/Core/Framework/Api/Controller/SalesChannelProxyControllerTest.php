<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\ApiOrderCartService;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRouteResponse;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\ImitateCustomerTokenGenerator;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Controller\SalesChannelProxyController;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SalesChannelProxyController::class)]
class SalesChannelProxyControllerTest extends TestCase
{
    private const SALES_CHANNEL_ID = '00000000000000000000000000000001';

    private const CUSTOMER_ID = '00000000000000000000000000000002';

    private SalesChannelProxyController $controller;

    private SalesChannelContextPersister&MockObject $persister;

    private DataValidator&Stub $validator;

    private SalesChannelContext $salesChannelContext;

    private SalesChannelContextServiceInterface&MockObject $contextService;

    private AbstractCartOrderRoute&MockObject $orderRoute;

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     * @param array<string, bool> $expectedPermissions
     */
    #[DataProvider('checkoutPermissionsProvider')]
    public function testOnlyPersistsAllowedCheckoutPermissions(array $body, array $query, array $expectedPermissions): void
    {
        $this->setUpAssignCustomer();

        $payload = ['permissions' => ['skipProductStockValidation' => true], 'unrelated' => 'preserved'];
        $this->persister->method('load')->willReturnCallback(static function () use (&$payload): array {
            return $payload;
        });
        $this->persister->expects($this->atLeastOnce())->method('save')->willReturnCallback(
            static function (string $token, array $parameters, string $salesChannelId) use (&$payload): void {
                $payload = array_replace($payload, $parameters);
            }
        );

        $request = new Request($query, $body + ['salesChannelId' => self::SALES_CHANNEL_ID, 'customerId' => self::CUSTOMER_ID]);
        $request->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, 'context-token');
        $response = $this->controller->assignCustomer($request, Context::createDefaultContext());

        static::assertSame(200, $response->getStatusCode());
        static::assertSame($expectedPermissions, $payload['permissions']);
        static::assertSame('preserved', $payload['unrelated']);
        static::assertSame(self::CUSTOMER_ID, $payload['customerId']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, bool>}>
     */
    public static function checkoutPermissionsProvider(): iterable
    {
        yield 'omitted permissions keep the manual order default' => [[], [], ['allowProductPriceOverwrites' => true]];
        yield 'only the supported permission is retained' => [['permissions' => ['allowProductPriceOverwrites', 'skipProductStockValidation']], [], ['allowProductPriceOverwrites' => true]];
        yield 'unsupported permissions replace previously stored rights' => [['permissions' => ['skipProductStockValidation']], [], []];
        yield 'an explicit empty list revokes previously stored rights' => [['permissions' => []], [], []];
        yield 'query permissions cannot override the body' => [['permissions' => ['allowProductPriceOverwrites']], ['permissions' => ['skipProductStockValidation']], ['allowProductPriceOverwrites' => true]];
        yield 'query-only permissions cannot grant additional rights' => [[], ['permissions' => ['skipProductStockValidation']], ['allowProductPriceOverwrites' => true]];
        yield 'associative booleans cannot grant permissions' => [['permissions' => ['allowProductPriceOverwrites' => true, 'skipProductStockValidation' => true]], [], []];
        yield 'non-string entries do not match the allowlist' => [['permissions' => [true, 1, null, ['skipProductStockValidation'], 'allowProductPriceOverwrites']], [], ['allowProductPriceOverwrites' => true]];
        yield 'a scalar cannot grant permissions' => [['permissions' => 'skipProductStockValidation'], [], []];
        yield 'an empty string cannot grant permissions' => [['permissions' => ''], [], []];
        yield 'a boolean cannot grant permissions' => [['permissions' => true], [], []];
        yield 'null revokes previously stored rights' => [['permissions' => null], [], []];
    }

    public function testInvalidCustomerDoesNotWriteContext(): void
    {
        $this->setUpAssignCustomer();

        $exception = new ConstraintViolationException(new ConstraintViolationList([
            new ConstraintViolation('Invalid customer', null, [], null, 'customerId', self::CUSTOMER_ID),
        ]), []);
        $this->validator->method('validate')->willThrowException($exception);
        $this->persister->expects($this->never())->method('save');
        $this->expectExceptionObject($exception);

        $this->controller->assignCustomer(new Request([], [
            'salesChannelId' => self::SALES_CHANNEL_ID,
            'customerId' => self::CUSTOMER_ID,
            'permissions' => ['skipProductStockValidation'],
        ]), Context::createDefaultContext());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('toggleOnProvider')]
    public function testATestOrderReachesTheOrderRouteInTestMode(array $payload): void
    {
        $this->setUpProxyCreateOrder();
        $this->contextService->expects($this->once())->method('get')->willReturn($this->salesChannelContext);

        $testMode = $this->placeOrder($payload, $this->adminContext(['order:create:test']));

        static::assertTrue($testMode);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function toggleOnProvider(): iterable
    {
        yield 'toggle switched on' => [['testOrder' => true]];
        yield 'toggle switched on as a form value' => [['testOrder' => '1']];
    }

    public function testAToggleThatIsNoBooleanIsRejectedBeforeAnythingHappens(): void
    {
        $this->setUpProxyCreateOrder();
        $this->contextService->expects($this->never())->method('get');
        $this->orderRoute->expects($this->never())->method('order');

        $this->expectException(BadRequestException::class);

        $this->controller->proxyCreateOrder(
            self::SALES_CHANNEL_ID,
            new Request(request: ['testOrder' => 'maybe']),
            $this->adminContext(['order:create:test']),
            new RequestDataBag(['testOrder' => 'maybe']),
        );
    }

    public function testATestOrderWithoutPrivilegeIsRejectedBeforeAnythingHappens(): void
    {
        $this->setUpProxyCreateOrder();
        $this->contextService->expects($this->never())->method('get');
        $this->orderRoute->expects($this->never())->method('order');

        $this->expectExceptionObject(ApiException::missingPrivileges(['order:create:test']));

        $this->controller->proxyCreateOrder(
            self::SALES_CHANNEL_ID,
            new Request(request: ['testOrder' => true]),
            $this->adminContext(['order:create']),
            new RequestDataBag(['testOrder' => true]),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('liveOrderProvider')]
    public function testAnythingButTheTestOrderToggleTakesTheTestModeAway(array $payload): void
    {
        $this->setUpProxyCreateOrder();
        // a test session the admin's request carries must not turn the order into a test order
        $this->salesChannelContext->addState(CheckoutTestMode::STATE);
        $this->contextService->expects($this->once())->method('get')->willReturn($this->salesChannelContext);

        $testMode = $this->placeOrder($payload, $this->adminContext(['order:create:test']));

        static::assertFalse($testMode);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function liveOrderProvider(): iterable
    {
        yield 'no toggle' => [[]];
        yield 'toggle switched off' => [['testOrder' => false]];
        yield 'toggle switched off as a form value' => [['testOrder' => '0']];
    }

    // Each fixture creates only the mocks its tests set expectations on, since PHPUnit reports a mock without any as a notice.
    private function setUpAssignCustomer(): void
    {
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getToken')->willReturn('context-token');
        $salesChannelContext->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $salesChannelContext->method('getContext')->willReturn(Context::createDefaultContext());
        $salesChannelContext->method('getCustomer')->willReturn(null);
        $contextService = static::createStub(SalesChannelContextServiceInterface::class);
        $contextService->method('get')->willReturn($salesChannelContext);
        $this->persister = $this->createMock(SalesChannelContextPersister::class);
        $this->validator = static::createStub(DataValidator::class);

        $this->controller = $this->createController(
            contextService: $contextService,
            contextPersister: $this->persister,
            validator: $this->validator,
        );
    }

    private function setUpProxyCreateOrder(): void
    {
        $this->salesChannelContext = Generator::generateSalesChannelContext();
        $this->contextService = $this->createMock(SalesChannelContextServiceInterface::class);
        $this->orderRoute = $this->createMock(AbstractCartOrderRoute::class);

        $cartService = static::createStub(CartService::class);
        $cartService->method('getCart')->willReturn(new Cart('cart-token'));

        $this->controller = $this->createController(
            contextService: $this->contextService,
            orderRoute: $this->orderRoute,
            cartService: $cartService,
        );
    }

    private function createController(
        SalesChannelContextServiceInterface $contextService,
        ?SalesChannelContextPersister $contextPersister = null,
        ?DataValidator $validator = null,
        ?AbstractCartOrderRoute $orderRoute = null,
        ?CartService $cartService = null,
    ): SalesChannelProxyController {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::SALES_CHANNEL_ID);

        return new SalesChannelProxyController(
            kernel: static::createStub(KernelInterface::class),
            salesChannelRepository: new StaticEntityRepository([new SalesChannelCollection([$salesChannel])]),
            validator: $validator ?? static::createStub(DataValidator::class),
            contextPersister: $contextPersister ?? static::createStub(SalesChannelContextPersister::class),
            contextService: $contextService,
            eventDispatcher: new EventDispatcher(),
            adminOrderCartService: static::createStub(ApiOrderCartService::class),
            orderRoute: $orderRoute ?? static::createStub(AbstractCartOrderRoute::class),
            cartService: $cartService ?? static::createStub(CartService::class),
            requestStack: new RequestStack(),
            imitateCustomerTokenGenerator: static::createStub(ImitateCustomerTokenGenerator::class),
        );
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return bool whether the order route got a context in test mode
     */
    private function placeOrder(array $payload, Context $context): bool
    {
        $testMode = null;

        $this->orderRoute->expects($this->once())
            ->method('order')
            ->willReturnCallback(static function (Cart $cart, SalesChannelContext $salesChannelContext) use (&$testMode): CartOrderRouteResponse {
                $testMode = $salesChannelContext->hasState(CheckoutTestMode::STATE);

                return new CartOrderRouteResponse(new OrderEntity());
            });

        $this->controller->proxyCreateOrder(self::SALES_CHANNEL_ID, new Request(request: $payload), $context, new RequestDataBag($payload));

        static::assertIsBool($testMode);

        return $testMode;
    }

    /**
     * @param list<string> $permissions
     */
    private function adminContext(array $permissions): Context
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setIsAdmin(false);
        $source->setPermissions($permissions);

        return Context::createDefaultContext($source);
    }
}
