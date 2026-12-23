<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Registry;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Tool;
use Mcp\Server\Builder;
use Mcp\Server\Stateless\RequestMeta;
use Mcp\Server\Stateless\StatelessProtocol;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Notification\McpListVersions;
use Shopware\Core\Framework\Mcp\Notification\McpListVersionsNotificationBus;
use Shopware\Core\Framework\Mcp\RateLimit\McpListenStreamLimiter;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Kernel;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\PhpProcess;

/**
 * List changes on the stateless era, end to end, with the servers the container wires for
 * `shopware.mcp.protocol_era: auto`: the Admin API server gets the list version bus, the Store API server none.
 *
 * It boots a kernel of its own to shorten the stream lifetime of the Admin API server. It runs without a
 * database transaction on purpose: the bump comes from another PHP process and must be committed to be seen.
 * The list versions are restored afterwards.
 *
 * What this cannot cover is a real PHP-FPM worker behind a web server; see "List change notifications" in
 * `src/Core/Framework/Mcp/AGENTS.md` for the manual check.
 *
 * @internal
 */
#[Package('framework')]
class McpListenStreamTest extends TestCase
{
    use AdminApiTestBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;
    use StoreApiMcpTestBehaviour;

    /**
     * Shorter than the production lifetime, so the test does not hold a stream for 25 seconds.
     */
    private const LIFETIME = 4.0;

    /**
     * Seconds after the stream opened when the other process bumps the tools version.
     */
    private const BUMP_AFTER = 1.0;

    private static ?Kernel $listenKernel = null;

    public static function tearDownAfterClass(): void
    {
        self::$listenKernel?->shutdown();
        self::$listenKernel = null;
    }

    protected function setUp(): void
    {
        if (self::$listenKernel !== null) {
            return;
        }

        $kernel = KernelLifecycleManager::createKernel();
        $kernel->boot();

        // Nothing has built the Admin API server yet, so it is built with this lifetime. The rest is the wiring
        // of `auto`, the default era: the list version bus for the Admin API server, none for the Store API server.
        $container = $kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);
        $builder = $container->get('mcp.server.admin.builder');
        \assert($builder instanceof Builder);
        $builder->setSubscriptionLifetime(self::LIFETIME);

        self::$listenKernel = $kernel;
    }

    protected function tearDown(): void
    {
        if ($this->salesChannelIds === []) {
            return;
        }

        static::getContainer()->get('sales_channel.repository')->delete(
            array_map(static fn (string $id): array => ['id' => $id], $this->salesChannelIds),
            Context::createDefaultContext()
        );
        $this->salesChannelIds = [];
    }

    public function testOnlyTheServerWithTheBusAnnouncesListChangedOnDiscover(): void
    {
        $admin = $this->extractCapabilities((string) $this->getListenKernel()->handle($this->createAdminRequest('server/discover'))->getContent());
        static::assertTrue($admin['tools']['listChanged'] ?? null);
        static::assertTrue($admin['prompts']['listChanged'] ?? null);

        $browser = $this->createStoreApiMcpBrowser(self::$listenKernel);
        $browser->request('POST', '/store-api/_mcp', [], [], $this->buildStatelessServerParameters('server/discover'), (string) json_encode($this->buildRequestBody('server/discover')));
        $store = $this->extractCapabilities($browser->getInternalResponse()->getContent());
        static::assertArrayHasKey('tools', $store);
        static::assertIsArray($store['tools']);
        static::assertArrayNotHasKey('listChanged', $store['tools']);
    }

    /**
     * The loaders fill the Admin API registry on every server build, so on FPM on every request. That is no list
     * change: if it reached the bus, every request would bump `mcp_list_version` and every stream would be told
     * the lists changed. The shared kernel has built its server long before, so this boots a kernel of its own.
     */
    public function testBuildingTheAdminServerDoesNotMoveTheListVersions(): void
    {
        $kernel = KernelLifecycleManager::createKernel();
        $kernel->boot();

        $container = $kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);
        $connection = $container->get(Connection::class);
        $saved = $connection->fetchAllAssociative('SELECT * FROM `mcp_list_version`');
        $versions = static fn (): array => $connection->fetchAllKeyValue('SELECT `list`, `version` FROM `mcp_list_version`');

        try {
            $before = $versions();

            $container->get('mcp.server.admin');
            $registry = $container->get('mcp.server.admin.registry');
            static::assertInstanceOf(Registry::class, $registry);
            static::assertNotSame([], $registry->getTools()->references, 'the build must have filled the registry');

            static::assertSame($before, $versions(), 'filling the registry while the server is built is no list change');

            // A registration after the build is a change, so the bus is wired and the assertion above can fail.
            $registry->registerTool(new Tool('mcp-listen-stream-test-tool', null, ['type' => 'object', 'properties' => []], null, null), static fn (): string => '');
            static::assertNotSame($before, $versions());
        } finally {
            $connection->executeStatement('DELETE FROM `mcp_list_version`');
            foreach ($saved as $row) {
                $connection->insert('mcp_list_version', $row);
            }
            $kernel->shutdown();
        }
    }

    public function testABumpFromAnotherProcessReachesAnOpenListenStream(): void
    {
        $connection = $this->getListenContainer()->get(Connection::class);
        $saved = $connection->fetchAllAssociative('SELECT * FROM `mcp_list_version`');

        $bumper = $this->bumpInAnotherProcess($connection);

        try {
            $response = $this->getListenKernel()->handle($this->createAdminRequest('subscriptions/listen', [
                'notifications' => ['toolsListChanged' => true, 'promptsListChanged' => true],
            ]));
            static::assertInstanceOf(StreamedResponse::class, $response, 'a listen stream must be streamed, not buffered');
            static::assertSame('no', $response->headers->get('X-Accel-Buffering'));

            $frames = $this->sendAndTimeFrames($response, $bumper->start(...));
            $bumper->wait();
            static::assertTrue($bumper->isSuccessful(), $bumper->getErrorOutput());
            $bumpedAt = (float) trim($bumper->getOutput());
        } finally {
            $connection->executeStatement('DELETE FROM `mcp_list_version`');
            foreach ($saved as $row) {
                $connection->insert('mcp_list_version', $row);
            }
        }

        $ack = $this->findFirstFrameWith($frames, StatelessProtocol::ACKNOWLEDGED_NOTIFICATION);
        static::assertLessThan($frames[0][0] + 1.0, $ack[0], 'the acknowledgement must be flushed right away, not when the stream ends');

        $toolsChanged = $this->findFirstFrameWith($frames, 'notifications/tools/list_changed');
        static::assertStringContainsString(RequestMeta::SUBSCRIPTION_ID, $toolsChanged[1]);
        static::assertGreaterThanOrEqual($bumpedAt, $toolsChanged[0]);
        static::assertLessThan(
            $bumpedAt + McpListVersionsNotificationBus::CACHE_TTL + 0.75,
            $toolsChanged[0],
            'the bump must reach the stream within the cache lifetime plus one poll',
        );
        static::assertNull($this->findFirstFrameWith($frames, 'notifications/prompts/list_changed', required: false), 'only the bumped list is announced');

        static::assertStringContainsString('"resultType":"complete"', end($frames)[1], 'the stream ends gracefully after its lifetime');
    }

    public function testAStreamOverThePerPrincipalCapIsRefusedUntilAnotherOneEnds(): void
    {
        $cap = $this->getListenContainer()->getParameter('shopware.mcp.listen_streams_per_principal');
        static::assertIsInt($cap);
        $client = $this->createClient(self::$listenKernel);
        $listen = fn (): Request => $this->createAdminRequest('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], $client);

        $open = [];
        for ($i = 0; $i < $cap; ++$i) {
            $open[] = $response = $this->getListenKernel()->handle($listen());
            static::assertInstanceOf(StreamedResponse::class, $response, 'a stream within the cap must open');
        }

        $refused = $this->getListenKernel()->handle($listen());
        static::assertNotInstanceOf(StreamedResponse::class, $refused, 'a stream over the cap must not open');
        static::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $refused->getStatusCode());
        static::assertSame((string) McpListenStreamLimiter::RETRY_AFTER, $refused->headers->get('Retry-After'));
        static::assertStringContainsString('"code":-32000', (string) $refused->getContent());

        $closed = array_shift($open);
        static::assertInstanceOf(StreamedResponse::class, $closed);
        $frames = $this->sendAndTimeFrames($closed, static function (): void {});
        static::assertStringContainsString('"resultType":"complete"', end($frames)[1], 'the stream ends after its lifetime');

        $reopened = $this->getListenKernel()->handle($listen());
        static::assertInstanceOf(StreamedResponse::class, $reopened, 'a closed stream must free its slot');
        static::assertCount($cap - 1, $open);
    }

    #[Depends('testOnlyTheServerWithTheBusAnnouncesListChangedOnDiscover')]
    public function testTheClassLeavesNoStorefrontSalesChannelBehind(): void
    {
        $leaked = $this->getListenContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT LOWER(HEX(`sales_channel_id`)) FROM `sales_channel_domain` WHERE `url` = :url',
            ['url' => 'http://localhost']
        );

        static::assertSame([], $leaked, 'a sales channel with the domain http://localhost was committed and never removed');
    }

    /**
     * Runs the bump the way the CLI does it (`app:install`, `plugin:install`): in another PHP process, through
     * the same statement as McpListVersions::bump(). Prints the time it committed.
     */
    private function bumpInAnotherProcess(Connection $connection): PhpProcess
    {
        $params = $connection->getParams();
        $dsn = \sprintf('mysql:host=%s;port=%d;dbname=%s', $params['host'] ?? '127.0.0.1', $params['port'] ?? 3306, $params['dbname'] ?? '');

        return new PhpProcess(\sprintf(
            '<?php usleep(%d); $pdo = new PDO(%s, %s, %s); $pdo->exec("INSERT INTO `mcp_list_version` (`list`, `version`, `updated_at`) VALUES (\'tools\', 1, NOW(3)) ON DUPLICATE KEY UPDATE `version` = `version` + 1, `updated_at` = NOW(3)"); echo microtime(true);',
            (int) (self::BUMP_AFTER * 1_000_000),
            var_export($dsn, true),
            var_export($params['user'] ?? 'root', true),
            var_export($params['password'] ?? '', true),
        ));
    }

    /**
     * Sends the stream the way PHP-FPM would and records when each frame leaves PHP's output buffer.
     *
     * @return non-empty-list<array{float, string}>
     */
    private function sendAndTimeFrames(StreamedResponse $response, callable $onOpen): array
    {
        $frames = [[microtime(true), '']];
        $onOpen();

        ob_start(static function (string $chunk) use (&$frames): string {
            if ($chunk !== '') {
                $frames[] = [microtime(true), $chunk];
            }

            return '';
        }, 1);

        try {
            $response->sendContent();
        } finally {
            ob_end_clean();
        }

        return $frames;
    }

    /**
     * @param list<array{float, string}> $frames
     *
     * @return ($required is true ? array{float, string} : array{float, string}|null)
     */
    private function findFirstFrameWith(array $frames, string $method, bool $required = true): ?array
    {
        foreach ($frames as $frame) {
            if (str_contains($frame[1], '"method":"' . $method . '"')) {
                return $frame;
            }
        }

        if ($required) {
            static::fail(\sprintf('No frame with %s in: %s', $method, implode('', array_column($frames, 1))));
        }

        return null;
    }

    /**
     * @param array<string, mixed> $params
     * @param KernelBrowser|null $browser the authenticated client, by default a new one with a new user
     */
    private function createAdminRequest(string $method, array $params = [], ?KernelBrowser $browser = null): Request
    {
        $browser ??= $this->createClient(self::$listenKernel);

        $server = $this->buildStatelessServerParameters($method) + [
            'HTTP_AUTHORIZATION' => (string) $browser->getServerParameter('HTTP_Authorization'),
        ];
        $server[PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT] = $browser->getServerParameter(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT);

        return Request::create('http://localhost/api/_mcp', 'POST', [], [], [], $server, (string) json_encode($this->buildRequestBody($method, $params)));
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCapabilities(string $content): array
    {
        $body = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body['result']['capabilities'] ?? null, $content);

        return $body['result']['capabilities'];
    }

    /**
     * @return array<string, string>
     */
    private function buildStatelessServerParameters(string $method): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => ProtocolVersion::V2026_07_28->value,
            'HTTP_MCP_METHOD' => $method,
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function buildRequestBody(string $method, array $params = []): array
    {
        $params['_meta'] = [
            RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value,
            RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
            RequestMeta::CLIENT_INFO => ['name' => 'mcp-listen-stream-test', 'version' => '1.0'],
        ];

        return ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1];
    }

    private function getListenKernel(): Kernel
    {
        \assert(self::$listenKernel !== null);

        return self::$listenKernel;
    }

    private function getListenContainer(): ContainerInterface
    {
        $container = $this->getListenKernel()->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);

        return $container;
    }
}
