# Custom Element Types

Element types define what content components exist, their properties, and their slots. They are the schema for what a hydrated element looks like in the API response. Plugins and apps register types by placing YAML files in a types directory.

## Registration

| Source | Directory                        | Name Prefix       | Customizable                                 |
|--------|----------------------------------|-------------------|----------------------------------------------|
| Plugin | `Resources/content-system/types` | Plugin name | Yes, via `Plugin::getContentTypeDirectory()` |
| App    | `Resources/content-system/types` | App name          | No                                           |

The compiler pass discovers YAML files automatically. No service registration needed.

## Name Resolution

Type names are derived from the file path relative to the types directory. Directory segments and filenames are converted from kebab-case to PascalCase and joined with colons. The source prefix is prepended automatically: `Sw` for core, the bundle name for bundles, the short `Plugin::getName()` value (not the FQCN) for plugins, the app name for apps.

**Example:** Plugin `AcmeStore` with file `Resources/content-system/types/product/quick-view.yaml` produces type name `AcmeStore:Product:QuickView`.

**Rules:**
- One type per YAML file
- Filenames and directories must be kebab-case: `[a-z0-9]+(-[a-z0-9]+)*`
- Both `.yaml` and `.yml` extensions accepted
- `meta.name` in YAML is ignored; names come exclusively from file paths

## YAML Structure

```yaml
meta:
  label: "Quick View"
  description: "Inline product preview overlay"
  icon: "regular-eye"
  category: "product"
  priority: 100
  copilot:
    summary: "Shows a quick product preview"
    hints:
      - "Use inside product listings"

properties:
  productId:
    type: string
    required: true
    title: "Product ID"
    description: "UUID of the product to preview"
  showPrice:
    type: boolean
    default: true
    title: "Show Price"

slots:
  - name: actions
    title: "Actions"
    description: "Action buttons below product info"
    maxElements: 3
    allowList:
      - "Sw:Content:Button"
      - "AcmeStore:AddToCart"
```

**`meta`** (required): `label`, `description` are required.
`icon`, `illustration`, `category`, `priority`, `previewProperty`, `copilot` are optional.

`meta.icon` selects a Meteor icon such as `regular-image`, used in the sidebar tree and as the picker fallback.
The optional `meta.illustration` selects an SVG filename without its extension, such as `media-image`.
The picker loads it from `src/Administration/Resources/app/administration/static/img/experience-studio/element-icons/`.
An omitted or null illustration shows the Meteor icon; an image that fails to load also falls back to that icon.
The two fields are independent and require no Administration mapping entry or icon prefix.
Preset declarations support the same fields at the top level.

```yaml
meta:
  icon: "regular-image"
  illustration: "media-image"
```

`meta.priority` is an integer controlling the element picker order within its category.
Higher values appear first; an omitted priority defaults to `0`, and negative values are allowed.
Equal priorities are ordered alphabetically by label, then by the unique type name.
Use gaps such as `100`, `200`, and `300` to leave room for other elements.
Priority does not change category order.
Presets declare their own top-level `category` and `priority` fields; see [Layout presets](../../../docs/extending.md#layout-presets).

`meta.previewProperty` names the property whose value identifies one element of this type in editor UIs.
The Administration structure tree shows that value instead of the type label.
The tree strips HTML only for a preview property declared as rich text, which is one with `inlineMappable: true` or the `text-editor` control.
It shows every other value without stripping markup, with whitespace collapsed and long values shortened.
While the value is empty, the tree falls back to a `name`, `label` or `title` property of the element and then to the type label.
It must name a top-level property declared in `properties` with the lone type `string`; `translatable: true` is allowed.
A name that matches no declared property, or a property of any other type, a union such as `[string]` included, fails the type load, enforced by `PreviewPropertyValidator`.
Set it only where the property holds the author's own wording, such as a heading or a text, and omit it otherwise.

```yaml
meta:
  previewProperty: title

properties:
  title:
    type: string
    translatable: true
```

**`properties`** (optional): Each property declares its type: a primitive (`string`, `boolean`, `integer`, `number`; the set is `PropertyType::PRIMITIVE_TYPES`), `object`, `array`, or a `class-string<Struct>` FQCN for hydrated data. Optional fields: `required`, `translatable` (a top-level lone primitive only, see [translation.md](../../../docs/principles/translation.md#translatable-is-valid-only-on-a-lone-primitive-type)), `enum` (primitives only, a list whose values match the declared type; enforced by `TypedEnumValidator`), `default` (primitives only, a value matching the declared type; enforced by `TypedDefaultValidator`), `title`, `description`, `adminUI`, `mappable`, `inlineMappable`, `defaultMapping`, `resolvedBy` (reference properties only; the resolvedBy shorthand, see [Custom Binding Specifications](../../../Binding/docs/custom-specifications.md)). A property shown as a `radio-panel` whose type is not `string` declares its values in `enum`; without one, a click on one of its options throws an error in the Administration and emits no value. A property name PHP casts to an integer, such as `12`, is unusable, because a stored element rejects an integer property key (`invalidMapKey`). A `default` on such a property is seeded into every element of the type, so no element of that type can be stored.

The `enum` values are hints for clients; stored values are not checked against them. The loader validates the enum declaration itself.
An `object` declaration describes named members through `properties`. An `array` declaration describes its entries through `items`, which may itself describe an object or another array.
These nested declarations are exposed through introspection. They do not recursively validate stored property values; components that require stricter rules must validate them separately.
Only a lone FQCN declares a reference that a loader or a context delivery fills; primitives, `object`, `array` and unions are authored and render their stored value.

The default-specification synthesizer runs on every type file, whether or not it declares a `bindings:` key. A misused `resolvedBy`, for example on a primitive property, therefore fails app install and `manifest:validate` outright.

### `mappable`

`mappable: true` lets a layout author fill the property from a registered data source — for example, a text property from `category.name` or an entity property from the whole root product. It defaults to **false**, so a property is never mappable unless you say so, and that default is the switch for the distinction below.

```yaml
properties:
  text:
    type: string
    mappable: true
```

**Do not set it on a property the element needs in order to work.** A property you fill yourself — through `dataRequirements`, a binding specification, or root-ambient context the page supplies — is your contract with the element, not a choice to hand the author. `Sw:Product:Listing`'s `listing` property is the reference case: the page loads the listing once and delivers it as root-scoped context, the element cannot render without it, and it stays silent on `mappable`. Leaving the flag off is enough; `Validation/StoredMappingValidator` then rejects any write that tries to map it, so no client can map it behind your back.

Use the dedicated [mapping mutations](../../../Api/docs/mutation.md) to select a source; the server derives cardinality and checks admission. `defaultMapping` is a typed source declaration seeded on new scaffolds, for example `{type: root, id: product}`. It supplies initial source wiring rather than a second property type. `resolvedBy` supplies the loader-backed alternative after unmapping. See [data mapping](../../../Mapping/README.md#stored-mappings-and-rendering) for seeding scope and preservation of authored choices.

If you mark a property both mappable and self-filled, a delivered mapping value, including explicit null, takes precedence over authored or loader-resolved content. `Rendering/RenderedElementFactory` applies that precedence. See [data mapping](../../../Mapping/README.md#stored-mappings-and-rendering) for fallback, omission, and provider-error rules. Static diagnostics report mapping admission faults. Offer this combination only when overriding the loader is intentional, as with mapping `Sw:Media:Image.media` or choosing an image manually.

Note what that means for a **required** reference with a `resolvedBy` storage key. Mapping it and filling the storage key are alternatives, so an author who maps leaves the key empty, and the diagnostics rule that would normally call an empty required loader input a defect (`UnfilledRequiredInput`) stands down for a mapped property. You get that for free; it is not something a type file opts into.

You do not declare candidate cardinality separately. Introspection derives `contextTypes` from the declared type; [introspection.md](introspection.md) describes union-member rules. Declare the type accurately; there is no flag to set.

What a mappable property can be mapped to is determined by the mapping catalogue of the layout's root source. The write gate admits a candidate only when its effective value type satisfies your declared property type. Where the source data has a different shape — the gallery declares `MediaCollection`, while a product's `media` holds image assignment records — the provider reshapes it before delivery and advertises `MediaCollection`. Declare the type your template needs; the provider owns the conversion.

### `inlineMappable`

`inlineMappable: true` allows `{{map:candidate.path}}` tokens in authored text, and inside a [repeated slot](#repeated-slots) `{{map:item@candidate.path}}` tokens for the current item. It requires a top-level property of exactly `string` and cannot be combined with `mappable`. Use it for sanitized rich text, as with `Sw:Content:Text`; a plain-text output component does not support this rendering contract. See [inline mapping](../../../Mapping/README.md#stored-mappings-and-rendering) for eligibility and resource limits, and [rich-text rendering](../../../Mapping/README.md#rich-text-rendering) for how mapped values are sanitized.

**`slots`** (optional): Each slot has a `name`.
Optional: `maxElements` (cap on child count), `allowList` (restrict allowed child component types), `description`, `title`, `titleSnippet`, `descriptionSnippet`, `repeat` (see [Repeated slots](#repeated-slots)), `defaultContent` (see [Default slot content](#default-slot-content)).
The Administration shows `title` instead of the slot name and keeps the name when `title` is absent.
`description` is a short English explanation of the slot that the Administration shows in tooltips and introspection passes on to agents.
`titleSnippet` translates the title, and `descriptionSnippet` translates the description; without a translation the authored text is shown, see [Administration translations](../../../docs/extending.md#administration-translations).
A slot name PHP casts to an integer, such as `12`, is unusable: a stored element rejects an integer slot key (`invalidMapKey`, see [stored-model.md](../../../docs/principles/stored-model.md#every-map-key-is-a-string-and-the-module-rejects-an-integer-castable-key-never-coerces-it)), so no child can be stored under it.

**`bindings`** (optional): Inline binding specifications for this type. See [Custom Binding Specifications](../../../Binding/docs/custom-specifications.md).

### Repeated slots

`repeat` declares that the component's template renders the slot once per item of a collection.

```yaml
slots:
  - name: product-card
    description: "Rendered once per product of the listing."
    repeat:
      over: listing
      as: product
```

`over` names a top-level property of the same type that holds the collection, and its declared type must be able to hold one: `array`, an `EntitySearchResult`, or a class implementing `Traversable`.
The type fails to load otherwise.
The element may receive that value as context, as `Sw:Product:Listing` receives its `listing` from the page, or load it through the property's own `resolvedBy` loader, as `Sw:Product:Slider` loads its `products`.
`as` names the item source inside the slot: the source whose [mapping catalogue](../../../Mapping/README.md#item-mappings) applies to the current item, such as `product` for the candidates `ProductMappingCandidateProvider` offers.
An `as` for which no provider offers candidates offers nothing inside the slot; it is not a load error.
Both are required, non-blank and free of dots, and the type load fails with `ELEMENT_TYPE_LOAD_FAILED` otherwise.

`repeat` only describes the loop.
The template performs it, so the declaration and the template must agree.
The items are the entries of the element's value under `over` after loading and delivery, in iteration order: the entities of an `EntitySearchResult` through `getEntities()`, the values of an array, or the iteration of any other `Traversable`, such as an `EntityCollection` keyed by id.
Any other value has no items.
A Store API client pairs item `i` with overlay `i` of `itemProperties` or `itemAssignments` and reads the items in their serialized order.
The response carries neither `repeat` nor the name of the `over` property, so the client takes it from this declaration.
For an `EntitySearchResult` the overlays follow its entities, but in 6.7 the response carries only its inherited `elements`, so a client pairs overlay `i` with `elements[i]`.
Both lists match unless an extension changes only one of them: `getEntities()` directly, or the result through a deprecated collection method other than `add()` and `clear()`.
From 6.8 the result holds a single collection.
The template loops over the same sequence in the same order, without skipping or slicing items, renders the slot content inside its loop and passes the index of the current item as `itemIndex`:

```twig
{% for product in listing.entities.elements %}
    <twig:Slot name="product-card" :itemIndex="loop.index0">
        <twig:Sw:Product:Card :product="product" />
    </twig:Slot>
{% endfor %}
```

The slot content is stored once and rendered once per item, so the same `data-element-id` occurs once per item in the DOM.
Each top-level element of the slot carries the item index in `data-element-item`.
A descendant of a top-level element carries no index and is told apart by its closest marked ancestor.

An element inside the slot reads the current item through an item-scoped [mapping](../../Element/Context/docs/consumers.md#item-mappings).
An `inlineMappable` text inside the slot names the current item with [item tokens](../../../Mapping/README.md#item-tokens) such as `{{map:item@product.name}}`, and is expanded once per item.
Inserting an element whose property declares a `defaultMapping` the item source offers seeds that mapping item-scoped, so a `Sw:Product:PriceDisplay` in `product-card` shows the price of each card's product without configuration.
An author maps any other mappable property to a candidate of the item source through `map-property` with `scope: item`, for example the `media` of a `Sw:Media:Image` to `product.cover`.
The rendered element carries one overlay of per-item values in `itemProperties`.
`Slot.html.twig` renders `element.forItem(itemIndex)` when `itemIndex` is set, which merges the overlay of that item into `properties` for the element and every descendant, so a component template reads one plain property map.
A nested slot therefore receives already specialized elements and needs no `itemIndex` of its own.

`Sw:Product:Card` is the reference for a component with slots of its own inside a repeated slot.
Inserted into `product-card`, its `product` is seeded item-scoped, so each card renders the standard card of its own product.
Content in the card's own slots, such as `footer-bottom`, lies inside the subtree of the repeated slot.
A text there with `{{map:item@product.productNumber}}`, or a product element whose `defaultMapping` was seeded there, therefore resolves against the same item as its card.
The card's slots declare no `repeat`, because the card renders each of them once.
The listing passes the shopper's layout choice, the `listingLayout` query parameter, to its default card.
A placed card with the `layout` `listing`, the type default, reads the same choice from the request and renders exactly like the default card.
In a request without `listingLayout`, on any page, it renders like `default`.
The layout switch re-fetches and swaps only the listing element, so a `listing` card outside the listing, such as in a slider on a category page, follows the choice only on a full page load whose request carries `listingLayout`.
A card authored as `default` or `horizontal` keeps that layout: in the list view the grid has one column, but a `default` card stays stacked, and a `horizontal` card stays horizontal in the grid view.
A slot holding exactly one element renders it as the grid cell itself, as the default card is; a slot holding several elements wraps them in one `sw-product-listing__product-card` cell per product.
A card's declared binding loads a manually selected product with `options.group`, which the variant summary needs.
A card created by [replacing](../../../Mutation/docs/replace-element.md#the-default-overlay) an element whose data requirement already wires `product`, such as a `Sw:Product:PriceDisplay` with a selected product, keeps that carried requirement without the association, so its variant summary stays empty.

`Sw:Product:Slider` is the reference for a collection the element loads itself.
Its `product-card` slot repeats over `products`, which the `entity_collection` loader resolves from the selected `productIds`, so the item sequence follows the loaded collection.
A partial render of slot content that reads the current item, through an item mapping or an item token, keeps the slider and runs its loader.
The template renders the slot inside each slider item, so everything placed there forms one slider item per product, whatever the number of top-level elements.
An empty slot renders the slider's default card.
A card the slider brings on insertion is authored as `default`, because the slider's default card keeps the default layout.

An item carries only what the element's collection loaded; neither an item mapping nor an element inside the slot loads more.
The category page loads the listing's products with the cover and its media and thumbnails, the manufacturer, the media with their files, and the properties with their groups.
Inside a listing item, `product.media` and a `Sw:Product:Properties` therefore resolve, but a `Sw:Product:Manufacturer` shows no logo, because the manufacturer's media is not loaded.
The slider's loader loads the scalars, the cover with its media and the calculated prices of each product.
It loads neither the manufacturer, nor `media`, nor the properties, nor the option groups, so inside a slider item `product.media` resolves to no value, a `Sw:Product:Manufacturer` shows nothing, a `Sw:Product:Properties` shows no properties, and a Product Card, like the slider's default card, shows no variant summary.
With `core.listing.partialDataLoading` on, the category listing loads no description and no keywords, so `product.description` and `product.keywords` resolve to null inside a listing item.
A property mapped to either then renders empty instead of its authored value, and an item token for either is removed.
The slider loads both regardless of that setting.

`Sw:Product:VariantSelection` inside a repeated slot renders without configurator options, because the variant options are loaded for the product of the shared properties only.

Inside a repeated slot, an element must not derive a document-unique value, such as an HTML `id`, from its element id alone, because every item repeats it.
`Sw:Tabs:Panel`, `Sw:Tabs:Tab` and `Sw:Product:CrossSelling` derive HTML ids this way, so they render duplicate ids when placed in a repeated slot.

The layout write rejects a filled repeated slot inside the content of another repeated slot as `nested_repeated_slot`.
Adding `repeat` to a slot of a type that layouts already use can create that shape in stored layouts, when the slot's content holds an element with a filled repeated slot.
The render then empties the inner slot and logs a warning naming the layout, the element and the slot, so the inner element renders its built-in content, such as a slider's default card.
The stored layout keeps the content, and every later save fails with `nested_repeated_slot` until an editor empties the inner slot.

### Default slot content

`defaultContent` lists the elements an element of the type brings into the slot when it is created, so an inserted `Sw:Product:Listing` or `Sw:Product:Slider` brings a `Sw:Product:Card` that the author edits in place of the built-in card.

```yaml
slots:
  - name: product-card
    repeat:
      over: listing
      as: product
    defaultContent:
      - component: Sw:Product:Card
        properties:
          layout: listing
```

Each entry names a registered `component` and may set `properties` and nested `slots` of the same shape.
A property not listed takes its stored default, and a listed value is stored as the author would store it, a translatable string as a value for the system language.
An entry is invalid when it has another key, names an unregistered component, an undeclared property or slot, a value the property does not admit or outside its `enum`, more entries than a slot's `maxElements` or a component outside its `allowList`, at the top level or in a nested slot, fills a repeated slot inside a repeated slot, or when default contents bring each other without end.
For a core or bundle type the type load fails with `ELEMENT_TYPE_LOAD_FAILED`.
Such a type's `defaultContent` must therefore name only core and bundle types: it ships with the code, and an app or plugin it names can be deactivated or uninstalled.
For a plugin type the registry drops the default content of that slot and logs a warning, because another plugin's or app's lifecycle can remove a type the content names; check the log after a plugin install or update.
An app install or update fails with `FRAMEWORK__APP_ELEMENT_TYPE_LOAD_FAILED` when the default content of a proposed type does not resolve against the registered types and the other proposed types.
In the `dev` environment app types load from the app's directory without this check, so the registry drops an unresolvable default content of the app's own types with a warning until the next install or refresh.
Another app's update, deactivation or uninstall can remove a type that content names afterwards.
The registry then drops the default content of that slot, logs a warning and still loads the app type, because an app cannot be checked against changes it does not make; its inserted elements bring nothing into that slot while the content does not resolve.
When default contents bring each other without end, the registry drops the default content of the app and plugin types on the chain and fails the load only when the chain holds neither.
The check sees declared nesting only: when an author inserts an element into a repeated slot and the element's default content fills a repeated slot, the write gate rejects the insert.

The content is created only together with its element, by an insert, a replace, a wrap or a preset insertion, and only in a slot that holds no element then.
It counts as freshly created content: it receives its type's default binding and its default mappings, item-scoped inside a repeated slot, so a brought card shows the product of each item.
Its elements are part of the mutation's `affected` set.
A slot the author empties later stays empty, and a DAL, Admin CRUD or Sync write brings nothing.
A preset cannot keep such a slot empty, because the slot of each inserted preset element receives the default content.
A repeated slot inside another repeated slot stays empty, because the write gate rejects it filled.
The field is part of the declaration only: the [introspection endpoint](introspection.md) does not expose it, and the Administration learns the content from the mutation response.

A type loader that builds `SlotSpecification` instances itself passes `defaultContent` as a list of `SlotContentNode` objects.
The `SlotSpecification` constructor rejects a `defaultContent` that is not such a list.
The `SlotContentNode` constructor rejects a blank component, numeric property or slot keys, and a slot that does not hold a list of nodes.
The registry still checks the references of that content as described above.

## Collision Detection

Type names must be globally unique across core, bundles, plugins, and apps. Duplicates are detected at:
- **Compile time** by the registry when aggregating loaders
- **Persist time** by `ElementTypeCollisionDetector` when syncing app types to the database (also checks inactive app types). This is a best-effort check with a TOCTOU window: the registry snapshot is read before the DB write, so concurrent app installs proposing the same name can both pass. The `UNIQUE KEY` on `app_content_system_element_type.name` is the authoritative guard.

## App Lifecycle

App activation state is read live, not denormalized onto the element type rows. `DatabaseTypeLoader` joins `app` and filters `WHERE app.active = 1`. Deactivating an app therefore drops its element types from that query with no extra write. Yet the cached registry keeps serving them until its next invalidation (the persister on a later app install/update). Element types are persisted on app install/update by `ContentSystemElementTypeLifecycleHandler` and cascade-deleted with the app.

Reference: [Layout/Type/README.md](../README.md), `Layout/Type/Definitions/`

## Discoverability

A registered type appears in `GET /api/_info/content-system-element-types.json`, which the Administration reads to offer the type (with its property and slot schema) in the layout editor. See [introspection.md](introspection.md).
