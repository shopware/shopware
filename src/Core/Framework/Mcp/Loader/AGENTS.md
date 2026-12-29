# MCP Loaders

## Purpose
Loaders extend the MCP SDK's capability discovery to include tools, prompts, and resources from Shopware apps. Three concrete loaders (`AppMcpToolLoader`, `AppMcpPromptLoader`, `AppMcpResourceLoader`) extend `AbstractAppMcpLoader`, which fetches the active apps' features and hands each one to `registerCapability()`; it also provides the `capabilityName()` (prefixes the app name) and `resolveDescription()` helpers.

## Plugin integration
Plugins register MCP tools by tagging services with `shopware.mcp.tool` in their DI XML. At compile time, `McpToolDiscoveryCompilerPass` does two things:

1. Re-tags the service `shopware.mcp.tool` → `mcp.tool` so it is wired into the DI container and service locator.
2. Assigns the class to the Admin API server through the MCP bundle's `mcp.servers.elements` parameter, so the bundle registers it on `mcp.server.admin.builder` and the tool appears in the live HTTP registry — not just in `debug:mcp`.

Plugin lifecycle is fully respected: the service only exists in the container when the plugin is installed and active.

## App integration
Apps declare tools in `Resources/mcp.xml`:

```xml
<mcp xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
    <mcp-tools>
        <mcp-tool name="sync-orders" url="https://app.example.com/mcp/sync-orders" read-only="false">
            <label>Sync Orders</label>
            <label lang="de-DE">Bestellungen synchronisieren</label>
            <input-schema>
                <property name="since" type="string" description="ISO date" required="true"/>
            </input-schema>
        </mcp-tool>
    </mcp-tools>
</mcp>
```

### Pipeline
1. `McpToolFeatureDefinition` parses the XML against `mcp-1.0.xsd`, stores tools as `app_feature` rows (type `mcp_tool`) during app install/update, and rejects the install when a tool's `<required-privileges>` are missing from the manifest `<permissions>`, or when a `read-only="true"` tool is also `destructive="true"` or requires a non-read privilege, or when a `destructive="false"` tool requires a `:delete` privilege
2. `AppMcpToolLoader` (tagged `mcp.loader`) reads active app tools from app feature storage at server build time
3. Tool calls are proxied to the app webhook via `AppMcpCapabilityExecutor` with HMAC signing

### Reserved name enforcement
App tool names are automatically prefixed with the app name (e.g., `my-erp-sync-orders`). If the resulting name starts with `shopware-`, the tool is silently skipped and a warning is logged. This prevents apps from overriding built-in core tools.

### Response format
App tool responses should follow the same envelope convention as core tools:
```json
{"success": true, "data": {...}}
{"success": false, "error": "message"}
```
`AppMcpCapabilityExecutor` logs a warning when an app response is missing the `success` key.

A non-2xx status, on the subrequest and the HMAC path alike, makes the call fail:
- A body that is already the failure envelope (`"success": false`) is passed on unchanged, so the app's message and code reach the client.
- Any other body becomes `{"success": false, "error": "...", "code": "app_error"}` (`McpToolError::APP_ERROR`).
  The message names only the HTTP status, for a 4xx and a 5xx alike.
  The body is not passed on: Shopware's `{"errors": [...]}` response puts the exception message into `detail`, which can carry SQL or other internals.
  The status and the `detail` (or `title`) of the first error are logged on the `mcp` channel.
  An app that wants the client to see its message answers with the failure envelope above.
- An empty or whitespace-only body with a 2xx status fails with `app_error` too.
  The message names the status, so a `204` and an empty `200` can be told apart.
- A connection error, timeout or exception from the subrequest fails with `app_error` as well.
  The message is generic (`could not be reached` / `internal execution failed`); the exception message can carry hosts or SQL, so it is only logged.
- What is logged is sanitized first, because an app decides what its error says: the URL loses user info, query and fragment, URLs inside a message lose them too, bearer and basic credentials, the rest of an `Authorization` or `Cookie` header line, and the value of any key ending in `password`, `secret`, `token`, `api_key`, `private_key`, `signature` and similar (`client_secret=`, `access_token: ` too, a quoted value up to its closing quote) become `[redacted]`, email addresses become `[email]`, control characters become spaces so a message cannot forge a log line, and the message is cut to `AppMcpCapabilityExecutor::MAX_LOGGED_ERROR_LENGTH` (1000) characters.

Tools render the failure envelope with `isError: true`; prompts and resources throw their `appPromptFailed` / `appResourceFailed` exception.

### Webhook payload
The `AppMcpCapabilityExecutor` sends a JSON POST body with this structure:
```json
{
  "tool": "my-erp-sync-orders",
  "arguments": { ... },
  "source": {
    "url": "https://shop.example.com",
    "shopId": "abc123",
    "appVersion": "1.2.0"
  }
}
```
- `shopId` identifies the Shopware instance (from `ShopIdProvider`)
- `appVersion` is the installed version of the app
- The request is signed with HMAC-SHA256 via `RequestSigner`
- Successful executions are logged at `debug` level; failures at `error` level

### Internal URL dispatch (serverless app scripts)

App tools whose `url` starts with `/` are dispatched as Symfony subrequests instead of outbound Guzzle calls. This enables apps to serve tool logic via `/api/script/{path}` without an external server.

**How `AppMcpCapabilityExecutor` routes calls:**
- URL starts with `/` → `executeSubRequest()`: matches the route, creates a POST subrequest, sends `{"arguments": ...}` as a JSON body, inherits auth headers from the parent MCP request, returns the response body (or a failure envelope for an error response, see "Response format").
- URL starts with `http`/`https` → existing HMAC-signed Guzzle POST to external webhook. HMAC signing is skipped when `appSecret` is null (apps without `<setup>` that use internal URLs).

**Why a JSON body:** `JsonRequestTransformerListener` also runs for subrequests and parses a body with `Content-Type: application/json` into the `request` ParameterBag, so `hook.request.request.all('arguments')` returns the array in Twig scripts.
The executor sets that content type on the subrequest itself.

**Secret filter:** each loader skips capabilities of apps without a secret in `registerCapability()`; `AppMcpToolLoader` still includes tools with an internal URL (starts with `/`).

### Classes
- `AbstractAppMcpLoader` -- base class implementing `LoaderInterface`: fetches the typed features from app feature storage and provides `capabilityName()` / `resolveDescription()` helpers for concrete loaders
- `AppMcpToolLoader` -- reads `mcp_tool` features from app feature storage, registers tools, enforces reserved `shopware-` prefix, honors the `shopware.mcp.allowed_tools` compile-time allowlist
- `AppMcpPromptLoader` -- reads `mcp_prompt` features, registers prompts
- `AppMcpResourceLoader` -- reads `mcp_resource` features, registers resources
- `AppMcpCapabilityExecutor` -- branches on URL prefix: `/` → subrequest (no HMAC); `http(s)://` → HMAC-signed Guzzle POST. Used by all three loaders to invoke app capabilities. Returns the response body, or a failure envelope for an error response (see "Response format").
