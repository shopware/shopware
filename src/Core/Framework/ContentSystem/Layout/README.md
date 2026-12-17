# Layout

Content layout tree structure and processing. Layouts are reusable templates containing nested content elements with slots.

`StoredTree::$rootSource` keeps source-specific mutation decisions tied to the tree; null represents an unbound draft.
`StoredTree::$rootAssociations` sits beside the root source: the association paths, relative to the root entity, that a render loads the page entity with.
`withRoots()` keeps both, and `withRootAssociations()` replaces the list alone.
Codecs serialize the forest and the root associations separately, and the mutation boundary supplies the source separately.
Preservation rules are in [AGENTS.md](AGENTS.md#constraints).

## Architecture

1. **Element Structure** (Element/) — the stored element model (`StoredElement`, `StoredValue`) plus `RenderedTreeEditor`, the whole-tree edit idiom for a rendered forest
2. **DAL Definitions** (Entity/, Field/) — Database schema and custom field serializers
3. **Scaffolding** (Scaffolding/): The stored-tree preparer, the virtual-root wrapper it drives and the records the preparer hands back, detailed under Subdirectories. Neither rendering mode puts a [language map](../docs/principles/translation.md#language-reduction-happens-on-the-server-and-nothing-downstream-receives-a-language-map) on the wire. The preparer's pass order is owned by [../docs/pipeline-steps.md](../docs/pipeline-steps.md)
4. **Default Seeding** (`LayoutDefaultSeeder`) seeds element-type stored defaults into the stored tree at the DAL write boundary, invoked from the `Field/` layout serializer's `normalize` hook

## Default Seeding

`LayoutDefaultSeeder` walks an element [forest](../docs/principles/README.md#glossary). Per node, it fills each property of the node's `component` type whose primitive default is non-null, or whose nested members have defaults, and whose key is absent, recursing into every slot's children. It no-ops on an unregistered `component`. It seeds a translatable property's default as a [language map under the system language](../docs/principles/translation.md#a-value-the-module-produces-is-declared-bare-and-wrapped-by-one-owner). It takes a `StoredElement` forest only (the field serializer's `normalize` decodes either payload shape into a `StoredTree` before the [write boundary](../docs/principles/README.md#terms-that-are-easy-to-confuse) runs) and shares `Type/StoredDefaultProvider` with the layout mutations. A stored element is immutable, so seeding one rebuilds its subtree and returns a new forest. It runs in the `StoredElementListFieldSerializer::normalize` write step. See [Every layout write passes through the write boundary, a single choke point](../docs/principles/write-admission.md#every-layout-write-passes-through-the-write-boundary-a-single-choke-point).

`defaultMapping` is not a stored value default; see [data mapping](../Mapping/README.md#stored-mappings-and-rendering).

## Multi-Root Layouts

ContentLayoutEntity can contain multiple root elements. Each root is an independent tree for element-provided context: providers in one root CANNOT provide to elements in another root. The [root context](../docs/principles/README.md#glossary) is the exception: the same values are an input to the render of every root, so a `scope: "root"` consumer in any root receives it. Element ids are unique across all roots so partial rendering can address one ([stored-model.md](../docs/principles/stored-model.md#an-element-id-is-an-opaque-string-unique-across-all-roots-of-a-layout)).

## Subdirectories

- **[Element/](Element/README.md)** - Stored element model, the rendered-forest edit idiom, context and data requirement definitions
- **Entity/** - DAL definitions (`ContentLayoutDefinition`); repository `content_layout.repository`; ids generated with `Uuid::randomHex()`; the layout column serializes through the `Field/` serializers, the required `root_associations` column through `RootAssociationListField`, writable only in the revision write scope and the system scope
- **[Field/](Field/README.md)** - Custom DAL field types and serializers (infrastructure)
- **Revision/** - Layout drafts and the revision graph behind them: `LayoutRevisionService` creates, edits, publishes and discards drafts and adopts column writes made outside publishing; `LayoutRevisionStore` owns the SQL.
  A `content_layout_revision` row holds `content_layout_id`, the tree and its `root_associations`, `parent_id`, `created_by_id` and `created_at`, the first draft publication in `published_at` and `published_by_id`, the latest time it went live in `last_live_at` and `live_sequence`, the [live epoch](../docs/principles/revision-graph.md#publishing-never-replaces-a-live-state-the-draft-has-not-seen) at that time in `live_epoch`, and the live pointer `live_content_layout_id`, set on at most one revision per layout.
  A `content_layout_draft` row holds `content_layout_id`, `name`, `created_by_id`, the pointers `base_revision_id`, `head_revision_id` and `live_at_open_revision_id`, `live_epoch_at_open`, `created_at` and `updated_at`.
  `LayoutRevisionService` takes `LayoutRowLock` for every write of an existing layout's `layout` column, by a persisted mutation, a publish or the layout write route.
  A system-scope DAL write and raw SQL take no row lock, and the next write through `LayoutRevisionService` adopts their state.
  Draft writes dispatch no entity event; extensions observe a publish through `content_layout.written`.
  Rules: [revision-graph.md](../docs/principles/revision-graph.md)
- **RootAssociation/** - `RootAssociationPathRule` states the shape of a root association path (one or more non-empty segments joined by `.`) for every surface that accepts one; `RootAssociationList` and its validator apply it as a constraint; `RootAssociationResolver` reports the paths that do not walk to an association from the root source's entity definition
- **Scaffolding/** - `StoredTreePreparer` (the one component that brings a stored forest into renderable shape, in the pass order [../docs/pipeline-steps.md](../docs/pipeline-steps.md) owns), `VirtualRootWrapper`, and the two records the preparer returns. `VirtualRootWrapper` wraps the stored roots to carry the page-level placeholder values and recognises its own wrapper on the stored post-prune forest. It unwraps it again after the render step, as a finishing step on the rendered forest. `TreePreparationResult` carries the pruned tree, the pre-prune forest (which the pipeline's wiring validation judges) and the `RenderScaffolding`; `RenderScaffolding` is the immutable record the finishing steps read instead of re-deriving. Only `virtualRootSurvivedPrune` is read off the post-prune tree; `extractTargetId` is normalised from the `RenderingSpecification` before the prune, and the prune itself consumes it
- **[Type/](Type/README.md)** - Element type system: declarative type definitions, YAML loading, registry, app integration
