<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Routing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\MaintenanceModeResolver as CoreMaintenanceModeResolver;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\Subscriber\SalesChannelMaintenancePasswordAccessSubscriber;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Storefront\Framework\Routing\MaintenanceModeResolver;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MaintenanceModeResolver::class)]
class MaintenanceModeResolverTest extends TestCase
{
    /**
     * Tests whether the resolver redirects requests to the maintenance page correctly.
     */
    #[DataProvider('maintenanceModeInactiveProvider')]
    #[DataProvider('maintenanceModeActiveProvider')]
    #[DataProvider('xmlHttpRequestProvider')]
    #[DataProvider('maintenancePageRequestProvider')]
    #[DataProvider('errorControllerRequestProvider')]
    public function testShouldRedirect(Request $request, bool $shouldRedirect): void
    {
        /*
         * Usually the resolver could be instantiated in the setUp method, but
         * we need to be able to set the master-request's config here, since
         * the resolver reads the whitelist from it.
         */
        $resolver = new MaintenanceModeResolver($this->getRequestStack($request), new CoreMaintenanceModeResolver(new EventDispatcher()));

        if ($shouldRedirect) {
            static::assertTrue(
                $resolver->shouldRedirect($request),
                'Expected to be redirected to the maintenance page, but shouldRedirect returned false.'
            );
        } else {
            static::assertFalse(
                $resolver->shouldRedirect($request),
                'Didn\'t expect to be redirected to the maintenance page, but shouldRedirect returned true.'
            );
        }
    }

    /**
     * Tests if the resolver redirects requests from the maintenance page to the shop correctly.
     */
    #[DataProvider('maintenanceModeInactiveProvider')]
    #[DataProvider('maintenanceModeActiveProvider')]
    public function testShouldRedirectToShop(Request $request, bool $shouldRedirect): void
    {
        $resolver = new MaintenanceModeResolver($this->getRequestStack($request), new CoreMaintenanceModeResolver(new EventDispatcher()));

        if ($shouldRedirect) {
            static::assertFalse(
                $resolver->shouldRedirectToShop($request),
                'Expected to be redirected from the maintenance page, but shouldRedirectToShop returned true.'
            );
        } else {
            static::assertTrue(
                $resolver->shouldRedirectToShop($request),
                'Didn\'t expect to not be redirected from the maintenance page, but shouldRedirectToShop returned false.'
            );
        }
    }

    /**
     * Test if the maintenance mode is active by request.
     */
    #[DataProvider('maintenanceModeInactiveProvider')]
    #[DataProvider('maintenanceModeActiveProvider')]
    public function testIsMaintenanceRequest(Request $request, bool $expected): void
    {
        static::assertSame(
            (new MaintenanceModeResolver($this->getRequestStack($request), new CoreMaintenanceModeResolver(new EventDispatcher())))->isMaintenanceRequest($request),
            $expected
        );
    }

    public function testIsMaintenanceRequestFallsBackToDeprecatedAllowlistAttribute(): void
    {
        $request = self::getRequest(false, false, false, false, true, true);

        // a consumer still providing only the deprecated request attribute must keep working
        $request->attributes->remove(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST);
        $request->attributes->set(
            SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_WHITLELIST,
            json_encode(['192.168.1.16'], \JSON_THROW_ON_ERROR)
        );

        $resolver = new MaintenanceModeResolver($this->getRequestStack($request), new CoreMaintenanceModeResolver(new EventDispatcher()));

        static::assertFalse($resolver->isMaintenanceRequest($request));
    }

    public function testValidMaintenancePasswordSessionGrantAllowsAccess(): void
    {
        $request = self::getRequest(false, false, false, false, true, true);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, 'sales-channel-id');
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, 'stored-password-hash');
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, 'generation-id');
        $session = new Session(new MockArraySessionStorage());
        $grant = new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), 'app-secret');
        $session->set(MaintenancePasswordService::getSessionKey('sales-channel-id'), $grant->createGrant('sales-channel-id', 'generation-id'));
        $request->setSession($session);
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addSubscriber(new SalesChannelMaintenancePasswordAccessSubscriber(
            $grant,
            static::createStub(SalesChannelContextPersister::class)
        ));

        $resolver = new MaintenanceModeResolver($this->getRequestStack($request), new CoreMaintenanceModeResolver($eventDispatcher));

        static::assertFalse($resolver->isMaintenanceRequest($request));
    }

    public function testCurrentMaintenanceRequestTakesPrecedenceOverAnUnrelatedRequestStackMainRequest(): void
    {
        $staleMainRequest = self::getRequest(false, false, false, false, true, false);
        $maintenanceRequest = self::getRequest(false, false, false, true, true, true);
        $resolver = new MaintenanceModeResolver(
            $this->getRequestStack($staleMainRequest),
            new CoreMaintenanceModeResolver(new EventDispatcher())
        );

        static::assertTrue($resolver->isMaintenanceRequest($maintenanceRequest));
        static::assertFalse($resolver->shouldRedirectToShop($maintenanceRequest));
    }

    /**
     * @return iterable<string, array{0: Request, 1: bool}>
     */
    public static function maintenanceModeInactiveProvider(): iterable
    {
        yield 'maintenance mode is inactive, no sales channel request' => [
            self::getRequest(false, false, false, false, false, false),
            false,
        ];
        yield 'maintenance mode is inactive, sales channel requested' => [
            self::getRequest(false, false, false, false, true, false),
            false,
        ];
        yield 'maintenance mode is inactive, no sales channel request, proxy' => [
            self::getRequest(true, false, false, false, false, false),
            false,
        ];
        yield 'maintenance mode is inactive, sales channel requested, proxy' => [
            self::getRequest(true, false, false, false, true, false),
            false,
        ];
    }

    /**
     * @return iterable<string, array{0: Request, 1: bool}>
     */
    public static function maintenanceModeActiveProvider(): iterable
    {
        yield 'maintenance mode is active, sales channel requested' => [
            self::getRequest(false, false, false, false, true, true),
            true,
        ];
        yield 'maintenance mode is active, sales channel requested, whitelisted client ip' => [
            self::getRequest(false, false, false, false, true, true, ['192.168.2.16', '192.168.1.16']),
            false,
        ];
        yield 'maintenance mode is active, sales channel requested, whitelisted loopback ip' => [
            self::getRequest(false, false, false, false, true, true, ['127.0.0.1', '::1']),
            true,
        ];
        yield 'maintenance mode is active, sales channel requested, proxy' => [
            self::getRequest(true, false, false, false, true, true),
            true,
        ];
        yield 'maintenance mode is active, sales channel requested, proxy, whitelisted client ip' => [
            self::getRequest(true, false, false, false, true, true, ['192.168.2.16', '192.168.1.16']),
            false,
        ];
        yield 'maintenance mode is active, sales channel requested, proxy, whitelisted loopback ip' => [
            self::getRequest(true, false, false, false, true, true, ['127.0.0.1', '::1']),
            true,
        ];
        yield 'maintenance mode is active, sales channel requested, proxy, whitelisted client ip - mixed case' => [
            self::getRequest(true, false, false, false, true, true, ['2003:F0:3f08:Db00:6D4:c4Ff:Fe48:74F4'], '2003:f0:3F08:dB00:6d4:C4fF:fE48:74f4'),
            false,
        ];
    }

    /**
     * @return iterable<string, array{0: Request, 1: bool}>
     */
    public static function xmlHttpRequestProvider(): iterable
    {
        yield 'maintenance mode is active, sales channel requested, ajax' => [
            self::getRequest(false, true, false, false, true, true),
            false,
        ];
        yield 'maintenance mode is active, maintenance page requested, ajax' => [
            self::getRequest(false, true, false, true, false, true),
            false,
        ];
        yield 'maintenance mode is active, sales channel requested, ajax, proxy' => [
            self::getRequest(true, true, false, false, true, true),
            false,
        ];
        yield 'maintenance mode is active, maintenance page requested, ajax, proxy' => [
            self::getRequest(true, true, false, true, false, true),
            false,
        ];
    }

    /**
     * @return iterable<string, array{0: Request, 1: bool}>
     */
    public static function maintenancePageRequestProvider(): iterable
    {
        yield 'maintenance mode is active, maintenance page requested' => [
            self::getRequest(false, false, false, true, false, true),
            false,
        ];
        yield 'maintenance mode is active, maintenance page requested, proxy' => [
            self::getRequest(true, false, false, true, false, true),
            false,
        ];
    }

    /**
     * @return iterable<string, array{0: Request, 1: bool}>
     */
    public static function errorControllerRequestProvider(): iterable
    {
        yield 'maintenance mode is active, error controller requested' => [
            self::getRequest(false, false, true, false, false, true),
            false,
        ];
        yield 'maintenance mode is active, error controller requested, proxy' => [
            self::getRequest(true, false, true, false, false, true),
            false,
        ];
    }

    private function getRequestStack(?Request $main = null): RequestStack
    {
        $requestStack = new RequestStack();

        if ($main instanceof Request) {
            $requestStack->push($main);
        }

        return $requestStack;
    }

    /**
     * @param string[] $allowedIpAddresses
     */
    private static function getRequest(
        bool $useProxy,
        bool $isXmlHttpRequest,
        bool $isErrorControllerRequest,
        bool $isMaintenancePageRoute,
        bool $isSalesChannelRequest,
        bool $isMaintenanceModeActive,
        array $allowedIpAddresses = [],
        string $clientIp = '192.168.1.16'
    ): Request {
        $request = new Request();

        if ($isXmlHttpRequest) {
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        }

        if ($isErrorControllerRequest) {
            $request->attributes->set('_route', null);
            $request->attributes->set('_controller', 'error_controller');
        }

        if ($isMaintenancePageRoute) {
            $request->attributes->set('_route', 'frontend.maintenance');
            $request->attributes->set(PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE, true);
        }

        if ($useProxy) {
            $proxyIp = '172.17.1.12';
            $request->server->set('REMOTE_ADDR', $proxyIp);

            $request->setTrustedProxies([$proxyIp], Request::HEADER_FORWARDED);
            $request->headers->set('Forwarded', \sprintf('by=%s;for=%s', $proxyIp, $clientIp));
        } else {
            $request->server->set('REMOTE_ADDR', $clientIp);
        }

        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST, $isSalesChannelRequest);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE, $isMaintenanceModeActive);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST, json_encode($allowedIpAddresses, \JSON_THROW_ON_ERROR));

        return $request;
    }
}
