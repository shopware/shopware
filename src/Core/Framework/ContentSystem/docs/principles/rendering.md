# Rendering

Rendering turns a layout's stored elements into the elements a Store API response or a Twig template reads.

## The render validates the whole stored forest in every mode

Wiring validation and the duplicate-id check run on the whole [forest](README.md#glossary) before the partial prune,
which includes a tree the preparation listener returns. After the finalization event, `ContentPipeline::load()` checks
the finished forest again for a repeated id, which includes a tree the finalization listener returns. A defect in a
discarded subtree still fails the render. A tree that bypassed the write gate fails hard at render time. The [write
gate](README.md#terms-that-are-easy-to-confuse) must accept no wiring shape that `WiringPlanner` rejects.

| Defect | [FULL](README.md#terms-that-are-easy-to-confuse) | SKELETON |
|---|---|---|
| Wiring defect | fails | fails |
| Duplicate id | fails | fails |
| Loader or context-delivery failure | fails | does not fail |

Why: Checking after the partial prune lets one defect fail one request and pass another. The write gate runs only on DAL
writes, so a tree that bypassed it or came from a listener would render unchecked. `PartialRenderer::extractTarget()`,
the storefront's `data-element-id` and the decomposed format's `assignments` address an element by its id, so a repeated
id would address two elements.

Exceptions: The storefront renders the content of a [repeated slot](../../Layout/Type/docs/custom-types.md#repeated-slots) once per item, so one element's `data-element-id` occurs once per item in the DOM.
The id stays unique in the rendered forest.
`data-element-item` on each top-level element of the slot tells the occurrences apart.

In code:

- `ContentPipeline::load()` checks `prePruneForest` and the finished forest for a repeated id.
- `WiringPlanner::plan()` validates `prePruneForest`.
- `ContentRouteRenderingTest` pins that a wiring defect fails the render in FULL and in SKELETON.
- `ProductListingComponentTest` pins that each item of the `product-card` slot marks its top-level elements with the item index and renders that item's values.
- `ProductSliderComponentTest` pins the same for the slider's `product-card` slot, which loops over the whole loaded `products` collection in its iteration order.
- See [pipeline-steps.md](../pipeline-steps.md).

## Structure is a function independent of rendering mode

SKELETON mode runs the same render path, partial prune and finishing steps as FULL mode. A cached [skeleton
response](README.md#glossary) and a full response therefore differ in data alone. A listener never derives structure,
slots or style from a property value.

| Step on the render path | FULL | SKELETON |
|---|---|---|
| Language reduction | on | off |
| Placeholder substitution | on | off |
| Data resolution | on | off |
| Inline mapping expansion | on | off |
| Context delivery | on | off |
| Per-item mapping resolution | on | off |

Why: A client caches the skeleton and fills it with data later, so a structural difference from the full response breaks that fill. No runtime guard can compare the two within one request, so the identity must hold by construction, not by test.

In code:

- `StoredTreePreparer::prepare()` gates language reduction and placeholder substitution on `RenderingMode::FULL`.
- `ElementLowering::lower()` gates data resolution on the same mode.
- `RenderedTreeFactory` walks both modes in one traversal.
- `ContentRouteRenderingTest` pins that the skeleton equals the full response minus the properties.
- See [Rendering/README.md](../../Rendering/README.md).

## Rendering stages are direct calls handing each other typed immutable results

Rendering stages run as direct calls in an order stated once at the call site, not as priority-ordered listeners. Each stage hands the next stage a typed immutable record instead of writing into a shared mutable element. The two tree-replacement events, one over the `StoredElement` tree and one over the `RenderedElement` tree, stay the two tree-replacement extension points. No internal stage moves onto those two events.

Why: The order that the old priority bands declared never applied. A typed record carries what only its producing stage established, which a tree-in, tree-out listener cannot pass on. Pipeline stages therefore do not depend on listener priority.

In code:

- `ContentPipeline::load()` dispatches only `ContentTreePreparationEvent` and `RenderedTreeFinalizationEvent`.
- See [Event/README.md](../../Event/README.md).

Exceptions: Product-domain `ProductVariantSelectionSubscriber` enriches variant options during finalization for the product selected by mapping/fallback. It is domain postprocessing, not a pipeline stage, changes only properties, adds cache dependencies, and leaves skeletons unchanged. [Mapping runtime](../../Mapping/README.md#stored-mappings-and-rendering) describes the contract.

## The two tree-replacement events fire at fixed points

Neither event exposes the rendering mode. The preparation event fires first, before [language reduction](README.md#glossary)
and placeholder substitution. A preparation listener therefore receives each translatable property as its whole
[language map](README.md#glossary). Substitution still reaches any placeholder that the listener adds. The
finalization event fires after the finishing steps, in both modes. In FULL mode its listener receives a value derived from the chain
entry of each translatable property of a registered type, under the
[reduction rule](translation.md#language-reduction-happens-on-the-server-and-nothing-downstream-receives-a-language-map).
In SKELETON mode it receives no property value.
The pipeline checks each tree that an event hands back, under the
[render checks](#the-render-validates-the-whole-stored-forest-in-every-mode).

Why: A later event would show a listener content already reduced, substituted or pruned.

Exceptions: A returned tree that names an unregistered element type is [registry drift](wire-contract.md#structural-malformation-and-registry-drift-are-different-cases-on-read), on a returned tree as on a stored one.

In code:

- `ContentPipeline::load()` dispatches both events without a `RenderingMode`.
- It reads the tree that `replaceTree()` set.
- See [custom-listeners.md](../../Event/Listener/docs/custom-listeners.md).

## A template reads a rendered element through a fixed small surface

An element template reads `id`, `component`, `properties`, `slots` and `style`, and nothing else. The template computes
a derived value such as a class name from the stored style. The module never stores that derived value.
`Slot.html.twig` reads a request-scoped toggle, such as the preview marker, from the request. A request-scoped
toggle never enters the content model. A component takes its data through the property map.
The sixth field, `itemProperties`, holds one overlay of per-item values for each item of the enclosing [repeated slot](../../Layout/Type/docs/custom-types.md#repeated-slots).
Among templates, only `Slot.html.twig` reads it, through `forItem()`, when the template passes an `itemIndex`.
On the server, `Output/Encoder/ContentPageEncoder`, `Output/Index/ResolvedValueIndexFactory` and `Content/Seo/SalesChannel/StoreApiSeoResolver` read it to write the full and the decomposed formats and to resolve the SEO URLs in the overlays.
`forItem()` merges that item's overlay into `properties` throughout the subtree, so a component template still reads one plain property map.

Why: `RenderedElement` must keep every field that a template can read. A stored toggle is saved with the layout and applies to every request.
The content of a repeated slot is stored and rendered once, so the values that differ per item need a field of their own beside the shared ones.

In code:

- `RenderedElement` has the six fields only.
- `RenderedElement::forItem()` returns a copy without overlays and returns the shared map for an index without an overlay.
- `Slot.html.twig` calls `forItem()` when `itemIndex` is set, derives the class string from `style.values` and hands the property map to the component.
- `StoredElement` has no class field.
- See [stored-and-rendered.md](../stored-and-rendered.md).

## A null in the `properties` of a `RenderedElement` means a resolution found nothing

An unfulfilled key stays absent from the `properties` of a `RenderedElement`. A null there means a loader's `notFound()`
or a context delivery that resolved to nothing, including ordinary optional dotted paths and a mapping that explicitly resolves null. For ordinary unmapped properties that null overwrites the stored value in the [working map](README.md#glossary). Context distribution reads the working map, so a [provider](README.md#glossary) passes on its
rendered value. An undelivered [consumer](README.md#glossary) key and an authored null stay absent. Mapping fallback is an explicit exception: a missing/empty whole-field source may retain authored content, a null loader result does not overwrite that fallback, and a rejected mapping stays omitted from rendering and distribution. See [mapping outcomes](data-mapping.md#admission-and-missing-data-are-separate-outcomes). No per-element signal or log entry records why an element rendered null, and the module defers observability for render-time
degradation.

Why: A stale stored value left by a loader that found nothing is a degraded output that looks valid, which the
[fail-fast rule](failure-and-loss.md#a-component-throws-where-it-meets-invalid-data-and-nothing-degrades-silently) bans.
A null therefore tells the reader that a resolution ran.

In code:

- `RenderedElementFactory::create()` overwrites stored values with loader values.
- It reads the loader values with `array_key_exists`.
- It skips an authored null.
- `ContextDeliveryResolver` overwrites stored values with loader values in the working map that it builds for `ContextDistributor::distribute()`.
- See [listener-api.md](../../Event/Listener/docs/listener-api.md).

```text
stored    Sw:Text: headline = null (authored), product = null, data requirement on product
loader    product found nothing: ['product' => null]
rendered  ['product' => null], no headline key
stored    Sw:Tile: data requirement on product, required consumer category, nothing delivered
rendered  ['product' => null], no category key
```
