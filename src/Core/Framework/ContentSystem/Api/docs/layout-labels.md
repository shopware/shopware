# Layout labels

The label actions manage the labels of the Layout overview of the Experience Studio: a name and a colour that merchants add to layouts.
`Api/ContentLayoutLabelController` binds `ContentLayoutLabelRequest`, `ContentLayoutLabelAssignRequest` and `ContentLayoutLabelUnassignRequest`, and delegates to `Layout/Label/LayoutLabelManager`.

All users share the labels.
They are not the `tag` entity that products, customers and orders have: the delete of a label of the Overview changes no product, customer or order.

## Routes

| Route | Body | Response |
| --- | --- | --- |
| `GET /api/_action/content-system/layout/label` | none | `{labels: [{id, name, color, itemCount}]}` |
| `POST /api/_action/content-system/layout/label` | `{name, color}` | `{id, name, color}` |
| `PATCH /api/_action/content-system/layout/label/{labelId}` | `{name, color}` | `{id, name, color}` |
| `DELETE /api/_action/content-system/layout/label/{labelId}` | none | HTTP 204 |
| `POST /api/_action/content-system/layout/label/assign` | `{layoutIds, labelId}` or `{layoutIds, label: {name, color}}` | `{label, created, assigned, notAssigned, notAssignedLayoutIds}` |
| `POST /api/_action/content-system/layout/label/unassign` | `{labelId, layoutIds}` | `{unassigned, notUnassigned, notUnassignedLayoutIds}` |

See the [wire schema](../../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-label.json) for each field.

```json
{
    "labels": [
        {
            "id": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3e",
            "name": "Legal",
            "color": "grey",
            "itemCount": 1
        }
    ]
}
```

## Fields

- `name` has at least one character that is not a space, and at most 255 characters without the spaces around it.
  It is stored without the spaces around it.
  No two labels have the same name: the unique index of `content_layout_label.name` compares in the binary collation `utf8mb4_bin`.
  So names that differ only in case or accents, such as `Sale`, `sale` and `Säle`, are three labels.
- `color` is one key of the fixed palette `LayoutLabelManager::COLORS`: `grey`, `orange`, `amber`, `yellow`, `green`, `teal`, `purple`, `pink` or `red`.
  The client maps a key to its colours.
- `PATCH` replaces the name and the colour, so its body carries both.
- The list is ordered by name, regardless of case and accents, and is not paged.
  `itemCount` is the number of layouts that have the label.
  The list does not name these layouts, so its size does not grow with the number of layouts.
  The overview route names the labels of each layout it lists in `labelIds`, see [layout-overview.md](layout-overview.md).

## Assign and unassign

`assign` adds one label to one or more layouts.
`layoutIds` names at most 500 layouts, `LayoutOverviewQuery::MAX_IDS_PER_LIST`, as many as the Overview selects, and so does the `layoutIds` of `unassign`.
The label is either `labelId`, a label that exists, or `label`, the name and the colour of a new label.
Exactly one of the two is set.
With `label`, the action creates the label when no label has the name, and `created` is `true`.
When a label has the name already, the action uses this label, which keeps its colour, and `created` is `false`.
The new label and its assignments commit in one transaction.

The assignment is not all or nothing for the layouts.
A layout that does not exist, for example because a different user deleted it, does not get the label: `notAssigned` counts these layouts and `notAssignedLayoutIds` names them.
Every other layout gets the label, and `assigned` counts them.
A layout that has the label already counts as a layout that got it.

`unassign` removes one label from one or more layouts and keeps the label.
`notUnassigned` counts the layouts that do not exist, and `unassigned` every other layout of the request.

## Storage

`content_layout_label` holds the labels, and `content_layout_label_mapping` one row for each layout that has a label.
No entity definition exposes the two tables, so only these routes read and write them.
Both foreign keys of the mapping cascade: the delete of a label removes it from all layouts, and the delete of a layout removes its labels.
A change of the labels of a layout does not change the layout itself, so its last edit and its status stay.

## Privileges

The list requires `content_layout:read`.
Every other route requires `content_layout:update`, the privilege of the editor role of the Experience Studio.

## Errors

| Condition | Response |
| --- | --- |
| A field fails its validation: a blank or too long `name`, a `color` that is not in the palette, an empty `layoutIds` or one with more than 500 ids, an id that is no id, `assign` with both or none of `labelId` and `label` | HTTP 400 |
| The body carries a field the route does not declare | HTTP 400, `CONTENT_SYSTEM__UNKNOWN_REQUEST_FIELD` |
| Missing privilege | HTTP 403, `FRAMEWORK__MISSING_PRIVILEGE_ERROR` |
| No label has the id of the request | HTTP 404, `CONTENT_SYSTEM__LAYOUT_LABEL_NOT_FOUND` |
| `POST` or `PATCH` with the name of another label | HTTP 409, `CONTENT_SYSTEM__LAYOUT_LABEL_NAME_NOT_UNIQUE` |
