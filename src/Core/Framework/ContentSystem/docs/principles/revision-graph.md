# Revision graph

A layout's saved states form a graph of revisions.
The live pointer names the one revision the `layout` column holds, and layout drafts point into the same graph.

## The `layout` column holds the live revision's tree, and drafts are pointers into the graph

Storefront reads stay on the `layout` column.
After every locked write, the column holds the live revision's tree.
After every locked write, exactly one revision per layout carries the live pointer: the revision whose tree the column holds.
Between a system-scope write and the next locked write, the column may hold a state that no revision holds, see [adoption](#a-column-state-that-no-revision-holds-is-adopted-before-the-next-write).
A [layout draft](README.md#terms-that-are-easy-to-confuse) is a named set of three pointers into the layout's revision graph: `base`, the revision it was opened from; `head`, its current state; and `liveAtOpen`, the revision live when it was opened.
A revision's tree never changes after insert.
Revisions and drafts live in `content_layout_revision` and `content_layout_draft`, which only `LayoutRevisionStore` reads and writes, over the connection.

Why: A draft that stores its own tree has no ancestry, so a publish cannot tell whether it contains the live state.

Decided against: A draft as a DAL version of the layout row, whose merge replaces the whole live tree unchecked, including a change made after the draft was opened.

In code:

- `RevisionGraph` holds the revisions, the drafts and the live pointer of one layout, without any tree.
- The integration test `LayoutRevisionServiceTest::testPublishingADraft` pins that publishing writes the head to the column and moves the live pointer onto it.
- `Migration1793099454AddContentLayoutRevisionTablesTest::testTheLiveKeyAllowsOneLiveRevisionPerLayout` pins that at most one revision per layout carries the live pointer.
- No test pins that one revision always carries it, or that a revision's tree never changes after insert.
- See [Layout/README.md](../../Layout/README.md) and [persisted-mutation.md](../../Api/docs/persisted-mutation.md#drafts).

## Every write of the `layout` column goes through the revision service under the layout's row lock

The `layout` field is write-protected to `LayoutRevisionService::WRITE_SCOPE` and the system scope.
Every write of the column through the revision service, by a persisted mutation, a publish or the layout write route, takes the layout's row lock and records the written tree as the new live revision.
It runs in the dedicated write scope, which keeps the caller's ACL, or in the system scope for a mutation that checked its own write privilege.
`LayoutRevisionService::write()` is the one bulk-capable write of the column; `edit()` and `publish()` write it for a live mutation and a publish.
Every writer takes the row lock before its first read, so writers of one layout run one after the other.
Every persisted mutation carries `expectedHeadRevisionId`, the revision the caller last read: the draft head with `draftId`, otherwise the live revision.
The later of two writers from the same state therefore fails its `expectedHeadRevisionId` check with a `409`.

A deadlock between writers of two layouts retries the whole locked operation until the DAL write starts its success callbacks.
A listener on the write's pre-write events, such as `EntityWriteEvent` and `PreWriteValidationEvent`, therefore runs once per attempt.
A success callback and `content_layout.written` run at most once, and may run for a write that a later deadlock in the same operation rolls back.
No listener may assume exactly-once delivery.

Why: Two writers that read before they write overwrite each other's change unless they serialize, and a token that names a revision tells the later one exactly what it missed.

In code:

- `LayoutRowLockConcurrencyTest::testAnotherWriterWaitsForTheLock` pins that another writer cannot lock the layout row while an operation holds the lock, and can once it finished.
- `LayoutRowLockConcurrencyTest::testDeadlockBeforeAWriteIsRetried` pins that a deadlock before any DAL write retries the whole operation, and `testDeadlockAfterAWriteIsNotRetried` that a deadlock after a DAL write is not retried and writes nothing.
- `LayoutRevisionConcurrencyTest::testAPublishThatWaitedSeesTheCommittedWrite` pins that a waiting writer reads the committed state.
- `ContentLayoutWriteControllerTest::testTheEntityApiCannotWriteALayoutTree` pins that the CRUD route and the Sync API reject a `layout` value as write-protected and leave the live revision unchanged.
- The integration test `LayoutRevisionServiceTest::testWriteWithAStaleLiveRevisionConflicts` pins the token check of a live write.
- See [runners.md](../../Mutation/docs/runners.md#persistedlayoutmutator).

## A column state that no revision holds is adopted before the next write

Before every locked write, a column state that no revision holds becomes the live revision, with an id derived from the layout id and the column's checksum.
Only a system-scope write, such as a clone or a migration, and raw SQL produce such a state.
A layout that has no revision yet is adopted the same way on its first write, so existing layouts need no backfill.
The adoption before a write records no author.
The first revision of a layout created through `write()` records the writing user as its author.
A tree that goes live again through adoption reuses its earlier revision while compaction keeps it, with the parent and the author of the first adoption.
Once compaction deleted it, adoption inserts it again as a child of the live revision, without an author.
Adoption always counts as a forward move, so re-adopting a kept revision that does not descend from live leaves the live epoch unchanged.
Only the state present at an adoption becomes a revision: a column written and reverted between two writes through the revision service leaves no revision for the intermediate state.
Reads take no lock and adopt nothing; `liveRevisionId()` answers the id the next write adopts the column under.

Why: The system scope stays able to write the column, so a clone keeps its tree; a draft must still never silently revert such a write.

In code:

- The integration test `LayoutRevisionServiceTest::testDirectLayoutWriteIsAdopted` pins that a draft opened before a system-scope write cannot revert it.
- The integration test `LayoutRevisionServiceTest::testFirstWriteAdoptsTheLayoutColumn` pins that two adoptions of an unchanged column leave a single revision.
- The integration test `LayoutRevisionServiceTest::testLiveRevisionIdNamesTheColumnBeforeItIsAdopted` pins that no revision is marked live before the adoption, and that `liveRevisionId()` answers the id the next write adopts the column under.
- The integration test `LayoutRevisionServiceTest::testReadingDraftsDoesNotReconcile` pins that listing and reading drafts insert no revision.
- No test pins that the first revision of a layout created through `write()` records the writing user, that a re-adopted tree keeps the parent and the author of its first adoption, or that a column written and reverted between two writes leaves no revision for the intermediate state.

## Publishing never replaces a live state the draft has not seen

A publish succeeds only when live is the draft's `liveAtOpen` revision, or descends from it while the draft head descends from live, and no rollback happened since the draft was opened.
Any other publish is a `409` `LAYOUT_PUBLISH_CONFLICT`, and a head that is no longer `expectedHeadRevisionId` a `409` `LAYOUT_VERSION_CONFLICT`.
The live epoch counts the moves onto a revision that does not descend from the previous live one, so a draft can tell that a rollback happened since it was opened.
A publish writes the draft head to the `layout` column in the dedicated write scope, which the field's `WriteProtected` flag admits.
The write gate still checks the tree, and a rejected tree leaves the draft and the live pointer unchanged.
A rollback is a publish of a draft opened from an older revision.

Why: Containment alone lets a draft opened before a rollback undo it, since it descends from the restored revision.

Decided against: Accepting every head that descends from live.

Exceptions: When the write boundary changes the head on publish, the live revision is a new child of the head, attributed to the publisher.
A draft branched from that head then no longer contains live, so it conflicts.

In code:

- The integration test `LayoutRevisionServiceTest::testPublishingAStaleDraftConflicts` pins the `LAYOUT_PUBLISH_CONFLICT` of a draft opened before another draft went live, and `testPublishingADraftOpenedBeforeARollbackConflicts` that of a draft opened before a rollback.
- The integration test `LayoutRevisionServiceTest::testPublishingAStaleHeadConflicts` pins the `LAYOUT_VERSION_CONFLICT` of a head the caller has not seen.
- The integration test `LayoutRevisionServiceTest::testDraftBranchedFromAnotherDraftCanBePublishedAfterIt` pins that live moving forward into the draft is accepted.
- The integration test `LayoutRevisionServiceTest::testPublishingAHeadTheWriteGateChangesPublishesTheColumn` pins that the live revision becomes a new child of the head, attributed to the publisher.
- The integration test `LayoutRevisionServiceTest::testDraftBranchedFromAHeadTheWriteGateChangesConflicts` pins that a draft branched from that head then conflicts.
- The integration test `LayoutRevisionServiceTest::testPublishingARefusedDraftKeepsTheDraft` pins that a publish the write gate refuses keeps the draft head, the live pointer and the `layout` column.

## Compaction bounds the history to the latest publications and the open drafts

Compaction runs after every draft edit, discard, publish and live write.
It keeps the live revision, the 20 most recently live publications and every pointer target of an open draft, and deletes every other revision.
Of consecutive live states that no draft published, it also keeps the latest, unless it is older than the 20th of those publications.
Only publications count toward the 20, so live writes never push a publication out of the history.
It ranks by the order revisions went live, the live sequence.
Each survivor is re-parented onto its nearest surviving ancestor, so ancestry among the survivors stays as it was and the publish rule judges the same graph.
A draft opens from any revision compaction kept; any other `fromRevisionId` is a `404` `CONTENT_LAYOUT_REVISION_NOT_FOUND`.

Why: Every draft edit stores a full tree, so the history must not grow without bound.

Decided against: Keeping every revision of a draft for server-side undo.

In code:

- `RevisionGraphTest::testCompactionKeepsLiveRecentlyPublishedAndDraftRevisions` pins that compaction keeps the live revision, the latest publications and each draft's base, head and live-at-open revision, and deletes the rest.
- `RevisionGraphTest::testCompactionCollapsesConsecutiveUnpublishedLiveStates` pins that only the latest of consecutive unpublished live states survives.
- `RevisionGraphTest::testCompactionCountsOnlyPublicationsTowardTheBound` pins that live writes between publications take no place among the kept publications.
- `RevisionGraphTest::testCompactionKeepsAnOlderUnpublishedStateUnderTheBound` pins that an unpublished live state older than every publication survives while fewer publications exist than the bound.
- `RevisionGraphTest::testCompactionRanksByTheLastTimeLive` pins that a revision restored by a rollback outranks one published after it first went live, and `testCompactionBreaksATieInTheLastLiveTimeByTheLiveSequence` that revisions live within one millisecond rank by the order they went live.
- `RevisionGraphTest::testCompactionPreservesAncestryAmongSurvivors` pins that ancestry among the survivors is unchanged after re-parenting, and `testCompactionReparentsOntoNothingWhenNoAncestorSurvives` that a survivor whose ancestors were all deleted has no parent.
- The integration test `LayoutRevisionServiceTest::testPublishingKeepsTheLatestPublishedRevisions` pins that 20 publications push the initial revision out, and `testALiveWriteKeepsTheLatestPublishedRevisions` that a live write after 20 publications keeps all of them.
- The integration test `LayoutRevisionServiceTest::testBranchingFromASupersededHeadIsNotFound` pins the `404` for a revision compaction removed.
