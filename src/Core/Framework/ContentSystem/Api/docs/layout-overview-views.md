# Layout overview saved views

A saved view of the Layout overview of the Experience Studio has a name and the state it restores: the view it starts from, the filters, the sort order and the columns.
It is personal or shared.
Only the user who created a personal view reads it, and every user reads a shared view.
Only the user who created a view renames, shares or deletes it.
Only a user who can change layouts shares a view.
`Api/ContentLayoutOverviewViewController` binds `ContentLayoutOverviewViewRequest` and `ContentLayoutOverviewViewUpdateRequest`, and delegates to `Layout/Overview/LayoutOverviewViewStore`.

## Routes

| Route | What it does |
| --- | --- |
| `GET /api/_action/content-system/layout/overview-view` | Lists the own and the shared views as `{views}`, ordered by name and not paged |
| `POST /api/_action/content-system/layout/overview-view` | Saves a view from `{name, shared?, state}` and answers the view |
| `PATCH /api/_action/content-system/layout/overview-view/{viewId}` | Changes the fields of `{name?, shared?, state?}` the body carries and answers the view |
| `DELETE /api/_action/content-system/layout/overview-view/{viewId}` | Deletes the view and answers HTTP 204 |

A view has this shape in every response:

```json
{
    "id": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b",
    "name": "Offline pages",
    "shared": false,
    "isOwner": true,
    "state": {
        "baseView": "all",
        "filter": {
            "kinds": ["landing_page"],
            "statuses": [],
            "recent": false,
            "unused": true
        },
        "sort": {"field": "name", "direction": "asc"},
        "columns": ["status", "lastEdit", "usage", "kind", "created"]
    },
    "createdAt": "2026-12-10T09:30:00+00:00",
    "updatedAt": null
}
```

See the [wire schema](../../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-overview-view.json) for each field.

## Fields

- `name` has at least one character that is not a space, and at most 255 characters, the spaces around it included.
  It is stored as sent.
- `shared` is `false` when the create request leaves it out.
  `true` on a create, or on an update of a personal view, requires `content_layout:update`, see [Privileges](#privileges).
- `isOwner` is `true` when the user of the request created the view.
  The server computes it from the user of the request, and no request can set the owner.
- `state` is stored with the values as sent and replaced as a whole by an update.
  The keys of its objects can come back in a different order, because a JSON column of MySQL stores them in an order of its own.
  The server checks its shape and does not know the views, kinds, statuses, sort fields and columns of the Overview.
  `baseView` and each entry of `kinds`, `statuses` and `columns` is a text of 1 to 64 characters.
  `filter` carries `kinds`, `statuses`, `recent` and `unused`, and may carry more filters, which are stored as sent.
  `sort` is `null` or `{field, direction}` with the direction `asc` or `desc`.
  `sort` and `columns` are `null` while the view keeps the sort order and the columns the Overview starts with.
  The choice between grid and table is no part of the state.
- A field of an update that is left out or `null` keeps its value.
- `updatedAt` is `null` until the first update that changes a field.

## Limit

A user saves at most 50 views, `LayoutOverviewViewStore::MAX_VIEWS_PER_USER`, personal and shared ones together.
The list is not paged, and it has the own views of the user and the shared views of all users.
So the limit bounds only the own part of the list.
The shared part grows with each user who can change layouts, because only these users share a view.
A view more is rejected with HTTP 409, and nothing is saved.
The user deletes a view to save a new one.
The store locks the row of the user while it counts the views and saves the new one, so two requests of the same user at once cannot both save the last view.

## Ownership

The owner of a view is the user of the request that created it.
`LayoutOverviewViewStore` names this user in the condition of each statement that changes or deletes a view.
A shared view of another user is rejected with HTTP 403.
A personal view of another user is answered like a view that does not exist, so no user learns of the personal views of others.

A request that is not made by a user, for example with an integration, lists only the shared views and can save, change or delete none.

The table `content_layout_overview_view` is no DAL entity.
The generic entity routes know no owner: they would list the personal views of every user and let every user change them.
The foreign key on the user deletes the views with their user, because a view without an owner could be changed and deleted by nobody.

## Privileges

Each route requires only `content_layout:read`.
A saved view changes no layout: it stores how a user reads the Overview.
So a user who can only view the Experience Studio can save, rename, change and delete views of their own.

Sharing a view also requires `content_layout:update`, the privilege of the editor role of the Experience Studio, because every user reads a shared view.
A create with `shared: true`, or an update with `shared: true` of a personal view, by a user without it is rejected with HTTP 403, and nothing is saved.
A view that is shared already needs no such privilege for an update: its owner still renames it, changes it and makes it personal after they lost the privilege.
An update with `shared: true` of such a view keeps it shared.

## Errors

| Condition | Response |
| --- | --- |
| A field fails its validation: a blank or too long `name`, a `state` that has not the shape above, a list of the `state` with more than 50 entries, a `state` of more than 16384 bytes or 10 levels of JSON, a number of the `state` that JSON cannot encode | HTTP 400 |
| The body carries a field the route does not declare | HTTP 400, `CONTENT_SYSTEM__UNKNOWN_REQUEST_FIELD` |
| Missing privilege | HTTP 403, `FRAMEWORK__MISSING_PRIVILEGE_ERROR` |
| A view is saved by a request that is not made by a user | HTTP 403, `CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_REQUIRES_USER` |
| A shared view is changed or deleted by a user who did not create it | HTTP 403, `CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_NOT_OWNED` |
| The view does not exist, or it is the personal view of another user | HTTP 404, `CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_NOT_FOUND` |
| A view is shared, or a personal view made shared, by a user without `content_layout:update` | HTTP 403, `CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED` |
| The user saved 50 views already | HTTP 409, `CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_LIMIT_REACHED` |

The five `CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_*` codes are raised by `ContentSystemException`.
