# Persisted Mutation Errors

The failure conditions specific to the persisted mutation actions ([persisted-mutation.md](persisted-mutation.md)).

In addition to the structural `400`s of the stateless endpoints (`mutationTargetNotFound`, `mutationCycle`, `mutationSlotRequired`, `mutationInvalidWrapTargets`, `mutationItemBindingDetached`, `mutationUnknownType`, `mutationPropertyUnknown`, `mutationPropertyConflict`, `mutationPropertyValueRejected`, `mutationPropertyLanguageKeyInvalid`, `mutationPropertyNotTranslatable`, `bindingSpecificationNotFound`, `bindingTypeMismatch`, `bindingRootSourceNotScoped`, `#[MapRequestPayload]` validation):

`mutationPropertyLanguageKeyInvalid` fires inside the operation, ahead of the DAL constraint pass, so it reports the first offending map key only. The per-key enumeration `PropertyTypeConformanceValidator` produces on a direct entity write does not apply on this route.

| Condition                                                                         | HTTP | Factory / source                                                                                                                            |
|-----------------------------------------------------------------------------------|------|---------------------------------------------------------------------------------------------------------------------------------------------|
| The caller lacks a privilege the route declares: `content_layout:update`, or `content_layout:read` and `content_layout:translate` on `translate-element` | 403 | `MissingPrivilegeException` from `AclAnnotationValidator`, before the controller runs |
| `{layoutId}` names no stored layout                                               | 404  | `contentLayoutNotFound`                                                                                                                     |
| Without `draftId`: `expectedHeadRevisionId` is no longer the live revision          | 409  | `layoutVersionConflict` (no write)                                                                                                          |
| `draftId` names no draft of the layout                                            | 404  | `contentLayoutDraftNotFound`                                                                                                                |
| With `draftId`: `expectedHeadRevisionId` is no longer the draft head                        | 409  | `layoutVersionConflict` (nothing appended)                                                                                                  |
| `expectedHeadRevisionId` is missing                                               | 400  | `RoutingException::missingRequestParameter` (no write)                                                                                      |
| `draftId` or `expectedHeadRevisionId` is not a lower-case hex UUID                | 400  | `invalidRevisionId` (no write)                                                                                                              |
| `insert-element`, `replace-element` or `attach-element` on a type whose default binding specification set holds more than one (only reachable via a database row created outside the app lifecycle) | 409 | `bindingSpecificationDefaultAmbiguous` (thrown before the repository write, so nothing is persisted)                                       |
| A binding specification the edit applies carries a `!scoped` config value, for a key the edit writes, with no entry for the persisted layout's root source ([full condition](mutation-errors.md)) | 400 | `bindingRootSourceNotScoped` (thrown before the repository write, so nothing is persisted) |
| `translate-element`: the caller lacks the operation's declared write privilege `content_layout:translate` | 403 | `missingPrivileges` (`MissingPrivilegeException`, checked by `PersistedLayoutMutator::mutate()` and `mutateDraft()` before the layout is loaded, so it wins over the mutator's `404`/`409`/`400` and nothing is read or written; a missing or malformed token is rejected by the controller first) |
| Without `draftId`: the committed edit breaks resolvability for a bound source, or is not well-formed | 400  | `ContentLayoutWriteValidator` rejects the `content_layout` write (`WriteException`); the binding-scope violations are in the error payload |
| With `draftId`: the mutated tree is not well-formed (resolvability is not checked until publish) | 400  | `WriteConstraintViolationException` with the codes and pointers a layout write gives the same tree; nothing is appended |
| Collective validation fails or a per-file/per-row load step raises the matching `*_LOAD_FAILED` code for an element-type, style-option, or binding registry | 500 | The corresponding `ELEMENT_TYPE_LOAD_FAILED`, `STYLE_OPTION_LOAD_FAILED`, or `BINDING_SPECIFICATION_LOAD_FAILED` error propagates instead of being relabelled as an invalid layout write |

Detached content (`orphaned`), dropped wiring (`droppedWiring`), and dropped property values (`droppedProperties`) are **left out of the commit and reported**. The stored tree omits them and the response returns them. The caller therefore re-places subtrees with `attach-element`, re-wires the keys, or re-applies the values. See [The module drops nothing silently and reports every loss](../../docs/principles/failure-and-loss.md#the-module-drops-nothing-silently-and-reports-every-loss).

Runtime definition failures also include invalid filenames and binding canonicalization/type errors (500 with their specific codes). Preset-loading operations additionally expose preset load and validation errors. See [definition-load errors](../../docs/definition-load-errors.md) for the code/status mapping and app-install distinction.

## Draft routes

The rejections of the draft routes of `ContentLayoutDraftController` ([persisted-mutation.md](persisted-mutation.md#drafts)):

| Condition                                                                         | HTTP | Factory / source                                    |
|-----------------------------------------------------------------------------------|------|-----------------------------------------------------|
| The caller lacks the privilege the route declares: `content_layout:read` on the reads, `content_layout:update` on the `POST` routes | 403 | `MissingPrivilegeException` from `AclAnnotationValidator` |
| `{layoutId}` names no stored layout                                               | 404  | `contentLayoutNotFound`                             |
| A body field the route does not declare                                           | 400  | `unknownRequestField`                               |
| A missing or wrongly typed body field, or a blank or over-long `name`             | 400  | `#[MapRequestPayload]` validation                   |
| `draftId`, `expectedHeadRevisionId` or `fromRevisionId` is not a lower-case hex UUID | 400 | `invalidRevisionId`                               |
| `discard-draft` or `publish-draft` without `draftId` or `expectedHeadRevisionId`  | 400  | `RoutingException::missingRequestParameter`         |
| `draftId` names no draft of the layout                                            | 404  | `contentLayoutDraftNotFound`                        |
| `discard-draft`: `expectedHeadRevisionId` is no longer the draft head             | 409  | `layoutVersionConflict` (the draft stays)           |
| `create-draft`: `fromRevisionId` names no kept revision of the layout             | 404  | `contentLayoutRevisionNotFound`                     |
| `publish-draft`: `expectedHeadRevisionId` is no longer the draft head                       | 409  | `layoutVersionConflict` (nothing written)           |
| `publish-draft`: live moved back, or to a revision the draft does not contain     | 409  | `layoutPublishConflict` (nothing written)           |
| `publish-draft`: the draft head breaks resolvability for a bound source           | 400  | `ContentLayoutWriteValidator` rejects the `content_layout` write (`WriteException`); the draft stays |

## Write route

The rejections of the write route of `ContentLayoutWriteController` ([persisted-mutation.md](persisted-mutation.md#live-writes)):

| Condition                                                                         | HTTP | Factory / source                                    |
|-----------------------------------------------------------------------------------|------|-----------------------------------------------------|
| The caller lacks `content_layout:update`, or `content_layout:read` on `live-revisions`, or a create privilege a creating row needs, such as `content_layout:create` | 403 | `MissingPrivilegeException` from `AclAnnotationValidator` or the DAL write |
| A body field the route does not declare, on `write` or `live-revisions` | 400 | `unknownRequestField` |
| A missing field, a row key the route does not declare, an `id` that is not a lower-case hex UUID, an `expectedHeadRevisionId` that is neither `null` nor a lower-case hex UUID, or a `fields` key other than `name`, `version` and `rootSource` | 400 | `#[MapRequestPayload]` validation |
| A layout named in more than one row                                              | 400  | `#[MapRequestPayload]` validation (`Assert\Unique` on `id`) |
| `live-revisions`: an empty `ids`, or an entry that is null or not a lower-case hex UUID | 400 | `#[MapRequestPayload]` validation |
| A row's `layout` the codec cannot decode                                          | 400  | `layoutWriteRejection`, pointing at `/{row}/layout` |
| `expectedHeadRevisionId` is no longer the live revision, or `null` for an existing layout | 409  | `layoutVersionConflict` (nothing written)           |
| `expectedHeadRevisionId` names a revision of a layout that does not exist         | 404  | `contentLayoutNotFound`                             |
| A tree or field the `content_layout` write rejects                                | 400  | `WriteException` of the DAL write (nothing written) |
