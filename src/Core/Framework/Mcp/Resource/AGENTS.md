# MCP Resources

## Purpose
MCP resources expose read-only data that AI clients can request. Unlike tools, resources are static data endpoints identified by URIs.

## Current resources
- `EntityListResource` (`shopware://entities`) -- lists all registered entity names
- `BusinessEventsResource` (`shopware://business-events`) -- all business events that can trigger flows
- `ExtensionsResource` (`shopware://extensions`) -- installed plugins and apps with name, version, and active state
- `FlowActionsResource` (`shopware://flow-actions`) -- all flow actions available in Flow Builder
- `SalesChannelListResource` (`shopware://sales-channels`) -- sales channels with IDs, names, domains
- `CurrencyListResource` (`shopware://currencies`) -- currencies with ISO codes and factors
- `LanguageListResource` (`shopware://languages`) -- languages with locale codes
- `StateMachineResource` (`shopware://state-machines`) -- state machines with states and transitions

## Resource templates (dynamic URIs)

Static resources have a fixed URI. Resource templates use a URI pattern with placeholders (e.g. `shopware://tool-result/{id}`) so a single handler serves many concrete resources.

- `ToolResultResource` (`shopware://tool-result/{id}`) reads oversized tool results stored in `mcp_tool_result_cache` by `McpToolResultRenderer`. `{id}` is a signed pointer (`<id>.<expiry>.<signature>`, see `McpToolResultPointerSigner`) that only verifies for the principal who stored the result (`McpToolResultPrincipal`: integration and user), on any request and without an MCP session. A plain id, as issued before the pointers were signed, is still served to the session that stored it. `StoreApiToolResultResource` in `System/SalesChannel/Mcp/Resource/` serves the same URIs on `/store-api/_mcp`, bound to the sales channel and `sw-context-token`.

- `OpenApiEntityResource` (`shopware://openapi/admin/entity/{entity}`) serves the Admin API OpenAPI component schema of one entity: types, descriptions, allowed values, read-only fields. An entity the caller cannot read (`{entity}:read`) is not found and not completed, so it is neither listed nor readable. Completion also skips entities whose concrete URI the integration's resource allowlist does not allow, so it only offers what `resources/read` accepts; `resources/templates/list` keeps the template when the allowlist holds the template or a concrete URI of it. `StoreApiOpenApiEntityResource` in `System/SalesChannel/Mcp/Resource/` serves `shopware://openapi/store/entity/{entity}` with the Store API view: only the fields the Store API exposes, and only the entities the Store API document holds, because a hand-written schema owns them or a path references them (`StoreApiGenerator::getDocumentedEntitySchemaNames()`). Both read from `OpenApiEntitySchemaProvider`, which builds one entity with the same `OpenApiDefinitionSchemaBuilder` the full documents use, so the resource and `shopware-entity-schema` (which share `FieldConstraintResolver`) cannot disagree. The `{entity}` completions come from `OpenApiEntityCompletionProvider` and `StoreApiOpenApiEntityCompletionProvider` (public services, resolved by class name through `#[CompletionProvider]`). The resource allowlist takes the template itself, which allows every entity, or a concrete URI, which allows only that entity (`McpResourceUriMatcher`).

Templates are registered with the `mcp.resource_template` DI tag (not `mcp.resource`) and use the `#[McpResourceTemplate(uriTemplate: ..., name: ..., description: ..., mimeType: ...)]` attribute. The template name must match `[a-zA-Z0-9_-]+` and the URI template must contain at least one placeholder.
A Store API template carries `shopware.store_api_mcp.resource_template` instead, which scopes it to the Store API server only; with `mcp.resource_template` alone the Admin server claims it as well.

`debug:mcp --native` lists templates in a separate **Resource Templates** section (`debug:mcp` itself lists tools only). MCP clients discover them via `resources/templates/list` (not `resources/list`).

## Adding a resource
1. Create a class with `#[McpResource(uri: '...', name: '...', description: '...')]` on the class
2. Return an array with `uri`, `mimeType`, and `text` keys from `__invoke`
   - If the data rarely changes, return `McpResourceCacheHint::read([...], $requestContext, <ttl>)` instead, with a `?RequestContext $requestContext = null` parameter.
     It adds a `private` cache TTL (SEP-2549) on the 2026-07-28 revision and nothing on the handshake revisions.
     Use `DEPLOYMENT_TTL_MS` for data that only changes with a deployment or a plugin lifecycle change, `SHOP_CONFIGURATION_TTL_MS` for shop configuration and for anything an app can change, because apps are installed without a deployment.
     Leave the hint out for anything that changes during an agent's work or differs per request.
3. Register in `mcp.php` with `mcp.resource` and `shopware.feature` tags

## Adding a resource template
1. Create a class with `#[McpResourceTemplate(uriTemplate: 'shopware://...{id}', name: '...', description: '...', mimeType: '...')]` on the class
2. The `__invoke` method receives placeholder values as parameters (matched by name) plus optionally a `Mcp\Server\RequestContext` for session/request access
3. Throw `McpException::toolResultNotFound($id)` (or any `Mcp\Exception\ResourceNotFoundException` factory) on missing data so the SDK returns a proper not-found error
4. Register in `mcp.php` with `mcp.resource_template` and `shopware.feature` tags
