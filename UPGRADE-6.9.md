# 6.9.0.0

# Core

## Legacy cheapest-price storage removed

The legacy `product.cheapest_price` column and its read fallback were removed.
Update extensions that read serialized cheapest prices directly to use `product.cheapest_price_blob`; prefer product APIs and indexing for reads and writes.
The JSON `cheapest_price_accessor` column was unchanged.

The normal 6.9 migration copies remaining non-null legacy values into the blob column in bounded batches and clears the copied legacy values atomically.
It preserves blob-only prices already migrated by 6.8 indexing and does not recalculate prices.
Run product price indexing during 6.8 to reduce the work remaining at upgrade time; untouched products still require copying during the 6.9 upgrade.
Keep storefront traffic stopped until `system:update:finish` completes and the remaining data is available in the blob column.

The destructive migration was only scheduled after the normal copy completed successfully.
A failed copy retained its source for retry and prevented destructive removal.
The destructive step only removed the unused legacy column and preserved newer blob values.
The default safe migration mode retains the unused legacy column for later removal.

## Drain legacy media indexing iterations before upgrading

Shopware 6.8 workers acknowledged pending `media.indexer` iteration messages from 6.7 after the service was removed.
Drain those messages before upgrading to 6.9, when workers report the missing indexer.

## Document generation v1 removed

The legacy document generation implementation was removed together with the `DOCUMENT_GENERATION_REWORK` feature flag. Document generation v2 is now the only implementation. The full strategy is described in the [migration ADR](adr/2026-08-05-document-generation-v1-to-v2-migration-strategy.md).

The complete list of removed classes, entities, and Administration components is in `UPGRADE-6.7.md` ("Document generation v1 marked for replacement", section 6.7.15.0). In addition:

- The `document.renderer` and `document_type.renderer` service tags were removed. Register document types, data providers, and renderers via the `shopware.document_v2.type`, `shopware.document_v2.provider`, and `shopware.document_v2.renderer` tags instead, or use the app manifest `<documents>` block. See the [extension points guide](https://developer.shopware.com/docs/concepts/commerce/checkout-concept/document/extension-points.html).
- The `document_type` and `document_type_translation` entities were removed including their DAL definitions and associations. Document types are code-registered strings. Read the type from `document.typeName` instead of the `documentType` association. Persisted references were backfilled into the `type_name` columns, and the `document_type_id` columns became nullable.

Direct construction of `DocumentTypeDefinition`, `DocumentTypeTranslationDefinition`, and their entities and collections (including empty collections) already throws when `v6.9.0.0` is active. Remove these constructions and use the document v2 type registry instead.

The class aliases and deprecated service aliases of the shared document classes were removed. These classes moved into `Shopware\Core\Checkout\DocumentV2` with 6.7.16.0 (see "Shared document classes moved to `DocumentV2`" in `UPGRADE-6.7.md`). References to a previous name, for example `Shopware\Core\Checkout\Document\DocumentEntity`, no longer resolve. Use the canonical names in imports, type declarations, static references, and service IDs.

Twig template overrides were not affected: v2 renders the same `@Framework/documents/*.html.twig` templates.

Already generated documents stay accessible without regeneration. Migrations backfilled the required file metadata (`document_file` rows) and normalized legacy ZUGFeRD document types into their base type plus a ZUGFeRD format file.

## Migrating document extensions from v1 to v2

Every v1 extension point has a v2 counterpart:

| I used (v1) | Use instead (v2) |
|---|---|
| Custom document type: `AbstractDocumentRenderer` + `document.renderer` tag + a `document_type` row | A type class + data provider + Twig template, or the app manifest `<documents>` block (see below) |
| `InvoiceOrdersEvent`, `DeliveryNoteOrdersEvent`, `CreditNoteOrdersEvent`, `StornoOrdersEvent`, `ZugferdCreditNoteOrdersEvent`, `ZugferdCancellationInvoiceOrdersEvent` to add or change data before rendering | An additional data provider for that document type (see below) |
| `DocumentOrderCriteriaEvent` to load extra order associations | `AbstractDocumentDataProvider::enrichOrderCriteria()` |
| `DocumentTemplateRendererParameterEvent` to add Twig variables | A data provider. The public properties of its render data DTO become template variables on `config` |
| Decorating `DocumentGenerator` | Not carried over, the v2 orchestration is internal. Move the logic into a data provider or renderer, or react to the `document.generation.completed` / `document.generation.deleted` events |
| Overriding `@Framework/documents/*.html.twig` templates | Unchanged. v2 renders the same templates, one per type at `@Framework/documents/<technical_name>.html.twig` |
| Reading `document_type` via the DAL | The type string on `document.typeName`. The available types are exposed via `GET /api/_action/order/document-v2/available-types` |

### I registered a custom document type

Register a type class and a data provider as tagged services, and ship a Twig template named after the technical name. Templates are resolved by convention. A database row is no longer needed:

```php
readonly class WarrantyDocumentType extends AbstractDocumentType // tag: shopware.document_v2.type
{
    public function getTechnicalName(): string { return 'swag_warranty'; }
    public function getSupportedFormats(): array { return ['html', 'pdf']; }
}

readonly class WarrantyDataProvider extends AbstractDocumentDataProvider // tag: shopware.document_v2.provider
{
    public function getKey(): string { return 'swag_warranty'; }
    public function supports(string $documentType): bool { return $documentType === 'swag_warranty'; }
    public function provideRenderingData(ProviderInput $input, Context $context): AbstractRenderData { /* ... */ }
}
```

Template: `Resources/views/documents/swag_warranty.html.twig`. Apps achieve the same declaratively via the manifest `<documents>` block.

### I enriched an existing type with additional data

Register an additional data provider that supports the existing type with its own unique key. All providers matching a type run once per generation, and every format is rendered from the combined data:

```php
readonly class WarrantyInfoProvider extends AbstractDocumentDataProvider
{
    public function getKey(): string { return 'swag_warranty_info'; }
    public function supports(string $documentType): bool { return $documentType === 'invoice'; }

    public function enrichOrderCriteria(Criteria $criteria): void
    {
        $criteria->addAssociation('lineItems.product.manufacturer');
    }

    public function provideRenderingData(ProviderInput $input, Context $context): AbstractRenderData
    {
        return new WarrantyInfoRenderData(/* ... */);
    }
}
```

The public properties of the returned DTO are available in the document templates through the `config` variable. Apps enrich data through the `document-generation` script hook instead.

### I rendered a custom output format

Implement `Shopware\Core\Checkout\DocumentV2\Renderer\AbstractDocumentRenderer` and register it with the `shopware.document_v2.renderer` tag. One renderer produces exactly one format and receives the shared, provider-prepared `RenderInput`.

## Changed API alias of `RenderedDocument`

`Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument::getApiAlias()` returned `shopware_core_checkout_document_v2_struct_rendered_document` instead of `shopware_core_checkout_document_renderer_rendered_document`. Consumers that matched serialized data on the previous alias had to switch to the new one.

## `Criteria::hasEqualsFilter()` removed

`Criteria::hasEqualsFilter()` was removed. Use `Criteria::hasFilter()` with the filter class instead:

```php
// Before
$criteria->hasEqualsFilter('active');

// After
$criteria->hasFilter(EqualsFilter::class, 'active');
```

# Administration

## `sw-empty-state` removed

The deprecated `sw-empty-state` component was removed. Use `mt-empty-state` instead:

```html
<!-- Before -->
<sw-empty-state title="Short title" subline="Longer subline">
    <template #actions>…</template>
</sw-empty-state>

<!-- After -->
<mt-empty-state headline="Short title" description="Longer subline" icon="regular-products">
    <template #button>…</template>
</mt-empty-state>
```

`mt-empty-state` has no `icon` slot and no equivalent for the `absolute`, `emptyModule`, `autoHeight`, `showDescription` and `color` props. It also no longer falls back to the icon and description of the current module, so pass `icon` and `description` explicitly.

It has no default slot either, and `description` renders plain text instead of HTML. It is left-aligned by default, set `centered` to keep the previous layout. Overrides of the `sw_empty_state_*` Twig blocks no longer apply.

The `sw-deprecation-rules/no-sw-empty-state-usage` ESLint rule of the Administration extension tooling migrates most usages automatically:

```bash
bin/console administration:check-extensions -- --only=MyPlugin --fix
```

It renames `title` to `headline` and `subline` to `description`, moves the `actions` slot to `button`, and turns plain text default slots and `icon` slots with a single `mt-icon` or `sw-icon` into props.
If `icon` or `subline` is not set, it passes the module icon or description that `sw-empty-state` used as fallback.
Usages with custom `icon` slot content, markup in the default slot, conditional `icon` or default slot templates or dynamic bindings are only reported and have to be migrated manually.
Check the `TODO Codemod` comment the rule adds above each converted usage.
It names removed props and bound values that no longer fall back to the module icon or description.

## Product detail `showProductCard()` and `modeSettings` removed

The product detail page always shows all tabs and cards since the advanced mode was removed in 6.8.
These members, which still told which card to show, were removed without replacement:

- `sw-product-detail-base` and `sw-product-detail-specifications`: the method `showProductCard()`
- `sw-product-detail`: the computed property `modeSettings`
- the `swProductDetail` store: the state `modeSettings` and the action `showProductCard()`

Remove conditions on them from your overrides, for example `v-show="showProductCard('media')"`, because the content they guarded always shows.

## `sw-radio-field`, `sw-boolean-radio-group` and `sw-radio-panel` removed

The deprecated radio components were removed.
Use the Meteor radio group instead:

```html
<!-- Before -->
<sw-radio-field
    v-model:value="shippingMode"
    label="Shipping"
    description="Applies to new orders"
    :options="shippingModes"
/>

<!-- After -->
<mt-radio-group-root
    v-model="shippingMode"
    label="Shipping"
    hint="Applies to new orders"
>
    <mt-radio-group-list>
        <mt-radio-group-item
            v-for="(option, index) in shippingModes"
            :id="`my-plugin-shipping-mode-${index}`"
            :key="index"
            :value="option.value"
            :label="option.name"
        />
    </mt-radio-group-list>
</mt-radio-group-root>
```

Each item needs an `id` that is unique on the page.
Fields with `block` become `mt-radio-group-card-item`s, and so do options with a `description` or `helpText`, which the card item shows as its `description`.
Options with custom content, which `sw-radio-field` rendered from its `custom-field-*` slots, become `mt-radio-group-custom-item`s, which render their default slot as the option.
`bordered`, `required` and the inheritance props have no equivalent, and overrides of the `sw_radio_field*` and `sw_radio_panel*` Twig blocks no longer apply.

`sw-boolean-radio-group` becomes a root with two items whose values are `true` and `false`.
Each `sw-radio-panel` becomes an `mt-radio-group-card-item`, and the panels that share a `v-model` become one root.
The `radio` type of `sw-form-field-renderer` and `sw-order-saveable-field` was removed, render the radio group yourself.

The `sw-deprecation-rules/no-sw-radio-field-usage` ESLint rule of the Administration extension tooling converts most `sw-radio-field` usages automatically:

```bash
bin/console administration:check-extensions -- --only=MyPlugin --fix
```

Fields with `block` get `mt-radio-group-card-item`s, all others `mt-radio-group-item`s.
Usages with slot content, dynamic bindings, a bound `block` or inheritance props, and usages in a loop or a scoped slot like a data grid cell, are only reported and have to be migrated manually.
Check the `TODO Codemod` comment the rule adds above each converted usage.
It names the props and option fields the converted markup no longer renders.

## Legacy document components removed

The legacy document services and components in the Administration were removed:

- `DocumentApiService` (including `DocumentEvents`). Use the v2 Admin API routes (`/api/_action/order/document-v2/*`) instead.
- The legacy document modals and their component registrations: `sw-order-document-settings-modal`, `sw-order-document-settings-invoice-modal`, `sw-order-document-settings-credit-note-modal`, `sw-order-document-settings-delivery-note-modal`, `sw-order-document-settings-storno-modal`, and `sw-order-select-document-type-modal`.

# Storefront

## Refactor of providing cookies

The `\Shopware\Storefront\Framework\Cookie\CookieProviderInterface` and all its implementations were removed.
Use the `\Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent` instead to register new cookie groups and cookie entries.
The `snippet_name` and `snippet_description` properties on cookies in Twig templates have been removed.
Use `name` and `description` instead.

## Removed `seo:repair:link-category-takeover` command

The `seo:repair:link-category-takeover` command has been removed.
It repaired categories whose SEO URL was taken over by a link category of the same name during category indexing in 6.7.
Run it before upgrading if you have not done so yet, and remove it from your deployment scripts.

## Removed `category_url` and `category_linknewtab` Twig functions

The `category_url` and `category_linknewtab` Twig functions have been removed.
Use `category.seoUrl` instead of `category_url` and `category.shouldOpenInNewTab` instead of `category_linknewtab`.

The `seoUrl` property is only available on `SalesChannelCategoryEntity`. If a template receives a plain `CategoryEntity`, update the data-loading code to load categories in the sales channel context and pass `SalesChannelCategoryEntity` instances to the template.

```diff
<a class="link"
-   href="{{ category_url(item) }}"
+   href="{{ item.seoUrl }}"
-   {% if category_linknewtab(item) %}target="_blank"{% endif %}
+   {% if item.shouldOpenInNewTab %}target="_blank"{% endif %}
</a>
```

## Removed controller variables

The following variables were removed, use the active route instead:

* Twig variables `controllerName` and `controllerAction`, use `activeRoute`
* CSS classes `is-ctl-*` and `is-act-*`, use `is-active-route-*`
* JavaScript window properties `window.controllerName` and `window.actionName`, use `window.activeRoute`

`AnalyticsEvent.supports(controllerName, actionName, activeRoute)` was removed.
Override `supportsContext({ activeRoute })` in Google Analytics events instead:

```diff
-supports(controllerName, actionName, activeRoute) {
+supportsContext({ activeRoute }) {
     return activeRoute === 'frontend.detail.page';
 }
```

## `$tc` and the vue-i18n 8 argument order removed

The deprecated translation helpers `$tc()` and `Shopware.Snippet.tc()` were removed. Use `$t()` and `Shopware.Snippet.t()` instead, which handle pluralization natively.

The vue-i18n 8 argument order `$t(key, plural, namedParameters)` is no longer converted. Pass the named parameters before the plural count:

```js
// Before
this.$tc('sw-product.list.messageDelete', count, { name });

// After
this.$t('sw-product.list.messageDelete', { name }, count);
```

The vue-i18n 8 locale argument of `$tc(key, plural, locale)` is no option of `$t()`. Pass it as `$t(key, plural, { locale })`, or as `$t(key, namedParameters, { plural, locale })` together with named parameters.

The ESLint rule `sw-core-rules/no-tc-translation` of the Administration extension tooling fixes these automatically in scripts, Vue templates, and bound attributes of Twig templates. `{{ }}` interpolations in `.html.twig` templates are not checked. Calls whose named parameters are no object literal or contain spread or computed keys, e.g. `$t(key, 1, params)` or `$t(key, 1, { ...params })`, are reported and have to be migrated manually:

```bash
bin/console administration:check-extensions -- --only=MyPlugin --fix
```
