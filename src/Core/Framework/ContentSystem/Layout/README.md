# Layout

Content layout tree structure and processing. Layouts are reusable templates containing nested content elements with slots.

`StoredTree::$rootSource` keeps source-specific mutation decisions tied to the tree; null represents an unbound draft. Codecs serialize the forest, and the mutation boundary supplies its source separately. Preservation rules are in [AGENTS.md](AGENTS.md#constraints).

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
- **Entity/** - DAL definitions (`ContentLayoutDefinition`); repository `content_layout.repository`; ids generated with `Uuid::randomHex()`; the layout column serializes through the `Field/` serializers
- **[Field/](Field/README.md)** - Custom DAL field types and serializers (infrastructure)
- **Label/** - The labels of the Layout overview of the Experience Studio: `LayoutLabelManager` lists, creates, changes and deletes a label, and adds it to layouts or removes it from them.
  The labels live in `content_layout_label` and `content_layout_label_mapping` without an entity definition, and they are not the `tag` entity of products, customers and orders.
  Routes and fields: [Api/docs/layout-labels.md](../Api/docs/layout-labels.md).
- **Overview/** - The read behind the Layout overview of the Experience Studio: `LayoutOverviewLoader` answers one page of the layouts with their status, last edit, usage and defaults, and `LayoutOverviewStatement` searches, filters, sorts and pages them in SQL.
  `LayoutOverviewWorkspaceLoader` reads every workspace with the layouts that the frames of its canvas name.
  `LayoutOverviewKind` names the kinds of the Overview, a closed set that the core decides; their tables and default config keys come from `Adapter/Entity/ContentLayoutAssignableIndex`.
  The loader and `LayoutDefaultChanger` read the stored defaults through `Adapter/Entity/ContentLayoutDefaultReader`.
  Route and fields: [Api/docs/layout-overview.md](../Api/docs/layout-overview.md).
  `LayoutCreator` creates a template, or a page with its inactive landing page and the assignment between them in one transaction.
  Route and fields: [Api/docs/layout-create.md](../Api/docs/layout-create.md).
  `LayoutCopier` copies a layout with its live tree and nothing that uses it, and `LayoutDeleter` deletes a layout with its assignments, the landing pages that have nothing else to show and its workspace frames in one transaction, and keeps a default template.
  `LayoutAssigner` assigns products or categories to a template for all sales channels, and moves them from a different template, in one transaction.
  `LayoutDefaultChanger` makes a template the default of its kind for all sales channels, and names the sales channels that keep their own default.
  Routes and rules: [Api/docs/layout-management.md](../Api/docs/layout-management.md).
  `LayoutOverviewViewStore` stores the saved views of the Overview, personal or shared, and lets only the user who created a view change or delete it; its rejections are factories of `ContentSystemException`.
  Routes and fields: [Api/docs/layout-overview-views.md](../Api/docs/layout-overview-views.md).
- **Revision/** - Layout drafts and the revision graph behind them: `LayoutRevisionService` creates, edits, publishes and discards drafts and adopts column writes made outside publishing; `LayoutRevisionStore` owns the SQL.
  A `content_layout_revision` row holds `content_layout_id`, the tree, `parent_id`, `created_by_id` and `created_at`, the first draft publication in `published_at` and `published_by_id`, the latest time it went live in `last_live_at` and `live_sequence`, the [live epoch](../docs/principles/revision-graph.md#publishing-never-replaces-a-live-state-the-draft-has-not-seen) at that time in `live_epoch`, and the live pointer `live_content_layout_id`, set on at most one revision per layout.
  A `content_layout_draft` row holds `content_layout_id`, `name`, `created_by_id`, the pointers `base_revision_id`, `head_revision_id` and `live_at_open_revision_id`, `live_epoch_at_open`, `created_at` and `updated_at`.
  `LayoutRevisionService` takes `LayoutRowLock` for every write of an existing layout's `layout` column, by a persisted mutation, a publish or the layout write route.
  A system-scope DAL write and raw SQL take no row lock, and the next write through `LayoutRevisionService` adopts their state.
  Draft writes dispatch no entity event; extensions observe a publish through `content_layout.written`.
  Rules: [revision-graph.md](../docs/principles/revision-graph.md)
- **Scaffolding/** - `StoredTreePreparer` (the one component that brings a stored forest into renderable shape, in the pass order [../docs/pipeline-steps.md](../docs/pipeline-steps.md) owns), `VirtualRootWrapper`, and the two records the preparer returns. `VirtualRootWrapper` wraps the stored roots to carry the page-level placeholder values and recognises its own wrapper on the stored post-prune forest. It unwraps it again after the render step, as a finishing step on the rendered forest. `TreePreparationResult` carries the pruned tree, the pre-prune forest (which the pipeline's wiring validation judges) and the `RenderScaffolding`; `RenderScaffolding` is the immutable record the finishing steps read instead of re-deriving. Only `virtualRootSurvivedPrune` is read off the post-prune tree; `extractTargetId` is normalised from the `RenderingSpecification` before the prune, and the prune itself consumes it
- **[Type/](Type/README.md)** - Element type system: declarative type definitions, YAML loading, registry, app integration
