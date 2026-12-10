## Constraints

- Never let a request parameter choose the entity a loader targets, the property it reads or a config key the author did not mark with a placeholder token. Check: can a query parameter named like the entity id field replace the server-derived placeholder value? Why it holds: [data-loading.md](../docs/principles/data-loading.md#no-request-selects-what-a-loader-loads)
- Return from `resolveCacheTags()` the tags of the root source the source resolves, never an empty list for data no tag covers.
  A specification source receives no cache context, and `resolveCacheTags()` returns tags only, so no return value of the method marks the render uncacheable.
  For data no platform tag covers, define an own tag, return it here, and invalidate it on every write of that data with `CacheInvalidator::invalidate()`.
  Check: does `resolveCacheTags()` return the covering tag of the source's root source? [caching.md](../docs/principles/caching.md#the-component-that-adds-a-value-to-a-render-records-its-tag-or-disables-the-cache-context)

## Where to look

- Specification source chain of responsibility, the `supports()` contract and the tag priority: [custom-sources.md](docs/custom-sources.md#chain-of-responsibility)
- Registering an entity source with its assignable-entity definition: [custom-sources.md](docs/custom-sources.md#example-blog-post-source)
- Assignment-free resolution for the preview and diagnose actions: [custom-sources.md](docs/custom-sources.md#assignment-free-resolution-preview-support)
- Entity-based resolution: [README.md](README.md#resolution-strategies)
- Root-source registry, resolver, factory and source base classes: [README.md](README.md#key-classes)
- FactoryHelper resolvers and the Entity base classes: [README.md](README.md#subdirectories)
- Default layout from system config when no assignment matches: [entity-rendering.md](docs/entity-rendering.md#default-layout)
- Main-section endpoints and supported path patterns: [entity-rendering.md](docs/entity-rendering.md#entity-based-rendering)
- The entity auto-loaded before the layout runs and how a layout receives it: [automatic-data-loading.md](docs/automatic-data-loading.md#automatic-data-loading)
- Default placeholders and extra query-string placeholders: [placeholders.md](docs/placeholders.md#placeholders)
- Admin API endpoint listing assignable entity types: [introspection.md](docs/introspection.md#entity-type-introspection)
