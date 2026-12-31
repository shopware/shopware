# MCP Tools

## Purpose
Each file in this directory is a single MCP tool -- an action that AI clients can invoke via the MCP protocol.

## Naming
- Tool names use `shopware-` prefix with kebab-case: `shopware-entity-search`, `shopware-entity-upsert`
- Class names use PascalCase suffix `Tool`: `EntitySearchTool`, `EntityUpsertTool`
- Plugin tools: `{plugin-name}-{tool-name}`
- App tools: `{app-name}-{tool-name}`
- Names must only contain `a-zA-Z0-9_-` (no dots) for consistency across all MCP capability types

## Patterns
- Use constructor injection for dependencies
- Place the `#[McpTool]` attribute on the class with `name` and `description`
- Extend `McpToolResponse`, declare `__invoke(): McpToolResult` and return `$this->successResult()` or `$this->errorResult()`
- Use `McpContextProvider` to get the authenticated `Context`
- Entity read tools wrap that context in `$this->withInheritance(...)`, so variants are read with the values they inherit from their parent. It returns a copy; never call `setConsiderInheritance()` on the context from the provider, the request shares it. Write tools keep the unchanged context
- Write operations must accept a `bool $dryRun = true` parameter. The `executeWithDryRunResult` helper (`executeWithDryRun` for the deprecated string tools) runs the operation in a `DryRunScope` and rolls the transaction back afterward. The scope sets `Context::DRY_RUN` and `SKIP_TRIGGER_FLOW`: the DAL dispatches no written events and runs no success callbacks, no webhook is delivered, no flow runs, and `DryRunMiddleware` drops every message dispatched meanwhile. A tool that writes through other means than the DAL (direct SQL, a service that calls an external system) has to check `Context::DRY_RUN` itself
- Entity tools that write a payload must check its keys with `McpWritePayloadValidator` before the dry run or the write, after the ACL check. The DAL drops an unknown key silently, so without it a typo ends in a reported success. It returns the coded error (`unknown_field`, `read_only_field`, see `docs/error-codes.md`) for every failure of the payload, to return as `new McpToolResult(error: $error)`
- Entity tools must validate entity existence with `$this->registry->has($entity)` before ACL checks to provide clear "entity not found" messages
- Entity tools that accept criteria JSON must validate the built `Criteria` with `AclCriteriaValidator` before DAL access — the top-level `requirePrivilegeResult()` check does not cover association reads (see `EntityReadTool`/`EntitySearchTool`/`EntityAggregateTool`)
- Entity tools that return DAL data must inject `JsonEntityEncoder` and use it instead of `jsonSerialize()` to respect `includes`/`excludes`
- Entity tools returning DAL data should use the `McpEntityIncludes` trait and call `applyDefaultIncludes()` to keep responses compact, then pass each encoded entity through `narrowTranslated()` (see below)

## Description quality (LLM routing)

The `description` argument on `#[McpTool]` is what the agent reads to pick a tool. It is a **routing surface**, not a docblock. Lessons captured from the GPT-4o eval suite:

- **Lead with the user's trigger phrases.** A description that opens with "The correct tool for count, sum, total, average, and other aggregate questions" routes correctly when the user asks "how many products?". A description that opens with "Run aggregations over any Shopware entity" does not.
- **`shopware-tool-search` ranks the first sentence above the rest.**
  It matches whole words of the query, in their singular form, against the tool name, the title and the first sentence of the description before the parameter names and the rest of the description.
  A word that only a later sentence names, such as "count" in "for counts, use shopware-entity-aggregate instead", ranks the tool low.
  A tool with `#[McpToolRequires(entityParam: ...)]` matches an entity the query names, such as "products", when the caller holds one of its `operations` on that entity, and the result names the entity to pass.
  A tool with `#[McpToolRequiresNoPrivilege(entityParam: ...)]`, such as `shopware-entity-schema`, matches the entity for every caller.
  So does a tool whose entity privileges all carry `whenArgument`: without that argument it needs no privilege, so the privilege does not gate the match.
  The entity does not add to its score, so its description must still name the operation, such as "count" or "delete".
  A field of that entity, such as "price" in "average price of a product", matches the same way, when no other part of the tool matches the word.
  A query of only an entity and its fields, such as "sales channel maintenance", names no operation, so it reads as "search" and finds `shopware-entity-search`.
  A few everyday verbs also match as the verb the tools use: "find" and "show" as "search", "get" and "fetch" as "read", "add" and "new" as "create", "rename" and "deactivate" as "update", and "remove" as "delete".
  Name the operation with these tool verbs; add a verb to `ToolSearch::VERB_SYNONYMS` only when it fixes a query of the evals' tool-search corpus without making another one miss.
  The search ignores numbers in a query, so "import 100 products" matches like "import products".
  It also ignores the words of a date range, such as "last month" or "today".
  A tool must match more than half of the remaining words of a query of up to five words, and at least two words of a longer one;
  a tool that shares only one word of three is no result.
- **Use negative phrasing to break ties.** When two tools share keywords, the description must spell out the contrast: `"Use this — NOT shopware-entity-search — for any 'how many'…"` is more decisive than a positive description alone.
- **Do not reference other tools as prerequisites unless they truly are.** Phrases like "Use shopware-foo-read to check current values first" train the agent to call the read tool even when the user explicitly asked to write. Declare prerequisites with `#[McpToolDependsOn]`, not in prose.
- **Mention the use cases the user will name.** If a prompt is "upload this image as a product cover", the description should contain the phrase "product cover" and clarify that no extra parameter is needed for that case. Otherwise the agent often returns no tool selection at all.
- **Make required parameters truly required.** A parameter without a PHP default ends up `required: true` in the JSON schema. If users frequently won't supply it (a sales channel UUID, a tax ID), give it a default of `''` or `null` and validate inside `__invoke()`. GPT-4o refuses to call tools when required parameters are missing from the prompt — even when the description says they are optional.

### Parameter descriptions

Parameter contracts belong in `#[Schema(description: ...)]` (`Mcp\Capability\Attribute\Schema`) on the `__invoke()` parameter, not in docblock `@param` tags. The SDK renders them into the tool's public `inputSchema`, so they are part of the routing surface the agent reads when it fills in arguments. Do not add `@param` blocks that only restate the native type; keep docblocks for what static analysis needs (array shapes). The same `cache:clear` caveat as for tool descriptions applies.

### Cache after description changes

Tool descriptions are read at container compile time and baked into the cached DI container. Editing a `#[McpTool(description: ...)]` attribute does **not** take effect until you run `bin/console cache:clear`. If `bin/console debug:mcp` or `tools/list` shows the old text, clear the cache first before debugging further.

## Tool dependencies (`#[McpToolDependsOn]`)

When one tool only makes sense if the AI has already used another tool first, declare that relationship with `#[McpToolDependsOn]`:

```php
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;

#[McpTool(name: 'shopware-entity-delete', description: '...')]
#[McpToolDependsOn('shopware-entity-search')]
class EntityDeleteTool extends McpToolResponse { ... }
```

- The attribute is **repeatable** — add multiple `#[McpToolDependsOn]` lines if the tool depends on several others.
- Dependencies are **tool-only** — tools can only depend on other tools, not on prompts or resources.
- `McpToolAnalysisCompilerPass` resolves dependencies transitively and stores the result in the `shopware.mcp.tool_dependencies` container parameter, which the allowlist provider uses at runtime.
- **Allowlist auto-expansion:** when a user enables a tool in the Admin integration UI, all its declared dependencies (and their transitive dependencies) are automatically added to the allowlist. Removing a tool does **not** auto-remove its dependencies — they may be intentionally enabled independently.
- `bin/console debug:mcp` shows the resolved dependencies in a **Dependencies** column.

### Current dependency graph (core + merchant plugin)

| Tool | Depends on |
|---|---|
| `shopware-entity-read` | `shopware-entity-schema` |
| `shopware-entity-search` | `shopware-entity-schema` |
| `shopware-entity-aggregate` | `shopware-entity-schema` |
| `shopware-entity-upsert` | `shopware-entity-schema` |
| `shopware-entity-delete` | `shopware-entity-search` (→ `shopware-entity-schema`) |
| `shopware-entity-sync` | `shopware-entity-schema` |
| `shopware-system-config-write` | `shopware-system-config-read` |
| `merchant-cart-checkout` | `merchant-cart-manage` |

**Rule:** only add `#[McpToolDependsOn]` when the dependency is genuinely required to use the tool — not just convenient. Unnecessary dependencies inflate every integration's allowlist.

## Declaring required privileges (`#[McpToolRequires]`)

When a tool requires specific ACL privileges to run, annotate it with `#[McpToolRequires]`. The tool executor (`McpToolPrivilegeReferenceHandler`) enforces it before `__invoke()` runs, so the attribute is the one place that decides, and the DAL still checks the ACL of every repository operation on top. A call that lacks a privilege fails with the code `missing_privilege` and the list in `details.privileges`; the tool never runs.

The same declaration is operator documentation: `debug:mcp` shows every privilege a tool can need in the **Privileges** column, the `/_action/mcp/capabilities` API exposes it in `requiredPrivileges`, and the Admin UI uses it to warn when an integration's assigned role is missing privileges.

Two forms:

**Static privilege** (known at compile time):
```php
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;

#[McpTool(name: 'shopware-system-config-read', description: '...')]
#[McpToolRequires('system_config:read')]
class SystemConfigReadTool extends McpToolResponse { ... }
```

**Dynamic privilege** (entity name comes from a runtime parameter):
```php
#[McpTool(name: 'shopware-entity-read', description: '...')]
#[McpToolRequires(entityParam: 'entity', operations: ['read'])]
class EntityReadTool extends McpToolResponse { ... }
```

- The attribute is **repeatable** — add multiple `#[McpToolRequires]` lines when a tool needs more than one privilege.
- Use `entityParam` + `operations` for entity tools where the privilege depends on the `$entity` parameter passed at runtime. The Admin UI renders this as `<entity>:read` with a tooltip.
- Each entity declaration is one requirement, and a call needs all of them: `operations: ['read']` plus `operations: ['update']` means read and update.
  Several operations in one declaration are alternatives: `operations: ['create', 'update']` means create or update.
  The capabilities API returns this as `requiredPrivileges.entityRequirements`, one entry per declaration with a `dependsOnArguments` flag.
- Do not call `requirePrivilegeResult()` for a privilege you declare, the executor already did. A privilege that is not needed by every call is declared conditionally: `whenArgument` (optionally with `whenArgumentEquals`), `exceptDryRun`, `recordsArgument` with `entityParam` and `operations: ['create', 'update']`, `recordsArgument` with `entityKey` when every record names its own entity (`shopware-state-transition`), or `operationsArgument` with `entityParam` and `operations: ['create', 'update', 'delete']` for a batch of sync operations (`shopware-entity-sync`). `modeArgument` goes with `recordsArgument` for a tool whose mode argument names the one operation it performs (`shopware-entity-upsert`). See `adr/2026-12-03-mcp-conditional-privileges.md`. The executor applies the PHP defaults of `__invoke()` to an argument the call leaves out or sets to null, as the SDK does, so a `dryRun` needs a `true` default to make a dry run the default.
- A tool that reads no shop data declares `#[McpToolRequiresNoPrivilege(reason: '...')]` instead; it grants nothing at runtime. PHPStan (`shopware.mcpAdminToolMissingRequires`) requires exactly one of the two attributes on every Admin API tool, see `../AGENTS.md`.
  If it works on one entity passed at runtime, it names that parameter with `entityParam: 'entity'`, so the tool search matches the entity a query names.
  This affects the ranking only and stays out of the privilege map.

### Current privilege declarations (core tools)

| Tool | Required privileges |
|---|---|
| `shopware-system-config-read` | `system_config:read` |
| `shopware-system-config-write` | `system_config:update` |
| `shopware-order-state` (deprecated) | `order:read`, `order:update`, `order_transaction:update`, `order_delivery:update` |
| `shopware-state-transition` | `<entity>:read`, `<entity>:update` for every entity named in `transitions` |
| `shopware-media-upload` | `media:create`, `product:update`, `product_media:create` |
| `shopware-entity-read` | `<entity>:read` (dynamic) |
| `shopware-entity-search` | `<entity>:read` (dynamic) |
| `shopware-entity-aggregate` | `<entity>:read` (dynamic) |
| `shopware-entity-upsert` | `<entity>:create`, `<entity>:update` (dynamic) |
| `shopware-entity-delete` | `<entity>:delete` (dynamic) |
| `shopware-entity-sync` | `<entity>:create`, `<entity>:update`, `<entity>:delete` (dynamic, per operation of the batch) |
| `shopware-theme-config` (Storefront) | `theme:read`, `theme:update` |
| `shopware-entity-schema` | none, `#[McpToolRequiresNoPrivilege(entityParam: 'entity')]` (reads entity definitions only) |
| `shopware-tool-search` | none, `#[McpToolRequiresNoPrivilege]` (discovery meta-tool) |
| `shopware-toolsets-list` | none, `#[McpToolRequiresNoPrivilege]` (discovery meta-tool) |
| `shopware-toolset-enable` | none, `#[McpToolRequiresNoPrivilege]` (discovery meta-tool) |
| `shopware-mcp-feedback` | none, `#[McpToolRequiresNoPrivilege]` (reads no shop data, sends nothing) |

A dynamic write privilege of a translation entity names its parent, like `AclWriteValidator` checks it: creating or updating `currency_translation` needs `currency:update`, deleting it `currency:delete`.
A write to a mapping entity such as `product_category` needs only `create` of the mapping, even for a row that exists: the DAL writes every mapping row as an insert (`REPLACE INTO`), so `AclWriteValidator` never checks `update` there, and the enforcer does not look the row up.
Reading it needs `currency_translation:read`.

## Response format convention
All tools must extend the `McpToolResponse` abstract class.
A tool returns a `McpToolResult` (`Shopware\Core\Framework\Mcp\Result`), the result independent of any wire format, built with two helpers:

**Success**: `$this->successResult(mixed $data, array $meta = [], ?string $summary = null)`

**Error**: `$this->errorResult(string $message, string $code = McpToolError::TOOL_ERROR, array $details = [])`

The other helpers return a `McpToolResult` failure too: `requirePrivilegeResult()`, `missingPrivilegesResult()`, `invalidCriteriaResult()`, `decodeJsonOrErrorResult()` (the decoded array or a failure) and `executeWithDryRunResult()`.

Rules:
- `data` holds the actual result (structure is tool-specific)
- `meta` is optional, used for pagination (`total`, `page`, `limit`), context (`salesChannelId`), and write metadata (`dryRun`)
- `summary` is an optional short text for the model next to the data, never a replacement for it
- A failure has a message, a `McpToolError` code, so clients can match on it instead of the message, and optional `details` the model needs to fix the call; a failed write also carries the `pointer` to the field and the `recordIndex` of the record. `docs/error-codes.md` lists the codes; a failed app tool call has `app_error`, see `Loader/AGENTS.md`
- Results at or above 20 KB (measured as the legacy envelope) get `responseSize` in the metadata so the LLM can see the cost of the current call and learn to use tighter `includes`/`limit` next time.
  `successResult()` doesn't decide whether a response is too large to send inline, the renderer does (see below)
- A tool with an `outputSchema` returns exactly the data the schema describes; metadata the model needs belongs into the data and the schema
- A PHPStan rule (`McpToolResponseRule`) enforces that all `#[McpTool]` classes extend the abstract class

### Legacy string results (deprecated)

Before `McpToolResult`, tools returned the `{"success": …}` JSON string that `success()` and `error()` build:

```json
{"success": true, "data": [...], "_meta": {"total": 42, "page": 1}}
{"success": false, "error": "Human-readable message", "code": "tool_error"}
```

Returning that string, from these helpers or built by hand, is deprecated.
It keeps working: `McpToolResultParser` reads it into a `McpToolResult`, and both render the same on every protocol revision (`McpToolResponseTest`).
The string can't carry a summary or error details.
`success()`, `error()`, `requirePrivilege()`, `missingPrivilegesError()`, `invalidCriteriaError()`, `decodeJsonOrError()` and `executeWithDryRun()` stay for extensions that declare `__invoke(): string`; each has a `…Result` counterpart.
They are `@deprecated tag:v6.8.0` and trigger a deprecation, which throws once the `v6.8.0.0` flag is active.
`McpToolResultReferenceHandler` does the same for a PHP tool that returns the string, so a hand-built string is covered too.
App tools are registered as closures and are not reported, because the envelope stays their response format.
This deprecates the PHP return value only; the legacy text format that old protocol revisions receive is not affected.
All core tools return `McpToolResult`.
`McpToolLegacyStringResultRule` (identifier `shopware.mcpToolLegacyStringResult`) reports a tool method with a native `string` return type, including `?string` and unions, a `mixed` return type, or no return type.
It is registered in `core-rules.neon` only, so it guards core without failing extension builds; it moves to `rules.neon` with 6.8.0.
App tools keep the envelope as their response format.

### What the client receives

The envelope above is what the tool returns, not necessarily what the client gets.
`McpToolResultReferenceHandler` wraps the SDK reference handler of both servers (`McpToolResultRendererCompilerPass`), parses the envelope into a `McpToolResult` and renders it with `McpToolResultRenderer` into a `CallToolResult`.
The negotiated protocol revision picks the format, never a feature flag.
`McpToolResultCapabilities::forRevision()` is the one place that maps a revision to what it supports (spec format, object-only `structuredContent`, inline limit, stored format); a new revision that changes the result format is one entry there.

- **Since 2025-06-18 (MCP format):**
  - `structuredContent` holds `data`.
    Before 2026-07-28 it must be an object, so a list or scalar is wrapped as `{"result": ...}`.
    A failure becomes `{"error": {"code": ..., "message": ..., "details": ...}}` and sets `isError: true`
  - The text blocks are the data as plain JSON, then the summary, then `{"_meta": …}`.
    A failure sends its message, then `{"details": …}` and `{"_meta": …}` when there are any.
    The metadata also goes into the result `_meta` with a `shopware/` prefix.
    Keys next to the envelope fields, such as `dryRun`, count as metadata
  - `structuredContent` and the JSON text copy are both sent, as the spec asks.
    Gemini CLI and Cursor pass only `content` to the model, while Claude Code, Codex and VS Code pass `structuredContent` instead of the text, so neither copy can be dropped.
    A result is never sent with one copy only to make it fit
  - `structuredContent` also carries what the model needs from the metadata, because Claude Code, Codex and VS Code never show it the `{"_meta": …}` text block.
    The reserved key `_meta` (`McpToolResultRenderer::STRUCTURED_META_KEY`) holds the tool's metadata without `responseSize` and `resourceUri`, plus `summary` when the tool gives one.
    An object stays where it is and gains the key; anything else is wrapped as `{"result": …, "_meta": …}`, on 2026-07-28 too.
    Without such metadata, `structuredContent` is the data as described above.
    A result without data but with such metadata, for example a dry run that has nothing to show, sends `{"result": null, "_meta": …}`; without either, it sends no `structuredContent`.
    The key is left out for a tool that declares an `outputSchema` (the schema describes the data, and mcp/sdk 0.9 validates against it), for data that has a `_meta` key of its own, for failures, and for linked results, which have no `structuredContent`.
    A dry-run write on 2025-06-18:

    ```json
    {"result": [{"entity": "tax", "ids": ["0190..."], "operation": "insert"}], "_meta": {"dryRun": true}}
    ```

- **Before 2025-06-18 (legacy envelope, deprecated):** the only text block is the envelope rebuilt from the `McpToolResult` (data, metadata, error message and code, but no summary or error details), or the tool's legacy `{"success": …}` string as it returned it.
  These revisions have no `structuredContent` and no `resource_link`.
  The envelope is deprecated as a wire format and stays for these clients; it is not scheduled for removal
- **Large results.** The renderer measures the text blocks plus the encoded `structuredContent` of every successful result it renders.
  That is a `McpToolResult`, or a string whose JSON has a boolean `success` (`McpToolResultParser`), from core, plugin, bundle and app tools alike, including a hand-built string in that envelope.
  Anything else, such as plain text or JSON without a boolean `success`, passes through `McpToolResultReferenceHandler` unchanged and is never measured or stored.
  From a PHP tool, plain text is deprecated; `McpToolResult::text()` sends the same text and is never stored either.
  Since 2025-06-18 a tool that declares an `outputSchema` is never stored either: the link has no `structuredContent`, so a client that validates it against the schema would reject the result.
  Such a tool keeps its result inline at any size and has to bound it itself, for example with a `limit`.
  Before 2025-06-18 there is no `structuredContent` to validate, so its results are stored like any other.
  Above `McpToolResultRenderer::MAX_INLINE_SIZE` (200 KB, or `MAX_INLINE_SIZE_TEXT_ONLY`, 100 KB, before 2025-06-18, which has no `structuredContent`), so at about 100 KB of data on every revision, the result is stored in `mcp_tool_result_cache` with `ToolResultCacheStorage::storeFor()` and replaced by a link.
  The stored content follows the negotiated revision (`McpToolResultStoredFormat`, kept in the `mime_type` column).
  Since 2025-06-18 it is the plain data, whose metadata goes out with the link.
  Before 2025-06-18 it is the legacy envelope: the tool's string, or the envelope rebuilt from a `McpToolResult`.
  Rows with `application/json`, the column default, are the legacy envelope; `resources/read` serves both formats as `application/json`.
  Failures are never stored
  - The link is a `shopware://tool-result/{pointer}` URI, sent as a `resource_link` content block (2025-06-18 and later) after the tool's own links.
    Since 2025-06-18 the text is the tool's summary (cut at 2 KB) and the note, plus `{"_meta": …}` without `resourceUri`.
    Before 2025-06-18 the text is the envelope `{"success": true, "data": null, "_meta": {...}}` with `resourceUri`, `expiresAt`, `responseSize`, `note` and `query`
  - The linked response stays small: the tool's metadata is kept up to `MAX_LINKED_META_SIZE` (10 KB) in its order, and the keys that don't fit are named in `_meta.omittedMeta`.
    It names at most `MAX_OMITTED_META_KEYS` (50) keys, each cut at 100 bytes, and `_meta.omittedMetaCount` holds the total, so many small keys can't make the link large again.
    The tool's own links are kept up to `MAX_LINKED_LINKS` (20) and `MAX_LINKED_LINKS_SIZE` (10 KB) in their order, the rest is counted in `_meta.omittedLinkCount`; the link to the stored result is always added after them.
    Before 2025-06-18 the stored envelope still holds them; since 2025-06-18 the stored resource is the plain data only, so omitted metadata cannot be fetched at all.
    Put large values a model needs into the data, not into `meta`.
  - The pointer is signed for the caller (`McpToolResultPrincipal`; Admin: integration and user; Store: sales channel and `sw-context-token`) and expires after an hour.
    So it works on a later request and without an MCP session, but only for the same caller.
    The full content is fetched via `resources/read` (`ToolResultResource` on the Admin API, `StoreApiToolResultResource` on the Store API).
    Without a principal (CLI, tests, a Store API call without `sw-context-token`) the result stays inline
  - `_meta.query` echoes the tool name and arguments of the `tools/call` request, so the LLM can tell which call produced which URI.
    Arguments above 10 KB are left out of the echo
  - Rows are wiped on session DELETE by `McpSessionCleanupSubscriber` when the call had a session.
    `McpToolResultCacheCleanupTask` removes rows older than `shopware.mcp.tool_result_cache_ttl`
- `_meta["shopware/generatedAt"]` is always set

Tools that return a `CallToolResult` themselves bypass the renderer.

## Pagination with shopware-entity-search

`EntitySearchTool` exposes `limit` (default 25) and `page` (default 1) as top-level parameters alongside the criteria JSON. Every response includes a `_meta` block:

```json
{ "success": true, "data": [...], "_meta": { "total": 1482, "page": 1, "limit": 25 } }
```

To iterate through all results, increment `page` until `page * limit >= total`:

- Page 1: `page=1` → records 1–25
- Page 2: `page=2` → records 26–50
- Total pages: `ceil(_meta.total / _meta.limit)`

You can also set `limit` inside the criteria JSON string directly — the parameter only applies when the criteria does not already contain a `limit` key (`??=`).

**Count mode:** The tool defaults to `total-count-mode: exact`, which runs a separate `COUNT(*)` query so `_meta.total` always reflects the real dataset size. You can override this in the criteria JSON to `next-pages` (faster — fetches `limit * 6 + 1` rows to detect if a next page exists, but total is not meaningful) or `none` (no count query at all — fastest, but `_meta.total` only reflects the current page size).

## Search vs. aggregate: why they are separate tools

`EntitySearchTool` and `EntityAggregateTool` look similar but serve different purposes and have different output sizes:

| | `shopware-entity-search` | `shopware-entity-aggregate` |
|---|---|---|
| Returns | Entity records | Aggregation results only |
| Entity rows | Up to `limit` (default 25) | Always 0 (`limit: 0` internally) |
| Aggregations in response | Never | Always |
| Response risk | Large on wide entities | Bounded — no row data |
| Typical use | "Show me the last 10 orders" | "How many opt-in newsletter recipients?" |

**Why not combine them?** Entity rows can already fill most of the inline 100 KB budget for typical searches. Bucket aggregations (like `terms` on product names or `histogram` by day) can produce hundreds or thousands of result entries on their own. Mixing both in one response means a single oversized result is much more likely to spill out of the inline budget into the resource cache, hiding the actual data behind a `resourceUri` round-trip. Separate tools remove the ambiguity: `entity-search` is always bounded by `limit`, `entity-aggregate` is always bounded by the aggregation definitions.

**Rule:** Never add aggregation output to `EntitySearchTool`. If you need both records and metrics for the same entity, make two sequential tool calls.

## Smart default includes (McpEntityIncludes trait)

Entity tools (`EntitySearchTool`, `EntityReadTool`, and the plugin's `StorefrontSearchTool`) auto-apply `includes` when the caller hasn't specified them. This dramatically reduces response size by only serializing the fields AI clients actually need.

**How it works:**
1. The tool introspects the `EntityDefinition` to find all scalar fields (id, name, price, etc.)
2. Only associations explicitly requested in the criteria are included
3. Unrequested auto-loaded associations (thumbnails, extensions, translated duplicates) are stripped
4. The `translated` pseudo-field is always injected for entities with `TranslatedField` instances, ensuring inherited/resolved values (e.g. variant product names) are never lost
5. The caller can always override by passing their own `includes` in the criteria -- `translated` is still auto-injected, but narrowed to the translated fields the caller listed (see below)

**Usage in tools:**
```php
use McpEntityIncludes;

// After building the criteria, before searching -- single call handles everything
$narrowedEntities = $this->applyDefaultIncludes($definition, $criteriaObj);

// After encoding each row -- narrow the injected `translated` block (see below)
$encoded = $this->narrowTranslated($encoded, $definition, $criteriaObj, $narrowedEntities);
```

`applyDefaultIncludes()` handles two cases:
- **No includes provided**: builds smart defaults from the definition (scalar fields + requested associations + `translated`)
- **User-provided includes**: injects `translated` into the includes for any entity with translated fields, recursing into loaded associations

`translated` is a plain array on the entity, so `includes` cannot narrow it inside the encoder. Tools therefore keep the return value of `applyDefaultIncludes()` (the entities whose `translated` was injected) and pass each encoded row through `narrowTranslated()`:
- `translated` keeps only the keys the caller listed in `includes` for that entity, for the root entity and for every encoded association that has its own `includes` entry
- Associations with the DAL `Extension` flag are narrowed too; the encoder puts them under `extensions`, so `narrowTranslated()` looks them up there
- A `translated` block that would be empty is dropped
- Entities where the caller listed `translated` themselves, associations without an `includes` entry, and calls without caller `includes` are left as they are

All entity read tools use `JsonEntityEncoder` for serialization (not the Store API serializer), so `includes`/`excludes` filtering works consistently regardless of whether the data comes from a regular or sales channel repository.

## Tool annotations (`readOnlyHint`, `destructiveHint`, ...)

Every core tool declares the tool annotations of the MCP specification with the `annotations` argument of `#[McpTool]`:

```php
use Mcp\Schema\ToolAnnotations;

#[McpTool(
    name: 'shopware-entity-delete',
    title: 'Entity Delete',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
    description: '...',
)]
```

Clients read them in `tools/list`, and in the tool definitions `shopware-tool-search` returns, to decide when to ask the user before a call.
They are hints, not enforcement: ACL and `dryRun` still protect the shop.
A tool without annotations gets the spec defaults, which describe a destructive tool that reaches outside the shop.
`McpToolRegistrationTest::testEveryCoreToolDeclaresAnnotations()` fails for a core tool on either endpoint that leaves out a hint it needs, and `McpToolAnnotationsTest` pins the values below as clients receive them.

How to choose:
- `readOnlyHint: true` when the tool never changes its environment: no shop data, no configuration, no session state.
  The spec says `destructiveHint` and `idempotentHint` are only meaningful when `readOnlyHint` is false, so read tools leave them out.
- `readOnlyHint: false` as soon as one action of the tool writes, even if `dryRun` defaults to true.
  The hints describe what the tool can do, not what one call with default arguments does.
- `destructiveHint: true` when the tool can remove or overwrite existing data: records, record fields, configuration, theme settings, order states.
  The spec reserves `destructiveHint: false` for tools that only make additive updates, so a tool that edits existing records is destructive.
  `destructiveHint: false` when the tool only creates data or changes session state.
- `idempotentHint: true` when repeating a call with the same arguments has no further effect.
  Creating records without a caller-supplied id, or firing state transitions that can start flows and send mails, is not idempotent.
- `openWorldHint: false` when the tool only acts on the shop itself.
  `openWorldHint: true` when it reaches external systems, such as fetching a caller-supplied URL.
- Leave out `title` in the annotations; the `title` argument of `#[McpTool]` already sets the display name.

| Tool | readOnly | destructive | idempotent | openWorld |
|---|---|---|---|---|
| `shopware-entity-schema`, `shopware-entity-search`, `shopware-entity-read`, `shopware-entity-aggregate`, `shopware-system-config-read` | true | | | false |
| `shopware-tool-search`, `shopware-toolsets-list` (Admin and Store API) | true | | | false |
| `shopware-store-api-context` (Store API) | true | | | false |
| `shopware-toolset-enable` (Admin and Store API) | false | false | true | false |
| `shopware-mcp-feedback` (Admin API) | true | | | true |
| `shopware-entity-upsert` | false | true | false | false |
| `shopware-media-upload` | false | true | false | true |
| `shopware-entity-delete` | false | true | true | false |
| `shopware-entity-sync` | false | true | false | false |
| `shopware-order-state` | false | true | false | false |
| `shopware-state-transition` | false | true | false | false |
| `shopware-system-config-write` | false | true | true | false |
| `shopware-theme-config` (Storefront) | false | true | true | false |

Notes on the less obvious rows:
- `shopware-mcp-feedback` writes nothing and sends nothing, so it is read-only.
  It is open-world because its result is a link that the user opens to file the report outside the shop.
- `shopware-toolset-enable` changes which tools the session advertises, so it is not read-only.
  It touches no shop data, and enabling a toolset twice changes nothing.
- `shopware-entity-upsert` is destructive because an update overwrites existing fields, even though it removes no record.
  It is not idempotent because a payload without ids creates new records on every call.
- `shopware-entity-delete` is idempotent: deleting the same records again reports them as not found and changes nothing.
- `shopware-media-upload` downloads the file from a caller-supplied URL, which makes it the only core tool reaching outside the shop.
  It is destructive because a `productId` makes the new file the product cover and replaces the current one.
- `shopware-theme-config` has a read action too, but the tool as a whole can overwrite theme settings.

### Plugin tools

Plugin and bundle tools use the same `annotations` argument of `#[McpTool]` as core tools and follow the rules above.
They are tagged `shopware.mcp.tool`, so nothing but the attribute carries the hints; a plugin tool without `annotations` is advertised with the spec defaults and clients ask the user before every call.
`McpToolRegistrationTest::testEveryCoreToolDeclaresAnnotations()` only covers core tools, so for a plugin the PHPStan rule below is the check.
The rule is registered in `core-rules.neon` only until 6.8.0, so existing extension tools without annotations keep building; a plugin opts in by adding `Shopware\Core\DevOps\StaticAnalyze\PHPStan\Rules\McpToolAnnotationRule` to the `rules` of its own PHPStan config.

PHPStan (`shopware.mcpToolAnnotation`, `McpToolAnnotationRule`) keeps the annotations consistent with the privileges of the tool: the ones of its `#[McpToolRequires]` attributes and the literal ones it checks with `requirePrivilegeResult()` or the deprecated `requirePrivilege()`.
- A tool whose privileges are all `:read` must state `readOnlyHint`, and a missing or `null` hint is reported.
  An explicit `readOnlyHint: false` is accepted, because a tool can change session state or other data no privilege covers, such as a cart, which is not a DAL entity and has no privilege.
- A tool with `readOnlyHint: true` must not have a privilege that is not a `:read` privilege, conditional ones included.
  A tool that needs `product:read` and also `product:update` for one action is not read-only.
- A tool with `destructiveHint: false` must not have a `:delete` privilege, conditional ones included.
  A `:delete` privilege only serves to remove records; `:create` and `:update` are not checked, because they also serve additive changes such as assigning a category.
- A tool without declared privileges (`#[McpToolRequiresNoPrivilege]`) is not checked; the privileges say nothing about what it does.
- An annotation or privilege that is not a literal, such as a constant or a variable passed to `requirePrivilegeResult()`, is skipped, and so is a tool that inherits `__invoke()`.

The rule reads `#[McpToolRequires]` literally.
Keep the privileges of a tool that has a read-only action and a write action in `#[McpToolRequires]` with `whenArgument`, so the write privilege makes the tool not read-only.

### App tools

An app declares the hints per tool in `Resources/mcp.xml`:

```xml
<mcp-tool name="stock-check" url="https://app.example.com/mcp/stock-check" read-only="true">
    <label>Stock Check</label>
    <required-privileges>
        <privilege>product:read</privilege>
    </required-privileges>
</mcp-tool>

<mcp-tool name="reset-prices" url="https://app.example.com/mcp/reset-prices" destructive="true">
    ...
</mcp-tool>
```

`read-only` maps to `readOnlyHint` and `destructive` to `destructiveHint`, see `AppMcpToolLoader`.
Both are optional and default to unset, not to `false`: a flag the app leaves out sends no hint, so clients keep applying the spec defaults and ask the user.
Guessing `read-only="false"` for the tools of existing apps would claim something the app never said, and guessing `destructive="false"` would let clients skip the confirmation for a tool that may overwrite data.
`idempotentHint` and `openWorldHint` have no flag yet.

The install or update of an app is rejected when a tool says `read-only="true"` and declares a `<required-privileges>` entry that is not a `:read` privilege, or says `read-only="true"` together with `destructive="true"`.
It is also rejected when a tool says `destructive="false"` and declares a `:delete` privilege.
It is rejected instead of only logged because the app developer fixes the manifest once, and a read-only hint that is wrong would silently take away the confirmation that protects the shop.

## Feedback tool (`shopware-mcp-feedback`)

An agent that is stuck calls `FeedbackTool` (a tool error it cannot resolve, a loop without progress, no tool that fits, an unclear tool description, or the user asks for it).
The tool **sends nothing**.
It returns a scrubbed report and a link to a prefilled Google Form of the MCP team.
The report is **not anonymous**: names of people and postal addresses cannot be detected by a pattern, so they stay unless they are the value of an error parameter.
The tool result therefore tells the agent to ask the user to check the report for them before opening the link.
The user opens the link, reviews the form and submits it without an account, so nothing leaves the shop without a human seeing it and the shop holds no token.

The report travels to Google in the query string of the link, and submitted reports land in a Google Sheet the MCP team triages.
The scrubbing therefore happens on the shop, before the link is built, in `Mcp/Feedback/McpFeedbackScrubber`, and its test (`McpFeedbackScrubberTest`) is the privacy contract.
Add a test case there for every rule you add or change.

- **The tool.** It is advertised on the first `tools/list` (group `discovery`, see "Tool discovery" in `../AGENTS.md`) and on both protocol eras, but unlike the three discovery meta-tools it follows the allowlist of the caller.
  `shopware.mcp.feedback_tool_enabled` (default `true`) removes it at compile time when set to `false`.
- **Input.** Structured fields only: `category` (`error`, `loop`, `missing_capability`, `unclear_tool`, `other`), `goal`, `steps` (tool and outcome), `errors` (code, message, tool, parameters), `expected`, `actual`.
  The schema of `parameters` allows an object and a list, because the SDK decodes `{}` into an empty PHP array, which its schema check takes for a list.
  A list with entries is refused by the tool, because an entry without a name can be a value such as the name of a customer.
  Tool names in `steps` and `errors` must be tools the caller can use; anything else is refused, so the field cannot carry free text.
  An error code is any string.
  It is scrubbed and capped like text, not checked against `McpToolError`, because the set of codes grows with the structured tool errors.
- **What the server adds** (`McpFeedbackEnvironment`): Shopware version, protocol revision, client name and version, enabled toolsets, and the plugins and apps that own the tools involved.
  Every plugin and app is named, and so are its tools in `steps` and `errors` and its toolsets, because a problem with an extension tool cannot be reproduced without them.
  A shop has no local marker that tells an extension from the Store from a custom one (`ExtensionStruct::SOURCE_STORE` comes only from a Store API response), so the report cannot keep only Store extensions.
  A custom name may carry the name of the shop or its agency; the user sees it in the report before opening the link.
  It never adds the shop URL, the principal or an id, and the shop's own hosts (the request, `APP_URL` and every sales channel domain) are removed from every free-text field even when no pattern would match them, as with `meinshop.at`.
- **Scrubbing rules.** Text is normalised (NFKC, invisible and control characters removed, decimal digits of any script such as Arabic-Indic or Devanagari turned into ASCII digits), then these are replaced by a placeholder in square brackets, which reads well in the form and the Sheet and is not mistaken for an HTML tag such as `<id>`:
  - URLs, `mailto:` and `javascript:` links: `[url]`
  - email addresses: `[email]`
  - 32-digit hex ids, UUIDs and any hex string of 16 digits or more: `[id]`
  - IPv4 and IPv6 addresses, with port and zone: `[ip]`
  - host names ending in a common top-level domain (`example.com`, `localhost`, `my-shop.de:8443`), internationalised labels included (`müller-shop.de`), and every host with a top-level domain outside ASCII (`пример.рф`) or in punycode: `[host]`
  - bearer tokens, JWTs, Shopware access keys (`SWIA...`, `SWUA...`, `SWSC...`, `SWPE...`) and words of 20 or more characters that mix letters and digits: `[token]`
  - numbers of 5 or more digits, which covers order and customer numbers of the default number ranges (they start at 10000), and digit groups of 9 or more digits such as phone numbers or an IBAN: `[number]`
  - `@name` mentions, also with letters outside ASCII (`@jörg`): `[mention]`
  - the value after `key=` or `key: ` when the key names a secret (`password`, `passwd`, `secret`, `token`, `api_key`, `access_key`, `private_key`, `signature`, `credentials`, also with a prefix such as `client_secret` or `x-api-key`): `[redacted]`.
    A quoted value goes up to its closing quote, and a quote that is never closed takes the rest of the text.
    The value of an `Authorization`, `Proxy-Authorization`, `Cookie` or `Set-Cookie` header takes the rest of the text, since the text has no line breaks any more.
    A value that an earlier rule already replaced stays as it is, so `Authorization: [token]` keeps its placeholder.
  - the shop hosts and the values of the errors' parameters, also nested ones, in every field: `[redacted]`.
    These literals are normalised like the text and matched before the cut and before the rules above, so a value with a line break, compatibility characters or an email address inside is still removed as a whole.
    They match case-insensitively with full Unicode case folding, so `JÖRG MÜLLER` matches the literal `Jörg Müller` and `STRASSE` matches `Straße`.
    A match that starts or ends inside a character that folds into several (`ß` into `ss`) takes that whole character.
  - Error parameters keep their names and lose their values.
- **What it leaves alone.** Dotted field paths (`product.manufacturer.name`), file names, numbers of up to 4 digits such as line numbers and HTTP status codes, dates and times.
  Three kinds of 5-digit numbers stay as well: a part of a version (`1.0.28790`), a JSON-RPC error code (`-32602`) and an SQLSTATE (`SQLSTATE[23000]`).
  Names of people and postal addresses stay, see above.
  Top-level domains that are also common field endings (`id`, `to`, `in`, `is`, `it`, `no`, `at`, `me`) are not treated as hosts.
  A four-part version number is taken for an IPv4 address, which is why the report carries the Shopware version itself.
- **Caps.** Goal, expected and actual 500 characters; at most 20 steps with 200 characters per outcome; at most 10 errors with code 64, message 300 and 20 parameter names of 64.
  Cutting happens after scrubbing, and input that is cut before scrubbing is cut back to a whole token, so half an id never stays behind.
- **The link** (`McpFeedbackFormLink`) is the responder URL of the form with `usp=pp_url` and one `entry.<id>` query parameter per report field.
  The map from report field to entry id lives in `McpFeedbackFormLink`.
  It is built to at most `McpFeedbackFormLink::MAX_URL_LENGTH` characters by shortening the longest fields; the tool result always holds the complete report.
  Google documents no limit; prefilled links of about 7800 characters opened the form in a test, links of about 11800 characters were refused with HTTP 400.
- **The form** belongs to a Google account of the framework team; ask the team for access.
  It has one question per report field: `category` (multiple choice with exactly the options `error`, `loop`, `missing_capability`, `unclear_tool` and `other`, so the link selects the option), `goal`, `steps`, `errors`, `expected`, `actual` and `environment` (paragraphs).
  It has no title question.
  Responses go to a Google Sheet of the same account, which the MCP team triages.
  Changing a question of the form changes its entry id, so update the map in `McpFeedbackFormLink` and its test with it.

## Read tools
- `EntitySchemaTool` (`shopware-entity-schema`) -- entity field/association introspection
- `EntitySearchTool` (`shopware-entity-search`) -- criteria-based search; returns records only, **never aggregations** (see below)
- `EntityAggregateTool` (`shopware-entity-aggregate`) -- aggregation-only queries (`limit: 0` internally, no entity rows in response)
- `EntityReadTool` (`shopware-entity-read`) -- single entity read by ID
- `SystemConfigReadTool` (`shopware-system-config-read`) -- read shop configuration

## Write tools
- `EntityUpsertTool` (`shopware-entity-upsert`) -- create/update entities (dryRun wraps in transaction + rollback)
- `EntityDeleteTool` (`shopware-entity-delete`) -- delete entities (dryRun shows cascade impact). Mapping entities with a composite primary key (`product_category`, `product_property`, ...) take objects naming every key field; this is how a many-to-many link is removed, because `shopware-entity-upsert` can only add links
- `EntitySyncTool` (`shopware-entity-sync`) -- bulk writes through `SyncService`: many upsert and delete operations, also on several entities, in one call (see below)
- `SystemConfigWriteTool` (`shopware-system-config-write`) -- update configuration values
- `OrderStateTool` (`shopware-order-state`) -- deprecated, use `shopware-state-transition`; changes the state of an order, its transactions, and/or deliveries in one call; applies them one by one without a batch transaction, skips records that do not offer the action and stops at the first failure; a transition whose state was committed before an event subscriber failed is reported as applied with the error (the record is in the target state of the action), as `indeterminate` when the record cannot be read again
- `StateTransitionTool` (`shopware-state-transition`) -- apply state machine transitions to any entity with a `StateMachineStateField`, checks every transition first, then applies them one by one and stops at the first failure (no batch transaction: flows, mails and webhooks run per transition and a rollback could not undo them); a transition whose state was committed before an event subscriber failed is reported as applied with the error (the record is in the target state of the action), as `indeterminate` when the record cannot be read again, since the registry dispatches the transition events after its transaction; at most `StateTransitionTool::MAX_TRANSITIONS` (100) transitions per call
- `MediaUploadTool` (`shopware-media-upload`) -- upload media from URL, optionally assign to product as cover image

### Bulk writes with `shopware-entity-sync`

`shopware-entity-sync` is the Admin API sync endpoint (`POST /api/_action/sync`) as a tool.
`operations` takes the same body as the endpoint: a list of `{"entity", "action", "payload"}` objects, or an object keyed by operation name, and a delete may use `criteria` instead of `payload`.
`SyncService` runs the operations in one call, in the `CRUD_API_SCOPE` the endpoint uses, so a failing operation writes nothing.
Its description tells the model to use it instead of `shopware-entity-upsert` and `shopware-entity-delete` for imports and bulk changes, and when writes on several entities belong to one change.

- **Dry run.** `dryRun` defaults to `true` and runs through `executeWithDryRunResult()` like every other write tool: the whole batch is written in one transaction in a `DryRunScope` and rolled back, also when its last operation fails.
  A reference from one operation to a record another operation creates is therefore checked, in either order.
  `SyncService` does not dispatch the written event of a dry run (see `Context::DRY_RUN`), so listeners, indexers and cache invalidation never see rolled back data.
  Nothing is excluded per entity: a dry run is available for every entity the DAL writes in a transaction.
- **Privileges.** `#[McpToolRequires(entityParam: 'entity', operations: [...], operationsArgument: 'operations')]` makes the executor check, before the tool runs, `<entity>:delete` for each delete, `<entity>:create` for each upsert record whose `id` is missing or does not exist yet, and `<entity>:update` for each one whose `id` exists.
  A key given as a foreign key resolver (`"id": {"resolver": "currency.iso_code", "value": "EUR"}`) is resolved with `SyncFkResolver` first, as `SyncService` does before it writes, unless the caller holds both `create` and `update`.
  A dry run needs the same privileges as the write, so it shows permission failures.
  A privilege only the DAL can see, such as the `create` of a nested association, is reported as `missing_privilege` by the tool.
- **Payload keys.** Every upsert record goes through `McpWritePayloadValidator` before anything runs, so an unknown or read-only field fails the call instead of being dropped.
  The primary key of each delete row of a mapping entity is checked like in `shopware-entity-delete`.
- **Errors.** An error in a record names it by its position within its operation (`recordIndex`), the field inside the record (`pointer`) and the operation key in `details.operation`.
  Only an upsert record carries that position: the DAL writes a delete, also one by criteria, with an empty path.
  The one exception is a delete row of a mapping entity that fails the key check before the write, which also gets a `recordIndex` within its operation.
  An error the database reports for the whole write, such as a duplicate product number, names no operation and no record.
  The failures of all operations are reported together as one `write_failed` error with `details.violations`.
  Operations should have their own `key`, a repeated key is rejected because the DAL names the failing field by it.
- **Result.** `data.results` lists, per entity and operation, what the DAL did (`insert`, `update`, `delete`), the same shape `shopware-entity-upsert` and `shopware-entity-delete` return; `data.notFound` lists deletes of records that do not exist.
  A write also reports the entities it touched on the side, see `formatWriteResults()`.
  The summary counts only the records of the entities the operations name and gives the side writes to other entities as one number.
- **`indexingBehavior` and `skipTriggerFlow`** work like the `indexing-behavior` and `sw-skip-trigger-flow` headers and are independent of `dryRun`.
  `use-queue-indexing` is accepted; `disable-indexing` and any other value are rejected, because the written data would stay unindexed until a full reindex.
  The `indexing-behavior` and `sw-skip-trigger-flow` headers on the MCP request itself are ignored, the arguments alone decide, so `_meta` always matches what was done.

### Removing many-to-many links

A many-to-many link (a product's categories, properties, tags, ...) is a row of a mapping entity such as `product_category`. MCP follows the Admin API sync endpoint here: `shopware-entity-upsert` adds links, and `shopware-entity-delete` on the mapping entity with composite key objects removes them (`[{"productId": "...", "categoryId": "..."}]`). `shopware-entity-schema` names the `mappingEntity` of every many-to-many association so the model can find it.

Version fields of the composite key (`productVersionId`, `categoryVersionId`) are optional in the key objects and default to the live version. In a versioned context (a non-live `sw-version-id`) the tool refuses to guess and asks for them: the Admin API unlinks with the context version for the parent and the live version for the referenced side, a mapping row does not say which side is which, and a wrong guess matches no row and removes nothing without an error.

We deliberately don't add a dedicated "unlink" tool for now. `shopware-entity-sync` (#20520) removes links the same way, so one model covers delete, sync and the Admin API. A new tool would also stay invisible to existing integrations until operators add it to their allowlist. Revisit this if evaluations show that models don't find the delete path, and build such a tool on the same key handling.

Don't add a "remove" flag to upsert payloads: the DAL writes every field sent on an associated record to that record.

## Merchant workflow tools (plugin)
Higher-level workflow tools for merchant operations live in the `SwagMcpMerchantAssistant` plugin (`custom/plugins/SwagMcpMerchantAssistant`), not in core. This separation keeps core tools focused on platform primitives while allowing merchant-specific tools to evolve independently.

Plugin tools are registered via `shopware.mcp.tool` DI tag and use the `merchant-*` name prefix.

## Error handling for extension developers
Tools extending `McpToolResponse` benefit from built-in error handling:
- `executeWithDryRunResult()` rolls back and rethrows the exception of the operation, so a dry run fails exactly like the write; only a failed rollback becomes a failure
- An exception a tool does not handle does not reach the client as a message. `McpToolResultReferenceHandler` maps it with `McpToolErrorMapper`: DAL write exceptions, constraint violations and database constraints get a code (`validation_failed`, `required_field_missing`, `reference_not_found`, `duplicate_value`, `delete_restricted`, `write_failed`) with the `pointer` and `recordIndex` where known, a Shopware client error stays `tool_error` with its message, and everything else is `internal_error` without its message. The exception of a database constraint and of an `internal_error` is logged on the `mcp` channel. Exceptions of the MCP SDK (`ToolCallException`) pass through unchanged, so throw one to send a message of your own.
- Do not put `$e->getMessage()` of an exception you do not know into `errorResult()`: a database message names tables, columns and values. Let it propagate, or use `McpToolErrorMapper`.
- Write tools should validate inputs before the operation (e.g., `SystemConfigWriteTool` rejects null values, entity tools validate entity existence)
- `invalidCriteriaResult()` renders a `RequestCriteriaBuilder::fromArray()` failure as an actionable message. Wrap **only** the `fromArray()` call and catch `ShopwareHttpException`: the builder reports bad payloads through several unrelated classes (`SearchRequestException` with one pointer per rejected element, `DataAbstractionLayerException` directly, `FrameworkException::associationNotFound()`, and `ApiProtectionException` / `RuntimeFieldInCriteriaException` from `ApiCriteriaValidator`). Keep the following read/search/aggregate call outside the `try`, so a real DAL failure still reaches the log instead of being reported as bad input.

## Adding a new tool
1. Create a class in this directory
2. Add `#[McpTool(name: 'shopware-{tool-name}', description: '...')]` on the class
3. If the tool only works after using another tool first, add `#[McpToolDependsOn('other-tool-name')]` (repeatable)
4. If the tool requires specific ACL privileges, add `#[McpToolRequires('privilege:operation')]` (repeatable); for entity tools use `#[McpToolRequires(entityParam: 'entity', operations: ['read'])]`. The tool executor enforces it before `__invoke()`, so do not call `$this->requirePrivilegeResult()` for a privilege you declare. If it needs no privilege, add `#[McpToolRequiresNoPrivilege(reason: '...')]` instead.
5. Extend `McpToolResponse`, declare `__invoke(): McpToolResult` and return `$this->successResult()` / `$this->errorResult()`
6. For entity tools: validate with `$this->registry->has($entity)` first. The executor names no privilege for an unknown entity, so this check is what rejects it
7. Register in `src/Core/Framework/DependencyInjection/mcp.php` with the `mcp.tool` tag
8. Add unit test in `tests/unit/Core/Framework/Mcp/Tool/`
9. Add the tool name to `expectedTools()` in `McpCapabilityDiscoveryTest` (see below)

## Validating that a tool is actually reachable

How registration works differs between core tools and plugin tools:

| Tool location | Registration mechanism | What can go wrong |
|---|---|---|
| Core (`src/Core/Framework/Mcp/Tool/`) | `mcp.tool` DI tag; the namespace is covered by the Admin API server's `registry` prefixes in `packages/mcp.php` | Missing tag; a class moved outside the configured namespaces is assigned to no server |
| Plugin (`shopware.mcp.tool` DI tag) | `McpToolDiscoveryCompilerPass` re-tags it and assigns it to the Admin API server | Missing tag; wrong tag name; attribute on method instead of class |

**For core tools**, `McpCapabilityDiscoveryTest` (`tests/integration/Core/Framework/Mcp/McpCapabilityDiscoveryTest.php`) is the authoritative check. It boots the full kernel, calls the live `/api/_mcp` endpoint, and asserts every expected capability name is present. Add new core tool names to its `expectedTools()` list.

**For plugin tools**, `McpToolDiscoveryCompilerPass` handles registration automatically from the DI tag. A missing `#[McpTool]` attribute (or attribute placed on `__invoke()` instead of the class) means the tool name cannot be extracted and the tool is silently skipped.

Quick manual check: `bin/console debug:mcp` uses the same registry as the HTTP endpoint and shows core tools, plugin tools, and app tools in one view.
