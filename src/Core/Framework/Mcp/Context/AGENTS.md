# MCP Context

## Purpose
Bridges the authenticated HTTP request context into MCP tool invocations.

## Key class
`McpContextProvider` reads the Shopware `Context` object from the current request's attributes (set by `ApiRequestContextResolver`). It provides the same context that Admin API controllers receive, including:
- Language chain
- Currency
- Version (live vs draft)
- Admin API source with user permissions (ACL)

## Fail closed

- Only when there is no HTTP request at all (CLI, STDIO transport) does a provider return `Context::createCLIContext()`.
- On an HTTP request, `McpContextProvider` returns the request's `Context` only if its source is an `AdminApiSource`.
  A missing context, or one with another source, throws `McpException::missingAuthenticationContext()` (`401`, `MCP__MISSING_AUTHENTICATION_CONTEXT`).
- `StoreApiMcpContextProvider::getContext()` throws the same exception when the request has no resolved `SalesChannelContext`.
- Never fall back to the system context on an HTTP request.
  `Context::isAllowed()` grants every privilege to a source that is not an `AdminApiSource`, so every tool's ACL check would pass for an unauthenticated caller.
- Resources and tools read their `Context` through a provider, never with `Context::createDefaultContext()`, so the same check applies to them.
- `McpBundleHttpRouteCompilerPass` additionally removes the routes of the MCP bundle's own HTTP transport, so tools are only reachable over HTTP through `api.mcp.endpoint` and `store-api.mcp.endpoint`.
