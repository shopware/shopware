# Context wiring

Context wiring brings a value to an element from a parent's [provider](README.md#glossary), from the layout's [root context](README.md#glossary) or, for an item-scoped mapping, from the current item of a repeated slot.

## Context flows only between adjacent elements

An element reaches root context directly. A provider serves its direct children only. An ancestor passes a value on only by consuming and redistributing it. Any element reaches root context through its own root-scoped [consumer](README.md#glossary), never hop by hop. A root-scoped consumer therefore may not redistribute. A root candidate outranks a parent candidate for the same key. When the candidates for a key are ambiguous, the module selects none of them.

An item-scoped consumer is a [data mapping](data-mapping.md#a-mapping-is-identified-by-its-typed-source-not-by-a-dotted-key) that resolves against the current item of the closest enclosing [repeated slot](../../Layout/Type/docs/custom-types.md#repeated-slots), at any depth inside it, like a root-scoped one.
Its value is resolved once per item and never enters the working map, so no provider hands it on.
An element deeper in the slot content uses its own item-scoped mapping.

Why: A relay chain makes tree shape decide delivery. An arbitrary pick among ambiguous candidates can deliver a wrong value silently.
A provider serves one value to its children, while an item value differs per item.

Exceptions: An event listener may write a property on any element. The adjacency rule applies to wiring only.

In code:

- `ContextDistributor` serves direct children and skips root- and item-scoped consumers.
- `ContextDeliveryResolver` fills `ConsumerScope::Root` consumers and resolves `ConsumerScope::Item` mappings once per item into `ContextDelivery::$itemDeliveries`.
- `ElementResolver` ranks a root candidate first.
- `ContextDeliveryResolverTest` pins the direct-children and root-consumer behaviors.
- See [consumers.md](../../Layout/Element/Context/docs/consumers.md).

## Preparation and resolution run in one fixed order

In FULL mode, [language reduction](translation.md#language-reduction-happens-on-the-server-and-nothing-downstream-receives-a-language-map) runs first, then `StoredTreePreparer` captures authored mapping-token spans in the reduced strings, then placeholder substitution runs. Wiring validation and redistribution follow. Data resolution over the whole [forest](README.md#glossary) runs next, followed by consumed page-level requirements. Inline expansion then runs before context delivery and keyed selection. Item-scoped mappings resolve during context delivery, after the slot owner's working value is known.
A text holding an item token is expanded there too, once per item, instead of in the inline expansion before delivery.
Page requirements include ordinary root consumers, root-scoped whole-field mapping sources, and recognized root inline-token paths. An item-scoped mapping or item token consumes no page requirement. A loader therefore never receives delivered context or the page entity. The preparation event fires before this order starts, as [rendering.md](rendering.md#the-two-tree-replacement-events-fire-at-fixed-points) states.

Why: A provider may hand a loaded value to a child, so delivery before data resolution would find that value not yet loaded. The token parser and placeholder substitution read strings only, and a translatable value is a [language map](README.md#glossary) until reduction selects its chain entry.

In code:

- `StoredTreePreparer::prepare()` runs reduction, span capture and substitution inside one FULL mode guard.
- `ElementLowering::lower()` completes data loading and inline expansion before delivery and keyed selection.
- `ContextDeliveryResolver` expands a text holding an item token once per item, after the slot owner's working value is known.
- See [pipeline-steps.md](../pipeline-steps.md).

## The write gate computes each delivery rule it checks exactly as serving computes it

The [write gate](README.md#terms-that-are-easy-to-confuse) checks these delivery rules: a provider's child-facing key, consumer key matching and the provider collision rule. For each of these rules, the write gate computes the same result as serving. A divergence between the write gate and serving on one of these rules is a defect to fix, not a note.

Why: A stricter gate rejects servable layouts. A looser gate accepts layouts that fail when served.

Exceptions: The write gate does not guarantee a value for an optional reference or for a reference picked from a loader candidate. Ordinary wiring resolvability inputs may change after the write without another static gate. Mappings separately recheck the live catalogue and runtime type, so a withdrawn or incompatible mapping is omitted. See [data mapping](data-mapping.md#admission-and-missing-data-are-separate-outcomes).

In code:

- `WiringPlanner::plan()` and `AvailableContextResolver` share `ProviderDeliveryKeyResolver`.
- `LayoutDiagnostics` matches consumer keys with `ContextPathResolver::matches()`.
- `AvailableContextResolverTest` pins the shared key resolver.
- See [Validation/README.md](../../Validation/README.md).

## Also true by construction

- Each finished rendered key gets exactly one `ValueOrigin`. A key that a finalization listener added gets `ValueOrigin::Injected` instead of throwing or dropping. Each property-writing loop in `RenderedElementFactory` records the origin of its value. A contested key is therefore recorded for the member that won it. Reordering those loops can recategorise index entries while every value stays correct. The [decomposed and data formats](README.md#glossary) carry every key of the full format: [ValueOrigin.php](../../Output/Index/ValueOrigin.php)

Ordinary root consumers distinguish an absent/null ambient root from a present root with an unresolvable dotted path; optional paths can deliver explicit null and required paths can fail. These rules are separate from mapping fallback. See [ordinary root delivery](../../Layout/Element/Context/docs/consumers.md#ordinary-root-delivery).
