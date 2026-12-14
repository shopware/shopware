# Mutation

The rules in this area govern a mutation, one server-side edit of a stored layout tree, and the context wiring that a mutation derives.

## The draft pipeline writes derived wiring only where proved

The draft pipeline writes derived wiring only onto freshly scaffolded elements. Only the draft pipeline turns a resolution into wiring. The draft pipeline writes a [consumer](README.md#glossary) only onto an element the operation reports in `freshlyScaffolded()`, and only for a reference that the resolution proved unambiguously. It aliases the written consumer to the property that proved the reference. Where decode would reject the wiring or the element itself provides the key, it writes no consumer and never throws. Unproved wiring stays dropped and returns to the client. An unwired consumer stays unwired. Resolution output never enters storage.

Why: A guessed consumer is wiring that nobody chose. A consumer written onto a moved element re-adds a consumer that the author removed. An unaliased consumer fills a foreign key while the declared property stays empty.

Decided against: Testing the resolved `contextKey` instead of the written property key against a data requirement or a [provider](README.md#glossary).

Exceptions: `ReplaceElement` rebuilds its target under the same ID and reports it as freshly scaffolded. That new node may regain a consumer removed from the old node. Copies and ordinary reattachments report created IDs without fresh scaffolds and preserve authored choices. Preset insertion explicitly reports fresh scaffolds.
Elements that a slot's declared default content brings into a fresh scaffold are fresh scaffolds too.
Default mapping initialization uses the same set, see [data mapping](data-mapping.md#initialization-preserves-authored-choices).

In code:

- `ContextConsumerMirror::apply()` wires only the elements in `freshlyScaffolded()`.
- `PersistedLayoutMutator::mutate()` and `mutateDraft()` run the draft pipeline, so the live layout and a layout draft get the same wiring as an unsaved draft with the same root context. The stateless route takes that root context from the request `rootSource`, and the persisted route takes it from the stored layout. Every runner seeds compatible default mappings only onto explicit fresh scaffolds.
- `PersistedLayoutMutatorTest::testRunsThePipelineOnTheTargetTree` pins that a live and a draft mutation run the pipeline once on the target tree with the layout's root source and root context.
- `MutationPipelineTest` pins scaffold-only wiring, including preserved authored copies.
- `SlotDefaultContentSeederTest` pins that only fresh scaffolds receive default slot content and that the seeded elements join them; `SlotDefaultContentValidatorTest`, `SlotDefaultContentReferenceValidatorTest` and `ContentSystemElementTypeRegistryTest` pin what a declaration may bring.
- See [consumer-mirroring.md](../../Mutation/docs/consumer-mirroring.md).

## A mutation operation is a pure tree transform that makes a layout change and nothing else

An edit that the operation rejects changes nothing. An operation is opaque to each element and each key that it does not name. It has no normalization, default or value rule of its own.

Why: One normalizing operation invites another for each value shape. A client cannot predict a result that changes keys its request did not name.

Exceptions: `ReplaceElement` drops a carried value that its new type cannot hold. `UnwrapElement` drops the container's own values when the operation removes the container. Both operations report each dropped value in `droppedProperties()`.

In code:

- See [operations.md](../../Mutation/docs/operations.md).

## A mutation never takes an item binding out of its item source

A mutation that takes an element reading the current item out of its item source, out of every repeated slot or into one that repeats other items, is rejected with `CONTENT_SYSTEM__MUTATION_ITEM_BINDING_DETACHED`, and nothing is rewired.
A move into another repeated slot with the same item source is admitted.
An element reads the current item through an item-scoped mapping or an item token, a malformed token included.
The rule holds for every operation and on every runner, an unsaved draft and a layout draft included.

Why: Outside every repeated slot an item mapping has no item to resolve against, and in a slot that repeats other items it reads values the author never chose.
No rewiring knows which value the author meant.
Admitting the edit would break more than it fixes.
A malformed item token still states that the element reads the item, so the author fixes the token before moving the element.

Decided against: Admitting the edit and leaving the detached binding to diagnostics, as an ordinary binding finding on a draft.

Exceptions: An element new to the tree, such as attached, pasted or duplicated content, has no earlier item source and is rejected only when it lands outside every repeated slot.
Whether the item catalogue of its target offers its bindings is left to diagnostics and the write gate.
An element that already sat outside every repeated slot is exempt, so an edit can bring it back.

In code:

- `MutationPipeline` rejects the edit after the operation and before any seeding.
- `MutationPipelineTest` pins the rejected and the admitted edits.
- See [item bindings](../../Mutation/docs/runners.md#item-bindings).

## The affected set is a highlight hint derived from how context flows

An operation derives `affected()` from how context can flow, not from what structurally moved. `affected()` is a conservative highlight hint and never a correctness claim. The `LayoutDiagnostics` pass over the whole new tree is the authority. `affected()` only narrows the resolutions that the result carries.

Why: Context flows strictly down, so a provider inside a removed subtree feeds only elements inside it. Resolution selects candidates by type and key, never by sibling index. A same-parent move, whether a reorder or a slot change, changes no available provider. A replaced element may lose providers that its kept descendants consumed. A hoisted subtree loses the context of its former container.

In code:

- `MutationPipeline` diagnoses the whole new tree.
- `MutationResult::fromAnalyzedMutation()` restricts the carried resolutions to the affected set.
- `MoveElementTest`, `ReplaceElementTest` and `UnwrapElementTest` pin the sets of those three operations.
- See [operations.md](../../Mutation/docs/operations.md).
