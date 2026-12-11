# CMS Layout Migration

Rebuilds a layout of the old CMS as a new, unsaved Experience Studio content layout.
It lives in the old CMS namespace and is removed together with the old CMS.

In Experience Studio, the dialog that creates a layout has a tab to start from a Shopping Experiences layout instead of a blank one.
Starting requests `GET /api/_action/cms/page/{cmsPageId}/content-layout`, which answers the layout's name, root source and tree without saving anything.
The editor opens that tree as a new layout, so its preview shows the migrated elements, and saving it makes the author complete whatever the save still requires.
The name is the page's, with a counter like `Listing (2)` when a layout already uses it.

## What becomes what

| Old CMS | Content system |
|---|---|
| Page | Layout; the page type picks the root source (`product_detail` → `product`, `product_list` and `page` → `category`, `landingpage` → `landing_page`) |
| Section | `Sw:Grid:Container`; a sidebar section becomes a two-column grid |
| Block | `Sw:Grid:Container` that places the block's slots in one row, left to right, and stacks them on mobile |
| Slot element | The elements its [element mapping](#element-mappings) names |

Only what the database holds carries over: grid placement, backgrounds and visibility.
Margins, paddings, CSS classes and the column widths of the old block templates do not, so every column of a block is equally wide.
An element without a mapping becomes a placeholder text, and so does an element the editor could not open.
An element that only needs a value before saving, for example an image without media, stays for the author to complete.

## Mapping files

One YAML file per old element type, named after the type: `Resources/cms-migration/<element-type>.yaml`.

Core ships its mappings in [`Resources/cms-migration/`](Resources/cms-migration).
A bundle or plugin ships its own in the same directory relative to its root, and so does an app.
A plugin or app mapping replaces a core mapping of the same element type.
Like content-system presets and types, app mappings are stored in `app_cms_migration_mapping` on app install and update, and read from there outside the dev environment.

Every file is validated before use.
A mistake fails the migration with the file and the position of the mistake.

## Element mappings

An element mapping lists the nodes the old element becomes.
A node has the shape of a [layout preset](../../../Framework/ContentSystem/docs/extending.md) node: `component`, `properties`, `slots`, `style`, `acceptsContext`.

```yaml
# image.yaml
layout:
  - component: Sw:Media:Image
    properties:
      mediaId: { config: media, mapTo: media }
```

Several nodes, or nested ones, split one old element into several elements, see [`product-description-reviews.yaml`](Resources/cms-migration/product-description-reviews.yaml).
A `preset` node inserts a [layout preset](../../../Framework/ContentSystem/docs/extending.md) such as `- preset: Sw:BuyBox`; reuse a preset instead of copying its elements.
An empty `layout: []` drops the element.
Only what a mapping reads carries over: an old config key no mapping names is dropped.

## Property values

A property value is either written as is, or read from the old element's config:

```yaml
properties:
  showMagnifier: true                                 # written as is
  title: { config: title }                            # read from the old config key "title"
  mediaIds: { config: sliderItems.*.mediaId }         # the mediaId of every entry of "sliderItems"
```

`config` starts with the old config key and may continue into its value, separated by dots.
`*` stands for every entry of a list, read the same way as the media usage paths (`CmsConfigPath`).

A read value can be adjusted, applied in this order:

| Key | Effect | Example |
|---|---|---|
| `map` | Replaces an old value by a new one | `{ config: navigationArrows, map: { none: false } }` |
| `default` | Is used when the old value is empty | `{ config: title, default: "Products" }` |

An empty old value leaves the property out, so the element type's default applies.
A translatable property collects the value of every language.

`block: sectionPosition` reads where the old block sits instead, `main` or `sidebar`, and takes `map` and `default` as well:

```yaml
displayType: { block: sectionPosition, map: { main: inline, sidebar: vertical } }
```

### Mapped values

An old config value with `source: mapped`, such as `category.media`, stays a data mapping:

- On a text property it becomes an inline token, `{{map:category.name}}`.
  `mappedFormat: "<h1>%s</h1>"` wraps the token.
- On any other property it becomes a data mapping of that property.
  `mapTo` names the property to map when the value is read into another one, such as a media id read into `mediaId` that maps to `media`.

A source the layout's root source does not offer is reported as dropped.
