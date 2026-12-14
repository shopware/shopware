<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Telemetry;

use Mcp\Capability\Registry\ToolReference;
use Mcp\Event\ErrorEvent;
use Mcp\Event\RequestEvent;
use Mcp\Event\ResponseEvent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request as JsonRpcRequest;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Tool;
use Mcp\Server\Session\SessionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Telemetry\McpOperationTelemetrySubscriber;
use Shopware\Core\Framework\Mcp\Telemetry\McpTelemetry;
use Shopware\Core\Framework\Mcp\Telemetry\McpToolCallRecorder;
use Shopware\Core\Framework\Mcp\Tool\EntitySearchTool;
use Shopware\Core\Framework\Telemetry\Metrics\Config\MetricConfigProvider;
use Shopware\Core\Framework\Telemetry\Telemetry;
use Shopware\Core\Test\Stub\Telemetry\CollectingMeter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpOperationTelemetrySubscriber::class)]
class McpOperationTelemetrySubscriberTest extends TestCase
{
    private CollectingMeter $meter;

    private RequestStack $requestStack;

    private McpToolCallRecorder $recorder;

    private McpOperationTelemetrySubscriber $subscriber;

    protected function setUp(): void
    {
        $this->meter = new CollectingMeter();
        $this->requestStack = new RequestStack();
        $this->recorder = new McpToolCallRecorder();

        $toolLabel = ['add_allowed_values' => ['none', 'plugin', 'app', 'shopware-entity-search']];
        $this->subscriber = new McpOperationTelemetrySubscriber(
            new Telemetry($this->meter, 'test'),
            $this->requestStack,
            $this->recorder,
            new MetricConfigProvider([
                McpOperationTelemetrySubscriber::DURATION_METRIC => [
                    'type' => 'histogram',
                    'description' => 'duration',
                    'enabled' => true,
                    'labels' => ['tool' => $toolLabel],
                ],
                McpOperationTelemetrySubscriber::ERROR_METRIC => [
                    'type' => 'counter',
                    'description' => 'errors',
                    'enabled' => true,
                    'labels' => ['tool' => $toolLabel],
                ],
            ]),
        );
    }

    public function testRunsAfterEveryOtherListenerOfTheSdkEvents(): void
    {
        static::assertSame(
            [
                RequestEvent::class => ['onRequest', -10000],
                ResponseEvent::class => ['onResponse', -10000],
                ErrorEvent::class => ['onError', -10000],
            ],
            McpOperationTelemetrySubscriber::getSubscribedEvents(),
        );
    }

    public function testTimesASuccessfulOperationOfTheAdminServer(): void
    {
        $request = (new ListToolsRequest())->withId(1);

        $this->start($request);
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        $duration = $this->meter->getMetric(McpOperationTelemetrySubscriber::DURATION_METRIC);
        static::assertIsFloat($duration->value);
        static::assertGreaterThanOrEqual(0.0, $duration->value);
        static::assertSame(
            ['server' => 'admin', 'method' => 'tools/list', 'tool' => 'none', 'result' => 'success', 'entrypoint' => 'direct'],
            $duration->labels,
        );
        static::assertSame([], $this->meter->getMetrics(McpOperationTelemetrySubscriber::ERROR_METRIC));
    }

    public function testLabelsTheStoreApiServer(): void
    {
        $request = (new ListToolsRequest())->withId(1);

        $this->start($request, 'store-api.mcp.endpoint');
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        static::assertSame('store_api', $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC)['server']);
    }

    public function testIgnoresTheMcpServerOfAnotherRoute(): void
    {
        $request = (new ListToolsRequest())->withId(1);

        $this->start($request, '_mcp_plugin');
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        static::assertSame([], $this->meter->getMetrics());
    }

    public function testIgnoresAnOperationWithoutHttpRequest(): void
    {
        $request = (new ListToolsRequest())->withId(1);

        $this->subscriber->onRequest(new RequestEvent($request, static::createStub(SessionInterface::class)));
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        static::assertSame([], $this->meter->getMetrics());
    }

    public function testEmitsNothingForAnOperationItDidNotSeeStart(): void
    {
        // for example a handler that suspended for an elicitation and answers in a later HTTP request
        $request = (new ListToolsRequest())->withId(1);
        $this->requestStack->push(new Request(attributes: ['_route' => 'api.mcp.endpoint']));

        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        static::assertSame([], $this->meter->getMetrics());
    }

    public function testEmitsOnceForAnOperation(): void
    {
        $request = (new ListToolsRequest())->withId(1);

        $this->start($request);
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        static::assertCount(1, $this->meter->getMetrics());
    }

    public function testKeepsTheServerAndEntrypointOfTheStartWhenTheHttpRequestIsGone(): void
    {
        // a streamed stateless answer fires the response event after the HTTP request left the stack
        $request = (new ListToolsRequest())->withId(1);

        $this->start($request, 'store-api.mcp.endpoint', 'swag-proxy');
        $this->requestStack->pop();
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        $labels = $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC);
        static::assertSame('store_api', $labels['server']);
        static::assertSame('swag-proxy', $labels['entrypoint']);
    }

    public function testLabelsTheEntrypointOfAProxyingExtension(): void
    {
        $request = (new ListToolsRequest())->withId(1);

        $this->start($request, entrypoint: 'swag-proxy');
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        static::assertSame('swag-proxy', $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC)['entrypoint']);
    }

    public function testFallsBackToTheDirectEntrypointForAnEmptyAttribute(): void
    {
        $request = (new ListToolsRequest())->withId(1);

        $this->start($request, entrypoint: '');
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        static::assertSame(McpTelemetry::ENTRYPOINT_DIRECT, $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC)['entrypoint']);
    }

    public function testMatchesTheRouteOfTheCurrentRequestSoASubRequestCounts(): void
    {
        $request = (new ListToolsRequest())->withId(1);
        $this->requestStack->push(new Request(attributes: ['_route' => 'frontend.swag.proxy']));

        $this->start($request, entrypoint: 'swag-proxy');
        $this->subscriber->onResponse($this->response($request, new ListToolsResult([])));

        static::assertSame('admin', $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC)['server']);
    }

    public function testNamesACoreToolTheMetricLists(): void
    {
        $request = $this->toolCall('shopware-entity-search', [EntitySearchTool::class, '__invoke']);

        $this->start($request);
        $this->subscriber->onResponse($this->response($request, CallToolResult::success([new TextContent('ok')])));

        static::assertSame(
            ['server' => 'admin', 'method' => 'tools/call', 'tool' => 'shopware-entity-search', 'result' => 'success', 'entrypoint' => 'direct'],
            $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC),
        );
    }

    /**
     * @return iterable<string, array{string, \Closure|array{0: string, 1: string}, string}>
     */
    public static function toolBucketProvider(): iterable
    {
        yield 'plugin tool' => ['swag-example', ['Swag\\Example\\Mcp\\Tool', '__invoke'], 'plugin'];
        yield 'app tool' => ['swag-app-tool', static fn (): string => '', 'app'];
        yield 'core tool the metric does not list' => ['shopware-new-tool', [EntitySearchTool::class, '__invoke'], 'other'];
        yield 'plugin tool the metric lists' => ['shopware-entity-search', ['Swag\\Example\\Mcp\\Tool', '__invoke'], 'shopware-entity-search'];
    }

    /**
     * @param \Closure|array{0: string, 1: string} $handler
     */
    #[DataProvider('toolBucketProvider')]
    public function testFoldsAToolTheMetricDoesNotListIntoItsOrigin(string $name, \Closure|array $handler, string $expected): void
    {
        $request = $this->toolCall($name, $handler);

        $this->start($request);
        $this->subscriber->onResponse($this->response($request, CallToolResult::success([new TextContent('ok')])));

        static::assertSame($expected, $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC)['tool']);
    }

    public function testCountsAToolResultWithIsErrorAsFailedWithTheRecordedCode(): void
    {
        $request = $this->toolCall('shopware-entity-search', [EntitySearchTool::class, '__invoke']);
        $this->recorder->recordErrorCode($request, 'not_found');

        $this->start($request);
        $this->subscriber->onResponse($this->response($request, CallToolResult::error([new TextContent('Nope')])));

        static::assertSame('failed', $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC)['result']);
        $errors = $this->meter->getMetric(McpOperationTelemetrySubscriber::ERROR_METRIC);
        static::assertSame(1, $errors->value);
        static::assertSame(['server' => 'admin', 'tool' => 'shopware-entity-search', 'error_type' => 'not_found'], $errors->labels);
    }

    public function testFallsBackToToolErrorForAToolResultWithIsErrorAndNoCode(): void
    {
        $request = $this->toolCall('swag-app-tool', static fn (): string => '');

        $this->start($request);
        $this->subscriber->onResponse($this->response($request, CallToolResult::error([new TextContent('Nope')])));

        static::assertSame(
            ['server' => 'admin', 'tool' => 'app', 'error_type' => 'tool_error'],
            $this->meter->getLabels(McpOperationTelemetrySubscriber::ERROR_METRIC),
        );
    }

    /**
     * @return iterable<string, array{Error, string}>
     */
    public static function jsonRpcErrorProvider(): iterable
    {
        yield 'unknown tool or invalid arguments' => [Error::forInvalidParams('Unknown tool', 1), 'invalid_params'];
        yield 'tool that threw' => [Error::forInternalError('boom', 1), 'internal_error'];
        yield 'any other code' => [Error::forMethodNotFound('nope', 1), 'other'];
    }

    #[DataProvider('jsonRpcErrorProvider')]
    public function testCountsAJsonRpcErrorAsFailed(Error $error, string $expectedType): void
    {
        // never reached a tool, so the recorder has no origin
        $request = (new CallToolRequest('swag-unknown', []))->withId(1);

        $this->start($request);
        $this->subscriber->onError(new ErrorEvent($error, $request, static::createStub(SessionInterface::class), null));

        static::assertSame(
            ['server' => 'admin', 'method' => 'tools/call', 'tool' => 'other', 'result' => 'failed', 'entrypoint' => 'direct'],
            $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC),
        );
        static::assertSame(
            ['server' => 'admin', 'tool' => 'other', 'error_type' => $expectedType],
            $this->meter->getLabels(McpOperationTelemetrySubscriber::ERROR_METRIC),
        );
    }

    public function testNamesAListedToolThatNeverRanBecauseOfInvalidParams(): void
    {
        // the input schema rejected the arguments before the tool ran, so the recorder has no origin
        $request = (new CallToolRequest('shopware-entity-search', ['criteria' => []]))->withId(1);

        $this->start($request);
        $this->subscriber->onError(new ErrorEvent(Error::forInvalidParams('Invalid parameters', 1), $request, static::createStub(SessionInterface::class), null));

        static::assertSame('shopware-entity-search', $this->meter->getLabels(McpOperationTelemetrySubscriber::DURATION_METRIC)['tool']);
        static::assertSame(
            ['server' => 'admin', 'tool' => 'shopware-entity-search', 'error_type' => 'invalid_params'],
            $this->meter->getLabels(McpOperationTelemetrySubscriber::ERROR_METRIC),
        );
    }

    public function testLabelsAThrowingToolByItsRecordedOrigin(): void
    {
        $request = $this->toolCall('swag-example', ['Swag\\Example\\Mcp\\Tool', '__invoke']);

        $this->start($request);
        $this->subscriber->onError(new ErrorEvent(Error::forInternalError('boom', 1), $request, static::createStub(SessionInterface::class), new \RuntimeException('boom')));

        static::assertSame(
            ['server' => 'admin', 'tool' => 'plugin', 'error_type' => 'internal_error'],
            $this->meter->getLabels(McpOperationTelemetrySubscriber::ERROR_METRIC),
        );
    }

    private function start(JsonRpcRequest $request, string $route = 'api.mcp.endpoint', ?string $entrypoint = null): void
    {
        $attributes = ['_route' => $route];
        if ($entrypoint !== null) {
            $attributes[McpTelemetry::ENTRYPOINT_ATTRIBUTE] = $entrypoint;
        }
        $this->requestStack->push(new Request(attributes: $attributes));

        $this->subscriber->onRequest(new RequestEvent($request, static::createStub(SessionInterface::class)));
    }

    /**
     * A call that reached a tool, recorded as McpToolResultReferenceHandler records it.
     *
     * @param \Closure|array{0: string, 1: string} $handler
     */
    private function toolCall(string $name, \Closure|array $handler): CallToolRequest
    {
        $request = (new CallToolRequest($name, []))->withId(1);
        $this->recorder->recordTool(
            $request,
            new ToolReference(new Tool($name, null, ['type' => 'object', 'properties' => [], 'required' => null], null, null), $handler),
        );

        return $request;
    }

    private function response(JsonRpcRequest $request, ListToolsResult|CallToolResult $result): ResponseEvent
    {
        return new ResponseEvent(new Response(1, $result), $request, static::createStub(SessionInterface::class));
    }
}
