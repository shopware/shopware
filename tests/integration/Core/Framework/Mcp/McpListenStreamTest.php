<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Registry;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server;
use Mcp\Server\Builder;
use Mcp\Server\Stateless\RequestMeta;
use Mcp\Server\Stateless\StatelessProtocol;
use Mcp\Server\Subscription\NotificationBusInterface;
use Mcp\Server\Subscription\PublishingEventDispatcher;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistFilter;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Controller\McpServerController;
use Shopware\Core\Framework\Mcp\Controller\StoreApiMcpServerController;
use Shopware\Core\Framework\Mcp\Http\McpHttpTransportFactory;
use Shopware\Core\Framework\Mcp\Notification\McpListChangedNotifier;
use Shopware\Core\Framework\Mcp\Notification\McpListVersions;
use Shopware\Core\Framework\Mcp\Notification\McpListVersionsNotificationBus;
use Shopware\Core\Framework\Mcp\RateLimit\McpRateLimiter;
use Shopware\Core\Framework\Mcp\Session\McpSessionIdValidator;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Kernel;
use Shopware\Core\PlatformRequest;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpProcess;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * List changes on the stateless era, end to end: the Admin API server gets the list version bus the way
 * `shopware.mcp.protocol_era.admin: auto` wires it, the Store API server gets none.
 *
 * Like {@see McpDualEraConformanceTest}, this boots a kernel of its own to swap servers with both protocol legs
 * into the controllers. It runs without a database transaction on purpose: the bump comes from another PHP
 * process and must be committed to be seen. The list versions are restored afterwards.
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

    /**
     * Shorter than the production lifetime, so the test does not hold a stream for 25 seconds.
     */
    private const LIFETIME = 4.0;

    /**
     * Seconds after the stream opened when the other process bumps the tools version.
     */
    private const BUMP_AFTER = 1.0;

    /**
     * Seconds the bump of the other process waits for a row or metadata lock before it fails.
     */
    private const BUMP_LOCK_WAIT_TIMEOUT = 10;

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

        $container = $kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);
        self::installServers($container);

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
        $admin = self::capabilities((string) self::kernel()->handle($this->adminRequest('server/discover'))->getContent());
        static::assertTrue($admin['tools']['listChanged'] ?? null, (string) json_encode($admin));
        static::assertTrue($admin['prompts']['listChanged'] ?? null, (string) json_encode($admin));

        $browser = $this->createSalesChannelBrowser(self::$listenKernel);
        $browser->request('POST', '/store-api/_mcp', [], [], self::statelessServer('server/discover'), (string) json_encode(self::body('server/discover')));
        $store = self::capabilities($browser->getInternalResponse()->getContent());
        static::assertArrayNotHasKey('listChanged', $store['tools'] ?? [], (string) json_encode($store));
    }

    public function testABumpFromAnotherProcessReachesAnOpenListenStream(): void
    {
        $connection = $this->container()->get(Connection::class);
        $saved = $connection->fetchAllAssociative('SELECT * FROM `mcp_list_version`');

        $bumper = $this->bumpInAnotherProcess($connection);

        try {
            $response = self::kernel()->handle($this->adminRequest('subscriptions/listen', [
                'notifications' => ['toolsListChanged' => true, 'promptsListChanged' => true],
            ]));
            static::assertInstanceOf(StreamedResponse::class, $response, 'a listen stream must be streamed, not buffered');
            static::assertSame('no', $response->headers->get('X-Accel-Buffering'));

            $frames = self::sendAndTimeFrames($response, $bumper->start(...));

            // the bump is due long before the stream ends, a bump still running waits for a lock
            $locks = $bumper->isRunning() ? self::lockDiagnostics($connection) : '';

            try {
                $bumper->wait();
            } catch (ProcessTimedOutException $e) {
                static::fail($e->getMessage() . \PHP_EOL . $locks);
            }

            static::assertTrue($bumper->isSuccessful(), $bumper->getOutput() . $bumper->getErrorOutput() . \PHP_EOL . $locks);
            $bumpedAt = (float) trim($bumper->getOutput());
        } finally {
            $connection->executeStatement('DELETE FROM `mcp_list_version`');
            foreach ($saved as $row) {
                $connection->insert('mcp_list_version', $row);
            }
        }

        $ack = self::firstFrameWith($frames, StatelessProtocol::ACKNOWLEDGED_NOTIFICATION);
        static::assertLessThan($frames[0][0] + 1.0, $ack[0], 'the acknowledgement must be flushed right away, not when the stream ends');

        $toolsChanged = self::firstFrameWith($frames, 'notifications/tools/list_changed');
        static::assertStringContainsString(RequestMeta::SUBSCRIPTION_ID, $toolsChanged[1]);
        static::assertGreaterThanOrEqual($bumpedAt, $toolsChanged[0]);
        static::assertLessThan(
            $bumpedAt + McpListVersionsNotificationBus::CACHE_TTL + 0.75,
            $toolsChanged[0],
            'the bump must reach the stream within the cache lifetime plus one poll',
        );
        static::assertNull(self::firstFrameWith($frames, 'notifications/prompts/list_changed', required: false), 'only the bumped list is announced');

        static::assertStringContainsString('"resultType":"complete"', end($frames)[1], 'the stream ends gracefully after its lifetime');
    }

    #[Depends('testOnlyTheServerWithTheBusAnnouncesListChangedOnDiscover')]
    public function testTheClassLeavesNoStorefrontSalesChannelBehind(): void
    {
        $leaked = $this->container()->get(Connection::class)->fetchFirstColumn(
            'SELECT LOWER(HEX(`sales_channel_id`)) FROM `sales_channel_domain` WHERE `url` = :url',
            ['url' => 'http://localhost']
        );

        static::assertSame([], $leaked, 'a sales channel with the domain http://localhost was committed and never removed');
    }

    private static function installServers(ContainerInterface $container): void
    {
        $listVersions = $container->get(McpListVersions::class);
        $cache = $container->get('cache.app');
        \assert($listVersions instanceof McpListVersions && $cache instanceof CacheInterface);

        $container->set(McpServerController::class, new McpServerController(
            self::server($container, 'mcp.server.admin.builder', new McpListVersionsNotificationBus($listVersions, $cache, new NullLogger())),
            $container->get(McpHttpTransportFactory::class),
            $container->get(McpRateLimiter::class),
            $container->get(McpSessionIdValidator::class),
            $container->get(McpAllowlistProvider::class),
            $container->get(LoggerInterface::class),
            $container->get(McpAllowlistFilter::class),
            $container->get(McpListChangedNotifier::class),
        ));

        $storeNotifier = $container->get('mcp.store_api.list_changed_notifier');
        \assert($storeNotifier instanceof McpListChangedNotifier);

        $container->set(StoreApiMcpServerController::class, new StoreApiMcpServerController(
            self::server($container, 'mcp.server.store_api.builder', null),
            $container->get(McpHttpTransportFactory::class),
            $container->get(McpRateLimiter::class),
            $container->get(McpSessionIdValidator::class),
            $container->get(LoggerInterface::class),
            $storeNotifier,
        ));
    }

    /**
     * Wires the bus like McpServerBuilderCompilerPass does on `auto`: on the builder, and as the publishing
     * dispatcher of the registry, which the SDK requires before it announces `listChanged`. The capabilities
     * the container's builder states are those of `legacy`, so they are stated again with `listChanged`. A
     * clone, so the builder of the container stays as it is.
     */
    private static function server(ContainerInterface $container, string $builderId, ?NotificationBusInterface $bus): Server
    {
        $builder = $container->get($builderId);
        \assert($builder instanceof Builder);
        $builder = (clone $builder)->setModernVersions([ProtocolVersion::V2026_07_28]);

        if ($bus !== null) {
            $builder
                ->setRegistry(new Registry(new PublishingEventDispatcher($bus), new NullLogger()))
                ->setNotificationBus($bus)
                ->setSubscriptionLifetime(self::LIFETIME)
                ->setCapabilities(new ServerCapabilities(
                    toolsListChanged: true,
                    resourcesListChanged: true,
                    promptsListChanged: true,
                    logging: true,
                    completions: true,
                ));
        }

        return $builder->build();
    }

    /**
     * Runs the bump the way the CLI does it (`app:install`, `plugin:install`): in another PHP process, through
     * the same statement as McpListVersions::bump(). Prints the time it committed.
     *
     * The short lock wait timeouts make a blocked bump fail with the MySQL error, before the process timeout,
     * so the test reports which lock it waited for instead of a bare process timeout.
     */
    private function bumpInAnotherProcess(Connection $connection): PhpProcess
    {
        $params = $connection->getParams();
        $dsn = \sprintf('mysql:host=%s;port=%d;dbname=%s', $params['host'] ?? '127.0.0.1', $params['port'] ?? 3306, $params['dbname'] ?? '');

        $process = new PhpProcess(\sprintf(
            '<?php try { usleep(%1$d); $pdo = new PDO(%3$s, %4$s, %5$s); $pdo->exec("SET SESSION innodb_lock_wait_timeout = %2$d, lock_wait_timeout = %2$d"); $pdo->exec("INSERT INTO `mcp_list_version` (`list`, `version`, `updated_at`) VALUES (\'tools\', 1, NOW(3)) ON DUPLICATE KEY UPDATE `version` = `version` + 1, `updated_at` = NOW(3)"); echo microtime(true); } catch (\Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(1); }',
            (int) (self::BUMP_AFTER * 1_000_000),
            self::BUMP_LOCK_WAIT_TIMEOUT,
            var_export($dsn, true),
            var_export($params['user'] ?? 'root', true),
            var_export($params['password'] ?? '', true),
        ));
        $process->setTimeout(self::BUMP_LOCK_WAIT_TIMEOUT * 3);

        return $process;
    }

    /**
     * Describes who holds or waits for locks while the bump of the other process is blocked: whether the shared
     * test connection still has an open transaction, the open InnoDB transactions, the lock waits, the metadata
     * locks on `mcp_list_version` and the process list. Queries the server does not support are skipped.
     */
    private static function lockDiagnostics(Connection $connection): string
    {
        $diagnostics = [\sprintf(
            'shared test connection: transaction active %s, nesting level %d, connection id %s',
            $connection->isTransactionActive() ? 'yes' : 'no',
            $connection->getTransactionNestingLevel(),
            var_export($connection->fetchOne('SELECT CONNECTION_ID()'), true),
        )];

        $queries = [
            'innodb transactions' => 'SELECT trx_id, trx_mysql_thread_id, trx_state, trx_started, trx_wait_started, trx_rows_locked, trx_tables_locked, trx_query FROM information_schema.INNODB_TRX',
            'innodb lock waits' => 'SELECT rt.PROCESSLIST_ID AS REQUESTING_PROCESSLIST_ID, bt.PROCESSLIST_ID AS BLOCKING_PROCESSLIST_ID, w.* FROM performance_schema.data_lock_waits w LEFT JOIN performance_schema.threads rt ON rt.THREAD_ID = w.REQUESTING_THREAD_ID LEFT JOIN performance_schema.threads bt ON bt.THREAD_ID = w.BLOCKING_THREAD_ID',
            'metadata locks on mcp_list_version' => 'SELECT ml.OBJECT_TYPE, ml.LOCK_TYPE, ml.LOCK_DURATION, ml.LOCK_STATUS, t.PROCESSLIST_ID FROM performance_schema.metadata_locks ml LEFT JOIN performance_schema.threads t ON t.THREAD_ID = ml.OWNER_THREAD_ID WHERE ml.OBJECT_NAME = \'mcp_list_version\'',
            'process list' => 'SELECT ID, COMMAND, TIME, STATE, INFO FROM information_schema.PROCESSLIST WHERE COMMAND <> \'Sleep\' OR ID = CONNECTION_ID() OR ID IN (SELECT trx_mysql_thread_id FROM information_schema.INNODB_TRX)',
        ];

        foreach ($queries as $label => $sql) {
            try {
                $diagnostics[] = $label . ': ' . json_encode($connection->fetchAllAssociative($sql), \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRETTY_PRINT);
            } catch (\Throwable $e) {
                $diagnostics[] = $label . ': unavailable, ' . $e->getMessage();
            }
        }

        return implode(\PHP_EOL, $diagnostics);
    }

    /**
     * Sends the stream the way PHP-FPM would and records when each frame leaves PHP's output buffer.
     *
     * @return non-empty-list<array{float, string}>
     */
    private static function sendAndTimeFrames(StreamedResponse $response, callable $onOpen): array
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
    private static function firstFrameWith(array $frames, string $method, bool $required = true): ?array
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
     */
    private function adminRequest(string $method, array $params = []): Request
    {
        $browser = $this->createClient(self::$listenKernel);

        $server = self::statelessServer($method) + [
            'HTTP_AUTHORIZATION' => (string) $browser->getServerParameter('HTTP_Authorization'),
        ];
        $server[PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT] = $browser->getServerParameter(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT);

        return Request::create('http://localhost/api/_mcp', 'POST', [], [], [], $server, (string) json_encode(self::body($method, $params)));
    }

    /**
     * @return array<string, mixed>
     */
    private static function capabilities(string $content): array
    {
        $body = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body['result']['capabilities'] ?? null, $content);

        return $body['result']['capabilities'];
    }

    /**
     * @return array<string, string>
     */
    private static function statelessServer(string $method): array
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
    private static function body(string $method, array $params = []): array
    {
        $params['_meta'] = [
            RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value,
            RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
            RequestMeta::CLIENT_INFO => ['name' => 'mcp-listen-stream-test', 'version' => '1.0'],
        ];

        return ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1];
    }

    private static function kernel(): Kernel
    {
        \assert(self::$listenKernel !== null);

        return self::$listenKernel;
    }

    private function container(): ContainerInterface
    {
        $container = self::kernel()->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);

        return $container;
    }
}
