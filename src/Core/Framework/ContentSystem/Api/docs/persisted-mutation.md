# Persisted Mutation Endpoints

<!-- size-allowance: lookup - one Request-table entry per persisted mutation action, consulted one at a time -->

The persisted mutation actions, their request envelope, and their response. Their error model is described in [persisted-mutation-errors.md](persisted-mutation-errors.md).

Served by `Api/ContentLayoutMutationController` under the path prefix `/api/_action/content-system/layout/{layoutId}/`. Every route carries the ACL `content_layout:update` except `translate-element`, which carries `content_layout:read` and `content_layout:translate`, because its response contains the whole layout tree. `Mutation/PersistedLayoutMutator` checks the translate privilege and commits the edit in system scope, so the entity ACL does not also demand `content_layout:update` ([translate-element.md](../../Mutation/docs/translate-element.md)).

The persisted counterpart to the stateless mutation endpoints ([mutation.md](mutation.md)), for agents and automation operating on a **stored** layout. Each applies exactly one layout edit to the `content_layout` named in the path and **commits** the result, returning the same re-resolved layout plus diagnostics. The committing write runs the resolvability gates, so a persisted edit that breaks resolvability for a bound source is rejected and nothing is written. Route names follow `api.action.content_system.layout.persisted_<op>`.

Each action delegates to `Mutation/PersistedLayoutMutator::mutate()` (token check, load by id, apply through the draft pipeline, commit through the resolvability gates) and serializes the result into a `LiveMutationResponse`: the `MutationResponse` of the stateless routes plus `liveRevisionId`. `bind-element` and `insert-element` build the same `Mutation/Op/BindElement` and optionally-bound `Mutation/Op/InsertElement` as the stateless routes.

Unlike the stateless mutation endpoints, these load the tree from storage, so the body has no `layout` field. They derive binding-scope diagnostics from the layout's own immutable `root_source`, so the body has no `rootSource` hint.

A fresh insert with a required `resolvedBy` reference and no compatible mapping or context backing can fail with `UnfilledRequiredInput` (400): the request has no `properties` field for its manual picker ID. A compatible default mapping supplies an alternative source and skips that Stored-only picker-input check. Otherwise assemble the element through draft edits before persisting. See [mapping checks](../../Diagnostics/README.md#mapping-checks) and [default mappings](../../Mapping/README.md#stored-mappings-and-rendering).

> **Concurrency:** `expectedHeadRevisionId` names the live revision the caller last saw. `LayoutRevisionService::edit()` holds the layout row lock that publishing also takes across token check, load and commit, so a second writer from the same state gets a `409`. Lock mechanism, draft target, and writes outside the revision service: [Mutation/docs/runners.md](../../Mutation/docs/runners.md#persistedlayoutmutator).

## Drafts

A draft is a named pointer into the layout's revision graph (`Layout/Revision/LayoutRevisionService`); a layout can have several at once.
`Api/ContentLayoutDraftController` manages them; every draft response carries the draft as `{id, name, baseRevisionId, headRevisionId, liveAtOpenRevisionId, createdAt, createdById, updatedAt}`.
`baseRevisionId` is the revision the draft was opened from, for clients only, and `liveAtOpenRevisionId` the revision live at that moment; they differ whenever `fromRevisionId` named a revision that was not live.
Comparing `liveAtOpenRevisionId` with the live revision is a hint only: the binding answer is the `409` on publish, because a system-scope write of the column moves live only at the next revision write.

| Route                                                    | Body                         | ACL                     | Response                  |
|----------------------------------------------------------|------------------------------|-------------------------|---------------------------|
| `GET /api/_action/content-system/layout/{layoutId}/drafts`           | —                            | `content_layout:read`   | `{drafts}`, newest first  |
| `GET /api/_action/content-system/layout/{layoutId}/drafts/{draftId}` | —                            | `content_layout:read`   | `{draft, layout}`         |
| `GET /api/_action/content-system/layout/{layoutId}/published-revisions` | —                         | `content_layout:read`   | `{revisions}`, most recently live first |
| `POST /api/_action/content-system/layout/{layoutId}/create-draft`    | `name?`, `fromRevisionId?`   | `content_layout:update` | `{draft}`                 |
| `POST /api/_action/content-system/layout/{layoutId}/discard-draft`   | `draftId`, `expectedHeadRevisionId`    | `content_layout:update` | `204`                     |
| `POST /api/_action/content-system/layout/{layoutId}/publish-draft`   | `draftId`, `expectedHeadRevisionId`    | `content_layout:update` | `204`                     |

Each `POST` binds its body to a request DTO (`ContentLayoutCreateDraftRequest`, `ContentLayoutDiscardDraftRequest`, `ContentLayoutPublishDraftRequest`) via `#[MapRequestPayload]`, so an unknown field is a `400` `UNKNOWN_REQUEST_FIELD` and a missing or wrongly typed field a `400`.
A `draftId`, `expectedHeadRevisionId` or `fromRevisionId` that is not a lower-case hex UUID is a `400` `INVALID_REVISION_ID` rather than a `404` or `409`.
Discarding a draft whose head is no longer `expectedHeadRevisionId` is a `409`, so a draft another client edited is not thrown away unseen.
A `name` is at most 255 characters and not blank; without one the draft is named `Draft`.
A new draft starts at the live revision, or at `fromRevisionId`, any revision compaction kept, for example to roll back.
`published-revisions` lists the revisions a rollback can start from as `{id, live, createdAt, createdById, publishedAt, publishedById, lastLiveAt}`.
Like the draft reads it takes no lock: `live` marks the revision the `layout` column holds, so after a system-scope write that no revision records yet, no entry is live until the next write adopts it.
Publishing writes the draft head to the live layout through the DAL, which enforces resolvability, and removes the draft.
Publishing is a `409` `LAYOUT_PUBLISH_CONFLICT` once a rollback happened since the draft was opened, or when the live revision changed and did not only move forward into the draft.
Another draft or a direct layout write that went live in the meantime therefore conflicts, and so does any rollback, even one back to the revision the draft was opened at.
A draft branched from another draft's head can be published after that draft,
unless the write gate changed that draft's head on publishing it, for example by seeding a type default added since the edit.
The client reopens a draft from the new live state or discards it; publishing never replaces a live state the draft has not seen.
Rejections: [persisted-mutation-errors.md](persisted-mutation-errors.md#draft-routes).

Every draft edit stores the full tree as a new revision, and every edit, publish, discard and live write then compacts the layout's history, see [revision-graph.md](../../docs/principles/revision-graph.md#compaction-bounds-the-history-to-the-latest-publications-and-the-open-drafts).
It keeps the live revision, the 20 most recently live publications and each open draft's base, head and live-at-open revision, and deletes every other.
Of consecutive live states no draft published, it also keeps the latest, unless it is older than the 20th of those publications.
Only publications count toward the 20, so layout writes that bypass publishing never push a publication out of the history.
A revision restored by a rollback counts from the rollback, not from its first publication.
A draft therefore holds only its head, and a published draft leaves only the published state.
Each surviving revision is re-parented onto its nearest surviving ancestor, so the publish rule above judges the same ancestry as before.
A `fromRevisionId` that compaction removed is a `404`.
Compaction runs under the layout row lock, so no job is needed and an untouched draft costs at most three revisions.

## Live writes

`Api/ContentLayoutWriteController` writes the `layout` column for API clients through `LayoutRevisionService::write()`.
It is the only route that accepts a caller-supplied tree: the field is `WriteProtected`, so the CRUD route and the Sync API reject a `layout` value and still write the other fields.
A row that creates a layout carries a non-empty `layout` and `name`, `version` and `rootSource` in `fields`, otherwise the write is a `400`.
A clone through the DAL keeps the tree, and its first write names the revision `live-revisions` reports for it.

| Route                                                    | Body   | ACL                     | Response                                |
|----------------------------------------------------------|--------|-------------------------|-----------------------------------------|
| `POST /api/_action/content-system/layout/live-revisions` | `ids`  | `content_layout:read`   | `{liveRevisionIds}`, keyed by layout id |
| `POST /api/_action/content-system/layout/write`          | `rows` | `content_layout:update` | `{liveRevisionIds}`, keyed by layout id |

`live-revisions` leaves out an id no layout has, so a client reads the live revisions of all layouts it loads in one request.

Each row is `{id, expectedHeadRevisionId, layout, fields?}`.
`expectedHeadRevisionId` is the live revision the row replaces, as `live-revisions` or the previous write answered it, or `null` to create the layout from `fields`.
`fields` carries the layout's own scalar columns, `name`, `version` and, on create, `rootSource`.
Any other key is a `400`, an association included, since it could write another layout's `layout` column past that layout's lock and token.
A layout named in more than one row is a `400` as well.
Every layout of the request is locked before anything is read, and all rows commit together: one stale token, one missing layout or one rejected tree writes nothing.
The written tree becomes the new live revision through the DAL write, which runs the full write gate, so a draft opened before the write can no longer be published.
A live revision that no draft published survives [compaction](../../docs/principles/revision-graph.md#compaction-bounds-the-history-to-the-latest-publications-and-the-open-drafts) only while it is live, a draft points at it, or it is the latest of its run of live writes and not older than the 20th most recently live publication.
Rejections: [persisted-mutation-errors.md](persisted-mutation-errors.md#write-route).

## Mutating a draft

A body with `draftId` edits that draft instead of the live layout.
The action applies the edit to the draft head and appends the result as one revision; the live layout is not written.
It delegates to `PersistedLayoutMutator::mutateDraft()`, which runs the stateless draft pipeline, consumer mirroring included, and admits the tree for well-formedness only, so only publishing enforces resolvability ([Mutation/docs/runners.md](../../Mutation/docs/runners.md#draft-target)).
Its `expectedHeadRevisionId` is the draft head revision id as last read.
The controller reads `draftId` and `expectedHeadRevisionId` into an `Api/MutationTarget`.
The response is the mutation response plus `draft`; the next mutation sends `draft.headRevisionId` as its `expectedHeadRevisionId`.

## Request

The layout is named in the path.
Every body carries the operation's fields (identical to the stateless endpoints, minus the shared envelope) plus `expectedHeadRevisionId`, and `draftId` to edit a draft.

| Field             | Required       | Notes                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
|-------------------|----------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `draftId`         | no             | The draft to mutate instead of the live layout. |
| `expectedHeadRevisionId`    | yes  | Optimistic-concurrency token: the live revision id as last read (`liveRevisionId`), or with `draftId` the draft head as last read (`draft.headRevisionId`). Missing is a `400` `FRAMEWORK__MISSING_REQUEST_PARAMETER`, not a lower-case hex UUID a `400` `INVALID_REVISION_ID`, stale a `409`, and nothing is written in any case. |
| operation fields  | per op         | `insert-element` (`ContentLayoutInsertRequest`): `type` (+ `parentElementId`, `slot`, `index`, `bindingSpecificationId`); `remove-element` (`ContentLayoutRemoveRequest`): `elementId`; `move-element` (`ContentLayoutMoveRequest`): `elementId` (+ `newParentId`, `newSlot`, `index`); `replace-element` (`ContentLayoutReplaceRequest`): `elementId`, `newType`; `duplicate-element` (`ContentLayoutDuplicateRequest`): `elementId` (+ `index`); `wrap-elements` (`ContentLayoutWrapElementsRequest`): `elementIds`, `containerType`, `slot`; `unwrap-element` (`ContentLayoutUnwrapRequest`): `containerElementId`; `attach-element` (`ContentLayoutAttachRequest`): `element` (a raw subtree, ids reminted) (+ `parentElementId`, `slot`, `index`); `bind-element` (`ContentLayoutBindRequest`): `elementId`, `bindingSpecificationId`; `map-property` (`ContentLayoutMapPropertyRequest`): `elementId`, `propertyKey`, `source`; `unmap-property` (`ContentLayoutUnmapPropertyRequest`): `elementId`, `propertyKey`; `update-element-properties` (`ContentLayoutUpdateElementPropertiesRequest`): `elementId` (+ `values`, `removeKeys`, at least one non-empty, per [mutation.md](mutation.md#request)); `translate-element` (`ContentLayoutTranslateElementRequest`): `elementId`, `values` (non-empty, per [mutation.md](mutation.md#request)). |

Example (`replace-element`):

```json
{
  "elementId": "block-uuid",
  "newType": "Sw:Content:Text",
  "expectedHeadRevisionId": "0190a8f0c3e47b6c9d2e1f3a4b5c6d7e"
}
```

## Response

`200 OK` with the same shape as the stateless endpoints ([mutation-response.md](mutation-response.md)), but the layout is now committed, plus `liveRevisionId`, the token of the next live mutation.
`layout` and `diagnostics` describe the tree the write stored, so a type default the write gate seeded is in the response. A `replace` that detaches the children of a slot the new type does not have commits the tree **without** them and returns them in `orphaned`. Static property values the new type cannot hold appear in `droppedProperties`. The caller re-places the children with an `attach-element` call. `diagnostics` reflects the layout's own immutable `root_source`, resolved once: the binding-scope violations are those for that single root source.

Default mappings initialize only explicit fresh scaffolds. Copied or detached authored subtrees attached through `attach-element` preserve their mapping/manual-selection state. Mapping actions use the stored root source; no request `rootSource` field is accepted.
