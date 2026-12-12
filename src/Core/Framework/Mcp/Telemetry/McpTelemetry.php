<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Telemetry;

use Shopware\Core\Framework\Log\Package;

/**
 * Names shared by the MCP operation metrics and the extensions that feed them.
 *
 * An extension that proxies MCP calls to `/api/_mcp` or `/store-api/_mcp` through a sub-request sets
 * {@see self::ENTRYPOINT_ATTRIBUTE} on that sub-request, so the calls are counted under its own entrypoint.
 * The extension adds the value to the `entrypoint` label of `mcp.server.operation.duration` with
 * `add_allowed_values` in its `telemetry.yaml`; an unlisted value is reported as `other`.
 *
 * @experimental feature:TELEMETRY_METRICS stableVersion:v6.8.0
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final class McpTelemetry
{
    /**
     * Request attribute naming the entrypoint of an MCP request, for example `ucp`.
     */
    public const ENTRYPOINT_ATTRIBUTE = 'mcp.telemetry_entrypoint';

    /**
     * Entrypoint of a request sent to the MCP endpoint directly.
     */
    public const ENTRYPOINT_DIRECT = 'direct';

    private function __construct()
    {
    }
}
