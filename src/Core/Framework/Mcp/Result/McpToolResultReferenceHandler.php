<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Result;

use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Exception\ExceptionInterface;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\SessionInterface;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Telemetry\McpToolCallRecorder;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Wraps the SDK's reference handler so every tool result, from core, plugins, bundles and apps, goes
 * through {@see McpToolResultRenderer}. A tool that returns a {@see McpToolResult} is rendered
 * directly; one that returns the legacy `{"success": …}` string is parsed first. Anything else, and
 * every prompt and resource, is passed through unchanged.
 *
 * Every string result of a PHP tool is deprecated, the legacy envelope, whether built with
 * McpToolResponse::success() and the other string helpers or by hand, as well as plain text, which
 * McpToolResult::text() replaces. This is where the deprecation is reported. App tools keep the envelope
 * as their response format and are not reported. Wired onto both MCP servers by
 * McpToolResultRendererCompilerPass.
 *
 * An exception a tool does not handle becomes a failure with a stable code through {@see McpToolErrorMapper},
 * so the client never gets a raw database message or a bare JSON-RPC internal error. The exceptions of the
 * MCP SDK are not touched: a ToolCallException is how a tool sends its message, and the others control the
 * request itself.
 *
 * It also records the tool origin and the error code of every call for the MCP operation metrics,
 * see {@see McpToolCallRecorder}.
 */
#[Package('framework')]
class McpToolResultReferenceHandler implements ReferenceHandlerInterface
{
    /**
     * @internal
     */
    public function __construct(
        private readonly ReferenceHandlerInterface $inner,
        private readonly McpToolResultRenderer $renderer,
        private readonly McpToolResultParser $parser,
        private readonly McpToolErrorMapper $errorMapper,
        private readonly McpToolCallRecorder $recorder,
    ) {
    }

    public function handle(ElementReference $reference, array $arguments): mixed
    {
        if (!$reference instanceof ToolReference) {
            return $this->inner->handle($reference, $arguments);
        }

        // The call is echoed with a stored result, see McpToolResultRenderer.
        $request = $arguments['_request'] ?? null;
        $call = $request instanceof CallToolRequest ? $request : null;

        // Recorded before the call, so a tool that throws still reports its origin.
        if ($call !== null) {
            $this->recorder->recordTool($call, $reference);
        }

        try {
            $result = $this->inner->handle($reference, $arguments);
        } catch (ExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $result = new McpToolResult(error: $this->errorMapper->map($exception, $reference->tool->name));
        }

        $hasOutputSchema = $reference->tool->outputSchema !== null;

        if ($result instanceof McpToolResult) {
            $this->recordErrorCode($call, $result);

            return $this->renderer->render($result, $this->protocolVersion($arguments), call: $call, hasOutputSchema: $hasOutputSchema);
        }

        if (\is_string($result) && ($parsed = $this->parser->parse($result)) !== null) {
            if ($this->isClassTool($reference)) {
                Feature::triggerDeprecationOrThrow(
                    'v6.8.0.0',
                    \sprintf(
                        'MCP tool "%s" returned the legacy {"success": …} JSON string, which is deprecated and will be removed in v6.8.0.0. Return a "%s" instead.',
                        $reference->tool->name,
                        McpToolResult::class,
                    ),
                );
            }

            $this->recordErrorCode($call, $parsed);

            return $this->renderer->render($parsed, $this->protocolVersion($arguments), $result, $call, $hasOutputSchema);
        }

        if (\is_string($result) && $this->isClassTool($reference)) {
            Feature::triggerDeprecationOrThrow(
                'v6.8.0.0',
                \sprintf(
                    'MCP tool "%s" returned a string, which is deprecated and will be removed in v6.8.0.0. Return "%s::text()" for plain text instead.',
                    $reference->tool->name,
                    McpToolResult::class,
                ),
            );
        }

        return $result;
    }

    /**
     * PHP tools, from core, plugins and bundles, are registered with their class and method. App tools are
     * registered as a closure by AppMcpToolLoader, which forwards the call to the app's endpoint.
     */
    private function isClassTool(ToolReference $reference): bool
    {
        return !$reference->handler instanceof \Closure;
    }

    private function recordErrorCode(?CallToolRequest $call, McpToolResult $result): void
    {
        if ($call === null || $result->error === null) {
            return;
        }

        $this->recorder->recordErrorCode($call, $result->error->code);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function protocolVersion(array $arguments): ProtocolVersion
    {
        $session = $arguments['_session'] ?? null;
        $request = $arguments['_request'] ?? null;

        if (!$session instanceof SessionInterface || !$request instanceof Request) {
            return ProtocolVersion::latestHandshake();
        }

        return (new RequestContext($session, $request))->getProtocolVersion();
    }
}
