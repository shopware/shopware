# Api

Admin API controllers for the content system. Store API rendering lives in `SalesChannel/`. The Admin-scoped (`ApiRouteScope`) endpoints: layout preview, resolve-and-diagnose, the stateless draft mutation actions, and persisted mutation actions that commit one edit to a stored layout.

## Key Classes

- `ContentPreviewController` - Binds `ContentPreviewRequest` via `#[MapRequestPayload]`, delegates to `ContentPreviewPageBuilder`, and returns a short-lived, openable preview URL for an unsaved draft layout. There is no direct render route, so checking well-formedness or resolvability without creating a token goes through the diagnose route instead. Route, token creation, and `StoredElementCodec::decode()`: [docs/preview-url.md](docs/preview-url.md). See [Preview is a second entry into the one rendering path, never a second storage path](../docs/principles/preview.md#preview-is-a-second-entry-into-the-one-rendering-path-never-a-second-storage-path).
- `ContentPreviewPageBuilder` - Builds the page for a `ContentPreviewRequest` against `RenderingSpecification` from `resolveWithoutLayout()`, in `RenderingMode::FULL` with an empty `RenderingCacheContext`, without value-index collection.
- `ContentPreviewPayloadStore` - Holds a serialized `ContentPreviewRequest` envelope under a 32-character token in the application cache for five minutes, never in the database; both directions, with their faults: [docs/preview-url.md](docs/preview-url.md).
- `ContentPreviewRequest` - Request body bound via `#[MapRequestPayload]` on the action parameter. Fields: [docs/preview-url.md](docs/preview-url.md#request). The `layout` stays raw and is decoded by `DraftLayoutDecoder` ([one decode path](../docs/principles/drafts-and-gates.md#draft-and-persisted-paths-decode-and-check-through-the-same-components)).
- `ContentDiagnoseController` - Single `POST /api/_action/content-system/layout/diagnose` action. Decodes the draft layout via `DraftLayoutDecoder` (lenient: config defects are reported as `invalid_config` diagnostics, not request failures); never reads or writes the stored `content_layout` entity. Optionally binds `rootSource` via `Adapter/RootSourceRegistry::resolveGated()`, the same path the draft mutation routes use and distinct from the preview action's assignment-free `resolveWithoutLayout()`. It returns a `DiagnoseResponse`: per-element resolutions plus a well-formedness/resolvability report. No persistence, no rendering.
- `ContentInlineMappingParseController` - `POST /api/_action/content-system/inline-mapping/parse`, ACL `content_layout:read`.
  Parses one field per request, with the caller's revision.
  Returns PHP-owned token spans with UTF-8 byte offsets, verbatim and canonical text, placement, and the echoed client revision.
  Malformed tokens have `canonicalToken: null`; valid unavailable sources retain canonical text.
  See the [parser API reference](docs/inline-mapping-parse.md) and [wire schema](../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-inline-mapping-parse.json).
- `ContentDiagnoseRequest` - envelope DTO bound via `#[MapRequestPayload]` on the action parameter. The source selection and unbound-draft checks are documented under [mapping findings](docs/diagnose-response.md#mapping-findings).
- `DraftLayoutDecoder` - Shared draft-layout decode (pre-decode `id`/`component` check plus `Layout/Codec/StoredElementCodec::decode()`) used by preview, diagnose, and mutation routes. `decode()` is strict (a malformed/config-defective element is a 400 `invalidLayoutStructure`); `decodeLintable()` is lenient (config defects become `invalid_config` violations, the rest survives) for the diagnose route.
- `LayoutMutationController` - The stateless draft mutation actions, one per `Mutation/Op` operation, run through `Mutation/MutationPipeline`, each under ACL `content_layout:read`. Each returns a `MutationResponse` without persisting. `update-element-properties` writes or drops the given keys, and `translate-element` replaces the language maps of declared translatable keys only. Routes/contract: [docs/mutation.md](docs/mutation.md); rejection codes: [docs/mutation-errors.md](docs/mutation-errors.md).
- `ContentLayoutMutationController` - The persisted counterpart: commits one edit to a stored layout via `Mutation/PersistedLayoutMutator`: a live edit through the resolvability gates, a draft edit (`draftId`) for well-formedness only, since publishing enforces resolvability. The persisted routes add their own failure conditions (missing layout, version conflict). Routes/contract: [docs/persisted-mutation.md](docs/persisted-mutation.md); errors: [docs/persisted-mutation-errors.md](docs/persisted-mutation-errors.md).
- `ContentLayoutWriteController` - Writes the `layout` column of stored layouts as their new live revisions through `LayoutRevisionService::write()`, guarded per row by `expectedHeadRevisionId`, and answers the live revision id a write expects. Binds `ContentLayoutWriteRequest`. Routes: [docs/persisted-mutation.md](docs/persisted-mutation.md#live-writes).
- `ContentLayoutDraftController` - Lists, reads, creates, discards and publishes the drafts of a stored layout, and lists the published revisions a rollback can start from; a draft is edited through the persisted mutation routes with `draftId`. Binds `ContentLayoutCreateDraftRequest` and `ContentLayoutDraftTargetRequest` via `#[MapRequestPayload]`. Routes: [docs/persisted-mutation.md](docs/persisted-mutation.md#drafts).
- `ContentLayoutOverviewController` - `GET /api/_action/content-system/layout/overview`, ACL `content_layout:read`.
  Answers every stored layout with its kind, status, last edit, usage, assigned entities and defaults, read by `Layout/Overview/LayoutOverviewLoader` for the request without a cache.
  See the [overview reference](docs/layout-overview.md) and [wire schema](../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-overview.json).
- `ContentLayoutCreateController` - `POST /api/_action/content-system/layout/create`, ACL `content_layout:create`.
  Creates a product template, a category template, or a page with its inactive landing page through `Layout/Overview/LayoutCreator`, all or nothing.
  Binds `ContentLayoutCreateRequest`.
  See the [create reference](docs/layout-create.md) and [wire schema](../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-create.json).
- Draft mutation request DTOs - One per action, each bound via `#[MapRequestPayload]`, carrying the raw `layout`, the operation's parameters, and `rootSource` (required and non-blank for `MapPropertyRequest`, optional otherwise). Class names/field shape: [docs/mutation.md](docs/mutation.md#request).
- Persisted mutation request DTOs - One per action, each bound via `#[MapRequestPayload]`, carrying the operation's parameters plus `expectedHeadRevisionId` and the optional `draftId`, read into a `MutationTarget` through the `TargetsMutation` trait; no `layout` field (loaded from storage), no `rootSource` field. Class names/field shape: [docs/persisted-mutation.md](docs/persisted-mutation.md#request).
- `LayoutDiagnosticsResultNormalizer` - Zero-dependency normalizer for the diagnostics half of an admin content response (resolutions map, diagnostics report). Invoked inside `MutationResponse`/`DiagnoseResponse` factories so the diagnostics half of every admin content response shares one wire shape.
- `MutationResponse` - `\JsonSerializable` owning the mutation response wire shape for every draft and persisted mutation route. Class shape/field-by-field encoding: [docs/mutation-response.md](docs/mutation-response.md).
- `LayoutDraftNormalizer` - The wire shape of a draft, shared by the draft routes and the draft mutation routes: [docs/persisted-mutation.md](docs/persisted-mutation.md#drafts).
- `DiagnoseResponse` - Sibling `\JsonSerializable` owning the resolve-and-diagnose wire shape (`resolutions`, `diagnostics`). Class shape/encoding: [docs/diagnose-response.md](docs/diagnose-response.md).

## Endpoint Reference

- [docs/workflow.md](docs/workflow.md) - How introspection, mutation, diagnose, and preview chain together while a client builds a layout.
- [docs/inline-mapping-parse.md](docs/inline-mapping-parse.md) - Inline-token parsing, revisions, and error handling.
- [docs/draft-layout-decoder.md](docs/draft-layout-decoder.md) - The shared request draft-layout decode path used by the preview, diagnose, and both mutation routes.
- [docs/preview-url.md](docs/preview-url.md) - The preview action that creates a short-lived, openable URL for a draft layout: route, request envelope, response, and error model.
- [docs/diagnose.md](docs/diagnose.md) - The resolve-and-diagnose action: route, request envelope, and error model.
- [docs/diagnose-response.md](docs/diagnose-response.md) - The diagnose response body: resolutions, diagnostics, and the violation codes.
- [docs/mutation.md](docs/mutation.md) - The stateless draft mutation actions and the request envelope they share.
- [docs/mutation-response.md](docs/mutation-response.md) - The response body every stateless mutation action returns.
- [docs/mutation-errors.md](docs/mutation-errors.md) - The failure conditions that abort a stateless mutation instead of being reported in diagnostics.
- [docs/mutation-binding.md](docs/mutation-binding.md) - Applying a binding specification through `bind-element` or `insert-element`, and the automatic default applied without any client action.
- [docs/persisted-mutation.md](docs/persisted-mutation.md) - The persisted mutation actions, their request envelope, and their committed response.
- [docs/persisted-mutation-errors.md](docs/persisted-mutation-errors.md) - The failure conditions specific to the persisted mutation actions.
- [docs/layout-overview.md](docs/layout-overview.md) - The read-only overview action: one item per stored layout with status, last edit, usage and defaults.
- [docs/layout-create.md](docs/layout-create.md) - The create action of the overview: a template, or a page with its inactive landing page.

The introspection endpoints that feed these are documented with the systems they describe: element types in [../Layout/Type/docs/introspection.md](../Layout/Type/docs/introspection.md), style options in [../Layout/Element/Style/docs/introspection.md](../Layout/Element/Style/docs/introspection.md), data loaders in [../Hydration/DataLoader/docs/introspection.md](../Hydration/DataLoader/docs/introspection.md), and assignable entity types in [../Adapter/docs/introspection.md](../Adapter/docs/introspection.md).

The data-mapping catalogue is `GET /api/_info/content-system-mapping-candidates.json` (`content_layout:read`); see [data mapping](../Mapping/README.md). Draft and persisted `map-property`/`unmap-property` actions use the route and DTO tables above.
