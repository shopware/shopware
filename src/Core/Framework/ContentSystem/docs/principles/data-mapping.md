# Data mapping

Mapping lets an author use approved live values while retaining the layout's authored text and manual selections.
The runtime, API, and provider contracts are in [Mapping/README.md](../../Mapping/README.md).

## The catalogue is an explicit exposure contract

Providers curate typed candidates; the module never derives exposed paths by reflecting over entities, loader
results, requests, or contexts. A source is admitted only when its complete typed identity and configuration
match a candidate offered for the layout's root source, or, for an item-scoped mapping, for the item source of the
enclosing repeated slot. Effective value type and cardinality must fit the
destination. Provider output is checked against its advertised type at render time too.

Why: Scalar values extracted from entities cannot rely on the entity encoder's field protection. A candidate
therefore vouches for a value that is safe to expose. A source withdrawn after a layout was saved must not remain
readable through that layout.

Decided against: Arbitrary path traversal, automatically exposing entity fields, and built-in Storefront-context
sources. Context-dependent values use loaders. Plugin providers use explicit bundle-owned source types and local
IDs; names are not automatically rewritten.

In code:

- `StoredMappingInspector` owns admission for mutations, defaults, diagnostics, and persisted writes.
- `MappingTypeCompatibility` and `MappingRuntimeResolver` apply type admission and runtime checks.
- `ContentSystemMappingCandidateRegistryTest` pins exact identity, configuration equality, and owning-provider dispatch.
- See [source providers](../../Mapping/docs/source-providers.md).

## A mapping is identified by its typed source, not by a dotted key

A whole-field mapping is an optional, unaliased, non-redistributing consumer carrying a typed `source`.
It is root-scoped, or item-scoped when it resolves against the current item of a [repeated slot](../../Layout/Type/docs/custom-types.md#repeated-slots).
An item-scoped mapping stores the same `source` a root-scoped mapping stores for the item source's catalogue, sits inside the content of a repeated slot, and is judged against the catalogue of the closest enclosing slot's item source.
A request that creates a mapping names its scope; the server never infers the scope from the source.
An inline token names its scope in its own syntax: `{{map:path}}` resolves against the layout's root entity, `{{map:item@path}}` against the current item of the closest enclosing repeated slot, whose item source's catalogue judges it.
Its consumer-map key names the destination property. Ordinary wiring has no source. Inline mappings are authored
tokens in opted-in top-level string properties or in the entries of a translatable string property's
[language map](README.md#glossary), not stored consumers. `mappable` and `inlineMappable` are mutually exclusive.
`defaultMapping` declares initial source wiring, not a second property type or a mandatory consumer.

Why: Ordinary root wiring and whole-field mappings share a container but have different admission and missing-value
rules. Using path punctuation to distinguish them would misclassify whole-source and plugin references.
The root and the item catalogue can offer the same source, such as `product.name` for a product listing on a product page, so the source cannot tell which entity the author meant.

In code:

- `MappingConsumers` is the shared discriminator, and `isItemMapping()` tells the item scope apart.
- `StoredElementWiringDecoder` and `StoredTreeWiringConstraints` enforce the source-bearing shape and reject an item-scoped consumer without `source`.
- `StoredMappingInspector` reports an item-scoped mapping outside a repeated slot as `ITEM_MAPPING_OUTSIDE_REPEATED_SLOT`, and `RepeatedSlotResolver` names the item source of each element.
- `MapProperty` takes the scope from the `map-property` request, and `MapPropertyTest` pins that an item-scoped request is judged only against the item catalogue.
- `InlineMappingTokenParser` reads the scope from the `item@` marker, and `InlineMappingTokenParserTest` pins that the marker changes the meaning of no token that was valid without it.
- `StoredMappingInspectorTest` pins that an item token is judged against the item source, with or without a root source, and reported outside every repeated slot.
- `MutationPipeline` rejects an edit that takes an element reading the current item, as `StoredMappingInspector::readsCurrentItem()` tells, out of its item source, and `MutationPipelineTest` pins which edits it rejects and admits ([item bindings](../../Mutation/docs/runners.md#item-bindings)).
- `InlineMappableTypeValidatorTest` and `MappingConsumersTest` pin declaration exclusivity and classification.
- See [type declarations](../../Layout/Type/docs/custom-types.md#mappable).

## Initialization preserves authored choices

Default mappings and consumer mirroring initialize only explicit `freshlyScaffolded()` IDs: new elements, presets,
replacement nodes, and wrapping containers.
Elements that a slot's declared default content brings into such an element count as fresh scaffolds too, so a brought product card receives its item-scoped `product` mapping.
Inside a repeated slot a default mapping is seeded item-scoped when the
slot's item source offers a compatible candidate, and that item source wins over the layout's root source there. Copies and ordinary reattachments preserve selected entities, existing
mappings, and deliberate unmapping. Saving through DAL, Admin CRUD, or Sync does not invent mapping consumers.

Why: A new ID does not mean new authored content. Reinitializing a copied element would silently override the author's
manual selection. Mapping defaults therefore differ from stored property defaults seeded at the DAL write boundary.

In code:

- `DefaultMappingSeeder`, `MutationPipeline`, and `PersistedLayoutMutator` use the explicit scaffold report, extended by the ids `SlotDefaultContentSeeder` seeded.
- `AttachElement` and `AttachElements` distinguish preset insertion from authored attachment.
- `DefaultMappingCreationTest` and `MutationPipelineTest` cover initialization and preservation, and `DefaultMappingSeederTest` the item-scoped seeding.
- `SlotDefaultContentSeederTest` pins that the elements default slot content brings are reported as fresh scaffolds, `SlotDefaultContentValidatorTest`, `SlotDefaultContentReferenceValidatorTest` and `ContentSystemElementTypeRegistryTest` that a declaration brings only registered content.
- See [mutation operations](../../Mutation/docs/operations.md).

## Admission and missing data are separate outcomes

Whole-field missing or empty source values permit authored/loader fallback. A resolved null is delivered and
overrides those values. An item-scoped mapping takes these outcomes per item, in that item's overlay. A rejected or incompatible mapping stays omitted, including from child providers and keyed
distribution. Inline missing or non-text values remove only the token; an empty string substitutes empty text and
surrounding prose remains. Provider failures propagate rather than becoming missing data.
An item token takes the inline outcomes per item.
An item token outside every repeated slot, or one its item catalogue does not offer, is removed like an unavailable root token.

Why: Ordinary missing data should not crash a page, while exposing a withdrawn source or hiding a provider fault
would violate the source contract. Static diagnostics checks capability, not a particular preview entity's value.
Mapped references select a root-scoped source; required primitive validation still needs authored values.

In code:

- `MappingRuntimeResolver` separates rejection, `noValue()`, and resolved values.
- `ContextDeliveryResolver`, `RenderedElementFactory`, and `InlineMappingInterpolator` own their output rules.
- `MappingProviderExtensionTest` and `MappingRuntimeResolverTest` pin rejection, fallback, null, and error behavior.
- See [runtime outcomes](../../Mapping/README.md#stored-mappings-and-rendering), [diagnostics](../../Diagnostics/README.md#mapping-checks), and [request error boundaries](../../Mapping/README.md#runtime-error-handling).

## Only authored token spans are expanded

The server parser captures token spans after preparation listeners and before placeholder substitution. It carries
those spans through loading; syntax inserted by placeholder or provider values never becomes new mapping intent.
After forest/page loading, inline expansion runs before context delivery and keyed selection. Original stored text
remains editable.
A text holding an item token admitted against its item source differs per item.
Context delivery expands it once per item, its root tokens included, and the text reaches the item overlays only, never the shared property map, a provider or keyed selection.
A text without such a token is expanded once.
Valid tokens in HTML markup stay literal, including attributes and the content of `script`, `style`, `textarea` and `title`.
Interpolation inserts a mapped value as HTML sanitized by the configured sanitizer, so its allowed formatting renders.
With the sanitizer disabled, interpolation escapes it.

Exception: the Administration structure tree names inline mapping tokens in element labels.
It finds them with a display-only copy of the token pattern in `content-element-label.util.ts`.
That copy expands nothing and decides no mapping; it can read a token differently from the server and from the inline text field.
A second copy, `INLINE_ITEM_TOKEN_PATTERN` in `element-mapping.util.ts`, finds item tokens so the sidebar tree refuses a drop that would take them out of their item source.
It mirrors the item marker of the server pattern and counts malformed tokens and tokens in markup like `StoredMappingInspector::readsCurrentItem()`; if the two drift, the mutation pipeline stays authoritative.

Why: Reparsing substituted values would let external data introduce mappings. Expanding after distribution would
give parents and children different values. The editor consumes server spans instead of implementing another grammar.
The items are known only once the slot owner's collection has loaded, and a text that differs per item has no single value a provider could hand on.

In code:

- `InlineMappingTokenParser` owns token syntax; `InlineMappingMetadata` carries authored spans.
- `StoredTreePreparerTest`, `InlineMappingTokenParserTest`, and `ElementLoweringTest` pin capture and stage order.
- `ContextDeliveryResolverTest` and `RenderedElementFactoryTest` pin that a text with an item token is expanded per item and stays out of the working map and the shared properties.
- `InlineMappingInterpolatorTest::testSanitizesTheResolvedValue` pins the sanitized output.
- See [pipeline steps](../pipeline-steps.md) and [rich-text rendering](../../Mapping/README.md#rich-text-rendering).

## Resource limits and cache dependencies apply throughout mapping

The 256 KiB authored-input cap, 1 MiB expanded-property limit, and 4 MiB render-output limit bound different work.
One expansion budget includes literal text and sanitized or escaped replacements across the entire forest, every
per-item expansion of a text included. A replacement counts at least the size of its source, so the budget also bounds
sanitizer work. Output exhaustion aborts rendering; it is not a successful partial result or an `invalid_mapping`
finding. Parser-engine faults also
propagate. All mappings use the caller's cache context, including uncached renders and rejected attempts.

Why: Output limits do not bound parsing, and a fallback cache context would lose dependencies. Metadata changes must
invalidate pages using the affected mapping feature without invalidating unrelated layouts. Custom-field metadata
therefore uses a shared dependency only for renders attempting custom-field mappings; ordinary core mappings do not.

In code:

- `InlineMappingExpansionBudgetTest` and `ContentPipelineTest` pin the shared limits and failure behavior.
- `ElementLowering` creates the one budget of a render and hands it to the forest expansion and to `ContextDeliveryResolver`; `ContextDeliveryResolverTest` pins that per-item expansions consume it.
- `InlineMappingInterpolatorTest::testChargesTheSourceSizeOfAValueThatSanitizingShrinks` pins the source charge.
- `ElementLoweringTest` pins the caller-owned context; custom-field cache integration tests pin invalidation scope.
- See [mapping limits](../../Mapping/README.md#stored-mappings-and-rendering) and [cache invalidation](../../Cache/README.md#invalidation).

## The parse endpoint takes one text per request

`POST /api/_action/content-system/inline-mapping/parse` accepts exactly one `text` and one `revision` and rejects unknown attributes.
The 256 KiB authored-input cap applies to that text when it contains mapping syntax.
Text without mapping syntax returns no tokens before the cap is checked.

Why: The cap bounds the tokens and the response of one request only because a request holds one text.
The Administration sends one request per field and limits how many run at once.

Decided against: Batch parsing of several texts in one request.
A batch would need its own cap on the aggregate tokens and the response size, which the per-text cap does not provide.

In code:

- `ContentInlineMappingParseRequest` declares the single `text` and `revision`.
- The `unknown attributes are rejected` case of the integration `ContentInlineMappingParseControllerTest` pins the rejection of additional attributes.
- `testRejectsOversizedTokenText()` and `testAcceptsLongPlainTextWithoutMappingSyntax()` pin that the cap applies only to text with mapping syntax.
- See [inline mapping parser](../../Api/docs/inline-mapping-parse.md).

## Intentional overrides cannot skip source admission

The public `AbstractContentSystemMappingCandidateRegistry` is the supported decoration target. Its final
`resolveSource()` validates exact catalogue identity/configuration and collects metadata dependencies before the
protected `resolveAdmittedSource()` hook. A catalogue-only decorator inherits forwarding. Providers and decorators
remain responsible for the safety of the values they return; admission cannot prove a returned value's provenance.

Why: Overrides are an intentional extension requirement. Direct callers and decorators must receive the same
admission guarantees, including when an override returns without delegating to the core registry.

Decided against: Provider-order overrides, silent first-wins collisions, and withdrawing the supported registry
extension point. Stable duplicate declarations fail compilation; runtime collisions exclude every owner of that
name and log a warning while keeping unrelated candidates available. Other provider faults still propagate.

In code:

- `AbstractContentSystemMappingCandidateRegistryTest` pins the final guard and automatic metadata dependencies.
- `MappingProviderExtensionTest` verifies production decoration and whole-field/inline overrides.
- See [plugin sources and overrides](../../Mapping/docs/plugin-sources.md).
