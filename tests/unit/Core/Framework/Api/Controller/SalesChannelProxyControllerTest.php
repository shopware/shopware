<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\ApiOrderCartService;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\ImitateCustomerTokenGenerator;
use Shopware\Core\Framework\Api\Controller\SalesChannelProxyController;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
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

    protected function setUp(): void
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::SALES_CHANNEL_ID);
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getToken')->willReturn('context-token');
        $salesChannelContext->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $salesChannelContext->method('getContext')->willReturn(Context::createDefaultContext());
        $salesChannelContext->method('getCustomer')->willReturn(null);
        $contextService = static::createStub(SalesChannelContextServiceInterface::class);
        $contextService->method('get')->willReturn($salesChannelContext);
        $this->persister = $this->createMock(SalesChannelContextPersister::class);
        $this->validator = static::createStub(DataValidator::class);

        $this->controller = new SalesChannelProxyController(
            kernel: static::createStub(KernelInterface::class),
            salesChannelRepository: new StaticEntityRepository([new SalesChannelCollection([$salesChannel])]),
            validator: $this->validator,
            contextPersister: $this->persister,
            contextService: $contextService,
            eventDispatcher: new EventDispatcher(),
            adminOrderCartService: static::createStub(ApiOrderCartService::class),
            orderRoute: static::createStub(AbstractCartOrderRoute::class),
            cartService: static::createStub(CartService::class),
            requestStack: new RequestStack(),
            imitateCustomerTokenGenerator: static::createStub(ImitateCustomerTokenGenerator::class),
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     * @param array<string, bool> $expectedPermissions
     */
    #[DataProvider('checkoutPermissionsProvider')]
    public function testOnlyPersistsAllowedCheckoutPermissions(array $body, array $query, array $expectedPermissions): void
    {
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

    #[DataProvider('routePrivilegesProvider')]
    public function testProxyRouteRequiresPrivilege(string $method, string $expectedPrivilege): void
    {
        $route = (new \ReflectionMethod(SalesChannelProxyController::class, $method))->getAttributes(Route::class)[0];

        static::assertSame([$expectedPrivilege], $route->getArguments()['defaults'][PlatformRequest::ATTRIBUTE_ACL]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routePrivilegesProvider(): iterable
    {
        yield 'generic proxy' => ['proxy', 'sales_channel:read'];
        yield 'order creation' => ['proxyCreateOrder', 'order:create'];
        yield 'shipping costs' => ['modifyShippingCosts', 'order:update'];
        yield 'disable automatic promotions' => ['disableAutomaticPromotions', 'order:update'];
        yield 'enable automatic promotions' => ['enableAutomaticPromotions', 'order:update'];
    }
}
