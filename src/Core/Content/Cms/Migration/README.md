# CMS Layout Migration

Rebuilds a layout of the old CMS as an Experience Studio content layout and saves it.
It lives in the old CMS namespace and is removed together with the old CMS.

```bash
bin/console cms:page:migrate-to-content-system [<cmsPageId>] [--dry-run]
```

Without an id, the command lists the CMS pages to choose from.

The command prints a note for everything it dropped or replaced.
`--dry-run` prints the migrated elements instead of saving them.

## What becomes what

| Old CMS | Content system |
|---|---|
| Page | Layout; the page type picks the root source (`product_detail` → `product`, `product_list` and `page` → `category`, `landingpage` → `landing_page`) |
| Section | `Sw:Grid:Container`; a sidebar section becomes a two-column grid |
| Block | `Sw:Grid:Container` whose grid places the block's slots, see [block mappings](#block-mappings) |
| Slot element | The elements its [element mapping](#element-mappings) names |

Only grid placement, backgrounds and visibility carry over; margins, paddings and CSS classes do not.
An element without a mapping becomes a placeholder text.
So does an element the content system would reject, for example an image without media.
The saved layout therefore always renders.

## Mapping files

One YAML file per old type, named after the type:

```
Resources/cms-migration/
├── elements/<element-type>.yaml
└── blocks/<block-type>.yaml
```

Core ships its mappings in [`Resources/cms-migration/`](Resources/cms-migration).
A bundle or plugin ships its own in the same directory relative to its root, and so does an app.
A plugin or app mapping replaces a core mapping of the same type.
Like content-system presets and types, app mappings are stored in `app_cms_migration_mapping` on app install and update, and read from there outside the dev environment.
Apps cannot add CMS elements, but they can add CMS blocks, so an app ships block mappings for its own blocks.

Every file is validated before use.
A mistake fails the migration with the file and the position of the mistake.

## Element mappings

An element mapping lists the nodes the old element becomes.
A node has the shape of a [layout preset](../../../Framework/ContentSystem/docs/extending.md) node: `component`, `properties`, `slots`, `style`, `acceptsContext`.

```yaml
# elements/image.yaml
layout:
  - component: Sw:Media:Image
    properties:
      mediaId: { config: media, mapTo: media }
```

Several nodes, or nested ones, split one old element into several elements, see [`product-description-reviews.yaml`](Resources/cms-migration/elements/product-description-reviews.yaml).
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

## Block mappings

A block without a mapping places its slots in one row, ordered `left`, `center`, `right`, and stacks them below `md`.
A block mapping either places the slots in a grid or rebuilds the block with its own layout.

**Grid:** the areas name the old slots.

```yaml
# blocks/image-simple-grid.yaml
gridLayout:
  lg:
    columns: [{ type: auto }, { type: auto }]
    areas: [[left-top, right], [left-bottom, right]]
  sm:
    columns: [{ type: auto }]
    areas: [[left-top]]
```

**Layout:** a `slot` node places the migrated elements of an old slot.
A property reads another slot's config with `slot`, which joins several old elements into one new element.

```yaml
# blocks/image-text-row.yaml
layout:
  - component: Sw:Grid:Container
    slots:
      content:
        - slot: left-image
        - component: Sw:Content:Text
          properties:
            text: { slot: left-text, config: content }
```

A slot the layout neither places nor reads is appended and reported.
