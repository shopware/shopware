# Layout copy, delete, assignments and default

The copy and the delete action are the Duplicate and the Delete action of the Layout overview of the Experience Studio.
The assignment action saves the products or categories that the merchant selects in the details of a template.
The default action makes a template the default of its kind, after the merchant confirms in the details of the template.
`Api/ContentLayoutManagementController` delegates to `Layout/Overview/LayoutCopier`, `Layout/Overview/LayoutDeleter`, `Layout/Overview/LayoutAssigner` and `Layout/Overview/LayoutDefaultChanger`.
See the [wire schema](../../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-management.json) for each field.

## Copy

`POST /api/_action/content-system/layout/{layoutId}/copy` takes no body and answers `{id, name, originalHasUnpublishedChanges}`.

```json
{
    "id": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c",
    "name": "Summer sale (Copy)",
    "originalHasUnpublishedChanges": true
}
```

The copy is a new `content_layout` with the live tree and the root source of the original, written through `LayoutRevisionService::write()` with the version `1.0.0`, so it has a live revision.
It has none of the changes of the drafts of the original, and `originalHasUnpublishedChanges` is `true` when a draft of the original has changes, by the rule of the overview status.
Nothing uses the copy: it has no assignment, no landing page and no label, and the drafts of the original stay as they are.

The name is the name of the original with ` (Copy)` at the end.
When a layout has that name already, in any case and any version, the suffix is ` (Copy 2)`, ` (Copy 3)` and so on.
When a different request takes the name while the copy runs, the copy takes the next number.
A name that would be longer than 255 characters is shortened before the suffix.

The route requires `content_layout:read` and `content_layout:create`.

## Delete

`DELETE /api/_action/content-system/layout/{layoutId}` takes no body and answers HTTP 204.
The optional query parameter `landingPageCount` is the number of landing pages the caller confirmed the delete of a page with, as `assignedCount` of the overview names it.
The delete then refuses with HTTP 409 when it would remove a different number, because a different user assigned the page to a landing page, or removed it from one, in the meantime.
Without the parameter, the delete does not check the number.
A deleted landing page leaves its `landing_page_content_layout` rows, because `landing_page_id` has no foreign key.
Such a row counts as no landing page, here and in `assignedCount`, and the delete removes it with the other rows of the layout.

The delete removes, all or nothing in one transaction:

- every `product_content_layout`, `category_content_layout` and `landing_page_content_layout` row of the layout, so the products and categories of a template fall back to the default of their kind;
- for a page, every landing page that shows it in at least one sales channel and has nothing else to show;
- every frame of the layout on the canvas of each workspace;
- the layout with its revisions, its drafts and its label rows.

A landing page that has something else to show stays: one of its `landing_page_content_layout` rows names a different layout, with or without a sales channel, or it has a Shopping Experiences layout in `cms_page_id`.
The delete removes only the rows of the page from it, so the sales channels of these rows then show the layout for all sales channels, or the Shopping Experiences layout, or nothing when the landing page has neither.
A landing page without its page has nothing to show, but this landing page still has something to show.
The `assignedCount` of the page in the overview counts the landing pages the delete deletes, and `keptLandingPageCount` the ones that stay, see [layout-overview.md](layout-overview.md#fields).

The assignment rows and the landing pages are deleted through the DAL, so the caches of the entities that showed the layout are invalidated.
The assignment rows and the landing pages are deleted in the system scope, after the privilege check below: the roles of the Experience Studio grant no `landing_page:delete`, because it would allow the delete of any landing page through the generic API.
The delete is narrow on purpose.
The assignments alone do not tell which landing pages belong to the page, because a user with `landing_page_content_layout:delete` and `:create` can let any landing page show only a page of their own.
So without `landing_page:delete`, the delete removes only the landing page that the overview created with the page, as `content_layout_landing_page` records it.
Each other landing page that the delete would remove needs the caller's `landing_page:delete`; without it, the delete answers HTTP 403 with `FRAMEWORK__MISSING_PRIVILEGE_ERROR` and changes nothing.
The frames are removed in the system scope: they belong to the layout, and a user who may delete layouts needs no privilege to change workspaces.

A template that is the default of its kind, for all sales channels or for one, is not deleted, because the products or categories without a layout of their own need it.
The delete and the route that makes a template the default lock the row of the layout first, and check only after the lock.
So the one that comes first wins: the delete of a template that just became the default answers HTTP 409, and the default of a template that was just deleted answers HTTP 404.
A default that a different route writes, for example the system settings of a sales channel, takes no lock.

The route requires `content_layout:delete`, and `LayoutDeleter` checks it before it writes.
The delete of a page also requires `landing_page:delete` when it removes a landing page that the overview did not create with the page, see above.
The assignments need no privilege of their own: they are deleted in the system scope, as part of the layout.
The roles of the Experience Studio give the deleter no privilege on assignments, because it would allow the change of any assignment through the generic API, and only the editor role changes assignments.

## Assignments

`POST /api/_action/content-system/layout/{layoutId}/assignments` takes the ids to assign and to unassign, and answers HTTP 204.

```json
{
    "assign": ["0188fa1b2c3d4e5f6a7b8c9d0e1f2a3d"],
    "unassign": ["0188fa1b2c3d4e5f6a7b8c9d0e1f2a3e"]
}
```

For a product template the ids are products, and for a category template they are categories.
Both lists are optional, each id is unique in its list, and an id is in at most one of them.
Each list has at most 500 ids, `LayoutOverviewQuery::MAX_IDS_PER_LIST`, as many as the Overview selects.

The action changes only the `product_content_layout` or `category_content_layout` rows without a sales channel, all or nothing in one transaction:

- an id to assign without such a row gets a new row with this template;
- an id to assign whose row names a different template changes to this template;
- an id to unassign loses its row when the row names this template, and keeps a row of a different template.

A row for a single sales channel stays, so a product or category keeps its template in that sales channel.
An id of a product or category that does not exist in the live version is skipped, because the table has no foreign key to the product or category.
The rows are written through the DAL, so the caches of the products and categories are invalidated.

The route requires `content_layout:read`.
Before it locks a product or category, `LayoutAssigner` rejects a caller who has none of the privileges the lists can need: `<entity>:create` or `<entity>:update` of the assignment entity for `assign`, and `<entity>:delete` for `unassign`.
So a user who can only view the Overview holds no lock on a live product or category.
Before it writes, `LayoutAssigner` checks `<entity>:create`, `<entity>:update` and `<entity>:delete` for each kind of change it makes, and names each missing one.

## Default

`POST /api/_action/content-system/layout/{layoutId}/default` takes no body and answers HTTP 204.

It writes the id of the template as the value of the default config key of its kind, `core.content_system.default_product_content_layout` or `core.content_system.default_category_content_layout`, without a sales channel.
So the template is the default for all sales channels, and the previous default is not the default any more.
A sales channel with a value of its own keeps it, and the action does not change it.
The value is written through `SystemConfigService`, so `ContentLayoutDefaultValidator` checks it and the caches of the default are invalidated.
The action does not count the products or categories without a template of their own, because a large shop can have millions of them.

`GET /api/_action/content-system/layout/{layoutId}/default` names the sales channels that keep their own default, so the Overview can tell the merchant before the change.

```json
{
    "keptDefaults": [
        {
            "salesChannelId": "98432def39fc4624b33213a56b8c944d",
            "salesChannelName": "Madame Pinsel B2B",
            "layoutId": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3f",
            "layoutName": "Product Detail B2B"
        }
    ]
}
```

It lists each sales channel whose own value names a different template of the same kind that exists, ordered by the name of the sales channel in the language of the request and then by its id.
It reads the sales channels in the system scope, so that it finds each sales channel that exists.
A caller without `sales_channel:read` gets `salesChannelName` as `null`, as the overview gives `null` for the names of `defaultSalesChannels`.

The `POST` route requires `content_layout:update`, `system_config:update` and `system_config:create`: a new default changes each product or category without a template of its own, so it needs the permission for the system settings.
The `GET` route requires `content_layout:read`.

## Errors

| Condition | Response |
| --- | --- |
| `layoutId` is not a 32-character lowercase hex id | HTTP 404, no route matches |
| No layout has the id | HTTP 404, `CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND` |
| The layout to delete is a default template, also when it became one while the delete ran | HTTP 409, `CONTENT_SYSTEM__LAYOUT_IS_DEFAULT` |
| The delete of a page would remove a different number of landing pages than `landingPageCount` | HTTP 409, `CONTENT_SYSTEM__LAYOUT_LANDING_PAGES_CHANGED` |
| `landingPageCount` is no whole number of at least 0 | HTTP 400 |
| The assignment body is not valid, for example an id is in both lists or a list has more than 500 ids | HTTP 400 |
| The layout to assign is no product or category template | HTTP 400, `CONTENT_SYSTEM__LAYOUT_NOT_ASSIGNABLE` |
| The layout to make the default is no product or category template | HTTP 400, `CONTENT_SYSTEM__LAYOUT_CANNOT_BE_DEFAULT` |
| Missing privilege | HTTP 403, `FRAMEWORK__MISSING_PRIVILEGE_ERROR` |

The table `content_layout` has a unique index on `name` and `version`.
Two copies of one layout at the same moment can pick the same name, and the second then fails with HTTP 500.
