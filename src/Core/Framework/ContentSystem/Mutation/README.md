# Mutation

Server-side layout edits to a layout tree. Each operation takes a whole tree, applies exactly one layout
change, re-resolves the result, and returns the new tree plus a diagnostics report. This is the "assemble" step
performed server-side: the admin editor (or an agentic layout builder) sends the current draft and one edit, and gets
back the edited, freshly diagnosed layout. The operations run statelessly over a request draft
(`MutationPipeline`, no persistence) and against a stored `content_layout` that the edit is committed to
(`PersistedLayoutMutator`).

## Stateless Whole-Tree Model

An operation is a pure transform over the element tree:

1. It receives the entire draft tree (`Layout/StoredTree`).
2. It applies one structural change through that tree's own algebra, returning a new `StoredTree`. Every walked node
   is rebuilt (`withSlots()` never returns `$this`); only a subtree handed in whole is placed by reference.
3. It returns a new tree. `StoredTree` and `StoredElement` are `final readonly`.

Because the operation never mutates shared state, the same draft can be diffed against the result, and the result fed
straight back into the next operation.

## Pipeline

`MutationPipeline` is the shared runner every operation goes through, on an **already-decoded** tree. The admin
routes decode the request draft upstream through the shared `Api/DraftLayoutDecoder`, which rejects a malformed or
config-defective element with a `400`, so callers never see a serializer `500`.
The pipeline itself is agnostic to whether the tree came from a request draft or a loaded `content_layout`:

1. **Apply** the operation to the decoded tree, and reject an edit that takes an element reading the current item out of its repeated slot's item source ([item bindings](docs/runners.md#item-bindings)).
2. **Scaffold** the declared default content into every empty slot of the explicit `freshlyScaffolded()` IDs via `SlotDefaultContentSeeder`, so a freshly inserted product listing brings its product card.
   The seeded elements join the fresh scaffolds and the affected set.
3. **Seed** compatible default mappings onto the fresh scaffolds, item-scoped inside a repeated slot whose item source offers them.
4. **Diagnose** the whole new tree via `Diagnostics/LayoutDiagnostics`. This pass is the authoritative correctness
   output.
5. **Mirror** the proven context consumers onto the fresh scaffolds, including the seeded elements, via `ContextConsumerMirror`.
   A tree that gained a consumer is diagnosed a second time, so the report and the resolutions always describe the
   tree the result carries. A tree that gained none comes back as the same instance and is diagnosed once.
6. **Assemble** a `MutationResult`: the new layout, the resolutions restricted to the affected elements, the
   diagnostics report, the affected element ids, and the orphaned subtrees, dropped wiring, and dropped property
   values the operation reported.

## Result Channels

Every operation reports these things alongside the new tree:

- **affected** (`list<string>`) - element ids whose resolution may have changed. See [The affected set is a highlight hint derived from how context flows](../docs/principles/mutation.md#the-affected-set-is-a-highlight-hint-derived-from-how-context-flows).
- **created** (`list<string>`) - element ids whose node the operation created. See [The draft pipeline writes derived wiring only where proved](../docs/principles/mutation.md#the-draft-pipeline-writes-derived-wiring-only-where-proved).
- **freshlyScaffolded** (`list<string>`) - IDs eligible for default slot content, mapping defaults and mirroring: new elements, replacement nodes, wrapping containers, and newly inserted presets. Copies and ordinary reattachments preserve authored choices.
- **orphaned** (`list<StoredElement>`) - subtrees the operation detached (for example, a replace dropping the
  children of a slot the new type does not have). Returned so the caller can re-place them.
- **droppedWiring** (`list<string>`) - wiring keys the operation could not re-home. Examples are a replace to a type
  without that reference property, and the data-requirement and accepted-context keys an unwrapped container
  consumed. Reported so the caller can re-wire.
- **droppedProperties** (`array<string, StoredValue>`) - static property values the operation could not carry over
  (a replace whose new type cannot hold them, key absent or a value the new type's property type rejects, or an
  unwrap that removes the container), keyed by property key. Reported so the caller can re-apply them.

See [The module drops nothing silently and reports every loss](../docs/principles/failure-and-loss.md#the-module-drops-nothing-silently-and-reports-every-loss).

## Reference

- [docs/operations.md](docs/operations.md) - the operations one by one: insert, remove, move, replace,
  duplicate, wrap, unwrap, attach, attach a list, bind, update properties, translate, map, unmap
- [docs/replace-element.md](docs/replace-element.md) - what a type swap carries over, and what it drops
- [docs/translate-element.md](docs/translate-element.md) - the translatable-key gate, rule order, and write privilege
- [docs/runners.md](docs/runners.md) - `MutationPipeline`, `PersistedLayoutMutator`, and result assembly
- [docs/consumer-mirroring.md](docs/consumer-mirroring.md) - which resolutions become consumers on a freshly scaffolded element
- [docs/shared-primitives.md](docs/shared-primitives.md) - the helpers every operation inherits
- [AGENTS.md](AGENTS.md) - the constraints that govern an edit here

## Subdirectories

- **Op/** - The concrete operations, each one structural edit.
