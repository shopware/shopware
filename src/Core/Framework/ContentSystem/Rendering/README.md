# Rendering

Turns one stored element forest into the rendered forest it serves as: resolves each element's data, expands authored inline mappings, resolves what context every element received, and creates the rendered tree. The wiring step that precedes it (context-wiring validation and the derivation in `WiringPlanner::plan()`, both still on stored elements) lives here too.

## Render Layers

Before the stored forest reaches these stages, `NestedRepeatedSlotEmptier` empties every filled [repeated slot](../Layout/Type/docs/custom-types.md#repeated-slots) inside another one, because `RenderedElement::forItem()` hands the outer item index to the whole subtree.
`ContentPipeline` runs it after the preparation event, so a forest a listener put back is emptied too.

`ElementLowering::lower()` drives these stages:

1. **Data resolution**: `ElementDataResolver` runs ONE element's `DataRequirement`s and returns one `ResolvedLoaderValue` per requirement key: the loader's value and the `Output/Index/LoaderValueIdentity` it dedups by. `LoaderInputResolver` builds the requirement's `LoaderInputs` from its input source element before `load()`: the element itself, or for page-level requirements the [virtual root](../docs/principles/README.md#glossary), whose stored properties are the specification's placeholder values. Each loader returns `ContentDataLoaderResult` with cache info. The walk over the whole forest lives in `ElementLowering`, each element before the elements under it, slot by slot. See [Hydration/DataLoader/AGENTS.md](../Hydration/DataLoader/AGENTS.md).
2. **Inline expansion**: after forest and consumed page loading, expand the authored spans captured during preparation. Context providers and keyed selection read the expanded forest. A text holding an item token its item source admits is left to the next stage. `ElementLowering` creates the one expansion budget both stages consume. The original stored text stays intact; placeholder-inserted mapping syntax is never reparsed.
3. **Context delivery resolution**: `ContextDeliveryResolver` walks the whole forest top-down and returns a `ContextDeliveryIndex` recording what every element received. It takes the loader values without their identities as an argument rather than resolving them itself. Inside a [repeated slot](../Layout/Type/docs/custom-types.md#repeated-slots) it resolves each item-scoped mapping once per item, the entries of the slot owner's working value under `over`, into one `ItemDelivery` per item.
It expands a text holding an item token once per item into the same `ItemDelivery`, and names that property in `ContextDelivery::$itemExpandedKeys`, so it stays out of the working map and the shared property map.
It admits that text's item tokens before its parent distributes, once in this stage and never per item, so `ContextDistributor` leaves the property out of keyed selection too.
4. **Tree creation**: `RenderedTreeFactory` folds `RenderedElementFactory` over the stored forest bottom-up, from the resolved loader values and the `ContextDeliveryIndex`. It returns a `LoweringResult`: the rendered forest plus each property key's provenance, the member that produced it, for the shared property map and for each item overlay in `RenderedElement::$itemProperties`.

`ElementLowering` owns the mode split. In SKELETON mode no loader runs, inline text is not expanded, and no delivery is computed. The tree factory gets an empty index and an empty loader-value map, so it records structure only and no provenance, in [one code path in both modes](../docs/principles/rendering.md#structure-is-a-function-independent-of-rendering-mode).

## Distribution

`ContextDistributor` is the rule for one parent and its direct children. [Root context](../docs/principles/README.md#glossary) is an argument to `ContextDeliveryResolver::resolve()` and fills each element's `ConsumerScope::Root` consumers directly. `ConsumerScope::Item` mappings resolve per item and never enter distribution. The forest walk is separate, belongs to `ContextDeliveryResolver` and runs top-down. See [Context flows only between adjacent elements](../docs/principles/context-wiring.md#context-flows-only-between-adjacent-elements).

The strategies `ContextDistributor` dispatches on are declared in `Layout/Element/Context/Distribution/` and explained in [Layout/Element/Context/docs/distribution-strategies.md](../Layout/Element/Context/docs/distribution-strategies.md).

Whole-field fallback/omission, explicit null, and runtime failures follow [data mapping](../Mapping/README.md#stored-mappings-and-rendering). The finalization event may enrich product variant options for the selected rendered product; see [listener execution order](../Event/Listener/README.md#execution-order).
