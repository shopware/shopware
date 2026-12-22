<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\Extension\MaintenancePasswordRouteExtension;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Shopware\Core\System\SalesChannel\SalesChannel\MaintenancePasswordRoute;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MaintenancePasswordRoute::class)]
class MaintenancePasswordRouteTest extends TestCase
{
    private const TOKEN = 'context-token';
    private const GENERATION = 'generation';

    private MaintenancePasswordService $grant;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->grant = new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), 'app-secret');
        $this->context = Generator::generateSalesChannelContext(token: self::TOKEN);
    }

    public function testStoresTheGrantOnTheContextTokenForTheCorrectPassword(): void
    {
        $salesChannelId = $this->context->getSalesChannelId();
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->expects($this->once())->method('save')->with(
            self::TOKEN,
            [MaintenancePasswordService::CONTEXT_PAYLOAD_KEY => $this->grant->createGrant($salesChannelId, self::GENERATION)],
            $salesChannelId,
            $this->context->getCustomerId()
        );
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAcceptedIfConfigured')->with(RateLimiter::MAINTENANCE_PASSWORD);
        $rateLimiter->expects($this->once())->method('resetIfConfigured')->with(RateLimiter::MAINTENANCE_PASSWORD);

        $response = $this->createRoute($persister, $rateLimiter)->authenticate(
            new RequestDataBag(['password' => 'correct-password']),
            $this->createMaintenanceRequest(),
            $this->context
        );

        static::assertSame(self::TOKEN, $response->getToken());
    }

    public function testRejectsAnIncorrectPassword(): void
    {
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->expects($this->never())->method('save');
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->never())->method('resetIfConfigured');

        $this->expectExceptionObject(SalesChannelException::maintenancePasswordInvalid());

        $this->createRoute($persister, $rateLimiter)->authenticate(
            new RequestDataBag(['password' => 'incorrect-password']),
            $this->createMaintenanceRequest(),
            $this->context
        );
    }

    public function testRejectsAnyPasswordOutsideOfAPasswordProtectedMaintenanceMode(): void
    {
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->expects($this->never())->method('save');

        $this->expectExceptionObject(SalesChannelException::maintenancePasswordInvalid());

        $this->createRoute($persister)->authenticate(
            new RequestDataBag(['password' => 'correct-password']),
            new Request(),
            $this->context
        );
    }

    public function testRateLimitedAttemptsAreNotVerified(): void
    {
        $exception = new RateLimitExceededException(time() + 30);
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->expects($this->never())->method('save');
        $rateLimiter = static::createStub(RateLimiter::class);
        $rateLimiter->method('ensureAcceptedIfConfigured')->willThrowException($exception);

        $this->expectExceptionObject($exception);

        $this->createRoute($persister, $rateLimiter)->authenticate(
            new RequestDataBag(['password' => 'correct-password']),
            $this->createMaintenanceRequest(),
            $this->context
        );
    }

    public function testPublishesExtension(): void
    {
        $data = new RequestDataBag(['password' => 'correct-password']);
        $request = $this->createMaintenanceRequest();
        $response = new ContextTokenResponse('replaced-token');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            MaintenancePasswordRouteExtension::NAME . '.pre',
            function (MaintenancePasswordRouteExtension $extension) use ($data, $request, $response): void {
                static::assertSame(['data' => $data, 'request' => $request, 'context' => $this->context], $extension->getParams());

                $extension->result = $response;
                $extension->stopPropagation();
            }
        );

        $route = new MaintenancePasswordRoute(
            $this->grant,
            static::createStub(SalesChannelContextPersister::class),
            static::createStub(RateLimiter::class),
            new ExtensionDispatcher($dispatcher)
        );

        static::assertSame($response, $route->authenticate($data, $request, $this->context));
    }

    private function createRoute(SalesChannelContextPersister $persister, ?RateLimiter $rateLimiter = null): MaintenancePasswordRoute
    {
        return new MaintenancePasswordRoute(
            $this->grant,
            $persister,
            $rateLimiter ?? static::createStub(RateLimiter::class),
            new ExtensionDispatcher(new EventDispatcher())
        );
    }

    private function createMaintenanceRequest(): Request
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, $this->context->getSalesChannelId());
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, password_hash('correct-password', \PASSWORD_DEFAULT));
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, self::GENERATION);

        return $request;
    }
}
