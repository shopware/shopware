<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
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
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SalesChannelProxyController::class)]
class SalesChannelProxyControllerTest extends TestCase
{
    private SalesChannelContext $salesChannelContext;

    private SalesChannelContextServiceInterface&MockObject $contextService;

    private AbstractCartOrderRoute&MockObject $orderRoute;

    private SalesChannelProxyController $controller;

    protected function setUp(): void
    {
        $this->salesChannelContext = Generator::generateSalesChannelContext();
        $this->contextService = $this->createMock(SalesChannelContextServiceInterface::class);
        $this->orderRoute = $this->createMock(AbstractCartOrderRoute::class);

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(TestDefaults::SALES_CHANNEL);

        $cartService = static::createStub(CartService::class);
        $cartService->method('getCart')->willReturn(new Cart('cart-token'));

        $this->controller = new SalesChannelProxyController(
            static::createStub(KernelInterface::class),
            new StaticEntityRepository([new SalesChannelCollection([$salesChannel])]),
            static::createStub(DataValidator::class),
            static::createStub(SalesChannelContextPersister::class),
            $this->contextService,
            new EventDispatcher(),
            static::createStub(ApiOrderCartService::class),
            $this->orderRoute,
            $cartService,
            new RequestStack(),
            static::createStub(ImitateCustomerTokenGenerator::class),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('toggleOnProvider')]
    public function testATestOrderReachesTheOrderRouteInTestMode(array $payload): void
    {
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
        $this->contextService->expects($this->never())->method('get');
        $this->orderRoute->expects($this->never())->method('order');

        $this->expectException(BadRequestException::class);

        $this->controller->proxyCreateOrder(
            TestDefaults::SALES_CHANNEL,
            new Request(request: ['testOrder' => 'maybe']),
            $this->adminContext(['order:create:test']),
            new RequestDataBag(['testOrder' => 'maybe']),
        );
    }

    public function testATestOrderWithoutPrivilegeIsRejectedBeforeAnythingHappens(): void
    {
        $this->contextService->expects($this->never())->method('get');
        $this->orderRoute->expects($this->never())->method('order');

        $this->expectExceptionObject(ApiException::missingPrivileges(['order:create:test']));

        $this->controller->proxyCreateOrder(
            TestDefaults::SALES_CHANNEL,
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

        $this->controller->proxyCreateOrder(TestDefaults::SALES_CHANNEL, new Request(request: $payload), $context, new RequestDataBag($payload));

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
