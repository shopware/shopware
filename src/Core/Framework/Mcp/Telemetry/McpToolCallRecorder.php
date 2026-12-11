<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Telemetry;

use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\Request\CallToolRequest;
use Shopware\Core\Framework\Log\Package;

/**
 * Carries what only the tool execution knows, the tool origin and the {@see \Shopware\Core\Framework\Mcp\Result\McpToolError}
 * code, from {@see \Shopware\Core\Framework\Mcp\Result\McpToolResultReferenceHandler} to {@see McpOperationTelemetrySubscriber}.
 *
 * The SDK hands the same {@see CallToolRequest} object to the reference handler and to the response or error event
 * of that call, so it is the key. Entries are kept in a {@see \WeakMap} and go away with the request, which keeps a
 * long-running worker from growing the map.
 *
 * @internal
 *
 * @experimental feature:TELEMETRY_METRICS stableVersion:v6.8.0
 */
#[Package('framework')]
class McpToolCallRecorder
{
    public const ORIGIN_CORE = 'core';
    public const ORIGIN_PLUGIN = 'plugin';
    public const ORIGIN_APP = 'app';

    /**
     * Namespaces of the bundles shipped with Shopware. Commercial and every plugin count as `plugin`.
     */
    private const CORE_NAMESPACES = [
        'Shopware\\Core\\',
        'Shopware\\Administration\\',
        'Shopware\\Storefront\\',
        'Shopware\\Elasticsearch\\',
    ];

    /**
     * @var \WeakMap<CallToolRequest, array{origin: string, errorCode: string|null}>
     */
    private \WeakMap $calls;

    public function __construct()
    {
        $this->calls = new \WeakMap();
    }

    public function recordTool(CallToolRequest $request, ToolReference $reference): void
    {
        $this->calls[$request] = ['origin' => self::classify($reference), 'errorCode' => null];
    }

    public function recordErrorCode(CallToolRequest $request, string $code): void
    {
        if (!isset($this->calls[$request])) {
            return;
        }

        $this->calls[$request] = ['origin' => $this->calls[$request]['origin'], 'errorCode' => $code];
    }

    /**
     * The origin of the called tool, or null when the call never reached a tool, for example an unknown tool name.
     */
    public function origin(CallToolRequest $request): ?string
    {
        return $this->calls[$request]['origin'] ?? null;
    }

    public function errorCode(CallToolRequest $request): ?string
    {
        return $this->calls[$request]['errorCode'] ?? null;
    }

    /**
     * PHP tools are registered with their class, app tools as a closure by
     * {@see \Shopware\Core\Framework\Mcp\Loader\AppMcpToolLoader}.
     */
    private static function classify(ToolReference $reference): string
    {
        $handler = $reference->handler;
        if ($handler instanceof \Closure) {
            return self::ORIGIN_APP;
        }

        $target = \is_array($handler) ? $handler[0] : explode('::', $handler, 2)[0];
        $class = \is_object($target) ? $target::class : $target;
        if (!\is_string($class)) {
            return self::ORIGIN_PLUGIN;
        }

        $class = ltrim($class, '\\');
        foreach (self::CORE_NAMESPACES as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return self::ORIGIN_CORE;
            }
        }

        return self::ORIGIN_PLUGIN;
    }
}
