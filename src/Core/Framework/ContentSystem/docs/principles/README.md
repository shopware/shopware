# Principles

## Terms that are easy to confuse

| Pair | What they share | The one axis on which they differ | Governed by |
|---|---|---|---|
| stored element / rendered element | Both describe one element of a layout tree. | `StoredElement` is what a layout persists, with wiring and wrapped values. `RenderedElement` is what a page serves, with raw values and no wiring. | [stored-model.md](stored-model.md) |
| present null / absent key | Neither gives the property a non-null value. | `LayoutDefaultSeeder` fills an absent key and never a present null. | [values.md](values.md) |
| ordinary wiring / data mapping | Both can deliver a value to an element property. | A typed `source` marks a mapping; its catalogue admission and fallback rules differ from ordinary wiring. | [data-mapping.md](data-mapping.md) |
| FULL / SKELETON | Both run the one render path and produce the same structure. | FULL resolves data. SKELETON switches off the steps the [mode table](rendering.md#structure-is-a-function-independent-of-rendering-mode) lists. | [rendering.md](rendering.md) |
| write gate / write boundary | Both sit on the DAL write path of a layout tree. | The write boundary (`LayoutWriteBoundary::apply()`) returns a new tree from its passes, while the write gate (`LayoutGate`, `StoredTreeConstraints`) only checks the tree. | [write-admission.md](write-admission.md), [drafts-and-gates.md](drafts-and-gates.md) |
| unsaved draft / layout draft | Both are layout trees under edit. | An unsaved draft is the stateless tree a draft route receives and returns. A layout draft is stored, as pointers into the layout's revision graph. | [drafts-and-gates.md](drafts-and-gates.md), [revision-graph.md](revision-graph.md) |
| client defect / internal fault | Both are defects that `ContentSystemException` throws. | A code a client causes through the element tree is a client defect (`CLIENT_DEFECT_CODES`), while a defect whose only possible cause is a core or plugin bug or data that bypassed the write gate is an internal fault. | [failure-and-loss.md](failure-and-loss.md) |
| no input / found nothing | Both name what a loader read outside the stored layout. | With no input the loader read nothing outside the stored layout, so the layout tags of the render cover the result. A loader that found nothing ran its own lookup, and its empty result depends on what that lookup requested. | [caching.md](caching.md) |
| interface translation / content translation | Both make text appear in more than one language. | Interface translation resolves snippet keys for declaration text the Administration shows, while content translation stores per-language property values as language maps. | [extending.md](../extending.md#administration-translations), [translation.md](translation.md) |

## Glossary

- consumer: an element's declared need for a context value under a key, scoped to its parent or to root context (`ContextConsumer`).
- provider: an element's declaration that it serves a context value to its direct children (`ContextProvider`).
- root source: what a layout is bound to, a DAL entity type, a section or `none` (`RootSourceRegistry::knownRootSources()`).
- mapping candidate: a provider-curated typed source, effective output type, and cardinality offered for a layout root: [data-mapping.md](data-mapping.md).
- root context: the context that a layout's root source supplies and that any element reaches through a root-scoped consumer (`RootSourceRegistry::resolve()`).
- prove resolvable: `ContentLayoutWriteValidator` shows through `LayoutGate::resolvability()` that a stored layout resolves against its root context.
- forest: the list of root elements of one layout tree, stored (`StoredTree::$roots`) or rendered.
- virtual root: the element that `VirtualRootWrapper::wrap()` puts around the stored forest when the specification
  declares page-level data requirements, holding the placeholder values those requirements resolve against.
- partial prune: `PartialRenderer::pruneToTarget()`, which cuts the stored forest of an `?elementId` request down to
  the target's subtree and the path of ancestors above it, in both rendering modes.
- finishing steps: `VirtualRootWrapper::unwrap()` when the virtual root survived the partial prune, then
  `PartialRenderer::extractTarget()` when the request names a target, on the rendered forest before the finalization
  event.
- working map: the values an element's providers serve from, its stored values combined with loader and delivered context values under the [mapping fallback/omission rules](data-mapping.md#admission-and-missing-data-are-separate-outcomes), built by `ContextDeliveryResolver` for `ContextDistributor::distribute()`.
- response format: the Store API body, one of full (property values inline), decomposed (structure without
  property values plus the `data` and `assignments` maps), data (the two maps only) or skeleton
  (structure without property values). Only skeleton renders in `RenderingMode::SKELETON`.
- draft pipeline: `MutationPipeline::run()`, which applies a mutation operation to a decoded draft and writes its derived consumer wiring.
- the module: the Content System under `src/Core/Framework/ContentSystem/`.
- present null, authored null, absent: a key whose value is null (authored when the author wrote it) and a key missing from the map: [values.md](values.md#a-present-null-and-an-absent-key-are-different-states).
- client defect: a code that a client causes through the element tree, listed in `CLIENT_DEFECT_CODES`: [failure-and-loss.md](failure-and-loss.md#the-cause-of-a-defect-sets-its-classification-and-http-status-is-a-separate-axis).
- write boundary: `LayoutWriteBoundary::apply()`, the one path every DAL write of a layout takes: [write-admission.md](write-admission.md#every-layout-write-passes-through-the-write-boundary-a-single-choke-point).
- write gate: the checks that reject a `content_layout` write, `LayoutGate` through `ContentLayoutWriteValidator` and the `StoredTreeConstraints` descriptor: [drafts-and-gates.md](drafts-and-gates.md#the-module-holds-a-draft-to-well-formedness).
- conformance validator: `PropertyTypeConformanceValidator`, the descriptor's check of a property value against its declared primitive type.
- constraint descriptor: `StoredTreeConstraints`, the DAL write constraints over the stored forest that keep their own copy of the codec's rules: [write-admission.md](write-admission.md#no-dal-write-can-bypass-the-constraint-descriptor).
- language map: the stored value of a translatable property, one entry per language id: [translation.md](translation.md#translations-live-inline-in-the-element-tree-as-language-maps).
- language reduction: the FULL mode step of `StoredTreePreparer` that replaces each language map with one entry: [translation.md](translation.md#language-reduction-happens-on-the-server-and-nothing-downstream-receives-a-language-map).
- revision: a stored state of a layout's tree, a node of the layout's revision graph with its parent: [revision-graph.md](revision-graph.md).
- live revision: the revision whose tree the `layout` column holds: [revision-graph.md](revision-graph.md#the-layout-column-holds-the-live-revisions-tree).
- live pointer: `live_content_layout_id`, set on the live revision of a layout: [revision-graph.md](revision-graph.md#the-layout-column-holds-the-live-revisions-tree).
- loss, dropped, orphaned: what a mutation response reports, a discarded property or wiring key (dropped) or a detached child it returns (orphaned): [failure-and-loss.md](failure-and-loss.md#the-module-drops-nothing-silently-and-reports-every-loss).
- cache context: the `RenderingCacheContext` of one render, which collects the cache tags the render path adds and can mark the render as uncacheable.
- covering tag: a recorded cache tag that every change of a value invalidates: [caching.md](caching.md#the-http-cache-stores-a-render-only-when-every-value-it-shows-has-a-recorded-covering-tag).
- no input, found nothing: a loader result that read nothing outside the stored layout,
  or one whose own lookup found nothing or threw a caught `ShopwareHttpException`.
  `noLookup()` states that no data lookup ran, and `layoutOnly()` that the loader read nothing outside the stored layout.
  `foundNothing()` and `foundNothingUncacheable()` state found nothing: [caching.md](caching.md#the-http-cache-stores-a-render-only-when-every-value-it-shows-has-a-recorded-covering-tag).

In this module, "context" is the per-element delivery map. In the platform, `Context` is the Shopware context object.

## Module map

```mermaid
graph LR
    W(["Layout write<br/>layout write route, persisted mutations, publish, system-scope DAL"])
    WB["Write boundary<br/>LayoutWriteBoundary::apply()"]
    WG{{"Write gate<br/>LayoutGate, StoredTreeConstraints"}}
    SF[("Stored forest<br/>StoredElement")]
    W --> WB --> WG -- "admitted" --> SF

    RP["Render path: ContentPipeline::load(), see data-flow.md"]

    SF --> RP
    RP -- "rendered forest" --> SR(["Store API response<br/>RenderedElement"])
    SF -. "stored shape" .-> AR(["Admin API body<br/>StoredElement"])

    classDef wire fill:#e3f2fd,stroke:#1565c0,stroke-width:1px,color:#0d47a1
    classDef step fill:#e8f5e9,stroke:#2e7d32,stroke-width:2px,color:#1b5e20
    classDef gate fill:#fdecea,stroke:#c62828,stroke-width:2px,color:#b71c1c
    classDef data fill:#f3e5f5,stroke:#6a1b9a,stroke-width:2px,color:#4a148c
    class W,SR,AR wire
    class WB,RP step
    class WG gate
    class SF data
```

The render path's steps are in [data-flow.md](../data-flow.md).

## Index

### By task

- A layout write is rejected: [write-admission.md](write-admission.md), [drafts-and-gates.md](drafts-and-gates.md), [values.md](values.md)
- A publish or a live write conflicts: [revision-graph.md](revision-graph.md)
- A mapping is unavailable, has the wrong value, or is overridden: [data-mapping.md](data-mapping.md)
- A rendered value is wrong: [rendering.md](rendering.md), [data-loading.md](data-loading.md), [context-wiring.md](context-wiring.md)
- A client shows the wrong error: [failure-and-loss.md](failure-and-loss.md)
- A cached page shows outdated data, or a page is not cached: [caching.md](caching.md)
- A listener changed the tree: [rendering.md](rendering.md), [extension-surface.md](extension-surface.md)
- A preview differs from the storefront or rejects a draft: [preview.md](preview.md)

### By area

- [failure-and-loss.md](failure-and-loss.md): "fail fast" and report every loss
- [values.md](values.md): the server owns every value rule
- [stored-model.md](stored-model.md): the stored element and its one conversion
- [type-declarations.md](type-declarations.md): what a type declaration may state
- [write-admission.md](write-admission.md): the write boundary and the order of its passes
- [drafts-and-gates.md](drafts-and-gates.md): well-formedness for a draft and resolvability for a write
- [revision-graph.md](revision-graph.md): the revision graph, the live pointer, the row lock, publishing and compaction
- [data-mapping.md](data-mapping.md): curated sources, authored choices, admission, runtime outcomes, and guarded overrides
- [mutation.md](mutation.md): a mutation operation as a pure tree transform
- [data-loading.md](data-loading.md): loaders as consumers of typed inputs
- [caching.md](caching.md): a covering tag for every value, or no cached render
- [context-wiring.md](context-wiring.md): context between adjacent elements
- [rendering.md](rendering.md): the render checks and the two tree-replacement events
- [preview.md](preview.md): preview as a second entry into the render path
- [wire-contract.md](wire-contract.md): one paired codec and one rendered forest per format
- [extension-surface.md](extension-surface.md): the bounded extension surface
- [clients.md](clients.md): the administration type, translatable settings fields, and the storefront's shared partial
- [translation.md](translation.md): language maps and their reduction on the server
