# Runners

The things that run an operation: `MutationPipeline`, the stateless runner over a decoded draft tree, and
`PersistedLayoutMutator`, which commits one operation to a stored `content_layout`.

## MutationPipeline

`@internal`, with a `@final` annotation (behaviorally final, kept mockable for tests).

`run(LayoutMutation $mutation, StoredTree $tree, ?array $rootContext): MutationResult` operates on an already-decoded tree:

1. Apply the mutation.
2. Seed compatible default mappings on its explicit `freshlyScaffolded()` IDs.
3. Update the root associations, described [below](#root-associations).
4. Diagnose the whole new tree, passing the source from `StoredTree::$rootSource`.
5. Mirror proven consumers onto the same fresh scaffolds.
6. Re-diagnose only if mirroring returned a different `StoredTree` instance.
7. Assemble the result from the wired tree, surviving analysis, and mutation reports.

The draft controller initializes the tree's source from the request; null remains valid for unbound drafts. Mapping actions validate or load a bound source first. Copies and ordinary reattachments report created IDs without fresh scaffolds; presets explicitly opt in. Preserve the source with `StoredTree::withRoots()` rather than duplicating it in operation constructors or runner/seeder arguments.

The instance-identity check alone gates the rerun. Mirroring returns the input tree unchanged when it writes
no consumer, so the common case stays at one analysis pass. A response never carries diagnostics of the tree before
mirroring.

`$rootContext` is the bound source's root context (`list<ProvidedContext>`). `null` skips ordinary binding checks; explicit inline tokens can still report a missing bound source. See [mapping checks](../../Diagnostics/README.md#mapping-checks).

### Root associations

The pipeline starts from the input tree's `rootAssociations` list and builds the output list in this order:

1. Drop every path in `removedRootAssociations()`.
2. Append every path in `requestedRootAssociations()` that the list does not hold yet.
   `Op/UpdateRootAssociations` requests its `add` paths, and `Op/AttachElements` the preset's own list on `insert-preset`.
3. Append the associations every new whole-field mapping needs, from `Mapping/MappingAssociationResolver::forWholeFieldMapping()`, skipping paths already listed.

A new whole-field mapping is one that `LayoutMutation::introducedMappings()` reports, which only `Op/MapProperty` does, or one that default seeding added to a fresh scaffold.
That covers `insert-element`, `replace-element`'s new scaffold, `wrap-elements`' new container, `insert-preset` and preset provisioning.
A mapping that a copy, a reattachment or a replacement carries over unchanged adds nothing, and neither do `unmap-property`, `translate-element` and inline tokens.
No operation other than `Op/UpdateRootAssociations` removes a path.

Every path the output list holds and the input list did not is resolved against the tree's root source with `Layout/RootAssociation/RootAssociationResolver`.
The first that does not resolve aborts the run with `rootAssociationUnresolvable` (400).
A path the input list already held is never judged, so a stored stale path survives every mutation until `update-root-associations` removes it.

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

The locked layout's `root_source` initializes `StoredTree::$rootSource`. Operations, default seeding, and tree transforms use and preserve that source. Response diagnostics resolve it through `RootSourceRegistry::resolveGated()`; binding checks run for bound sources: `none` supplies an empty context, and a section source supplies whatever its `providedRootContext()` returns, which is empty by default. The write checks source membership and rejects a de-registered source before commit. Internal `MapProperty` calls without a source fail with `MAPPING_ROOT_SOURCE_MISSING` (500); missing/blank or unknown request sources remain HTTP 400.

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
