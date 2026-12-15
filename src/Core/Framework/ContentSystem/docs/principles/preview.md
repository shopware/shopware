# Preview

Preview shows an editor an unsaved draft rendered against real data, from the Admin API token to the page the storefront renders.

## Preview is a second entry into the one rendering path, never a second storage path

Admin and storefront preview render a decoded draft through one `ContentPreviewPageBuilder::build()` and through the `ContentPipeline::load()` that serves persisted layouts. The token route runs that build as its gate and stores only the request. A token is stored only after a successful build; redemption runs a fresh build against current data and can encounter later failures. A malformed stored envelope is a server fault, and the token is the credential for redeeming the preview.

Why: A validate-only check can accept a draft that the render later fails on. Redeeming the token then returns a 500 the editor cannot act on, instead of a rejection at creation.

In code:

- `ContentPreviewPayloadStore::load()` throws `previewPayloadInvalid` for a malformed stored envelope.
- Only the token route requires `content_layout:read`.
- `ContentSystemPreviewControllerTest` pins that redemption renders through the pipeline and a malformed envelope is a server fault.
- See [preview-url.md](../../Api/docs/preview-url.md).

## The editor's preview shows what the storefront renders

Preview is the storefront's own render. The preview route runs `ContentPipeline::load()` in [FULL mode](README.md#terms-that-are-easy-to-confuse) with the storefront's templates, as serving does. The admin API sends the preview as a URL, not as inlined markup. Preview is the one place where admin and storefront element-type names must agree.

The preview builds its sales-channel context from the ids in the payload through `SalesChannelContextService`, not from the request's domain. The storefront's domain resolution maps active sales channels only, and a preview must render a sales channel before its activation. The preview therefore does not reproduce the domain-derived request state, the session's customer and cart, or the rule ids that follow from them. A customer is previewed by id, without a cart. A listener or plugin that reads the request sees the request of the administration host, and that is not a defect.

Why: An admin-side approximation renders differently from the storefront, so authors fix what only the approximation shows, not what shoppers see. A real storefront request cannot reach an inactive sales channel.

Exceptions: On the preview route, the storefront gives each element a `preview` flag. An element with that flag may show an authoring placeholder that the storefront hides. `Sw:Product:Manufacturer` shows an authoring placeholder that the storefront hides.

In code:

- `ContentPreviewController::previewUrl()` returns only a URL.
- `ContentSystemPreviewController::preview()` renders the storefront content page through `preview.html.twig`.
- See [preview-url.md](../../Api/docs/preview-url.md).

## Preview rejects what it cannot render and reports nothing else

Preview renders a draft or rejects its malformed structure/intrinsic errors with a 400. Runtime provider errors, parser-engine faults, and output exhaustion retain their own failure status; they are not converted into successful blank output or generic validation errors. See [mapping error boundaries](../../Mapping/README.md#runtime-error-handling). Of the layout diagnostics, only intrinsic errors make preview reject a draft, except an element of an unregistered type: preview is the only path that accepts it, and the storefront shows a notice naming the missing type in its place, so an author sees the rest of the draft and which element to replace. Apart from that notice, warnings and resolvability findings never appear in preview. The layout write may still reject a draft that previews, as [drafts-and-gates.md](drafts-and-gates.md#the-module-holds-a-draft-to-well-formedness) states, and the editor's save path must show that rejection.

Why: Preview renders or rejects, so a warning would block a renderable draft. The diagnose route reports. Rejecting a draft for an element of an unregistered type would hide the whole draft, so preview shows a notice in its place instead.

In code:

- `DraftLayoutChecker::check()` keeps only `DiagnosticsReport::intrinsicErrors()`.
- `ContentPreviewPageBuilder::build()` throws those errors as `elementTypesInvalid`, apart from `UnregisteredComponent`, which only it accepts.
- `components/Slot.html.twig` renders an element whose component `is not content_element_type` as a danger `Sw:Alert` in the preview only; the Twig test comes from `Layout/Type/ElementTypeTwigExtension`.
- See [preview-url.md](../../Api/docs/preview-url.md#errors).
