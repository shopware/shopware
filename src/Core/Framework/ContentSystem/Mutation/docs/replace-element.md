# ReplaceElement

The one operation that changes an element's type in place, and the only one whose contract is a set of carry-over
rules rather than a placement. The other operations are in [operations.md](operations.md).

## What it carries over

Swaps an element's component to `$newType`, keeping the same id. `requireRegistered($newType)` must pass; the element must
exist (`mutationTargetNotFound`). The swap carries over a property whose key the new type declares with an
enforceable type and whose value that type admits (`PropertyType::enforceableTypes()` / `admits()`, the rule the
write gate and the diagnostics apply). It also carries wiring (data requirements, providers, consumers) keyed to a
new-type property with no enforceable type (`object`, an FQCN, or a union carrying either), and children of slots
present in the new type. It seeds the new type's stored defaults for uncarried keys (a carried or authored value
wins). Ordinary wiring keyed to a lone primitive or an all-primitive union is dropped and reported in
`droppedWiring()`. Typed mapping consumers are handled separately through source-aware admission, as described below.
A key the new type declares with no enforceable type gives nothing that can vouch for the value's shape, so the value
is dropped rather than carried across unexamined.

These follow from `admits()`, not from a rule of this operation. A translatable property carries its whole
[language map](../../docs/principles/README.md#glossary) when the new type declares that key translatable and its
declared primitive admits every entry. A bare value under a translatable key, null included, is dropped. An authored
`null` carries under a non-translatable declaration with an enforceable type, and the default overlay leaves it in
place, because `+` fills only an absent key.

The element's `style` carries over unconditionally, being universal and type-independent. `attributedSpecifications`
survives only for keys whose carried data requirement survives.

A stored property under one of the new type's `resolvedBy` storage keys is likewise carryable. `carryProperties()`
maps the new type's default specification's `resolves` entries whose loader is one of the two built-in resolvedBy
loaders (`Binding/ResolvedByLoaderBranch`) to their storage keys. It carries a value forward
only when its shape strictly matches that branch (a string for `entity`, a list of strings for `entity_collection`). A shape mismatch is dropped and reported like any other uncarryable value.

With a bound source, whole-field mapping consumers survive only when they remain valid for the new type; invalid mappings are removed and reported as dropped wiring. An intentionally unbound tree drops root-scoped mapping consumers without source-specific inspection, while compatible authored properties remain. An item-scoped mapping does not depend on the root source: it survives when it remains valid for the new type against the catalogue of the repeated slot enclosing the replaced element, bound tree or not, and is dropped and reported otherwise, also when no repeated slot encloses the element. Inline tokens remain authored property text rather than consumer wiring.

Carried descendants keep their root-scoped mapping consumers, and their problems are reported against those descendants by normal diagnostics.
A carried descendant loses an item-scoped mapping that is no longer valid, because the new type may repeat other slots than the old one, so the item source above the descendant can change or vanish; each such key is reported as dropped wiring like a key of the replacement.
`droppedWiring()` lists keys only, de-duplicated across elements, so such a key names no element: it may belong to the replacement or to any kept descendant, and a caller re-wiring it has to find the element by its mappings.
A finding is removed only from the element it names, so a descendant's finding never removes a same-named consumer from the replacement.
An item token in a carried descendant stays authored text, and the pipeline rejects a replace that would take it out of its item source ([item bindings](runners.md#item-bindings)).

## The default overlay

After the rebuild, the new type's default binding specification is fill-applied after the wiring carry-over when it has exactly one.
Zero is a no-op.
More than one throws `bindingSpecificationDefaultAmbiguous` `409`.
A `!scoped` config value of a default key the replacement does not wire yet, with no entry for the tree's root source or with no root source, throws `bindingRootSourceNotScoped` `400` naming the replaced element's id, which the replacement keeps.
Carried wiring is therefore never overwritten by the default even when the default would correct a renamed storage key.

## Result channels

[`orphaned`](../README.md#result-channels) = children of slots absent from the new type. `droppedWiring` = old wiring keys not carried.
`droppedProperties` = static property values whose key is absent from the new type (and not a carryable `resolvedBy`
storage key) or whose value its property type rejects. A value rejected for a key the new type declares with a
stored default is reported as dropped even though that default then re-fills the key. A key absent from the new type
is reported and never re-filled, because the default overlay is keyed by the new type's stored-default keys.
`affected = subtreeIds($replacement)`; `created = [$elementId]` only, because the carried-over children keep their own
nodes while the replaced node is re-scaffolded under the same id.

`freshlyScaffolded = [$elementId]` makes only the replacement eligible for [default slot content](runners.md#default-slot-content), default mappings and consumer mirroring; retained descendants keep their authored state.
A slot of the new type that holds no carried-over child receives its declared default content.
Mapping admission reads `StoredTree::$rootSource`, and the item source of the enclosing repeated slot for item-scoped mappings.
