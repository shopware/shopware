<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Telemetry;

use Mcp\Event\ErrorEvent;
use Mcp\Event\RequestEvent;
use Mcp\Event\ResponseEvent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Telemetry\Instrumentation\ElapsedTimer;
use Shopware\Core\Framework\Telemetry\Metrics\Config\MetricConfigProvider;
use Shopware\Core\Framework\Telemetry\Metrics\Metric\ConfiguredMetric;
use Shopware\Core\Framework\Telemetry\Telemetry;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Emits the operation metrics of both Shopware MCP servers off the MCP SDK events:
 *  - `mcp.server.operation.duration`: wall time of one JSON-RPC operation, per server, method, tool, outcome and entrypoint,
 *  - `mcp.server.operation.error.count`: one per failed operation, per server, tool and error type.
 *
 * The SDK runs a handler in a fiber (handshake era) or a generator (stateless era), so there is no synchronous call to
 * wrap with {@see Telemetry::instrument()}. The timer starts on {@see RequestEvent} and is read back on the matching
 * {@see ResponseEvent} or {@see ErrorEvent}, keyed by the JSON-RPC request object, which the SDK passes to both.
 * The server and entrypoint are taken at the start too: a streamed stateless answer fires its response event while the
 * body is sent, when the HTTP request may already be gone from the request stack.
 *
 * A handler that suspends to ask the client, for example for an elicitation, answers in a later HTTP request.
 * That operation has no timer in the new request and emits nothing.
 *
 * It matches the route of the current request, not the main request, so a sub-request from a proxying extension
 * is counted too. Tagged `shopware.telemetry.subscriber`, so `TelemetrySubscriberCompilerPass` removes the service
 * when telemetry is disabled.
 *
 * @internal
 *
 * @experimental feature:TELEMETRY_METRICS stableVersion:v6.8.0
 */
#[Package('framework')]
class McpOperationTelemetrySubscriber implements EventSubscriberInterface
{
    public const DURATION_METRIC = 'mcp.server.operation.duration';
    public const ERROR_METRIC = 'mcp.server.operation.error.count';

    public const RESULT_SUCCESS = 'success';
    public const RESULT_FAILED = 'failed';

    /**
     * The routes of {@see \Shopware\Core\Framework\Mcp\Controller\McpServerController} and
     * {@see \Shopware\Core\Framework\Mcp\Controller\StoreApiMcpServerController}, with their `server` label.
     */
    private const SERVERS = [
        'api.mcp.endpoint' => 'admin',
        'store-api.mcp.endpoint' => 'store_api',
    ];

    /**
     * Runs after every other listener: a listener may replace the request or the response, and the final objects are
     * the ones the SDK passes on.
     */
    private const PRIORITY = -10000;

    /**
     * @var \WeakMap<Request, array{timer: ElapsedTimer, server: string, entrypoint: string}>
     */
    private \WeakMap $operations;

    /**
     * @var array<string, list<string>>
     */
    private array $allowedTools = [];

    public function __construct(
        private readonly Telemetry $telemetry,
        private readonly RequestStack $requestStack,
        private readonly McpToolCallRecorder $recorder,
        private readonly MetricConfigProvider $metricConfigs,
    ) {
        $this->operations = new \WeakMap();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            RequestEvent::class => ['onRequest', self::PRIORITY],
            ResponseEvent::class => ['onResponse', self::PRIORITY],
            ErrorEvent::class => ['onError', self::PRIORITY],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $httpRequest = $this->requestStack->getCurrentRequest();
        $route = $httpRequest?->attributes->get('_route');
        if ($httpRequest === null || !\is_string($route) || !isset(self::SERVERS[$route])) {
            return;
        }

        $entrypoint = $httpRequest->attributes->get(McpTelemetry::ENTRYPOINT_ATTRIBUTE);

        $this->operations[$event->getRequest()] = [
            'timer' => ElapsedTimer::start(),
            'server' => self::SERVERS[$route],
            'entrypoint' => \is_string($entrypoint) && $entrypoint !== '' ? $entrypoint : McpTelemetry::ENTRYPOINT_DIRECT,
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $result = $event->getResponse()->result;

        // A tool failure is a result with `isError`, not a JSON-RPC error, see the SDK's CallToolHandler.
        if (!$result instanceof CallToolResult || !$result->isError) {
            $this->finish($request, self::RESULT_SUCCESS);

            return;
        }

        $errorType = $request instanceof CallToolRequest ? $this->recorder->errorCode($request) : null;

        $this->finish($request, self::RESULT_FAILED, $errorType ?? 'tool_error');
    }

    public function onError(ErrorEvent $event): void
    {
        $errorType = match ($event->getError()->code) {
            Error::INVALID_PARAMS => 'invalid_params',
            Error::INTERNAL_ERROR => 'internal_error',
            default => 'other',
        };

        $this->finish($event->getRequest(), self::RESULT_FAILED, $errorType);
    }

    private function finish(Request $request, string $result, ?string $errorType = null): void
    {
        $operation = $this->operations[$request] ?? null;
        if ($operation === null) {
            return;
        }

        unset($this->operations[$request]);

        $this->telemetry->emit(new ConfiguredMetric(
            name: self::DURATION_METRIC,
            value: $operation['timer']->getElapsedMs(),
            labels: [
                'server' => $operation['server'],
                'method' => $request::getMethod(),
                'tool' => $this->tool($request, self::DURATION_METRIC),
                'result' => $result,
                'entrypoint' => $operation['entrypoint'],
            ],
        ));

        if ($errorType === null) {
            return;
        }

        $this->telemetry->emit(new ConfiguredMetric(
            name: self::ERROR_METRIC,
            value: 1,
            labels: [
                'server' => $operation['server'],
                'tool' => $this->tool($request, self::ERROR_METRIC),
                'error_type' => $errorType,
            ],
        ));
    }

    /**
     * The tool name when the metric lists it, otherwise the origin bucket. Core lists its own tools; an extension
     * lists its tools with `add_allowed_values` in its `telemetry.yaml`.
     *
     * A listed name is kept even when the call never reached the tool, for example when its arguments violate the
     * input schema: which tool clients call wrongly is the useful part of that error. The list bounds the values.
     */
    private function tool(Request $request, string $metric): string
    {
        if (!$request instanceof CallToolRequest) {
            return 'none';
        }

        if (\in_array($request->name, $this->allowedTools($metric), true)) {
            return $request->name;
        }

        // An unlisted name that never reached a tool has no origin, for example an unknown tool name.
        return match ($this->recorder->origin($request)) {
            McpToolCallRecorder::ORIGIN_APP => 'app',
            McpToolCallRecorder::ORIGIN_PLUGIN => 'plugin',
            default => 'other',
        };
    }

    /**
     * @return list<string>
     */
    private function allowedTools(string $metric): array
    {
        return $this->allowedTools[$metric] ??= $this->metricConfigs->get($metric)->labels['tool']->allowedValues ?? [];
    }
}
