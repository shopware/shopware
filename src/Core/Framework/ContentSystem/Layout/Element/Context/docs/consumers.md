# Consumer Configuration

Ordinary consumers receive ancestor or root context through `acceptsContext`. Typed data mappings use a separate source-bearing shape, described below.

```json
{
  "id": "product-title-consumer",
  "component": "Sw:Product:Title",
  "acceptsContext": {
    "product": {
      "type": "single",
      "required": true
    }
  }
}
```

Fields:
- Context key (`"product"`) - Under `scope: parent`, matches the provider's context key (or its `consumerAlias`); under `scope: root`, matches a key of the layout's [root context](../../../../docs/principles/README.md#glossary). Either way the match is the key itself or a dot path below it (see [path-resolution.md](path-resolution.md))
- `scope` (optional, default `"parent"`) - Where the consumer takes its value from. Absent on the wire means `parent`, and encode emits the key only for `root` and `item`. `propertyAlias` and dotted context keys are valid under `parent` and `root`:
  - `"parent"` - The context an ancestor provides, delivered one hop at a time along the tree
  - `"root"` - The layout's root context, supplied by the bound root source. Cannot be combined with `redistribute: true`. See [Context flows only between adjacent elements](../../../../docs/principles/context-wiring.md#context-flows-only-between-adjacent-elements).
  - `"item"` - The current item of the closest enclosing [repeated slot](../../../Type/docs/custom-types.md#repeated-slots). Valid only on a [mapping consumer](#mapping-consumers); decode rejects an item-scoped consumer without `source`.
- `type` - Expected context data type:
  - `"single"` - Expects single entity/value
  - `"collection"` - Expects array of entities/values
- `required` - Whether context is mandatory:
  - `true` - Required parent delivery or an unresolvable dotted path on a present ambient root fails; an absent/null ambient root is skipped (see [ordinary root delivery](#ordinary-root-delivery))
  - `false` - Element works without context
- `propertyAlias` (optional) - Renames the property key where context data is stored in this element. The consumed data is stored with this alias instead of the original context key. Cannot contain dots. Must be unique within the element (no two consumers can resolve to the same property key). Matching and dot-path resolution run on the consumer key; `Rendering/ContextDistributor::deliverTo()` writes the value under the alias.

Consumer receives context data directly as a property.

**Property Alias Example:**

**Use case:** Reusable image element expects `"image"` property, but product layout provides `"product.cover"`. Use `propertyAlias` to adapt without modifying the element.

```json
{
  "id": "product-cover",
  "component": "Sw:Content:Image",
  "acceptsContext": {
    "product.cover": {
      "type": "single",
      "required": true,
      "propertyAlias": "image"
    }
  }
}
```

Element receives `product.cover` from parent context but stores it as `image` internally, matching what the renderer expects.

## Mapping consumers

A consumer carrying `source` is a data mapping, not ordinary key-based wiring. Its map key is the destination property; `source` contains `type`, `id`, and optional `path`/`config`. Mappings must be optional, root- or item-scoped, unaliased, and non-redistributing. The server derives their cardinality through the candidate catalogue. See [mapping declarations](../../../../docs/principles/data-mapping.md#a-mapping-is-identified-by-its-typed-source-not-by-a-dotted-key).

## Item mappings

An item-scoped mapping resolves against the current item of the closest enclosing repeated slot instead of the layout's root entity.
Its `source` is the reference a root-scoped mapping would store for the catalogue of the slot's item source (`as`), for example `{"type": "root", "id": "product"}` inside the `product-card` slot of `Sw:Product:Listing`.

```json
{
  "id": "card-price",
  "component": "Sw:Product:PriceDisplay",
  "acceptsContext": {
    "product": {
      "type": "single",
      "required": false,
      "scope": "item",
      "source": { "type": "root", "id": "product" }
    }
  }
}
```

The write gate and diagnostics reject an item-scoped mapping outside a repeated slot as `ITEM_MAPPING_OUTSIDE_REPEATED_SLOT` and judge its source against the item source's catalogue, with or without a layout root source.
Rendering resolves it once per item, with the root mapping outcome rules, and omits a misplaced or withdrawn one.
The per-item values land in the element's `itemProperties`, never in the values its providers hand to children.

## Ordinary root delivery

An ordinary root-scoped consumer has no typed `source` reference. If its ambient root is missing or null, no value is delivered, even when the consumer is required. Any otherwise available authored or loader-resolved value remains unaffected.

With a non-null ambient root, a dotted consumer such as `product.manufacturer.name` resolves the nested path. An optional consumer delivers a present `null` when the path cannot be traversed because a member is missing or an intermediate value is null or is not a `Struct`. A required consumer throws `contextPathNotResolvable` for those failures, aborting the content pipeline. A successfully reached terminal property containing null is delivered as null, even when the consumer is required. Delivered null overrides any authored or loader-resolved value for the destination property.

Whole-field mappings use their separate [mapping outcome rules](../../../../Mapping/README.md#stored-mappings-and-rendering). Request-level handling of rendering failures follows [runtime error handling](../../../../Mapping/README.md#runtime-error-handling).

## Mapping dependencies

A root-scoped whole-field mapping is still a stored consumer keyed by its destination property. Its typed `source` names the candidate the provider resolves; the source path also contributes a page-level loading dependency. It is delivered directly from root context at any tree depth and does not travel through parent providers.

An inline token in an opted-in string property is authored text, not an `acceptsContext` consumer. After the preparation event, the renderer parses authored tokens before placeholder substitution and carries their spans through loading. The paths of root tokens derive page-level dependencies for that render; an item token `{{map:item@path}}` derives none, because it resolves against the current item of its repeated slot. Tokens do not create stored consumer wiring. Tokens inserted by placeholder values remain literal. Ordinary consumers retain the [root-delivery distinction](#ordinary-root-delivery) between an absent ambient root and a present root with an unresolvable nested path. See [the mapping contract](../../../../Mapping/README.md) and [the render pipeline order](../../../../docs/pipeline-steps.md).
