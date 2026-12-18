# Preview URL

The preview action that creates a short-lived, openable URL for a draft layout.

`POST /api/_action/content-system/preview/entity/url`

Stores an externally supplied, **unsaved** draft layout behind a short-lived token and returns a URL that renders it against **real** entity data. A draft can then be opened or embedded (for example in an editor iframe) without re-posting the layout. The layout is neither persisted nor required to have an assignment. The target entity only needs to exist. Served by `Api/ContentPreviewController::previewUrl`. Route name: `api.action.content_system.preview.entity.url`. Requires the `content_layout:read` privilege.

Before anything is stored, the draft is admitted through the same `Api/ContentPreviewPageBuilder::build()` that opening the returned URL runs. A draft that `build()` refuses never becomes a token, including one whose mapping provider or inline expansion fails. See [Preview is a second entry into the one rendering path, never a second storage path](../../docs/principles/preview.md#preview-is-a-second-entry-into-the-one-rendering-path-never-a-second-storage-path).

The payload is held by `Api/ContentPreviewPayloadStore` under a 32-character token in the application cache for five minutes, never in the database. The returned URL points at the Storefront render route `GET /content-system/preview/{token}` (`frontend.content-system.preview`). It loads the payload back, builds the page through the same `ContentPreviewPageBuilder`, and serves the `ContentPage` as an embeddable page. Its `frame-ancestors` CSP is derived from the request `Referer`. An expired or unknown token renders a `404`. A hit that is not exactly what `ContentPreviewRequest` declares (its field set and its constraint attributes, validated against the rebuilt DTO) throws `previewPayloadInvalid` (500, `CONTENT_SYSTEM__PREVIEW_PAYLOAD_INVALID`) instead.

## Request

The `ContentPreviewRequest` envelope:

| Field | Required | Notes |
|---|---|---|
| `layout` | yes | Raw element-tree array; decoded through the same path as a stored layout (`Layout/Codec/StoredElementCodec::decode()`). |
| `rootAssociations` | yes | The association paths the page entity is loaded with, relative to the entity behind the root source of `entityType`, such as `manufacturer.media`. Only the shape is checked (`Layout/RootAssociation/RootAssociationList`): a list of paths of one or more non-empty segments joined by `.`. A path that does not resolve is carried and loads nothing. The token keeps the list, so the opened URL renders with it ([automatic data loading](../../Adapter/docs/automatic-data-loading.md)). |
| `entityType` | yes | One of the `content-system-entity-types.json` values; selected by exact match, never as a URL segment. |
| `entityId` | yes | Id of the entity to hydrate against; the entity must exist. |
| `salesChannelId` | yes | Sales channel whose context is synthesized for rendering. |
| `languageId`, `currencyId`, `domainId`, `customerId` | no | Override the synthesized sales channel context. |
| `queryParameters` | no | Forwarded as request query; `elementId` selects a single element for partial preview. Member names must not be strings PHP casts to integers (`0`, `12`, `-3`), because the stored envelope is a string-keyed map. |

## Response

`200 OK` with a single field. The build has completed; only the request envelope is cached for later rendering:

```json
{ "url": "https://<host>/content-system/preview/<token>" }
```

## Errors

Malformed requests and layouts are rejected with `400 Bad Request` (`ContentSystemException`). Creating the URL runs `ContentPreviewPageBuilder::build()`, so it renders against real entity data too. A fault raised during hydration keeps its own status instead of collapsing to 400 (see the HTTP column). The store write adds one further failure:

| Condition | HTTP | Factory / source |
|---|---|---|
| Missing/invalid request field | 400 | `#[MapRequestPayload]` validation (forced to 400) |
| A `queryParameters` member name PHP casts to an integer | 400 | `ContentPreviewRequest::rejectNonStringQueryParameterNames()`, through the same `#[MapRequestPayload]` validation |
| An `includes` or `excludes` parameter in any of the attribute, query or request bag | 400 | `fieldSelectionNotSupported`, as on the store-api content routes |
| `entityType` matches no specification source | 400 | `unknownEntityType` |
| Layout element missing a non-empty string `id`/`component`; a duplicate element `id`, nesting past the maximum depth, or a non-array nested child; or an element config that is a [client defect](../../docs/principles/README.md#glossary) | 400 | `invalidLayoutStructure` |
| Layout has any intrinsic-scope error `LayoutDiagnostics` reports | 400 | `elementTypesInvalid` (via `DraftLayoutChecker`, which surfaces every intrinsic-scope error from `LayoutDiagnostics`; the message carries the violation, not its code) |
| Collective validation fails or a per-file/per-row load step raises the matching `*_LOAD_FAILED` code for the element-type or style-option registry | 500 | `ELEMENT_TYPE_LOAD_FAILED` or `STYLE_OPTION_LOAD_FAILED` propagates from the registry read |
| Data-loader source not registered | 500 | `ContentSystemException::dataLoaderNotRegistered`, thrown while resolving the loader for a source (`DataLoaderProvider`), outside any loader's `load()` |
| A non-empty `rootAssociations` while the specification of `entityType` has no page requirement named after its root source and loaded by `EntityLoader` | 500 | `rootAssociationsWithoutEntityRequirement` (`CONTENT_SYSTEM__ROOT_ASSOCIATIONS_WITHOUT_ENTITY_REQUIREMENT`), thrown by `ContentPipeline::load()`; no token is stored |
| Non-degradable hydration fault (`\TypeError`, a database failure, any exception outside `ShopwareHttpException`) | 500 | propagates through `load()` by design |
| Invalid sales channel id | 404 / 412 | `SalesChannelException` (not a `ContentSystemException`) |
| Inline mapping exceeds 1 MiB per property or 4 MiB per render | 500 | `inlineMappingExpansionTooLarge` (`CONTENT_SYSTEM__INLINE_MAPPING_EXPANSION_TOO_LARGE`); no token is stored |
| Inline token scanning or path validation fails in PCRE | 500 | `inlineMappingParsingFailed` (`CONTENT_SYSTEM__INLINE_MAPPING_PARSING_FAILED`); no token is stored |
| An inline-mapped authored property, or one entry of its language map, exceeds 256 KiB | 400 | `inlineMappingInputTooLarge` |
| The cache rejects the payload write | 500 | `ContentSystemException::previewPayloadStoreFailed` |

Entity resolution and hydration run when the URL is created as well as when it is opened, so `unknownEntityType` and hydration faults are raised here too. A target entity that does not exist, or an unresolvable data requirement inside a loader, is no failure at all. The loader degrades that element to `notFound()` and the preview renders without it.

The decoder is the write's own, `Layout/Codec/StoredElementCodec` ([same components](../../docs/principles/drafts-and-gates.md#draft-and-persisted-paths-decode-and-check-through-the-same-components)): a scalar `slots`, `dataRequirements`, context map, `style`, or attribution list is a 400 here exactly as on write.

Runtime definition failures also include invalid filenames and binding canonicalization/type errors (500 with their specific codes). Preset-loading operations additionally expose preset load and validation errors. See [definition-load errors](../../docs/definition-load-errors.md) for the code/status mapping and app-install distinction.

Mapping provider faults propagate with their normal status/code. Missing or empty values use the shared rendering rules without additional preview warnings. The outer Storefront content-page catch differs from Store API and preview failure handling; see [runtime error handling](../../Mapping/README.md#runtime-error-handling).
