# Runners

The things that run an operation: `MutationPipeline`, the stateless runner over a decoded draft tree, and
`PersistedLayoutMutator`, which commits one operation to a stored `content_layout`.

## MutationPipeline

`@internal`, with a `@final` annotation (behaviorally final, kept mockable for tests).

`run(LayoutMutation $mutation, StoredTree $tree, ?array $rootContext): MutationResult` operates on an already-decoded tree:

1. Apply the mutation, then reject an edit that takes an element reading the current item out of its item source ([item bindings](#item-bindings)).
2. Seed the declared default content into the empty slots of its explicit `freshlyScaffolded()` IDs ([default slot content](#default-slot-content)).
3. Seed compatible default mappings on those IDs and on every element step 2 seeded.
4. Diagnose the whole new tree, passing the source from `StoredTree::$rootSource`.
5. Mirror proven consumers onto the same fresh scaffolds.
6. Re-diagnose only if mirroring returned a different `StoredTree` instance.
7. Assemble the result from the wired tree, surviving analysis, and mutation reports, with the seeded elements added to the affected set.

The draft controller initializes the tree's source from the request; null remains valid for unbound drafts. Mapping actions validate or load a bound source first. Copies and ordinary reattachments report created IDs without fresh scaffolds; presets explicitly opt in. Preserve the source with `StoredTree::withRoots()` rather than duplicating it in operation constructors or runner/seeder arguments.

The instance-identity check alone gates the rerun. Mirroring returns the input tree unchanged when it writes
no consumer, so the common case stays at one analysis pass. A response never carries diagnostics of the tree before
mirroring.

`$rootContext` is the bound source's root context (`list<ProvidedContext>`). `null` skips ordinary binding checks; explicit inline tokens can still report a missing bound source. See [mapping checks](../../Diagnostics/README.md#mapping-checks).

### Item bindings

An element reads the current item when it carries an item-scoped mapping or an item token in an inline-mappable text, as `StoredMappingInspector::readsCurrentItem()` decides.
After the edit, every such element must still sit in a repeated slot with the item source it had before, as `RepeatedSlotResolver::itemSources()` names it.
An element new to the tree, such as attached content, had no item source before and must only land inside some repeated slot.
Attaching it into a repeated slot with a different item source, or with bindings the target's item catalogue does not offer, is left to diagnostics and the write gate.
An element that already sat outside every repeated slot is exempt, so an edit can bring it back; a duplicate of it is new and is rejected.
Otherwise the pipeline throws `mutationItemBindingDetached` (`CONTENT_SYSTEM__MUTATION_ITEM_BINDING_DETACHED`, 400) before any seeding, so no edit takes an existing binding out of its item source.
`ReplaceElement` drops the item-scoped mappings its type swap breaks before this check runs ([replace-element](replace-element.md)), so only an item token in its kept subtree can still reject a replace.
The Administration blocks the same drops in the sidebar tree, see `util/element-mapping.util.ts`.
`MutationPipelineTest` pins the rejected and the admitted edits.

## PersistedLayoutMutator

`@internal`, `@final` annotation. The persisted counterpart to `MutationPipeline`: `mutate()` edits the live tree, `mutateDraft()` the head of a draft, and both run `MutationPipeline::run()`, consumer mirroring included.

`mutate()` first checks the mutation's declared write privilege (below), then hands a derivation to `Layout/Revision/LayoutRevisionService::edit()`.
`edit()` runs inside `Layout/LayoutRowLock::run()`, one transaction under the [layout's row lock](../../docs/principles/revision-graph.md#every-write-of-the-layout-column-goes-through-the-revision-service-under-the-layouts-row-lock).
A deadlock the lock retries runs the derivation again.
`expectedHeadRevisionId` is the live revision the caller last saw, as `live-revisions`, the write route or the previous mutation answered it; any other revision is `layoutVersionConflict`, 409, before the derivation runs.
The derivation loads the layout by id (`ContentSystemException::contentLayoutNotFound`, 404, if absent) and runs the pipeline against the live tree, its `root_source` and the resolved root context.
`edit()` writes the result as the new live revision through the DAL, which runs the full write gate and rejects a resolvability-breaking edit, and answers the new live revision id and the tree the write boundary stored.
`mutate()` diagnoses that stored tree, so a type default the boundary seeded is in the response, and returns a `LiveMutationResult` with the `MutationResult` and the new `liveRevisionId`.
After the lock transaction returns, `LayoutRevisionService` invalidates the layout's cache tag again, as it does after every write and publish.
The DAL write invalidated it inside the transaction, so a storefront request before the commit could cache the old tree again.

A mutation may declare a write privilege through `LayoutMutation::writePrivilege()`. Only `Op/TranslateElement` does
(`content_layout:translate`). `mutate()` and `mutateDraft()` throw `ContentSystemException::missingPrivileges` (`403`) when
`Context::isAllowed()` denies it, before the lock, the load, the token check and `apply()`, so a caller lacking it
gets the `403` ahead of any read, `404`, `409` or `400`. The live write then runs in `Context::SYSTEM_SCOPE`, where
`AclWriteValidator` checks no privilege, while `Validation/ContentLayoutWriteValidator`, the lock and the token check run as for every write.
Without a declared privilege the write runs in `LayoutRevisionService::WRITE_SCOPE`, which keeps the caller's ACL.
`MutationPipeline` persists nothing and never reads the privilege.

The locked layout's `root_source` initializes `StoredTree::$rootSource`. Operations, default seeding, and tree transforms use and preserve that source. Response diagnostics resolve it through `RootSourceRegistry::resolveGated()`; binding checks run for bound sources: `none` supplies an empty context, and a section source supplies whatever its `providedRootContext()` returns, which is empty by default. The write checks source membership and rejects a de-registered source before commit.
Internal root-scoped `MapProperty` calls without a source fail with `MAPPING_ROOT_SOURCE_MISSING` (500); missing/blank or unknown request sources remain HTTP 400.

Content the op detaches (`orphaned`), wiring it drops (`droppedWiring`), and static property values it cannot carry
(`droppedProperties`) come back in the `MutationResult`. The caller can then re-place orphans with `Op/AttachElement`, re-wire dropped keys, or re-apply dropped
values.

### Draft target

`mutateDraft()` applies the mutation to the head of a draft, a named pointer into the revision graph, instead of the live tree.
`expectedHeadRevisionId` is the draft head revision id the caller last saw; a stale head is `layoutVersionConflict`, 409.
`LayoutRevisionService::appendRevision()` checks the head under the layout row lock and hands the head tree to the same derivation as `mutate()`.
The result is admitted for well-formedness only and appended as one revision whose parent is the old head.
The live `layout` column is not written; publishing is what enforces resolvability.
A rejected operation or admission appends nothing and leaves the head where it was.
`mutateDraft()` returns a `DraftMutationResult` with the `MutationResult` of the stored head tree and the moved draft.

### Writes outside the revision service

A system-scope DAL write, for example a clone, and raw SQL write the `layout` column past the lock and the token, and the next revision write [adopts](../../docs/principles/revision-graph.md#a-column-state-that-no-revision-holds-is-adopted-before-the-next-write) their state.

## MutationResult assembly

`MutationResult` is `@internal final readonly` with a private constructor, reached through named constructors:

- `fromAnalyzedMutation()` is the single owner of the result assembly. It restricts the analysis resolutions to the
  mutation's `affected()` set and reads `orphaned`/`droppedWiring`/`droppedProperties` off the mutation.
  `MutationPipeline::run()` calls it.
- `withStoredLayout()` swaps in the tree a persisted write stored and its analysis, keeping the affected set and the losses.
- `fromParts()` is the direct passthrough for a bespoke result.

## Default slot content

A slot entry of a type declaration may declare `defaultContent` ([custom-types.md](../../Layout/Type/docs/custom-types.md#default-slot-content)).
`SlotDefaultContentSeeder` gives each element an operation reports in `freshlyScaffolded()` that content in every declared slot that holds no element, an absent slot and an empty list alike.
Each declared element is scaffolded the way an insert scaffolds one, its stored defaults overlaid by the declared properties, and is placed through `Op/AttachElements` as a fresh scaffold, so its type default binding is fill-applied and its ids are minted on the server.
The seeded elements count as fresh scaffolds: they receive their own default content, then default mappings and, in the draft pipeline, mirrored consumers.
They are added to the result's affected set, so the response carries their resolutions.

Moves, removals, copies, ordinary attachments and DAL writes report no fresh scaffold, so they never refill a slot an author emptied.
A replace does: the replacement is a fresh scaffold, so an emptied slot it carries over by name receives the new type's default content.
A repeated slot of an element that sits inside another repeated slot is not seeded from its type's default content, because the write gate rejects it filled (`nested_repeated_slot`).
Default content that fills such a slot explicitly is scaffolded as declared, and the write gate rejects the result.
A preset cannot keep such a slot empty: an empty or absent slot in its payload receives the default content on insertion.
