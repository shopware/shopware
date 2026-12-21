# Output

Response formatting and encoding. Operates on the finished rendered forest (`Rendering/RenderedElement`) — read-only extraction and formatting, no database queries.

One exception sits ahead of the render step rather than after it: `ElementTreePruner`, and `PartialRenderer::pruneToTarget()` which drives it, run on the stored tree, before anything is rendered.

## Response Formats

Three formats write their own body out of the finished render, each through a page encoder of its own:
- **full** → `Encoder/ContentPageEncoder` walks the forest and writes the page keys (`id`, `name`, `version`, `elements`), the property values and every element's keys: `id`, `component`, `properties`, then `itemProperties`, `slots` and `style` omitted when empty, `apiAlias` last, on every node at every depth. `itemProperties` is the list of per-item overlays of an element inside a repeated slot, one property map per item, and each overlay passes the same per-leaf `StructEncoder` gate as `properties`.
- **decomposed** → `Encoder/ContentDecomposedPageEncoder` projects the same node shape without property values, repeating the `content_skeleton_element` alias as its own constant, not building `ContentSkeletonElement`. It reads the maps of `Encoder/ResolvedValueIndexEncoder` (`data`: ref → value; `assignments`: element id → property key → ref; `itemAssignments`: element id → one property key → ref map per item, omitted when no element has item values)
- **data** → `Encoder/ContentDataPageEncoder` writes `id`, `name` and `version` alongside those maps, carrying no element structure — the half a client fetches once it already holds a cached skeleton

The decomposed and data formats are siblings over the same `Index/ResolvedValueIndex` rather than one derived from the other.

Overlay `i` in `itemProperties` and map `i` in `itemAssignments` belong to [item `i`](../Layout/Type/docs/custom-types.md#repeated-slots) of the collection under the slot owner's `repeat.over` property, in `properties` (full) or through `assignments` into `data` (decomposed, data).
The response carries neither `repeat` nor that property name; a client takes it from the owner's type, such as `listing` for `Sw:Product:Listing`.
For an `EntitySearchResult` the overlays follow its entities, but in 6.7 the response carries only its inherited `elements`, so a client pairs overlay `i` with `elements[i]`.
Both lists match unless an extension changes only one of them: `getEntities()` directly, or the result through a deprecated collection method other than `add()` and `clear()`.
From 6.8 the result holds a single collection.

The full format pays for its self-contained elements in payload size.
An element inside a repeated slot carries each item's values again in `itemProperties`, so the products of a listing whose card maps product values arrive once in the listing's own `listing` property and once more, per item, in the overlays of the card's elements.
For a headless client that roughly doubles the product payload of such a listing.
Overlays that point into the collection instead of repeating its items are a later story.

Which PHP instance a ref ends up carrying follows from which of `Index/ResolvedValueIndexFactory`'s lookups deduped it. A ref carries the instance present when it was created. A later loader-resolved key deduped through the loader identity map (keyed on `source|configHash|<identity>`) reuses that ref without comparing values. The wire serves the first element's instance whether or not the second load produced the same object. Why the key skips a value comparison: [Also true by construction](../docs/principles/data-loading.md#also-true-by-construction). The instance map, keyed on `spl_object_id()`, makes a broadcast delivery share its provider's ref, because a broadcast hands out one object. The value map never sees an object at all: it runs only for non-object non-null values, compared by `StoredValue::equals()` semantics. Every explicit null shares one ref regardless of origin. The values of item overlays get their refs after their element's own keys, item by item, through the same three lookups, so a value an item shares with another key shares its ref.

The fourth format keeps passing through the framework encoder as a plain struct:
- **skeleton** → `Format/SkeletonResponseFactory` projects the forest through `Struct/ContentSkeletonElement::fromRendered()`, keeping id, component, slots and style and dropping every property value and item overlay

Every route goes through a format-specific `AbstractResponseFactory` implementation, which takes the pipeline's `RenderResult` (the finished rendered forest, its layout reference, and an optional resolved-value index). The three encoded formats hand the whole result to their route response. It builds a `Struct/ContentPage` off it to hand the framework as its struct and keeps the result behind `getRenderResult()` for the encoder to read. The skeleton factory builds its `Struct/ContentSkeletonPage` on the spot and passes only that.

## Partial Rendering

Extracts specific element subtree via `?elementId` parameter. `SubTreeExtractor` searches roots sequentially — first match returned. Same elementId in multiple roots returns only first occurrence. The [partial prune](../docs/principles/README.md#glossary) keeps context-dependent ancestors through the render step so data still flows correctly to the target; extraction then drops those ancestors and returns only the target subtree. A target inside a [repeated slot](../Layout/Type/docs/custom-types.md#repeated-slots) whose subtree carries an item-scoped mapping or an item token also keeps the owner of the outermost repeated slot on its path, whose working value lists the items, and the ancestors that owner takes its own data from.

The pruner and the extractor therefore sit on opposite sides of the render step. `ElementTreePruner` rebuilds the kept path out of `StoredElement`s through `StoredElement::withSlots()`, never through the constructor, the same idiom as `Layout/StoredTree`'s surgery. `ElementTreePruner` reports a root that does not hold the target as `null` rather than as an error, because the forest has other roots to try. `PartialRenderer::extractTarget()` is the one place a genuinely absent target becomes `elementNotFound`.

Partial rendering is independent of the response format. `SubTreeExtractor` returns the found instance rather than a copy: `RenderedElement` is `final readonly`, so nothing can mutate what the rest of the tree still points at.

## Subdirectories

- **Struct/** - Response data structures: `ContentPage`, the page the encoded formats' responses build off the render result and expose as their struct. `ContentSkeletonPage` / `ContentSkeletonElement` serve the skeleton format. `EncodedContentPage` is the carrier that hands an already-encoded body and the alias it reports to the framework's response encoding
- **Format/** - Response factory implementations (Full, Decomposed, Skeleton, Data)
- **Encoder/** - The module's own wire shape: `ContentPageEncoder`, `ContentDecomposedPageEncoder` and `ContentDataPageEncoder`, the `ResolvedValueIndexEncoder` the latter two share, and `ContentResponseEncodingListener` (`kernel.response`, between `StoreApiSeoResolver` and `StoreApiResponseListener`), which swaps those three formats' responses for the carrier through an explicit `match` over the three concrete `SalesChannel/AbstractContentRouteResponse` classes, not a common encoder interface
- **Index/** - `ResolvedValueIndex` and its factory, the value model the decomposed and data formats are built on
