# Layout overview

The overview action lists every stored layout with what the Layout overview of the Experience Studio shows of it.
It requires `content_layout:read`, reads only, and takes no parameters.
`Api/ContentLayoutOverviewController` delegates to `Layout/Overview/LayoutOverviewLoader`, which reads through the connection.
Every value is computed for the request, and nothing is cached.

## Request and response

`GET /api/_action/content-system/layout/overview` answers `{items}` with one item per `content_layout` row, ordered by name and not paged.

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
            "assignedCount": 7,
            "unused": false,
            "default": true,
            "defaultSalesChannels": []
        }
    ]
}
```

See the [wire schema](../../../Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-overview.json) for each field.

## Fields

- `kind` is the root source of the layout when it is `product`, `category` or `landing_page`, and `null` for every other root source.
- `status` is `unpublished_changes` when the head of at least one draft is not the revision the draft was opened from, and `published` otherwise.
  A draft without an edit does not count, and neither does a draft opened from an older revision to roll back.
- `lastEditedAt` is the creation time of the newest revision of the layout.
  A draft edit and a live edit each store a revision; publishing a draft moves the live pointer onto the draft head and stores none.
  A layout that no write through `LayoutRevisionService` touched yet has no revision and dates from the last write of its row.
- `usage` is set for the kinds `product` and `category`, and `null` otherwise.
- `assignedCount` is the number of distinct entities with a row in the assignment table of the kind that names the layout.
- `unused` is `usage === 0` for a template.
  For the kind `landing_page` it is `true` when no active landing page is assigned to the layout.
  It is always `false` for a layout without a kind.
- `default` marks the layout the config key of its kind names for all sales channels.
- `defaultSalesChannels` lists the sales channels whose own config value names the layout, by name, and is empty when `default` is `true`.

## Usage

`Layout/Overview/LayoutUsageCalculator` applies the order of `Adapter/FactoryHelper/EntityLayoutContextFactory::resolveLayoutId()` to every entity in every sales channel.
The order is: the assignment of the entity for the sales channel, its assignment for all sales channels, the same two of its parent, then the default.
A `system_config` row of a sales channel replaces the row for all sales channels in that sales channel, also when it names no layout.
The usage of a layout is the number of entities that resolve to it in at least one sales channel.
An entity that resolves to different layouts in different sales channels counts once for each of them.
Every sales channel counts, whatever its type and whether the entity is visible in it.
Inactive products and categories count.
A variant resolves on its own, as the storefront resolves it, but counts with its parent product: a product and its variants are one entity.
Only entities of the live version count.

## Errors

| Condition | Response |
| --- | --- |
| Missing privilege | HTTP 403, `FRAMEWORK__MISSING_PRIVILEGE_ERROR` |
