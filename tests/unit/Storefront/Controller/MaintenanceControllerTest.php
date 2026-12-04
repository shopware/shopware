<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Storefront\Controller\MaintenanceController;
use Shopware\Storefront\Framework\Routing\MaintenanceModeResolver;
use Shopware\Storefront\Page\Maintenance\MaintenancePageLoader;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MaintenanceController::class)]
class MaintenanceControllerTest extends TestCase
{
    private const SALES_CHANNEL_ID = 'sales-channel-id';
    private const APP_SECRET = 'app-secret';

    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
    }

    public function testMaintenanceRedirectToShopWithRedirectTo(): void
    {
        $maintenanceModeResolver = static::createStub(MaintenanceModeResolver::class);
        $maintenanceModeResolver->method('shouldRedirectToShop')
            ->willReturn(true);

        $controller = new MaintenanceController(
            static::createStub(SystemConfigService::class),
            static::createStub(MaintenancePageLoader::class),
            $maintenanceModeResolver,
            static::createStub(RateLimiter::class),
            new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), self::APP_SECRET)
        );

        $router = $this->createMock(RouterInterface::class);
        $router
            ->expects($this->once())
            ->method('generate')
            ->with('foo', ['foo' => 'bar'], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/foo/generated');

        $request = new Request(
            [
                'redirectTo' => 'foo',
                'redirectParameters' => ['foo' => 'bar'],
            ]
        );

        $container = new ContainerBuilder();
        $container->set('router', $router);
        $container->set('event_dispatcher', static::createStub(EventDispatcherInterface::class));

        $controller->setContainer($container);

        $context = Generator::generateSalesChannelContext();

        $response = $controller->renderMaintenancePage($request, $context);

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/foo/generated', $response->getTargetUrl());
    }

    public function testRedirectToShopIsExcludedFromTheHttpCache(): void
    {
        $maintenanceModeResolver = static::createStub(MaintenanceModeResolver::class);
        $maintenanceModeResolver->method('shouldRedirectToShop')
            ->willReturn(true);

        $controller = new MaintenanceController(
            static::createStub(SystemConfigService::class),
            static::createStub(MaintenancePageLoader::class),
            $maintenanceModeResolver,
            static::createStub(RateLimiter::class),
            new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), self::APP_SECRET)
        );

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willReturn('/');

        $container = new ContainerBuilder();
        $container->set('router', $router);
        $container->set('event_dispatcher', static::createStub(EventDispatcherInterface::class));

        $controller->setContainer($container);

        $request = new Request(attributes: [PlatformRequest::ATTRIBUTE_HTTP_CACHE => true]);

        $response = $controller->renderMaintenancePage($request, Generator::generateSalesChannelContext());

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertFalse($request->attributes->get(PlatformRequest::ATTRIBUTE_HTTP_CACHE));
    }

    public function testValidMaintenancePasswordCreatesSessionGrantAndRegeneratesSessionId(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAcceptedIfConfigured');
        $rateLimiter->expects($this->once())->method('resetIfConfigured');
        $controller = $this->createMaintenanceController($rateLimiter);
        $request = $this->createPasswordRequest('correct-password');
        $session = $request->getSession();
        $hash = password_hash('correct-password', \PASSWORD_DEFAULT);
        $generation = 'generation-id';
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, self::SALES_CHANNEL_ID);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, $hash);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, $generation);

        $response = $controller->authenticateMaintenancePassword($request);

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/frontend.maintenance.page', $response->getTargetUrl());
        $grant = $session->get(MaintenancePasswordService::getSessionKey(self::SALES_CHANNEL_ID));
        static::assertTrue((new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), self::APP_SECRET))->isGrantValid($grant, self::SALES_CHANNEL_ID, $generation));
        static::assertIsString($grant);
        static::assertStringNotContainsString($hash, $grant);
    }

    public function testRateLimitedPasswordAttemptRedirectsBackToThePasswordForm(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAcceptedIfConfigured')
            ->willThrowException(new RateLimitExceededException(time() + 30));
        $rateLimiter->expects($this->never())->method('resetIfConfigured');
        $controller = $this->createMaintenanceController($rateLimiter);
        $request = $this->createPasswordRequest('correct-password');
        $session = $request->getSession();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, self::SALES_CHANNEL_ID);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, password_hash('correct-password', \PASSWORD_DEFAULT));
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, 'generation-id');
        $this->requestStack->push($request);

        $response = $controller->authenticateMaintenancePassword($request);

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/frontend.maintenance.password.page', $response->getTargetUrl());
        static::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        static::assertFalse($session->has(MaintenancePasswordService::getSessionKey(self::SALES_CHANNEL_ID)));
        static::assertInstanceOf(Session::class, $session);
        static::assertSame(['error.rateLimitExceeded'], $session->getFlashBag()->get('danger'));
    }

    public function testIncorrectMaintenancePasswordDoesNotCreateSessionGrant(): void
    {
        $rateLimiter = $this->createMock(RateLimiter::class);
        $rateLimiter->expects($this->once())->method('ensureAcceptedIfConfigured');
        $rateLimiter->expects($this->never())->method('resetIfConfigured');
        $controller = $this->createMaintenanceController($rateLimiter);
        $request = $this->createPasswordRequest('incorrect-password');
        $session = $request->getSession();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, self::SALES_CHANNEL_ID);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, password_hash('correct-password', \PASSWORD_DEFAULT));
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, 'generation-id');

        $response = $controller->authenticateMaintenancePassword($request);

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/frontend.maintenance.password.page', $response->getTargetUrl());
        static::assertFalse($session->has(MaintenancePasswordService::getSessionKey(self::SALES_CHANNEL_ID)));
        static::assertInstanceOf(Session::class, $session);
        static::assertSame(['general.maintenancePasswordInvalid'], $session->getFlashBag()->get('danger'));
    }

    public function testMaintenancePasswordBcryptWouldTruncateDoesNotCreateSessionGrant(): void
    {
        $controller = $this->createMaintenanceController();
        $request = $this->createPasswordRequest(str_repeat('a', 72) . 'suffix');
        $session = $request->getSession();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, self::SALES_CHANNEL_ID);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, password_hash(str_repeat('a', 72), \PASSWORD_DEFAULT));
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, 'generation-id');

        $controller->authenticateMaintenancePassword($request);

        static::assertFalse($session->has(MaintenancePasswordService::getSessionKey(self::SALES_CHANNEL_ID)));
    }

    public function testMaintenancePasswordPageRedirectsToMaintenancePageWithoutPassword(): void
    {
        $maintenanceModeResolver = static::createStub(MaintenanceModeResolver::class);
        $maintenanceModeResolver->method('isMaintenanceRequest')->willReturn(true);
        $controller = $this->createMaintenanceController(maintenanceModeResolver: $maintenanceModeResolver);

        $response = $controller->renderMaintenancePasswordPage(new Request());

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/frontend.maintenance.page', $response->getTargetUrl());
    }

    public function testMaintenancePasswordPageRedirectsToMaintenancePageForAllowedClients(): void
    {
        $maintenanceModeResolver = static::createStub(MaintenanceModeResolver::class);
        $maintenanceModeResolver->method('isMaintenanceRequest')->willReturn(false);
        $controller = $this->createMaintenanceController(maintenanceModeResolver: $maintenanceModeResolver);
        $request = new Request();
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, password_hash('correct-password', \PASSWORD_DEFAULT));

        $response = $controller->renderMaintenancePasswordPage($request);

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/frontend.maintenance.page', $response->getTargetUrl());
    }

    public function testSinglePageRedirectsToMaintenancePageWhilePasswordIsRequired(): void
    {
        $maintenanceModeResolver = static::createStub(MaintenanceModeResolver::class);
        $maintenanceModeResolver->method('isMaintenanceRequest')->willReturn(true);
        $maintenancePageLoader = $this->createMock(MaintenancePageLoader::class);
        $maintenancePageLoader->expects($this->never())->method('load');
        $controller = $this->createMaintenanceController(
            maintenanceModeResolver: $maintenanceModeResolver,
            maintenancePageLoader: $maintenancePageLoader,
        );
        $request = new Request();
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, password_hash('correct-password', \PASSWORD_DEFAULT));

        $response = $controller->renderSinglePage('page-id', $request, Generator::generateSalesChannelContext());

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/frontend.maintenance.page', $response->getTargetUrl());
    }

    private function createMaintenanceController(
        ?RateLimiter $rateLimiter = null,
        ?MaintenanceModeResolver $maintenanceModeResolver = null,
        ?MaintenancePageLoader $maintenancePageLoader = null,
    ): MaintenanceController {
        $controller = new MaintenanceController(
            static::createStub(SystemConfigService::class),
            $maintenancePageLoader ?? static::createStub(MaintenancePageLoader::class),
            $maintenanceModeResolver ?? static::createStub(MaintenanceModeResolver::class),
            $rateLimiter ?? static::createStub(RateLimiter::class),
            new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), self::APP_SECRET)
        );

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/' . $name);
        $translator = static::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $container = new ContainerBuilder();
        $container->set('router', $router);
        $container->set('event_dispatcher', static::createStub(EventDispatcherInterface::class));
        $container->set('translator', $translator);
        $container->set('request_stack', $this->requestStack);
        $controller->setContainer($container);

        return $controller;
    }

    private function createPasswordRequest(string $password): Request
    {
        $request = Request::create('/maintenance/password', Request::METHOD_POST, [
            'password' => $password,
        ]);
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        return $request;
    }
}
