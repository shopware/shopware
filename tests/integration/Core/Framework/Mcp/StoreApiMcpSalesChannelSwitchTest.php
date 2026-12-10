<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Server\Stateless\RequestMeta;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Controller\StoreApiMcpServerController;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * @internal
 *
 * @see https://github.com/shopware/shopware/issues/24080
 */
#[Package('framework')]
class StoreApiMcpSalesChannelSwitchTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;
    use StoreApiMcpTestBehaviour;

    private const ENDPOINT = '/store-api/_mcp';

    protected function tearDown(): void
    {
        // The value for all sales channels would stay in the cached config after the rollback.
        static::getContainer()->get(SystemConfigService::class)->delete(StoreApiMcpServerController::CONFIG_KEY_ENABLED);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, mixed>|null}>
     */
    public static function requestProvider(): iterable
    {
        $sessionHeader = ['HTTP_MCP_SESSION_ID' => Uuid::v4()->toRfc4122()];

        yield 'initialize' => [Request::METHOD_POST, [], self::rpcBody('initialize', [
            'protocolVersion' => ProtocolVersion::V2025_06_18->value,
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'store-api-mcp-switch-test', 'version' => '1.0'],
        ])];
        yield 'tools/list' => [Request::METHOD_POST, $sessionHeader, self::rpcBody('tools/list')];
        yield 'tools/call' => [Request::METHOD_POST, $sessionHeader, self::rpcBody('tools/call', ['name' => 'shopware-tool-search', 'arguments' => ['query' => 'context']])];
        yield 'server/discover' => [Request::METHOD_POST, [
            'HTTP_MCP_PROTOCOL_VERSION' => ProtocolVersion::V2026_07_28->value,
            'HTTP_MCP_METHOD' => 'server/discover',
        ], self::rpcBody('server/discover', ['_meta' => [
            RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value,
            RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
            RequestMeta::CLIENT_INFO => ['name' => 'store-api-mcp-switch-test', 'version' => '1.0'],
        ]])];
        yield 'DELETE' => [Request::METHOD_DELETE, $sessionHeader, null];
    }

    /**
     * @param array<string, string> $server
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('requestProvider')]
    public function testSalesChannelWithoutAnyValueIsNotFound(string $method, array $server, ?array $body): void
    {
        $browser = $this->createSalesChannelBrowser();

        $this->request($browser, $method, $server, $body);

        $this->assertSwitchedOff($browser);
    }

    /**
     * @param array<string, string> $server
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('requestProvider')]
    public function testSalesChannelSwitchedOffIsNotFoundAlthoughAllSalesChannelsAreSwitchedOn(string $method, array $server, ?array $body): void
    {
        $browser = $this->createSalesChannelBrowser();
        static::getContainer()->get(SystemConfigService::class)->set(StoreApiMcpServerController::CONFIG_KEY_ENABLED, true);
        $this->switchStoreApiMcp($browser, false);

        $this->request($browser, $method, $server, $body);

        $this->assertSwitchedOff($browser);
    }

    public function testSalesChannelSwitchedOnAnswersAsBefore(): void
    {
        $browser = $this->createStoreApiMcpBrowser();

        $this->assertInitializeOpensASession($browser);
    }

    public function testSalesChannelWithoutOwnValueUsesTheValueForAllSalesChannels(): void
    {
        $browser = $this->createSalesChannelBrowser();
        static::getContainer()->get(SystemConfigService::class)->set(StoreApiMcpServerController::CONFIG_KEY_ENABLED, true);

        $this->assertInitializeOpensASession($browser);
    }

    private function assertInitializeOpensASession(KernelBrowser $browser): void
    {
        [, $server, $body] = iterator_to_array(self::requestProvider())['initialize'];
        $this->request($browser, Request::METHOD_POST, $server, $body);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertNotSame('', (string) $response->headers->get(PlatformRequest::HEADER_MCP_SESSION_ID));
    }

    private function assertSwitchedOff(KernelBrowser $browser): void
    {
        $response = $browser->getResponse();
        $content = (string) $response->getContent();

        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), $content);
        static::assertFalse($response->headers->has(PlatformRequest::HEADER_MCP_SESSION_ID), 'a switched off sales channel must not get a session');

        $error = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($error);
        static::assertSame('2.0', $error['jsonrpc'] ?? null);
        static::assertSame('MCP__STORE_API_DISABLED', $error['error']['data']['errorCode'] ?? null, $content);
    }

    /**
     * @param array<string, string> $server
     * @param array<string, mixed>|null $body
     */
    private function request(KernelBrowser $browser, string $method, array $server, ?array $body): void
    {
        $browser->request(
            $method,
            self::ENDPOINT,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', ...$server],
            $body === null ? null : json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private static function rpcBody(string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params === [] ? new \stdClass() : $params, 'id' => 1];
    }
}
