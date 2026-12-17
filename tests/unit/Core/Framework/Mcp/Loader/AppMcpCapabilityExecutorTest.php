<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Loader;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\OAuth\OAuthResource;
use Shopware\Core\Framework\App\AppSecretResolver;
use Shopware\Core\Framework\App\Hmac\RequestSigner;
use Shopware\Core\Framework\App\ShopId\ShopId;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Loader\AppMcpCapabilityExecutor;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResultParser;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppMcpCapabilityExecutor::class)]
class AppMcpCapabilityExecutorTest extends TestCase
{
    private MockHandler $mockHandler;

    private AppMcpCapabilityExecutor $executor;

    private AppSecretResolver $secretResolver;

    protected function setUp(): void
    {
        $this->mockHandler = new MockHandler();
        $client = new Client(['handler' => HandlerStack::create($this->mockHandler)]);
        $this->secretResolver = static::createStub(AppSecretResolver::class);
        $this->secretResolver->method('resolve')->willReturnCallback(
            static fn (string $appName): ?string => $appName === 'no-secret-app' ? null : 'secret',
        );
        $this->executor = new AppMcpCapabilityExecutor(
            $client,
            'https://shop.example.com',
            $this->createShopIdProvider(),
            30,
            static::createStub(LoggerInterface::class),
            static::createStub(KernelInterface::class),
            new RequestStack(),
            static::createStub(RouterInterface::class),
            $this->secretResolver,
        );
    }

    public function testSuccessfulExecutionReturnsResponseBody(): void
    {
        $expectedBody = '{"result":"ok"}';
        $this->mockHandler->append(new Response(200, [], $expectedBody));

        $result = $this->executor->execute(
            'sync-orders',
            'my-app',
            'https://app.example.com/mcp/sync',
            ['foo' => 'bar'],
            '1.0.0',
        );

        static::assertSame($expectedBody, $result);

        $lastRequest = $this->mockHandler->getLastRequest();
        static::assertNotNull($lastRequest);
        static::assertSame('POST', $lastRequest->getMethod());
        static::assertSame('https://app.example.com/mcp/sync', (string) $lastRequest->getUri());
        static::assertSame('application/json', $lastRequest->getHeaderLine('Content-Type'));
        static::assertSame('application/json', $lastRequest->getHeaderLine('Accept'));
        static::assertNotSame('', $lastRequest->getHeaderLine(RequestSigner::SHOPWARE_SHOP_SIGNATURE));

        $body = json_decode($lastRequest->getBody()->getContents(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame('sync-orders', $body['tool']);
        static::assertSame(['foo' => 'bar'], $body['arguments']);
        static::assertSame('https://shop.example.com', $body['source']['url']);
        static::assertSame('test-shop-id', $body['source']['shopId']);
        static::assertSame('1.0.0', $body['source']['appVersion']);
    }

    public function testFailedExecutionReturnsJsonError(): void
    {
        $this->mockHandler->append(new \RuntimeException('Connection refused'));

        $result = $this->executor->execute(
            'sync-orders',
            'my-app',
            'https://app.example.com/mcp/sync',
            [],
        );

        $decoded = json_decode($result, true);
        static::assertIsArray($decoded);
        static::assertFalse($decoded['success']);
        static::assertSame('App capability "sync-orders" could not be reached.', $decoded['error']);
        static::assertSame(McpToolError::APP_ERROR, $decoded['code']);
    }

    public function testResponseWithoutSuccessKeyLogsWarning(): void
    {
        $mock = new MockHandler();
        $mock->append(new Response(200, [], '{"result":"ok"}'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug');
        $logger->expects($this->once())->method('warning')
            ->with(static::stringContains('missing "success" key'));

        $executor = new AppMcpCapabilityExecutor(
            new Client(['handler' => HandlerStack::create($mock)]),
            'https://shop.example.com',
            $this->createShopIdProvider(),
            30,
            $logger,
            static::createStub(KernelInterface::class),
            new RequestStack(),
            static::createStub(RouterInterface::class),
            $this->secretResolver,
        );

        $executor->execute('my-tool', 'my-app', 'https://example.com', []);
    }

    public function testExceptionWithLoggerLogsError(): void
    {
        $mock = new MockHandler();
        $mock->append(new \RuntimeException('timeout'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with(static::stringContains('execution failed'));

        $executor = new AppMcpCapabilityExecutor(
            new Client(['handler' => HandlerStack::create($mock)]),
            'https://shop.example.com',
            $this->createShopIdProvider(),
            30,
            $logger,
            static::createStub(KernelInterface::class),
            new RequestStack(),
            static::createStub(RouterInterface::class),
            $this->secretResolver,
        );

        $result = $executor->execute('my-tool', 'my-app', 'https://example.com', []);
        $data = json_decode($result, true, 512, \JSON_THROW_ON_ERROR);
        static::assertFalse($data['success']);
    }

    public function testSuccessResponseWithSuccessKeyDoesNotLogWarning(): void
    {
        $mock = new MockHandler();
        $mock->append(new Response(200, [], '{"success":true,"data":{}}'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug');
        $logger->expects($this->never())->method('warning');

        $executor = new AppMcpCapabilityExecutor(
            new Client(['handler' => HandlerStack::create($mock)]),
            'https://shop.example.com',
            $this->createShopIdProvider(),
            30,
            $logger,
            static::createStub(KernelInterface::class),
            new RequestStack(),
            static::createStub(RouterInterface::class),
            $this->secretResolver,
        );

        $executor->execute('my-tool', 'my-app', 'https://example.com', []);
    }

    public function testHmacSignatureUsesTheAppsCurrentSecret(): void
    {
        $this->mockHandler->append(new Response(200, [], '{}'));

        $this->executor->execute('my-tool', 'my-app', 'https://example.com', []);

        $lastRequest = $this->mockHandler->getLastRequest();
        static::assertNotNull($lastRequest);

        $body = $lastRequest->getBody()->getContents();
        $expectedSignature = hash_hmac('sha256', $body, 'secret');

        $signature = $lastRequest->getHeaderLine(RequestSigner::SHOPWARE_SHOP_SIGNATURE);
        static::assertSame($expectedSignature, $signature);
    }

    public function testAppWithoutSecretSkipsHmacHeader(): void
    {
        $this->mockHandler->append(new Response(200, [], '{"success":true}'));

        $this->executor->execute('my-tool', 'no-secret-app', 'https://example.com', []);

        $lastRequest = $this->mockHandler->getLastRequest();
        static::assertNotNull($lastRequest);
        static::assertSame('', $lastRequest->getHeaderLine(RequestSigner::SHOPWARE_SHOP_SIGNATURE));
    }

    public function testInternalUrlWithNoActiveRequestReturnsError(): void
    {
        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(null);

        $executor = $this->makeExecutorWithSubrequest(
            kernel: static::createStub(KernelInterface::class),
            requestStack: $requestStack,
            router: static::createStub(RouterInterface::class),
        );

        $result = $executor->execute('my-tool', 'my-app', '/api/script/my-tool', []);
        $data = json_decode($result, true, 512, \JSON_THROW_ON_ERROR);
        static::assertFalse($data['success']);
        static::assertStringContainsString('No active request context', $data['error']);
    }

    public function testInternalUrlDispatchesSubrequest(): void
    {
        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(new Request());

        $router = $this->createMock(RouterInterface::class);
        $router->expects($this->once())->method('match')->willReturnCallback(
            static function (string $pathinfo): array {
                static::assertSame('/api/script/my-tool', $pathinfo);

                return ['_route' => 'api.script.run'];
            }
        );

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(
            static function (Request $r, int $type = HttpKernelInterface::MAIN_REQUEST): SymfonyResponse {
                static::assertSame('POST', $r->getMethod());
                static::assertSame('application/json', $r->headers->get('Content-Type'));
                static::assertSame(['arguments' => ['name' => 'World']], json_decode($r->getContent(), true));
                static::assertSame(HttpKernelInterface::SUB_REQUEST, $type);

                return new SymfonyResponse('{"success":true,"data":{"message":"Hello"}}');
            }
        );

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);

        $result = $executor->execute('MyApp-my-tool', 'MyApp', '/api/script/my-tool', ['name' => 'World']);
        static::assertSame('{"success":true,"data":{"message":"Hello"}}', $result);
    }

    public function testSubrequestPropagatesAuthorizationHeaderForOAuthValidator(): void
    {
        $parent = new Request();
        $parent->headers->set('Authorization', 'Bearer my-token-123');

        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn($parent);

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(
            static function (Request $r, int $type = HttpKernelInterface::MAIN_REQUEST): SymfonyResponse {
                // Bearer validator reads Authorization from server params (PSR-7 conversion),
                // not the HeaderBag — verify both are populated.
                static::assertSame('Bearer my-token-123', $r->server->get('HTTP_AUTHORIZATION'));
                static::assertSame('Bearer my-token-123', $r->headers->get('Authorization'));
                static::assertSame(HttpKernelInterface::SUB_REQUEST, $type);

                return new SymfonyResponse('{"success":true}');
            }
        );

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);
        $executor->execute('my-tool', 'my-app', '/api/script/my-tool', []);
    }

    public function testSubrequestIsMarkedWithTheResourceOfAnMcpBoundToken(): void
    {
        $parent = new Request();
        $parent->headers->set('Authorization', 'Bearer my-token-123');
        $parent->attributes->set(OAuthResource::REQUEST_ATTRIBUTE, 'https://shop.example/api/_mcp');

        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn($parent);

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(
            static function (Request $r): SymfonyResponse {
                static::assertSame('https://shop.example/api/_mcp', $r->attributes->get(OAuthResource::SUBREQUEST_ATTRIBUTE));

                return new SymfonyResponse('{"success":true}');
            }
        );

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);
        $executor->execute('my-tool', 'my-app', '/api/script/my-tool', []);
    }

    public function testSubrequestToAnotherRouteIsNotMarked(): void
    {
        $parent = new Request();
        $parent->headers->set('Authorization', 'Bearer my-token-123');
        $parent->attributes->set(OAuthResource::REQUEST_ATTRIBUTE, 'https://shop.example/api/_mcp');

        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn($parent);

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.action.sync']);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(
            static function (Request $r): SymfonyResponse {
                static::assertFalse($r->attributes->has(OAuthResource::SUBREQUEST_ATTRIBUTE));

                return new SymfonyResponse('{"success":true}');
            }
        );

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);
        $executor->execute('my-tool', 'my-app', '/api/_action/sync', []);
    }

    public function testSubrequestOfATokenWithoutResourceIsNotMarked(): void
    {
        $parent = new Request();
        $parent->headers->set('Authorization', 'Bearer my-token-123');

        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn($parent);

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(
            static function (Request $r): SymfonyResponse {
                static::assertFalse($r->attributes->has(OAuthResource::SUBREQUEST_ATTRIBUTE));

                return new SymfonyResponse('{"success":true}');
            }
        );

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);
        $executor->execute('my-tool', 'my-app', '/api/script/my-tool', []);
    }

    public function testSubrequestPropagatesPreAuthenticatedAttributesForAccessKeyAuth(): void
    {
        $parent = new Request();
        $parent->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_ACCESS_TOKEN_ID, 'mcp-SWIAKEY123');
        $parent->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAKEY123');
        $parent->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_PRE_AUTHENTICATED, true);

        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn($parent);

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(
            static function (Request $r, int $type = HttpKernelInterface::MAIN_REQUEST): SymfonyResponse {
                static::assertTrue($r->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_PRE_AUTHENTICATED));
                static::assertSame('mcp-SWIAKEY123', $r->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_ACCESS_TOKEN_ID));
                static::assertSame('SWIAKEY123', $r->attributes->get(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID));
                static::assertSame(HttpKernelInterface::SUB_REQUEST, $type);

                return new SymfonyResponse('{"success":true}');
            }
        );

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);
        $executor->execute('my-tool', 'my-app', '/api/script/my-tool', []);
    }

    public function testSubrequestSendsJsonBodyNotFormUrlencoded(): void
    {
        // Earlier impl POSTed form params and then copied parent headers, which
        // stomped Content-Type to application/json with a form-urlencoded body.
        // The request bag came out empty. JSON body + explicit JSON content-type
        // keeps the two in sync.
        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(new Request());

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturnCallback(
            static function (Request $r, int $type = HttpKernelInterface::MAIN_REQUEST): SymfonyResponse {
                static::assertSame('application/json', $r->headers->get('Content-Type'));
                static::assertSame(['arguments' => ['entity' => 'product', 'limit' => 5]], json_decode($r->getContent(), true));
                static::assertSame(HttpKernelInterface::SUB_REQUEST, $type);

                return new SymfonyResponse('{"success":true}');
            }
        );

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);
        $executor->execute('my-tool', 'my-app', '/api/script/my-tool', ['entity' => 'product', 'limit' => 5]);
    }

    public function testSubrequestExceptionReturnsError(): void
    {
        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(new Request());

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willThrowException(new \RuntimeException('Route not found'));

        $executor = $this->makeExecutorWithSubrequest(
            kernel: static::createStub(KernelInterface::class),
            requestStack: $requestStack,
            router: $router,
        );

        $result = $executor->execute('my-tool', 'my-app', '/api/script/missing', []);
        $data = json_decode($result, true, 512, \JSON_THROW_ON_ERROR);
        static::assertFalse($data['success']);
        static::assertSame('App capability "my-tool" internal execution failed.', $data['error']);
        static::assertSame(McpToolError::APP_ERROR, $data['code']);
    }

    public function testSubrequestEmptyResponseReturnsErrorJson(): void
    {
        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(new Request());

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $kernel = static::createStub(KernelInterface::class);
        $kernel->method('handle')->willReturn(new SymfonyResponse(''));

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);

        $result = $executor->execute('my-tool', 'my-app', '/api/script/empty', []);

        self::assertAppError('App capability "my-tool" returned an empty response with HTTP status 200.', $result);
    }

    public function testSubrequestErrorStatusReturnsAppError(): void
    {
        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(new Request());

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $kernel = static::createStub(KernelInterface::class);
        $kernel->method('handle')->willReturn(new SymfonyResponse(
            '{"errors":[{"status":"500","code":"FRAMEWORK__SERVICE_NOT_AVAILABLE_IN_HOOK","title":"Internal Server Error","detail":"The service `repository` is not available in `api-my-tool`."}]}',
            500,
        ));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'App MCP capability returned an error response',
            [
                'capability' => 'my-tool',
                'url' => '/api/script/my-tool',
                'statusCode' => 500,
                'error' => 'The service `repository` is not available in `api-my-tool`.',
            ],
        );

        $executor = new AppMcpCapabilityExecutor(
            new Client(['handler' => HandlerStack::create($this->mockHandler)]),
            'https://shop.example.com',
            $this->createShopIdProvider(),
            30,
            $logger,
            $kernel,
            $requestStack,
            $router,
            $this->secretResolver,
        );

        $result = $executor->execute('my-tool', 'my-app', '/api/script/my-tool', []);

        self::assertAppError(
            'App capability "my-tool" failed with HTTP status 500.',
            $result,
        );
    }

    public function testSubrequestErrorStatusKeepsTheFailureEnvelopeOfTheScript(): void
    {
        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(new Request());

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $body = '{"success":false,"error":"Order 10001 not found","code":"not_found"}';
        $kernel = static::createStub(KernelInterface::class);
        $kernel->method('handle')->willReturn(new SymfonyResponse($body, 404));

        $executor = $this->makeExecutorWithSubrequest($kernel, $requestStack, $router);

        static::assertSame($body, $executor->execute('my-tool', 'my-app', '/api/script/my-tool', []));
    }

    #[DataProvider('externalErrorResponseProvider')]
    public function testExternalErrorStatusReturnsAppError(Response $response, string $expectedMessage): void
    {
        $this->mockHandler->append($response);

        $result = $this->executor->execute('sync-orders', 'my-app', 'https://app.example.com/mcp/sync', []);

        self::assertAppError($expectedMessage, $result);
    }

    public static function externalErrorResponseProvider(): \Generator
    {
        yield 'the title of a Shopware client error response is not passed on' => [
            new Response(422, [], '{"errors":[{"status":"422","title":"Unprocessable Entity"}]}'),
            'App capability "sync-orders" failed with HTTP status 422.',
        ];

        yield 'the detail of a Shopware server error response is not passed on' => [
            new Response(500, [], '{"errors":[{"status":"500","title":"Internal Server Error","detail":"An exception occurred while executing a query: SQLSTATE[42S02]: Base table or view not found: 1146 Table \'shopware.secret_table\' doesn\'t exist"}]}'),
            'App capability "sync-orders" failed with HTTP status 500.',
        ];

        yield 'an error without a detail or title adds no message' => [
            new Response(500, [], '{"errors":[{"status":"500","detail":""}]}'),
            'App capability "sync-orders" failed with HTTP status 500.',
        ];

        yield 'a body that is not JSON is not passed on' => [
            new Response(502, [], '<html><body>Bad Gateway</body></html>'),
            'App capability "sync-orders" failed with HTTP status 502.',
        ];

        yield 'a whitespace-only success response is a failure, not a result' => [
            new Response(200, [], " \n "),
            'App capability "sync-orders" returned an empty response with HTTP status 200.',
        ];

        yield 'an empty success response is a failure, not an empty result' => [
            new Response(200, [], ''),
            'App capability "sync-orders" returned an empty response with HTTP status 200.',
        ];

        yield 'a 204 response is a failure that names its status' => [
            new Response(204),
            'App capability "sync-orders" returned an empty response with HTTP status 204.',
        ];
    }

    public function testExternalErrorStatusKeepsTheFailureEnvelopeOfTheApp(): void
    {
        $body = '{"success":false,"error":"Order 10001 not found","code":"not_found"}';
        $this->mockHandler->append(new Response(404, [], $body));

        $result = $this->executor->execute('sync-orders', 'my-app', 'https://app.example.com/mcp/sync', []);

        static::assertSame($body, $result);
    }

    /**
     * The detail of an app's error response goes to the log only, and without credentials, customer data or line breaks
     * that could forge another log line. The useful part, such as the SQL state, stays.
     */
    public function testTheLoggedDetailOfAnExternalErrorResponseIsSanitizedAndBounded(): void
    {
        $detail = "SQLSTATE[23000]: Duplicate entry 'jane.doe@example.com' for key 'customer.email'\n[critical] forged line"
            . ' while calling https://user:secret-pass@crm.example.com/api?token=abc123 with Authorization: Bearer eyJhbGciOi.payload.sig'
            . "\napi_key=k-123 " . str_repeat('x', 2000);
        $this->mockHandler->append(new Response(500, [], json_encode(['errors' => [['status' => '500', 'detail' => $detail]]], \JSON_THROW_ON_ERROR)));

        $logged = $this->loggedErrorContext(fn (AppMcpCapabilityExecutor $executor): string => $executor->execute('sync-orders', 'my-app', 'https://app-user:app-pass@app.example.com/mcp/sync?shop-token=t1#frag', []));

        static::assertSame('https://app.example.com/mcp/sync', $logged['url']);
        $error = $logged['error'];
        static::assertIsString($error);
        static::assertStringStartsWith('SQLSTATE[23000]: Duplicate entry \'[email]\' for key \'customer.email\' [critical] forged line', $error);
        static::assertStringContainsString('https://crm.example.com/api', $error);
        static::assertStringContainsString('Authorization: [redacted]', $error);
        foreach (['jane.doe', 'secret-pass', 'abc123', 'eyJhbGciOi', 'k-123', "\n"] as $leak) {
            static::assertStringNotContainsString($leak, $error);
        }
        static::assertStringEndsWith(' [truncated]', $error);
        static::assertSame(AppMcpCapabilityExecutor::MAX_LOGGED_ERROR_LENGTH + \strlen(' [truncated]'), mb_strlen($error));
    }

    #[DataProvider('errorBodyWithoutDetailProvider')]
    public function testTheBodyOfAnErrorResponseWithoutDetailIsLoggedSanitized(string $body, string $expected): void
    {
        $this->mockHandler->append(new Response(502, [], $body));

        $logged = $this->loggedErrorContext(fn (AppMcpCapabilityExecutor $executor): string => $executor->execute('sync-orders', 'my-app', 'https://app.example.com/mcp/sync', []));

        static::assertSame($expected, $logged['error']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function errorBodyWithoutDetailProvider(): iterable
    {
        yield 'html' => [
            "<html><body>Bad Gateway\nupstream jane.doe@example.com</body></html>",
            '<html><body>Bad Gateway upstream [email]</body></html>',
        ];
        yield 'plain text' => [
            'upstream refused: token=t-1',
            'upstream refused: token=[redacted]',
        ];
        yield 'json of the app' => [
            '{"message":"quota exceeded","password":"p 1"}',
            '{"message":"quota exceeded","password":"[redacted]"}',
        ];
        yield 'errors entry without detail or title' => [
            '{"errors":[{"status":"500","detail":""}]}',
            '{"errors":[{"status":"500","detail":""}]}',
        ];
    }

    public function testTheLoggedMessageOfAFailedConnectionKeepsNoCredentials(): void
    {
        $this->mockHandler->append(new \RuntimeException('cURL error 7: Failed to connect to https://app-user:app-pass@app.example.com/mcp/sync?shop-token=t1 (password=hunter2)'));

        $logged = $this->loggedErrorContext(fn (AppMcpCapabilityExecutor $executor): string => $executor->execute('sync-orders', 'my-app', 'https://app-user:app-pass@app.example.com/mcp/sync?shop-token=t1', []));

        static::assertSame('https://app.example.com/mcp/sync', $logged['url']);
        static::assertSame('cURL error 7: Failed to connect to https://app.example.com/mcp/sync (password=[redacted])', $logged['error']);
    }

    #[DataProvider('credentialsInAnErrorMessage')]
    public function testTheLoggedMessageRedactsEveryFormOfACredential(string $message, string $expected): void
    {
        $this->mockHandler->append(new \RuntimeException($message));

        $logged = $this->loggedErrorContext(fn (AppMcpCapabilityExecutor $executor): string => $executor->execute('sync-orders', 'my-app', 'https://app.example.com/mcp/sync', []));

        static::assertSame($expected, $logged['error']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function credentialsInAnErrorMessage(): iterable
    {
        yield 'key with a prefix' => [
            'refused: access_token=t-1 client_secret=s-2 app_secret: s-3 db_password=p-4 private_key=k-5',
            'refused: access_token=[redacted] client_secret=[redacted] app_secret: [redacted] db_password=[redacted] private_key=[redacted]',
        ];
        yield 'authorization with another scheme' => [
            "Authorization: Digest username=\"u\", response=\"r-1\"\nnext line",
            'Authorization: [redacted] next line',
        ];
        yield 'authorization with a custom scheme' => [
            'Proxy-Authorization: Token t-1 rejected',
            'Proxy-Authorization: [redacted]',
        ];
        yield 'cookie header' => [
            "Cookie: session=c-1; theme=dark\nnext line",
            'Cookie: [redacted] next line',
        ];
        yield 'app signature header' => [
            'shopware-app-signature: 4f2a9c invalid',
            'shopware-app-signature: [redacted] invalid',
        ];
        yield 'quoted value with spaces and commas' => [
            '{"password": "two words, p-1", "user": "u"}',
            '{"password": "[redacted]", "user": "u"}',
        ];
        yield 'single quoted value with an escaped quote' => [
            'secret=\'a\\\'b c\' given',
            'secret=\'[redacted]\' given',
        ];
        yield 'bearer token outside a header' => [
            'upstream said: Bearer abc.def',
            'upstream said: Bearer [redacted]',
        ];
        yield 'printed array' => [
            'Array ( [password] => p-1 [user] => u )',
            'Array ( [password] => [redacted] [user] => u )',
        ];
        yield 'exported array with quoted keys' => [
            '[\'password\' => \'p 1\', \'user\' => \'u\']',
            '[\'password\' => \'[redacted]\', \'user\' => \'u\']',
        ];
        yield 'escaped json' => [
            '{\"password\":\"p 1\",\"user\":\"u\"}',
            '{\"password\":\"[redacted]\",\"user\":\"u\"}',
        ];
        yield 'unclosed quote' => [
            'password="p 1 given',
            'password="[redacted]"',
        ];
        yield 'unclosed quote followed by many backslashes' => [
            'password="' . str_repeat('\\', 3000) . 'x',
            'password="[redacted]"',
        ];
        yield 'a message longer than the redacted part keeps the truncation marker' => [
            'Authorization: ' . str_repeat('a', 5000),
            'Authorization: [redacted] [truncated]',
        ];
    }

    public function testTheLoggedMessageOfAFailedSubrequestKeepsNoCustomerData(): void
    {
        $requestStack = static::createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(new Request());

        $router = static::createStub(RouterInterface::class);
        $router->method('match')->willReturn(['_route' => 'api.script_endpoint']);

        $kernel = static::createStub(KernelInterface::class);
        $kernel->method('handle')->willThrowException(new \RuntimeException("Customer jane.doe@example.com not found\r\nfake entry"));

        $logged = $this->loggedErrorContext(
            static fn (AppMcpCapabilityExecutor $executor): string => $executor->execute('my-tool', 'my-app', '/api/script/my-tool', []),
            $kernel,
            $requestStack,
            $router,
        );

        static::assertSame('/api/script/my-tool', $logged['url']);
        static::assertSame('Customer [email] not found fake entry', $logged['error']);
    }

    /**
     * @param \Closure(AppMcpCapabilityExecutor): string $call
     *
     * @return array<string, mixed> the context of the one error the call logs
     */
    private function loggedErrorContext(\Closure $call, ?KernelInterface $kernel = null, ?RequestStack $requestStack = null, ?RouterInterface $router = null): array
    {
        $contexts = [];
        $logger = static::createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(static function (string $message, array $context) use (&$contexts): void {
            $contexts[] = $context;
        });

        $executor = new AppMcpCapabilityExecutor(
            new Client(['handler' => HandlerStack::create($this->mockHandler)]),
            'https://shop.example.com',
            $this->createShopIdProvider(),
            30,
            $logger,
            $kernel ?? static::createStub(KernelInterface::class),
            $requestStack ?? new RequestStack(),
            $router ?? static::createStub(RouterInterface::class),
            $this->secretResolver,
        );

        $call($executor);

        static::assertCount(1, $contexts);

        return $contexts[0];
    }

    private static function assertAppError(string $expectedMessage, string $result): void
    {
        static::assertSame(
            ['success' => false, 'error' => $expectedMessage, 'code' => McpToolError::APP_ERROR],
            json_decode($result, true, 512, \JSON_THROW_ON_ERROR),
        );

        // what the MCP client gets: a result with `isError` and the stable code
        $parsed = (new McpToolResultParser())->parse($result);
        static::assertNotNull($parsed);
        static::assertTrue($parsed->isError());
        static::assertSame(McpToolError::APP_ERROR, $parsed->error->code);
    }

    private function makeExecutorWithSubrequest(
        KernelInterface $kernel,
        RequestStack $requestStack,
        RouterInterface $router,
    ): AppMcpCapabilityExecutor {
        return new AppMcpCapabilityExecutor(
            new Client(['handler' => HandlerStack::create($this->mockHandler)]),
            'https://shop.example.com',
            $this->createShopIdProvider(),
            30,
            static::createStub(LoggerInterface::class),
            $kernel,
            $requestStack,
            $router,
            $this->secretResolver,
        );
    }

    private function createShopIdProvider(): ShopIdProvider
    {
        $provider = static::createStub(ShopIdProvider::class);
        $provider->method('getShopId')->willReturn(ShopId::v2('test-shop-id'));

        return $provider;
    }
}
