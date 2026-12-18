# Layout create

The create action creates what the Layout overview of the Experience Studio creates: a product template, a category template, or a page with its landing page.
`Api/ContentLayoutCreateController` binds `ContentLayoutCreateRequest` and delegates to `Layout/Overview/LayoutCreator`.

## Request and response

`POST /api/_action/content-system/layout/create` takes `{name, kind, url?, salesChannelIds?}` and answers `{id, landingPageId}`.

```json
{
    "name": "Winter sale",
    "kind": "landing_page",
    "url": "winter-sale",
    "salesChannelIds": ["0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c"]
}
```

```json
{
    "id": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b",
    "landingPageId": "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3d"
}
```

See the [wire schema](../../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-create.json) for each field.

## Fields

- `name` has at least one character that is not a space, and at most 255 characters without the spaces around it.
  It is stored without the spaces around it, and the check for a layout with this name compares the name without them.
- `kind` is the root source of the new layout: `product`, `category` or `landing_page`.
- `url` and `salesChannelIds` belong to the kind `landing_page` only.
  There `url` is required and not blank, and `salesChannelIds` is required with at least one id and at most 500 ids.
  `url` has at most 255 characters without the spaces around it, and it is stored without them.
  A request of another kind that carries one of them is rejected.
- `landingPageId` is the id of the landing page of a page, and `null` for a template.

## What is created

The layout is created through `LayoutRevisionService::write()` with the version `1.0.0`, so it has a live revision.
The write gate admits no empty tree: the layout starts with one empty `Sw:Grid:Container` root.

A page also gets a `landing_page` that is inactive and has the `name` and the `url` in the system language, which every other language inherits, and the sales channels of the request.
One `landing_page_content_layout` row assigns the layout to this landing page for all sales channels.
A `content_layout_landing_page` row records the landing page as created with the page, so the delete of the page may remove it without `landing_page:delete`, see [layout-management.md](layout-management.md#delete).
The layout, the landing page, the assignment and this row commit in one transaction, so a failure of one leaves none of them.

## Privileges

The route requires `content_layout:create`.
The kind `landing_page` additionally requires `landing_page_content_layout:create`.
`LayoutCreator::createPage()` checks both before it writes, so a caller without the second can still create a template.

The landing page needs no privilege of its own: `LayoutCreator` creates it in the system scope, as part of its page, and always inactive.
The roles of the Experience Studio grant no `landing_page:create`, because it would allow any landing page through the generic API, also an active one with any URL.

## Errors

| Condition | Response |
| --- | --- |
| A field fails its validation: a blank or too long `name`, an unknown `kind`, a page without `url` or `salesChannelIds`, more than 500 `salesChannelIds`, a template with one of them | HTTP 400 |
| The body carries a field the route does not declare | HTTP 400, `CONTENT_SYSTEM__UNKNOWN_REQUEST_FIELD` |
| A sales channel of a page does not exist | HTTP 400, `FRAMEWORK__INVALID_FOREIGN_KEY_REFERENCE` |
| Missing privilege | HTTP 403, `FRAMEWORK__MISSING_PRIVILEGE_ERROR` |
| A layout has the `name` already, regardless of case and of its version, also when a different request created it while the create ran | HTTP 409, `CONTENT_SYSTEM__LAYOUT_NAME_NOT_UNIQUE` |

The table `content_layout` has a unique index on `name` and `version`, and every layout of this action has the version `1.0.0`.
`LayoutCreator` checks the name before it writes, so this index only rejects the second of two requests that create the same name at the same time, with HTTP 500.
