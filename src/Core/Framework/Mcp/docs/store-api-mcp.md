# Store API MCP Server

## Overview

Shopware exposes a dedicated Model Context Protocol (MCP) server for the Store API
at `/store-api/_mcp`. This endpoint lets AI agents operate in a sales-channel and
customer context using standard Store API credentials. No Admin API OAuth required.

It is separate from the Admin API MCP endpoint (`/api/_mcp`) and runs its own
capability registry, so plugins can register Store API-specific tools, prompts,
and resources that are only visible in the storefront context.

## Switching the endpoint on

The endpoint is off by default and is switched on per sales channel.
The sales channel access key is not a secret, because headless frontends ship it to the browser, so the merchant decides per sales channel whether agents may connect at all.

- **Administration**: the switch "AI agent access (MCP)" in the "Status" card of a Storefront or Headless sales channel.
- **System config**: `core.mcp.storeApiEnabled`, read with `SystemConfigService::getBool()` for the sales channel of the request.
  A sales channel without its own value uses the value for all sales channels, so the value without a sales channel switches the endpoint on or off for the whole installation.

```bash
bin/console system:config:set --json core.mcp.storeApiEnabled true
bin/console system:config:set --json --salesChannelId=<id> core.mcp.storeApiEnabled false
```

A switched off sales channel gets `404` with the JSON-RPC error data `{"errorCode": "MCP__STORE_API_DISABLED"}` for every method, `initialize`, `tools/list`, `tools/call`, `server/discover` and `DELETE` alike.
`StoreApiMcpServerController` checks the switch before the session ID, the rate limiter and the protocol, so the request creates no session and uses none of the rate limit.
A request without a resolved sales channel context is treated as switched off.

`.well-known/ai-catalog.json` lists the Store API MCP server only for a sales channel that has it switched on (`SalesChannelFileStoreApiMcpSubscriber`).

## Authentication

The endpoint accepts standard Store API headers:

- `sw-access-key`: the sales channel access key
- `sw-context-token`: the current customer session token (optional; anonymous context is used when absent)

Example MCP client configuration:

```json
{
  "mcpServers": {
    "shopware-store-api": {
      "url": "https://your-shop.example/store-api/_mcp",
      "headers": {
        "sw-access-key": "SWSC...",
        "sw-context-token": "<customer-context-token>"
      }
    }
  }
}
```

## Registering Capabilities

Tag your service with one of the following to auto-register it in the Store API MCP server:

| Tag | Type | Attribute |
|-----|------|-----------|
| `shopware.store_api_mcp.tool` | Tool | `#[McpTool(...)]` |
| `shopware.store_api_mcp.prompt` | Prompt | `#[McpPrompt(...)]` |
| `shopware.store_api_mcp.resource` | Resource | `#[McpResource(...)]` |
| `shopware.store_api_mcp.resource_template` | Resource template | `#[McpResourceTemplate(...)]` |

These are **separate** from the Admin API tags (`mcp.tool`, `mcp.prompt`, `mcp.resource`, `mcp.resource_template`).
A capability registered for the Store API is not visible on the Admin API endpoint and vice versa.
Store API MCP tool classes must live outside the `src/Core/Framework/Mcp` scan path
(e.g. `src/Core/System/SalesChannel/Mcp/`) to avoid being picked up by the Admin API discovery.

### Example tool

```php
#[McpTool(name: 'my-product-finder', description: 'Find products for the current sales channel')]
#[Package('storefront')]
class MyProductFinderTool extends McpToolResponse
{
    public function __construct(
        private readonly StoreApiMcpContextProvider $contextProvider,
        private readonly ProductListingLoader $listingLoader,
    ) {}

    public function __invoke(string $query): McpToolResult
    {
        $context = $this->contextProvider->getSalesChannelContext();
        if ($context === null) {
            return $this->errorResult('No sales-channel context available.');
        }
        // use $this->listingLoader with $context
        return $this->successResult([...]);
    }
}
```

### Shared context interface

Both `McpContextProvider` (Admin API) and `StoreApiMcpContextProvider` (Store API)
implement `McpContextProviderInterface`. Tools that only need a `Context` object and
want to work in both API scopes should type-hint against the interface:

```php
public function __construct(
    private readonly McpContextProviderInterface $contextProvider,
) {}
```

### Protocol-level handlers

Register custom MCP protocol handlers (e.g. for `sampling/createMessage`) using the
Store API-specific tags:

- `mcp.store_api.request_handler`
- `mcp.store_api.notification_handler`

These are intentionally separate from `mcp.admin.request_handler` and
`mcp.admin.notification_handler` used by the Admin API server, so protocol extensions can
target a specific API scope without affecting the other. The MCP bundle wires handlers from
one global tag for every server it registers; `McpServerBuilderCompilerPass` replaces that
with these per-server tags, because Shopware's handlers are bound to one registry.

## Access Control

Access is switched on or off per sales channel, see [Switching the endpoint on](#switching-the-endpoint-on).

No per-client allowlist is applied on the Store API endpoint, unlike the Admin API which
supports per-integration capability restrictions via `McpAllowlistProvider`. On a sales
channel that has the endpoint switched on, any authenticated Store API client can access
all registered Store API MCP capabilities.
Allowlists per customer or per tool are a deliberate future extension point.

## Rate Limiting

Every request to a sales channel that has the endpoint switched on is rate-limited via
`McpRateLimiter` before the protocol runs. The Store
API endpoint uses its own bucket (`mcp_store_api`, configured under
`shopware.api.rate_limiter` in `shopware.yaml`), separate from the Admin API
(`mcp_admin_api`). The key is `salesChannelId + sw-context-token`, falling back to the
client IP when no sales-channel context is present.

The Store API limits are intentionally tighter than the Admin API: this endpoint is
public and the context token is cheap to rotate, so the effective protection is closer to
per-IP. When the limit is exceeded the endpoint returns HTTP 429 (`McpException::throttled`).
Per-tool limits and a `Retry-After` header are tracked as future improvements in
`src/Core/Framework/Mcp/AGENTS.md`.

## Browser-based Clients (CORS)

The endpoint supports browser-based MCP clients. `CoreCorsHeaderProvider` contributes the
`mcp-session-id` and `mcp-protocol-version` request headers to the global CORS handling
(`CorsListener`) and exposes `mcp-session-id` on responses. A browser client can therefore
read the session ID from the `initialize` response header and send it on all subsequent
requests.
It also allows the `Mcp-Method` and `Mcp-Name` request headers, which the stateless era
requires, so browser clients can use both eras.

Bundles that introduce their own API headers add them the same way, by registering a
`Shopware\Core\Framework\Api\Cors\CorsHeaderProviderInterface` service. The lists are
global rather than per-route because preflight requests are answered before routing.

## Sessions

The server assigns a session ID (UUID) on `initialize` and returns it in the
`mcp-session-id` response header. A malformed `mcp-session-id` request header is
rejected with HTTP 400 before it reaches the transport.

Each MCP server owns its own session store — `mcp.server.store_api.session.store` here,
`mcp.server.admin.session.store` for the Admin API. They must stay separate: session ids are
not namespaced per server and the SDK accepts any id present in the store, so a shared store
would make a session minted on one endpoint valid on the other.

Both default to a file-based store under `%kernel.cache_dir%/mcp-sessions/<server>`. For
multi-worker or multi-server deployments, configure a `session` store per server in
`packages/mcp.php` (`cache` or `framework`), or override the service with an implementation of
`Mcp\Server\Session\SessionStoreInterface` backed by shared storage (e.g. Redis).

## Built-in Capabilities

| Name | Type | Description |
|------|------|-------------|
| `shopware-store-api-context` | Tool | Returns the current session metadata: sales channel ID, context token, language, currency, and customer authentication state |
| `tool-result` (`shopware://tool-result/{id}`) | Resource template | Reads a tool result too large to return inline (about 100 KB of data) that a previous call stored and linked with `resource_link`. The link is signed for the sales channel and the `sw-context-token` of the call, and expires after an hour. A call without `sw-context-token` gets its result inline, because a token minted for that one request could never read it back |

## Known Limitations

### Cache bypass

MCP tools that call service-layer code directly (e.g. `ProductListingLoader`, route loaders)
bypass the HTTP-level full-page cache that normally sits in front of Store API routes. This
is intentional. AI agents need fresh, consistent data. Tool authors should keep it in
mind when implementing tools that feed from high-traffic cached routes, as repeated MCP calls
will hit the database/service layer directly rather than the cache.

### No automatic discovery

There is currently no automatic discovery mechanism for AI agents visiting the default
Shopware storefront. A storefront visitor does not automatically expose the MCP endpoint
URL, the sales channel access key, or a usable context token to an external agent.

Missing pieces for full autonomous storefront agent support:
- No `/.well-known/` advertisement of the MCP server URL or credentials
- No session-to-context-token bridge for storefront PHP session visitors

This gap is addressed by the **UCP (Unified Commerce Platform) SDK**, which provides
the discovery and authentication flow on top of this endpoint. Without UCP, this endpoint
is most useful for:

- **Headless commerce** setups where the client already holds a `sw-access-key` and `sw-context-token`
- **Developer tooling** with pre-configured credentials
- **Plugin development**: build and test Store API MCP tools locally before UCP integration

### No storefront session bridge

A visitor on the default Shopware storefront has a PHP session but no `sw-context-token`
that an external agent can directly use. A future integration (e.g. a JavaScript snippet
embedding the current session's context token) would be needed to bridge this gap for
embedded AI experiences directly inside the storefront.
