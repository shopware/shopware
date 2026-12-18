# Revision graph

This area covers the revision graph of a layout, the row lock, adoption, publishing and compaction.

## The `layout` column holds the live revision's tree

A revision's state is its tree and its root associations together.
Storefront reads stay on the `layout` and `root_associations` columns.
After every locked write, the two columns hold the live revision's tree and root associations.
After every locked write, exactly one revision per layout carries the live pointer.
Between a system-scope write and the next locked write, the column may hold a state that no revision holds, see [adoption](#a-column-state-that-no-revision-holds-is-adopted-before-the-next-write).
A [layout draft](README.md#terms-that-are-easy-to-confuse) is a named set of three pointers into the layout's revision graph.
`base` names the revision the draft was opened from, `head` its current state, and `liveAtOpen` the revision live when it was opened.
Each revision stores its full tree and its root associations, and neither changes after insert.
Revisions and drafts live in `content_layout_revision` and `content_layout_draft`.
Only `LayoutRevisionStore` reads and writes these tables, over the connection.

Why: A draft that stores its own tree has no ancestry, so a publish cannot tell whether it contains the live state.

Decided against: The DAL's versioning of the layout row, whose merge of a draft version replaces the whole live tree unchecked, including a change made after the draft was opened. A revision stored as a diff against its parent.

In code:

- `LayoutRevisionStore::publication()` reads the live pointer of a layout and whether the row still holds its tree and root associations.
- `RevisionGraph` holds the revisions, the drafts and the live pointer of one layout, without any tree.
- `LayoutRevisionStore::insertRevision()` stores the full tree and the root associations of a revision.
- The integration test `LayoutRevisionServiceTest::testPublishingADraft` pins that publishing writes the head to the column and moves the live pointer onto it.
- The integration test `LayoutRevisionServiceTest::testADraftCarriesItsRootAssociationsToTheLayoutOnlyOnPublish` pins that a draft edit stores its root associations on the appended revision and leaves the row's list unchanged, and that publishing writes the head's list to the row.
- The integration test `LayoutRevisionServiceTest::testARollbackRestoresTheRootAssociations` pins that a draft starts from the root associations of the revision it is opened from, and that publishing a rollback restores that revision's list.
- The integration test `LayoutRevisionServiceTest::testAnOpenDraftKeepsItsLiveAtOpenRevision` pins that a draft opened from an older revision names the revision live at opening as `liveAtOpen`, not as its `base`.
- The migration test `Migration1793099454AddContentLayoutRevisionTablesTest::testTheLiveKeyAllowsOneLiveRevisionPerLayout` pins a UNIQUE key on `live_content_layout_id`, so no two revisions carry the same live pointer value.
- No test pins that storefront reads stay on the columns, that the columns hold the live revision's state after every locked write, or that one revision always carries the live pointer.
  No test pins that a live pointer names its revision's own layout, that `base` names the revision a draft was opened from, or that a revision's tree and root associations never change.
  No test pins that only `LayoutRevisionStore` reads and writes the two tables.
- See [Layout/README.md](../../Layout/README.md) and [persisted-mutation.md](../../Api/docs/persisted-mutation.md#drafts).

## Every write of the `layout` column goes through the revision service under the layout's row lock

The `layout` and `rootAssociations` fields are write-protected to `LayoutRevisionService::WRITE_SCOPE` and the system scope.
Every write of an existing layout's column through the revision service, by a persisted mutation, a publish or the layout write route, takes the layout's row lock.
It records the written tree as the new live revision.
It runs in the dedicated write scope, which keeps the caller's ACL, or in the system scope for a mutation that checked its own write privilege.
`LayoutRevisionService::write()` is the one bulk-capable write of the column.
`edit()` and `publish()` write it for a live mutation and a publish.
Every writer of an existing layout takes the row lock before its first read, so writers of one layout run one after the other.
Every persisted mutation carries `expectedHeadRevisionId`, the revision the caller last read: the draft head with `draftId`, otherwise the live revision.
The later of two persisted mutations or write-route rows from the same state therefore fails its `expectedHeadRevisionId` check with a `409` `LAYOUT_VERSION_CONFLICT`.
The later of two publishes fails as [publishing](#publishing-never-replaces-a-live-state-the-draft-has-not-seen) states.

A deadlock between writers of two layouts retries the whole locked operation until the DAL write starts its success callbacks.
A listener on the write's pre-write events, such as `EntityWriteEvent` and `PreWriteValidationEvent`, therefore runs once per attempt.
A success callback and `content_layout.written` run at most once, and may run for a write that a later deadlock in the same operation rolls back.
No listener may assume exactly-once delivery.

Why: Two writers that read before they write overwrite each other's change unless they serialize, and a token that names a revision tells the later one exactly what it missed.

Decided against: Detecting concurrent writers by the token check alone, without a row lock.

Exceptions: A row of `write()` that creates a layout takes no row lock, because no row exists yet.
When two requests create the same layout id, the later one gets a `409` `LAYOUT_VERSION_CONFLICT`, unless an earlier row of its request already wrote.
That request fails with the deadlock, which is not retried, and writes nothing.
A system-scope write outside the revision service, such as a clone, takes no row lock and records no revision.
The next locked write [adopts](#a-column-state-that-no-revision-holds-is-adopted-before-the-next-write) its state.

In code:

- `LayoutRowLock::run()` locks the layout row before the operation reads anything.
- `LayoutRowLock::runAll()` locks every existing layout of a write and hands an id without a layout to the operation as missing.
- `ContentLayoutDefinition` flags the `layout` and `rootAssociations` fields `WriteProtected` to `LayoutRevisionService::WRITE_SCOPE` and the system scope.
- The integration test `LayoutRowLockConcurrencyTest::testAnotherWriterWaitsForTheLock` pins that another writer cannot lock the layout row while an operation holds the lock, and can once it finished.
- The integration test `LayoutRowLockConcurrencyTest::testDeadlockBeforeAWriteIsRetried` pins that a deadlock before any DAL write retries the whole operation, and `testDeadlockAfterAWriteIsNotRetried` that a deadlock after a DAL write is not retried and writes nothing.
- `LayoutRevisionServiceTest::testRunsInsideTheRowLock` pins that creating, editing, publishing and discarding a draft enter the row lock before they read the live state.
- The integration test `LayoutRevisionConcurrencyTest::testAPublishThatWaitedSeesTheCommittedWrite` pins that a publish that waited on the lock fails with `LAYOUT_PUBLISH_CONFLICT`, and `testALiveEditThatWaitedSeesTheCommittedWrite` that a live edit fails with `LAYOUT_VERSION_CONFLICT` before it derives.
- The integration test `LayoutRevisionServiceTest::testWriteRecordsTheWrittenTreeAsTheNewLiveRevision` pins that a write records the written tree as the new live revision, with the writing user as its author.
- The integration test `LayoutRevisionServiceTest::testWriteWithAStaleLiveRevisionConflicts` pins that a write naming a replaced live revision fails with `LAYOUT_VERSION_CONFLICT` and writes nothing.
- `PersistedLayoutMutatorTest::testScopesTheLiveWriteByTheDeclaredWritePrivilege` pins that a live mutation declaring a write privilege its caller holds writes in the system scope, and one declaring none in the caller's scope.
- The integration test `ContentLayoutWriteControllerTest::testCreatingALayoutRequiresTheCreatePrivilege` pins that the layout write route keeps the caller's ACL and creates nothing without `content_layout:create`.
- The integration test `LayoutRevisionServiceTest::testDirectLayoutWriteIsAdopted` pins that a system-scope DAL write of the `layout` field writes the column.
- The integration test `ContentLayoutWriteControllerTest::testTheEntityApiCannotWriteALayoutTree` pins that the CRUD route and the Sync API reject a `layout` value as write-protected and leave the live revision unchanged.
- No test pins that `write()` is the one bulk-capable write, or that a clone records no revision. No test pins that a pre-write listener runs once per attempt and a success callback at most once. No test pins that the later of two creators of one layout id gets `LAYOUT_VERSION_CONFLICT`, or the deadlock after an earlier row wrote.
- See [runners.md](../../Mutation/docs/runners.md#persistedlayoutmutator).

## A column state that no revision holds is adopted before the next write

Before every locked write, a column state that no revision holds becomes the live revision, with an id derived from the layout id and one checksum over the `layout` and `root_associations` columns.
A write that changes only the root associations is therefore adopted like a write that changes the tree.
Only a system-scope write, such as a clone or a migration that seeds a layout, and raw SQL produce such a state.
A layout that has no revision yet is adopted the same way on its first locked write.
The adoption before a write records no author.
The first revision of a layout created through `write()` records the writing user as its author.
A tree that goes live again through adoption reuses the revision an earlier adoption created for it while compaction keeps it, with the parent and the author of that adoption.
A tree whose earlier revision a write or a draft edit created gets a new revision.
Once compaction deleted it, adoption inserts it again as a child of the live revision, without an author.
Adoption always counts as a forward move, so re-adopting a kept revision that does not descend from live leaves the live epoch unchanged.
Only the state present at an adoption becomes a revision.
A column written and reverted between two writes through the revision service leaves no revision for the intermediate state.
Reads take no row lock and adopt nothing.
`liveRevisionId()` answers the id the next write adopts the column under.

Why: The system scope stays able to write the column, so a clone keeps its tree. A draft must still never silently revert such a write.

In code:

- `LayoutRevisionService` adopts the column under the row lock before every locked write.
- `LayoutRevisionStore::adoptLayoutColumn()` copies the `layout` and `root_associations` columns into a revision and keeps the existing row of a revision id that already exists.
- The integration test `LayoutRevisionServiceTest::testARootAssociationsOnlyWriteIsAdopted` pins that a system-scope write of only the root associations becomes a new live revision, a child of the previous one under a different id.
- `LayoutRevisionService::liveRevisionId()` answers the adoption id without taking the lock.
- The integration test `LayoutRevisionServiceTest::testDirectLayoutWriteIsAdopted` pins that a system-scope write is adopted as a child of the previous live revision, and that a draft opened before it fails to publish with `LAYOUT_PUBLISH_CONFLICT`.
- The integration test `LayoutRevisionServiceTest::testFirstWriteAdoptsTheLayoutColumn` pins that two writes over an unchanged column leave one revision, live and unpublished, which both writes name as the live revision.
- The integration test `LayoutRevisionServiceTest::testLiveRevisionIdNamesTheColumnBeforeItIsAdopted` pins that no `publishedRevisions()` entry is `live: true` after a raw SQL write, and that the next write adopts the column under the id `liveRevisionId()` answered before.
- The integration test `LayoutRevisionServiceTest::testReadingDraftsDoesNotReconcile` pins that listing and reading drafts insert no revision.
- The integration test `ContentLayoutWriteControllerTest::testACloneAcceptsItsFirstWrite` pins that the first write to a clone, naming the live revision `live-revisions` answers for it, writes the clone and leaves the original unchanged.
- No test pins that the adoption before a write records no author, that the first revision of a layout created through `write()` records the writing user, or that re-adoption leaves the live epoch unchanged. No test pins that a re-adopted tree keeps the parent and the author of its first adoption, or that adoption inserts a deleted tree again without an author. No test pins that a column written and reverted between two writes leaves no revision for the intermediate state. No test pins that only a system-scope write and raw SQL produce a state no revision holds, or that reads take no row lock.
- See [Layout/README.md](../../Layout/README.md).

## Publishing never replaces a live state the draft has not seen

A publish succeeds only when live is the draft's `liveAtOpen` revision, or descends from it while the draft head descends from live, and no rollback happened since the draft was opened.
Any other publish is a `409` `LAYOUT_PUBLISH_CONFLICT`, and a head that is no longer `expectedHeadRevisionId` a `409` `LAYOUT_VERSION_CONFLICT`.
The live epoch counts the moves onto a revision that does not descend from the previous live one, other than an adoption, so a draft can tell that a rollback happened since it was opened.
A publish writes the draft head's tree and root associations to the layout row in one update, in the dedicated write scope, which the fields' `WriteProtected` flags admit.
The write gate still checks the tree, and a rejected tree leaves the draft and the live pointer unchanged.
A rollback is a publish of a draft opened from an older revision.

Why: Containment alone lets a draft opened before a rollback undo it, since it descends from the restored revision.

Decided against: Accepting every head that descends from live.

Exceptions: When the write boundary changes the head on publish, the live revision is a new child of the head, attributed to the publisher.
A draft branched from that head then no longer contains live, so it conflicts.

In code:

- `LayoutRevisionService::publish()` checks the draft head, the live epoch and the ancestry before it writes the head.
- `LayoutRevisionStore::recordLive()` raises the live epoch on a move its caller marks as not forward.
- The integration test `LayoutRevisionServiceTest::testPublishingAStaleDraftConflicts` pins the `LAYOUT_PUBLISH_CONFLICT` of a draft opened before another draft went live, and `testPublishingADraftOpenedBeforeARollbackConflicts` that of a draft opened before a rollback.
- The integration test `LayoutRevisionServiceTest::testPublishingAStaleHeadConflicts` pins the `LAYOUT_VERSION_CONFLICT` of a head the caller has not seen.
- The integration test `LayoutRevisionServiceTest::testDraftBranchedFromAnotherDraftCanBePublishedAfterIt` pins that live moving forward into the draft is accepted.
- The integration test `LayoutRevisionServiceTest::testDraftOpenedFromHistoryCanBePublished` pins that publishing a draft opened from an older revision writes its tree and moves the live pointer back onto that revision.
- The integration test `LayoutRevisionServiceTest::testPublishingAHeadTheWriteGateChangesPublishesTheColumn` pins that the live revision becomes a new child of the head, attributed to the publisher.
- The integration test `LayoutRevisionServiceTest::testDraftBranchedFromAHeadTheWriteGateChangesConflicts` pins that a draft branched from that head then conflicts.
- The integration test `LayoutRevisionServiceTest::testPublishingARefusedDraftKeepsTheDraft` pins that a publish the write gate refuses keeps the draft head, the live pointer and the `layout` column.
- The integration test `LayoutRevisionStoreTest::testLiveEpochIsCountedPerLayout` pins that a move not marked forward raises the live epoch of its layout only.
- No test pins that a live write leaves the live epoch unchanged, or that a publish writes in the dedicated write scope.
- See [persisted-mutation.md](../../Api/docs/persisted-mutation.md#drafts).

## Compaction bounds the history to the latest publications and the open drafts

Compaction runs after every draft edit, discard, publish and live write of an existing layout.
It keeps the live revision, the 20 most recently live publications and every pointer target of an open draft.
Of consecutive live states that no draft published, it also keeps the latest, unless it is older than the 20th of those publications.
It deletes every revision outside these.
Only publications count toward the 20, so live writes never push a publication out of the history.
It ranks by the order revisions went live, the live sequence.
Each survivor is re-parented onto its nearest surviving ancestor, so ancestry among the survivors stays as it was and the publish rule judges the same graph.
A draft opens from any revision compaction kept.
Any other `fromRevisionId` is a `404` `CONTENT_LAYOUT_REVISION_NOT_FOUND`.

Why: Every draft edit stores a full tree, so the history must not grow without bound.

Decided against: Keeping every revision of a draft for server-side undo.

In code:

- `RevisionGraph::compaction()` answers the revisions to delete and the new parent of each survivor.
- `LayoutRevisionService` compacts the history under the row lock after every draft edit, discard, publish and live write of an existing layout.
- `RevisionGraphTest::testCompactionKeepsLiveRecentlyPublishedAndDraftRevisions` pins that compaction keeps the live revision and each draft's base, head and live-at-open revision, and deletes the rest.
- `RevisionGraphTest::testCompactionCollapsesConsecutiveUnpublishedLiveStates` pins that only the latest of consecutive unpublished live states survives.
- `RevisionGraphTest::testCompactionCountsOnlyPublicationsTowardTheBound` pins that compaction keeps the latest publications, not the latest live states. With an unpublished live revision and a bound of 2, it keeps the two latest publications and deletes only the oldest one and the unpublished state after it.
- `RevisionGraphTest::testCompactionKeepsAnOlderUnpublishedStateUnderTheBound` pins that an unpublished live state older than every publication survives while fewer publications exist than the bound.
- `RevisionGraphTest::testCompactionRanksByTheLastTimeLive` pins that a revision restored by a rollback outranks one published after it first went live, and `testCompactionBreaksATieInTheLastLiveTimeByTheLiveSequence` that revisions live within one millisecond rank by the order they went live.
- `RevisionGraphTest::testCompactionPreservesAncestryAmongSurvivors` pins that ancestry among the survivors is unchanged after re-parenting, and `testCompactionReparentsOntoNothingWhenNoAncestorSurvives` that a survivor whose ancestors were all deleted has no parent.
- The integration test `LayoutRevisionServiceTest::testADraftKeepsOnlyItsHead` pins that three edits of a draft leave only its base and its head, and `testDiscardingADraftDeletesItsRevisions` that a discard deletes the draft's head and keeps the published revisions.
- The integration test `LayoutRevisionServiceTest::testPublishingKeepsTheLatestPublishedRevisions` pins that 20 publications push the initial revision out, and `testALiveWriteKeepsTheLatestPublishedRevisions` that a live write after 20 publications keeps all of them.
- The integration test `LayoutRevisionServiceTest::testBranchingFromASupersededHeadIsNotFound` pins `CONTENT_LAYOUT_REVISION_NOT_FOUND` for a revision compaction removed.
- See [persisted-mutation.md](../../Api/docs/persisted-mutation.md#drafts).
