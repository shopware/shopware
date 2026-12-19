<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\Event\MaintenanceModeRequestEvent;
use Shopware\Core\Framework\Routing\SessionContextTokenAccessor;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\Subscriber\SalesChannelMaintenancePasswordAccessSubscriber;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SalesChannelMaintenancePasswordAccessSubscriber::class)]
class SalesChannelMaintenancePasswordAccessSubscriberTest extends TestCase
{
    private const SALES_CHANNEL_ID = 'sales-channel-id';
    private const GENERATION = 'generation';
    private const TOKEN = 'context-token';

    private MaintenancePasswordService $grant;

    protected function setUp(): void
    {
        $this->grant = new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), 'app-secret');
    }

    public function testSubscribedEvents(): void
    {
        static::assertSame(
            [
                MaintenanceModeRequestEvent::class => 'allowGrantedClient',
                KernelEvents::RESPONSE => ['rememberGrant', 0],
            ],
            SalesChannelMaintenancePasswordAccessSubscriber::getSubscribedEvents()
        );
    }

    public function testAllowsClientWithValidSessionGrant(): void
    {
        $event = new MaintenanceModeRequestEvent($this->createRequest($this->validGrant()), [], false);

        $this->createSubscriber()->allowGrantedClient($event);

        static::assertTrue($event->isClientAllowed());
    }

    public function testAllowsStoreApiClientWithValidContextTokenGrant(): void
    {
        $request = $this->createRequest(null);
        $request->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, self::TOKEN);
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->expects($this->once())->method('load')->with(self::TOKEN, self::SALES_CHANNEL_ID)->willReturn([
            'expired' => false,
            MaintenancePasswordService::CONTEXT_PAYLOAD_KEY => $this->validGrant(),
        ]);
        $event = new MaintenanceModeRequestEvent($request, [], false);

        $this->createSubscriber($persister)->allowGrantedClient($event);

        static::assertTrue($event->isClientAllowed());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidContextTokenPayloadProvider')]
    public function testDoesNotAllowStoreApiClientWithoutValidContextTokenGrant(array $payload): void
    {
        $request = $this->createRequest(null);
        $request->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, self::TOKEN);
        $persister = static::createStub(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn($payload);
        $event = new MaintenanceModeRequestEvent($request, [], false);

        $this->createSubscriber($persister)->allowGrantedClient($event);

        static::assertFalse($event->isClientAllowed());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidContextTokenPayloadProvider(): iterable
    {
        $grant = (new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), 'app-secret'))->createGrant(self::SALES_CHANNEL_ID, self::GENERATION);

        yield 'unknown context token' => [[]];
        yield 'expired context token' => [['expired' => true, MaintenancePasswordService::CONTEXT_PAYLOAD_KEY => $grant]];
        yield 'context token without grant' => [['expired' => false]];
        yield 'grant of a previous password generation' => [[
            'expired' => false,
            MaintenancePasswordService::CONTEXT_PAYLOAD_KEY => (new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), 'app-secret'))->createGrant(self::SALES_CHANNEL_ID, 'previous-generation'),
        ]];
    }

    public function testDoesNotLoadTheContextWithoutContextToken(): void
    {
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->expects($this->never())->method('load');
        $event = new MaintenanceModeRequestEvent($this->createRequest(null), [], false);

        $this->createSubscriber($persister)->allowGrantedClient($event);

        static::assertFalse($event->isClientAllowed());
    }

    /**
     * @return iterable<string, array{0: Request}>
     */
    public static function requestsWithoutValidGrant(): iterable
    {
        $validGrant = (new MaintenancePasswordService(StaticEntityRepository::of(SalesChannelCollection::class), 'app-secret'))->createGrant(self::SALES_CHANNEL_ID, self::GENERATION);

        $maintenanceInactive = self::createRequest($validGrant);
        $maintenanceInactive->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE, false);

        $noPassword = self::createRequest($validGrant);
        $noPassword->attributes->remove(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD);

        $rotatedGeneration = self::createRequest($validGrant);
        $rotatedGeneration->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, 'next-generation');

        yield 'missing grant' => [self::createRequest(null, withSession: true)];
        yield 'grant of a previous password generation' => [$rotatedGeneration];
        yield 'grant holding the password hash' => [self::createRequest('hash:' . self::GENERATION)];
        yield 'no session' => [self::createRequest(null)];
        yield 'maintenance inactive' => [$maintenanceInactive];
        yield 'no maintenance password' => [$noPassword];
    }

    #[DataProvider('requestsWithoutValidGrant')]
    public function testDoesNotAllowClientWithoutValidGrant(Request $request): void
    {
        $event = new MaintenanceModeRequestEvent($request, [], false);

        $this->createSubscriber()->allowGrantedClient($event);

        static::assertFalse($event->isClientAllowed());
    }

    public function testStatelessStoreApiRequestDoesNotUseTheSessionGrant(): void
    {
        $request = $this->createRequest($this->validGrant());
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StoreApiRouteScope::ID]);
        $event = new MaintenanceModeRequestEvent($request, [], false);

        $this->createSubscriber()->allowGrantedClient($event);

        static::assertFalse($event->isClientAllowed());
    }

    public function testStoreApiRequestWithSessionContextSourceUsesTheSessionGrant(): void
    {
        $request = $this->createRequest($this->validGrant());
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StoreApiRouteScope::ID]);
        $request->headers->set(PlatformRequest::HEADER_CONTEXT_SOURCE, SessionContextTokenAccessor::CONTEXT_SOURCE_SESSION);
        $event = new MaintenanceModeRequestEvent($request, [], false);

        $this->createSubscriber()->allowGrantedClient($event);

        static::assertTrue($event->isClientAllowed());
    }

    public function testKeepsAlreadyAllowedClientAllowed(): void
    {
        $event = new MaintenanceModeRequestEvent($this->createRequest(null), ['127.0.0.1'], true);

        $this->createSubscriber()->allowGrantedClient($event);

        static::assertTrue($event->isClientAllowed());
    }

    public function testReusesTheGrantRememberedBeforeTheSessionWasSaved(): void
    {
        $request = $this->createRequest($this->validGrant());
        $subscriber = $this->createSubscriber();

        $subscriber->rememberGrant(new ResponseEvent(
            static::createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response()
        ));
        $request->getSession()->remove(MaintenancePasswordService::getSessionKey(self::SALES_CHANNEL_ID));

        $event = new MaintenanceModeRequestEvent($request, [], false);
        $subscriber->allowGrantedClient($event);

        static::assertTrue($event->isClientAllowed());
    }

    private function createSubscriber(?SalesChannelContextPersister $persister = null): SalesChannelMaintenancePasswordAccessSubscriber
    {
        return new SalesChannelMaintenancePasswordAccessSubscriber(
            $this->grant,
            $persister ?? static::createStub(SalesChannelContextPersister::class)
        );
    }

    private function validGrant(): string
    {
        return $this->grant->createGrant(self::SALES_CHANNEL_ID, self::GENERATION);
    }

    private static function createRequest(?string $grant, bool $withSession = false): Request
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, self::SALES_CHANNEL_ID);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE, true);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD, 'hash');
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_PASSWORD_GENERATION, self::GENERATION);

        if ($grant === null && !$withSession) {
            return $request;
        }

        $session = new Session(new MockArraySessionStorage());
        if ($grant !== null) {
            $session->set(MaintenancePasswordService::getSessionKey(self::SALES_CHANNEL_ID), $grant);
        }
        $request->setSession($session);

        return $request;
    }
}
