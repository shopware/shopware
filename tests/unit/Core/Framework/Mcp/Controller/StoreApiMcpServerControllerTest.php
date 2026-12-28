<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Controller;

use Mcp\Exception\SessionStoreException;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Server;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\SessionStoreInterface;
use Mcp\Server\Stateless\RequestMeta;
use Mcp\Server\Stateless\StatelessProtocol;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Controller\StoreApiMcpServerController;
use Shopware\Core\Framework\Mcp\Http\McpHttpTransportFactory;
use Shopware\Core\Framework\Mcp\McpAllowedHostsProvider;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Mcp\Notification\McpListChangedNotificationSet;
use Shopware\Core\Framework\Mcp\Notification\McpListChangedNotifier;
use Shopware\Core\Framework\Mcp\RateLimit\McpRateLimiter;
use Shopware\Core\Framework\Mcp\Session\McpSessionIdValidator;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\HttpFoundationFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StoreApiMcpServerController::class)]
class StoreApiMcpServerControllerTest extends TestCase
{
    private RateLimiter&MockObject $rateLimiter;

    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->rateLimiter = $this->createMock(RateLimiter::class);
        $this->psr17 = new Psr17Factory();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
    }

    public function testHandleReturnsResponseForValidStoreApiMcpRequest(): void
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'test', 'version' => '1.0'],
            ],
            'id' => 1,
        ], \JSON_THROW_ON_ERROR);

        $this->rateLimiter->expects($this->atLeastOnce())->method('ensureAccepted');

        $psrRequest = new ServerRequest('POST', 'http://localhost/store-api/_mcp', ['Content-Type' => 'application/json'], $body);
        $controller = $this->buildController($psrRequest, new HttpFoundationFactory());

        $sfRequest = Request::create('/store-api/_mcp', 'POST', content: $body);
        $sfRequest->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());

        $response = $controller->handle($sfRequest);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testRateLimitUsesSalesChannelContextAndClientIp(): void
    {
        $salesChannelContext = $this->createSalesChannelContext();

        // The context token is rotatable, so the endpoint is throttled on both the per-context key
        // and a stable per-IP key (same mcp_store_api bucket).
        $calls = [];
        $this->rateLimiter
            ->expects($this->exactly(2))
            ->method('ensureAccepted')
            ->willReturnCallback(static function (string $route, string $key) use (&$calls): void {
                $calls[] = [$route, $key];
            });

        $controller = $this->buildController(
            new ServerRequest('GET', 'http://localhost/store-api/_mcp'),
            static::createStub(HttpFoundationFactoryInterface::class),
        );

        $sfRequest = Request::create('/store-api/_mcp', 'GET');
        $sfRequest->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContext);

        $controller->handle($sfRequest);

        static::assertSame([
            [RateLimiter::MCP_STORE_API, 'sales-channel-id-context-token'],
            [RateLimiter::MCP_STORE_API, '127.0.0.1'],
        ], $calls);
    }

    public function testRateLimitExceptionIsConvertedToMcpException(): void
    {
        Clock::set(new MockClock('2026-01-01 00:00:00'));
        $rateLimitException = new RateLimitExceededException((new \DateTimeImmutable('2026-01-01 00:01:00'))->getTimestamp());

        $this->rateLimiter
            ->expects($this->once())
            ->method('ensureAccepted')
            ->willThrowException($rateLimitException);

        $controller = $this->buildController(new ServerRequest('GET', 'http://localhost/store-api/_mcp'));

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());

        $this->expectExceptionObject(McpException::throttled(60, $rateLimitException));

        $controller->handle($request);
    }

    public function testMalformedSessionIdHeaderIsRejected(): void
    {
        $this->rateLimiter
            ->expects($this->never())
            ->method('ensureAccepted');

        $controller = $this->buildController(new ServerRequest('POST', 'http://localhost/store-api/_mcp'));

        $request = Request::create('/store-api/_mcp', 'POST');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());
        $request->headers->set(PlatformRequest::HEADER_MCP_SESSION_ID, 'not-a-uuid');

        $this->expectExceptionObject(McpException::invalidSessionId());

        $controller->handle($request);
    }

    public function testInitializeReturnsASessionWithoutSyncingListVersions(): void
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'test', 'version' => '1.0'],
            ],
            'id' => 1,
        ], \JSON_THROW_ON_ERROR);

        $this->rateLimiter->expects($this->atLeastOnce())->method('ensureAccepted');

        // App capabilities only reach the Admin API server, so store-api sessions never sync list versions.
        $notifier = $this->createMock(McpListChangedNotifier::class);
        $notifier->expects($this->never())->method('syncSession');

        $psrRequest = new ServerRequest('POST', 'http://localhost/store-api/_mcp', ['Content-Type' => 'application/json'], $body);
        $controller = $this->buildController(
            $psrRequest,
            new HttpFoundationFactory(),
            listChangedNotifier: $notifier,
        );

        $sfRequest = Request::create('/store-api/_mcp', 'POST', content: $body);
        $sfRequest->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());

        $response = $controller->handle($sfRequest);

        static::assertNotSame('', (string) $response->headers->get(PlatformRequest::HEADER_MCP_SESSION_ID));
    }

    public function testStatelessListenIsDeclinedWithoutOpeningAStream(): void
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 'listen-1',
            'method' => StatelessProtocol::LISTEN_METHOD,
            'params' => [
                '_meta' => [RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value],
                'notifications' => ['toolsListChanged' => true],
            ],
        ], \JSON_THROW_ON_ERROR);

        $this->rateLimiter->expects($this->atLeastOnce())->method('ensureAccepted');

        $httpMessageFactory = $this->createMock(HttpMessageFactoryInterface::class);
        $httpMessageFactory->expects($this->never())->method('createRequest');

        $controller = new StoreApiMcpServerController(
            Server::builder()->build(),
            new McpHttpTransportFactory(
                $httpMessageFactory,
                $this->psr17,
                $this->psr17,
                static::createStub(HttpFoundationFactoryInterface::class),
                static::createConfiguredStub(McpAllowedHostsProvider::class, ['getAllowedHosts' => ['localhost']]),
            ),
            new McpRateLimiter($this->rateLimiter),
            new McpSessionIdValidator(),
            self::switchedOn(),
        );

        $request = Request::create('/store-api/_mcp', 'POST', content: $body);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());

        $response = $controller->handle($request);

        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $error = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame('listen-1', $error['id']);
        static::assertSame(Error::METHOD_NOT_FOUND, $error['error']['code']);
    }

    public function testHandleReturnsNotFoundWhenServerIsNull(): void
    {
        $this->rateLimiter->expects($this->never())->method('ensureAccepted');

        $controller = new StoreApiMcpServerController(
            null,
            new McpHttpTransportFactory(
                static::createStub(HttpMessageFactoryInterface::class),
                $this->psr17,
                $this->psr17,
                static::createStub(HttpFoundationFactoryInterface::class),
                static::createConfiguredStub(McpAllowedHostsProvider::class, ['getAllowedHosts' => ['localhost']]),
            ),
            new McpRateLimiter($this->rateLimiter),
            new McpSessionIdValidator(),
            self::switchedOn(),
        );

        static::assertSame(Response::HTTP_NOT_FOUND, $controller->handle(new Request())->getStatusCode());
    }

    public function testHandleReturnsNotFoundWhenTransportFactoryIsUnavailable(): void
    {
        $this->rateLimiter->expects($this->never())->method('ensureAccepted');

        // A transport factory built without the PhpMcp bundle factories reports itself unavailable.
        $unavailable = new McpHttpTransportFactory(
            null,
            null,
            null,
            null,
            static::createConfiguredStub(McpAllowedHostsProvider::class, ['getAllowedHosts' => ['localhost']]),
        );

        $controller = new StoreApiMcpServerController(
            Server::builder()->build(),
            $unavailable,
            new McpRateLimiter($this->rateLimiter),
            new McpSessionIdValidator(),
            self::switchedOn(),
        );

        static::assertSame(Response::HTTP_NOT_FOUND, $controller->handle(new Request())->getStatusCode());
    }

    public function testFlushesPendingToolsListChangedForActiveSession(): void
    {
        $this->rateLimiter->expects($this->atLeastOnce())->method('ensureAccepted');

        $sessionId = Uuid::v4()->toRfc4122();

        $notifier = $this->createMock(McpListChangedNotifier::class);
        $notifier->expects($this->once())
            ->method('notifySession')
            ->with(
                $sessionId,
                static::callback(static fn (McpListChangedNotificationSet $set): bool => $set->tools && !$set->resources && !$set->prompts),
            );

        $controller = $this->buildController(
            new ServerRequest('POST', 'http://localhost/store-api/_mcp'),
            new HttpFoundationFactory(),
            listChangedNotifier: $notifier,
        );

        $request = Request::create('/store-api/_mcp', 'POST');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());
        $request->attributes->set(McpListChangedNotifier::PENDING_TOOLS_LIST_CHANGED_ATTRIBUTE, true);
        $request->headers->set(PlatformRequest::HEADER_MCP_SESSION_ID, $sessionId);

        $controller->handle($request);
    }

    public function testDoesNotFlushWhenNoPendingNotification(): void
    {
        $this->rateLimiter->expects($this->atLeastOnce())->method('ensureAccepted');

        $notifier = $this->createMock(McpListChangedNotifier::class);
        $notifier->expects($this->never())->method('notifySession');

        $controller = $this->buildController(
            new ServerRequest('POST', 'http://localhost/store-api/_mcp'),
            new HttpFoundationFactory(),
            listChangedNotifier: $notifier,
        );

        $request = Request::create('/store-api/_mcp', 'POST');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());
        $request->headers->set(PlatformRequest::HEADER_MCP_SESSION_ID, Uuid::v4()->toRfc4122());

        $controller->handle($request);
    }

    public function testDoesNotFlushWhenSessionHeaderMissing(): void
    {
        $this->rateLimiter->expects($this->atLeastOnce())->method('ensureAccepted');

        $notifier = $this->createMock(McpListChangedNotifier::class);
        $notifier->expects($this->never())->method('notifySession');

        $controller = $this->buildController(
            new ServerRequest('POST', 'http://localhost/store-api/_mcp'),
            new HttpFoundationFactory(),
            listChangedNotifier: $notifier,
        );

        $request = Request::create('/store-api/_mcp', 'POST');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());
        $request->attributes->set(McpListChangedNotifier::PENDING_TOOLS_LIST_CHANGED_ATTRIBUTE, true);

        $controller->handle($request);
    }

    /**
     * A session id of the Admin API endpoint must not reach McpSessionCleanupSubscriber through this one.
     */
    #[DataProvider('deleteProvider')]
    public function testDeleteOfASessionThisEndpointDoesNotKnowIsNotFound(bool $known, bool $storeDown, int $expectedStatus): void
    {
        $this->rateLimiter->expects($this->atLeastOnce())->method('ensureAccepted');

        $sessionId = Uuid::v4();
        $store = new InMemorySessionStore();
        if ($known) {
            $store->write($sessionId, '{}');
        }

        if ($storeDown) {
            $store = static::createStub(SessionStoreInterface::class);
            $store->method('exists')->willThrowException(new SessionStoreException('down'));
        }

        $psrRequest = new ServerRequest('DELETE', 'http://localhost/store-api/_mcp', [PlatformRequest::HEADER_MCP_SESSION_ID => $sessionId->toRfc4122()]);
        $controller = $this->buildController($psrRequest, new HttpFoundationFactory(), sessionStore: $store);

        $request = Request::create('/store-api/_mcp', 'DELETE');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());
        $request->headers->set(PlatformRequest::HEADER_MCP_SESSION_ID, $sessionId->toRfc4122());

        static::assertSame($expectedStatus, $controller->handle($request)->getStatusCode());
    }

    /**
     * @return iterable<string, array{bool, bool, int}>
     */
    public static function deleteProvider(): iterable
    {
        yield 'own session' => [true, false, Response::HTTP_OK];
        yield 'unknown session' => [false, false, Response::HTTP_NOT_FOUND];
        yield 'store unavailable' => [true, true, Response::HTTP_NOT_FOUND];
    }

    /**
     * The sales channel access key is public, so a sales channel that has not switched the endpoint on must not reach
     * the session check, the rate limit bucket or the protocol: it looks like a shop without MCP.
     */
    #[DataProvider('switchedOffProvider')]
    public function testSwitchedOffSalesChannelIsNotFoundBeforeSessionCheckRateLimitAndProtocol(string $method, bool $withContext): void
    {
        $this->rateLimiter->expects($this->never())->method('ensureAccepted');

        $httpMessageFactory = $this->createMock(HttpMessageFactoryInterface::class);
        $httpMessageFactory->expects($this->never())->method('createRequest');

        $controller = new StoreApiMcpServerController(
            Server::builder()->build(),
            new McpHttpTransportFactory(
                $httpMessageFactory,
                $this->psr17,
                $this->psr17,
                static::createStub(HttpFoundationFactoryInterface::class),
                static::createConfiguredStub(McpAllowedHostsProvider::class, ['getAllowedHosts' => ['localhost']]),
            ),
            new McpRateLimiter($this->rateLimiter),
            new McpSessionIdValidator(),
            new StaticSystemConfigService(['other-sales-channel-id' => [StoreApiMcpServerController::CONFIG_KEY_ENABLED => true]]),
        );

        $request = Request::create('/store-api/_mcp', $method);
        // A malformed session id would be rejected with a 400 if the session check ran first.
        $request->headers->set(PlatformRequest::HEADER_MCP_SESSION_ID, 'not-a-uuid');
        if ($withContext) {
            $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());
        }

        $this->expectExceptionObject(McpException::storeApiDisabled());

        $controller->handle($request);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function switchedOffProvider(): iterable
    {
        yield 'POST' => [Request::METHOD_POST, true];
        yield 'GET' => [Request::METHOD_GET, true];
        yield 'DELETE' => [Request::METHOD_DELETE, true];
        yield 'POST without a sales channel context' => [Request::METHOD_POST, false];
    }

    public function testSwitchIsReadForTheSalesChannelOfTheContext(): void
    {
        $this->rateLimiter->expects($this->never())->method('ensureAccepted');

        // SystemConfigService::getBool() falls back to the value for all sales channels itself.
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->once())
            ->method('getBool')
            ->with(StoreApiMcpServerController::CONFIG_KEY_ENABLED, 'sales-channel-id')
            ->willReturn(false);

        $controller = $this->buildController(new ServerRequest('POST', 'http://localhost/store-api/_mcp'), systemConfigService: $systemConfigService);

        $request = Request::create('/store-api/_mcp', 'POST');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->createSalesChannelContext());

        $this->expectExceptionObject(McpException::storeApiDisabled());

        $controller->handle($request);
    }

    private function buildController(
        ServerRequest $psrRequest,
        ?HttpFoundationFactoryInterface $httpFoundationFactory = null,
        ?Server $server = null,
        ?McpListChangedNotifier $listChangedNotifier = null,
        ?SessionStoreInterface $sessionStore = null,
        ?SystemConfigService $systemConfigService = null,
    ): StoreApiMcpServerController {
        $httpMessageFactory = static::createStub(HttpMessageFactoryInterface::class);
        $httpMessageFactory->method('createRequest')->willReturn($psrRequest);

        $transportFactory = new McpHttpTransportFactory(
            $httpMessageFactory,
            $this->psr17,
            $this->psr17,
            $httpFoundationFactory ?? static::createStub(HttpFoundationFactoryInterface::class),
            static::createConfiguredStub(McpAllowedHostsProvider::class, ['getAllowedHosts' => ['localhost']]),
        );

        return new StoreApiMcpServerController(
            $server ?? Server::builder()->build(),
            $transportFactory,
            new McpRateLimiter($this->rateLimiter),
            new McpSessionIdValidator(),
            $systemConfigService ?? self::switchedOn(),
            listChangedNotifier: $listChangedNotifier,
            sessionStore: $sessionStore,
        );
    }

    private static function switchedOn(): StaticSystemConfigService
    {
        return new StaticSystemConfigService(['sales-channel-id' => [StoreApiMcpServerController::CONFIG_KEY_ENABLED => true]]);
    }

    private function createSalesChannelContext(): SalesChannelContext&Stub
    {
        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn('sales-channel-id');
        $salesChannelContext->method('getToken')->willReturn('context-token');

        return $salesChannelContext;
    }
}
