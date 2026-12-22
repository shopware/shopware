<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Telemetry;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Telemetry\McpOperationTelemetrySubscriber;
use Shopware\Core\Framework\Mcp\Telemetry\McpTelemetry;
use Shopware\Core\Framework\Telemetry\Metrics\Metric\Metric;
use Shopware\Core\Framework\Telemetry\Metrics\Transport\TransportCollection;
use Shopware\Core\Framework\Test\Telemetry\Transport\TraceableTransport;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Test\TestKernel;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Tests\Integration\Core\Framework\Mcp\StoreApiMcpTestBehaviour;
use Shopware\Tests\Integration\Core\Framework\Trait\CustomKernelTestBehavior;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Both MCP servers emit their operation metrics through the real SDK, controller and telemetry pipeline.
 *
 * @internal
 */
#[Package('framework')]
class McpOperationTelemetryTest extends TestCase
{
    use AdminApiTestBehaviour;
    /** @use CustomKernelTestBehavior<McpTelemetryEnabledTestKernel> */
    use CustomKernelTestBehavior {
        CustomKernelTestBehavior::getContainer as protected;
    }
    use DatabaseTransactionBehaviour;

    use SalesChannelApiTestBehaviour;
    use StoreApiMcpTestBehaviour;

    private const FIXTURE = __DIR__ . '/_fixtures/mcp_telemetry.yaml';

    private static bool $hadTelemetryMetricsFeatureFlag = false;

    private static mixed $originalTelemetryMetricsFeatureFlag = null;

    private TraceableTransport $transport;

    public static function setUpBeforeClass(): void
    {
        self::$hadTelemetryMetricsFeatureFlag = \array_key_exists('TELEMETRY_METRICS', $_SERVER);
        self::$originalTelemetryMetricsFeatureFlag = $_SERVER['TELEMETRY_METRICS'] ?? null;
        $_SERVER['TELEMETRY_METRICS'] = '1';

        self::loadKernel();
    }

    public static function tearDownAfterClass(): void
    {
        self::unloadKernel();

        if (self::$hadTelemetryMetricsFeatureFlag) {
            $_SERVER['TELEMETRY_METRICS'] = self::$originalTelemetryMetricsFeatureFlag;

            return;
        }

        unset($_SERVER['TELEMETRY_METRICS']);
    }

    protected function setUp(): void
    {
        $transport = current(iterator_to_array(static::getContainer()->get(TransportCollection::class)->getIterator()));
        static::assertInstanceOf(TraceableTransport::class, $transport);
        $this->transport = $transport->reset();
    }

    public function testTimesTheOperationsOfTheAdminServer(): void
    {
        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser, '/api/_mcp');
        $this->callTool($browser, '/api/_mcp', $sessionId, 'shopware-toolsets-list');

        $durations = $this->metrics(McpOperationTelemetrySubscriber::DURATION_METRIC);
        static::assertCount(2, $durations);
        static::assertSame(
            ['server' => 'admin', 'method' => 'initialize', 'tool' => 'none', 'result' => 'success', 'entrypoint' => 'direct'],
            $durations[0]->labels,
        );
        static::assertSame(
            ['server' => 'admin', 'method' => 'tools/call', 'tool' => 'shopware-toolsets-list', 'result' => 'success', 'entrypoint' => 'direct'],
            $durations[1]->labels,
        );
        static::assertGreaterThan(0, $durations[1]->value);
        static::assertSame([], $this->metrics(McpOperationTelemetrySubscriber::ERROR_METRIC));
    }

    public function testCountsAToolResultWithIsErrorWithItsErrorCode(): void
    {
        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser, '/api/_mcp');
        $this->transport->reset();

        $this->callTool($browser, '/api/_mcp', $sessionId, 'shopware-entity-schema', ['entity' => 'no_such_entity']);

        static::assertSame('failed', $this->metric(McpOperationTelemetrySubscriber::DURATION_METRIC)->labels['result']);
        $error = $this->metric(McpOperationTelemetrySubscriber::ERROR_METRIC);
        static::assertSame(1, $error->value);
        static::assertSame(['server' => 'admin', 'tool' => 'shopware-entity-schema', 'error_type' => 'invalid_arguments'], $error->labels);
    }

    public function testCountsAnUnknownToolAsInvalidParams(): void
    {
        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser, '/api/_mcp');
        $this->transport->reset();

        $this->callTool($browser, '/api/_mcp', $sessionId, 'swag-no-such-tool');

        static::assertSame(
            ['server' => 'admin', 'method' => 'tools/call', 'tool' => 'other', 'result' => 'failed', 'entrypoint' => 'direct'],
            $this->metric(McpOperationTelemetrySubscriber::DURATION_METRIC)->labels,
        );
        static::assertSame(
            ['server' => 'admin', 'tool' => 'other', 'error_type' => 'invalid_params'],
            $this->metric(McpOperationTelemetrySubscriber::ERROR_METRIC)->labels,
        );
    }

    public function testNamesACoreToolWhoseArgumentsViolateItsInputSchema(): void
    {
        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser, '/api/_mcp');
        $this->transport->reset();

        // `criteria` is a JSON string in the input schema
        $this->callTool($browser, '/api/_mcp', $sessionId, 'shopware-entity-search', ['entity' => 'product', 'criteria' => ['limit' => 1]]);

        static::assertSame(
            ['server' => 'admin', 'tool' => 'shopware-entity-search', 'error_type' => 'invalid_params'],
            $this->metric(McpOperationTelemetrySubscriber::ERROR_METRIC)->labels,
        );
    }

    public function testTimesTheOperationsOfTheStoreApiServer(): void
    {
        $browser = $this->createStoreApiMcpBrowser();
        $sessionId = $this->initialize($browser, '/store-api/_mcp');
        $this->transport->reset();

        $this->callTool($browser, '/store-api/_mcp', $sessionId, 'shopware-tool-search', ['query' => 'context']);

        static::assertSame(
            ['server' => 'store_api', 'method' => 'tools/call', 'tool' => 'shopware-tool-search', 'result' => 'success', 'entrypoint' => 'direct'],
            $this->metric(McpOperationTelemetrySubscriber::DURATION_METRIC)->labels,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function entrypointProvider(): iterable
    {
        yield 'value the extension lists, as the fixture does' => ['swag-proxy', 'swag-proxy'];
        yield 'value nobody lists' => ['swag-unlisted', 'other'];
    }

    #[DataProvider('entrypointProvider')]
    public function testLabelsTheEntrypointAnExtensionSetsOnTheRequest(string $entrypoint, string $expected): void
    {
        // hooks run after the kernel.request listeners, before the controller, and are cleared before each test
        EventHookDispatcher::fromContainer(static::getContainer())->on(KernelEvents::REQUEST, static function (RequestEvent $event) use ($entrypoint): void {
            $event->getRequest()->attributes->set(McpTelemetry::ENTRYPOINT_ATTRIBUTE, $entrypoint);
        });

        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser, '/api/_mcp');
        $this->transport->reset();

        $this->callTool($browser, '/api/_mcp', $sessionId, 'shopware-toolsets-list');

        static::assertSame($expected, $this->metric(McpOperationTelemetrySubscriber::DURATION_METRIC)->labels['entrypoint']);
    }

    protected static function getKernel(): KernelInterface
    {
        return self::$kernel;
    }

    private function initialize(KernelBrowser $browser, string $endpoint): string
    {
        $this->send($browser, $endpoint, null, [
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'mcp-operation-telemetry-test', 'version' => '1.0'],
            ],
            'id' => 1,
        ]);

        $sessionId = $browser->getResponse()->headers->get('mcp-session-id');
        static::assertIsString($sessionId, 'initialize did not return an MCP session id');

        return $sessionId;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function callTool(KernelBrowser $browser, string $endpoint, string $sessionId, string $name, array $arguments = []): void
    {
        $this->send($browser, $endpoint, $sessionId, [
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments],
            'id' => 2,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(KernelBrowser $browser, string $endpoint, ?string $sessionId, array $body): void
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($sessionId !== null) {
            $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $browser->request('POST', $endpoint, [], [], $server, json_encode($body, \JSON_THROW_ON_ERROR));

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
    }

    /**
     * @return list<Metric>
     */
    private function metrics(string $name): array
    {
        return array_values(array_filter(
            $this->transport->getEmittedMetrics(),
            static fn (Metric $metric): bool => $metric->name === $name,
        ));
    }

    private function metric(string $name): Metric
    {
        $metrics = $this->metrics($name);
        static::assertCount(1, $metrics, \sprintf('Expected the metric "%s" once', $name));

        return $metrics[0];
    }

    /**
     * @return class-string<McpTelemetryEnabledTestKernel>
     */
    private static function getKernelClass(): string
    {
        return McpTelemetryEnabledTestKernel::class;
    }

    private static function getKernelCacheId(): string
    {
        return Hasher::hashFile(self::FIXTURE);
    }
}

/**
 * @internal
 */
class McpTelemetryEnabledTestKernel extends TestKernel
{
    public function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        parent::configureContainer($container, $loader);

        $loader->load(__DIR__ . '/_fixtures/mcp_telemetry.yaml');
    }
}
