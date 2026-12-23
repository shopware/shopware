# Product Review Loader (`source: "product_review"`)

Loads the reviews of a product as a paginated search result. Page and filters come from request parameters, not from config.

The `points` parameter filters by rating.
It takes several ratings in one value, separated like the options of a listing filter (`points=5|2`), or as a list (`points[]=5&points[]=2`).
The loader turns the single value into a list before it calls the review loader of the core, which reads a list only.
In both forms it keeps only the ratings `1` to `5`, each once, and drops every other value.
If no valid rating (1 to 5) is left, the list of reviews is empty instead of showing all reviews.

```json
{
  "id": "product-reviews",
  "component": "Sw:Product:Reviews",
  "properties": {
    "productId": "{{productId}}"
  },
  "dataRequirements": {
    "reviews": {
      "source": "product_review",
      "config": {
        "property": "productId",
        "associations": []
      }
    }
  }
}
```

Config fields:
- `property` (optional) - Property on this element holding the product ID. Defaults to `"productId"`
- `associations` (optional) - List of associations to load with the reviews
- `associationOverride` (optional) - Names an element property holding a `list<string>` of further associations. `LoaderInputResolver` merges that list into `associations` before `load()` runs. Defaults to the property name `"associations"`
