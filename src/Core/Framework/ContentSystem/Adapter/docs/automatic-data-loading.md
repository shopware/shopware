# Automatic Data Loading

Entity-based rendering automatically loads the main entity before rendering your layout -- no `dataRequirements` declaration needed -- whenever an element on the page reads it through a root-scoped consumer. The entity ID is available via placeholders, and the entity object is loaded with the associations the layout lists and available as the layout's [root context](../../docs/principles/README.md#glossary). A page-level requirement that no element reads is not loaded, so it runs no query and contributes no cache tag.

**Auto-loaded entities:**

The entity class is the SALES-CHANNEL one wherever the entity has a sales-channel definition, because `EntityLoader` loads through the sales-channel repository when one is registered. A mapping provider reading the root receives that sales-channel entity and advertises its effective output type in the candidate's `valueType`.

| Endpoint                                          | Entity                     | Context Key    |
|---------------------------------------------------|----------------------------|----------------|
| `/store-api/content/product/{productId}`          | SalesChannelProductEntity  | `product`      |
| `/store-api/content/category/{categoryId}`        | SalesChannelCategoryEntity | `category`     |
| `/store-api/content/landing-page/{landingPageId}` | LandingPageEntity          | `landing_page` |

**Associations of the page entity:**

The page entity is loaded with the layout's `rootAssociations`.
Each entry is an association path relative to the entity behind the layout's root source, such as `manufacturer.media`.
No assignment definition adds associations of its own to the page requirement, the requirement named after the root source and loaded by `EntityLoader`.

`ContentPipeline::load()` appends the list after the associations the page requirement already carries, before `ContentTreePreparationEvent`, in every rendering mode.
Every other requirement and the rest of the rendering specification stay unchanged, and an empty list leaves the specification untouched.
A non-empty list without a page requirement for the root source fails the render with `500` and `CONTENT_SYSTEM__ROOT_ASSOCIATIONS_WITHOUT_ENTITY_REQUIREMENT`.
A listed path that does not resolve loads nothing.

The entity definition may still add associations of its own.
The sales-channel product definition adds `prices`, `unit`, `deliveryTime`, `cover.media` and `tax` when the criteria selects no fields; those are not part of the layout's list.
The Store API response therefore carries a page entity association only when the layout lists it or the entity definition adds it.

A saved layout renders with its stored list.
The list is written with the layout ([live writes](../../Api/docs/persisted-mutation.md#live-writes)), changed through `update-root-associations` ([draft](../../Api/docs/mutation.md) and [persisted](../../Api/docs/persisted-mutation.md) routes), and extended by the mutation pipeline when a mapping it introduces needs an association.
A preview renders with the list its request carries ([preview URL](../../Api/docs/preview-url.md)).

**Usage example:**

```json
{
  "id": "product-page",
  "component": "Sw:Grid",
  "slots": {
    "default": [
      {
        "id": "product-title",
        "component": "Sw:Product:Title",
        "acceptsContext": {
          "product": {"type": "single", "required": true, "scope": "root"}
        }
      }
    ]
  }
}
```

An element receives the auto-loaded entity by declaring `scope: "root"` on the matching context key. See [Context flows only between adjacent elements](../../docs/principles/context-wiring.md#context-flows-only-between-adjacent-elements). An element may re-expose a root-scoped key through its own `providesContext` entry, and what it passes down from there is ordinary element-provided context. Redistribution stays the mechanism for context an element itself provides (see [Context Redistribution](../../Layout/Element/Context/docs/redistribution.md)). Declare `dataRequirements` only for additional data beyond what's automatically loaded (e.g., cross-sell products, reviews).
