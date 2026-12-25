# Shopware MCP Server

## Overview
This module implements a Model Context Protocol (MCP) server for Shopware, enabling AI clients (e.g., Claude Desktop, Cursor) to interact with the Shopware platform through a standardized protocol.

## Status
**Experimental** -- marked `@experimental stableVersion:v6.8.0` (API may change until 6.8.0). Always enabled; there is no feature flag to toggle.

## MCP capabilities

The MCP protocol defines three capability types. Each serves a different purpose:

### Tools
Actions the AI client can invoke. Tools execute logic and return results. Think of them as API endpoints the AI can call.
- **Triggered by**: the AI client decides when to call them
- **Can have side effects**: yes (writes, deletes, command execution)
- **Examples**: `shopware-entity-search`, `shopware-entity-upsert`, `shopware-order-state`
- **Attribute**: `#[McpTool(name: '...', description: '...')]`
- **Implementation**: `__invoke()` returns an `McpToolResult` (`Shopware\Core\Framework\Mcp\Result\McpToolResult`)

### Prompts
Pre-written instructions the AI client can request to get context. Prompts help the AI understand the system before it starts working.
- **Triggered by**: the AI client requests them during setup or when it needs guidance
- **Can have side effects**: no, read-only text
- **Examples**: `shopware-context` -- explains the data model, criteria format, and best practices
- **Attribute**: `#[McpPrompt(name: '...', description: '...')]`
- **Implementation**: `__invoke()` returns an array of `['role' => '...', 'content' => '...']` messages

### Resources
Static data the AI client can read. Resources are identified by URIs and provide reference data without executing logic.
- **Triggered by**: the AI client reads them like files
- **Can have side effects**: no, read-only data
- **Examples**: `shopware://entities`, `shopware://sales-channels`, `shopware://state-machines`, `shopware://business-events`, `shopware://flow-actions`
- **Attribute**: `#[McpResource(uri: '...', name: '...', description: '...')]`
- **Implementation**: `__invoke()` returns `['uri' => '...', 'mimeType' => '...', 'text' => '...']`
  or, for a resource with its own cache TTL, `McpResourceCacheHint::read([...], $requestContext, <ttl>)` (see "Cache hints")

### When to use which
| Need | Use |
|---|---|
| AI should be able to query/modify data | Tool |
| AI needs instructions on how to use the system | Prompt |
| AI needs static reference data (lists, schemas) | Resource |

## Tool discovery: three routes, one of them universal

The Admin API endpoint uses progressive disclosure: `tools/list` advertises only a small set (`shopware-tool-search`, `shopware-toolsets-list`, `shopware-toolset-enable`, plus anything the connection advertises up front or has enabled), not the full catalogue. There are three ways to reach a deferred tool, and they differ in what they demand of the client:

- **Connect-time selection (works on every client).** Naming toolsets in the MCP URL as `?toolsets=state,media` or `?toolsets=all`, on `/api/_mcp` and `/store-api/_mcp` alike, advertises those tools from the first `tools/list` of the connection. The only client behaviour this relies on is posting to the URL it was configured with, which is the Streamable HTTP transport itself. `McpRequestedToolsetResolver` reads the parameter off the main request, and `McpToolsetRegistry::advertisedToolsForNames()` validates it and resolves `all`. The result is paginated like any other list (`shopware.mcp.pagination_limit`, 50), so a client that ignores `nextCursor` sees the first page only — a constraint `?toolsets=all` can reach once enough apps contribute toolsets.
- **`shopware-toolset-enable` + `listChanged` (only for clients that re-read `tools/list`).** Enabling a toolset stores it on the session, advertises its tools, and emits a `tools/listChanged` notification. The notification is advisory: a client MAY refresh, and nothing obliges it to. claude.ai reads `tools/list` once per connection and ignores the notification, so an enable mid-conversation never becomes visible there. Claude Code re-lists but does not re-index its deferred-tool store ([claude-code#66084](https://github.com/anthropics/claude-code/issues/66084)). Treat this path as an optimisation for well-behaved clients. On the stateless era (2026-07-28) there is no session to keep a toolset in, so `shopware-toolset-enable` and `shopware-toolsets-list` are not advertised there (`McpProtocolEra::HIDDEN_ON_STATELESS_ERA`, filtered in `McpAllowlistListRequestHandler` before paginating). A client that kept either name from a handshake connection and calls it directly gets `isError` pointing to `?toolsets=` and `shopware-tool-search`; both tools answer that way, because a tool the era does not list is not callable on it either. The stateless `server/discover` instructions (`McpServerInstructions`), the stateless `shopware-context` prompt and the stateless `shopware-tool-search` result name the same two ways instead, and the search result carries the `toolset` of every match. The SDK builds `server/discover` from the same configured instructions as `initialize`, so both controllers swap the shipped text for its stateless twin in non-streamed JSON `server/discover` answers; this is a workaround until mcp/sdk supports instructions per protocol era, and it leaves instructions a project configured itself alone. Removing toolset enable on both eras is tracked in [#22049](https://github.com/shopware/shopware/issues/22049).
- **`shopware-tool-search` inline definitions (only for tool-search-capable clients).** Search returns full tool definitions inline. This requires the client to promote inline results into its callable set. Anthropic expands a `tool_reference` only for tools already present in the request's top-level `tools` array, so a tool that was never advertised cannot be promoted this way. `tools/call` itself never blocks an allowlisted tool for being unadvertised, so the server never dead-ends, though a client that treats `tools/list` as the immutable callable set will loop. The `shopware-tool-search` result of both endpoints carries a `_meta.usage` hint pointing at the enable path on the handshake era and at `?toolsets=` on the stateless era.
  A query longer than `AbstractToolSearchTool::MAX_QUERY_LENGTH` (1000) characters is refused with `invalid_arguments` before the search runs, because the search takes time in proportion to the query length (about 7 seconds for 1 MB).

Every registered tool belongs to a group, and group membership is the single source of truth for visibility. The `discovery` group holds the always-advertised meta-tools (`shopware-tool-search`, `shopware-toolsets-list`, `shopware-toolset-enable`) and is never an enable-able toolset; it is the only thing on a fresh `tools/list` of a connection without `?toolsets=`. The Admin endpoint adds one more tool to the `discovery` group, `shopware-mcp-feedback` (see "Feedback tool" in `Tool/AGENTS.md`), so that an agent that is stuck always finds it. It is the exception to "never an enable-able toolset" only in that it is advertised up front; unlike the three meta-tools it is subject to the allowlist and the `shopware.mcp.feedback_tool_enabled` switch. Every other tool is **deferred** — advertised only once its toolset is enabled — so no domain tool can leak into the default surface and the model is forced through discovery. Core and plugin tools declare their group with `#[McpToolGroup]` at compile time (`McpToolDiscoveryCompilerPass` derives `shopware.mcp.advertised_tools` from the `discovery` group); app tools (loaded at runtime, so they carry no attribute) are grouped under their owning app's technical name via `AppMcpPrivilegeProvider::getAppToolGroups()`, so each app forms its own toolset. Anything still without a group falls to the `other` catch-all, which is itself an enable-able toolset so that no allowlisted tool is ever reachable through `shopware-tool-search` alone.

The `discovery` group is reserved for the three meta-tools and the feedback tool (`McpToolsetRegistry::DISCOVERY_META_TOOLS`). A plugin or bundle tool that claims it is moved to `other` at compile time, `bin/console debug:mcp` lists it with a warning, and the `shopware.mcpReservedToolGroup` PHPStan rule reports it during development. An extension that needs its tools on the first `tools/list`, for example for a proxy endpoint, selects its own toolset with `?toolsets=` instead, as agentic-commerce does on `/ucp/mcp`.

### Toolset descriptions

`shopware-toolsets-list` shows one description per toolset, and a model reads it to decide which toolset to enable.
Set it with the optional `description` argument of `#[McpToolGroup]`:

```php
#[McpTool(name: 'swag-report-revenue', description: '...')]
#[McpToolGroup('swag-report', description: 'Revenue, bestseller and customer reports for a date range. Enable it for questions about sales figures.')]
class RevenueReportTool
```

- Describe the toolset, not the tool: which tasks it covers and when to enable it.
  Keep it to one or two sentences, because it is sent on every `shopware-toolsets-list` call.
- Set it on one tool of the group.
- Extensions may add tools to a core group, such as `entity`, but cannot change its description.
  A description from a core bundle (`Shopware\Core`, `Shopware\Storefront`, `Shopware\Administration`, `Shopware\Elasticsearch`) always wins for its group, and an extension description for that group is ignored and logged at container build.
  Separately versioned plugins such as Commercial count as extensions.
- An extension can describe only a group no core tool describes.
  If two extensions describe the same group differently, the tool whose name sorts first wins and the conflict is logged.
- Without a description the toolset gets a generated one (`Tools explicitly assigned to the "<group>" MCP tool group.`), which gives a model little to route on.
- A description is used only while every tool of the toolset is visible.
  When the caller's allowlist hides some of its tools, the toolset gets the generated description instead, so it never promises a tool the caller cannot use.
- A tool that claims the reserved `discovery` group loses its description together with the group.
- App toolsets (`mcp.xml`) cannot carry a description yet; they always get the generated one.

`McpToolAnalysisCompilerPass` collects the descriptions per scope into `shopware.mcp.tool_group_descriptions` and `shopware.store_api_mcp.tool_group_descriptions`.
Store API tools also carry the SDK tag `mcp.tool`, so the Admin scope leaves them out, and a Store API description never reaches the Admin toolsets.
`McpToolsetRegistry` puts them into the toolset entries that `shopware-toolsets-list` and `shopware-toolset-enable` return.

The Store API endpoint (`/store-api/_mcp`) uses the same progressive disclosure via its own toolset meta-tools (`StoreApiToolsetsListTool` / `StoreApiToolsetEnableTool`) and a `store-api` toolset group, and its `shopware-tool-search` carries the same `_meta.usage` hint. Both endpoints' server `instructions` (returned in every `initialize` response) point clients at `shopware-tool-search` as the discovery entry point when no advertised tool matches the requested action.

## Architecture
- **Transport**: HTTP via Symfony MCP Bundle (`/api/_mcp`), authenticated through Shopware's Admin API OAuth stack
- **Context**: `McpContextProvider` bridges the authenticated HTTP request into the MCP tool execution layer
- **Tools**: Single-responsibility PHP classes with `#[McpTool]` attributes, registered via PHP service definitions (`mcp.php`)
- **Tool results**: the wire format of a tool result, including whether it is too large to send inline and is stored behind a `resource_link`, is decided only in `McpToolResultRenderer`, never in a tool. The negotiated protocol revision picks the format (`McpToolResultCapabilities`): the MCP format since 2025-06-18, the deprecated `{"success": …}` envelope before. See "What the client receives" in `Tool/AGENTS.md`
- **Availability**: always enabled (no feature flag); services are present whenever `symfony/mcp-bundle` is installed

### List change notifications

Clients learn about changed tool, prompt and resource lists through `notifications/*/list_changed`. On the handshake era the notification is never sent live: `McpListChangedNotifier` appends it to the session's outgoing queue in the session store, and the client receives it with its next request.

- **Installation-wide changes are pulled, not pushed.** An app install, update, activation, deactivation or removal (`AppMcpCapabilityLifecycleSubscriber`) and an edit of an integration's or user's MCP allowlist (`McpAllowlistChangeSubscriber`, on the DAL write, so the allowlist actions, the entity and Sync APIs and repository writes all count) call `McpListChangedNotifier::notify()`, which increments one version per changed list in the `mcp_list_version` table (`McpListVersions`). After every Admin API MCP request, `McpServerController` calls `syncSession()`, which compares those versions with the ones stored in the session data (`shopware_list_versions`) and queues `list_changed` for the lists that moved. A new session starts at the current versions.
- **Removals notify once the app is gone.** `AppManager` dispatches `AppDeactivatedEvent` and `AppDeletedEvent` before it switches the app off or deletes it. `AppMcpCapabilityLifecycleSubscriber` records the app's capabilities at that point and calls `notify()` only on the `app.written` event that stores `active: false` or on the `app.deleted` event. A client that refreshes its lists on the notification therefore no longer sees the app. Install, update and activation notify right away, because their events fire after the app is stored and active.
- **Session-local changes are queued directly.** `shopware-toolset-enable` sets `McpListChangedNotifier::PENDING_TOOLS_LIST_CHANGED_ATTRIBUTE`, and the controller calls `notifySession()` for that session only.
- **Both run after `Server::run()`**, because the SDK saves its in-memory session at the end of the run and would otherwise overwrite the queued notification.
- **Only the Admin API server compares versions.** App capabilities are only registered there, so the Store API notifier has no `McpListVersions` and only handles toolset enables.
- **The stateless era has no session to queue into.** With `shopware.mcp.protocol_era.admin: auto` (the default), the Admin API server gets `McpListVersionsNotificationBus` as its SDK notification bus, which `subscriptions/listen` streams read.
  The bus has no backlog of its own: its cursor packs the three list versions, and `since()` announces each list whose version moved.
  A failing read never ends a stream: the next successful read announces every list when the stream opened without versions, otherwise the stream stays at its cursor.
  The stream polls every 250 ms, and the bus reads the versions through a `cache.app` entry that lives one second, so a change reaches an open stream within about a second, from any process and any host, with one table read per host and second.
  `publish()` bumps the version, so the SDK's registry events end up in the same table as `notify()`; `notify()` only bumps and does not publish a second time.
  The Store API server has no bus and does not announce `listChanged` on `server/discover`: its lists only change per session.
  `StoreApiMcpServerController::declineListen()` answers a Store API `subscriptions/listen` with "method not found" before a stream opens, so it holds no worker.
  Remove it once mcp/sdk ^0.10 ends a stream that can carry nothing right after its acknowledgment ([php-sdk#618](https://github.com/modelcontextprotocol/php-sdk/pull/618)).
- **Each open listen stream holds one PHP-FPM worker** for the subscription lifetime of 25 seconds (`McpServerBuilderCompilerPass::SUBSCRIPTION_LIFETIME`), on the Admin API server, below the common `max_execution_time` of 30 seconds. The SDK default of 30 seconds would let the worker be killed before the stream closes.
  The SDK keeps a stream open for the full lifetime even when the client asked for no notification the server offers.
  `McpListenStreamTest` covers the bump from another process and the flushed first frame through the kernel; a real web server needs the manual check below.
- **Manual check behind PHP-FPM.** Make sure `protocol_era.admin` is not set to `legacy` (`auto` is the default), open a stream with `curl -N` (POST `subscriptions/listen` with `notifications.toolsListChanged: true`, the `MCP-Protocol-Version: 2026-07-28` and `Mcp-Method` headers and the `_meta` envelope), then run `bin/console app:install --activate <app with MCP tools>` or `app:deactivate` on the CLI.
  The `notifications/subscriptions/acknowledged` frame must arrive at once, and `notifications/tools/list_changed` within about a second of the command, on the filesystem cache and on Redis.
  If frames only arrive when the stream ends, the web server buffers the response (`X-Accel-Buffering: no` is sent for nginx).
- **The capabilities are stated, not detected.** `McpServerBuilderCompilerPass::applyCapabilities()` sets them per server, because the SDK announces `resources.subscribe` for every server with resources and nothing in Shopware publishes `notifications/resources/updated`.
  A server that gains a kind of capability, for example prompts on the Store API, has to be added there.
- **The `initialize` answer declares `listChanged` for every advertised list, on both servers.**
  mcp/sdk 0.9 strips the flag from every `initialize` answer, because it delivers list changes only through `subscriptions/listen` of the stateless era.
  `McpHandshakeListChangedSubscriber` sets it again on the SDK's `ResponseEvent`.

Invariants:
- No state per server and no list of session ids. Every server reads the same versions from the database and writes only to the session store the SDK already uses, so this works with any session store and any number of servers, without a shared lock. The registry of session ids that this replaced had to be shared exactly as widely as the session store, which a compiler pass could only guess (#21284).
- A notification costs one write per change; checking costs one small read per request, plus a session write only when something changed.
- Don't add a mechanism that pushes to all sessions. It needs the list of sessions again. On the stateless era, clients read the SDK notification bus through `subscriptions/listen`, and the versions feed that bus (see `adr/2026-09-24-mcp-stateless-era-degradation-policy.md`).

### Protocol era default and tool order

- **Both endpoints default to `auto`.** `shopware.mcp.protocol_era.admin` and `shopware.mcp.protocol_era.store_api` serve the handshake revisions and the stateless `2026-07-28` revision from the same URL, and the client picks. Handshake clients need no change. `legacy` stays available as an explicit per-endpoint opt-out and pins the endpoint with `Builder::withoutModernEra()`.
- **The default lives in `Configuration.php` only.** No packaged YAML sets the era. `McpServerBuilderCompilerPass::protocolEras()` and `DebugMcpCommand` still fall back to `auto`, the default, when the parameter is missing altogether, which only happens in a container built without the framework extension.
- **`tools/list` is sorted by tool name, byte-wise (`strcmp`), on both eras and both endpoints.** The registry lists tools in registration order, which depends on the bundle and plugin load order and on the apps installed, so it can differ between shops and after an app is installed or removed. `McpAllowlistListRequestHandler::handleListTools()` sorts after the allowlist and toolset filter and before the pagination, so every page of one list is consistent and a cursor stays valid. Names are unique, so the order is total. Uppercase sorts before lowercase and `-` before letters, so `shopware-tool-search` is no longer first: do not rely on the position of a tool, look it up by name.
- **`McpCapabilityCatalog` already sorts by name** (tools), by URI (resources) and by name (prompts) for the capabilities API and `debug:mcp`. `prompts/list` and `resources/list` keep the registry order, because the spec asks for a deterministic order of tools only.
- **Tests.** `McpAllowlistListRequestHandlerTest` pins the order for several registration orders of core, plugin and app names on both eras. `McpDualEraConformanceTest` checks the sorted and stable list on both endpoints and both eras through the kernel, with a tool registered after the registry loaded.

### Request state on the stateless era

On 2026-07-28 a tool that needs input returns `InputRequiredResult`, and the client repeats the whole call with the answer and an opaque `requestState`.
mcp/sdk signs that state with one HMAC key (`request_state.key` of the bundle); it does not encrypt it, binds nothing to it and cannot rotate the key.
Without a key, `RequestContext::mintRequestState()` throws and every incoming `requestState` is refused.

- Shopware configures no key.
  A handler that asks once needs none, so core tools ask at most once per call and never call `mintRequestState()`.
- A one-time action (a confirmed delete, a state transition) is enforced by a stored record on the server, never by the state: signing does not make a state single-use.
  URL elicitation is planned this way, with a confirmation record bound to principal, tool and an argument digest ([#19972](https://github.com/shopware/shopware/issues/19972)).
- The first feature that needs state across rounds brings the key, as planned in [#22081](https://github.com/shopware/shopware/issues/22081): a dedicated `SHOPWARE_MCP_REQUEST_STATE_KEY`, one HKDF subkey per server, the binding of principal, method, tool and arguments, and features that switch off without the key.
  Do not derive it from `APP_SECRET`, store it in the database or generate it per process: a retry can reach another worker or host.
- The state is readable by the client, so it never carries personal data.

## Naming convention
All capability names use hyphen-separated prefixes (`a-zA-Z0-9_-` only, no dots):
- **Core**: `shopware-{name}` (e.g., `shopware-entity-search`, `shopware-entity-upsert`)
- **Plugin**: `{plugin-name}-{capability-name}` (e.g., `swag-admin-users-list-admins`)
- **App**: `{app-name}-{capability-name}` (e.g., `my-erp-sync-orders`)

`McpToolDiscoveryCompilerPass` enforces unique names per server and throws on conflicts. The `shopware-` prefix is reserved for core tools; `AppMcpToolLoader` skips app tools whose computed name starts with `shopware-`.

## Folder structure
- `AllowList/` -- Per-integration capability allowlist (`McpAllowlistProvider`, `McpAllowlistFilter`, `McpAllowlist`)
- `Attribute/` -- MCP-specific PHP attributes (`#[McpToolDependsOn]`, `#[McpToolRequires]`)
- `Authentication/` -- MCP authentication and exception listeners, `McpPrincipalResolver` (the principal of a request: `user-<id>`, `integration-<accessKey>`, `integration-<accessKey>-user-<id>`)
- `Context/` -- Context bridging (`McpContextProvider`, `StoreApiMcpContextProvider`)
- `Controller/` -- HTTP endpoints for MCP protocol (`McpServerController` admin, `StoreApiMcpServerController` store)
- `RateLimit/` -- `McpRateLimiter` wrapper around the core `RateLimiter` (per-scope keys + throttle translation)
- `Session/` -- Session helpers: `McpSessionIdValidator` (rejects malformed `mcp-session-id`), `McpSessionPrincipalBinding` (binds an Admin API session to the principal that sent `initialize`; another principal, or a session without one, gets the unknown-session `404`), `McpSessionCleanupSubscriber` (wipes the tool results a session stored and its toolset rows on session DELETE)
- `ScheduledTask/` -- Periodic GC: `McpToolsetSessionCleanupTask` (session-store liveness for `mcp_toolset_session`), `McpToolResultCacheCleanupTask` (age TTL for `mcp_tool_result_cache`; does not require a session store)
- `Tool/` -- Individual MCP tool implementations
- `Prompt/` -- System prompts for AI context
- `Resource/` -- Static MCP resources
- `Command/` -- CLI commands (`debug:mcp`)
- `Loader/` -- Extension loaders for app capabilities (`AppMcpToolLoader`, `AppMcpPromptLoader`, `AppMcpResourceLoader`, `AppMcpCapabilityExecutor`, `AbstractAppMcpLoader`)
- `docs/` -- Documentation: tool reference, examples, security, setup, extensibility, user stories

## Availability

The MCP server is **no longer feature-flag gated** — it is always enabled. Classes remain marked `@experimental stableVersion:v6.8.0`, so the API may still change until 6.8.0, but there is no `MCP_SERVER` flag to toggle.

The `=== null` null-checks on injected `mcp.*` dependencies in controllers/commands are a safety net for "`symfony/mcp-bundle` truly absent" (they resolve to `null` via `nullOnInvalid()`), **not** a feature-flag substitute. Because the bundle is in `require` and registered unconditionally in `config/bundles.php`, they never resolve to `null` in practice; the guards will be removed once MCP is stable (v6.8.0).

The Store API endpoint is switched on per sales channel with the system config `core.mcp.storeApiEnabled` (`StoreApiMcpServerController::CONFIG_KEY_ENABLED`), off by default.
A switched off sales channel gets `404` with `MCP__STORE_API_DISABLED` before the session ID check, the rate limiter and the protocol run.
Keep that order: the access key is public, so a switched off sales channel must not create sessions or use rate limit budget.
Integration tests that call `/store-api/_mcp` create their browser with `StoreApiMcpTestBehaviour::createStoreApiMcpBrowser()`, which switches the endpoint on for the new sales channel only.
Details are in `docs/store-api-mcp.md`.

## Cache hints

The 2026-07-28 revision (SEP-2549) puts `ttlMs` and `cacheScope` on `server/discover`, the four list methods and `resources/read`.
mcp/sdk 0.9 adds them only on that revision, in `Rev2026Codec`; answers on the handshake revisions up to 2025-11-25 carry none.
The hints are fields of the JSON-RPC result, not HTTP headers, and every request that receives them is a `POST`, so no HTTP cache or reverse proxy stores an answer.

- **Policy**: `servers.<name>.cache` in `Resources/config/packages/mcp.php`, the same for both servers.
  Default `private` with `ttlMs: 0`; `server/discover`, `tools/list`, `prompts/list`, `resources/list` and `resources/templates/list` are `private` for 60 seconds.
  The list TTL is the fallback for clients that do not follow `subscriptions/listen`, so an allowlist change also reaches a client that does not listen within a minute.
- **Reference resources**: `resources/read` stays at 0, because it also reads stored tool results and app resources.
  The reference resources return a `ReadResourceResult` with their own TTL through `McpResourceCacheHint`: one hour for `shopware://state-machines`, which only change with a deployment, and 60 seconds for everything an app install or a shop configuration change can alter (`shopware://entities`, `shopware://business-events`, `shopware://flow-actions`, `shopware://currencies`, `shopware://languages`, `shopware://sales-channels`).
  `shopware://extensions` stays at 0: an agent that installs an extension reads it right after.
  `McpResourceCacheHint` sets the hints only when the request is on a modern revision, so handshake answers stay byte for byte as before.
- **Never `public`.** The allowlist of the integration or user and `?toolsets=` shape the lists, and every resource is read with the caller's credentials.
  `public` lets a shared cache hand one caller's answer to another.
  `McpCachePolicyConfigTest` fails if any cacheable method of either server becomes `public`.
- **Rate limiting**: `McpRateLimiter` counts every request before the protocol runs, cached or not.
  A client that honours the hints sends fewer `tools/list` and reference reads, so it uses less of its bucket; the limits need no change.
  A client that ignores them is limited as before.

## Conventions
- All classes use `@experimental stableVersion:v6.8.0` annotation
- All classes use `#[Package('framework')]` attribute
- Tools return an `McpToolResult`; a string result is deprecated and reported by the `shopware.mcpToolLegacyStringResult` PHPStan rule; return plain text with `McpToolResult::text()`
- Write tools default to `dryRun=true` for safety. Dry-run runs in a `DryRunScope`: it sets `Context::DRY_RUN` and `SKIP_TRIGGER_FLOW`, so no flow, written event, success callback, webhook, bus message or mail leaves the transaction (see `Tool/AGENTS.md`)
- Bulk writes go through `shopware-entity-sync` (`SyncService`, the Admin API sync endpoint) instead of a loop of single-entity writes. Its privileges are declared with `operationsArgument`, a dry run covers the whole batch in one transaction, and it rejects `indexingBehavior=disable-indexing`; see "Bulk writes" in `Tool/AGENTS.md`
- Entity tools validate entity existence with `registry->has()` before ACL checks to provide clear error messages
- Service IDs use FQCN; tags include `mcp.tool` for SDK discovery
- Tools declare prerequisites with `#[McpToolDependsOn('other-tool-name')]` (repeatable) — the allowlist UI auto-expands these when a user enables a tool; `debug:mcp` shows them in the Dependencies column
- Tools declare required ACL privileges with `#[McpToolRequires]` (repeatable), **enforced** by the tool executor (`McpToolPrivilegeReferenceHandler`) before `__invoke()`, so a tool does not check a privilege it declares; the DAL still checks the ACL of every repository call. A privilege that is not needed by every call is declared with `whenArgument`, `exceptDryRun`, `recordsArgument`, `recordsArgument` with `entityKey` when every record names its own entity, `operationsArgument` or `modeArgument`, see `adr/2026-12-03-mcp-conditional-privileges.md`. The attribute is used by `debug:mcp` (Privileges column), the API (`/_action/mcp/tools`), and the Admin UI to help operators configure roles correctly
- Privileges are declared, see "Declaring privileges" below

### Declaring privileges

Every Admin API tool declares exactly one of two attributes on its class.
`#[McpToolRequires]` lists the ACL privileges it needs.
`#[McpToolRequiresNoPrivilege(reason: '...')]` is the explicit opt-out for a tool that reads no shop data, such as the three discovery meta-tools.
Only `#[McpToolRequires]` is enforced. The opt-out grants nothing: it is not shown in `debug:mcp` or the capabilities API, a tool with it simply has no privileges listed and nothing to check, and the DAL still checks the ACL of every repository call.
An opt-out tool that works on one entity names its parameter with `entityParam`, such as `shopware-entity-schema`; only the tool search reads it, to match the entity a query names.
PHP attributes are not inherited, but a subclass registered in place of a tool keeps the tool's name.
So a subclass that declares neither attribute gets the ones of its nearest ancestor that declares one, and its own `#[McpToolRequires]` replace them.
`#[McpToolRequiresNoPrivilege]` on the subclass drops them, and `#[McpToolDependsOn]` is inherited the same way.
The entity parameter the tool search reads follows the same declaration.
A subclass that overrides `__invoke()` must keep the parameters an inherited rule reads, or the container build fails and names the ancestor.
`#[McpToolGroup]` is not inherited yet.

Store API tools declare neither ACL attribute nor call `requirePrivilege()` or `requirePrivilegeResult()`, because Admin ACL privileges do not exist in a sales channel context.
For the same reason, they do not inherit `#[McpToolRequires]` from an ancestor.

PHPStan enforces this with two rules:

- `shopware.mcpAdminToolMissingRequires` (`McpAdminToolRequiresPrivilegeRule`) reports an Admin API tool with neither attribute, on itself or an ancestor, or with both.
- `shopware.mcpStoreApiToolAdminAcl` (`McpStoreApiToolAdminAclRule`) reports a Store API tool with `#[McpToolRequires]` or a `requirePrivilege()` or `requirePrivilegeResult()` call in its own class.
  Inherited calls are not followed. They are harmless, because `requirePrivilege()` always passes outside an Admin API context.

Both read the server from the container tags (`McpToolScopeResolver`), one service definition at a time.
A class registered on both servers gets both rules, so it can only use `#[McpToolRequiresNoPrivilege]`.
A class the container does not know is skipped.

### Tool metadata: `meta` vs dedicated attributes

Avoid adding a new PHP attribute for every MCP tool hint. Choose the smallest representation that keeps the concept clear and maintainable:

- Use `#[McpTool(..., meta: [...])]` for lightweight MCP descriptor hints that are simple scalar values, experimental, client-facing, or only consumed near tool discovery/advertisement. Examples: ranking/search hints, visibility hints. (Advertisement visibility itself is **not** a `meta` hint — it is derived from the `#[McpToolGroup]`; the `discovery` group is advertised, everything else is deferred.)
- Use a dedicated Shopware attribute only when the concept is first-class in Shopware, needs structured typing or validation, is repeatable, is consumed by several subsystems, or should be discoverable without parsing arbitrary string keys. Examples: `#[McpToolDependsOn]` and `#[McpToolRequires]`.
- Behaviour hints for clients (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`) go into the SDK's `annotations:` argument of `#[McpTool]` (`ToolAnnotations`), neither `meta` nor a Shopware attribute. Every core tool declares them; the rules and the table are in `Tool/AGENTS.md`.
- Do not duplicate the same concept in both places. If `meta` grows validation rules, multiple consumers, or cross-cutting behavior, consider promoting it to an attribute in a follow-up. If an attribute is just a single optional scalar with one consumer, prefer `meta` instead.
- Before adding a new attribute, document why `meta` is not enough in the PR description or nearby tests. Attribute sprawl makes tool declarations harder to scan.

#### Deprecating a tool

Mark a deprecated tool with two `meta` keys, `McpCapabilityCatalog::META_DEPRECATED` and `McpCapabilityCatalog::META_REPLACED_BY`:

```php
#[McpTool(
    name: self::NAME,
    description: 'Deprecated, use shopware-state-transition instead. ...',
    meta: [McpCapabilityCatalog::META_DEPRECATED => true, McpCapabilityCatalog::META_REPLACED_BY => 'shopware-state-transition'],
)]
```

- `deprecated` counts only when it is `true`; `replacedBy` is the name of the replacing tool and is optional.
- The capabilities API (`/api/_action/mcp/tools`) returns both as `deprecated` (bool) and `replacedBy` (tool name or null) on every tool entry, and the MCP allowlist in the Administration shows a "Deprecated" badge for them.
- MCP clients receive the same keys in the tool's `_meta` from `tools/list`.
- Keep saying it in the `description` too: a model reads the description, not `_meta`.

## Validating capabilities are loaded

Two things have to hold: the service carries the DI tag, and it is assigned to a server.

### One layer: the DI tag
The DI tag is all that is required, for core, in-tree bundle, plugin and third-party bundle tools alike. The MCP bundle collects every service tagged `mcp.tool` at container compile time, reads its `#[McpTool]` attribute and registers it on a server. There is no directory scanning: `scan_dirs` was removed when the bundle replaced the SDK's file-based discovery with compile-time container registration (mcp-bundle 0.12).

Plugin lifecycle is respected: if the plugin is inactive the service is absent from the container and the tool is not registered.

### Which server a tool lands on
Each MCP server declares in `packages/mcp.php` which capabilities it exposes, as namespace prefixes — `Shopware\Core\Framework\Mcp\` and `Shopware\Storefront\Mcp\` for the Admin API server, `Shopware\Core\System\SalesChannel\Mcp\` for the Store API one. A capability outside those namespaces (any plugin or third-party bundle) cannot be named by a prefix, so `McpToolDiscoveryCompilerPass` assigns it explicitly: it appends the class to the bundle's `mcp.servers.elements` parameter, plugin capabilities going to the Admin API server. A capability assigned to no server is silently absent; both `bin/console debug:mcp` (in its footer) and `bin/console debug:mcp --native` report those.

### Verification methods

| Method | What it covers | When to use |
|---|---|---|
| `bin/console debug:mcp` | Both registries (admin + store-api) — same source as the HTTP endpoints | Quick manual check during development |
| `bin/console debug:mcp --native` | The MCP bundle's own view: configured servers and clients, prompts and resources, and capabilities assigned to no server | Checking a prompt or resource, or why a capability does not show up |
| `McpCapabilityDiscoveryTest` | HTTP → `tools/list` (full kernel) | CI — authoritative end-to-end check |
| `McpServiceRegistrationTest` | DI layer only | Fast integration-level guard that every MCP service is registered in the container |

`bin/console debug:mcp` uses the same `Registry` instances as the HTTP endpoints (populated by calling `Builder::build()` per scope), so it shows core tools, plugin tools, app tools, and Store API tools in one view, grouped per endpoint. It lists tools only, with the Shopware data the bundle's command has no equivalent for; prompts and resources are listed by `--native`. Use `--scope=api` or `--scope=store-api` to narrow it to one endpoint.

**`McpCapabilityDiscoveryTest`** (`tests/integration/Core/Framework/Mcp/McpCapabilityDiscoveryTest.php`) boots the full kernel, authenticates, and calls the live MCP HTTP endpoint. It is the authoritative check that mirrors what the MCP Inspector does interactively. Add new capability names to its `expectedTools()` / `expectedPrompts()` / `expectedResources()` lists when adding new core capabilities.

## Extensibility
- **Plugins**: Tag services with `shopware.mcp.tool` -- `McpToolDiscoveryCompilerPass` re-tags them as `mcp.tool` and assigns them to the Admin API server, so they appear in both `debug:mcp` and the HTTP endpoint. Use `McpToolResponse` for consistent error handling and response formatting.
- **Third-party Symfony bundles**: Same `shopware.mcp.tool` tag mechanism as plugins -- `McpToolDiscoveryCompilerPass` handles it. See `custom/bundles/SwagMcpExampleBundle/` for a worked example.
- **Apps**: Declare capabilities in `Resources/mcp.xml` -- parsed and stored in the generic `app_feature` table by the respective feature definition (`McpToolFeatureDefinition`, `McpPromptFeatureDefinition`, `McpResourceFeatureDefinition`), loaded at runtime by the corresponding Loader (`AppMcpToolLoader`, `AppMcpPromptLoader`, `AppMcpResourceLoader`). App tool webhook payloads include `shopId` and `appVersion` in the `source` object. **App tools also support internal dispatch via `/api/script/{path}` -- see the Serverless app tools section below.**
- **In-tree Shopware bundles** (Storefront, etc.): Tag with **`mcp.tool`** directly (not `shopware.mcp.tool`), and make sure the class sits under a namespace the Admin API server's `registry` prefixes in `packages/mcp.php` cover -- otherwise add it there.
- **Reserved prefix**: The `shopware-` prefix is reserved for core tools. App tools with names starting with `shopware-` are skipped during loading.

## Serverless app tools (app scripts)

App MCP tools can use `/api/script/{path}` as their `url` — Shopware dispatches these as internal subrequests, removing the need for an external server or `<setup>` registration handshake.

### How it works

1. `AppMcpCapabilityExecutor` detects URLs starting with `/` and dispatches a Symfony subrequest instead of a Guzzle HTTP call.
2. Arguments are sent as the JSON body `{"arguments": {...}}`, which `JsonRequestTransformerListener` parses for the subrequest too, so Twig scripts can access them via `hook.request.request.all('arguments')`.
3. Auth headers from the parent MCP request are inherited — the subrequest runs in the integration's authenticated context, so DAL ACL is enforced normally.
4. `AppMcpToolLoader` includes apps without a secret when their tool URL starts with `/`.

### App script pattern

In `manifest.xml`, no `<setup>` block is needed. Declare entity permissions normally in `<permissions>`.

In `Resources/mcp.xml`, set `url="/api/script/{path}"` and optionally declare `<required-privileges>`:

```xml
<mcp-tool name="my-tool" url="/api/script/my-app-my-tool">
    <label>My Tool</label>
    <required-privileges>
        <privilege>product:read</privilege>
        <privilege>order:read</privilege>
    </required-privileges>
</mcp-tool>
```

Create the Twig script at `Resources/scripts/api-my-app-my-tool/script.twig`:

```twig
{% block response %}
    {% set args = hook.request.request.all('arguments') ?? {} %}
    {% set response = services.response.json({ success: true, data: { ... } }) %}
    {% do hook.setResponse(response) %}
{% endblock %}
```

### Caching

**Always use `/api/script/` (Admin API), never `/store-api/script/`.** Admin API scripts are POST-only, auth-required, and never HTTP-cached — correct for MCP tools where AI agents must receive current data. Store API scripts use Shopware's HTTP cache layer; if you must use one for MCP, add `{% do response.cache.disable() %}` before `hook.setResponse()` to prevent stale responses.

### Required privileges (`<required-privileges>`)

`<required-privileges>` in `mcp.xml` is the app-side equivalent of `#[McpToolRequires]` for plugins. It is **enforced** like the attribute: `McpToolPrivilegeReferenceHandler` reads it through `AppMcpPrivilegeProvider` before the app endpoint is called, and a call without a listed privilege fails with `missing_privilege`. The Admin UI also shows the declared privileges as chips in the integration allowlist and warns when the integration role is missing them. The DAL ACL inside the script applies on top.

`McpToolFeatureDefinition` validates at install/update time that every declared privilege appears in the app's manifest `<permissions>`. An app that declares `product:read` as a required privilege but does not have `<read>product</read>` in `<permissions>` will fail to install with a clear error message. An app without a `<permissions>` block has no privileges, so any required privilege fails the same way.

### Annotations (`read-only`, `destructive`)

A tool in `mcp.xml` may carry `read-only="true|false"` and `destructive="true|false"`, which become `readOnlyHint` and `destructiveHint`. A flag that is left out sends no hint. `McpToolFeatureDefinition` rejects a tool that is `read-only="true"` and either `destructive="true"` or requires a privilege that is not a `:read` privilege, and a tool that is `destructive="false"` and requires a `:delete` privilege. The reasoning and the plugin-side PHPStan rule are in `Tool/AGENTS.md`, "Tool annotations".

## Future ideas / backlog

### ACL / visibility
- **Filter `shopware://entities` resource by ACL** — `EntityListResource` currently returns all registered entities regardless of the caller's permissions. It should inject `McpContextProvider` and filter by `$context->isAllowed($entity . ':read')`, with a null-safe fallback for CLI/system contexts (return full list when there is no HTTP request).
- **`debug:mcp` entity visibility** — when `--integration SWIA...` is passed, add an "Entities" count column to the tools table (how many entities that integration can read for entity-tools). In the detail view (`debug:mcp shopware-entity-read --integration ...`), show the full sorted list of accessible entity names.

### Rate limiting
The two MCP endpoints are rate-limited via the core `RateLimiter` through `McpRateLimiter` (`RateLimit/McpRateLimiter.php`), which owns the throttle/`McpException::throttled()` translation and the per-scope key derivation. Each scope has its own config route: `mcp_admin_api` (keyed per principal via `McpPrincipalResolver::resolveIgnoringActingUser()`, so a token refresh keeps the bucket and a caller-chosen `sw-app-user-id` cannot open a new one; client IP as fallback; generous) and `mcp_store_api` (keyed per sales-channel context token, tighter because it is public and the key is rotatable). Both are defined in `shopware.yaml` under `shopware.api.rate_limiter`.

`McpListenStreamLimiter` caps the open `subscriptions/listen` streams of the stateless era per principal (same key as `mcp_admin_api`) at `shopware.mcp.listen_streams_per_principal` (default 3), because each stream holds a PHP worker for 25 seconds.
It takes one of N slot locks from `lock.factory` before the stream opens, answers HTTP 429 with `Retry-After` when all are taken, and releases the slot when the streamed response has been sent.
It is a bounded lock per host (flock, the default `LOCK_DSN`; a Redis `LOCK_DSN` counts across hosts), not a registry of sessions or streams; a slot of a dead worker frees with the process (flock) or after 30 seconds (expiring stores).

Open improvements:
- **Per-tool rate limiting** — the current limit is per-endpoint: a cheap `tools/list` and an expensive `entity-upsert`/`entity-delete`/`media-upload`/`system-config-write` draw from the same bucket. The industry consensus for MCP servers is to bucket cheap reads (`entity-search`, `entity-schema`) high (~100-200/min) and expensive/mutating tools low (~5-30/min). This needs a per-tool key (e.g. derive the tool name from the JSON-RPC body, which `McpServerController` already parses into `ATTRIBUTE_JSONRPC_BODY`) and a route per cost class.
- **`Retry-After` header** — `McpException::throttled()` returns HTTP 429 with the wait time in the message/parameters, but no `Retry-After` response header. Adding it (and a structured `retry_after` in the JSON-RPC error) lets well-behaved agent clients back off correctly instead of blindly retrying.
- **Policy.** Both routes use `sliding_window` (300 requests per minute on the Admin API, 120 on the Store API). Do not switch them back to `time_backoff`: that policy is a lockout for repeated attempts (login, password recovery). Once its first limit is used up it accepts one request per interval and never lowers the count until `reset`, so a client that sent 300 requests got HTTP 429 on almost every following call, including the handshake (#18906). `McpRateLimiterPolicyTest` runs the shipped limits through a real limiter.

### Store API / shopper-side MCP
The current MCP server is admin-API only (`/api/_mcp`, integration key auth). There is no MCP endpoint for the Store API.

A store-API MCP would authenticate as a **customer** and expose the buyer journey (browse, cart, checkout, account). This is a fundamentally different security model from the admin MCP (operator/developer automation). The current `merchant-cart-*` / `merchant-storefront-search` tools from the merchant assistant app are a pragmatic middle ground — they run under admin auth but proxy to Store API internally on behalf of a customer context.

Open questions before implementing:
- Auth: customer session token, guest token, or a new MCP-specific customer credential?
- Scope: read-only browse vs. full cart/checkout mutations?
- Overlap: when does the admin MCP + store-API proxy (current approach) become insufficient vs. needing a real customer-scoped MCP?

### SDK-ready features (no upstream changes needed)
symfony/mcp-bundle and mcp/sdk (see `composer.json` for the versions in use) already implement the following — Shopware just needs to wire them up:

- **Resource subscriptions** — SDK has `ResourceSubscribeHandler` and `ResourceUnsubscribeHandler` (`vendor/mcp/sdk`). Resource templates (`#[McpResourceTemplate]`) are already wired up in core — see `ToolResultResource` and `Resource/AGENTS.md`. Subscriptions remain to be wired up if clients need push notifications when resources change; until then `McpServerBuilderCompilerPass::applyCapabilities()` keeps `resources.subscribe` off, and wiring them up includes turning it on there.
- **Protocol-level pagination** — `RegistryInterface::getTools(?int $limit, ?string $cursor)` etc. already support cursor-based pagination; bundle has a `mcp.pagination_limit` config param. Shopware doesn't configure or expose it — relevant once tool/resource counts grow large.
- **Completion utility** — SDK has `CompletionCompleteHandler` + `CompletionProvider` interface with built-in `EnumCompletionProvider` / `ListCompletionProvider` (`vendor/mcp/sdk/src/Capability/Attribute/CompletionProvider.php`). Register providers on tool/prompt arguments to power autocomplete in MCP clients (e.g. entity name suggestions for the `entity` parameter on entity tools).

---

## Authentication

OAuth is an additional way in.
Access keys, integration tokens, password grant tokens and authorization code tokens without `resource` keep working unchanged.
The design is recorded in `adr/2026-10-21-mcp-oauth-client-authentication.md`.

### Discovery

- An unauthenticated or rejected request to `/api/_mcp` gets `401` with the JSON-RPC `-32001` body and `WWW-Authenticate: Bearer resource_metadata="<base>/.well-known/oauth-protected-resource/api/_mcp"`.
  When credentials were sent, the header adds `error="invalid_token"`.
  `McpExceptionListener` sets it on the Admin API route `api.mcp.endpoint` only.
- A query on the MCP URL (`?toolsets=`) is kept as sent: the challenge URL is `.../.well-known/oauth-protected-resource/api/_mcp?<query>` (RFC 9728 §3.1), and the metadata answers with `resource` `<base>/api/_mcp?<query>`.
  RFC 9728 §3.3 makes clients reject a `resource` that differs from the URL they used.
  The audience check (`OAuthResource::normalize()`) keeps ignoring the query, so the same token works with and without toolsets.
- `McpOAuthMetadataController` serves the protected resource metadata (RFC 9728) at `/.well-known/oauth-protected-resource/api/_mcp` and the authorization server metadata (RFC 8414) at `/.well-known/oauth-authorization-server/api`.
  The issuer is `<base>/api`; the authorization response carries `iss` (RFC 9207).
- `McpOAuthMetadata` builds the URLs and documents.
  `<base>` keeps the installation base path.
  It comes from the request when `McpAllowedHostsProvider` allows the host, otherwise from `APP_URL`.
  The protected resource metadata is the `mcp/sdk` value object `ProtectedResourceMetadata`; the authorization server metadata (RFC 8414) stays ours, the SDK has no class for it.
  Only the value object is used, not `ProtectedResourceMetadataHandler` or its middleware: the document depends on the request host, base path and query, and the routes stay Symfony routes.
  Since `mcp/sdk` 0.9 the class rejects plain http outside loopback hosts (`localhost`, `127.0.0.1`, `::1`); the route then answers `404` with `MCP__OAUTH_PROTECTED_RESOURCE_METADATA_UNAVAILABLE`.
  Dev lanes on `http://<name>.localhost` are affected until the next `mcp/sdk` release after 0.9.0, which accepts `*.localhost` and `127.0.0.0/8` as loopback ([php-sdk#620](https://github.com/modelcontextprotocol/php-sdk/pull/620), merged); use `http://localhost:<port>` meanwhile.
- The routes have no route scope (`McpOAuthMetadataRouteScopeWhitelist`) and are exempt from the sales channel lookup in `RequestTransformer`.
- Well-known URIs sit at the host root with the path inserted.
  An installation in a subdirectory (`https://shop.example/shop`) needs a web server rewrite, for example in nginx:

  ```nginx
  location = /.well-known/oauth-protected-resource/shop/api/_mcp { rewrite ^ /shop/.well-known/oauth-protected-resource/api/_mcp last; }
  location = /.well-known/oauth-authorization-server/shop/api { rewrite ^ /shop/.well-known/oauth-authorization-server/api last; }
  ```

### Tokens bound to the MCP resource

- `resource` (RFC 8707) is accepted on `GET`/`POST /api/oauth/authorize` and `POST /api/oauth/token`.
  The only accepted value is this shop's MCP resource (`OAuthResource::normalize()` ignores case of scheme and host, default ports, a trailing slash and the query); a fragment or anything else is `invalid_target`.
  The token request must name the same resource as the authorization request, and a refresh keeps it.
  A token request without `resource` still gets a token bound to the granted resource, as RFC 8707 allows.
- The resource is stored in `oauth_auth_code.resource` and `refresh_token.resource`.
  The JWT keeps the client id as the first `aud` entry and lists the resource after it.
- `SymfonyBearerTokenValidator` rejects a bound token with `401` unless the caller passes `acceptResourceBoundToken: true`.
  Only `ApiAuthenticationListener` does, for the main request to `api.mcp.endpoint` and for subrequests carrying `OAuthResource::SUBREQUEST_ATTRIBUTE`.
  `AppMcpCapabilityExecutor` sets that attribute on the app script subrequests of a request authenticated with a bound token.
  Any other subrequest rejects the token, because ESI fragments copy the parent's `Authorization` header.
  Services that validate bearer tokens themselves (system health check, Administration snippets) inherit the rejection.
  `SymfonyBearerTokenValidatorConsumerTest` lists every service using the validator and fails when one is added; review it for this rule.
- The binding separates the MCP endpoint from the rest of the Admin API, not one host from another.
  A token issued for the MCP resource of one allowed host is accepted on the MCP endpoint of every other allowed host of the same installation, because it is the same user with the same permissions.
  The validator does not compare the bound resource with the requested host; keep it that way unless hosts of one installation get separate principals.
- The consent page forwards `resource` to `GET /api/oauth/authorize/info` and `POST /api/oauth/authorize`, and the info answer returns it so the page says that access is limited to the MCP endpoint.
  An Administration built before resource support drops it: the code is stored without resource and the token request fails with `invalid_target` and a hint to rebuild the Administration.
- A bound token authenticates its user like any other token of that user; MCP sessions and the rate limit treat it no differently.
  Binding sessions to the principal and keying the rate limit on it are the subject of the related PRs https://github.com/shopware/shopware/pull/21860 and https://github.com/shopware/shopware/pull/21861.

### Adding an OAuth client

There is no dynamic client registration.
`shopware-cli` is the only default client.
Redirect URIs on the loopback IP literals `http://127.0.0.1` and `http://[::1]` match any port; every other redirect URI, including `http://localhost:<port>`, must match exactly.
Web redirect URIs must use `https`.
Plain `http` is accepted for `localhost` and the loopback IP literals only, or for every host when the kernel runs in the `dev` environment.
Private-use schemes of native apps (`cursor://`) stay allowed and match exactly.
`PublicClientRegistry::isTransportAllowed()` holds the rule; `ShopwareAuthCodeGrantType` rejects other redirect URIs on authorize with `FRAMEWORK__OAUTH_INSECURE_REDIRECT_URI` (`400`, not sent to the redirect URI).
The check runs on authorize and not on container build, because `oauth_clients` already shipped and a single bad entry must not break the whole Admin API.
An operator adds a client for an MCP client with a configurable client id in `config/packages/shopware.yaml`.
Claude Code calls back on `http://localhost:<port>/callback`, so register a fixed port and pass it with `--callback-port`:

```yaml
shopware:
    api:
        oauth_clients:
            claude-code:
                name: 'Claude Code'
                redirect_uris:
                    - 'http://localhost:53682/callback'
```

```shell
claude mcp add --transport http --client-id claude-code --callback-port 53682 shopware https://shop.example/api/_mcp
```

Claude Code refuses plain `http` token endpoints on hosts other than `localhost`, `127.0.0.1` and `::1`, so a dev host such as `trunk.localhost` needs `https`.

Known: the root `/.well-known/oauth-authorization-server` belongs to the UCP SDK (route `ucp_sdk_symfony_oauth_metadata`, `501` while identity linking is disabled).
MCP clients use the path form `/.well-known/oauth-authorization-server/api` and are not affected.

## Security

Every MCP request passes through three layers in order:

1. **Authentication**: every Admin API credential: integration or user access keys (`sw-access-key` + `sw-secret-access-key`), or a bearer token from any grant, including OAuth tokens bound to the MCP resource. See Authentication above.
2. **Per-principal capability allowlist** — each integration and each user stores a `mcp_allowlist` JSON object with `tools`, `resources`, and `prompts` keys. Configured via Settings → Integrations → Edit MCP Allowlist, and on the user detail page. `tools/list`, `resources/list`, and `prompts/list` responses are filtered; `tools/call`, `resources/read`, and `prompts/get` are rejected early with a clear error. Tool allowlist auto-expands transitive `#[McpToolDependsOn]` dependencies.
   **The selection must be explicit.** `McpAllowlist::restrictedFromJson()` resolves every value that is not an explicit list to an empty list, i.e. deny all: an unset column, an empty column, unparseable JSON, JSON that is not an object, a missing per-type key, an explicit `null` per-type value, and a per-type value that is not a JSON list (a string, or an object — which `json_decode` would otherwise hand over as an associative array of names). The save endpoints reject the object shape outright rather than storing a selection that reads back empty. **The only bypass is an administrator user** (`user.admin = 1`), for whom `McpAllowlistProvider::forUserId()` returns `McpAllowlist::unrestricted()`. An integration never bypasses the allowlist, not even one flagged `admin`; the `admin` flag still bypasses layer 3 (ACL).
   Note that resources are allowlisted by **URI** (`shopware://currencies`) while `resources/list` reports the **name** (`shopware-currencies`). Tools and prompts use the name for both.
   A resource entry is a concrete URI or a resource template (`shopware://openapi/admin/entity/{entity}`). A template entry allows every concrete URI of that template, where a `{name}` placeholder matches one path segment without `/` (`McpResourceUriMatcher`, used by `resources/read`, `resources/list`, the capabilities API and the user/integration intersection). It must be the template itself, a prefix is never a template. The ACL stays the per-entity gate behind it. The capabilities API lists the templates next to the concrete resources, except `shopware://tool-result/{id}`, which is always allowed. `resources/templates/list` hides a template the allowlist allows no URI of, and `completion/complete` for the OpenAPI entity template offers only entities whose concrete URI is allowed (`McpAllowlistListRequestHandler`, `OpenApiEntityCompletionProvider`).
   **Scope**: resolved for every auth mode `McpAllowlistProvider::forCurrentRequest()` recognises — integration access key, user access key, bearer token from either grant, and a delegated `sw-app-user-id` request, where the integration and user allowlists are intersected. A request whose principal cannot be resolved at all is treated as having no selection, so the endpoint fails closed.
   **Exception**: the discovery meta-tools `shopware-tool-search`, `shopware-toolsets-list` and `shopware-toolset-enable` stay advertised and callable for every principal (`McpAllowlistListRequestHandler::DISCOVERY_META_TOOLS`). They surface only capability names the effective allowlist already permits, so for a principal with no selection they resolve to nothing.
   Parsing rules are pinned by `tests/unit/Core/Framework/Mcp/AllowList/`; the end-to-end behaviour per auth mode by `tests/integration/Core/Framework/Mcp/McpAllowlistEnforcementTest.php`.
3. **ACL / Privileges** — tools declare their privileges with `#[McpToolRequires]` and the tool executor checks them before `__invoke()`, so a tool never calls `requirePrivilegeResult()` for a privilege it declares. Missing privileges return a failure with the code `missing_privilege`, the message `Missing privilege: ...` and the list in `details.privileges` (built by `McpToolResult::missingPrivileges()`; use `McpToolResponse::missingPrivilegesResult()` for a check inside a tool, never a hand-rolled message). Entity tools that accept criteria JSON additionally validate the built `Criteria` with `AclCriteriaValidator` (same association ACL model as the Admin API), so reading, filtering, or aggregating over an association also requires the associated entity's `:read` privilege.

Additional safeguards:
- **Rate limiting**: every request passes through `McpRateLimiter` before the protocol runs. Separate per-scope buckets (`mcp_admin_api`, `mcp_store_api`); exceeding the limit returns HTTP 429 via `McpException::throttled()`. See the Rate limiting section under "Future ideas / backlog" for the keying details and open improvements.
- **Audit logging**: tool invocations logged via `mcp` Monolog channel
- **App HMAC**: app tool calls signed with `RequestSigner` using the app secret
- **Signed result pointers**: `McpToolResultPointerSigner` signs the pointers in tool result links (`<id>.<expiry>.<hmac>`, bound to the principal). It builds on the shared `Shopware\Core\Framework\Util\HmacSigner` (injected clock, constant-time compare, expiry). Use that helper for any new short-lived token Shopware signs and reads back itself instead of calling `hash_hmac` directly; keep a purpose label in the signed data and validate the fields when parsing.
- **XML parsing**: `mcp.xml` parsed with `XmlParserUtils::loadFile()`, which rejects document types before any DTD is resolved (XXE)
- **Entity validation**: entity tools check `registry->has()` before ACL to give clear "entity not found" errors
- **No raw database messages**: an exception a tool does not handle is mapped by `McpToolErrorMapper` (called from `McpToolResultReferenceHandler`) to a coded `McpToolError`; the message of an unknown exception and every database message stays in the `mcp` log, see `docs/error-codes.md`
- **Global compile-time allowlist**: `shopware.mcp.allowed_tools` acts as an installation-wide safety switch (secondary to per-integration allowlists)
- **Error visibility**: `McpExceptionListener` converts exceptions on the MCP route to JSON-RPC error responses instead of HTML. It also handles `POST /register` — some clients (e.g. Cursor) fall back to that path when the primary connection fails; without the listener they receive an HTML 404 or a storefront redirect that hides the real error. The gate is `POST` method (not `Accept: application/json`) since browser navigation to a register page uses GET.

## Admin UI — integration list

App integrations (created on app install via `AppLifecycle::enrichInstallMetadata`) appear in Settings → Integrations with a "Managed by App" badge. Edit and Delete are disabled for them; only the MCP tool allowlist is editable.

**ACL privileges:**
- `integration.editor` — gates creating/editing/deleting manual integrations (label, keys, ACL roles)
- `integration_mcp.editor` — gates editing the MCP capability allowlist for any integration. Declared under `additional_permissions` in `acl/index.js`. Depends on `integration.viewer`.

**Saving the allowlist** uses a dedicated endpoint `POST /api/_action/integration/{id}/mcp-allowlist` (controller: `IntegrationMcpAllowlistController`). Body: `{ allowlist: {tools, resources, prompts} | null }`. This avoids the changeset generator recursing into the `app` one-to-one association (which has no `_origin` when loaded via criteria) and provides a clean ACL boundary separate from `integration:update`.

**App deactivation**: when an app is deactivated via `AppLifecycle::deactivate()`, its integration is soft-deleted (`deletedAt` set). This suspends MCP authentication for that integration — the DAL excludes soft-deleted rows, so token requests fail. Reactivating the app (`activate()`) clears `deletedAt` and restores access.
