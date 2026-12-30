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
| Block | `Sw:Grid:Container` holding the layout preset `cms-block-<block type>`, such as `Sw:CmsBlockImageTextRow` for `image-text-row`, with the migrated slots filled in; without such a preset, the container places the slots in one row, left to right, and stacks them on mobile |
| Slot element | The elements its [element mapping](#element-mappings) names |

Only what the database holds carries over: grid placement, backgrounds and visibility.
Margins, paddings, CSS classes and the column widths of the old block templates do not.

Some old blocks are more than equal columns, for example an image above a text.
Such a block is rebuilt from a layout preset named like its storefront template: `cms-block-image-text-row.yaml` for the block `image-text-row`.
The `cms-block-` prefix keeps a block from picking up an unrelated preset, such as `image-slider.yaml` for the block `image-slider`.

The old elements are put into the preset by their component, in their order in the block.
Each one takes the first element of the same component in the preset that is still empty, no matter how deeply it is nested.
For example, a block with an image, a text and another image fills the preset's first image, its first text and its second image.

- When an old element finds no matching element left in the preset, the preset is not used and the block is migrated without it, as equal columns.
- An old element that became a container only takes a preset container with the same child components, such as the buy box of `cms-block-gallery-buybox`.
  It never replaces the preset's outer frame.
- A preset element that no old element fills keeps its filler content.

When an old element replaces a preset element, the old values win:

- A property the old element never set keeps the preset's value, such as a filler text.
- A text the author emptied stays empty.
- A text set in only one language replaces the filler in all languages.
- A preset data mapping is dropped when the old element has its own value, so a gallery keeps its own images instead of the product's media.

A plugin or app can ship a preset for its own block under its own prefix: `Resources/content-system/presets/cms-block-acme-teaser.yaml` for the block `acme-teaser`.
A preset name takes lowercase letters and digits separated by dashes only, so a block type like `AcmeTeaser` or `acme_teaser` looks for the preset `cms-block-acme-teaser.yaml`.
A core preset of the same name always wins.
Otherwise, as the database does not record who shipped a block, its storefront template `storefront/block/cms-block-<type>.html.twig` tells it: the extensions that have the template are asked in the order of the template namespace hierarchy, and the first that ships a preset of the block's name provides it, so a theme that restyles a plugin's block without a preset of its own leaves the plugin's preset in place.
The migration runs in an Admin API request, which knows no sales channel and therefore no theme inheritance; the hierarchy then lists every active plugin and theme in plugin order.
So when several extensions ship the template and a preset for the same block, the first of them in that order wins, not necessarily the theme a sales channel uses.
A block without such a template, for example without the storefront, only gets a core preset.
An app names the preset after the type the old CMS stores for its block:

| App block | Stored type | Preset file |
|---|---|---|
| From `Resources/cms.xml`, named `acme-teaser` | `acme-teaser-component` | `cms-block-acme-teaser-component.yaml` |
| From the Admin Extension SDK, named `acme-teaser` | `app-renderer`, with the name in `customFields.appBlockName` | `cms-block-acme-teaser.yaml` |

An Admin Extension SDK block records no app, and the storefront renders it through its app renderer template `cms-block-app-renderer.html.twig`, which shows the Twig block `block_app_renderer_<app block name>` with dashes as underscores.
The first extension whose override of that template defines this Twig block ships the block, so its preset is used; the override is only parsed, not rendered.
Without such an override the storefront shows the block in its default layout, and so does the migration, without a preset; a core preset of the same name never applies.
The slots of an Admin Extension SDK block, named like `text-0` and `image-1` after the order the app declared them in, are filled in that order.
An element without a mapping makes the migration of the whole page fail, naming the element type, so a mapping for it has to be added first; a mapping that names an element type or preset that is not registered fails the same way.
Saving the layout in the editor validates it, so an element that still needs a value, for example an image without media, has to be completed first.

## Mapping files

One YAML file per old element type, named after the type: `Resources/cms-migration/<element-type>.yaml`.

Core ships its mappings in [`Resources/cms-migration/`](Resources/cms-migration):

| Old element | Content system |
|---|---|
| `text`, `html`, `product-name`, `category-name` | `Sw:Content:Text` |
| `image` | `Sw:Media:Image` |
| `image-gallery`, `image-slider` | `Sw:Media:Gallery` |
| `video` | `Sw:Media:Video` |
| `youtube-video` | `Sw:Media:Youtube` |
| `vimeo-video` | `Sw:Media:Vimeo` |
| `product-box` | `Sw:Product:Card` |
| `product-slider` | `Sw:Product:Slider` |
| `product-listing` | `Sw:Product:Listing` |
| `sidebar-filter` | `Sw:Filter:Panel` |
| `category-navigation` | `Sw:Navigation:Tree` |
| `cross-selling` | `Sw:Product:CrossSelling` |
| `manufacturer-logo` | `Sw:Product:Manufacturer` |
| `buy-box` | The preset `Sw:BuyBox` |
| `product-description-reviews` | `Sw:Tabs:Panel` with a description and a reviews tab |

A bundle or plugin ships its own in the same directory relative to its root, and so does an app.
A plugin or app mapping replaces a core mapping of the same element type.
Like content-system presets and types, app mappings are stored in `app_cms_migration_mapping` on app install and update, and read from there outside the dev environment.

Every file is validated before use.
A mistake fails the migration with the file and the position of the mistake.
Property names are checked against the element type when an element is migrated, as only the type knows them: a name that is neither a property of the type nor a key it stores a value under, such as `mediaId` for the image's `media`, fails with the element type of the mapping and the position.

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
In a block, each element of the mapping's `layout` takes its own place, so a mapping whose elements belong together in one place wraps them in a `Sw:Grid:Container`.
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

A static value can be adjusted, applied in this order; a mapped value is not:

| Key | Effect | Example |
|---|---|---|
| `map` | Replaces an old value by a new one | `{ config: navigationArrows, map: { none: false } }` |
| `default` | Is used when the old value is empty | `{ config: title, default: "Products" }` |

An old `true` or `false` is looked up by the quoted key `'true'` or `'false'`, as YAML takes no other boolean key.
A map with `map`, `default`, `mapTo` or `mappedFormat` but neither `config` nor `block` is rejected as an expression missing what it reads.
An empty old value leaves the property out, so the element type's default applies, except for a translatable text the author emptied, which stays empty.
A translatable property collects the value of every language.

`block: sectionPosition` reads where the old block sits instead, `main` or `sidebar`, and takes `map` and `default` as well:

```yaml
displayType: { block: sectionPosition, map: { main: inline, sidebar: vertical } }
```

### Mapped values

An old config value with `source: mapped`, such as `category.media`, stays a data mapping:

- On a text property it becomes an inline token, `{{map:category.name}}`.
  `mappedFormat: "<h1>%s</h1>"` wraps the token; its one `%s` is replaced literally, so any other `%` stays as written.
- On any other property it becomes a data mapping of that property.
  `mapTo` names the property to map when the value is read into another one, such as a media id read into `mediaId` that maps to `media`; a `mapTo` that names no mappable property of the element type fails with its position.
  A translatable property mapped this way takes the system language's mapping, or another language's when the system language has none.

A source the layout's root source does not offer is dropped.
