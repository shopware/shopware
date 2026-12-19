# Layout overview

The overview action lists one page of the stored layouts with what the Layout overview of the Experience Studio shows of each, and every workspace.
It requires `content_layout:read` and reads only.
`Api/ContentLayoutOverviewController` binds `Api/ContentLayoutOverviewRequest` and delegates to `Layout/Overview/LayoutOverviewLoader::loadPage()`.
The loader reads through the connection, and the SQL of `Layout/Overview/LayoutOverviewStatement` searches, filters, sorts and pages the layouts in the database.
The workspaces come from `Layout/Overview/LayoutOverviewWorkspaceLoader` in one more statement, and the labels of the listed layouts from one more.
Every value is computed for the request, and nothing is cached.

The kinds `product`, `category` and `landing_page` are a closed set that the core decides, named once in `Layout/Overview/LayoutOverviewKind`.
The views, the filter `kinds`, the sort by kind and the create action take them from there, and the tables and default config key of a kind come from its assignment definition in `Adapter/Entity/ContentLayoutAssignableIndex`.
A new assignment definition needs a kind there, and the words, the icon and the create flow of the kind in the Administration; a test fails until it has a kind.

## Request

`POST /api/_action/content-system/layout/overview` takes the page to list as a JSON body.
The body is required, and every field of it is optional: an empty JSON object `{}` lists the first page of the view `all`.

```json
{
    "view": "product",
    "term": "sale",
    "statuses": ["unpublished_changes"],
    "sort": "name",
    "direction": "asc",
    "page": 2,
    "limit": 25
}
```

| Field | Default | Meaning |
| --- | --- | --- |
| `view` | `all` | `all`, `product`, `category`, `landing_page` or `unused` |
| `workspaceId` | `null` | Lists the items in the workspace instead of the view |
| `labelId` | `null` | Lists the items with the label instead of the view, when no workspace is listed |
| `term` | `""` | Lists the items whose name contains the term, at most 255 characters |
| `kinds` | `[]` | Lists only the items of these kinds: `product`, `category` or `landing_page` |
| `statuses` | `[]` | Lists only the items of these statuses: `published` or `unpublished_changes` |
| `recent` | `false` | Lists only the items edited in the last 7 days |
| `unused` | `false` | Lists only the unused items |
| `inWorkspace` | `false` | Lists only the items in at least one workspace |
| `labelIds` | `[]` | Lists only the items with at least one of these labels |
| `sort` | `null` | Sorts by `name`, `kind`, `status`, `lastEdit` or `usage` |
| `direction` | `null` | `asc` or `desc` |
| `page` | `1` | The page to list, from 1 |
| `limit` | `25` | The number of items on a page, from 1 to 100 |
| `selectedId` | `null` | The item to answer as `selected` |
| `showSelected` | `false` | Lists the page that has `selectedId` instead of `page` |

## Listing

The database lists the page in a fixed number of statements, however many layouts, products and categories the shop has.

1. One statement counts the items of each view, the items of the list and the items the search finds.
2. One statement sorts the items the search finds, and answers the ids of the page with `LIMIT` and `OFFSET`.
3. With `selectedId`, one statement answers the position of the item in the list with `ROW_NUMBER()`.
4. One statement reads the items of the page, and the selected item, in full.

The usage, the status and the last edit of a layout are subqueries on indexed columns.
For the number of the Unused view, each request looks up whether each template has at least one assignment, which stops at the first one.
The sort by usage counts the assignments of each layout of the list, and every other request counts only those of the page.

- A workspace or a label lists its items of all kinds, and the view does not apply.
  A `workspaceId`, a `labelId` or an entry of `labelIds` that names no workspace or label is ignored, like the id of one that a user deleted.
  Each id is a lower-case hexadecimal UUID, and the route rejects an id of any other format, so a malformed id never lists the items without its filter.
- The filters combine: an item is listed when it matches each filter that is set.
  The filter `kinds` applies in every view; the Administration offers it only in the views `all` and `unused`.
- The search ignores the case and the spaces around the term.
- Without `sort`, the latest edit comes first, and in the view `unused` the oldest edit comes first.
  With `sort` and without `direction`, the direction is `asc`.
- The order of the kinds is `product`, `category`, `landing_page`, then the items without a kind.
  The order of the statuses is `published`, then `unpublished_changes`.
  An item without a usage comes first in the ascending order of the usage.
- Items that are equal in the sort field are ordered by name in both directions, in the order of the collation of `content_layout`.`name`.
  The numbers in names sort as text, so "Page 10" comes before "Page 2".
  Items with the same name keep the order of their ids.
- A `page` after the last page lists the last page, and `page` in the response names it.

## Response

The response has one page of `items`, and what the client needs around the page.

- `total` is the number of items that match the scope, the filters and the search.
- `totalWithoutSearch` is the same number without the search.
- `page` is the page that `items` lists.
- `selected` is the item `selectedId` names, on whatever page it is, and `null` when the list does not have it.
- `views` has the number of items of each view, counted over all items.
- `defaults` has the id of the default layout of the kinds `product` and `category` for all sales channels, and `null` for a kind without one.
- `workspaces` lists every workspace, ordered by name.

```json
{
    "items": [
        {
            "id": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b",
            "name": "Product Detail",
            "kind": "product",
            "status": "published",
            "lastEditedAt": "2026-12-10T09:30:00+00:00",
            "createdAt": "2026-06-22T10:00:00+00:00",
            "usage": 187,
            "assignedCount": 187,
            "keptLandingPageCount": 0,
            "unused": false,
            "default": true,
            "defaultSalesChannels": [],
            "workspaces": [
                {
                    "id": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3d",
                    "name": "Spring collection 2027",
                    "change": null
                }
            ],
            "labelIds": ["0188fa1b2c3d4e5f6a7b8c9d0e1f2a3e"]
        }
    ],
    "total": 1,
    "totalWithoutSearch": 4,
    "page": 1,
    "selected": null,
    "views": {
        "all": 12,
        "product": 3,
        "category": 2,
        "landing_page": 6,
        "unused": 2
    },
    "defaults": {
        "product": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b",
        "category": null
    },
    "workspaces": [
        {
            "id": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3d",
            "name": "Spring collection 2027",
            "itemCount": 4,
            "createdAt": "2026-12-01T08:00:00+00:00",
            "createdBy": {
                "id": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3e",
                "name": "Tobias Keller",
                "avatarUrl": "https://shop.example.com/media/4f/0a/avatar.jpg?ts=1764576000"
            }
        }
    ]
}
```

See the [wire schema](../../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-overview.json) for each field.

## Fields

- `kind` is the root source of the layout when it is `product`, `category` or `landing_page`, and `null` for every other root source.
- `status` is `unpublished_changes` when the head of at least one draft is not the revision the draft was opened from, and `published` otherwise.
  A draft without an edit does not count, and neither does a draft opened from an older revision to roll back.
  Each draft counts only the changes since the revision it was opened from.
  A draft that an API client opens from the head of a different draft therefore does not count the changes of that draft, also when that draft is discarded and they never went live.
  The other draft keeps counting its changes after they went live with the publish of this draft.
  The Administration opens no draft from the head of a different draft.
- `lastEditedAt` is the creation time of the newest revision of the layout.
  A draft edit and a live edit each store a revision; publishing a draft moves the live pointer onto the draft head and stores none.
  A layout that no write through `LayoutRevisionService` touched yet has no revision and dates from the last write of its row.
- `usage` is set for the kinds `product` and `category`, and `null` otherwise, see [Usage](#usage).
- `assignedCount` is the `usage` of a template, and the number of landing pages that show a page and that the delete of the page deletes.
  It is `0` for a layout without a kind.
- `keptLandingPageCount` is the number of landing pages that show a page in at least one sales channel and have something else to show: a different page, for all sales channels or in a single sales channel, or a Shopping Experiences layout.
  The delete of the page keeps them, see [layout-management.md](layout-management.md#delete).
  It is `0` for every other kind.
- `unused` is `true` for a template without assignments that the config names as a default for no sales channel.
  For the kind `landing_page` it is `true` when no active landing page is assigned to the layout.
  It is always `false` for a layout without a kind.
- `default` marks the layout the config key of its kind names for all sales channels.
- `defaultSalesChannels` lists the sales channels whose own config value names the layout, by name and then by id, and is empty when `default` is `true`.
- `workspaces` of an item lists the workspaces that have the layout on their canvas, by name.
- `labelIds` of an item lists the labels of the layout, in the order of the label list: by name.
  The label list of [layout-labels.md](layout-labels.md) names each label once, with the number of layouts that have it.

## Workspaces

A `content_workspace` stores the frames of its canvas and no drafts, see [workspaces.md](../../docs/workspaces.md).
A layout is in a workspace when at least one frame of the workspace names it.
The workspace list and the canvas of the editor therefore show the same layouts.

- `itemCount` is the number of stored layouts that the frames of the workspace name.
  A layout with several frames counts once.
  A frame whose layout does not exist any more counts for nothing.
- `createdBy` names the user who created the workspace, with the first and last name, or the username when the user has neither.
  It is `null` when no user created the workspace, or when that user does not exist any more.
- `createdBy.avatarUrl` is the absolute URL of the profile picture of that user, and `null` when the user has none.
- `change` of a workspace of an item is always `null`.
  A row of `content_layout_draft` names no workspace, so nothing stored tells what a workspace does to a layout.
  The `status` of the item counts every draft of the layout, whatever opened it.
- A workspace has no description.

## Privileges

The route requires only `content_layout:read`.
A caller without `content_workspace:read` gets an empty `workspaces` list, and each item has an empty `workspaces` list.
A caller without `user:read` gets `createdBy` as `null` for each workspace.
A caller without `media:read` gets `createdBy.avatarUrl` as `null`.
A caller without `sales_channel:read` gets `name` as `null` for each entry of `defaultSalesChannels`.
The ids stay, so such a caller still sees where a layout is the default.
The route does not reject such a caller: a client that only lists layouts needs no workspace privilege.
A caller without `product:read` or `category:read` still gets the `usage` and the `assignedCount` of each template.
They are numbers of assignments, and the response names no product or category, whatever the privileges.

## Usage

The usage of a template is the number of distinct entities with a row in the assignment table of its kind that names the layout.
A row for all sales channels and a row for one sales channel count alike.
An entity assigned to different layouts in different sales channels counts once for each of them.
Inactive products and categories count, and only entities of the live version count.
A variant counts when it has a row of its own; a variant that inherits the layout of its parent product does not count.

The usage does not count the entities that fall back to a default because they have no row of their own.
A default can be the layout of millions of products, and counting them would read every product for each request.
Instead, `default` and `defaultSalesChannels` mark a default, and a default is never unused.
A `system_config` row of a sales channel replaces the row for all sales channels in that sales channel, also when it names no layout.
Only the rows of sales channels that exist count.

## Errors

| Condition | Response |
| --- | --- |
| A field fails its validation: an unknown `view`, kind, status, sort field or direction, a `term` longer than 255 characters, a `page` below 1, a `limit` outside 1 to 100, a `workspaceId`, `labelId`, entry of `labelIds` or `selectedId` that is not a lower-case hexadecimal UUID | HTTP 400 |
| The body carries a field the route does not declare | HTTP 400, `CONTENT_SYSTEM__UNKNOWN_REQUEST_FIELD` |
| Missing privilege | HTTP 403, `FRAMEWORK__MISSING_PRIVILEGE_ERROR` |
