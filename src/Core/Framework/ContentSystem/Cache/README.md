# Cache

HTTP cache integration for content system routes. Manages cache tag collection during hydration and invalidation when entities change.

## Key Classes

- `CacheFinalizer` - Applies accumulated cache state to HTTP response after hydration
- `CacheInvalidationSubscriber` - Invalidates cached pages when content entities change
- `MappedMediaCacheInvalidator` - Invalidates dependencies on mapped media after media/translation writes, deletions, and thumbnail generation
- `EntityCacheTagResolver` - Resolves entity definitions to cache tag patterns
- `RenderingCacheContext` - Created in `ContentRoute`, passed through the pipeline; tags accumulate, `disable()` is irreversible

## Cache Tag Patterns

The cache tags cover invalidation only.
A value that varies by currency, language, tax state or login state varies the HTTP cache key, which `HttpCacheKeyGenerator::generate()` builds.
A value that varies by rule enters the key only through the rule ids that the cache hash holds, and the hash can be restricted to a subset of the context's rule ids.

| Entity                      | Tag Pattern                                    | Defined by                                           | Invalidated by                                                                                                                          |
|-----------------------------|------------------------------------------------|------------------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------|
| product                     | `product-{id}`                                 | platform, `EntityCacheKeyGenerator::buildProductTag()` | platform `CacheInvalidationSubscriber::invalidateProduct()`, `invalidateProductCrossSelling()`, `onMediaWritten()`; module `CacheInvalidationSubscriber::invalidateEntityContentLayout()`, `beforeDelete()` |
| product manufacturer        | `product-manufacturer-{id}`                    | platform, `EntityCacheKeyGenerator::buildManufacturerTag()` | platform `CacheInvalidationSubscriber::onMediaWritten()`                                                                        |
| category                    | `category-route-{id}`                          | platform, `CategoryRoute::buildName()`               | platform `CacheInvalidationSubscriber::invalidateCategoryRouteByCategoryIds()`, `invalidateCategoryRouteByCategoryTranslationChanges()`, `onMediaWritten()`; module `invalidateEntityContentLayout()`, `beforeDelete()` |
| landing_page                | `landing-page-route-{id}`                      | platform, `LandingPageRoute::buildName()`            | platform `CacheInvalidationSubscriber::invalidateIndexedLandingPages()`, `onMediaWritten()`; module `invalidateEntityContentLayout()`, `beforeDelete()` |
| cms_page                    | `cms-page-{id}`                                | platform, `EntityCacheKeyGenerator::buildCmsTag()`   | platform `CacheInvalidationSubscriber::invalidateCmsPageIds()`, `onMediaWritten()`                                                     |
| product_stream              | `product-stream-{id}`                          | platform, `EntityCacheKeyGenerator::buildStreamTag()` | platform `CacheInvalidationSubscriber::invalidateStreamIds()`, `invalidateStreamsBeforeIndexing()`, `onMediaWritten()`                |
| navigation                  | `navigation`                                   | platform, `NavigationRoute::ALL_TAG`, recorded by module `NavigationDataLoader` and `ServiceMenuDataLoader` | platform `CacheInvalidationSubscriber::invalidateNavigationRoute()`                                        |
| content layout (main)       | `content-layout-{id}`                          | module, `ContentSection::buildLayoutTag()`           | module `CacheInvalidationSubscriber::invalidateContentLayout()`, `invalidateSectionContentLayout()`; module `LayoutRevisionService::write()`, `edit()`, `publish()` again after the row-lock transaction returns |
| content layout (header, footer) | `header-content-layout-{id}`, `footer-content-layout-{id}` | module, `ContentSection::buildLayoutTag()` | module `CacheInvalidationSubscriber::invalidateSectionContentLayout()`                                                                  |
| mapped media                | `content-system-mapped-media-{id}`             | module, `MappedMediaCacheInvalidator::buildName()`   | module `MappedMediaCacheInvalidator::invalidateWritten()`, `invalidateThumbnailGenerated()`                                           |
| custom-field mapping metadata | `content-system-custom-field-mapping-metadata` | module, `CustomFieldMappingCacheTags::METADATA`      | module `CustomFieldMappingCandidateCacheInvalidator::invalidate()`                                                                      |
| default layout system config | `config.{key}`                                 | module, tag name from `SystemConfigService::buildName()` | module `CacheInvalidationSubscriber::invalidateDefaultLayout()`                                                                     |

Unsupported entities return null → page becomes uncacheable.

A product loaded by the `entity` or `entity_collection` loader also records the product tag of its parent, which is the tag the platform's product invalidation builds for a variant.

`CacheInvalidationSubscriber` names the platform class under `src/Core/Framework/Adapter/Cache/` after a `platform` prefix, and the module class under `src/Core/Framework/ContentSystem/Cache/` after a `module` prefix.

The five entity tag patterns, the manufacturer tag and `navigation` are platform tags.
The module records them and relies on the platform's invalidation of an entity's own data ([caching.md](../docs/principles/caching.md#the-http-cache-stores-a-render-only-when-every-value-it-shows-has-a-recorded-covering-tag)).

The `entity` and `entity_collection` loaders record the parent and manufacturer tags of a loaded product through `EntityCacheTagResolver::resolveRelated()`.
Another association records no tag of its own.
The render relies on the platform invalidating the root entity's tag, which covers some association writes and not others.
A write to the media entity invalidates the tag of every product that uses it.
A product property deletion invalidates the product's tag.
A manufacturer's name change does not invalidate the product's tag.

Category `category.media` mappings additionally record `content-system-mapped-media-{id}` for the media entity actually returned by the provider. The tag is added to the caller's rendering cache context and forwarded by `CacheFinalizer`. Reading only category text does not add it, even if the loaded category also has media. This does not add generic media support to `EntityCacheTagResolver` or make standalone media loaders cacheable.

## Invalidation

`CacheInvalidationSubscriber` listens to `EntityWrittenContainerEvent`:
- **content_layout** → `content-layout-{id}`
- **assignment tables** (product/category/landing_page) → looks up associated entity and invalidates its tag

Every table name comes from its definition's `ENTITY_NAME`.
No section assignment tables ship.
A bundle that adds a section hands its assignment tables to the subscriber through the container parameter `shopware.content_system.section_assignment_entities`, which Core declares empty.

`MappedMediaCacheInvalidator` invalidates the corresponding per-media tags for media and media-translation writes/deletions, including direct translation operations identified by their composite primary keys. It also listens to `ThumbnailGeneratedEvent` for regenerated thumbnails. DAL handling works when remote thumbnails skip generation and does not depend on the cache-rework flags. It uses the normal immediate/delayed invalidation policy. A render records the tag of a media only when its layout maps that media, so this invalidator evicts no page that does not map it.

Custom-field mapping metadata uses a separate dependency: `content-system-custom-field-mapping-metadata`. The provider attaches it only when a render attempts a mapping under a supported root's `customFields` path, including an unavailable field. Whole-field and inline mappings share this policy. Literal mapping-looking text outside supported positions creates no dependency.

Writes/deletes to custom-field definitions, sets, or set relations invalidate the tag, including relation deletions whose payload contains only an ID. This deliberately invalidates pages using any custom-field mapping when mapping metadata changes. Layouts with only normal core mappings receive no such dependency and remain cached. The provider owns path recognition; general rendering does not inspect custom-field names.

The provider's separate catalogue cache retains its `custom_field_mapping_candidates` tag. Catalogue entries and rendered pages are invalidated through their respective paths, following the normal immediate/delayed purge policy.
