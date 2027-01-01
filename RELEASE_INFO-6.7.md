# 6.7.18.0 (upcoming)

## Critical Fixes

### Administration login with cross-origin assets

Administration workers load from the shop origin while retaining the installation's subdirectory.
Same-origin asset URLs retain their configured path, including S3 proxy prefixes.
This restores Administration login when assets are hosted on a separate S3 or CDN domain.
Rebuild custom Administration bundles to apply this fix.
Rebuilt bundles receive new filenames to invalidate cached worker URL handling.

### Extension store Admin API routes require `system.plugin_maintain`

The routes `/api/_action/store/login`, `/api/_action/store/updates`, `/api/_action/store/license-violations` and `/api/_action/store/plugin/search` now require the `system.plugin_maintain` privilege, like the other extension store routes.
Users and integrations without this privilege receive HTTP 403.

### Authentication and form rate limits

Login and recovery limits now group equivalent identifier spellings and respect sales channel binding for customer accounts.
Customer login now validates both `email` and the legacy `username` field using the same email format rules as registration.
Check imported customer addresses for invalid formats, especially non-ASCII characters before the `@` sign.
OAuth password attempts are counted separately from other grants.
Authentication and form limits group IPv6 clients by /64 network.
If a reverse proxy or headless frontend sends requests on behalf of customers, forward the client IP and configure trusted proxies in Shopware.
Otherwise, all customers behind that server share its network limits.
Shops with many users on one network may need to adjust their limits.

Under `shopware.api.rate_limiter`, `customer_password` uses the same default backoff as `login` for current-password checks.
The `customer_recovery_token` and `user_recovery_token` limits each allow 60 requests per client network in a sliding 10-minute window.
Checking and redeeming a token both count towards the respective limit.
If you customized `user_recovery_token`, review your settings for the change from `time_backoff` to `sliding_window`.
API clients should handle HTTP 429 when requesting recovery emails, checking or redeeming tokens, and changing email addresses or passwords.
Preserve the exact spelling of customer recovery tokens when checking or redeeming them.
Completing a password reset leaves the network's token check limit in effect.

### Escaped `<` and `>` stay text in sanitized HTML again

Since 6.7.6.0, `HtmlSanitizer::sanitize()` decoded all HTML entities before purifying.
An escaped `<` in front of a word, for example `Price &lt;abc` in a CMS text element, became a tag and all following text was removed.
For fields with `AllowHtml`, such as product and category descriptions, the shortened text was stored.
Escaped `&lt;` and `&gt;` are kept as text again.
Double-encoded entities from a sender, for example `&amp;ouml;`, are still repaired to `ö` in 6.7.
With 6.8 this repair is removed and the sender has to send single-encoded HTML.
Activate the `v6.8.0.0` feature flag to check your data before updating.
Text that was shortened on save since 6.7.6.0 can't be restored automatically and has to be entered again.
Sanitized HTML may contain escaped `&lt;` and `&gt;` again, so don't decode it before you output it as raw HTML.

## Core

### MCP write results report the operation of every record

The `shopware-entity-upsert` and `shopware-entity-delete` tools now list each written record with the operation the DAL reports for it: `insert`, `update` or `delete`.
Before, `shopware-entity-upsert` labelled every entry with `upsert`, so a client could not tell a created record from an updated one.
An entity that a write touches on the side, such as the translation of a product, is listed with its own operation, and an entity with records of different operations appears once per operation.
MCP clients that read `operation` or compare it with `upsert` must handle `insert` and `update` instead.
A dry run returns the same list, so a client sees before it writes whether a record is created or updated.

The `shopware-entity-upsert` tool also takes a `mode`, which picks the repository method it writes with.
`upsert` (the default) keeps creating or updating each record.
`create` fails when a record of the entity already exists, and `update` fails when one does not exist, nested records of the same entity included, without writing anything.
Nested records of other entities, such as the tax of a new product, are still created or updated depending on whether they exist.
A link of a mapping entity, such as `category_tag`, can only be created: `update` fails for it, and `create` succeeds for a link that already exists.
A link that already exists is reported as `update`.
When a mode does not match, the error names the record by its index in the payload, its id or primary key and, for a nested record, its path, and lists them in `details`.

`McpToolResponse::formatWriteEvents()` keeps its signature and the `upsert` label, but it is deprecated and triggers a deprecation notice.
MCP tools that extend `McpToolResponse` call the new `formatWriteResults()` instead, which takes only the written event and reports the operation per record.

### MCP tool subclasses inherit the privileges of their parent

An MCP tool class that extends another tool class now gets the `#[McpToolRequires]` and `#[McpToolDependsOn]` of its nearest ancestor that declares them.
Before, PHP did not pass the attributes on, so a plugin that registered a subclass of a core tool such as `SystemConfigWriteTool` ran it without any privilege check.
A subclass that declares its own `#[McpToolRequires]` or `#[McpToolDependsOn]` replaces the inherited ones, and `#[McpToolRequiresNoPrivilege]` on the subclass drops the inherited privileges.
A subclass that overrides `__invoke()` must keep the parameters an inherited `#[McpToolRequires]` reads, such as its `entityParam` or `whenArgument`, or the container build fails with an error that names the ancestor.
Rename the parameter back, or declare the subclass's own `#[McpToolRequires]`.
Store API tools do not inherit `#[McpToolRequires]`, because the Store API does not check Admin ACL privileges.

### `WriteTypeIntendException` names the record that does not match

When a DAL `create()` or `update()` meets a record that already exists or does not exist, the thrown `WriteTypeIntendException` now names that record.
The new getters `getEntityName()`, `getExpectedClass()`, `getActualClass()`, `getPath()` and `getPrimaryKey()` return the entity, the expected and actual write command, the path of the record in the payload, such as `/0/children/1`, and its primary key with ids as hex.
The Admin API error of `FRAMEWORK__WRITE_TYPE_INTEND_ERROR` contains `path` and `primaryKey` in `meta.parameters` as well.
`DataAbstractionLayerException::writeTypeIntendErrorForRecord()` creates the exception with the record; `writeTypeIntendError()` is unchanged.

### `SalesChannelApiTestBehaviour` creates its customers without running flows

Tests that rely on a flow for a customer from `login()` or `createCustomer()` have to create the customer themselves.

### Guest customers created via the Admin API trigger `checkout.customer.guest_register`

Creating a guest customer through the Admin API, for example from the new order form in the Administration, dispatched `checkout.customer.register`.
It now dispatches `checkout.customer.guest_register`, the same as a guest registration through the Store API.
Flows on `checkout.customer.register` no longer run for these guest customers.

### Partial reads load inherited to-many associations of variants

A partial read with `Criteria::addFields()` of a variant returned an empty inherited to-many association, for example `prices` or `categories`, unless `parentId` was among the requested fields.
When a partial read requests such an association with inheritance enabled, `parentId` is now loaded as well, and it is part of the partial result.
This also applies when the association is read through a to-one association, for example `product.prices.quantityStart` on an order line item.

### Product EANs use the GTIN scheme in ZUGFeRD

ZUGFeRD documents now use ISO 6523 scheme `0160` (GTIN) for product EANs in the item standard identifier `BT-157`.

### New company address blocks in letter header document template

The following new blocks have been added to the `letter_header.html.twig` document template for easier customization of the company address side info parts:

- `document_side_info_company_name`
- `document_side_info_company_address`

### Cheapest-price blob storage

Product indexing now also writes serialized cheapest prices to `product.cheapest_price_blob`.
The legacy `cheapest_price` column remains authoritative throughout 6.7 so old and new application instances can share the database during deployment.
Reads use the blob only when the legacy value is NULL, using the same storage selection in 6.7 and 6.8.
The migration adds the nullable blob column with `ALGORITHM=INSTANT` and fails rather than falling back to a table rebuild when instant DDL is unavailable.
Operators with customized schemas must arrange the column addition before retrying that migration if their database cannot add it instantly.
In 6.8, indexing writes the blob and clears the legacy value atomically; reads keep using a non-null legacy value until that product is indexed.
The remaining data migration and removal of the legacy column are scheduled for 6.9.
### Guest customers get their own HTTP cache hash

With `CACHE_REWORK`, guest customers and registered customers of the same customer group shared one `sw-cache-hash`, so cached ESI fragments such as the account menu could show the wrong session state.
Guest customers now receive their own cache permutation.
The `logged-in` part of `HttpCacheCookieEvent` is `guest` for them, next to `logged-in` and `not-logged-in`.
Subscribers that compare this part against `logged-in` need to handle `guest` as well.

### Ignore own tables in `dal:validate`

`dal:validate` reports every database table without an entity definition.
Tables that a plugin or project manages without the DAL, for example logs or sync state, can now be excluded with the new `shopware.dal.validation.ignored_tables` option:

```yaml
shopware:
    dal:
        validation:
            ignored_tables:
                - my_plugin_log
```

Plugins can ship the option in their own `Resources/config/packages/*.yaml`; the lists of all files are merged.
The tables Shopware itself manages without the DAL, for example `cart` or `messenger_messages`, are now in the same list in Shopware's own `shopware.yaml`, so a project or plugin list adds to them and does not replace them.

### `dal:migration:create` creates translation and mapping migrations and accepts a plugin name

`dal:migration:create` has three new options:

- `--plugin` (`-p`) takes a plugin name, or a unique prefix of it, instead of `--bundle` and `--namespace`, like `database:create-migration`.
- `--auto-translation` also creates migrations for the translation definitions of the given entities.
- `--auto-mapping` also creates migrations for the mapping definitions of their many-to-many associations.

The additional migrations get later timestamps, so they run after the tables they reference.
Foreign keys of mapping definitions use `ON DELETE CASCADE`, like those of translation definitions, because their key columns are `NOT NULL`.

```bash
bin/console dal:migration:create --plugin=SwagExample --auto-translation --auto-mapping swag_example
```

### Extension field classes in migration generation

`dal:migration:create` stops with an error for a field class from an extension that extends a registered DAL field, such as `JsonField`, and is not registered itself.
Such fields now use the column type of their closest registered parent, so the command generates the migration.

### Check a criteria for any filter type by field

`Criteria::hasFilter()` checks whether the criteria has a top-level filter of the given class on the given field, e.g. `$criteria->hasFilter(RangeFilter::class, 'stock')`.
Filters nested in a `MultiFilter` and post filters are not checked.
`Criteria::hasEqualsFilter()` is deprecated and will be removed in 6.9, use `$criteria->hasFilter(EqualsFilter::class, $field)` instead.

### Product comparison exports leave out hidden clearance products

When "Hide products after clearance" (`core.listing.hideCloseoutProductsWhenOutOfStock`) is enabled for the storefront sales channel of a product comparison export, the export now leaves out sold-out clearance products and variants.
Their product pages return 404 in that storefront, so the feed linked to pages that do not exist.
Feeds of shops with this setting enabled contain fewer products after the next generation.

### Larger batches for dynamic product group rebuilds

Dynamic product group rebuilds use batches of up to 50,000 matching products per language.
With OpenSearch enabled, batches are limited by the configured `elasticsearch.index_settings.max_result_window`, which defaults to 10,000.
Larger batches reduce query round trips and increase peak memory per batch.

### Rule Builder: new "Item with longest and shortest side" condition

A new line item rule condition `LineItemDimensionLongestAndShortestRule` (`cartLineItemDimensionLongestAndShortest`) was added. It matches the cart against the longest side plus the shortest side of each individual line item. This condition allows for more precise shipping rules based on the dimensions of the items in the cart.

### MCP endpoints serve the stateless `2026-07-28` protocol revision by default

`shopware.mcp.protocol_era.admin` and `shopware.mcp.protocol_era.store_api` now default to `auto` instead of `legacy`.
`/api/_mcp` and `/store-api/_mcp` answer `server/discover` and stateless `2026-07-28` requests out of the box, next to the handshake revisions up to `2025-11-25`.
MCP clients that use the handshake keep working without changes, and clients on the stateless revision need no session.
On `/api/_mcp`, a `subscriptions/listen` stream of a stateless client holds one PHP worker for up to 25 seconds.
Account for it in `pm.max_children`, and keep `max_execution_time` and the timeouts of proxies in front of PHP above 25 seconds.
One client, an integration or a user, can keep at most `shopware.mcp.listen_streams_per_principal` streams (default 3) open at the same time; a further one gets HTTP 429 with `Retry-After`.
The count is per host with the default `LOCK_DSN=flock`, and across hosts with a shared lock store such as Redis.
`/store-api/_mcp` publishes no notifications and refuses `subscriptions/listen`, so it holds no worker.

A client that speaks both now gets the stateless revision: Claude Code, for example, asks `server/discover` first and stays there.
The stateless revision has no `shopware-toolsets-list` and `shopware-toolset-enable`.
A tool that is not advertised can still be called by name, but a client that calls only advertised tools, Claude Code among them, cannot reach it.
For such a client, select the toolsets in the connector URL, for example `/api/_mcp?toolsets=entity,system-config`, or `?toolsets=all` for the whole allowed catalogue.

To keep an endpoint on the handshake revisions only, set it back in `config/packages/shopware.yaml`:

```yaml
shopware:
    mcp:
        protocol_era:
            admin: legacy
            store_api: legacy
```

### `tools/list` returns the MCP tools sorted by name

`tools/list` of `/api/_mcp` and `/store-api/_mcp` now returns the tools sorted by name, byte-wise, on every protocol revision.
Before, the order followed the registration order, which depended on the plugin load order and on the installed apps.
A stable order lets clients and LLM prompt caches reuse the list.
Clients must not rely on the position of a tool, for example `shopware-tool-search` being first; look tools up by name.
`prompts/list` and `resources/list` are not changed.

### Numeric strings in rule conditions are deprecated

Passing numeric strings to rule condition fields that use `RuleConstraints::float()` is deprecated.
When creating or updating these conditions through an extension or the Admin API, send numbers, for example `12.5` in place of `"12.5"` for a cart amount.

### Time and time zone fields for rule conditions

Two field types were added to `RuleConfig`, so a rule condition can ask for a time or a time zone without its own Administration component:

```php
public function getConfig(): RuleConfig
{
    return (new RuleConfig())
        ->timeField('openingTime')
        ->timezoneField('timezone');
}
```

The time is stored as `HH:mm`, the time zone as an identifier such as `Europe/Berlin`.
A cleared field is stored as `null`.

The "Day of the week" condition (`dayOfWeek`) uses the new field and accepts an optional `timezone`.

### Twig loader cache keys are cached per request

Repeated template loader cache-key lookups are cached until `HierarchyAwareLoader::reset()` when auto-reload is disabled.
Custom loaders that change their cache keys within the same request must reset `HierarchyAwareLoader` after the change.

### App template priorities are independent of versions

With an active storefront theme, app template precedence now follows `template-load-priority` rather than the app version.
With an active storefront theme, apps and plugins in the `@Plugins` group use the same precedence rule: higher numeric priority values take precedence, and equal priorities retain their existing relative order.
Use a higher `template-load-priority` value when an app's storefront templates should take precedence over other extensions in that group.
Explicit positions in the theme's view inheritance continue to determine their placement.
App updates still invalidate compiled templates.

### Company accounts can register without a contact person

`Settings > Login & Registration` gains `nameFieldsRequiredForCompanyAccounts`. It decides per sales channel whether a commercial customer has to name a contact person. The first and last name fields stay visible either way. It defaults to on, so nothing changes until a shop turns it off.

The `firstName` and `lastName` fields of `customer`, `customer_address`, `order_customer` and `order_address` carry the `AllowEmptyString` flag.
An extension that copies them into its own `Required` field needs the flag there too, or it rejects a company account without a contact person.

`customer` and `order_customer` gain a runtime field `displayName`. It holds the person name, or the company when there is no contact person. `CustomerEntity::getDisplayName()` and `OrderCustomerEntity::getDisplayName()` return it once the entity is loaded. Read the name through it instead of joining `firstName` and `lastName`:

```twig
{{ customer.displayName }}
{{ order.orderCustomer.displayName }}
```

The shipped customer and order mail templates, the mail recipient names, the Storefront account pages, the document buyer name and the Administration lists use the display name now. Two migrations rewrite the shipped mail templates a shop has not edited. A template of your own that greets by name needs the same change.

### Doctrine DBAL 4.6

Shopware now requires Doctrine DBAL 4.6, which speeds up SQL parameter parsing.
`dal:migration:create` now explicitly sets the `utf8mb4_unicode_ci` collation when generating a new table.
Extensions that use DBAL schema introspection to convert date or time columns to PHP values now receive `DateTimeImmutable` instances.
See the [DBAL 4.6 upgrade notes](https://github.com/doctrine/dbal/blob/4.6.0/UPGRADE.md#upgrade-to-46) for the affected types and migration guidance.

### Password recovery tokens are no longer stored in plaintext with `v6.8.0.0`

With the `v6.8.0.0` feature flag active, and by default in 6.8, `customer_recovery.hash` holds a keyed digest of the recovery token instead of the token itself.
A copy of the database no longer yields a usable reset link.
The link the customer receives is unchanged.
The recovery of admin users changed with 6.7.17.1 already, see the security fixes of that version.

Nothing changes for shops and extensions that reset passwords through the Store API or the Storefront form.
You are affected if your code:

- writes `customer_recovery` rows itself, or looks a row up by the token.
  With the flag active such rows are not accepted and such lookups find nothing.
  Use the new `CustomerRecoveryService`; it works with and without the flag, so you can migrate now.
- reads `getHash()` of a recovery entity, for example in a custom mail template.
  It returns the digest; build links from `resetUrl` as the core templates do.
- passes the token to `CustomerException::customerNotFoundByHash()`, `customerRecoveryHashExpired()` or the constructors of these exceptions.
  The `$hash` parameter is deprecated, and the token no longer appears in the message or the parameters.

A reset requested before the flag was enabled, or before a rotation of `APP_SECRET`, has to be requested again.
The 6.8 upgrade guide has the details and examples.

### Locale codes in translations resolve to the system language first

When several languages share a locale, for example child languages that inherit from the system language with the same locale, translations written with locale codes as keys (`['de-DE' => ...]`) now go to the system language.
If the system language does not have that locale, they go to a root language before a child language.
Languages of equal priority are resolved by the lowest ID.
Before, the language that was loaded last won.
New entities then failed with `Translation required for system language`, which broke plugin installs and updates, and updates of existing entities wrote the text to the child language.
To write a translation for a child language that shares its locale with another language, use the language ID as key instead of the locale code.

### CSV exports escape values that start a formula

Values in CSV exports that start with `=`, `+`, `-`, `@`, a tab, a carriage return or a line feed, or with the full-width `＝`, `＋`, `－` or `＠`, now get a single quote (`'`) in front.
A value that already starts with quotes followed by one of these characters gets one more quote.
Spreadsheet applications then show such a value as text instead of running it as a formula.
This also applies to the file of invalid records that an import creates.
The header row and plain numbers such as `-2` stay unchanged.
Integrations that read exported files themselves see the added quote.

`CsvReader` removes one quote in front of a value that starts with one of these characters, in every imported file.
An exported file therefore imports with its original values, and a value such as `'+49 30 123456` in a file made by hand is imported as `+49 30 123456`.

CSV exports and imports now quote values as defined in RFC 4180, like spreadsheet applications do: a backslash is a plain character, and every double quote in a value is doubled.
Files exported by an earlier version that contain a backslash right before a double quote, for example a JSON custom field with a quote in its text, are read differently.
Export such files again, or import them once with `escape` set to `\` in `config.parameters` of `POST /api/_action/import-export/prepare`.
Do not store the parameter in the profile config: exports no longer use an escape character, so a profile with this setting misreads its own new exports.

### Media cache invalidation uses bounded batches

Reindexing or updating media shared by many products uses bounded batches to reduce worker memory usage.
Large updates can call `CacheInvalidator::invalidate()` multiple times, and dispatch multiple `InvalidateCacheEvent` events when invalidation is immediate.
Delayed invalidation still requires enough capacity to store and process the resulting tags.

### Covering index for media ID scans

The migration adds a secondary index on `media(id)` for DAL indexing jobs.
Allow time and disk space for the online index build on large catalogs.
For non-versioned entities iterated by a single UUID `id`, extensions can pass the name of an ID-only secondary index to `new PrimaryKey(iterationIndex: 'idx_example_id')`.

### Indexes for the payment and delivery status filters in the order list

Filtering the Administration order list by payment or delivery status read the whole `order` table on large shops.
The migration adds `idx.order.primary_order_transaction` on `order(primary_order_transaction_id, primary_order_transaction_version_id)` and `idx.order.primary_order_delivery` on `order(primary_order_delivery_id, primary_order_delivery_version_id)`.
It builds them online with `ALGORITHM=INPLACE, LOCK=NONE` and skips an index when another index on `order` already starts with the same two columns.
The build waits for running queries on `order` to finish, and new queries on `order` (including checkout) wait behind it in the meantime.
On large shops, run it at a quiet time or create the indexes before the update:

```sql
ALTER TABLE `order`
    ADD INDEX `idx.order.primary_order_transaction` (`primary_order_transaction_id`, `primary_order_transaction_version_id`),
    ADD INDEX `idx.order.primary_order_delivery` (`primary_order_delivery_id`, `primary_order_delivery_version_id`),
    ALGORITHM=INPLACE,
    LOCK=NONE;
```

### Index for finding videos by MIME type

Deleting media no longer reads the whole `media` table to find videos that use the deleted file as cover or caption.
The migration adds the index `idx.media.mime_type` on `media(mime_type)`.
Extensions that filter media by type should use `new PrefixFilter('mimeType', 'video/')` instead of a `ContainsFilter`, which cannot use the index.

### Sort collections using precomputed values

`Collection::sortBy($compute, $flags)` computes each element's sort value once and sorts the collection in place while preserving keys.
Return a scalar sort value and optionally pass a PHP sorting flag such as `SORT_NATURAL | SORT_FLAG_CASE`.
Equal values retain their original order.
For search results, call `$result->getEntities()->sortBy(...)`.
Calling `sortBy()` directly on `EntitySearchResult` is deprecated with its other collection methods and is removed in 6.8.

### Media thumbnails are available immediately after a write

Read `media.thumbnails` through the DAL.
The `MediaIndexer` service and its `media.indexer` CLI name are deprecated and perform no work.
Projected thumbnail data is hydrated using `MediaThumbnailDefinition`.
Extensions that rely on thumbnail-loaded subscribers should request the explicit association.
`MediaIndexerEvent` is deprecated and is no longer dispatched.
Subscribe to `media.written`, `media.deleted` or `ThumbnailGeneratedEvent` depending on the change you need to observe.
Remove direct calls to `CacheInvalidationSubscriber::invalidateMedia()`; DAL media writes invalidate affected caches automatically.

The regular 6.7 migration clears cached values in `media.thumbnails_ro` in batches.
During a rolling deployment, instances still running the previous version can return empty thumbnail collections for cleared rows, and old media indexer workers can repopulate the cache.
On large media catalogs, allow time for the database writes and subsequent InnoDB purge.

### UUID cursor pagination for entity indexing

With either the `v6.8.0.0` or `PERFORMANCE_TWEAKS` feature flag enabled, indexing iterators use UUID cursors for entities whose only primary key is `id`, avoiding increasing row offsets during large rebuilds such as the Administration media search index.
This becomes the default in Shopware 6.8.
Extensions consuming `IterableQuery::getOffset()` or entity indexing messages must treat the offset as an opaque cursor that can contain a hex UUID string as well as an integer.
Previously queued row-offset cursors remain supported.
Update all indexing workers before starting new indexing runs that produce UUID cursors.

### Search config cache is kept per language

`CachedSearchConfigLoader` now caches the search config per language id chain and tags each entry with `CachedSearchConfigLoader::CACHE_KEY`.
It also adds that tag to the HTTP cache of the current request.
Writing or deleting a search config or a search config field invalidates that tag, and so does removing a custom field from the search or resetting the excluded terms in the Administration.
Deleting the cache item `CachedSearchConfigLoader::CACHE_KEY` no longer clears the cached config.
Invalidate the tag instead.

### Shared hydration of cheapest-price containers

Hydrated `CheapestPriceContainer` instances share array data through copy-on-write.

`Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer` will become final in 6.8.
Use the core container directly instead of subclassing it.
Its instances are PHP-serialized into `product.cheapest_price`, including their concrete class names.
Persisting a plugin-defined subclass makes stored prices depend on that plugin's classes remaining available after uninstall.
Plugins that persist subclasses must stop writing them and regenerate affected cheapest-price data with the standard product indexer before removing those classes.

### Faster DAL writes

DAL writes avoid redundant database queries for versioned entities and translations.
Local benchmarks on a catalogue with three million products showed approximately 20% lower write times without indexing on MySQL and MariaDB.

### Hydrator overrides and optimized hydration paths

Generated hydrators such as `ProductHydrator` no longer call `EntityHydrator::translate()`, so overrides of that method in their subclasses are no longer invoked.
The single-language fast path for standard translated custom fields without inheritance bypasses `EntityHydrator::mergeJson()`, so overrides are not invoked on that path.
Review custom hydrator subclasses that rely on either override.

### Import updates existing one-to-one associations without their id

The import now updates the existing entity of a one-to-one association whose foreign key lives on the associated entity, for example `order.orderCustomer` or an entity extension referencing `product_id`, when the CSV contains the parent's id but leaves out the associated entity's id or leaves its column empty.
Before, it tried to create a second associated entity and the row failed.

### Delegated user profile updates

Admin API callers with `user:update` can update other users' profile fields and non-administrator usernames again.
Changing another user's password or email still requires administrator privileges.
Changing an existing administrator's username or active state also requires administrator privileges.
The delegated user-management boundary is documented in [the authorization decision](adr/2026-12-03-delegated-user-management-boundary.md).
Restrictions on deleting users and managing their access keys remain unchanged.
The user field `lastUpdatedPasswordAt` is server-managed and write-protected.
API clients must omit it from user write payloads.
The `mcpAllowlist` fields on users and integrations are write-protected.
API clients must update them through the dedicated MCP allowlist endpoints, which require both the allowlist action privilege and the corresponding entity update privilege.

### Moving a category re-indexes its products

Changing the `parentId` of a category now queues the product indexer for all products assigned to that category or one of its descendants.
Before, `product.categoryTree` and `product.categoriesRo` kept the old parents, so listings and "line item in category" rules were wrong until the products were re-indexed.
Integrations that called `POST /api/_action/index-products` after moving a category no longer need to.
The Administration category tree no longer sends these requests after a drag and drop.
Its `syncProducts()` and `indexProducts()` methods and its `productRepository` computed property are deprecated and will be removed in 6.8.

### Memoized product search configuration

Product search configuration is now memoized for each language fallback chain within a request or indexing message instead of using the persistent cache.
The `CachedSearchConfigLoader` service was removed; inject or decorate the `SearchConfigLoader` service instead.
The PHP class is deprecated and will be removed in 6.8.

### Configurable DAL indexing batches

Product and category indexing after DAL writes, including product indexing after category moves, now uses up to 500 IDs per message instead of 50 by default.
Core DAL indexers use the same setting during full reindexing.
Set `SHOPWARE_DAL_INDEXING_BATCH_SIZE` to a positive integer, for example to restore the previous limit:

```dotenv
SHOPWARE_DAL_INDEXING_BATCH_SIZE=50
```

The environment variable defaults to 500 and supplies the default for `shopware.dal.indexing_batch_size`.
During MySQL and MariaDB connection setup, the session's `eq_range_index_dive_limit` is raised to at least the environment variable's value plus one, capped at 4294967295.
An existing value of zero (unlimited) or a higher threshold is preserved.
Use the environment variable to keep batching and session tuning aligned; overriding `shopware.dal.indexing_batch_size` directly does not change the connection setting.

The setting applies to synchronous and queued DAL indexing.
Larger messages can require more memory and make individual synchronous writes take longer.
Product and category updaters also use this setting for entity read and write batches, including search keywords, variant listings, category trees, breadcrumbs, ratings, cheapest prices, product-stream mappings and SEO URL generation.
SEO-template regeneration messages use the same setting.
Product-stream search pages retain their separate limit and remain capped by the OpenSearch result window.
Admin OpenSearch uses it to decide whether document changes include variants immediately or leave them to queued inheritance updates.
`IteratorFactory::createIterator()` still defaults to 50 IDs and accepts an explicit limit.
Custom indexers can inject `shopware.dal.indexing_batch_size` and pass it as the limit to follow the configured batch size.
Elasticsearch and OpenSearch retain their separate settings for search-index iteration and message batches.

`ProductIndexer::UPDATE_IDS_CHUNK_SIZE` is deprecated and retains its previous value of 50 until removal in 6.8.
Use `ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE` for the default of 500, or inject `shopware.dal.indexing_batch_size` when the configured value is needed.

### Environment-specific bundle and plugin configuration

Inline `when@prod` and `when@test` blocks in bundle and plugin configuration now apply in the matching environment.
PHP configuration files also receive the current environment through `$container->env()`.
Check existing environment-specific configuration that was previously ignored, including Monolog handler levels.

### Product comparison exports can include inactive products

Product comparison exports have a new switch "Export inactive products", stored in the new `includeInactiveProducts` field of the `product_export` entity.
When it is on, the export also contains inactive products that are visible in the storefront sales channel, for scheduled, live and CLI generation and for the preview.
It is off by default, so existing exports do not change.
The default templates derive availability from stock only, so an inactive product in stock is exported as available; check `product.active` in the template to mark it as unavailable.
Plugins that add their own `ProductAvailableFilter` in a `ProductExportProductCriteriaEvent` subscriber to export inactive products can use the switch instead.
The `--include-inactive` option of `product-export:generate` is unchanged: it still only selects exports of inactive sales channels.

### Product comparison exports without products

`product-export:generate` now writes a feed with only the header and footer for an export whose dynamic product group matches no products, instead of failing with `CONTENT__PRODUCT_EXPORT_EMPTY`.
The feed replaces the previous file, and the command goes on with the remaining exports.
The export still logs a warning that it found no products.
`ExportBehavior` has a new `allowEmpty` option for this: when it is set, `ProductExportGenerator::generate()` returns the header and footer instead of throwing.
The command, the scheduled task and the Store API route below set it.
The feed without products is not validated, so checks that need at least one product, such as the one for the provider `google`, do not reject it.
The preview in the Administration does not set `allowEmpty` and still reports an export without products as an error.
Decorators of `ProductExportGeneratorInterface` should handle the option in the same way.

### Regenerating a document keeps its deep link and its stored files

`DocumentGenerator::generate()` with the id of an existing document now keeps the document's deep link code and its stored PDF and HTML files, and renders only the file type that is missing.
While a stored file is kept, the document also keeps its order version and config.
The missing file is rendered from the current order.
To get fresh files for an existing document, generate a new document instead of regenerating it.
### Company tax exemption accepts VAT IDs from other EU member states

The new *Shop owner's country* setting in Settings > Basic information (`core.basicInformation.sellerCountryId`, per sales channel) names the EU member state the goods are dispatched from.
While it is empty or lies outside the EU, the exemption works as before.
Administrators allowed to change the system settings see a one-time notification after the update that asks them to set it.
New installations get no notification and have to set it themselves.

For EU deliveries with *Tax-free (B2B)* enabled for the delivery country:

- A VAT ID of any other EU member state is exempt.
- A delivery within the shop owner's country is never exempt.
- A customer with a VAT ID of the shop owner's country is not exempt and is taxed with the tax rules of the shop owner's country instead of the delivery country.
- Invoices, cancellation invoices and credit notes print the intra-community delivery note for exactly the orders the cart exempted, together with the customer's VAT ID, also with *Display customer VAT ID* off.
- Their ZUGFeRD and XRechnung XML uses VAT category `K` with the exemption reason code `VATEX-EU-IC` and the text "Intra-community supply", and contains the customer's VAT ID and the delivery address, also with the *"intra-Community delivery" label* setting off.
  The XML keeps VAT category `Z` as before if the document settings have no *VAT-ID*, if none of the VAT IDs saved on the order is a VAT ID of an EU member state with its country code in front, or if the shipping address has no zip code.

*Tax-free (B2C)* is unaffected, except that a private customer's cart whose products are all digital reads it from the billing country.

Digital products are not physically shipped.
For a cart whose products are all digital (`product.type` is `digital`), the rules above therefore read the billing address instead of the shipping address, if the shop owner's country is in the EU.
A custom line item counts like a product: unless its `productType` payload is `digital`, it is shipped and the cart keeps the shipping address.
Such a cart of a business customer is taxed with the tax rules and the *Tax-free (B2B)* setting of the billing country, also if that country is outside the EU or has *Tax-free (B2B)* disabled.
Such a cart of a private customer is taxed with the tax rules and the *Tax-free (B2C)* setting of the billing country.
A tax-free shipping address never exempts it, because the order has no shipping address a document could state.
All other carts keep the shipping address.
The order recalculation in the Administration decides such orders by the order's billing address.
Invoices, cancellation invoices and credit notes of such an order of a business customer print the note "Reverse charge" (German "Steuerschuldnerschaft des Leistungsempfängers") and the customer's VAT ID instead of the intra-community delivery note, if the cart exempted the order for an EU billing country.
The VAT ID is printed even with *Display customer VAT ID* off.
The *"intra-Community delivery" label* document setting switches both notes.
The ZUGFeRD and XRechnung XML of these documents uses VAT category `AE` with the exemption reason code `VATEX-EU-AE` and the text "Reverse charge", and contains the customer's VAT ID, also with the *"intra-Community delivery" label* setting off.
It keeps VAT category `Z` as before if the document settings have no *VAT-ID* or if none of the VAT IDs saved on the order starts with the code of an EU member state.

Limitations:

- The goods are assumed to leave from one country per sales channel.
  Warehouses in other countries are not covered.
- A VAT ID of the shop owner's country wins over every other VAT ID of the customer, because an order does not record which VAT ID the customer used.
- The ZUGFeRD and XRechnung XML of tax-free orders that are neither intra-community deliveries nor reverse-charge orders of digital products, for example orders to third countries or of tax-free customer groups, keeps VAT category `Z`.
- Apart from the billing address, digital products follow the same rules as goods.
- A cart with physical and digital products is decided by the shipping address.
- Product prices outside the cart, for example in listings and on detail pages, use the shipping address for digital products as well.

Plugins can lift the first two with the extension events below.

Independently of the setting:

- A customer counts as a business based on `accountType` instead of a non-empty `company`.
- `store-api/account/register` and `store-api/account/change-profile` accept a VAT ID of any EU member state for an EU billing country with *Check VAT ID pattern* enabled.
  The Storefront registration and profile forms check the same rule while the customer types.
- The Administration blocks saving a business customer whose VAT ID is missing although required, or does not match with *Check VAT ID pattern* enabled.
- The new `customer.vatIdCountryId` field (association `vatIdCountry`) holds the country of the first VAT ID and is updated on every write of `vatIds`.
  It is not available via the Store API.
  Existing customers keep `null` until their VAT IDs are written again.
- The cart hash also covers the active billing and shipping address (id, country, country state, zip code, city) and the customer's account type, company and VAT IDs.

For extension developers:

- Two extension events decide the exemption, the tax country and how documents state the exemption:
  - `ResolveDispatchCountryExtension` (`checkout.tax.resolve-dispatch-country`) returns the id of the country the goods are dispatched from.
  - `ResolveVatIdsExtension` (`checkout.tax.resolve-vat-ids`) returns the VAT IDs that count, by default all VAT IDs of the customer, or the ones saved on the order for documents.

  Both carry the sales channel id, the `taxCountry`, the customer and, for documents, the order.
  The `taxCountry` is the delivery country.
  When a customer's billing address is not the shipping address, `ResolveDispatchCountryExtension` is dispatched once more with the billing country as `taxCountry`, for a business customer `ResolveVatIdsExtension` as well.
  Only a cart whose products are all digital uses that result.
  Documents of a business customer's order whose products are all digital dispatch them with the order's billing country.
  The tax rules are fixed when the sales channel context is built, before there is a cart, so the cart content cannot decide the dispatch country.
- `AbstractDocumentRenderer::isAllowIntraCommunityDelivery()` and `isValidVat()` are deprecated and will be removed in 6.8.0.
  Custom document renderers should inject the new public service `IntraCommunityTaxResolver` and call `isIntraCommunityDelivery($order)` instead; it only returns `true` for tax-free orders.
  It returns `false` for orders of business customers whose products are all digital, which print the reverse-charge note instead if the shop owner's country is in the EU: call `isReverseCharge($order)` for those and pass the result to the templates as `reverseCharge`.
- E-invoices take the intra-community decision from `isIntraCommunityDelivery()`, and for orders whose cart was decided by the billing address the reverse-charge decision from the same rules applied to the billing address.
  Both write the first VAT ID returned by `ResolveVatIdsExtension` that starts with the code of an EU member state as the buyer's VAT ID.
  Extensions that set VAT category `K` or `AE`, the buyer's VAT ID or the delivery address themselves, for example in a `ZugferdInvoiceGeneratedEvent` listener, should remove that workaround, otherwise the XML may contain them twice.
- The new Twig block `document_reverse_charge` in `documents/includes/payment_shipping.html.twig` prints the reverse-charge note (snippet `document.reverseCharge`) when `config.reverseCharge` is `true`.
- `TaxDetector` has a new constructor argument.
  Decorate `AbstractTaxDetector` instead of replacing the service.
- Templates overriding the `document_recipient` block should read `customer.vatIds` instead of `customer.customer.vatIds`.
- The Storefront form validation reads `data-form-validation-<rule>-message` before `data-form-validation-error-message`.
  Themes overriding `address-personal-vat-id.html.twig` should switch to `data-form-validation-pattern-message` and keep the new `data-eu-vat-id-patterns` attribute.
- The new Twig function `sw_eu_vat_id_patterns()` returns the VAT ID patterns of all EU member states.
- `CountryStateSelectPlugin::_getFormFieldToggleInstance()` and `_onFormFieldToggleChange()` are deprecated and will be removed in 6.8.0.

### Documents and order flows use the order language whatever the Administration content language

Document renderers now load the order in its own language, then that language's parent, then the system language.
Flows and other listeners of order, transaction, delivery, capture and capture refund status changes get the same language chain in their context.
App webhooks for these events send order data translated through that chain.
The content language selected in the Administration is no longer part of that fallback, so translated data such as country, shipping method and payment method names no longer goes missing when that language has no translation.
Status mails are no longer refused when that language has no translation of the mail template.
A custom renderer that extends `AbstractDocumentRenderer` can build the same chain from a `getOrdersLanguageId()` row with `getOrderLanguageIdChain()`.

### Flows generate the delivery note of the shipment that changed

When an order has more than one shipment, the Flow Builder action "Generate document" (`action.generate.document`) creates the delivery note of the shipment the flow carries as `orderDelivery`, for example on the delivery state triggers.
The note lists only that shipment, like a note generated with `custom.orderDeliveryId`.
Orders with one shipment and flows without a delivery get the note of the whole order as before.

### Price sorted listings can display the variant that determines the position

The new listing setting `core.listing.ignoreMainVariantOnPriceSorting` ("Ignore main variant on price sorting") is disabled by default.
When it is enabled, product listings, search results, cross-sellings and product stream sliders sorted by price ignore the main variant or main product selected in the "Storefront presentation > Product listings" configuration, like `core.listing.findBestVariant` does for search results.
Each product displays the variant that determines its position instead: the cheapest matching variant when sorted ascending, the most expensive matching variant when sorted descending.

The Store API shop settings expose the setting as `listing.ignoreMainVariantOnPriceSorting`.

The new criteria state `Criteria::STATE_SORTING_RANKED_GROUPING` makes the DBAL searcher represent each group by its first entity in sorting order.

### Storefront search aggregations skip the score calculation

When the product search runs on MySQL with OR logic, the listing aggregations of the search result no longer repeat the score calculation.
For this, the search now only matches search keywords with a ranking of at least 1.
This does not apply when the criteria has a `term` or score queries that the product search did not add, for example a boost of an extension: then the search and its aggregations work as before.
Rankings in the search configuration are whole numbers, so keywords with a positive ranking from the configuration still match.
Keywords with a ranking of 0 never added to the score, so for them the search results stay the same.
Keywords with a negative ranking no longer lower the score, so a negative ranking in the search configuration no longer moves products down or out of the search result.
A custom keyword analyzer that writes rankings between 0 and 1 must scale them to at least 1, or the search no longer finds products by those keywords.

### Twig `set` values with a ternary or fallback resolve each path separately

The Twig variable parser for product export and SEO URL templates joined all paths of a `{% set %}` value into one path.
A template such as `{% set url = product.cover ? product.cover.media.url : '' %}` therefore made the product export load the association `cover.product.cover.media`, so every exported product was loaded again through its cover, which made the export slow and memory hungry.
A `{% set %}` variable now resolves to each possible value, for example both sides of `product.cover.media ?? product.manufacturer.media`.
Later accesses, filters like `|first` or `|last`, and `{% for %}` loops load the nested associations of each value.
Template authors don't need to change anything.

### PHPUnit 13 allowed

The platform's development dependency on PHPUnit now allows version 13 next to version 11.
A fresh `composer install` on PHP 8.4.1 or newer resolves PHPUnit 13, older PHP versions keep PHPUnit 11.
If your extension's test pipeline runs the platform's `vendor/bin/phpunit`, make the tests pass on both versions, or require the PHPUnit version you expect in your extension and use that installation.

Tests written for PHPUnit 11 typically break on PHPUnit 13 in three ways:

- Docblock annotations such as `@dataProvider`, `@covers` or `@group` are ignored since PHPUnit 12.
  Use the PHP attributes instead, which PHPUnit 11 supports as well.
- Mock builder methods that PHPUnit 11 deprecated are removed, for example `addMethods()`, `getMockForAbstractClass()` and `getMockForTrait()`.
- New notices, warnings and deprecations are reported, for example for a mock object without expectations, for `with()` without `expects()`, and for a data set with more arguments than the test method accepts.
  PHPUnit 13 fails a run on its own warnings by default, and on notices and deprecations with `--fail-on-phpunit-notice` and `--fail-on-phpunit-deprecation`.

### Cart deliveries and transactions have an identifier

`Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery` and `Shopware\Core\Checkout\Cart\Transaction\Struct\Transaction` take a new last constructor argument `identifier`, read through `getIdentifier()`.
It names the delivery or transaction within the cart like the id of a line item: it is unique in the cart, and the same delivery or transaction gets the same identifier again in the next calculation.
Whoever builds a delivery or transaction sets it, for example an extension that splits deliveries per warehouse can use the warehouse id.
The delivery and transaction core builds use `Delivery::DEFAULT_IDENTIFIER` and `Transaction::DEFAULT_IDENTIFIER` (`default`), and a shipping discount delivery gets the identifier of the delivery it discounts, followed by `-` and the id of the discount line item.
A delivery or transaction without an identifier can not be addressed, and neither can the shipping discount delivery of such a delivery.

The identifier is stored on the order delivery and order transaction and restored when an order is converted back to a cart, so editing or recalculating an order keeps it.
Order deliveries and order transactions that did not come from a cart delivery or transaction have no identifier, for example those of orders placed before this release or the transaction a payment method change adds after checkout.
Converting such an order to a cart names them by their order delivery or order transaction id, and so it does for a delivery or transaction that repeats the identifier of an earlier one in the order.
Recalculating the order stores that id as their identifier, for transactions only while the order is awaiting payment.
Not passing an identifier is deprecated, it becomes required in 6.8.
Converting a cart that holds two deliveries or two transactions with the same identifier to an order is deprecated too, it throws an `OrderException` in 6.8.

### Google product export templates export the price of the minimum quantity

The Google body templates now export the price of the first quantity tier in `<g:price>`, the price of the minimum purchase quantity, instead of the last tier.
A migration updates stored Google templates that are unmodified shipped versions.
If you customised your Google body template, replace `product.calculatedPrices.last` with `product.calculatedPrices.first`.

### Feed URLs of cron-generated product exports no longer run the export

When a product export has "Generate via scheduler" enabled and its feed file does not exist yet, the feed URL no longer generates the export inside the request.
It responds with `404` and the error code `CONTENT__PRODUCT_EXPORT_NOT_GENERATED` until the scheduled task has generated the file.
Make sure that the scheduled tasks and the message queue run, or run `bin/console product-export:generate --force <storefront-sales-channel-id> <product-export-id>` once after you create such an export.
The scheduled task now also generates these exports when their storefront sales channel is inactive.
Changing such an export no longer deletes its feed file, unless you change its file name, access key, encoding or file format.
The feed URL serves the previous file until the scheduled task has generated the new one.
If the export contains no products, the scheduled task writes a feed file with only the header and footer, instead of keeping the previous file.
Exports with the interval "Live" are still generated on every request.
On large catalogs, the export could not finish within a request, and every attempt put load on the database.

### `AbstractProductStreamBuilder` can be autowired

`Shopware\Core\Content\ProductStream\Service\AbstractProductStreamBuilder` is now a service alias for `ProductStreamBuilder`.
Type-hint it instead of the deprecated `ProductStreamBuilderInterface`, which is removed in 6.8 together with `buildFilters()`.
Call `enrichCriteria()` instead of `buildFilters()`.
The `frosh/shopware-rector` rules migrate both automatically.

### Blocked shipping method errors reference their deliveries

`ShippingMethodBlockedError` now lists the identifiers of the cart deliveries blocked for its shipping method.
Read them with `getDeliveryIdentifiers()`, or as `deliveryIdentifiers` in the error parameters of the Store API cart, and match them against the `identifier` of the cart deliveries.
The error id does not change, so a shipping method blocked for several deliveries raises one error that lists all of them.
When several raisers block the same shipping method, like the delivery calculator, a cart validator and the checkout gateway, the `ErrorCollection` keeps one error with the deliveries of all of them.
Deliveries without an identifier and deliveries with negative shipping costs, like shipping discounts, are left out of the list.
The list is empty when the error is not tied to a delivery.
When your extension raises this error for specific deliveries, build it with `ShippingMethodBlockedError::forDeliveries()`, which leaves out the same deliveries, or pass `deliveryIdentifiers` yourself.
### Product indexing only writes rows that changed

The product indexer no longer clears and rebuilds the denormalized data it maintains.
Category assignments (`product_category_tree`), dynamic product group mappings (`product_stream_mapping`), search keywords (`product_search_keyword`), `product.cheapest_price` and the variant `product.display_group` are compared against the stored state, and only the differences are written.
For products that did not change, nothing is written to these tables and columns, which reduces write and replication load on large catalogs.
`product.updated_at` is still set for every indexed product.

The indexed result is unchanged.
If a database trigger, a binlog based replication or a CDC pipeline observes these tables for row churn, expect far fewer events: unchanged rows are no longer deleted and re-inserted on every run.

### Orders know whether they are test orders

Orders have a new field `isTest`, which only the system scope can write: the Admin API and the Sync API cannot change it in either direction.
`OrderConverter::convertToOrder()` adds `isTest: true` while the sales channel context has the state `Shopware\Core\Checkout\TestOrder\CheckoutTestMode::STATE` (`test-mode`); live orders carry no `isTest` key.
Code that writes converted order data itself, for example from a `CartConvertedEvent` listener, has to write in `Context::SYSTEM_SCOPE` when the key is present.
`OrderConverter::assembleSalesChannelContext()` now takes the state from the order: it adds it for test orders and removes a caller's state for live orders.
Payment handlers run in the order's mode as well, also in `recurring()` and `refund()`.
Payment handlers read `isTest` from the transaction's order, and before the order exists from the state.
Test orders leave stock and product sales untouched.
Extensions that change stock or sales themselves, for example on `CheckoutOrderPlacedEvent`, should skip orders with `isTest`.
Test orders don't count as promotion redemptions.
Extensions that count redemptions themselves should skip orders with `isTest`.
Test orders are left out of a customer's `orderCount`, `orderTotalAmount` and `lastOrderDate`, the statistics in the Administration, the order telemetry metrics and the usage data.
The usage data also leaves out what belongs to a test order, such as its line items, and records of other collected entities whose own `isTest` field is `true`.
Extensions that keep their own order statistics should skip orders with `isTest`.
Documents of test orders take their numbers from `Shopware\Core\Checkout\TestOrder\TestOrderDocumentNumberGenerator::generate()` instead of a document number range.
`Shopware\Core\Checkout\Document\Service\DocumentGenerator` passes that number to the renderers as `documentNumber` in the operation config, so renderers of plugins that take a given `documentNumber` need no change.
Code that calls a document renderer without the `DocumentGenerator` still draws from the number range.
The new flow rule `orderIsTest` (`Shopware\Core\Content\Flow\Rule\OrderIsTestRule`) matches orders by their `isTest` flag.
Mails whose template data has a test order under the key `order` get the subject prefix `[TEST] `.
The default order export profile has a new last column `is_test`: `1` for test orders, `0` for all others.
Your own export profiles stay unchanged; map `isTest` in them to get the column.

### Cache values are read in the format they were written

`CacheValueCompressor::uncompress()` detects whether a stored value is zstd compressed, gzip compressed or plain serialized data, and decodes it accordingly.
The configured `shopware.cache.compress` and `shopware.cache.compression_method` settings only decide how new values are written.
Changing these settings no longer requires clearing the object cache.
A value in an unknown format now throws an `AdapterException` instead of returning `false`.

### Subscription IDs on `RecurringDataStruct`

`RecurringDataStruct::getSubscriptionIds()` returns the IDs of all subscriptions a payment belongs to.
It replaces the deprecated `getSubscriptionId()`, which only describes a single subscription.
Payment handlers can identify the subscriptions with it instead of relying on classes of a subscription extension.

### PHPStan checks the annotations of MCP tools

PHP tools of plugins and bundles declare the hints `readOnlyHint` and `destructiveHint` with the `annotations` argument of `#[McpTool]`.
The new PHPStan rule `shopware.mcpToolAnnotation` of the Shopware static analysis rules checks them against the privileges of the tool, which are the ones of its `#[McpToolRequires]` attributes and the literal ones it checks with `requirePrivilegeResult()`.
It reports a tool whose privileges are all `:read` but that sets no `readOnlyHint`, a `readOnlyHint: true` tool with a write privilege, and a `destructiveHint: false` tool with a `:delete` privilege.
Set `readOnlyHint: true` when the tool changes nothing, or `readOnlyHint: false` explicitly when it changes session state or other data no privilege covers.
Until 6.8.0 the rule only runs on Shopware's own code; add `Shopware\Core\DevOps\StaticAnalyze\PHPStan\Rules\McpToolAnnotationRule` to the `rules` of your PHPStan config to check your tools now.

### MCP tool search finds the entity tools by entity name

`shopware-tool-search` on `/api/_mcp` now recognises entity names in a query, such as "products" or "shipping methods".
The tools that take an entity as a parameter, such as `shopware-entity-aggregate`, match these names when the caller may run them on that entity, and each such result names the entity to pass in a new `entity` field.
The entity name does not rank these tools higher; the other words of the query decide between them, so "count products" now finds `shopware-entity-aggregate` first and "delete customer" finds `shopware-entity-delete` first.
A field of a named entity matches the same way, so "average price of a product" also finds `shopware-entity-aggregate` first.

The search also matches whole words only, so "count" no longer matches "account", and a query of only filler words, such as "the", returns no result.
A verb still matches its past or progressive form, so "cancel" matches "cancelled".
A few everyday verbs match as the verb the tools use, so "remove a customer" finds `shopware-entity-delete` and "rename a category" finds `shopware-entity-upsert`.
The first sentence of a tool description weighs more than the rest, and "how many" and "number of" read as "count".
The words of a date range, such as "last month" or "today", are ignored like filler words.
A tool must match more than half of the words of a query of up to five words, so "maintenance mode status" no longer returns a tool that only shares the word "status"; it returns no result instead.
Of a longer query, a tool must match at least two words.
If an app or plugin tool relies on a word that only a later sentence of its description names, move that word to the first sentence.
### MCP tool errors carry a code and a pointer to the field

A failed MCP tool call now reports a stable `code`, and for a failed write the `pointer` to the field and the `recordIndex` of the record.
Clients on protocol revision 2025-06-18 and later read them from `structuredContent.error`, older clients from the `pointer` and `recordIndex` keys next to `code` in the legacy envelope.
The new codes are `validation_failed`, `required_field_missing`, `reference_not_found`, `duplicate_value`, `delete_restricted`, `write_failed` and `internal_error`; `src/Core/Framework/Mcp/docs/error-codes.md` lists them all.
A write that fails for several fields or records returns `write_failed` with every failure under `details.violations`.

An exception a tool does not handle no longer ends as a JSON-RPC `-32603` error, and the message of a database exception is no longer sent to the client.
`McpToolResultReferenceHandler` turns it into an `isError` result with the code `internal_error`, and the cause is logged on the `mcp` channel.
Exceptions of the MCP SDK, such as `ToolCallException`, are not changed.
`McpToolResponse::executeWithDryRunResult()` rolls back and rethrows the exception of the operation, so a dry run fails with the same error as the write.
`McpToolError` has two new constructor arguments, `pointer` and `recordIndex`, which default to `null`.

### MCP write tools reject unknown and read-only fields

`shopware-entity-upsert` checks every key of the payload against the entity definition before it writes or starts a dry run, including association payloads and `translations`.
A typo such as `manusfacturerId` used to be dropped by the DAL while the tool reported a success; it now fails the whole call, in a dry run and in a real write alike.
An unknown field has the code `unknown_field` and names the closest writable field in `details.suggestion`.
A field that cannot be written has the code `read_only_field`: it is write-protected for the scope of the request, computed, filled at runtime, or a timestamp the DAL maintains: `updatedAt`, and `createdAt` on a record that already exists or is nested, while the `createdAt` of a record the write creates is accepted.
Both carry the `pointer` to the field and the `recordIndex`, and every failure of the payload is reported at once under `details.violations`, each with its own `suggestion` or `reason`.
The content of JSON fields such as `customFields` is not checked, and the Admin API and the Sync API are not changed.
An unknown entity name on any `shopware-entity-*` tool names the entity the caller most likely meant in the message and in `details.suggestion`, for example `product_manufacturer` for `manufacturer`.
The codes are listed in `src/Core/Framework/Mcp/docs/error-codes.md`.

### MCP dry-runs have no side effects outside the database

A dry-run of `shopware-entity-upsert` and `shopware-entity-delete` rolls the write back and now also keeps everything that reacts to the write from running.
The written events of `create()`, `update()`, `upsert()`, `delete()` and `clone()` of `EntityRepository` are not dispatched, and the callbacks registered with `addSuccess()` of `EntityWriteEvent` and `EntityDeleteEvent` do not run.
`createVersion()` and `merge()` are not covered: the `VersionManager` still dispatches their written events, so a dry-run should not create or merge versions.
So there is no cache invalidation, no indexing and no search cluster update either.
Webhooks of apps and of users are not delivered or queued, with and without `WEBHOOKS_REWORK` and whether the admin worker is enabled or not.
Messages dispatched on the message bus are dropped, the `MailSender` sends no mail, and a sync with `Context::DRY_RUN` dispatches no written events.

During a dry-run the context carries the new state `Context::DRY_RUN` next to `Context::SKIP_TRIGGER_FLOW`.
Code that reacts to a write in another way than through these paths, for example by calling an external system from a listener of `EntityWriteEvent`, should check `$context->hasState(Context::DRY_RUN)`.

A dry-run therefore does not match the real write in every detail.
Success callbacks that only write to the database and the indexers, which keep the tree path, the child count and inherited values up to date, do not run either.
A failure in one of them is not reported by the dry-run, and later records of a batch dry-run see this derived data as it was before the write.

### MCP tool for bulk writes through the Sync API

The Admin API MCP server (`/api/_mcp`) has a new tool `shopware-entity-sync` in the `entity` toolset.
It takes the operations of the Admin API sync endpoint (`POST /api/_action/sync`), so a client can write and delete many records, also on several entities, in one call.
`dryRun` defaults to `true`: the whole batch runs in one transaction that is rolled back, so references between its operations are checked and nothing leaves the transaction.
The result lists, for every record, whether it was inserted, updated or deleted.
An error in a record, such as an unknown or read-only field or a value the DAL rejects, names the operation, the record and the field.
An error the database reports for the whole write, such as a duplicate product number, names none of them.
`indexingBehavior` accepts `use-queue-indexing`; `disable-indexing` is rejected.
`skipTriggerFlow` works like the `sw-skip-trigger-flow` header.

The tool needs the `create`, `update` or `delete` privilege of every entity its operations write, also for a dry run.
A field an entity does not have, or one that cannot be written, fails the call instead of being dropped.
`SyncService` no longer dispatches `EntityWrittenContainerEvent` while the context has the state `Context::DRY_RUN`, and `SyncBehavior` takes an optional `writtenCallback` that receives the event of what a sync wrote.
Only the MCP tool sets that state.
Like every MCP tool, it is only callable after it was added to the MCP allowlist of the integration or user.
### MCP entity reads return inherited values of variants

On `/api/_mcp`, `shopware-entity-search`, `shopware-entity-read` and `shopware-entity-aggregate` now consider DAL inheritance, like the Storefront, the Store API and the Administration product module.
A variant that stores `null` for a field, such as `active`, is returned, filtered, sorted and aggregated with the value of its parent.
Before, a search for active products skipped such variants and the variant showed `null`.
There is no parameter to turn it off, and writes are unchanged.
`shopware-entity-schema` marks the fields and associations that can be inherited with `"inheritable": true`.
Read tools of plugins and apps keep the context without inheritance.
A plugin tool that extends `McpToolResponse` can read with inheritance by passing its context through `$this->withInheritance()`.

### MCP tools: the privileges declared with `#[McpToolRequires]` are enforced

The MCP tool executor of the Admin API server now checks the privileges a tool declares before it calls the tool.
This covers `#[McpToolRequires]` of plugin and bundle tools and `<required-privileges>` in the `mcp.xml` of app tools, which were only shown to operators before.
A call that lacks one of them fails with the error code `missing_privilege` and the privileges in `details.privileges`, and the tool does not run.
Check that your tool declares every privilege it needs and no privilege it does not need, as an integration whose role lacks a declared privilege can no longer call the tool.
A privilege that not every call needs can be declared with `whenArgument`, `exceptDryRun` or `recordsArgument`.
A condition that names an argument the tool method does not have fails the container build.
So does an `entityParam` that names no parameter of the tool method, except with `operationsArgument`.
See the 6.8 upgrade notes for details.

### Duplicate input field names inside configuration tabs are deprecated

A `config.xml` whose `<input-field>` names repeat across cards inside `<tab>` elements, or between a card inside a tab and one outside, now triggers a deprecation.
Such fields share one configuration value.
From v6.8.0.0, `config.xsd` rejects these files, and installing, updating or uninstalling the plugin or app fails, as does loading its configuration page in the Administration.
Give each input field a unique name across all cards and tabs.

### OpenAPI builders become internal

The classes `OpenApiSchemaBuilder`, `OpenApiPathBuilder` and `OpenApiDefinitionSchemaBuilder` in `Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi` become internal with 6.8.
`DeactivateValidationAnalysis` in the same namespace is deprecated and removed with 6.8 without replacement.
Extensions should contribute API schema through the bundle schema JSON files under `Resources/Schema/` instead of calling or overriding the builders.

### Admin search indexers can be switched off at runtime

`AbstractAdminIndexer::isEnabled()` decides whether an Administration search indexer is used.
It returns `true` by default.
Return `false` to skip the indexer's index entirely: no index is created or updated, and the Administration search falls back to the database for its entity.
Use it for indexers that depend on a license or a setting that can change without a container rebuild.

### MCP tools can be marked as deprecated

Mark a deprecated MCP tool with `meta` keys on its `#[McpTool]` attribute, optionally naming its replacement:

```php
#[McpTool(name: 'swag-order-export', meta: [McpCapabilityCatalog::META_DEPRECATED => true, McpCapabilityCatalog::META_REPLACED_BY => 'swag-report-export'])]
```

The MCP allowlist in the Administration shows these tools with a "Deprecated" badge.
Keep the deprecation in the tool description too, as that is what the model reads.

### Product list cross-sellings check parent products on Elasticsearch

With Elasticsearch or OpenSearch enabled, a cross-selling of the type `productList` ("Manual selection" in the Administration) now reads from the product index whether a parent product in it has an available variant.
Keep the product index up to date: until `bin/console es:index` has run, such parent products can be shown or hidden based on outdated stock.
If Elasticsearch is not reachable, the product page fails like the search and the category listing do, unless `SHOPWARE_ES_THROW_EXCEPTION=0` lets the check fall back to the database.

### Elasticsearch counts distinct values in `CountAggregation`

With Elasticsearch or OpenSearch, a `CountAggregation` now counts distinct values, like the database search does.
It used to count every value, so the result can be smaller than before when values repeat.
The count uses a `cardinality` aggregation, which is approximate above its precision threshold.
Set `elasticsearch.search.precision_threshold` (at most 40,000) to raise it; without it, the server default of 3,000 applies.

### Lazy ghost methods of `EntityRepository` are removed with 6.8

From 6.8, `EntityRepository` no longer has `createLazyGhost()`, `initializeLazyObject()`, `isLazyObjectInitialized()` and `resetLazyObject()`.
Use the native lazy objects of PHP instead, for example `ReflectionClass::newLazyGhost()`.
Native lazy objects require PHP 8.4, so extensions that still support PHP 8.2 or 8.3 cannot switch unconditionally until 6.8.
### MCP tool `shopware-state-transition` and the `state` toolset

The new MCP tool `shopware-state-transition` moves any record with a state machine to another state, for example an order, an order transaction or an order delivery, and replaces `shopware-order-state`, which is deprecated.
The tool takes a list of transitions with `entity`, `id`, `action` and, for an entity with several state fields, `stateField`; a call takes at most 100 transitions.
It reads every record first and changes nothing when a record cannot take its first action.
In a real run the transitions are applied one by one in their own database transactions, and the call stops at the first failure.
There is no transaction around the whole call, because a transition dispatches its events, for example flows, mails and webhooks, right away and a rollback could not take those back.
The result lists the status of every transition: `applied`, `failed`, `notAttempted`, or `indeterminate` when a transition failed and it could not be read afterwards whether its state was written.
Read the record before you retry an `indeterminate` transition: its state may already have been written, and the action may no longer be available.
A transition counts as `applied` after an error when the record is in the state the action leads to.
A transition with a key other than `entity`, `id`, `action` and `stateField` is rejected.
The tool needs `<entity>:read` and `<entity>:update` for every entity named in `transitions`.

The tool belongs to the new `state` toolset, which replaces the `order` toolset of the deprecated tool.
Add `?toolsets=state` to the MCP endpoint URL to advertise it, or find it with `shopware-tool-search`.

The deprecated tool `shopware-order-state` no longer wraps its transitions in one database transaction, because the flows, mails and webhooks of a transition cannot be rolled back.
It applies the transitions one by one and still skips a record that does not offer the action.
It stops at the first transition that fails and returns an error whose `details` lists every transition.
Each transition carries a `status` of `applied`, `skipped`, `failed`, `notAttempted` or `indeterminate`, and the transitions applied before the failure are kept.

### Get the debug event dispatcher from `debug.event_dispatcher`

From 6.8, the `event_dispatcher` service is no longer a `TraceableEventDispatcher` in debug mode.
If your tests use it as one, for example to call `getCalledListeners()`, get the `debug.event_dispatcher` service instead.
This already works in 6.7.

### SEO URLs of deleted entities are cleaned up

The new scheduled task `seo_url.cleanup` runs weekly and removes the SEO URLs of products, categories and landing pages that no longer exist.
It also covers every entity for which an extension or app registers a SEO URL route.
The first run follows directly after the update.
SEO URLs of existing entities are kept, also when the entity is inactive or hidden.
If an integration deletes entities and creates them again with the same IDs, manually edited SEO URLs and redirects of these entities are lost if the task runs in between.
Update the entities instead, or turn the task off with `bin/console scheduled-task:deactivate seo_url.cleanup`.

If your extension registers a SEO URL route, the `foreign_key` of its SEO URLs must be the ID of the entity in the route config.
Otherwise, the task treats these SEO URLs as orphaned.

## API

### Throttled Admin API logins will return `FRAMEWORK__AUTH_THROTTLED` with 6.8

Since 6.7.2.0, a throttled request to `/api/oauth/token` returns the error code `FRAMEWORK__NOTIFICATION_THROTTLED` with the message "Notification throttled for N seconds.", and so does `/api/oauth/authorize`.
With 6.8, both endpoints return `FRAMEWORK__AUTH_THROTTLED` with the message "Auth throttled for N seconds.".
The status code `429` and the wait time in `meta.parameters.seconds` stay the same.
If your API client checks the error code of these endpoints, also accept `FRAMEWORK__AUTH_THROTTLED`.
Activate the `v6.8.0.0` feature flag to get the new error code now.
`ApiException::notificationThrottled()` and `ApiException::API_NOTIFICATION_THROTTLED` are deprecated, use `ApiException::authThrottled()` and `ApiException::API_AUTH_THROTTLED` instead.

### App template priority requires a value when set explicitly

Stored `template_load_priority` `null` values of the `app` database table are replaced with `0`.
If you write app records directly through the DAL or SQL, pass an integer for the template priority or omit the field on create to use `0`.
This should really be an edge-case, as services like the `AppManager` are meant to be used for handling apps.

### Store API cookie groups can omit the YouTube and Vimeo entries

`GET /store-api/cookie-groups` no longer returns the `youtube-video` and `vimeo-video` entries for a sales channel where `core.basicInformation.hideYoutubeVideoCookieEntry` or `core.basicInformation.hideVimeoVideoCookieEntry` is enabled.
If both are enabled and no extension adds entries, the comfort features group is missing entirely.
Headless frontends that render the cookie consent from this response should not expect these entries.

### Product export validation status change

With the next major `POST /api/_action/product-export/validate` returns HTTP 422 when the export renders but fails validation.
Read the rendered export from `content` and the validation messages from `errors[].message`.

### Product comparison feeds without products return HTTP 200

`GET /store-api/product-export/{accessKey}/{fileName}` now returns HTTP 200 with a feed that contains only the header and footer when the export's dynamic product group matches no products.
Before, it returned HTTP 404 with `CONTENT__PRODUCT_EXPORT_EMPTY` for exports with the interval "Live", and for exports with another interval when the route generated a missing feed file.

### Sales channel short name validation

Sales channel writes now return a field-level validation error when `shortName` exceeds 45 characters, before the write reaches the database.

### Store API can return explicit `null` values

Store API responses can now include `null` for `addressFormat`, `customerTax`, and `companyTax` on countries and `hreflangActive` on sales channels.
Clients that check for missing keys should also handle explicit `null` values.

### Required boolean fields reject `null`

Admin API writes that send `null` for a required boolean field, now return HTTP 400 with a validation error that identifies the field.
Send `true` or `false` when setting these fields.

### Payment change of orders with payment-bound promotions

`POST /store-api/order/payment` returns 403 `CHECKOUT__ORDER_PAYMENT_METHOD_NOT_CHANGEABLE` for another payment method when an order promotion depends on the payment method, while a retry with the current payment method still works; offer the change only when `paymentChangeable` is `true`, which needs `checkPromotion` and the `lineItems` association

### Changing an immutable field reports its own error code and a JSON pointer

A write that changes an immutable field, for example `private` of a media or `productId` of a product document, is still rejected with status 400.
The error now has the code `FRAMEWORK__IMMUTABLE_FIELD_CHANGED` instead of `FRAMEWORK__WRITE_CONSTRAINT_VIOLATION`.
Its `source.pointer` names the row and the property, for example `/0/productId`, instead of the storage name `product_id`.
Adjust clients that match this error by the old code or pointer.

### Media can be marked as generated or edited with AI

The `media` entity has a new field `aiOrigin`: `ai_generated`, `ai_modified` or `null`.
The Administration sets it on upload when the image's C2PA manifest or XMP metadata declares an AI origin.
Integrations that upload media through the API set `aiOrigin` themselves.
`POST /api/_action/media/upload`, `POST /api/_action/media/upload_by_url`, `POST /api/_action/media/{mediaId}/upload` and `POST /api/_action/media/{mediaId}/finalize-upload` accept it with the file.
The value is self-declared by the uploader and not verified, and an unknown value is rejected.
The `media_thumbnail` entity has the same field `aiOrigin` as a read-only runtime field, which has the value of its media when the media is loaded with it.

### `EnumField` validates a strict `Choice` flag

An `EnumField` with a `Choice` flag created with `strict: true` now rejects a value that is not one of the choices, like `StringField`, `IntField` and `FloatField` do.
Without the flag, an unknown value is still written as `null`.

### Guest order lookup and document downloads accept internationalized email domains

Guest order lookup and document downloads now accept the original Unicode-domain email address used at checkout, alongside its ASCII domain form.
This applies to `GET /store-api/order`, the Storefront order page, and guest downloads through `/store-api/document/download/{documentId}/{deepLinkCode}`.

### Sync API indexing restrictions across batches

The Sync API now applies `indexing-only` to every product and category batch, including variants and products affected by category moves.

### Newsletter unsubscribe accepts internationalized domains

`POST /store-api/newsletter/unsubscribe` now accepts the original Unicode-domain email address used to subscribe, so these recipients can unsubscribe through the Store API and Storefront form.

### Store API media schema allows `null` where responses send it

The `Media` and `MediaThumbnail` schemas of the Store API now allow `null` for the fields that the responses already send as `null`: `alt`, `title`, `config`, `customFields` and `updatedAt`, and for media without an uploaded file also `mimeType`, `fileExtension`, `fileName`, `path`, `uploadedAt`, `fileSize` and `metaData`.
`MediaThumbnail` also allows `null` for `mediaThumbnailSizeId` and `path`.
The responses are unchanged.
If you generate types from the schema, regenerate them and handle `null` for these fields.

### Store API product schema drops a field the responses never send

The `Product` schema of the Store API no longer lists `variantListingConfig`, which the Store API never returned.
The responses are unchanged.
If you generate types from the schema, regenerate them and drop reads of `variantListingConfig`, which was always `undefined`.

### Store API OpenAPI schema lists missing entity fields

The Store API OpenAPI schema now lists fields that the responses already contain: the GARAN fields of `Product` (`guaranteeMonths`, `guaranteeConfirmed`, `guaranteeTermsMediaId`, `guaranteeTermsUrl` and `guaranteeTermsMedia`), `Product.documents`, `Document.typeName` and `SalesChannelDomain.isExternalStorefront`.
The scalar fields are required, because every response carries them; the guarantee fields are `null` when unset.
`guaranteeTermsMedia` and `documents` stay optional like every other association.
`Document.typeName` lists the type names Shopware ships, stays open for the types plugins and apps add, and is `null` for a document without a known type.
If you generate types from the schema, regenerate them.
Objects you build by hand against these types, such as test fixtures, then need the new required keys.

### Legal guarantee notice text in the Store API

`GET /store-api/legal-guarantee-notice` also returns `text`, the notice as HTML in the language of `svg`.
The SVG is now `aria-hidden`, so headless frontends should render `text` as its text alternative.

### Deliveries and transactions have an `identifier`

Deliveries and transactions of the Store API cart have a new `identifier` field that names them within the cart and stays the same across calculations.
Order deliveries and order transactions in the Admin API and Store API have a new `identifier` field with the identifier of the cart delivery or transaction the order was placed from.
It is `null` for order deliveries and order transactions that did not come from the cart, for example those of orders placed before this release or the transaction a payment method change adds after checkout.
Recalculating such an order fills it with the id of the order delivery, or of the order transaction while the order is awaiting payment.

### Orders have a read-only `isTest` field

Orders in the Admin API and the Store API carry `isTest`, which marks a test order.
A write through the Admin API or the Sync API that contains it fails with `400` and `FRAMEWORK__WRITE_CONSTRAINT_VIOLATION`, in both directions.
`POST /api/_proxy-order/{salesChannelId}` creates a test order with `"testOrder": true`, which needs the `order:create:test` privilege.

### Test sessions in the Admin API and the Store API

`POST /api/_action/test-session/{salesChannelId}` issues a test session token for an active sales channel.
It needs the `order:create:test` privilege.
Headless frontends send the token in the `sw-test-session` header on every Store API request, so the orders they place are test orders.
An invalid or expired token fails the request with `401` and `CHECKOUT__TEST_SESSION_TOKEN_INVALID`, so fetch a new one when it expires.
Store API requests that take their context from the Storefront session (`sw-context-source: session`) share the Storefront's test session.
Requests with a `sw-context-token` don't, also when a Storefront page sends them, so their orders are real ones.

### Admin API and Store API schemas mark computed and runtime fields as `readOnly`

The OpenAPI schema of the Admin API now marks fields that the DAL computes or fills at runtime as `readOnly`, for example `product.variation`, the prices of order line items and `media.fileHash`.
The Store API schema uses the same builder for the parts it generates, so `Computed` and `Runtime` fields there, for example the fields an entity extension of a plugin adds, are marked `readOnly` too.
The DAL never wrote these fields, so API behavior is unchanged.
If you generate request types from the schema, regenerate them and stop sending these fields.

### MCP serves the OpenAPI schema of one entity as a resource template

`/api/_mcp` offers the resource template `shopware://openapi/admin/entity/{entity}` and `/store-api/_mcp` offers `shopware://openapi/store/entity/{entity}`.
Each returns the OpenAPI component schema of one entity, as the Admin API or the Store API documents it, so an agent reads one entity instead of the full OpenAPI document.
An entity the caller may not read is neither listed in the completions nor readable.
`resources/templates/list` keeps a template when the resource allowlist holds it or a concrete URI of it, and `completion/complete` offers only the entities whose URI the allowlist allows.

A resource allowlist entry can now be a resource template as well as a concrete URI.
Granting `shopware://openapi/admin/entity/{entity}` allows every entity, and granting `shopware://openapi/admin/entity/product` allows only that one.
A placeholder matches exactly one path segment, and the template has to be named in full, because a prefix never matches.
When an integration acts on behalf of a user, the two allowlists are intersected, and a template of one list covers the concrete URIs of the other.

Extensions that serve their own resource template on `/store-api/_mcp` tag the service with the new `shopware.store_api_mcp.resource_template`, which scopes the template to the Store API server.
Templates for `/api/_mcp` keep the existing `mcp.resource_template` tag.

### Translation source in the Admin API

`GET /api/_action/translation/meta` returns the new object `source` with `package`, `releasePackage`, `useReleasePackage`, `enforced` and `selectable`.
The new route `POST /api/_action/translation/source` with the payload `{"useReleasePackage": false}` makes the installation read the newest translations instead of the package of its Shopware release and updates all installed translations, `true` switches back to the package.
It requires the privilege `system:translation:create`.
### Caption files can be linked to videos

`POST /api/_action/media/{mediaId}/video-captions` sets the caption files (WebVTT) of a video.
Each entry of `captions` takes the `mediaId` of a `.vtt` media file, its `language` as a language tag, an optional `label` and whether it is the `default`.
An empty list removes all captions.
At most one caption is the default, without a default players start with captions switched off.
A caption file belongs to one video, and a video has one caption file per language.
The video and every newly linked caption file have to be readable for the caller, so a private file cannot be linked through the Admin API.

The captions are stored under `metaData.video.captions` of the video.
Loaded videos also carry the extension `videoCaptions` in JSON responses and in Twig, where every entry holds `mediaId`, `language`, `label`, `default` and the caption file as `media` with its `url`.
A private caption file stays linked, its entry has no `media` outside of the system scope.
Deleting a caption file removes it from its video.
`media:delete-unused` keeps caption files that are linked to a video.

`POST /api/_action/media/{mediaId}/convert-caption-file` stores a WebVTT copy of a SubRip file (`.srt`) as a new media entity in the same folder and returns its `mediaId`.
The SubRip file stays unchanged, and the copy of a private file is private as well.
The SubRip file has to be UTF-8 encoded, files in another encoding like Windows-1252 are rejected.
The route requires the privileges `media:read` and `media:create`.

`GET /api/_action/media/{mediaId}/video-caption-file` returns the text of a caption file from the API origin, for clients that cannot read the media URL because of missing CORS headers.

### The Store API MCP endpoint is switched on per sales channel

`/store-api/_mcp` now answers only for sales channels that have the endpoint switched on, and it is off by default.
Every other request gets `404` with the JSON-RPC error data `{"errorCode": "MCP__STORE_API_DISABLED"}`, before a session is created or the rate limit is counted.
Shops that already use the endpoint have to switch it on again, see `UPGRADE-6.7.md`.
In the Administration, the switch "AI agent access (MCP)" is in the "Status" card of a Storefront or Headless sales channel.
The value is the system config `core.mcp.storeApiEnabled`, so a sales channel without its own value uses the value for all sales channels:

```bash
bin/console system:config:set --json core.mcp.storeApiEnabled true
bin/console system:config:set --json --salesChannelId=<id> core.mcp.storeApiEnabled true
```

`.well-known/ai-catalog.json` lists the Store API MCP server only for sales channels that have it switched on.

Errors of `/api/_mcp` and `/store-api/_mcp` now carry the Shopware error code in `error.data.errorCode`, for example `MCP__THROTTLED`.
### MCP entity tools narrow `translated` to the caller's `includes`

When an MCP client passes `includes` to `shopware-entity-search` or `shopware-entity-read`, the `translated` block of each entity now holds only the translated fields listed for that entity.
Before, the tools added the whole `translated` block on top of the caller's `includes`.
List the field name, for example `name`, to keep its translated value.
A `translated` block without any listed field is dropped, and listing `translated` itself still returns the whole block.

MCP tools in extensions that use the experimental `McpEntityIncludes` trait get the same behaviour by passing the return value of `applyDefaultIncludes()` and each encoded entity to `narrowTranslated()`.
A tool that only calls `applyDefaultIncludes()` keeps returning the whole `translated` block.

### Store API search suggest computes no listing aggregations with the next major

With the next major, `/store-api/search-suggest` computes the listing aggregations only when the request sends `no-aggregations` with the value `0` or `only-aggregations` with the value `1`.
A search suggestion does not show them, but every suggest request pays for an aggregation query and for loading the manufacturers and property options of the buckets.
Aggregations sent in the criteria are still computed.
Clients that read the listing aggregations from the suggest response can send `no-aggregations` with the value `0` now, which does not change the response in 6.7.
Clients that do not need them can send `no-aggregations` with the value `1` now to skip them.

### Product stream preview requires `product:read`

`POST /api/_admin/product-stream-preview/{salesChannelId}` now returns HTTP 403 for users and integrations without the `product:read` privilege.
Add `product:read` to custom roles that use this route.
The optional query parameter `ignoreVisibility` lists the products of every sales channel and is `false` by default.

### Unreachable external media URLs return HTTP 400

`POST /api/_action/media/external-link` now returns HTTP 400 with code `CONTENT__MEDIA_CANNOT_OPEN_SOURCE_STREAM_TO_READ` when the external URL redirects, returns an error or is unreachable.
Before, these requests failed with HTTP 500.
Send the final URL of the file, because redirects are not followed.

## Features

### Test orders

Merchants can run through their checkout in a live shop without producing real orders.
An order placed in a test session, or created in the Administration with the new "Test order" switch, is a test order: `order.isTest` is set.
Test orders get normal order numbers, but they leave stock, sales, promotion redemptions and the customer's order statistics untouched, and their documents get numbers like `TEST-10001` instead of numbers from the document number ranges.
The dashboard statistics, the usage data and the order telemetry metrics leave them out.
Flows run as usual, mails about a test order get `[TEST]` in front of their subject, and the new flow rule "Test order" tells them apart.
Payments are real unless the payment extension supports test orders: core only flags the order, and each payment extension decides whether to use its sandbox.
In the Administration, the order list and a customer's order tab mark test orders with a "Test" badge, the order list can filter them, the order detail shows a badge, a banner and a "TEST ORDER" stamp, and the General tab of a Storefront sales channel opens the Storefront in a test session for each domain.
The Storefront then shows a bar with an "End test session" button.
Starting test sessions and creating test orders needs the new permission "Create test orders and start test sessions", which no existing role gets automatically.
The decisions behind it are documented in `adr/2026-10-29-make-test-orders-a-core-order-property.md`.

## App System

### Send mails from custom flow events triggered through the API

Custom flow events declared as `MailAware` in `flow.xml` can now use the native "Send mail" action when they are triggered through `POST /api/_action/trigger-event/{eventName}`.
Pass the recipients as `mailStruct` together with the `salesChannelId`:

```json
{
    "mailStruct": {
        "recipients": { "customer@example.com": "Jane Doe" }
    },
    "salesChannelId": "<sales channel ID>"
}
```

The mail goes to these recipients when the "Send mail" action uses the recipient "Default".
The Administration now offers this recipient for app events that are mail aware but not aware of a customer, order, user or customer group.
The "Send mail" action does not use `bcc` and `cc` of `mailStruct`.

### Deprecated the old shop ID format

The system config key `core.app.shopId` is deprecated, read the shop ID from `core.app.shopIdV2` instead.

### App manifests can contain sections from newer Shopware versions

A top-level manifest section the shop's Shopware version doesn't know is now skipped and reported as a notice, instead of failing the install.
Apps that need such a section should require that version in `<compatibility>`.

### Apps know about test checkouts before the order exists

While a checkout runs in test mode, the sales channel context in the payment validation, checkout gateway, context gateway and tax provider payloads contains `"testMode": true`, and so does the token for app requests from the Storefront.
Both are absent in live checkouts.
They describe the visitor's session, which can differ from the order.
Once the order exists, read `order.isTest` instead, for example from the payment payloads or on pages after the order.
The checkout gateway is the exception: when a placed order is paid again, it gets no order, but its `testMode` follows the order.

### Signed ACL token for app backends

App backends can now check what the current Administration user is allowed to do without calling the shop.
An Administration module of an app requests a token with `sw.context.getAclToken()` from the Meteor Admin SDK and sends it to its own backend, for example in the `x-shopware-auth` header.

```ts
const { token } = await sw.context.getAclToken();
```

The token is a JWT signed with HS256 and valid for five minutes.
The signing secret is the one the app backend returned during registration (the `shop-secret`), not the `app-secret` from the Shopware Account.
Its `permissions` claim lists the ACL privileges the app and the user have in common, such as `product:read`.
Verify the signature, `iss` (shop ID), `aud` (`app:<appName>`) and the expiry in the backend before trusting it.

A backend can request the same token from the new Admin API route `POST /api/app-system/{appName}/acl-token` with its app integration and the `sw-app-user-id` header.
Frontend checks such as `sw.context.getUserInformation()` are still fine for rendering, but they do not authorize anything in a backend.

### Subscription IDs in the payment payload

The `recurring` object of the payment payload has a new `subscriptionIds` field with the IDs of all subscriptions the payment belongs to.
It replaces the deprecated `subscriptionId` field.

### App MCP tools can declare whether they change shop data

A tool in `Resources/mcp.xml` accepts the optional attributes `read-only` and `destructive`, which Shopware sends as `readOnlyHint` and `destructiveHint` in `tools/list`.
MCP clients use them to decide when to ask the user before a call.

```xml
<mcp-tool name="stock-check" url="https://app.example.com/mcp/stock-check" read-only="true">
    <label>Stock Check</label>
    <required-privileges>
        <privilege>product:read</privilege>
    </required-privileges>
</mcp-tool>
```

Set `read-only="true"` for a tool that never changes data, and `destructive="true"` for a tool that can remove or overwrite existing data, or `destructive="false"` for one that only adds data.
A flag you leave out sends no hint, so clients keep treating the tool as one that may change data and ask the user.
Existing manifests stay valid and behave as before.
An app is now rejected on install and update when a tool is `read-only="true"` and also `destructive="true"`, or requires a `<required-privileges>` entry that is not a `:read` privilege.
It is also rejected when a tool is `destructive="false"` and requires a `:delete` privilege.
Shopware 6.7.11 to 6.7.17 validate `mcp.xml` against a schema without these attributes and reject the app, so an app that sets them should require at least 6.7.18 in `<compatibility>` of its `manifest.xml`.

### Failed app MCP tool calls are reported as tool errors

When the endpoint or app script of an app MCP tool answers with a non-2xx status or an empty body, the tool call now fails with `isError: true` and the error code `app_error`, instead of returning the error response as a successful result.
Its message names only the HTTP status; the body of the error response, including the `detail` of Shopware's `errors` response, stays in the log.
The same code is used when the app cannot be reached (connection error, timeout) or the script subrequest throws; the message is generic, and the exception message stays in the log.
The logged URL and error are sanitized: credentials, query strings, email addresses and control characters are removed, and the error is cut to 1000 characters.
A non-2xx response that is already the failure envelope `{"success": false, "error": "..."}` is passed on unchanged, so its message and code reach the client.
Successful responses are unchanged.
### Recover app registrations a shop copy took over

When a shop copy takes over production's app registrations, for example after "Move shop permanently", production can now take them back with `app:secret:recover`.
Before a shop gets a new ShopId or removes its apps, it keeps its app secrets for 72 hours, so the copy can hand them to production.
See [Recovering production after a shop copy took over](https://developer.shopware.com/docs/guides/plugins/apps/lifecycle/app-secret-recovery.html#recovering-production-after-a-shop-copy-took-over).

## Administration

### First Run Wizard offers AI discoverability

The "Default values" step of the First Run Wizard has a new "AI discoverability" option, ticked by default.
With the option ticked, "Next" switches on `llms.txt` and `AGENTS.md` for all Storefront and Headless sales channels.
It creates missing files and, unlike `sales-channel:file:enable --all`, also switches on files that were switched off.
The option can only be changed during the initial run.
When the wizard is opened again from the settings, the option is disabled and only shows whether the files are active in all of these sales channels.

### "Update all snippets" in the language settings can be a split button

On an installation that can choose its translation source, the "Update all snippets" button of `sw-settings-language-list` is wrapped in a `sw-button-group` and got a dropdown.
The dropdown is rendered in the new block `sw_settings_language_list_smart_bar_actions_translation_source`.
`translationService` got the method `setSource(useReleasePackage)`.

### Apps can tell the Administration which entities they changed

Apps can report the entities they changed through the Admin SDK function `data.notifyEntitiesChanged`,
so that the Administration can show the new data without a page reload.
The Administration only accepts a change from the active app whose base URL has exactly the origin of the message,
and only for entities that app holds a privilege on: create, read, update, delete or `*`.
Invalid changes are dropped and logged to the browser console.

List pages built on the `listing` mixin or the `useListing` composable opt in by setting `refetchOnChangeOf` to the entity they list.
When an app changes that entity, they reload with their current filters, search term, sorting and page through their own `getList({ silent: true })`,
so that the page can keep its rows instead of showing its loader.
If deletions empty the current page, the listing goes back one page.

The product and promotion listings follow these changes.
While the merchant edits a row inline, they reload only after the edit is saved or cancelled.
Items that an app deletes leave their selection, so bulk actions only target items that still exist.
Plugins that override `getList` of `sw-product-list` or `sw-promotion-v2-list` should pass its options argument through, for example `this.$super('getList', options)`.
Otherwise the listing shows its loader on every reload after an app change, and `sw-product-list` also clears its selection.
Plugins that override the block `sw_product_list_grid` or `sw_promotion_v2_list_grid` should keep the grid's `@inline-edit-save` and `@inline-edit-cancel` handlers.
Otherwise the listing shows the changes that apps make during an inline edit only on its next load.

Detail pages of the Administration that follow these changes reload their record when an app changes it.
If the merchant has unsaved edits, they show a notification with a Reload action instead.
When an app deletes the record, they say so and open the module's listing.

The layout editor is one of these pages: it reloads the layout with all its sections, blocks and elements.
It follows `cms_page` changes only, so an app that changes a section, block or element reports it as a `cms_page` change with the layout's ID, and needs a privilege on `cms_page` for that.
While it shows a draft version of a layout, it ignores these changes.
The promotion detail page is one of these pages.
Switching its language now also discards removed product sets and code type changes that are not saved yet.
Unsaved product set removals and code type changes no longer carry over to the next promotion that is opened and saved.
For plugin developers: after it loads a promotion, `loadEntityData()` of `sw-promotion-v2-detail` now empties `setGroupIdsDelete` of the `swPromotionDetail` store and resets the code clean-ups `cleanUpIndividualCodes` and `cleanUpFixedCode`.
The category detail page follows these changes.
Overrides of `setCategory()` should return the result of `$super`, so the refetch waits for them.

The category tree follows the category changes that apps report and keeps its expanded categories and its selection.

### User verification before sensitive actions through `userVerificationService`

The new public service `userVerificationService` verifies the current user before a sensitive action, such as changing users, roles or access keys.
`verify()` returns a promise that resolves with the API context carrying the verified token.
It opens the verify user modal: a password session confirms its password, an SSO session signs in again at the identity provider in a separate window.
The promise rejects with a `UserVerificationError` when the user closes the modal.
Its `isCancelled` property tells that rejection apart from an error of the action itself.

```ts
this.userVerificationService.verify()
    .then((context) => this.repository.save(this.entity, context))
    .catch((error) => {
        if (!error.isCancelled) {
            throw error;
        }
    });
```

Extensions that render `sw-verify-user-modal` themselves keep working: on an SSO session the modal offers the identity provider instead of the password and emits `verified` after the sign-in.
New code should request the verification through the service.
The core pages for users, roles and the profile no longer render the modal in their templates; the Twig blocks that held it stay in place.

### Axios updated to 1.22.0

The Administration `httpClient` uses Axios 1.22.0, which fixes security issues in requests sent with the fetch adapter and in requests with a slash-only `baseURL`.
Extensions that set default headers per method, such as `httpClient.defaults.headers.post`, must assign a plain object or an `AxiosHeaders` instance.
An instance of any other class is now sent as a header with that name.
Request parameters with circular references are rejected with `ERR_BAD_OPTION_VALUE`.

### Captions for videos in the Media module

A video in `Content > Media` has a new `Captions` section in its sidebar, where caption files (WebVTT) from the media library are linked with a language, an optional label and a default.
A caption file shows its text as preview and the video it is linked to.
The video player of the sidebar preview offers the linked captions.
`sw-media-quickinfo`, `sw-media-media-item`, `sw-media-modal-delete` and `sw-media-preview-v2` got new Twig blocks for these parts.
SubRip files can be linked as well, after a confirmation they are converted to a WebVTT copy.
`mediaService.assignVideoCaptions(videoId, captions)`, `mediaService.getVideoCaptionFile(captionMediaId)` and `mediaService.convertCaptionFile(subRipMediaId)` call the new API routes.

### Custom Administration paths are deprecated

Shopware 6.8 hard-codes the path to `/admin` and removes the `SHOPWARE_ADMINISTRATION_PATH_NAME` environment variable and `shopware_administration.path_name` container parameter.
If you use a custom path, remove these settings and update your reverse proxy rules and integrations to use `/admin` before upgrading.

### Address and canonical variant selects load their options page by page in 6.8

With the `v6.8.0.0` feature flag, the customer address select in order creation and the "Variant for canonical URL" select of the product SEO form are based on `sw-entity-single-select`.
They load their options page by page and search on the server.
The old members and Twig blocks are deprecated, see `UPGRADE-6.8.md`.

### Product prices card restructured behind the `v6.8.0.0` feature flag

With the `v6.8.0.0` feature flag, the product prices card renders the new `sw-product-price-card-form`.
Display prices and purchase prices are separate sections with their own inheritance, and the advanced pricing link is a button in the card header.
Without the flag, the card renders `sw-product-price-form` as before.

Deprecated for 6.8, see [Product prices card extension points](./UPGRADE-6.8.md#product-prices-card-extension-points) for the replacements:

* The `sw-product-price-form` component.
* The `sw_product_detail_base_advanced_prices_link` block of `sw-product-detail-base`.
* The `purchasePrices` and `hidePurchasePrices` props and the purchase price blocks of `sw-list-price-field`.
* The `getDefaultPurchasePrices()` and `syncVariantPriceInheritance()` methods of `sw-product-detail`.

These shared price fields changed also without the flag:

* `sw-price-field`: the lock button is an `mt-button` instead of a plain `button`; the class `sw-price-field__lock` stays.
* `sw-purchase-price-field`: `update:value` emits a new array instead of changing the passed one, and `null` once all purchase prices are cleared.
* `sw-list-price-field`: the purchase price field only renders when the `purchasePrices` prop is passed.

### Meteor Component Library updated to 5.13.0

The Administration now uses Meteor Component Library `5.13.0`, Meteor Admin SDK `6.20.0` and Meteor Icon Kit `5.13.0`.
Fields in an `mt-floating-ui` that is opened inside an `mt-modal` can be focused and typed into, because the modal's focus trap no longer pulls the focus back.
The copy button of fields such as `mt-text-field` now also copies inside an `mt-modal`.

Check your Administration extensions for these changes:

- Icons in `mt-action-menu-item` switch from solid to regular.
- `mt-toast` and its `Toast` type are deprecated, use `mt-snackbar` with the `useSnackbar` composable instead.
- The `link.url` of an `mt-snackbar` is optional, so code that reads it as a `string` has to handle `undefined`.
- The `new` variant of `mt-promo-badge` no longer shows the party horn icon.
- Clicking the trigger of `mt-help-text`, or pressing Enter or Space on it, opens the tooltip instead of closing it. Attributes and listeners passed to `mt-help-text` apply to the trigger only, no longer to the tooltip as well.
- `mt-banner` is more compact: less padding, smaller gaps and icon, and a semibold title. The icon and the close button are centered on the first line of text.
- `mt-select`, `mt-tooltip` and `mt-unit-field` call `preventDefault()` on the Escape `keydown` that closes them, so your own Escape handlers can leave that press alone by checking `event.defaultPrevented`.
- The radio circle of `mt-radio-group-item` is centered on the first line of its label.
- The components built on `reka-ui`, such as `mt-action-menu`, the dropdown menu components and `mt-collapsible`, use `reka-ui` 2.10.5 or later.
- New components `mt-file-icon`, `mt-inline-alert`, `mt-scroll-area` and `mt-stepper`, a new `plainDate` prop on `mt-datepicker`, a new `neutral` variant on `mt-link`, a new `label` prop on `mt-help-text` and a new `constrainToViewport` prop on `mt-floating-ui`.

### Product bulk edit prices card follows the product detail order behind the `v6.8.0.0` feature flag

With the `v6.8.0.0` feature flag, the prices card in product bulk edit shows the purchase price as the last price field, and the tax rate options include the localized tax rate, for example `Standard rate (19%)`.
Without the flag, the card keeps its current order and labels.

### Deprecated `sw-product-detail.loadLanguage()` and `languageCriteria`

The method `loadLanguage()` and the computed property `languageCriteria` of the Administration page `sw-product-detail` are deprecated and will be removed in v6.8.0.
`Shopware.Context.api.language` is already loaded at startup and on every language switch, so the page stops calling `loadLanguage()` on a language switch with v6.8.0.
Read `Shopware.Context.api.language` instead, and watch `Shopware.Context.api.languageId` to react to a language switch.

### The variants view no longer passes `productStates` to the variants overview

`sw-product-detail-variants` no longer passes the deprecated `productStates` prop to `sw-product-variants-overview`.
Overrides of `sw-product-variants-overview` that read the prop get its default `['all']`; read the `productType` prop instead, which carries the active tab.
The prop is removed in 6.8.

### Product detail page shows all tabs, cards and fields

The advanced mode switch of the product detail page was removed in 6.7.9.0, but an advanced mode setting saved before still hid tabs, cards and fields.
The page now always shows all of them: the getters `showModeSetting` and `advanceModeEnabled` and the action `showProductCard()` of the `swProductDetail` store always return `true`.
An extension that overrides `showModeSetting` of a component below to hide a tab, card or field keeps doing so until v6.8.0, and one that overrides `showProductCard()` until v6.9.0.
While the MultiWarehouse feature of SwagCommercial is active, an override of `showModeSetting` of `sw-product-deliverability-form` no longer hides its fields.
An override of `advanceModeEnabled` of `sw-product-detail` keeps sending the back button of a variant to the *General* tab of its main product until v6.8.0.
Overrides of `modeSettings` no longer hide anything.
Overrides of `getModeSettingGeneralTab`, `getModeSettingSpecificationsTab` or `getAdvancedModeDefaultSetting()` of `sw-product-detail` no longer change which cards show.
The members that read the advanced mode report their deprecation and will be removed without replacement.
These go with v6.8.0:

- `sw-product-detail`: `showModeSetting` and `advanceModeEnabled`
- `sw-product-detail-base`, `sw-product-detail-specifications`, `sw-product-deliverability-form`, `sw-product-deliverability-downloadable-form`, `sw-product-category-form` and `sw-product-price-form`: `showModeSetting`
- the `swProductDetail` store: the getters `showModeSetting` and `advanceModeEnabled`

These are deprecated now and go with v6.9.0:

- `sw-product-detail`: `modeSettings`
- `sw-product-detail-base` and `sw-product-detail-specifications`: `showProductCard()`
- the `swProductDetail` store: the state `modeSettings` and the action `showProductCard()`

### Core popovers render with `mt-floating-ui` before 6.8

`sw-context-button`, `sw-select-result-list`, `sw-multi-tag-select`, `sw-media-field` and `sw-condition-unit-menu` render their popovers with `mt-floating-ui` instead of the deprecated `sw-popover`, also while `V6_8_0_0` is off.
`sw-category-tree-field` renders its dropdown with `mt-floating-ui` instead of `sw-popover-deprecated`.
An open select dropdown now follows its field while the page scrolls, instead of staying where it was when it opened.

The popovers are still teleported to `<body>`, but the markup around them changed.
Extensions have to be adjusted:

- `.sw-popover__wrapper` around these popovers is replaced by `.mt-floating-ui__content`.
  Update styles and end-to-end selectors that matched the old wrapper.
- The `--placement-*` modifier classes are gone.
  `mt-floating-ui` flips the popover itself and marks the side that faces the anchor with `.mt-floating-ui--top`, `.mt-floating-ui--bottom` and so on.
  A popover below its field or button carries `.mt-floating-ui--top`.
  The context menu also has its resolved placement, such as `bottom-end`, in the `data-placement` attribute of `.mt-floating-ui__content`.
- Classes passed via `popover-classes` on `sw-select-result-list` land on `.mt-floating-ui__content` and on the `mt-floating-ui` element that stays inside the field.
  Scope a rule with `.mt-floating-ui__content` to keep it on the popover.
- The popovers stack at `$z-index-context-menu` (1100) through `.mt-floating-ui__content`.
  The private `zIndex` prop of `sw-context-button` was removed.
- The `sw-media-field` picker is mounted to `<body>` also inside a modal, instead of into the modal.
- The `.sw-media-field__popover` class is removed.
  `.sw-media-field__expanded-content` matches two elements: the wrapper inside the field and the picker.
  Scope a rule with `.mt-floating-ui__content` to keep it on the picker.
- `.sw-category-tree-field__results_base` and `.sw-category-tree-field__results_popover` each match two elements: the wrapper inside the field and the dropdown.
  Scope a rule with `.mt-floating-ui__content` to keep it on the dropdown.

### Product variants: toolbar, filter menu and variant links

The variants table of the product detail page (`sw-product-variants-overview`) and the variant modal of the product list (`sw-product-variant-modal`) place the filter button next to the search field.
Both wrap the search field and the filter button in a new Twig block: `sw_product_variants_overview_option_list_toolbar_search` and `sw_product_variant_modal_toolbar_search`.
The filter menus apply a checked option right away, close on a click outside of them and show the number of applied filters on the filter button.
Their apply button was removed.
The blocks `sw_product_variants_overview_option_list_toolbar_container_button_update_list` and `sw_product_variant_modal_option_list_toolbar_container_button_update_list` stay as empty blocks.

The variant names in `sw-product-variants-overview` and its bulk edit modal no longer have a link icon in front of them and are underlined on hover.
`.sw-product-variants-overview__variation-link-icon` was removed.

If your extension overrides the toolbar blocks of these components or styles their filter menus or variant links, check your customization.

### Core components render the Meteor loaders

The components of the Administration render `mt-loader` and `mt-skeleton-bar` instead of the deprecated `sw-loader` and `sw-skeleton-bar`.
Their loaders carry the classes `.mt-loader`, `.mt-loader__container` and `.mt-loader__element` instead of `.sw-loader`, `.sw-loader__container` and `.sw-loader-element`, and the skeleton bar carries `.mt-skeleton-bar` instead of `.sw-skeleton-bar`.
Extensions that style or select the old classes inside core components have to use the new ones.
Acceptance tests that wait for `.sw-loader` inside core components return immediately and have to locate `.mt-loader` instead.
Jest specs that mount core components and stub or look for `sw-loader` have to use `mt-loader` instead.

`composer run admin:code-mods -- --fix -v 6.7 -p YourPlugin` replaces `sw-loader` and `sw-skeleton-bar` in the templates of your extension.
It adds `:backdrop="false"` to each converted loader, because `mt-loader` shows a backdrop by default.
`administration:upgrade-extensions --target=6.8` converts `sw-loader` the same way, with the codemod `mt-loader`.

### Admin OpenSearch insertion-order sorting in 6.8

With the `v6.8.0.0` and `ENABLE_OPENSEARCH_FOR_ADMIN_API` flags enabled, the product, customer and order Admin OpenSearch indexes include `autoIncrement` for insertion-order sorting.
Rebuild these indexes with `bin/console es:admin:index` when enabling 6.8; see `UPGRADE-6.8.md`.

### Product listing count index

Added `idx.product.parent_type` on `product(parent_id, parent_version_id, type)` to accelerate exact counts in the default product list.
The migration requires online index creation using `ALGORITHM=INPLACE, LOCK=NONE`.
On large installations, create this index before the update to keep the update's migration step short:

```sql
ALTER TABLE `product`
    ADD INDEX `idx.product.parent_type` (`parent_id`, `parent_version_id`, `type`),
    ALGORITHM=INPLACE,
    LOCK=NONE;
```

The migration detects the existing index and leaves the Administration pagination unchanged.

### Faster default sorting for products, customers and orders

Product, customer and order lists now default to newest database entries first using their indexed insertion order.
Imported records with historical creation or order dates can appear ahead of records with newer dates.
Select a date column to restore chronological ordering.

### Modules can declare child entities

A module manifest can now list entities that belong to its `entity` and have no module of their own in `childEntities`.
The media manager shows default folders of those child entities with the module's icon and color.

```js
Shopware.Module.register('swag-example', {
    entity: 'swag_example',
    childEntities: ['swag_example_attachment'],
    // ...
});
```

The Product module now lists `product_document` as a child entity.
If two modules list the same child entity, the first registered module wins.
The warning about it is only logged in development builds.

### The order detail page no longer passes `isSaveSuccessful` to its tabs

`sw-order-detail` no longer passes the deprecated `isSaveSuccessful` prop to the routed tabs, such as `sw-order-detail-general` and `sw-order-detail-details`.
Overrides of these tabs that read the prop get its default `false`.
The prop is removed in 6.8 without replacement.

### Vite 8 follows the 6.8 major flag

Enabling `V6_8_0_0=1` also activates the Vite 8 toolchain for Administration and extension builds.
Set `ADMIN_VITE_8=0` explicitly to keep using Vite 6 while testing other 6.8 changes.

### `createdComponent()` and `updateCriteria()` of the customer list stay

The methods `createdComponent()` and `updateCriteria()` of `sw-customer-list` are no longer deprecated and stay in 6.8.
Overrides that call `this.$super('createdComponent')` or `this.$super('updateCriteria', criteria)` keep working.

### Deprecated index request of the variant generator

The `indexProducts()` method and the `productIds` and `cacheService` properties of the variant generator in `src/module/sw-product/helper/sw-products-variants-generator.js` are deprecated and will be removed in 6.8 without replacement.
The generator no longer calls them, because its sync requests queue the indexing of the products they write.

### Test orders in the order module

The document modals of the order module no longer reserve a number from the document number ranges for test orders.
A document settings modal that extends `sw-order-document-settings-modal` and reserves a number itself should skip that while the new computed property `isTestOrder` is true, since a reserved number replaces the `TEST-` number.
The order list, its bulk edit modal, the order detail and a customer's order tab mark test orders in the new blocks `sw_order_list_grid_label_test_order`, `sw_order_list_bulk_edit_grid_label_test_order`, `sw_order_detail_header_label_test_order`, `sw_order_detail_content_test_order_alert`, `sw_order_detail_content_test_order_stamp` and `sw_customer_detail_order_card_grid_columns_number_test_order_label`.
Overrides that replace `sw_order_list_grid_columns_order_number`, `sw_order_list_bulk_edit_grid_columns_order_number`, `sw_order_detail_header_title` or `sw_customer_detail_order_card_grid_columns_number` have to keep the new block inside them, otherwise test orders lose their mark there.
In `sw-order-detail`, the content of the card view now sits in the new element `.sw-order-detail__content`.
Order creation shows its "Test order" switch in the new block `sw_order_create_options_order_switch_test_order` and marks a test order in the new block `sw_order_create_smart_bar_header_label_test_order`.

### Test sessions in the sales channel module

The General tab of a saved Storefront sales channel shows the "Test session" card in the new block `sw_sales_channel_detail_base_test_mode`.

### Overrides of deprecated component members report a deprecation

A `Component.override()` of a deprecated `computed` or method now triggers a deprecation itself, when the component is built in a development build of the Administration.
So does a `Component.extend()` that redefines one of its parent.
Once the major flag is active, it logs an error instead of throwing.
To keep a backward compatible override for older versions without the report, register it inside the experimental `Shopware.Feature.silence()`, and the override of the replacement outside of it:

```javascript
if (!Shopware.Feature.isActive('V6_8_0_0')) {
    const register = () => Shopware.Component.override('sw-example', { methods: { oldMethod() { /* … */ } } });
    // `Feature.silence()` exists since 6.7.17.0.
    Shopware.Feature.silence ? Shopware.Feature.silence('V6_8_0_0', register) : register();
} else {
    Shopware.Component.override('sw-example', { methods: { newMethod() { /* … */ } } });
}
```

See `src/Administration/Resources/app/administration/technical-docs/05-global-object/02-feature-flags-deprecations.md` for details.

### Selects open from the keyboard instead of on focus

Selects built on `sw-select-base`, such as `sw-entity-single-select` and `sw-multi-select`, no longer open when they get the focus.
They open on ArrowDown, ArrowUp, Enter, Space or a typed character, and TAB moves on to the next field.
Backspace and Delete remove the last value of a closed multi select without opening it.
Closing a select with the keyboard returns the focus to it.
While a closed select has the focus, ESC no longer triggers the ESC shortcut of the page, like in a text field.
Automated tests that open a select by focusing it must click it or press one of these keys instead.

Extensions that replace the search input of a select bind the new `searchInputAttrs` prop of the `sw-select-selection` slot to it:

```twig
<template #sw-select-selection="{ searchInputAttrs }">
    <input v-bind="searchInputAttrs">
</template>
```

It keeps the search out of the tab order and lets a typed character reach it.
Other inputs that extensions add inside a select need `tabindex="-1"`, so TAB moves on to the next field.

### Variants lead back to their main product

The back button of the variant detail page now leads to its main product and reads "Main product".
The back link above its content is removed.
The block `sw_product_detail_content_top` stays and only holds an empty `v-if` template, so overrides that continue its `v-if` chain keep working.

### Settings smart bar titles drop the "Settings ›" prefix

Settings pages no longer start their smart bar title with "Settings ›", since the back button names the settings.
Settings pages of extensions can drop that prefix as well.

### Extension points for media usages in the delete dialog and the "Used in" list

Apps and plugins can now show their own usages of media in the media module:

- The media delete dialog renders the component section `sw-media-modal-delete-usage` and publishes the ids of the media selected for deletion as the dataset `sw-media-modal-delete__mediaIds`.
  Media inside selected folders are not included, like in the dialog's own usage check.
- The "Used in" list of the media sidebar renders the component section `sw-media-quickinfo-usage` below the list and publishes the id of the shown media as the dataset `sw-media-quickinfo-usage__mediaId`.
  The dataset changes when another media is selected.

When the delete dialog shows the "Used in" list of the media to delete, that list renders no section and publishes no dataset, so an extension appears only once in the dialog.

Read the datasets with `data.subscribe()`: it answers with the current value right away and again on every change.
`data.get()` answers `null` for a short while after the dialog or the list appeared, because the Administration makes published datasets readable with a delay.

```js
ui.componentSection.add({
    component: 'div',
    positionId: 'sw-media-modal-delete-usage',
    props: { locationId: 'my-app-media-delete-usage' },
});

// In the iframe of the location `my-app-media-delete-usage`
data.subscribe('sw-media-modal-delete__mediaIds', ({ data: mediaIds }) => {
    showUsagesOf(mediaIds);
});
```

### More 6.8 codemods in `administration:upgrade-extensions`

`administration:upgrade-extensions --target=6.8` now also covers Administration changes of Shopware 6.8.
Where the result works on Shopware 6.7.17 and 6.8 alike, it rewrites the code, for example components that are replaced by `mt-*` components and renamed Twig blocks.
Otherwise it writes a `TODO Codemod(6.8, <id>)` comment with the replacement above the spot.
The report lists these spots under "Needs manual work" until they are resolved, and a second run does not write them again.
`UPGRADE-6.8.md` describes the changes they cover.

### Check an extension against the next major with `--target`

`administration:check-extensions -- --target=6.8` also warns about every use of the Administration in an extension that 6.8 removes or changes: overridden components, members an override declares or reads, overridden Twig blocks, snippet keys, position identifiers and data sets.
The warnings come from the new ESLint rule `sw-deprecation-rules/no-removed-public-api`. They never fail the check and never go into the baseline.
Each extension gets a line such as `6.8: 2 use(s) removed or changed` or `6.8: ok`.
`administration:test-extensions -- --target=6.8` runs the specs of an extension with the 6.8 feature flags switched on.

```bash
bin/console administration:check-extensions -- --only=MyPlugin --target=6.8
bin/console administration:test-extensions -- --only=MyPlugin --target=6.8
```

`--target` accepts only the next major of the installed Administration.
`administration:setup-extension-tooling` now writes `var/admin-extension-tooling/public-api.json`, which the check reads, so a setup run takes a few seconds longer.
The check only knows what the installed Administration announces, so a newer 6.7 minor finds more.
The tooling is experimental, so the terms of [Opt-in TypeScript and ESLint configuration for Administration extensions](#opt-in-typescript-and-eslint-configuration-for-administration-extensions-experimental) apply.

### `check-extensions` warns about uses the installed Administration does not have

`administration:check-extensions` now warns about a Twig block that an override template overrides and that the component does not have, about `$super('<name>')` for a name the component does not have, and about a snippet key in a namespace of the core that neither the core nor the extension defines.
It also hints at the override of a private component and at the use of a private member of a public component.
The warnings come from the new ESLint rule `sw-deprecation-rules/no-unknown-public-api`, which the extension preset switches on. They never fail the check and never go into the baseline.
When an extension has such a warning, the check shows its ESLint output and a line such as `Installed Administration: 2 use(s) not found or private.`
A block that another extension adds to a core component is reported as not found, because the check only knows the core.
Pass `publicApiSeverity: 'off'` to `shopwareAdminExtension()` to switch the rule off, or `'error'` to fail on it.
The hints on private components and members are shown by default. Pass `publicApiPrivateHints: false` to hide them and keep the other warnings:

```js
export default shopwareAdminExtension({ tsconfigRootDir: import.meta.dirname, publicApiPrivateHints: false });
```

### More Twig templates in the extension lint preset, at their line

The ESLint preset of the extension tooling and `administration:upgrade-extensions` now also lint Twig component templates whose name has no `.html`, such as `index.twig` or `sw-order-list.twig`.
A server-side template such as `body.xml.twig` stays out.
`administration:check-extensions` can therefore report new errors for such templates; if your plugin keeps a baseline, run `--update-baseline` once they are fixed or accepted.

Findings in Twig templates now carry the line of the template; before, each one stood one line above.
Baselines ignore lines, so they stay valid.
The report of `administration:upgrade-extensions` lists a template spot at the marked line now, below its `TODO Codemod` comment.
A fix in a template that starts with its own `<template>` tag now lands at the right place.

### `check-extensions` knows the Administration components of the Storefront

The data that `administration:setup-extension-tooling` writes now also covers the Administration components of the Storefront, such as `sw-theme-manager-detail`, so both public API checks judge theme overrides of them.
When no block of an override template is in its component, the warning now says that the whole template has no effect.

### Position identifiers and data sets are part of the public API snapshot

`public-api/index.json` of the Administration now lists the position identifiers and data set ids of the Extension SDK, under `positionIdentifiers` and `dataSets`, each with the components that offer it.
The `.api.md` report of a component lists them in the sections `position-ids` and `data-sets`.
A position identifier that gets its value at runtime, such as `positionIdentifier + '__before'`, is a note in the report of its component and is not part of `index.json`.
The format of the files in `public-api/` can still change while the snapshot is being built.

The repository no longer contains `src/meta/position-identifiers.json` and `src/meta/data-sets.json`, which were never part of the Composer package.
Tools that read one of them from the repository have to read `public-api/index.json` instead.
Core contributors run `composer admin:generate-public-api` instead of `composer admin:generate-position-identifier-list` and `composer admin:generate-data-set-list`.
### `sw-mail-template-index` keeps the `listing` mixin in 6.8

The `listing` mixin, the `term` data property and the `getList()` method of `sw-mail-template-index` are no longer deprecated.
This reverses their removal announced in 6.7.7.0.
In the tabbed layout of 6.8, the mixin writes the search term into the route, where the list of the open tab reads it.

### SFC migration converts components registered with their options

`codemod:sfc-migration` and `--with=sfc-migration` of `administration:upgrade-extensions` now also convert components registered with an options object, `Component.register('swag-foo', { … })`.
With `--replace-originals`, `codemod:sfc-migration` replaces such a call with a lazy registration of the `.vue` file, unless the `index.js` runs other code at plugin boot.
`administration:upgrade-extensions` lists the components it did not convert under "Needs manual work".

### Modules and routes are part of the public API snapshot

The Administration now has one `module.api.md` report per core module in `public-api/`, for example `public-api/module/sw-order/module.api.md`.
It lists the routes of the module with the names and paths they have in the router, and the ids of its navigation entries.
`public-api/index.json` lists the modules under `modules`, and the route names and navigation ids under `routes` and `navigation`, each with the module that holds it.
A route or a navigation entry that is marked `@private` itself is left out, with the routes below such a route, while those of a `@private` module are listed.
The format of the files in `public-api/` can still change while the snapshot is being built.
### Delivery notes of one shipment in 6.8

With the major feature flag `v6.8.0.0`, the delivery note dialog of the order documents offers "Whole order" or one of the shipments when the order has more than one shipment.
The shipments are numbered like the delivery cards of the details tab.
The note of one shipment lists only its items, like a note generated with `orderDeliveryId`.
Orders with one shipment see no change.

### `mt-radio-group-list` and `mt-radio-group-card-item` are registered globally

The Meteor components `mt-radio-group-list` and `mt-radio-group-card-item` can now be used in Administration templates without importing them, like the other radio group components.

### Radio fields in core screens use the Meteor radio group

These Administration screens render the Meteor radio group instead of `sw-radio-field`:
the duplicate media modal, the update wizard, the mailer settings and the mailer step of the first run wizard, the promotion discount selection, the search behaviour settings, the product feature set modal, the variant delivery listing, the tax calculation and hreflang settings of sales channels, and the tax display and price basis of customer groups.
The radio buttons in the rows of the default address columns of customers, the sales channel visibility of products and of the listing settings, and the base currency of currency dependent values use `mt-radio-group-indicator`.
The Twig blocks around these fields keep their names.
If your extension overrides one of these blocks or styles the `sw-field__radio-*` classes on these screens, check it against the new markup.

### `sw-radio-field`, `sw-boolean-radio-group` and `sw-radio-panel` are deprecated

`sw-radio-field`, `sw-boolean-radio-group` and `sw-radio-panel` are deprecated and will be removed in 6.9.
Use `mt-radio-group-root` with `mt-radio-group-item`, `mt-radio-group-card-item` or `mt-radio-group-custom-item` instead, see `UPGRADE-6.9.md`.
Development builds log a deprecation warning once per usage site, including the component path that renders it.
The `radio` type of `sw-form-field-renderer` and `sw-order-saveable-field` is removed together with `sw-radio-field`.

The new ESLint rule `sw-deprecation-rules/no-sw-radio-field-usage` of the Administration extension tooling converts `sw-radio-field` usages.
The converted markup needs Shopware 6.7.18 or later, so keep `sw-radio-field` while your extension supports older versions:

```bash
bin/console administration:check-extensions -- --only=MyPlugin --fix
```

Usages with slot content, dynamic bindings, a bound `block` or inheritance props, and usages in a loop or a scoped slot like a data grid cell, are only reported and have to be migrated manually.
`sw-boolean-radio-group` and `sw-radio-panel` have no automatic migration.

### Snippet keys are part of the public API snapshot

The Administration now has one `snippet.api.md` report per snippet folder in `public-api/`, for example `public-api/module/sw-order/snippet.api.md`.
It lists the keys of the English snippets with their placeholders and the number of their plural forms, but not the texts.
`public-api/index.json` lists the folders under `snippetFiles` and maps every key to the folders that define it under `snippets`.
A snippet key has no comment for a `@deprecated` marker, so core announces the removal of a key in a `deprecated.json` beside the `en.json` of its folder, for example `{ "sw-order.detail.title": "@deprecated tag:v6.8.0 - Use {@link sw-order.detail.headline} instead." }`.
The server does not load that file.
The format of the files in `public-api/` can still change while the snapshot is being built.

### Filters, directives and ACL privileges are part of the public API snapshot

The Administration now has one report per folder that registers filters, directives or ACL privileges in `public-api/`, for example `public-api/app/filter.api.md`, `public-api/app/directive.api.md` and `public-api/module/sw-order/acl.api.md`.
A filter is listed with its parameters and its return type, a directive by its name, and a privilege as `<key>.<role>`, for example `order.viewer`, with its category and parent, its dependencies and the privileges it grants.
`public-api/index.json` lists the folders under `filterFiles`, `directiveFiles` and `aclFiles`, and maps every name to the folders that register it under `filters`, `directives` and `privileges`.
A filter, a directive or a privilege that is marked `@private` itself is left out of the index.
Core marks a privilege `@private` or `@deprecated` in the comment above its role, or above the `addPrivilegeMappingEntry` call for all roles of the entry.
A `@deprecated` above a dependency or a privilege in the lists of a role announces that the role stops selecting or granting it.
The format of the files in `public-api/` can still change while the snapshot is being built.

### The public API snapshot shows when a component is deprecated

The report of a component in `public-api/` now shows the `@deprecated` or `@bc-change` marker of the component on its `component` line, for example `component sw-order-user-card  public  js  [deprecated tag:v6.8.0]`.
Core writes that marker in the comment directly above the `export default` of the component, above the `export { default } from './….vue'` that re-exports its `.vue` file, or above its registration.
These are the same comments that make a component `@private`.
The position identifiers and data sets of a deprecated component are announced to go away with it.
### The time range condition renders with `sw-condition-generic`

The rule builder renders the "Time range" condition (`timeRange`) with `sw-condition-generic`.
Stored conditions keep their format.

`sw-condition-time-range` is deprecated and will be removed in v6.8.0.
The core no longer renders it, and extensions have to be adjusted:

- Overrides of `sw-condition-time-range` and its `sw_condition_time_range_*` blocks no longer show up in the rule builder.
  Override the block `sw_condition_generic_fields` of `sw-condition-generic` and check `condition.type === 'timeRange'` instead.
- Styles and end-to-end selectors for `.sw-condition-time-range` have to use `.sw-condition__condition-type-timeRange`.
- Conditions of an extension that are registered with `component: 'sw-condition-time-range'` have to use `sw-condition-generic` and describe their fields in `Rule::getConfig()`.

### Extension Jest runs on the shared config fail on unasserted deprecations (experimental)

An extension that uses the shared Jest config, `extension-tooling/jest.mjs`, also uses its deprecation baseline `.shopware-admin-deprecation-baseline.json` in the config's `rootDir`: a test fails on a deprecation it neither asserts nor finds in the baseline.
Create or update the baseline with:

```bash
DEPRECATION_BASELINE=update composer admin:test-extensions -- --only=MyPlugin                              # platform checkout
DEPRECATION_BASELINE=update composer admin:test-extensions -- --only=MyPlugin --target=6.8
DEPRECATION_BASELINE=update bin/console administration:test-extensions -- --only=MyPlugin                  # Composer install
DEPRECATION_BASELINE=update bin/console administration:test-extensions -- --only=MyPlugin --target=6.8
```

### Detail pages load the new entity when the id in the URL changes

When a user switches from one entity to another without leaving the page, for example through the global search or browser back, these components now call `createdComponent()` again.
Before, they kept showing and saving the previous entity.

If your plugin overrides `createdComponent()` of one of them, the override now runs on every switch, not only once.
Make sure that it can run several times, for example without adding the same event listener again, and that it resets data your plugin keeps for the previous entity.

Affected components:

- `sw-generic-custom-entity-detail`
- `sw-newsletter-recipient-detail`
- `sw-order-details-state-card`
- `sw-settings-country-detail`
- `sw-settings-currency-detail`
- `sw-settings-custom-field-set-detail`
- `sw-settings-customer-group-detail`
- `sw-settings-delivery-time-detail`
- `sw-settings-document-detail`
- `sw-settings-listing-option-base`
- `sw-settings-number-range-detail`
- `sw-settings-payment-detail`
- `sw-settings-product-feature-sets-detail`
- `sw-settings-salutation-detail`
- `sw-settings-snippet-detail`
- `sw-settings-tax-detail`
- `sw-settings-tax-provider-detail`
- `sw-sso-users-permission-user-detail`
- `sw-users-permissions-role-detail`
- `sw-users-permissions-user-detail`

## Storefront

### Storefront sliders respect reduced motion

Image and product sliders and image galleries skip slide animations and disable automatic rotation for shoppers who prefer reduced motion.

### Slider clones skip more focusable elements in the tab order

Cloned slides of `BaseSliderPlugin` and its subclasses (product and gallery sliders) now also take form elements, iframes, `summary` elements and elements with a `tabindex` or `contenteditable` attribute out of the tab order, not only links, buttons and images.
Clones only exist for sliders with the tiny-slider option `loop` enabled.
The new plugin option `focusableElementsSelector` holds the selector, with the default `a, button, img, input, select, textarea, iframe, summary, [tabindex], [contenteditable]`.
Plugins that need further elements skipped can extend it per slider, for example for the CMS product slider:

```twig
{% block element_product_slider_slider %}
    {% set productSliderOptions = productSliderOptions|merge({
        focusableElementsSelector: 'a, button, img, input, select, textarea, iframe, summary, [tabindex], [contenteditable], .my-focusable'
    }) %}
    {{ parent() }}
{% endblock %}
```

### Shared default address shown as one card in the address book

When a customer's default shipping and default billing address are the same, the account address book now shows one card with both default badges instead of two identical cards.
If your theme overrides the block `address_item_badge`, also render the billing badge when both `defaultShipping` and `defaultBilling` are set.

### Videos render their caption tracks

Videos with linked caption files render one `<track kind="captions">` per caption, in the CMS video element and wherever `utilities/video.html.twig` is used.
Videos without player controls render no tracks, because shoppers could not switch the captions off there.
The track of the default caption carries the `default` attribute, so browsers show it when the video starts.
The tracks come from the new template `utilities/video-captions.html.twig`, with the new blocks `video_utility_captions` and `element_video_media_captions` around it.
If you overwrite `video_utility_video` or `element_video_media`, include the template to keep the captions.

The tracks load their file from the new Storefront route `frontend.video.caption` (`/video-caption/{videoId}/{mediaId}`) instead of the media URL, because browsers skip caption tracks from another origin like a CDN.
Its response carries an `ETag`, so browsers that already have the file get a `304 Not Modified`.
The route serves the text of every caption file that is linked to a video, also of a private file.
### Stable JSON-LD identifiers

With `JSON_LD_DATA` enabled, product, category, and landing page identifiers now use technical URLs instead of SEO URLs.
With `JSON_LD_DATA` enabled, the `@id` of the `WebPage` node on product, category, and landing pages now uses the technical URL instead of the SEO URL.
The `Product` and `ProductGroup` identifiers use technical URLs as well, so renaming an entity does not change its `@id`.

### Production Vite builds generate JavaScript SBOMs

Production Vite builds now generate CycloneDX JSON inventories at `Resources/sbom/storefront/shopware.cdx.json` for the shared Shopware module and `Resources/sbom/storefront/components.cdx.json` for each bundle's components. The reports are kept outside public assets and are not published by `assets:install`. Extension component builds include bundled npm packages regardless of their development-dependency classification, including when using custom Vite configurations. The reports also include dependencies bundled into Web Workers, including shared and inline workers. Retain these reports when packaging extensions after source cleanup.

### Paginated category listings are crawlable

The default storefront `robots.txt` now contains `Allow: /*?p=` and `Disallow: /*?p=*&` alongside the existing rule `Disallow: /*?`, so search engines can crawl paginated category listings like `/category/?p=2`.
The default rules still block sorted, filtered, and search pagination URLs such as `/category/?p=2&order=price-asc`, `/category/?p=2&properties=…`, and `/search?p=2&search=…`.
Shops that want to keep pagination out of crawling can override the `robots_txt_content_default_rules` block.

A category page only gets a paginated canonical like `/category/?p=2` when it shows a product listing on that page, other pages keep their clean canonical.
From the second listing page on, the meta title ends with the page number, for example `Seasonal decoration – Page 2`.
The format comes from the new snippet `general.pagination.metaPageSuffix`, set it to `%content%` to keep the title unchanged.

### Text alternative for the legal guarantee notice

The notice SVGs are now `aria-hidden`, and the notice link is described by the notice's text, visually hidden and rendered by the new Twig filter `sw_legal_guarantee_notice_text`.
The link's `aria-label` uses the new snippet `checkout.confirmLegalGuaranteeNoticeYourEuropeLink`, which says that it opens a new tab.
Theme overrides of the notice templates should keep the link's `aria-label` and `aria-describedby` and the hidden text.

### YouTube and Vimeo cookie entries can be hidden per sales channel

Two new settings in Basic information > Legal and compliance hide the "YouTube video" and "Vimeo video" entries from the cookie consent of a sales channel: `core.basicInformation.hideYoutubeVideoCookieEntry` and `core.basicInformation.hideVimeoVideoCookieEntry`.
Both default to `false`, so existing shops keep both entries.
Enable them when the matching CMS element is not used, so customers are not asked for consent to unused services.
The CMS elements are not changed and still ask for consent in their own overlay.

### Manufacturer filter sorting

The Storefront manufacturer filter precomputes lowercase translated names before sorting.
Themes can use `manufacturers.sortByName()` on a `ProductManufacturerCollection` to sort it in place in the same case-insensitive order while retaining entity keys.

### Account order document sorting

The account order document list now sorts documents in PHP before rendering.
Themes can use `order.documents.sortByCreationDateDescending()` to sort a `DocumentCollection` in place while preserving keys and the existing newest-first ordering.

### Thumbnail srcsets sort by width

The Storefront thumbnail utility now sorts thumbnails by width descending instead of comparing thumbnail entities.
When `loadOriginalImage` is enabled, the original image's width descriptor is now based on the largest thumbnail.
Themes can use `media.thumbnails.sortByWidthDescending()` to apply the same ordering in place while preserving entity keys.

### Modals and offcanvas move the keyboard focus to their first focusable element

Modals opened with `PseudoModalUtil` and every offcanvas now focus their first focusable element when they open, instead of the dialog element itself.
An element with the `autofocus` attribute inside the dialog takes precedence.
The same logic is available for custom dialogs with the new `window.focusHandler.setInitialFocus(container)`.
JavaScript that sets its own focus after opening a modal or offcanvas keeps working, as it runs after the default focus.

### Test session bar

The new routes `frontend.test-session.start` and `frontend.test-session.end` start and end a test session in the Storefront.
The cookie `sw-test-session` tells JavaScript on cached pages that a test session is active, and the new plugin `TestSessionBar` is only registered while it is set.
The bar is rendered in the new block `base_test_session_bar` of `base.html.twig`, its colours come from the SCSS variables `$test-session-bar-bg` and `$test-session-bar-color`.
While it shows, the custom property `--test-session-bar-height` on the root element holds the space it takes at the top, including a staging notice above it, so themes can offset their own sticky elements.
Test orders send no Google Analytics `purchase` event and no enhanced conversions data: `window.trackOrders` is empty on pages that show a test order.

### Maintenance mode redirects a POST with 303

In maintenance mode, the Storefront redirects requests other than `GET` to the maintenance page with `303` instead of `307`, as browsers repeated a `POST` there endlessly.
The `MaintenanceRedirectEvent` of these requests carries no `redirectTo`, because their routes cannot be opened with `GET` afterwards.

### The spatial gallery viewers show scene states

The spatial gallery viewers (`data-spatial-gallery-slider-viewer` and `data-spatial-zoom-gallery-slider-viewer`) accept the new option `sceneStateUrl`, which defaults to `null`.
When it is set, the viewer fetches the DIVE scene state JSON from that URL and shows the whole scene instead of the model behind `modelUrl`.
Without it, the viewers show the model as before.
A state that cannot be fetched within 15 seconds or is not a JSON object disables the slide, as a model that cannot be loaded does.

```twig
<canvas
    data-spatial-gallery-slider-viewer
    data-spatial-gallery-slider-viewer-options="{{ { sceneStateUrl: stateUrl, sliderPosition: 0 }|json_encode }}"
></canvas>
```

A state URL on another host needs CORS headers that allow the shop's origin.
The state is loaded in `SpatialBaseViewerPlugin::createQuickView()`, so plugins that override it to load a state themselves keep working unchanged.
To change how the state is fetched, for example to send credentials, override the protected method `SpatialBaseViewerPlugin::loadSceneState()`.

The option is experimental and becomes stable with 6.8.0.

### The cart widget forwards affiliate tracking codes

The `CartWidget` JavaScript plugin forwards `affiliateCode` and `campaignCode` from the page URL with its request to `frontend.checkout.info`.
The `AFFILIATE_CODE_KEY` and `CAMPAIGN_CODE_KEY` constants on `AffiliateTrackingListener` are deprecated.
Use the corresponding constants on `OrderService`.

With `CACHE_REWORK` enabled, Storefront pages opened with these codes can be served from the HTTP cache, while the legacy cache bypass remains the default in 6.7.
Before enabling the flag, check the [theme and reverse proxy guidance](UPGRADE-6.8.md#affiliate-tracking-on-cached-storefront-pages).

### Theme config merges the whole parent chain

The merged theme config contains the fields of every ancestor of a theme, also of a grandparent that only the parent theme names in its `configInheritance`.
These fields now show up in the compiled SCSS variables and in the theme config of the Administration, so a three-level theme chain compiles without `Undefined variable` errors.
An ancestor is now always merged before its descendant, even if the `configInheritance` of the main theme names them the other way round, so a theme always overrides its own ancestors.

### New Twig blocks around the product listing pagination conditions

The conditions that decide whether the top action bar and the bottom pagination of the product listing are rendered are now wrapped in their own blocks in `storefront/component/product/listing.html.twig`:

- `element_product_listing_pagination_nav_actions_wrapper` wraps the `searchResult.total > 0` condition around `element_product_listing_pagination_nav_actions`.
- `element_product_listing_pagination_nav_bottom_wrapper` wraps the `searchResult.total > searchResult.limit` condition around `element_product_listing_pagination_nav_bottom`.

Override these blocks to change when the elements are rendered, without overriding `element_product_listing_wrapper_content`.

## Hosting & Configuration

### Responses with a mismatching `sw-cache-hash` are no longer cacheable

With `CACHE_REWORK` disabled, responses for a client hash that differs from the resolved context now carry `Cache-Control: private, no-store` and the `sw-dynamic-cache-bypass: 1` header.
The same headers apply when a response is marked as non-cacheable, for example after displaying a flash message.
This applies even when an extension has already set a shared max age.
Cookie-free visits in the domain's configured currency remain cacheable when the context requires no hash for other reasons.
Clear the HTTP cache after the update, for example with `bin/console cache:clear:http`, to remove entries that were stored before this change.

### New index on the order table

The update adds the column `is_test` and the index `idx.order.is_test` to the `order` table.
InnoDB builds the index online, but on shops with millions of orders the migration can take longer than usual.

### Lifetime of test session tokens

`shopware.checkout.test_session_token_ttl` sets how long a token can start test sessions, as an ISO 8601 duration, `PT15M` by default.
A forwarded token starts test sessions until it expires, so keep it short.

### `translation:download` can load a specific translation package

`bin/console translation:download` got three options to load a specific state of the translations instead of the newest one.
`--release` loads the package that was published for a Shopware release.
`--major` loads the newest package of a Shopware major.
`--package` loads a package by its exact name.

```bash
bin/console translation:download --release=6.7.16.2
bin/console translation:download --major=6.7
bin/console translation:download --package=2026-12-01-c33e3ef
```

The packages are the releases of the [translations repository](https://github.com/shopware/translations/releases).
Packages for Shopware releases exist from 6.7.2.0 on.
When the package cannot be loaded, the command fails and does not download the newest translations instead.
The base URL of the packages can be changed with `shopware.translation.archive_packages_url`.

### Shopware releases read the translations of their own release

The translations follow the Shopware development, so the newest ones can contain changes a released Shopware version does not know, for example renamed placeholders.
An installation of a Shopware release now reads the translation package of its own release by default.
This applies to the Administration, the `translation:*` commands and the scheduled translation update.
With the next update of the translations, an installation that read the newest translations so far is moved to the package of its release.

The package also holds the plugin translations, fixed at the same point in time as the Shopware translations.
Translations of snippets that a plugin adds afterwards are missing until the installation is updated to the next Shopware minor, or until it reads the newest translations.

An installation that sets its own `repository_url` or `metadata_url`, or an `archive_manifest_url` outside the releases of the translations repository, keeps reading only those, so a mirror is not bypassed.
Set `package_files_url`, and `archive_packages_url` for the archive download, to read packages from your mirror.

To keep reading the newest translations, choose "Always use newest translations" in the dropdown of the "Update all snippets" button in the language settings, or call `POST /api/_action/translation/source`.
Both update all installed translations from the chosen source.
Without the Administration, set the system config, which applies from the next translation update on:

```bash
bin/console system:config:set --json core.translation.useReleasePackage false
```

Set `enforce_release_package` to enforce the package of the installed release.
The Administration does not offer the dropdown then.

```yaml
shopware:
    translation:
        enforce_release_package: true
```

### Main product detail pages can show the URL of the displayed variant

The new listing setting `core.listing.showDisplayedVariantUrl` ("Show URL of displayed variant") is disabled by default.
When it is enabled, the detail page of a main product that displays a variant, for example the main variant or the best variant, replaces the URL in the address bar with the SEO URL of that variant.
Query string and hash are kept, and the response itself does not change.
The URL is replaced by the new storefront plugin `DisplayedVariantUrl` from the new block `page_product_detail_displayed_variant_url` in `storefront/page/content/product-detail.html.twig`.

# 6.7.17.1

## Security Fixes

### Twig templates can no longer render arbitrary controllers

Twig `controller()` now accepts only controllers that are explicitly allowed for a template sub-request.
A template can no longer use `render(controller(...))` to call a PHP function, a service method, or a controller action and thereby skip that action's route checks.
`render()`, `render_*()`, and `fragment_uri()` check every controller reference again, also one passed as the `alt` option.
A fragment URL passed to `render()` or `render_esi()`, directly or as the `alt` option, is rejected with `FRAMEWORK__TWIG_FRAGMENT_URI_NOT_ALLOWED`.

Embed a real route with `render_esi(path('route_name'))` or `render(url('route_name'))` instead.
The profiler query explain action and the Symfony Web Profiler panels remain available in development.
A plugin that still needs an unrouted template call tags that controller service with `shopware.twig.allowed_controller` and sets the `controller` attribute to `ClassName::method`.
That call does not pass through the route's access checks, and the template cannot supply the context, cart, sales channel, OAuth, or maintenance attributes of that request, so only tag an action that is safe to render from any template.
A rejected reference fails template rendering with `FRAMEWORK__TWIG_CONTROLLER_NOT_ALLOWED`.

### Apps publish assets only to their own asset directory

Shopware now publishes the assets of an App only to the App's own directory below `public/bundles`.
Installing or updating an App fails with status code `400` in these cases:

- `FRAMEWORK__INVALID_ASSET_DIRECTORY`: the App name does not resolve to a directory of its own.
- `FRAMEWORK__ASSET_DIRECTORY_IN_USE`: a bundle, a plugin or another App already uses that directory.
  A plugin counts even when it is not installed, so remove it from the shop to install or update the App.
- `FRAMEWORK__INVALID_ASSET_PATH`: a file in `Resources/public` resolves to a path outside that directory.

`bin/console assets:install` skips an App in these cases and prints a warning.

### App asset validation

Fixed an app vulnerability that could publish executable files and web server configuration to the public filesystem.
App assets are now validated before publication.
Apps may publish stylesheets, scripts, source maps, JSON, WebAssembly, web manifests and fonts, and every file type of `shopware.filesystem.allowed_extensions`, which also limits public media uploads.
Script and server configuration files are rejected regardless of this configuration, also when the script extension is not the last one of the file name.
Unsupported files are skipped and logged; regenerating the assets of active apps also removes previously published copies.
Theme asset directories of apps must be located inside the app; other directories are skipped and logged.

App authors must use supported file types.
HTML is not allowed by default, so apps that ship HTML pages, for example a bundled PDF viewer or an iframe page, must serve them from their own server.
A shop that changed `shopware.filesystem.allowed_extensions` changes what apps may publish as well.
Extensions added through `MediaFileExtensionWhitelistEvent` do not apply to app assets.
If your shop needs HTML files from apps, add `html` to `shopware.filesystem.allowed_extensions` and serve the public filesystem from a separate domain or with a `Content-Security-Policy: sandbox` header.

Operators must clean up files that were published before the update:

- Run `bin/console assets:install --force` and `bin/console theme:compile` without `--keep-assets` after the update.
- Delete unsupported files from the `bundles/` directories of inactive or removed apps.
  Asset installation only regenerates active apps.
- Delete directories in `theme/` that no sales channel uses anymore.
  Compiling a theme writes a new directory, and the scheduled task `theme.delete_files` removes the old one only after a grace period.
- Apply the cleanup to every storage that serves the public filesystem, for example a remote bucket, and purge CDN and proxy caches.

### Store API base URL and domain verification are hardened

The system config key `core.store.apiUri` is now part of the static configuration in `shopware.system_config.default`, with the value `https://api.shopware.com`.
The system config endpoints `POST /api/_action/system-config` and `POST /api/_action/system-config/batch` reject a different value with `400 SYSTEM__MANAGED_SYSTEM_CONFIG_CANNOT_BE_CHANGED`, and a value stored in the database is ignored.
To use a different Store API host, set it in the `shopware.yaml` of your project:

```yaml
shopware:
    system_config:
        default:
            core.store.apiUri: 'https://store-api.example.com'
```

The license domain verification of the First Run Wizard now only writes a verification file with a plain `.html` or `.txt` file name and short alphanumeric content; other files fail the verification.

### Twig restricts unsafe object methods

Twig templates can no longer call magic methods starting with `__`, or `unserialize()`, on objects.
Move object initialization into PHP and pass the initialized objects to templates.
Direct calls to `Closure::fromCallable()`, `bind()`, `bindTo()` and `call()` are also restricted.
Pass arrow functions directly to supported Twig filters or collection methods instead of calling `__invoke()`.
Direct `uasort()` and `uksort()` calls on `ArrayIterator` and `ArrayObject` are restricted.
Use the result of the Twig `sort` filter with an arrow function to sort values.
Sort by key in PHP before passing data to templates.
Direct `replaceMatches()` calls on Symfony string objects are restricted.
Move regular-expression replacements into PHP and pass the result to templates.

### Administration password recovery tokens are no longer stored

Shopware stored the raw Administration password reset token in `user_recovery.hash`, so any read of that
table — a backup, a replica, a support dump — exposed a usable credential for every administrator with a
reset in progress. Only a SHA-256 verifier of the token is stored now, and the token itself exists only in
the emailed link.

Two consequences for integrations:

- `UserRecoveryEntity::getHash()` returns an opaque random value unrelated to the reset token. Nothing can
  reconstruct a reset link from the database any more. The field was never readable through the Admin API or
  the Sync API, so only PHP code with user or system scope is affected.
- Recovery links issued before the update stop working, because a verifier cannot be derived from a stored
  token. Affected administrators request a new link. Every such link was already within two hours of
  expiring.

An outstanding recovery link is now invalidated when the account's password or email address changes, or
when the account is deactivated; a deactivated account cannot complete a reset. Reactivation needs a fresh
request.

If your integration needs to know that a recovery was issued, subscribe to `user.recovery.request` and read
`UserRecoveryRequestEvent::getRecoveryData()`.

A reset link is valid for 30 minutes instead of two hours. A migration rewrites the shipped
`user.recovery.request` mail template, which announced two hours, in English and German. Templates that were
edited in the Administration are left untouched, so adjust their wording yourself.

### Administration password recovery records are protected

The Administration recovery entity permits DAL reads and writes in user and system scope.
Integrations that initiate recovery should use `POST /api/_action/user/user-recovery`.
Generic Admin API and Sync API operations denied by the entity protection return HTTP 403 with error code `0`.

### Administration password recovery link validation

Start recovery with `POST /api/_action/user/user-recovery` and the user's `email`.

Check a token with `POST /api/_action/user/user-recovery/token/check`, sending it in the JSON body under
the `token` key, so that it is not recorded in access logs, proxies or browser history.
`GET /api/_action/user/user-recovery/hash` still works with its `hash` query parameter but is deprecated and
is removed in 6.8.

Complete the reset with `PATCH /api/_action/user/user-recovery/password`. Send the token under `token`;
the `hash` field is still accepted but deprecated.

A rejected reset no longer echoes the submitted value back in the error response, and token check responses
are sent with `Cache-Control: private, no-store`.

### Recipient details for Administration recovery emails

`UserRecoveryRequestEvent` now carries a `Shopware\Core\System\User\Recovery\UserRecoveryStruct` instead of
the `user_recovery` DAL entity. Listeners read it with `getRecoveryData()`:

```php
public function onRecoveryRequested(UserRecoveryRequestEvent $event): void
{
    $recovery = $event->getRecoveryData();

    $recovery->getRecoveryId();
    $recovery->getUserId();
    $recovery->getUser()->getEmail();
    $recovery->getUser()->getFirstName();
    $recovery->getUser()->getLastName();
}
```

`getUserRecovery()` is deprecated and removed in 6.8. It keeps working in 6.7 and rebuilds the entity in
memory, so `getHash()` on it returns an empty string.

Flow mail templates are unaffected: `userRecovery.user.firstName`, `userRecovery.user.lastName` and
`resetUrl` keep resolving.

### Renamed recovery methods

The reset value is a bearer token, not a hash. These replacements exist now; the old names are deprecated
and removed in 6.8.

| Deprecated | Replacement |
| --- | --- |
| `UserRecoveryService::checkHash()` | `UserRecoveryService::checkToken()` |
| `UserRecoveryService::getUserByHash()` | `UserRecoveryService::getRecoveryByToken()` |
| `UserRecoveryService::updatePassword($hash, …)` | same method, parameter renamed to `$token` in 6.8 |
| `userRecoveryService.checkHash()` (Administration) | `userRecoveryService.checkToken()` |
| `userRecoveryService.updateUserPassword($hash, …)` (Administration) | same method, first parameter is now the token |

`getUserByHash()` returned a `UserEntity`; `getRecoveryByToken()` returns the recovery struct, which carries
the account's username and recipient details without loading the entity.

### Administration recovery records are owned by SQL

`Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition`, `UserRecoveryEntity` and
`UserRecoveryCollection` are deprecated and are removed in 6.8, together with the `user_recovery.repository`
service and the DAL events of that entity. The table itself stays and is written only by the recovery
actions. Move repository reads and writes for the reset workflow to those actions, and listeners that
detected issuance through DAL write events to `user.recovery.request`.

An expired token, or one whose account was deactivated, now resolves to nothing rather than still
identifying the account.

Checking and redeeming a recovery token are limited per client network through the new
`shopware.api.rate_limiter.user_recovery_token` limit, so a token cannot be guessed. Setups behind a proxy
or a headless frontend must configure trusted proxies to keep the real client IP.

For a rolling deployment, apply the 6.7 database migrations before routing recovery requests to upgraded
application processes or starting upgraded workers.

### Apps can't change the user in `sw-app-user-id`

An app that sends the `sw-app-user-id` header can't change the user in that header or its access keys.
These writes are rejected with `403` and `USER__USER_CHANGE_NOT_ALLOWED`, like for any other non-admin caller.

### Administration sales channel proxy routes require order creation privileges

The Administration Store API proxy at `/api/_proxy/store-api/{salesChannelId}/{_path}` now requires `sales_channel:read`.
Creating an order through `/api/_proxy-order/{salesChannelId}` requires `order:create`.
Both privileges are already part of the standard "Orders creator" permission.
Integrations with custom ACL roles must add the corresponding privilege.

When switching the customer for a manual order, requested checkout permissions are now restricted to the permissions supported by the Administration order flow.
Unsupported permissions are ignored.

Malformed permission values are treated as an empty list.

# 6.7.17.0

## Critical Fixes

### Many-to-many associations restrict deletes again

Since 6.7.12.0, `RestrictDelete` on many-to-many associations, and on other associations to entities with a composite primary key, did not stop a delete.
Such deletes are refused again with `409 FRAMEWORK__DELETE_RESTRICTED` while another entity still references them.

### A failed theme save keeps the saved theme config

Saving a theme in the Administration (`PATCH /api/_action/theme/{themeId}?reset=1`) now resets the theme config and writes the new values in one transaction.
Before, a failure between the two writes left the theme without any of its saved settings.
The theme is compiled after the commit.
For that, `ThemeService::updateTheme()` skips the compile when the context has the new state `ThemeService::STATE_SKIP_COMPILE`.
Classes overriding `updateTheme()` without calling the parent method should handle that state.

## Core

### Address-format snippets use Twig whitespace control

The shared address-format renderer uses Twig whitespace control instead of the deprecated `spaceless` filter.
Whitespace between HTML tags within custom snippets is now preserved; use Twig whitespace control in those snippets when the tags must be adjacent.

### JSON keys named extensions in DAL criteria

DAL filters, sorting and aggregations preserve JSON keys named `extensions`, including paths such as `customFields.extensions.foo`.
Previously, these paths could silently read a different JSON key.

### Cart deliveries and transactions carry a payload into the order

Cart deliveries and transactions have a `payload`, which the order stores in the new `payload` field of `order_delivery` and `order_transaction` and keeps through order edits.
Their payload methods work like the ones of line items.
`setPayloadValue($key, $value, protected: true)` keeps a key out of the Store API cart response, but Store API order responses still contain it.
Unlike a line item payload, it does not survive the next cart calculation.
Keep your state on line items or in a cart extension, and write the delivery payload in a cart processor after the `DeliveryProcessor`.
At checkout, a payment handler can set the transaction payload in its `validate()` method, which receives the calculated cart right before the order is written.
Any other extension sets it on the converted order data in the `CartConvertedEvent`.

### Attribute entities can generate the reverse side of a many-to-many association

`Shopware\Core\Framework\DataAbstractionLayer\Attribute\ManyToMany` now accepts `reversedBy`, `reverseApi` and `reverseOnDelete`:

```php
#[ManyToMany(entity: 'product', onDelete: OnDelete::CASCADE, api: true, reversedBy: 'attributeEntities', reverseApi: ['admin-api' => true, 'store-api' => false], reverseOnDelete: OnDelete::CASCADE)]
public array $products = [];
```

When `reversedBy` is set, the target entity (`product` in the example) gains a reverse many-to-many association with that property name over the same mapping table, added as an entity extension and therefore available on the target struct through its extensions for loading and filtering.
`reverseApi` and `reverseOnDelete` control the reverse association's API visibility and delete behaviour independently; when omitted, they mirror the forward association's `api` and `onDelete`.
Without `reversedBy`, the relation stays one-sided as before.

### Rules can be evaluated per cart delivery

The new scope `Shopware\Core\Checkout\Cart\Rule\DeliveryRuleScope` extends `CartRuleScope` and carries the cart delivery a rule is evaluated for.
The shipping address rules (`ShippingCountryRule`, `ShippingStateRule`, `ShippingZipCodeRule`, `ShippingStreetRule`, `ShippingCityRule`) and `ShippingMethodRule` read the delivery instead of the sales channel context when they are matched in that scope.
Every other scope behaves as before.

With the `v6.8.0.0` feature flag active, the `DeliveryProcessor` matches the rules a delivery's shipping method references (availability rule, price row rules, calculation rules) against each delivery and stores the matching ids on the delivery, available through `Delivery::getRuleIds()`.
`DeliveryCalculator` and `DeliveryValidator` then select rule based price rows and check the availability rule per delivery.
A cart with a single delivery gets the same result as before, and a delivery without matched rule ids keeps using the rule ids of the sales channel context.
In a `DeliveryRuleScope` the shipping address rules read only the delivery's address and do not fall back to the customer's active shipping address.

Custom rules that read `getShippingLocation()` or `getShippingMethod()` from the sales channel context should read them from `$scope->getDelivery()` when the scope is a `DeliveryRuleScope`, otherwise they decide by the context for every delivery.
See `UPGRADE-6.8.md` for an example.

### Rule conditions can apply to a single cart delivery

The new container condition `deliveryContainer` (`Shopware\Core\Checkout\Cart\Rule\DeliveryContainerRule`) matches its conditions against the delivery of a `DeliveryRuleScope`.
Inside it, the cart holds only the delivery's line items and the delivery itself, while the price and the cart data stay those of the whole cart.
Core only matches rules for a single delivery with the `v6.8.0.0` feature flag active; until then, and in every other scope, its conditions read the whole cart.
Custom conditions that read the cart's line items or deliveries work inside the container without changes.

With the `v6.8.0.0` feature flag active, the rule builder offers "Whole cart" or "This delivery" on the cart weight, cart volume and free shipping item conditions.
"This delivery" wraps the condition in the new container, "Whole cart" stays the default.
The Administration doesn't offer rules using it for payment methods or promotions, because only shipping method availability and price rows evaluate a rule per delivery.

### Rule Builder: new "Item with longest side and girth" condition

A new line item rule condition `LineItemDimensionLongestAndGirthRule` (`cartLineItemDimensionLongestAndGirth`) was added. It matches the cart against the longest side plus girth of each individual line item. It is calculated as `longest side + 2 * (shortest side + second shortest side)`. This condition allows for more precise shipping rules based on the dimensions of the items in the cart.

### Mails and documents list every shipment

`OrderDeliveryCollection::getShipments()` returns the deliveries that are not shipping discounts, sorted by their `position`.
Deliveries with the same position, like every delivery of an order placed before 6.7.17.0, list the primary delivery first when its id is passed, then by shipping costs.
The cart's `DeliveryCollection::getShipments()` returns the cart deliveries that are not shipping discounts in cart order, which becomes their `position` when the order is placed.
The storefront, the mails, the documents and, with `v6.8.0.0`, the Administration list shipments in this order, so a shipment has the same number everywhere.
When an order has more than one shipment, the default order confirmation, payment received and payment reminder mails list each shipment with its shipping method, address, shipping costs and delivery period.
The delivery status mails name the shipment whose state changed when the flow provides `orderDelivery`, and list every shipment with its state otherwise.
A migration updates these mail templates unless they were changed in the Administration.
Documents keep one shipping costs row with the shipping total of the order; this row and the shipping method line name each shipping method of the shipments once.
The invoice shows the shipping address of the primary delivery.
Orders with one shipment render as before.

### Elasticsearch indexing uses bounded memory

`es:index` and automatic reindexing after updates now dispatch batches while scanning the catalog, reducing PHP memory usage for large catalogs.
This also applies when running `es:index --no-queue`.
Queued indexing still requires sufficient message transport capacity.

### Services can be reset between requests in long running runtimes

With the new `LONGRUNNING_ENVIRONMENT` feature flag, services tagged with `kernel.reset` are reset between two requests handled by the same kernel instance, as in a plain Symfony application.
Without the flag the reset never runs, so resettable services keep their state for the whole lifetime of a worker in long running runtimes (for example FrankenPHP worker mode, RoadRunner, or Swoole).
Enable the flag if you run Shopware in such a runtime; in PHP-FPM setups it changes nothing.
Extensions that rely on state surviving across requests must move that state to an explicit cache or store.

The flag also disables Symfony's own `http_cache` service, even if `framework.http_cache.enabled` is set in the project configuration.
HTTP caching keeps being handled by Shopware's own cache layer.
Projects that reference the `http_cache` service must remove those references before enabling the flag.
The flag becomes the default with Shopware 6.8.

### Sensitive mail logs contain metadata only

Password recovery and customer double-opt-in mail logs contain delivery metadata instead of bodies, template data or complete messages.
Sensitive-mail error logs contain exception classes and codes instead of messages and traces.
Shopware exceptions retain their domain error codes.
Sensitive events no longer update stored mail-template sample data.
Other mail types retain content logging and Administration body previews.
Mail events implementing `MailAware` can use `#[Shopware\Core\Framework\Event\SensitiveMail]` to opt into this policy.
Subclasses inherit the policy, and the sensitivity flag is preserved in stored and buffered flows.
Direct callers can use `sensitive: true` in mail data or template data, or call `Mail::setSensitive(true)`.
The classification is stored privately on the Shopware mail object and survives queue serialization.
Messages that are not Shopware `Mail` objects, including signed messages, use metadata-only logging.
Existing log entries and stored sample data are not modified.
Previously queued flows retain their original classification.
Previously queued Shopware mails without a stored flag keep the default non-sensitive classification.

### Customer language check on sales channel change

The customer language check from [#14836](https://github.com/shopware/shopware/pull/14836) now also runs when only the sales channel changes.

### Missing plugin conditions in stored carts

Stored carts can be recalculated when a rule container references a condition whose PHP class is no longer available, for example an uninstalled plugin.
Unavailable child conditions are replaced with `UnknownConditionRule`, which evaluates to false.
A NOT container whose child is an `UnknownConditionRule` also evaluates to false.

`Container` now implements `__unserialize()` and continues to call subclass `__wakeup()` hooks for compatibility while the `v6.8.0.0` feature flag is disabled.
If your custom rule container relies on `__wakeup()`, move that logic into `__unserialize(array $data): void`, call `parent::__unserialize($data)` before running it, and remove the old `__wakeup()` implementation to avoid running the logic twice.
The compatibility call is removed in 6.8.

### Multiple SQL statements restricted in 6.8

With `DISABLE_SQL_MULTI_STATEMENTS=1`, application database connections reject multiple SQL statements in a single call.
This flag is also enabled by `V6_8_0_0=1` unless explicitly disabled.
Execute statements separately in extensions.
Separating read and write statements also improves compatibility with SQL proxies that cannot route mixed read/write batches in a single query.
Migration execution, discovery, and bookkeeping now always use a separate primary connection, even while the flag is disabled.
The connections passed to migration `update()` and `updateDestructive()` methods and the installer explicitly allow multiple statements.

### Promotion code rate limiting

Promotion code submissions through the Store API and Storefront now share a separate rate limit.
Promotion codes use a separate allowance from the per-item `cart_add_line_item` limit, so submitting a different code does not start a new allowance.
Configure the backoff policy through `shopware.api.rate_limiter.promotion_code`.
Store API clients receive HTTP 429 when throttled, while Storefront shoppers receive a message with the waiting time.

### Webhooks are authorized against their owner

Webhooks created through the Admin API without an app now belong to the user or integration that created them, and only receive the events their owner is allowed to read. Nothing changes for webhooks an app registers in its manifest.

* **Owner:** The owner is recorded from the session and cannot be set through the API. An admin owner receives every event it subscribes to; a non-admin owner only receives events it has the read privilege for. A user or integration that still owns webhooks can't be deleted (`409`, `FRAMEWORK__DELETE_RESTRICTED`): delete its webhooks first.
* **Existing webhooks:** Existing webhooks without an app have no recorded creator, so the update creates an admin integration labelled "Legacy webhooks", assigns them to it and prefixes their names with `[Legacy] `. They keep receiving every event they subscribe to. Audit them after updating and recreate any that should run with narrower privileges as the user or integration they belong to. The "Legacy webhooks" integration can only be deleted after its webhooks. To find them, search by the name prefix through the Admin API:

  ```http
  POST /api/search/webhook
  { "filter": [{ "type": "prefix", "field": "name", "value": "[Legacy] " }] }
  ```

  or in the database:

  ```sql
  SELECT LOWER(HEX(w.id)) AS id, w.name, w.event_name, w.url
  FROM webhook w
  JOIN integration i ON i.id = w.owner_integration_id
  WHERE i.label = 'Legacy webhooks';
  ```
* **Webhooks an app created through the API:** They belong to the app's integration, so they are no longer delivered while the app is inactive, and they are deleted when the app is uninstalled.
* **Subscriptions are validated:** `POST /api/webhook` and `PATCH /api/webhook/{id}` now check the event a webhook subscribes to, the same check webhooks in app manifests already get. Requests are rejected with a `400` and `FRAMEWORK__WEBHOOK_EVENT_NOT_PERMITTED` when webhooks cannot receive the event, or `FRAMEWORK__WEBHOOK_EVENT_PRIVILEGES_MISSING` when the owner lacks a privilege the event requires. A non-admin owner needs the read privilege of the event in addition to `webhook:create`, e.g. `product:read` for `product.written`. Previously any event name was accepted and the webhook simply never fired.
* **Only the owner may change a webhook:** A webhook without an app can only be updated or deleted through the API by its owner or an administrator. Anyone else gets a `400` and `FRAMEWORK__WEBHOOK_NOT_OWNED`, regardless of their `webhook:update` and `webhook:delete` privileges.
* **App webhooks are managed by their manifest:** Webhooks with an `app_id` can no longer be updated or deleted through the Admin API or Sync API (`400`, `FRAMEWORK__APP_WEBHOOK_NOT_MODIFIABLE`). The only exception: an administrator may change their `active` flag, e.g. to switch a webhook back on after it was switched off for failing deliveries. Webhooks can also no longer be cloned through `POST /api/_action/clone/webhook/{id}` (`403`, `FRAMEWORK__CLONE_PROTECTED`).
* **Limiting a webhook to some of its owner's roles:** A webhook without an app accepts an optional `aclRoleIds` list. It then only receives events whose required permissions are covered by these roles. Leave it out to use all of the owner's roles.

  ```json
  { "name": "Product sync", "eventName": "product.written", "url": "https://example.com", "aclRoleIds": ["0193b1c2d3e47f5a8b9c0d1e2f3a4b5c"] }
  ```

  The list must not be empty or contain empty entries, every role must exist, and every role must be held by the owner unless the owner is an administrator. Otherwise the write is rejected with `FRAMEWORK__WRITE_CONSTRAINT_VIOLATION` on `aclRoleIds`. If the event is not covered by the listed roles, `FRAMEWORK__WEBHOOK_EVENT_PRIVILEGES_MISSING` is returned, also when an administrator changes somebody else's webhook.
* **Deleting a role:** A role that is listed in the `aclRoleIds` of a webhook cannot be deleted.
  The deletion is rejected with `FRAMEWORK__WEBHOOK_ACL_ROLE_USED_BY_WEBHOOK`; remove the role from the webhook first.
* **Event log:** `webhook_event_log` entries are only returned to administrators and to the owner of the webhook that wrote them. An app's integration sees the entries of its app's webhooks. Entries written before the update, and entries of deleted webhooks, are only returned to administrators.
* **Refused deliveries are logged:** When a webhook's roles do not permit an event it subscribes to, the event is not sent and a `webhook_event_log` entry with the delivery status `not_permitted` and no request content is written instead.
  These entries are removed after the same lifetime as successful and failed ones.

### MCP sessions on `/api/_mcp` are bound to the principal that opened them

A session on the Admin API MCP endpoint now belongs to the user or integration that sent `initialize`.
A request with the `Mcp-Session-Id` of a session opened by someone else gets the same `404` as an unknown session.
The session stays valid when the client gets a new access token for the same user or integration.

Sessions opened before the update have no owner and are answered with `404` once.
MCP clients start a new session on `404`, so no action is needed.
The stateless protocol era and `/store-api/_mcp` are not affected.

### The `/api/_mcp` rate limit counts per user or integration

The `mcp_admin_api` rate limit now counts the requests of a user or integration, no longer of a single access token.
A new or refreshed access token continues in the same bucket, and all MCP clients of one user share it.
An integration has one bucket, whichever user it acts for with `sw-app-user-id`.
Clients that requested a new token to get a fresh limit are throttled sooner.
Requests without a known user or integration are still counted per client IP.
The stateless protocol era is not affected.
On `/store-api/_mcp`, a `DELETE` of an unknown session now gets `404` instead of `200`.

### `sales-channel:file:enable` switches on `llms.txt` and `AGENTS.md`

The new `bin/console sales-channel:file:enable [ids...] [--all]` command switches on `llms.txt` and `AGENTS.md` for Storefront and Headless sales channels.
It only creates missing files, so a file switched off in the Administration stays off, and a second run changes nothing.
The command always exits with `0`, which makes it suitable for install hooks in `.shopware-project.yml`.

### Order placement no longer rebuilds the per-customer redemption counter

Placing an order or deleting a promotion line item updates only the entries of the affected customers in `promotion.orders_per_customer_count`, so its cost no longer grows with the number of customers who redeemed the promotion before.
`promotion.order_count` now also counts orders whose customer was deleted.
The cart checks `maxRedemptionsPerCustomer` against the customer's orders and no longer reads `orders_per_customer_count`, which is still maintained.
Saving a promotion no longer recounts its redemptions; `bin/console dal:refresh:index --only=promotion.indexer` rebuilds them.

### Deprecated the per-customer redemption counter of promotions

The per-customer redemption counter of promotions is deprecated and will be removed with Shopware 6.8:

- DAL and Admin API: the promotion field `ordersPerCustomerCount` and its column `promotion.orders_per_customer_count`.
- `Shopware\Core\Checkout\Promotion\PromotionEntity`: `getOrdersPerCustomerCount()`, `setOrdersPerCustomerCount()` and `isOrderCountPerCustomerCountValid()`.

To find out how often a customer redeemed a promotion, count the customer's orders that contain a line item of the promotion, for example with the filters `orderCustomer.customerId` and `lineItems.promotionId` on the `order` repository.
Set `PROMOTION_REDEMPTION_OPTIMIZATION=1` to switch to the 6.8 behavior already: the counter is no longer written and `ordersPerCustomerCount` is removed from the promotion entity.
When `V6_8_0_0=1`, the flag activates unless explicitly disabled.

### `NotFilter` negates a single filter

`NotFilter::negate()` negates a single filter without an operator and a list of queries, so `NotFilter::negate(new EqualsFilter('parentId', null))` replaces `new NotFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('parentId', null)])`. Both create the same filter. With `v6.8.0`, the `NotFilter` constructor accepts the single filter directly as well.

### Product line items carry the GARAN label they were shown with

Cart and order product line items now store their GARAN label values in `payload.garanLabel`; editing an order keeps them as is.
A migration adds them to order line items created since the update that introduced GARAN labels, if their product has one.
Order line items without `payload.garanLabel` show no GARAN label, so write it with `guaranteeMonths`, `brand` and `modelIdentifier` if you create orders through the Admin API or the Sync API.
Headless frontends can read the payload instead of calling `/store-api/product/{productId}/garan-label`.
The `sw_garan_label_nested` Twig filter is deprecated.

### Order line items of older orders get their product type

This release fills `payload.productType` for every product and custom order line item that does not have it yet, based on the line item's deprecated `states`.
The update to 6.7.7.0 only filled it for the first 5000 digital and 5000 physical line items, so most line items of older orders had no product type.
Values that are already set are kept.
Extensions and integrations that read the product type of older order line items can use `payload.productType` instead of `states`, which is removed in 6.8.

### MCP tool results follow the negotiated protocol revision

Tool results of `/api/_mcp` and `/store-api/_mcp` now take their format from the protocol revision the client negotiated, not from the `v6.8.0.0` feature flag.

* **Clients on 2025-06-18 and later** get the MCP format: the first text block is the result data as plain JSON (or the error message), followed by the summary and the metadata (`{"_meta": …}`) as blocks of their own.
  The text is no longer the `{"success": …}` envelope.
  The data is also in `structuredContent`, a failure sets `isError: true` with a stable code in `structuredContent.error.code`, and the metadata is also in the result's `_meta` with the prefix `shopware/`.
  Integrations that parse `success` out of `content[0].text` have to read `isError` and `structuredContent` instead, or negotiate an older revision.
  When a result has metadata for the model, such as `dryRun`, `total` or a summary, `structuredContent` carries it under the reserved key `_meta`: next to the keys of an object, or as `{"result": …, "_meta": …}` for a list or scalar, on 2026-07-28 too.
  Tools that declare an `outputSchema` get exactly their data in `structuredContent`.
* **Clients on 2024-11-05 and 2025-03-26** keep the `{"success": …}` envelope as the only text block, unchanged.
  This legacy envelope is deprecated as a wire format.
  It is kept for these clients and is not removed in 6.8.0.
  Tools that still return the `{"success": …}` string keep working; see "MCP tools return `McpToolResult`; the legacy string is deprecated" for the result object.

### Large MCP results in the result envelope are stored and linked for every tool

The MCP result renderer now decides whether a tool result is too large to return inline, on `/api/_mcp` and `/store-api/_mcp`.
It renders every result in the `{"success": …}` envelope, meaning a JSON string with a boolean `success`, no matter whether it comes from `McpToolResponse::success()`, an app tool, or a plugin tool that builds the string by hand.
Such results, which were always returned inline unless they came from `McpToolResponse::success()`, are now stored when they are too large and sent as a `resource_link` (2025-06-18 and later) or with `_meta.resourceUri` in the envelope (before 2025-06-18).
A tool result that is not in this envelope, such as plain text, is passed through unchanged and is never stored.
A PHP tool that returns plain text triggers a deprecation; it returns `McpToolResult::text('…')` instead, which sends the same text block to every client.
On 2025-06-18 and later, results of a tool that declares an `outputSchema` are never stored, because a link carries no `structuredContent` that could match the schema; such a tool has to keep its results small itself.
The model reads stored results with `resources/read`.
`McpToolResponse::success()` itself no longer stores anything and always returns the full data, so a tool called outside of an MCP request gets its complete result.
The limit applies to the rendered result, the text plus `structuredContent`, and is set so that the offload point stays at about 100 KB of data.
The linked response keeps the tool's summary, its own links, and its metadata up to 10 KB; larger metadata values are named in `_meta.omittedMeta`.
On 2025-06-18 and later these values cannot be fetched, because the stored result holds only the data, so tools should put large values into the data instead.
For clients on protocol revision 2025-06-18 or later, `resources/read` of a stored result returns the plain data instead of the `{"success": true, "data": …}` envelope.
Its metadata, such as `total`, comes with the link in the tool result.
Clients on 2024-11-05 and 2025-03-26 keep reading the envelope.
### Opt-out attribute for MCP tools without privileges

An Admin API MCP tool that reads no shop data can now declare `#[McpToolRequiresNoPrivilege(reason: '...')]` instead of `#[McpToolRequires]`.
The new PHPStan rule `shopware.mcpAdminToolMissingRequires` reports an Admin API tool that declares neither attribute,
and `shopware.mcpStoreApiToolAdminAcl` reports a Store API tool that uses Admin ACL privileges.
Both rules are part of the rule set that extensions include.
They only report when `parameters.symfony.containerXmlPath` points to a compiled container that registers the extension's tools.

### ZUGFeRD documents include `discount` line items

ZUGFeRD and XRechnung documents now contain line items of type `discount` (`LineItem::DISCOUNT_LINE_ITEM`), as added by app scripts via `services.cart.discount()` / `services.cart.surcharge()` or by extensions.
Negative amounts are written as document level allowances, positive amounts as document level charges, split per tax rate.
Before, these line items were missing from the document, so its totals did not add up and the e-invoice failed validation.
Extensions that add these allowances or charges themselves, for example in a `zugferd-item-added.discount` event listener, must remove that workaround, otherwise the amount is contained twice.

### Deleting a tree reports every level as deleted

Deleting an entity whose cascade reaches the same entity on several levels, for example a category with nested child categories, now reports every removed row as deleted.
Before, the levels between the root and the deepest level were deleted without a delete result, so no `EntityDeletedEvent`, no `*.deleted` webhook and no entry in the `deleted` part of the sync response was created for them.
Webhook and app consumers now receive these additional deletes.

### Sync requests report products deleted earlier in the request as deleted

A sync request that deletes a product and then its prices, media, cross-sellings, manufacturer or another entity whose deletion would update that product, for example its inherited data or a reference set to `null`, no longer reports the product as updated. The product now appears in `deleted` of the sync response and triggers `product.deleted` instead of `product.written`.

### Set null on delete also applies to cascaded deletes

When the DAL deletes an entity, `SetNullOnDelete` associations of the entities removed through `CascadeDelete` are now resolved as well, not only those of the deleted entity itself. For associations without a database constraint (`SetNullOnDelete(false)`) the reference is set to `null` and a write result is dispatched for the updated entity. For example, deleting a media that is used as a product cover now clears `product.coverId`. Entities that are deleted in the same operation are not updated, so deleting a product with a cover still reports the product, and its variants, as deleted.

### Business customers need a VAT ID for countries that require one

If the country of the active billing address has "VAT Reg.No. required" enabled, the cart of a business customer without a VAT ID now carries the blocking error `vat-id-missing`, and the order can't be placed.
This also covers customers who registered before the setting was enabled or who switched to a billing address in such a country later.
Store API clients should show the error and let the customer add the VAT ID via `/store-api/account/change-profile`.
That route now validates `vatIds` against the country of the active billing address instead of the default one, the same country the cart checks.
Headless clients find that address as `customer.activeBillingAddress` in `/store-api/context`.
The Storefront profile page marks the VAT ID field as required based on the same country.

### Product search and suggest extensions before the criteria are resolved

`ProductSearchResolveCriteriaExtension` (`product-search-route.resolve-criteria`) and `ProductSuggestResolveCriteriaExtension` (`product-suggest-route.resolve-criteria`) wrap the whole product search and suggest, before the listing criteria are resolved from the request.

To work on the resolved criteria instead, use `ProductSearchRouteExtension` and `ProductSuggestRouteExtension`, which run inside these extensions. A result set in `onPre()` skips the listing processing, so it carries no sortings or current filters; to only change the products, use `ProductSearchRouteExtension` instead.

### Remote thumbnails skip SVGs

With `shopware.media.remote_thumbnails.enable`, SVGs now have an empty `thumbnails` collection, as in local mode.
Before, their `srcset` claimed widths that the returned original file did not have, so browsers rendered small SVG logos far too small.
Media loaded without the `mediaType` field keep their thumbnail URLs, as the type can't be checked.

### Media uploads can set a title and an alt text

`MediaUploadParameters` has the new optional properties `title` and `alt`.
`MediaUploadService` writes them when it creates the media, so a separate media update for them is no longer needed.

### Units have a standard unit code

The `unit` entity has a new optional field `uneceCode` for the unit's UN/ECE Recommendation 20 or 21 code, for example `H87` for piece, `KGM` for kilogram or `XBX` for box. The field is not translated and is available in the Admin API and the Store API.

Only codes from these lists are saved, and they are case-sensitive. Any other value fails the write with the error code `UNIT__INVALID_UNECE_CODE` on `/uneceCode`. An empty value is stored as `null`.

### Duplicate document number errors name the document type

When a document cannot be generated because its number is already taken, the error now names the document type, for example `Document number 1000 has already been allocated for document type "invoice".`, and carries `number` and `documentType` as parameters.
The order document card in the Administration names the document type as well.
`DocumentException::documentNumberAlreadyExistsException()` is deprecated for v6.8.0, use `DocumentException::documentNumberAlreadyExistsExceptionForType()` instead.

### Tax-free detection of new sales channel contexts matches the cart

New sales channel contexts now decide tax-free delivery like the cart (`TaxDetector::isNetDelivery()`):
commercial customers only get "Tax-free (B2B)", all other customers only "Tax-free (B2C)".
Cart and order taxes stay the same, but Rule Builder conditions like "Cart amount" can match differently than before for customers who only met the other setting.

### MCP toolsets can carry a description

`#[McpToolGroup]` takes an optional `description` that describes the whole toolset.
`shopware-toolsets-list` and `shopware-toolset-enable` return it instead of the generated `Tools explicitly assigned to the "<group>" MCP tool group.`, so a model can tell which toolset fits a task.
All core toolsets now have one.
Plugins that add their own toolset should set it on one tool of the group:

```php
#[McpToolGroup('swag-report', description: 'Revenue, bestseller and customer reports for a date range. Enable it for questions about sales figures.')]
```

Existing `#[McpToolGroup('<group>')]` declarations keep working and keep the generated description.
Plugins can add tools to a core toolset such as `entity`, but cannot change its description.

### MCP tools return `McpToolResult`; the legacy string is deprecated

All core MCP tools now return a `Shopware\Core\Framework\Mcp\Result\McpToolResult` instead of the `{"success": …}` JSON string.
What clients receive is unchanged on every protocol revision.

`McpToolResponse` has new helpers that return the result object: `successResult()`, which also takes an optional summary for the model, and `errorResult()`, which also takes error details.
The other helpers have a counterpart as well: `requirePrivilegeResult()`, `missingPrivilegesResult()`, `invalidCriteriaResult()`, `decodeJsonOrErrorResult()` and `executeWithDryRunResult()`.

Returning the legacy string from a plugin or bundle tool, built with `success()`, `error()` and the other string helpers or by hand, is deprecated.
It keeps working in 6.7, including for tools that declare `__invoke(): string`, but it can't carry a summary or error details.
The string helpers `success()`, `error()`, `requirePrivilege()`, `missingPrivilegesError()`, `invalidCriteriaError()`, `decodeJsonOrError()` and `executeWithDryRun()` are marked `@deprecated tag:v6.8.0`.
They trigger a deprecation when called and throw once the `v6.8.0.0` feature flag is active, so run your tests with the flag to find the calls that are left.
A PHP tool that returns the string, built by hand or with the helpers, triggers the same deprecation.
Switch a tool by declaring `__invoke(): McpToolResult` and using the `…Result` helpers:

```php
public function __invoke(string $id): McpToolResult
{
    if ($error = $this->requirePrivilegeResult($this->contextProvider->getContext(), 'product:read')) {
        return $error;
    }

    return $this->successResult(['id' => $id], ['total' => 1]);
}
```

App tools keep the `{"success": …}` envelope as their response format.

The new PHPStan rule `McpToolLegacyStringResultRule` (identifier `shopware.mcpToolLegacyStringResult`) reports a `#[McpTool]` method whose native return type is `string`, `?string`, a union containing `string`, `mixed`, or missing.
For now it is registered in `core-rules.neon` only, which the Shopware PHPStan extension doesn't load for extensions by default, so it does not fail your build in 6.7.
It moves to `rules.neon` with 6.8.0.
To check your tools today, add it to the `rules` of your `phpstan.neon`:

```neon
rules:
    - Shopware\Core\DevOps\StaticAnalyze\PHPStan\Rules\McpToolLegacyStringResultRule
```

### MCP servers run on `mcp/sdk` 0.9 and `symfony/mcp-bundle` 0.15

Shopware now requires `mcp/sdk` 0.9 and `symfony/mcp-bundle` 0.15.
Plugins and bundles that register MCP tools are affected in these points:

* A tool that declares an `outputSchema` has its `structuredContent` validated against it.
  A result that does not match is sent as an error result with `isError: true`.
  Return `new \stdClass()` for an empty object, since `[]` is sent as an array.
* A tool whose `inputSchema` has a `properties` member that is not an object, or a `required` member that is not a list, is rejected when it is registered.
* `#[CompletionProvider]` no longer takes `providerClass`; pass the class to `provider` instead.

The SDK classes for an OAuth proxy, client registration and OIDC discovery were removed, see the [mcp/sdk 0.9.0 changelog](https://github.com/modelcontextprotocol/php-sdk/blob/v0.9.0/CHANGELOG.md).
The MCP endpoints match the `Origin` header of browser clients exactly, including scheme and port.
They accept the origins of `APP_URL` and of every sales channel domain.
A loopback origin, for example the MCP Inspector on `http://localhost:6274`, is accepted only for a shop on a loopback host such as `localhost` or `*.localhost`.
Clients without an `Origin` header, such as CLI clients and desktop apps, are not affected.
Allow further origins with `shopware.mcp.allowed_origins`.
An entry is an exact origin, an origin with `:*` for any port, or `*` for any origin:

```yaml
shopware:
    mcp:
        allowed_origins:
            - 'https://chat.example.com'
            - 'http://localhost:*'
```

The list can also come from an environment variable, for example `allowed_origins: '%env(csv:MCP_ALLOWED_ORIGINS)%'`.
A rejected origin is logged as a warning in the `mcp` channel.

### ZUGFeRD e-invoices send the real unit code

Product line items now store the `uneceCode` and the `purchaseUnit` of the product in their payload (`payload.uneceCode`, `payload.purchaseUnit`) when they are added to the cart, so orders keep the values the product had when the order was placed. Variants without their own unit store the parent's values.

ZUGFeRD and XRechnung invoices use this code for the invoiced quantity and the price base quantity of each line, instead of always `H87` (piece).
The code is only used when one pack is exactly one unit (no purchase unit, or a purchase unit of 1), so the quantity on the invoice still matches the order.
Lines without a code, packed goods, and orders placed before this change still get `H87`.

### Retired services are uninstalled by the daily service reconcile

Shops now uninstall a service once the service registry lists it as `retired` in `GET /api/service/v2`. This happens in the daily service install task, on `bin/console services:install` and on `system:update:finish`, so a retired service no longer stays installed until the shop's next update. A service that is merely missing from the registry's service list is no longer uninstalled on `system:update:finish`; only an explicit `retired` status removes it. Shops now read the service list only from `GET /api/service/v2` and install and update only services listed as `active`; a status they don't know is left alone.

### Extension events are only dispatched when something listens

`ExtensionDispatcher::publish()` now dispatches each of an extension's `.pre`, `.post` and `.error` events only when it has a listener.
Existing extension listeners keep working unchanged.
Code that observes every dispatched event, such as APM tracing or a decorator of `event_dispatcher`, no longer sees extension events nobody listens to.
Unit tests that pass a mocked `EventDispatcherInterface` to `ExtensionDispatcher` and expect `dispatch()` calls need the mock's `hasListeners()` to return `true`.

### Live state transition retries

Live state transitions batch history and state writes. `EntityWriteEvent` subscribers can receive multiple entities: filter with `getCommandsForEntity()` and make pre-write work idempotent or compensate it through `addError()`. `WriteCommandExceptionEvent` and error callbacks can run before SQL executes, and each failed attempt runs its error callbacks before it is retried. Retries stop once success callbacks or written listeners begin, or compensation fails. MariaDB error `1020` is now retryable.

### `EntitySearchResult` is no longer `@final`

`EntitySearchResult` can be extended. Its constructor stays `final`, so a subclass sets its own properties after `createFrom($searchResult)`.

### `ProductListingResult` and `ProductReviewResult` keep extending `EntitySearchResult`

6.7.13.0 announced that both classes leave the `EntitySearchResult` hierarchy in v6.8.0. That is cancelled.

For `ProductListingResult`:

- `fromSearchResult()` was added for the cancelled change. It is deprecated and will be removed in v6.8.0. Build the result with `ProductListingResult::createFrom($searchResult)` and the setters instead.
- 6.7.13.0 listed `setPage()` and `setLimit()` as staying supported. That is withdrawn: they come from `EntitySearchResult` now and will be removed in v6.8.0. Page the criteria in `AbstractListingProcessor::prepare()` instead. `PagingListingProcessor::process()` no longer writes the request page and limit onto the result.

For `ProductReviewResult`:

- 6.7.13.0 announced that its properties become `readonly` in v6.8.0. That is cancelled too. Its setters are still deprecated and will be removed in v6.8.0, so build the result with `ProductReviewResult::fromSearchResult()`.

### New `ProductListingLoader::STATE_INCLUDE_INACTIVE` criteria state

`ProductListingLoader` has a new criteria state `STATE_INCLUDE_INACTIVE`.
Listings without this state are unchanged.
With the state, `ProductListingLoader::load()` no longer hides sold-out closeout products and checks the products and the configured variants with the `ProductAvailableFilter` of the criteria.
To include inactive products, add a `ProductAvailableFilter` without the active condition to the criteria.
Each group then shows its configured variant or parent, even if the variant is inactive or a sold-out closeout product.

The product stream preview in the Administration uses this state when "Keep matching variants grouped" is active, so each group shows the variant configured in the product's storefront presentation.

### Address validation per billing and shipping address

During registration and on the checkout confirm page, the address validation definition is now also dispatched as `framework.validation.address.create.billing` and `framework.validation.address.create.shipping`, after `framework.validation.address.create`.
Their `getData()` holds the validated address, while `framework.validation.address.create` keeps the whole registration data during registration and an empty bag on the confirm page.
An address that is both the billing and the shipping address gets both events on the same definition.
`getName()` of these events still returns `framework.validation.address.create`, so code that observes every dispatched event and filters by `getName()` sees them as that event.

```php
public static function getSubscribedEvents(): array
{
    return ['framework.validation.address.create.shipping' => 'addShippingRules'];
}
```

On `PATCH /store-api/account/address/{addressId}`, `getData()` of `framework.validation.address.update` now contains the address `id` from the URL.

At checkout, only the Storefront confirm page checks these rules and shows their violations.
Neither `POST /store-api/checkout/order` nor the Storefront order request checks them, so a rule that must block an order needs a cart validator (`CartValidatorInterface`).

### MCP endpoints can serve the stateless 2026-07-28 protocol revision

Both MCP endpoints can now serve the stateless 2026-07-28 revision next to the handshake revisions, from the same URL.
It is off by default.
Switch it on per endpoint:

```yaml
shopware:
    mcp:
        protocol_era:
            admin: auto
            store_api: auto
```

`legacy`, the default, serves the handshake revisions up to 2025-11-25 only.
With `auto`, the client picks the revision, and clients on the handshake revisions are not affected.
`bin/console debug:mcp` shows the era of each endpoint.

On the stateless revision there is no MCP session:

* Choose toolsets in the endpoint URL, for example `/api/_mcp?toolsets=order,media`.
  `shopware-toolset-enable` and `shopware-toolsets-list` are not listed in `tools/list`; called directly, they answer with an error that points to `?toolsets=`.
  The server instructions and `shopware-tool-search` point to `?toolsets=` as well, and each search match names its toolset.
* List changes on the Admin API endpoint reach clients through `subscriptions/listen` within about a second.
  They are raised by app installs, updates, activations and removals, by edits of the MCP allowlist of an integration or a user, and by a change of a user's `admin` flag, through any API.
  The stream reads the list versions from the database, so changes made on the CLI, in queue workers or on another host arrive as well.
  Each host reads them at most once a second, through a `cache.app` entry.
  The Store API endpoint does not announce list changes on the stateless revision, because its lists only change per session there.
  Clients on the session-based revisions receive the same changes as `list_changed` notifications in their session, so an allowlist edit now reaches them as well.
* Each open `subscriptions/listen` stream holds one PHP-FPM worker for up to 25 seconds, then the server ends it and the client reconnects.
  A client that keeps listening therefore occupies one worker almost all the time.
  Account for it in `pm.max_children`, and keep `max_execution_time` and the timeouts of proxies in front of PHP above 25 seconds.
* List changes on the Admin API endpoint, for example after an app install, reach clients through `subscriptions/listen`.
  The notifications go through `cache.app`, so setups with several hosts need a shared `cache.app`, for example Redis.
* Each open `subscriptions/listen` stream occupies a PHP worker for up to 25 seconds before the client reconnects.
  Account for it in `pm.max_children`.
  The Store API endpoint publishes no notifications, so it answers `subscriptions/listen` with the JSON-RPC error `-32601` instead of opening a stream.

### Import keeps CSV values of `0`

The import no longer treats a CSV cell containing `0` as empty.
Rows whose cells only contain `0` are imported instead of skipped.
A `0` is no longer replaced by the mapping's default value and satisfies a required field.
Empty cells behave as before.
Check import files that relied on `0` being ignored.

### Rules match the address of a visitor without a customer

A visitor who is neither logged in nor registered can now send an address, which is stored on the context as `SalesChannelContext::getProspectiveCustomer()`.
No customer or address is written, and `SalesChannelContext::getCustomer()` stays `null`.
The addresses are available as `ProspectiveAddress` structs with readonly properties.
The shipping location of such a context contains the address, so zip code, city and street rules and zip code tax rules match before registration.

Rule matching sees a customer that only exists for the rules: a guest of the default customer group without order history, with the sent shipping and billing address.
This affects `CheckoutRuleScope::getCustomer()` and therefore guest, active, order history and billing address rules.
Company, newsletter recipient and "created by admin" rules set to "no", and customer custom field rules with "not equal", match as well.
Rules that need contact or account data, such as e-mail, tags or birthday, do not match before registration.
Custom rules that load the customer by its id find no customer.

Shops with such rules see them apply earlier in the checkout once their frontend sends an address.
Contexts without an address behave as before.
The prospective customer is removed when the visitor logs in or registers.
### Manifest validation runs on every app install and update

Manifest validation now also runs when an app is installed or updated from the store, the Administration or as a service, not only through the CLI.
Errors make the install or update fail, and all of them are reported at once.
Notices no longer stop `app:install` and `app:refresh`, run `app:validate` to see them.
`app:validate` now fails only on errors and exits with 0 when an app has notices only.

### Event once all line items of an add are in the cart

`CartItemAddRoute` dispatches the new `Shopware\Core\Checkout\Cart\Event\LineItemsAddedBeforeCalculationEvent` once per add, after `BeforeLineItemAddedEvent` was dispatched for each line item and before the cart is calculated.
Listeners that need every line item of an add, for example of a reorder, can use it to run once per add instead of once per line item.

### Collection class for import/export files

`import_export_file` entities are now loaded into an `ImportExportFileCollection` instead of a generic `EntityCollection`.
Replace `EntityRepository<EntityCollection<ImportExportFileEntity>>` annotations with `EntityRepository<ImportExportFileCollection>`.

### Deprecated `PluginZipImportCommand::$cacheClearer`

The property is unused and will be removed in 6.8.
`--no-validate` on `app:install` and `app:refresh` is deprecated and will be removed in 6.8.

### System config cache is invalidated per sales channel

Saving the system config of one sales channel now only drops the cached config of that sales channel.
A change of the global config still drops the cached config of all sales channels.
`CachedSystemConfigLoader` tags each cached sales channel config additionally with `CachedSystemConfigLoader::buildSalesChannelTag($salesChannelId)`.
Invalidating `CachedSystemConfigLoader::CACHE_TAG` still drops the whole cached config.

### MCP answers carry cache hints on the 2026-07-28 revision

On the stateless 2026-07-28 revision, both MCP endpoints now tell clients how long they may reuse an answer (`ttlMs` and `cacheScope`, SEP-2549).
Every hint is `private`, because the allowlist and `?toolsets=` make the answers differ per caller.
`server/discover`, `tools/list`, `prompts/list`, `resources/list` and `resources/templates/list` stay fresh for 60 seconds, so an allowlist change reaches a client within a minute, even if it does not listen for `list_changed`.
The reference resources stay fresh for one hour (`shopware://state-machines`) or 60 seconds (`shopware://entities`, `shopware://business-events`, `shopware://flow-actions`, `shopware://currencies`, `shopware://languages`, `shopware://sales-channels`).
Entities, business events and flow actions can change when an app is installed, so they get the shorter time.
Everything else, including stored tool results and app resources, is not cached.
Answers on the handshake revisions carry no hints and are unchanged.

The core reference resources now return a `Mcp\Schema\Result\ReadResourceResult` instead of an array.
A plugin resource can set its own hint by returning a `ReadResourceResult` with `ttlMs` and `cacheScope`; only do so on the 2026-07-28 revision, as `RequestContext::getProtocolVersion()->isModern()` tells.
### Deprecated `ImitateCustomerTokenGenerator::HMAC_HASH_ALGORITHM`

The constant is unused and will be removed in 6.8.
The imitation token is signed by the internal `HmacSigner`.
### Order deliveries keep the order of the cart deliveries

Order deliveries have a new `position` field with the order of the cart deliveries when the order was placed, starting at 1.
Extensions that build several cart deliveries in a deliberate order, for example by priority or release date, no longer need to persist that order themselves.
Sort order deliveries by `position` to show them in that order; the primary delivery is still the one with the highest shipping costs.
Recalculating an order numbers the deliveries from 1 again in the order of their stored positions, like line items, with deliveries added by the recalculation, such as shipping discounts, last.
Deliveries of orders placed before this release have position `0` until the order is recalculated.

### Cart guards cover every cart delivery

A cart can carry more than one delivery, each with its own shipping method and shipping address, while the `SalesChannelContext` keeps the customer's default shipping method and address.
Three checks that only looked at the context now cover every delivery of the cart:

- `AddressValidator` validates the shipping address of every delivery against the sales channel countries and their shipping availability.
  It adds one `ShippingAddressBlockedError` per blocked country, carrying the id of the first affected address.
- The cart hash that `/store-api/checkout/order` compares with the submitted `hash` includes the shipping method, the address and the positions of every delivery.
  Place the order with the `hash` of the latest cart response, a hash fetched before a delivery or the shipping address changed is rejected with `CHECKOUT__CART_HASH_MISMATCH`.
- The Storefront switches the context shipping method only when the blocked shipping method is the context's one.
  A `ShippingMethodBlockedError` for the shipping method of another delivery stays in the cart and blocks the order until the extension that created that delivery resolves it.
  Errors created without a shipping method id switch the context shipping method as before.

A cart with a single delivery is only affected by the hash: a shipping address changed after the confirm page was loaded is now detected.

### "Assign status" flow action picks the delivery and transaction of the flow

The Flow Builder action "Assign status" (`action.set.order.state`) now changes the delivery and the transaction the flow carries as `orderDelivery` and `orderTransaction` data, if they belong to the order, for example on the delivery and transaction state triggers.
Otherwise it changes the delivery with the highest shipping costs and the newest transaction, as before.
With `v6.8.0.0`, it changes the primary delivery and the primary transaction of the order (`primaryOrderDeliveryId`, `primaryOrderTransactionId`) before it falls back, like the Administration, documents and order status rules do.
Orders placed through the checkout get the same delivery and transaction either way, because their primary delivery has the highest shipping costs and their primary transaction is the newest one.

### Delivery notes of a single delivery

A delivery note can be generated for one delivery of an order.
Pass the delivery id as `custom.orderDeliveryId` in the config of a `delivery_note` document operation, or as `orderDeliveryId` to the experimental `/api/_action/order/document-v2/create` route.
The legacy route takes one operation per order, so request the notes of several deliveries of one order separately.
The note then lists only the line items with a position in that delivery, prints their position quantities and uses the shipping address and shipping method of that delivery.
A line item inside a container is listed together with the container and all its children; children shipped by another delivery show the quantity 0.
A delivery of another order fails the operation with `DOCUMENT__ORDER_DELIVERY_NOT_FOUND`, or `DOCUMENT_V2__ORDER_DELIVERY_NOT_FOUND` in Document V2.
Without the id, the note lists the whole order as before.

Templates extending `@Framework/documents/delivery_note.html.twig` find the delivery in `orderDelivery` and the printed quantity of each listed line item, keyed by its id, in `deliveryLineItemQuantities`, which is `null` for a note of the whole order.

### Delivery and transaction state flows know what changed

The `state_enter.order_delivery.state.*` and `state_leave.order_delivery.state.*` triggers now carry the delivery whose state changed, the `order_transaction` ones the transaction.
Flows and mail templates of these triggers get an `orderDelivery` variable with its positions and their line items, shipping method, state and shipping address, or an `orderTransaction` variable, and the id as `orderDeliveryId` or `orderTransactionId`.
Add associations to the delivery through `mail-flow.data.order_delivery.criteria.event`.
Events can expose a delivery to flows by implementing `Shopware\Core\Content\Flow\Dispatching\Aware\OrderDeliveryAware`.

Webhooks of these triggers only add the id, so apps find the changed delivery or transaction in `order.deliveries` or `order.transactions` of the payload, without a new permission.
On delivery transitions, `order.deliveries` now also contains the state and positions of each delivery.

The listener dispatches the new `OrderDeliveryStateMachineStateChangeEvent` and `OrderTransactionStateMachineStateChangeEvent` for these transitions.
They extend `OrderStateMachineStateChangeEvent`, so existing subscribers keep working, and add `getOrderDelivery()` and `getOrderTransaction()` with their id getters.

### Orders with several deliveries keep their shipping costs and addresses

When the Administration recalculated an order with several deliveries, every delivery got the shipping costs of the primary delivery.
Each delivery now keeps its own shipping costs and only their taxes are recalculated.
`DeliveryProcessor::MANUAL_SHIPPING_COSTS` only replaces the shipping costs of the primary delivery on such a recalculation.
Carts restored from an order behave the same, for example when a customer changes the payment method of an order.
Changing the shipping address of one delivery no longer changes the address of the other deliveries that shared it.
Orders with a single delivery, with or without promotion shipping discounts, behave as before.

### SEO URL routes can restrict the associations of the template

`SeoUrlGenerator` now calls `SeoUrlRouteInterface::prepareCriteria()` after it added the associations the SEO URL template uses.
A route can restrict these associations, for example with `$criteria->getAssociation('mainCategories')->addFilter(...)` when `$criteria->hasAssociation('mainCategories')`.
`ProductPageSeoUrlRoute` uses this to load only the main category of the sales channel the URLs are generated for.

### Guest cart extensions are kept on login

When a guest logs in and their cart is merged into the customer's saved cart, the extensions of the guest cart are carried over.
If both carts have an extension with the same name, the customer cart keeps its own value.
To keep an extension out of the customer cart, remove it from the guest cart in a `BeforeCartMergeEvent` listener; to let the guest's value win, set it on the customer cart there.
Decorating `CartRestorer` just to copy an extension over is no longer needed.

### Promotion line items store the discount value in the cart currency

`payload.value` of promotion line items with an absolute, fixed or fixed unit discount now contains the value in the cart currency, using the advanced price of the currency or the currency factor.
Orders placed before this change still contain the default currency value.
Extensions and headless frontends that convert `payload.value` into the cart currency themselves must remove that conversion.

### Product documents

Products can have documents, such as manuals, datasheets or certificates, in `product.documents`.
A document can be uploaded per language with a translatable title and fall back to the default language.
A variant can have its own documents or inherit those of its parent.
The settings `shopware.product_documents.allowed_extensions` and `shopware.product_documents.max_file_size` limit the files, by default to PDF, DOCX, JPG and PNG up to 20 MB.
The scheduled task `product_document.media.cleanup` runs about once a month and deletes files from the "Product Document Media" folder that no product document or other entity uses and that were uploaded more than a day ago.
Keep files you link elsewhere, for example from a product description, in another folder.
To turn the cleanup off, run `bin/console scheduled-task:deactivate product_document.media.cleanup`.

### Replacing a media file invalidates every cached page showing it

Changing a media file used to invalidate only the product detail pages of products that use the media as product media.
It now also invalidates the listings and dynamic product groups containing those products,
categories using the media as category image,
layouts using it as section or block background or in an image, image slider, image gallery, video or manufacturer logo element,
product pages of manufacturers using it as logo,
and categories, products and landing pages using it in their layout overrides.
Replaced images show up on these pages without clearing the HTTP cache.

The media of layouts are mapped in the new table `cms_page_media_usage`,
the media of layout overrides in `category_translation_media_usage`, `product_translation_media_usage` and `landing_page_translation_media_usage`,
so replacing a file does not have to search the JSON of the content.
After the update, the indexers of the same names with the suffix `.indexer` fill the tables for the existing content.

The media of an element are read by its media ids provider, a service implementing the new `CmsElementMediaIdsProviderInterface`.
Services implementing it are tagged with `shopware.cms.element_media_ids_provider` automatically.
The core registers providers for the image, image slider, image gallery, video, YouTube, Vimeo and manufacturer logo elements.
Elements showing media should register a provider as well, so replacing those media invalidates the pages showing them.
The first provider supporting the element type is used, so a provider with a higher tag priority replaces the one of the core.
Elements whose media ids can be found by paths in their config can register the `CmsElementMediaIdsProvider`.
It takes the resolver of the element, which names the element type, and the paths to the media in the config.
A path starts with the config field, `*` stands for every entry of a list, so `sliderItems.*.mediaId` reads the `mediaId` of every slider item:

```php
$services->set('my_plugin.cms.element_media_ids_provider.my_gallery', CmsElementMediaIdsProvider::class)
    ->args([service(MyGalleryCmsElementResolver::class), ['slides.*.picture.media.*.id', 'background.mediaId']])
    ->tag('shopware.cms.element_media_ids_provider');
```

### Event before a media file is replaced

`Shopware\Core\Content\Media\Event\BeforeMediaFileReplacedEvent` is dispatched before an upload replaces the file of a media.
It carries the media ID and the extension, MIME type and size of the new file.
A listener can throw an exception to stop the replacement, and the media keeps its old file.
Presigned replacements dispatch it in `prepare()` with the file the client declares, before the upload, and again in `finalize()` with the stored file.
The new optional `fileSize` of `POST /api/_action/media/presign-upload` fills the size in `prepare()`; without it, the size is `null`.
With `shopware.cdn.path_cache_buster` disabled, a presigned upload of the same file name and extension has already overwritten the old file when `finalize()` stops it.

### Split cart delivery positions by quantity

`Shopware\Core\Checkout\Cart\Delivery\DeliveryPositionSplitter::split()` splits a cart delivery position into a part with the given quantity and a remainder, each with its own line item clone, price, taxes and delivery date.
Extensions that regroup deliveries, for example in a `DeliveryBuilder` decorator, can use it instead of recalculating partial positions themselves.
Part prices are split like line items of promotion set groups and can differ from the whole position by rounding.
It throws `CHECKOUT__CART_DELIVERY_POSITION_INVALID_SPLIT_QUANTITY`, `CHECKOUT__CART_DELIVERY_POSITION_NOT_SPLITTABLE` for line items with children and `CHECKOUT__CART_DELIVERY_POSITION_NOT_STACKABLE`.
`DeliveryBuilder::resolveDeliveryDate()` returns the delivery or restock date for a quantity of a line item.

`DeliveryPositionCollection::getWeight()` and `getVolume()` now count the position quantity instead of the line item quantity.
For extensions that already build positions holding part of a line item, this changes weight and volume based shipping costs and the cart volume rule.

### Default tax rules use the current VAT rates

The update changes the default tax rules of Czechia, Estonia, Finland, Lithuania, Romania and Slovakia to the current VAT rates, and adds a 5% rule for "Reduced rate 2" in Slovakia and Slovenia.
Only rules of the default tax groups that still have their original rate and were never edited are changed.
Shops that adjusted these rules themselves keep their rules, and should compare them with the current rates.

## API

### Checkout draft route

`GET /store-api/checkout/draft` returns the calculated cart together with the available shipping and payment methods and the stored address of a visitor without a customer.
`PATCH /store-api/checkout/draft` accepts every field of `PATCH /store-api/context`, applies the change through that route and returns the same response.
Unlike `PATCH /store-api/context`, unknown fields are rejected with HTTP 400.

The flags `methods`, `shippingCosts`, `checkoutGateway` and `taxed` control the optional, more expensive parts; `contextGateway` with `appName` runs an app Context Gateway on `PATCH`.
Changes of an address or a method are rate limited per context token, configurable as `shopware.api.rate_limiter.checkout_draft`.

### Address of a visitor without a customer on `PATCH /store-api/context`

`PATCH /store-api/context` accepts `shippingAddress` and `billingAddress` for visitors who are not logged in.
Only `countryId` is required, the country of the shipping address also becomes the context country, and `null` removes the address.
Logged-in customers keep using `shippingAddressId` and `billingAddressId`; sending an address for them fails with HTTP 400 and code `SYSTEM__PROSPECTIVE_ADDRESS_WITH_CUSTOMER`.
A `shippingAddress` together with `countryId` or `countryStateId` fails with HTTP 400 and code `SYSTEM__PROSPECTIVE_ADDRESS_WITH_COUNTRY`.
A later `countryId` or `countryStateId` that differs from the stored shipping address removes the stored addresses.
`GET /store-api/context` returns the stored address as `prospectiveCustomer`.

Headless clients should note that `shippingLocation.address` and `cart.deliveries[].location.address` now contain an address for such a visitor, while `customer` is `null`.
Its ids stay the same for a context token, but it is not a stored customer address and can not be sent as `shippingAddressId`.
Check `customer` or `prospectiveCustomer` before treating it as a customer address.

### Rate limit responses contain `Retry-After`

Admin API and Store API responses with HTTP 429 now contain a `Retry-After` header with the seconds to wait.
It is listed in `Access-Control-Expose-Headers`, so browser clients on another origin can read it.

### MCP clients can log in with OAuth

MCP clients can now discover how to log in to `/api/_mcp` and get a token that only works there.
Access keys, integration tokens and all existing OAuth tokens keep working unchanged.

* **Discovery:** A `401` from `/api/_mcp` now carries `WWW-Authenticate: Bearer resource_metadata="..."`, with `error="invalid_token"` when credentials were sent.
  The protected resource metadata (RFC 9728) is served at `/.well-known/oauth-protected-resource/api/_mcp` and the authorization server metadata (RFC 8414) at `/.well-known/oauth-authorization-server/api`.
  The issuer is `<shop URL>/api`, and the authorization response now contains `iss` (RFC 9207).
  The URLs use the request host when it is an allowed MCP host, otherwise `APP_URL`.
  When the MCP URL has a query, e.g. `/api/_mcp?toolsets=orders`, the metadata URL and the `resource` of the metadata keep it unchanged, as RFC 9728 requires; the token audience ignores it.
* **Installations in a subdirectory:** The well-known URIs sit at the host root, e.g. `/.well-known/oauth-protected-resource/shop/api/_mcp`.
  Rewrite them in the web server to `/shop/.well-known/oauth-protected-resource/api/_mcp` and `/shop/.well-known/oauth-authorization-server/api`.
* **Audience-bound tokens:** `/api/oauth/authorize` and `/api/oauth/token` accept the `resource` parameter (RFC 8707).
  The only accepted value is the shop's MCP endpoint; any other value is answered with `invalid_target`.
  A token issued with `resource` is accepted on `/api/_mcp` only and gets `401` on every other Admin API route, including `/api/_info/system-health-check`.
  A refresh keeps the resource.
  The JWT keeps the client id as the first `aud` entry and lists the resource after it.
  Requests without `resource` behave as before.
* **OAuth error members:** Every OAuth error of the Admin API, e.g. from `/api/oauth/token`, now also carries `error`, `error_description` and, when known, `hint` at the top level of the body, as RFC 6749 (section 5.2) defines them.
  The `errors` array stays unchanged, so existing clients keep working.
* **Consent page:** The Administration consent page forwards `resource` and says that access is limited to the MCP endpoint.
  Rebuild the Administration when you build it yourself.
  A build from before this change drops `resource`, and the token request of the MCP client then fails with `invalid_target`.
* **Clients:** There is no dynamic client registration.
  To let an MCP client with a configurable client id log in, add it to `shopware.api.oauth_clients`:

  ```yaml
  shopware:
      api:
          oauth_clients:
              claude-code:
                  name: 'Claude Code'
                  redirect_uris:
                      - 'http://localhost:53682/callback'
  ```

  Redirect URIs on `http://127.0.0.1` and `http://[::1]` accept any port; all others, including `http://localhost:<port>`, must match exactly.
  Redirect URIs must now use `https`, or a private-use scheme of a native app such as `cursor://`.
  Plain `http` is only accepted for `localhost`, `127.0.0.1` and `[::1]`, or for every host when the kernel runs in the `dev` environment.
  An authorization request to another `http` redirect URI is rejected with `FRAMEWORK__OAUTH_INSECURE_REDIRECT_URI`, so change registered `http` redirect URIs on other hosts to `https`.
  Claude Code calls back on `http://localhost:<port>/callback`, so register a fixed port and add the server with `claude mcp add --transport http --client-id claude-code --callback-port 53682 shopware <shop URL>/api/_mcp`.
### Order deliveries and order transactions have a `payload` field

Order deliveries and order transactions in the Admin API and Store API have a new `payload` field, and so do the deliveries and transactions of the Store API cart.
It is an object, or an empty array when nothing is set.

### Plain JSON becomes the default Admin API response format in 6.8

Admin API entity requests without an `Accept` header now use the JSON:API default instead of returning HTTP 415.
With the `v6.8.0.0` feature flag enabled, Admin API entity responses use plain JSON when the `Accept` header is missing or contains only `*/*`.
Clients that expect JSON:API should explicitly send `Accept: application/vnd.api+json`; this header also works on earlier Shopware 6 versions.
Clients can already opt into plain JSON with `Accept: application/json`.

### Usernames with surrounding whitespace

User creation and updates reject usernames containing leading or trailing whitespace, including Unicode whitespace.
The Admin API and Sync API return HTTP 400 with code `USER__USERNAME_WHITESPACE` on the `username` field.
Remove surrounding whitespace before submitting a username.
Existing usernames are not changed automatically; updates that omit `username` remain possible.
Duplicate usernames are reported with HTTP 400 and code `USER__USERNAME_NOT_UNIQUE`.

### Error responses no longer expose database connection errors

With `APP_DEBUG=0`, a failed database connection, for example invalid credentials or an unreachable database server, is no longer rendered with its raw exception message.
Requests that prefer HTML, like a storefront request while the database is not reachable, get Symfony's generic error page.
Other requests get a JSON error with `Internal Server Error` as detail.
The original exception is still logged.

### SSO logins can carry the `user-verified` scope

The SSO re-authentication (`/api/oauth/sso/auth` with `usePromptLogin=1`) now sends `max_age=0` next to `prompt=login`, so the identity provider performs a fresh login and reports its time in the id token (`auth_time`).
The following code exchange puts the `user-verified` scope on the access token when that authentication is at most five minutes old.
A token exchange without `auth_time`, or with an older one, gets no `user-verified` scope; identity providers that omit the claim after `max_age=0` do not follow OpenID Connect Core.
The user and role endpoints keep accepting SSO sessions without the scope for now.

### HTTP method overrides restricted to form actions

POST requests can now override their method only to PUT, PATCH or DELETE through the `X-HTTP-Method-Override` header or `_method` parameter.
Send GET and HEAD requests with their actual HTTP method so routing and HTTP caches agree on the request semantics.
HTML forms can continue to use POST with an override for PUT, PATCH and DELETE actions.
### Webhooks created through the Admin API can be signed

Webhooks created through the Admin API accept an optional, write-only `secret`.
Deliveries are then signed in the `shopware-shop-signature` header, like app webhooks.
Deliveries still queued for a deleted webhook without an app are no longer sent.

Webhooks created by an app's integration are now signed with the app secret, like the app's manifest webhooks,
so they can't have their own `secret`.

```http
PATCH /api/webhook/{id}
{ "secret": "430eb48125a7e51ccf48371cc4a61fd2eeb6a888ec959a94854380c68d46a0ce" }
```

### Criteria on fields the API does not expose is a bad request

A criteria that filters, sorts, queries or aggregates by a field the API does not expose (`FRAMEWORK__ACCESSOR_NOT_ALLOWED`) or by a runtime field (`FRAMEWORK__RUNTIME_FIELD_IN_CRITERIA`) is now answered with `400 Bad Request` instead of `500 Internal Server Error`.

### Sales channel files in the Store API

The new `GET /store-api/sales-channel-file/{fileName}` route returns a sales channel file that is enabled for the sales channel of the `sw-access-key`, for example `llms.txt`, `AGENTS.md` or `.well-known/ai-catalog.json`, with the content type of the file.
Headless frontends can serve the responses under the same public paths, e.g. proxy `/llms.txt` to `/store-api/sales-channel-file/llms.txt`.
Proxy all enabled files, as `llms.txt` links to `/robots.txt` and `/AGENTS.md`.
For headless sales channels, the Store API links in `llms.txt` point to `APP_URL`.
`.well-known/ai-catalog.json` lists the Store API MCP server for every sales channel type, with its URL pointing to `APP_URL`.
Extensions can adjust or replace the response through the `SalesChannelFileRouteExtension`.

### Assign products to a sales channel by product group or category

`POST /api/_action/sales-channel/{salesChannelId}/product-assignment` makes products visible in a sales channel.
Products are given by `productIds`, by `productStreamIds` (dynamic product groups) or by `categoryIds`, and the matching products are resolved on the server.
Products that are already visible in the sales channel are skipped, and the response reports the number of newly assigned products as `assigned`.
A single call writes up to 5000 products and answers with `complete: false` when products are left.
Repeat the same request until `complete` is `true`, every call continues with the products that are not visible yet.
The optional `visibility` (`10`, `20` or `30`, default `30`) is applied to every assigned product.
The route requires the `product_visibility:create` and `product:read` privileges, plus `product_stream:read` when `productStreamIds` is given and `category:read` when `categoryIds` is given.

```json
{ "productStreamIds": ["0193b1c2d3e47f5a8b9c0d1e2f3a4b5c"], "categoryIds": [], "productIds": [] }
```
### Profile updates without `accountType` keep the account type

`/store-api/account/change-profile` now keeps the customer's current account type when the request doesn't contain `accountType`.
For a business customer, `company` and `vatIds` are then only changed when the request contains them, and they are validated as for `business`.
Before, such a request cleared both, while the customer stayed a business customer.
Requests that send `accountType` behave as before.

### Admin API lists the unit codes

The new route `GET /api/_action/unit/unece-codes` returns every code that can be saved as `uneceCode` on a unit, as a list of `{"code": "KGM", "name": "kilogram"}` objects. The names are in English. The route needs the `unit:read` permission.

### Check a document number range pattern for collisions

The new experimental route `GET /api/_action/order/document-v2/number-range-pattern-collisions?numberRangeTypeId=…&pattern=…&numberRangeId=…` returns the number ranges of the given document number range type that use the given pattern, as `{"collisions": [{"id": "…", "name": "…"}]}`.
Such ranges, for example two `document_invoice` ranges assigned to different sales channels, generate the same document numbers and document generation fails once they meet.
`numberRangeId` is optional and leaves that number range out of the result, for example to check an existing number range against all others.
Non-document number range types never collide and return an empty list.
The route requires the `number_range:read` privilege.

The number range detail page in the Administration uses it to show a warning when it loads or saves a number range with a colliding pattern.
Saving is not blocked.

### Reset a SEO URL to its template

`PATCH /api/_action/seo-url/canonical` accepts an empty or missing `seoPathInfo`, unless the request sets `isModified` to `true`.
It replaces the canonical SEO URL of that entity, sales channel and language with the URL generated from the SEO URL template, and removes its write protection (`isModified`).
Before, the request was rejected with `400`.
When the template generates no URL there, for example for an inactive sales channel or a language without a domain, the request is rejected with `400` and the error code `CONTENT__SEO_URL_RESET_NOT_POSSIBLE`, and the SEO URL stays unchanged.
In the Administration, clearing the SEO URL field of a product or category and saving does this.

### Sync API reports missing references as write errors

Sync API writes that reference a missing entity or version now return a field-specific write error with HTTP 400 instead of exposing a database error as HTTP 500.

### Installed extensions tell whether they can be removed

Extensions returned by `GET /api/_action/extension/installed` have a new `allowRemove` flag, also available as `ExtensionStruct::isAllowRemove()`.
It is `false` when Shopware can't delete the extension's files, for example for extensions that Composer installed outside `custom/plugins`, and for extensions that are only available in the store.
Check it before calling `POST /api/_action/extension/remove/{type}/{technicalName}`.

### Refused removal of a Composer-managed app keeps it installed

`POST /api/_action/extension/remove/app/{technicalName}` now refuses an app that Composer manages before it changes anything.
The refusal now answers `FRAMEWORK__STORE_CANNOT_DELETE_COMPOSER_MANAGED` instead of `FRAMEWORK__APP_CANNOT_DELETE_COMPOSER_MANAGED`, still with HTTP 400.
To remove such an app, uninstall it and remove its package with Composer.

### Cookie groups response contains a hash per cookie

The experimental `/store-api/cookie-groups` route now also returns `cookieHashes`, which maps each cookie name to a hash of its configuration, including the data of every group that lists it.
Clients can compare these hashes to find out which cookies were added or changed when the configuration `hash` changes.

### Product documents in the API

The new `GET|POST /store-api/product/{productId}/documents` route returns the documents of a product, each with its file in the requested language, or in the default language if it has none.
CMS product pages return the same documents in the `documents` data of the description and reviews element (`product-description-reviews`).

### Media upload endpoints accept a title and an alt text

`POST /api/_action/media/upload`, `POST /api/_action/media/upload_by_url` and `POST /api/_action/media/external-link` accept the optional fields `title` and `alt`.
The new media is created with them, so a separate `PATCH /api/media/{id}` is no longer needed.

### Order deliveries have a `position` field

Order deliveries in the Admin API and Store API have a new integer `position` field with the order of the deliveries in the cart the order was placed from, starting at 1.
A delivery created without a `position` gets the next free position of its order, so a delivery added to a placed order is listed last.
Deliveries of orders placed before this release have position `0` until the order is recalculated.

### Price definitions are validated so that they can be read again

A price definition written to a price definition field, for example `priceDefinition` of an order line item, is now rejected with a `400` if it could not be read again:

- `quantity`: `taxRules` is missing or is not a list, or a tax rule is not an object or has no `percentage`. Send `taxRules` with `taxRate` and `percentage` for every rule, or `"taxRules": []` if no tax applies.
- `currency-price`: an entry of `price` is not an object, has no valid `currencyId`, or has no `net`, `gross` or `linked`.

Before, such a definition was stored and every later read of the entity failed, or a missing `percentage`, `net` or `gross` was read as 0. A numeric string as `price` of an `absolute` or as `percentage` of a `percentage` price definition, which was already accepted on write, can now be read as well.
The same applies to `"quantity": null` and `"isCalculated": null` of a `quantity` price definition, which are now read as `1` and `false`.

### Customer group registration SEO URLs for headless sales channels

Customer groups with an activated registration form now also get SEO URLs for headless (API type) registration sales channels, for every language that has a domain flagged as external storefront (see "SEO URLs for headless sales channels" in 6.7.14.0).
The rows are written with the route name `store-api.customer-group-registration.config` (the Store API route a headless frontend calls to render the registration form) — separate from the storefront's `frontend.account.customer-group-registration.page` — and can be resolved by headless frontends via `GET /store-api/seo-url`.
Headless sales channels without an external storefront domain keep getting no rows;
storefront sales channels are unaffected.

The headless rows are maintained by the Core (`CustomerGroupRegistrationSeoUrlSubscriber`), so they are also written in headless installations without the Storefront bundle.
They additionally react to domain changes:
toggling the external storefront flag of a domain (or adding/removing domains) creates or removes the affected rows without re-saving the customer group.
The storefront rows are untouched by this and keep being maintained by the Storefront bundle.

## Features

### Disable the Administration password recovery flow

The Administration "forgot password" flow can now be disabled in `shopware.yaml`, for example when user passwords are managed externally via SSO.
When disabled, no recovery mail is sent, existing recovery hashes can no longer be used to set a new password, and the Administration login page hides the "forgot password" link.
The flow stays enabled by default.
The state is exposed as `passwordRecoveryEnabled` in the response of `GET /api/oauth/sso/config`, so custom login pages can hide their recovery link the same way.

```yaml
shopware:
    api:
        user_recovery:
            enabled: false
```

### MCP tools declare whether they change shop data

The core MCP tools on `/api/_mcp` and `/store-api/_mcp` now send the tool annotations of the MCP specification in `tools/list` and in `shopware-tool-search` results.
Read tools such as `shopware-entity-search` are marked with `readOnlyHint`, and tools that change or remove data, such as `shopware-entity-upsert`, `shopware-entity-delete`, `shopware-order-state`, `shopware-system-config-write`, `shopware-theme-config` and `shopware-media-upload`, with `destructiveHint`.
MCP clients use these hints to decide when to ask the user before a call: clients that honour them may now run the read tools without asking, and ask before the destructive ones where they did not before.
Plugin and bundle tools can declare the same hints with the `annotations` argument of `#[McpTool]`.

### Price calculation basis per customer group

Tax display and price basis are now two independent customer group settings. The existing display mode still decides whether the customer sees gross or net prices; the new customer group field `priceBasis` (`net` or `gross`) decides which stored product price value is authoritative for the calculation. All four combinations work: the missing flavour is derived live from the shipping country's tax rules, so a `net` basis keeps the merchant's proceeds identical in every country while showing gross prices, and a `gross` basis keeps the customer-facing gross fixed while showing net prices. Derived prices therefore vary per country and are not psychological prices (net 10.00 € shows as 11.90 € in DE and 12.00 € in AT). Tax-free orders always charge the stored net value, on every basis.

Existing customer groups get the basis that matches their display mode, and a customer group created without a basis derives it the same way, so all prices stay the same on update.
Prices are only derived where the basis differs from the display mode, and only in the tax state of that display mode.
Everywhere else the stored value of the tax state is used as before, also where an extension sets another tax state, for example to show net prices to company customers of a gross display group, or when an existing order is edited.
From then on, changing the display mode no longer changes the basis: with net and gross values that are maintained separately, a group switched to the other display mode now derives that flavour instead of using the stored one.
Manually maintained values of the non-authoritative flavour are ignored for display and calculation, but remain the sorting and filtering key in listings and still decide which variant or rule price a listing shows as its cheapest price.
Tax providers replace the calculated taxes afterwards and keep the displayed flavour fixed as before, so with a tax provider the basis only holds while its rates match the shop's tax rules.
Amounts that carry a single value instead of a net and gross pair, such as absolute or fixed-price promotion discounts, manual shipping costs and credits, also keep the displayed flavour, so under a `net` basis their net value differs slightly per country.

The customer group detail page offers both settings separately. Plugins customize the selection through the new extension point `Shopware\Core\Checkout\Cart\Extension\PriceSelectorExtension` (`price-selector.select.pre` and `.post`), for example to apply charm-price rounding to derived gross prices. `GrossPriceCalculator` now grosses up uncalculated prices over several tax rules so that its own tax split returns the given net value; prices with a single tax rule are unchanged. Background and trade-offs are documented in the ADR `adr/2026-08-11-decouple-price-calculation-basis-from-tax-display.md`.

### Open a product in the Storefront from the Administration

The product detail page has a new "Open in Storefront" action in the context menu of its smart bar.
It opens a modal to select one of the Storefront sales channels the product is assigned to.
For the selected sales channel it shows the product URLs, or the reason why the sales channel cannot show the product, for example an inactive sales channel or product, a missing domain, or a sold-out clearance sale product.
Sales channels in maintenance mode get a hint.
If the IP address of the Administration user is not on the maintenance allowlist, the modal explains that it cannot load the product URLs.
The `product.viewer` role now includes the `sales_channel_domain:read` privilege, which the modal needs to load the domains; a migration adds it to existing roles.

## App System

### Inline `<custom-fields>` in `manifest.xml` stay supported

The deprecation of the inline `<custom-fields>` element in `manifest.xml` was withdrawn, and it keeps working in 6.8.
Apps no longer trigger a deprecation when they install or update with inline custom fields.
`Resources/config/custom-fields.xml` stays the preferred format for new apps.
If an app ships both, the file takes precedence, the inline definition is ignored, and Shopware logs a warning.

### App MCP prompt and resource responses

App MCP prompt responses are now decoded as JSON arrays of messages with a `user` or `assistant` role and `content`, for example `[{"role":"user","content":"Hello"}]`.
App MCP resource responses must be JSON objects containing a `text` string or a base64-encoded `blob` string, for example `{"uri":"my-app://status","mimeType":"application/json","text":"{\"ok\":true}"}`.
Plain-text resource responses are no longer accepted; wrap the content in a JSON object.
Resources use the URI declared in `mcp.xml`; a non-empty `mimeType` in the response takes precedence over the configured MIME type.
Invalid JSON, malformed messages or resource contents, and `{"success":false,"error":"..."}` responses produce MCP errors with details for the client.

### App module pages receive the `color-scheme` parameter

Iframes of app modules declared in `manifest.xml` (`<module source>` and `<main-module source>`) now receive the signed `color-scheme` query parameter with the resolved Administration theme, `light` or `dark`, like Admin SDK locations already do.

## Administration

### Product list filters by product documents

The product list has a new "Documents" filter, registered as `product-documents-filter`.
It finds the products with or without product documents; variants count the documents they inherit from their parent.
With `ENABLE_OPENSEARCH_FOR_ADMIN_API`, run `bin/console es:admin:index` after the update.

### The smart bar back button names its target

The back button of `sw-page` shows the title of the module its parent route belongs to, e.g. "Products" on a product detail page.
Without a resolvable title it shows only the icon, labelled "Go back".
Pages whose route hierarchy does not lead back to where users expect can pass the new optional `backRoute` and `backLabel` props of `sw-page`.
### Custom fields on the customer create page

The customer create page now shows the custom field sets assigned to customers, so custom fields can be filled in when a customer is created.
They are rendered in the new block `sw_customer_create_custom_field_sets` in `sw-customer-create.html.twig`.

### `blocks-list.json` is replaced by the public API snapshot

The Administration no longer ships `blocks-list.json`.
The block names are now in `public-api/index.json`, listed per component.
A component that extends another one also lists the blocks it inherits.
All `blocks` arrays of that file together hold the names of the old list, except eight blocks of extend templates that the Administration never rendered.
Beside it, one `.api.md` report per component shows its blocks with their nesting, for the current release and for the next major.

Tools that read `blocks-list.json` have to read `public-api/index.json` instead.
The format of the files in `public-api/` can still change while the snapshot is being built.
Core contributors run `composer admin:generate-public-api` instead of `composer admin:generate-blocks-list` after changing a block.
### Experimental: `Feature.silence()` and `sw-silence-deprecations`

Both silence the deprecations of a major on the pre-major side of a feature-flag branch, so an extension can support both sides of a major without warnings:

```js
if (!Shopware.Feature.isActive('V6_8_0_0')) {
    Shopware.Feature.silence('V6_8_0_0', () => this.legacyLoad());
}
```

```html
<sw-silence-deprecations v-if="!feature.isActive('V6_8_0_0')" flag="V6_8_0_0">
    <sw-deprecated-component />
</sw-silence-deprecations>
```

The component silences the first level of components inside of it, ignoring plain HTML, and everything they render themselves.
Event handlers, watchers and code after an `await` need `Feature.silence()`.
Once the major is active, both silence nothing.

### Administration HTTP client runs on a single Axios 1.x transport

The Administration `httpClient` is now one Axios 1.x instance (1.20.0).
The legacy Axios 0.x dependency and the `axios-v1` package alias were removed, which drops the second Axios copy from the Administration bundle.
The opt-out survives the removal: `useAxiosV1: false` now selects a compatibility mode on the single client that keeps `[` and `]` literal in query strings, including `httpClient.getUri()`, and returns `response.headers` as a plain object.
The defaults are unchanged, legacy behaviour on 6.7 and Axios 1.x once `V6_8_0_0` is active.
Request interceptors now run on Axios 1.x on 6.7 too, and no opt-out restores how they see headers.
`config.headers` is one flat `AxiosHeaders` instance, so an interceptor that writes `config.headers.common[...]` or `config.headers.post[...]` fails with a `TypeError`.
Set such headers on `config.headers` directly.
Repository requests return plain response headers again on 6.7, as they did before 6.7.14.
This applies to every response a `Repository` method returns, for example from `save()`, `delete()`, `assign()`, `mergeVersion()` and `deleteVersion()`, and to `error.response.headers` of every failed repository request.
`useAxiosV1`, `httpClient.CancelToken`, the `cancelToken` option, passing a `CancelToken` to `messageQueueService.consume()`, and the `axiosV0`, `axiosV1`, `interceptorsV0`, `interceptorsV1`, `defaultsV0` and `defaultsV1` aliases are deprecated and removed in 6.8.
They log a development-mode warning on first use.
Use `AbortController` with the `signal` request option to cancel requests and `httpClient.isCancel(error)` to detect cancellations.
Details are in `UPGRADE-6.8.md` and the migration guide at `src/Administration/Resources/app/administration/technical-docs/09-security/axios-migration-guide.md`.

### Order viewers no longer receive delete privileges

The `order.viewer` permission no longer grants `order:delete` or `version:delete`, and viewing an order no longer creates a working version.
Existing viewer roles lose `order:delete` during the update unless they also have `order.editor` or `order.deleter`.
Existing `version:delete` grants are preserved because other modules and extensions may require them.
Editor roles still require both grants to discard working versions.
Custom roles without the `order.viewer` marker are unchanged.
Extensions that require `order:delete` alongside `order.viewer` must explicitly restore that grant for the affected roles after the migration.
### Deprecated the unused visibilities and sales channels in the sales channel detail

Some sales channel detail components load the visibilities or sales channels of their products and currencies, although they only need one of them or none.
With 6.8 they load less:

- The *Currency* select of `sw-sales-channel-detail-base` loads the currencies without their `salesChannels`.
- `sw-sales-channel-detail-products` loads only the visibility of the current sales channel, without its `salesChannel`.
- `sw-sales-channel-products-assignment-single-products` loads the products without their `visibilities`.

Extensions that read this data in these components should load it with their own request; see `UPGRADE-6.8.md`.

### Deprecated the `defaultFolderRepository` computed property of `sw-cms-detail` and `sw-cms-list`

The `defaultFolderRepository` computed property of `sw-cms-detail` and `sw-cms-list` is deprecated and will be removed.
Use `mediaDefaultFolderService.getDefaultFolderId(entityName)` instead.

### Deprecated the `customFieldSetRepository` computed property of `sw-product-stream-detail`

The `customFieldSetRepository` computed property of `sw-product-stream-detail` is deprecated and will be removed.
Use the new `customFieldRepository` computed property instead.

### Deprecated the media default folder lookups of `sw-product-detail-base` and `sw-bulk-edit-product-media`

The `mediaDefaultFolderRepository` and `mediaDefaultFolderCriteria` computed properties of `sw-product-detail-base` and `sw-bulk-edit-product-media` are deprecated and will be removed.
Use `mediaDefaultFolderService.getDefaultFolderId(entityName)` instead.

### Deprecated the custom field set lookup of `sw-settings-listing-option-criteria-grid`

The `customFieldSetIDs` data property, the `customFieldSetRelationsRepository` and `customFieldsRelationsCriteria` computed properties and the `fetchCustomFieldSetIds()` method of `sw-settings-listing-option-criteria-grid` are deprecated and will be removed without replacement.

### Deprecated the sales channel lists of `sw-settings-search-live-search` and `sw-newsletter-recipient-list`

The `salesChannels` data property, the `salesChannelRepository` computed property and the `fetchSalesChannels()` method of `sw-settings-search-live-search` are deprecated and will be removed without replacement.
The `salesChannelFilters` data property of `sw-newsletter-recipient-list` is deprecated and will be removed without replacement.
Their sales channel selects load their options themselves, so with the `V6_8_0_0` feature flag both components no longer load sales channels when they are created.

### Codemods for extensions in the extension tooling

The new `administration:upgrade-extensions` command runs the codemods that prepare the Administration code of an extension for a Shopware major.
Use it instead of `composer run admin:code-mods`: it also works in a Composer installation and through `shopware-cli project console`.

```bash
bin/console administration:upgrade-extensions -- --only=MyPlugin --target=6.8          # preview
bin/console administration:upgrade-extensions -- --only=MyPlugin --target=6.8 --write  # apply
```

`--target` defaults to the newest major the installed Administration ships codemods for, and `--list` shows them.
`--write` refuses extensions that are not committed to git, and outside an interactive terminal it needs `--only` or `--all`.
`--only` also finds plugins in `custom/plugins` that are not installed or activated.
`--with=sfc-migration` additionally converts Options API components into native setup SFCs.

`composer run admin:code-mods` is deprecated and will be removed with Shopware 6.8.
It now prints a deprecation warning.

### Native setup stays experimental until 6.9

The experimental phase of native setup and the Composition API extension system now ends with 6.9 instead of 6.8, like the composables in `shopware:composables`.
Until then, they can change in any release without a deprecation.
### Apps can add tabs to the media modal they open

`ui.mediaModal.open()` of the Meteor Admin SDK takes optional `tabs` (`{ label, locationId }`).
They are shown after the built-in tabs of that opening of the media modal only, and each renders the given location of the app that opened the modal.
The location passes its selection to the modal's `callback` and closes the modal with `ui.mediaModal.select({ selection })`.
Only the app that opened the modal can select.
The tabs are shown with the Meteor tabs of the media modal (major feature flag `v6.8.0.0`), in the new Twig block `sw_media_modal_v2_mt_tab_content_extension` of `sw-media-modal-v2`.

```js
ui.mediaModal.open({
    tabs: [{ label: 'Primitives', locationId: 'my-app-primitives-tab' }],
    callback: (selection) => {},
});

// In the location "my-app-primitives-tab"
ui.mediaModal.select({ selection: [{ id: 'cube' }] });
```
### Webhooks in the settings

The new page Settings > System > Webhooks lists all webhooks with their owner and the roles they are limited to, and shows the recent deliveries of each webhook.
Users with the new "Webhooks" permissions can switch webhooks on and off and delete webhooks that do not belong to an app.
The ownership rules of the Admin API still apply, so only the owner or an administrator can change a webhook.

### Text editor variables list all custom fields and are searchable

The "Insert variable" dropdown of `sw-text-editor` lists all active custom fields of the type `text`, `html` and `datetime` of the mapped entity, sorted by name.
Before, it listed only the first 50.
The dropdown has a search field now.
Extensions that add a toolbar button with `children` can show the same search field with `searchable: true` in the button config.
The new Twig blocks `sw_text_editor_toolbar_button_child_search` and `sw_text_editor_toolbar_button_child_search_empty` of `sw-text-editor-toolbar-button` render the search field and its empty state.

### CMS layout overview places the page type navigation in a grid

The page type navigation of the Shopping Experiences overview (`sw-cms-list`) is no longer positioned absolutely left of the listing.
Navigation and listing are grid columns inside `.sw-cms-list__content`, and below a page width of 800px the navigation renders horizontally above the listing with the modifier class `sw-cms-list--compact`.
Extensions that offset or hide `.sw-cms-list__sidebar` through its former `position`, `left` or `width` values have to adjust their styles.

### Extension tooling reports redundant code

The ESLint config of the Administration extension tooling now enables `no-else-return`, `no-useless-return`, `no-lonely-if` and `no-unneeded-ternary`.
In TypeScript and Vue files it also enables `@typescript-eslint/no-unnecessary-boolean-literal-compare`, `@typescript-eslint/no-unnecessary-template-expression` and `@typescript-eslint/no-unnecessary-type-conversion`.
`administration:check-extensions` can therefore report findings for an extension that passed before.
All of these rules have an autofix:

```bash
bin/console administration:check-extensions -- --only=MyPlugin --fix
```

To keep a rule off, set it to `'off'` in the `eslint.config.mjs` of your extension, or record the current findings with `--update-baseline`.

### Extension Jest configs can compose the Administration test harness (experimental)

The Administration extension tooling now ships a Jest config factory, `extension-tooling/jest.mjs`, next to its TypeScript and ESLint presets.
It carries the harness the Administration's own specs run on: the `shopware:*` virtual modules, the feature flag registry behind `Shopware.Feature.triggerDeprecationOrThrow()`, `it.deprecated()` and `it.activeFeatureFlags()`, the global `Shopware` setup and the transforms.
An extension Jest config that composes it picks up every later change to the harness without editing its own config:

```js
// jest.config.mjs, beside the generated .shopware/ bridge
import { shopwareAdminJestConfig } from './.shopware/jest.mjs';

export default shopwareAdminJestConfig({
    moduleNameMapper: { '^MyPlugin/(.*)$': '<rootDir>/src/$1' },
});
```

`composer admin:setup-extension-tooling` (or `bin/console administration:setup-extension-tooling` in a Composer install) generates the `.shopware/jest.mjs` bridge for every extension.
The harness works in a platform checkout and in a Composer install: the `shopware/administration` package now ships the Administration's Jest setup files (without spec files).
Before the first run, generate the entity schema with `bin/console administration:generate-entity-schema-types`.
Run the specs with the Administration's own Jest through `composer admin:test-extensions -- --only=MyPlugin`, or `bin/console administration:test-extensions -- --only=MyPlugin` in a Composer install, so the extension needs no Jest installation of its own.
`--all` tests every extension with a Jest config, vendor-installed ones included.
As in `admin:check-extensions`, a failing vendor-installed extension fails the run only with `--strict-vendor`.
A Jest config that does not build on the harness runs on the Jest the extension installs itself;
when its `package.json` declares Jest that is not installed, the command skips the config and names the `npm ci` or `npm install` that installs it.
`admin:test-extensions` generates the component import map when it is missing;
when you call Jest directly, generate it with `npm run unit-setup` in the Administration directory.
Before the first run, generate the entity schema with `bin/console administration:generate-entity-schema-types` and the component import map with `npm run unit-setup` in the Administration directory.
The factory is part of the experimental extension tooling, so the terms of [Opt-in TypeScript and ESLint configuration for Administration extensions](#opt-in-typescript-and-eslint-configuration-for-administration-extensions-experimental) apply to it as well.
### Meteor apps get their own path in the Administration watcher

An extension that ships an Administration entry and a `meteor-app` used to get both dev servers under `/_internal_ext/<technical-name>/`.
Both servers shared one proxy path, so the Administration only reached one of them.
The watcher now serves meteor-apps under `/_internal_app/<technical-name>/`, also for extensions without an Administration entry.
The Administration reads the new URL from `sw-plugin-dev.json`, so you only need to adjust tooling that calls the old URL of a meteor-app directly.

### The Administration watcher applies template edits without a page reload

While `composer watch:admin` runs, saving the Twig template of a component or of a component override updates that component on the page and keeps its state.
Components that extend it update as well.
The watcher still reloads the page when it cannot apply an edit in place:
for a Twig override of a component without a Twig template, for a template whose content another template file has as well, or for a component that has not been rendered yet.

With the `ADMIN_VITE_8` feature flag, the watcher also applies script edits of native `.vue` components and `.override.vue` files of extensions without a page reload.
This includes edits of the files such a component imports.
The watcher remounts the edited component and the components an edited override changes.
It reloads the page for edits it cannot apply in place:
edits that change the blocks of a component, edits of a component built with `Component.extend()` or `Component.override()` or of a component that is not on the page, and updates that fail to render.

### Experimental: Vite 8 and HTTP/2 for the Administration behind the `ADMIN_VITE_8` feature flag

The new `ADMIN_VITE_8` feature flag builds the Administration and the Administration code of extensions with Vite 8.
Vite 8 becomes the default with Shopware 6.8, so you can use the flag to test your extensions now:

```bash
ADMIN_VITE_8=1 composer watch:admin
ADMIN_VITE_8=1 composer build:js:admin
```

With the flag, building the Administration requires Node.js `^20.19.0 || >=22.12.0`.
The `postinstall` script of the Administration installs Vite 8 into `build/vite-8`.
If your CI restores the Administration dependencies from a cache without running that script, also run `npm ci` in `build/vite-8`.

With the flag, the watcher serves all files over HTTP/2.
Browsers only use HTTP/2 over HTTPS, so put HTTPS in front of the watcher:

* Run `shopware-cli project proxy up` and open `https://admin-watch.<project>.shopware.local`.
* Or set `SHOPWARE_ADMIN_HTTPS_CERTIFICATE_FILE` and `SHOPWARE_ADMIN_HTTPS_KEY_FILE` to a certificate and its key, for example created with [mkcert](https://github.com/FiloSottile/mkcert).
  Relative paths are resolved from the project root.

With the flag, the watcher serves the Administration code and the meteor-apps of extensions through its own port.
The separate `Extensions` process and the port per extension are gone.
The `vite.config` of an extension can no longer change the address of its dev server.
The watcher ignores `server.port`, `server.host`, `server.ws` and the connection options of `server.hmr` (`protocol`, `host`, `port`, `clientPort`, `path` and `server`) there.

To try the experimental [bundled dev mode](https://vite.dev/blog/announcing-vite8-1#experimental-bundled-dev-mode) of Vite 8, also set `SHOPWARE_ADMIN_BUNDLED_DEV=1`.
It bundles the Administration and its plugins, but not apps.
Changes to plugin files reload the page instead of using HMR.

Vite 8 does not match extglob patterns like `!(*.spec)` in `import.meta.glob`.
Replace them with negated patterns like `['./**/*.{j,t}s', '!./**/*.spec.{j,t}s']`.
`administration:check-extensions` warns about them, and `administration:upgrade-extensions` rewrites them.
Until 6.8, Shopware rewrites them when the flag is active and logs a warning for each one.
If your Jest setup uses `babel-plugin-shopware-vite-meta-glob`, update it to 0.0.6 or newer, because older versions ignore negated patterns.

For the other changes, see "Administration build updated to Vite 8" in `UPGRADE-6.8.md`.

### Rule Builder: free-text list conditions use `sw-multi-tag-select`

Rule conditions with the field type `tagged` (`RuleConfig::taggedField()`) and the zip code conditions for billing and shipping addresses now render `sw-multi-tag-select` instead of `sw-tagged-field`, as dynamic product groups already do.
Multi-select values in the Rule Builder now wrap and the condition row grows with them instead of scrolling horizontally.
A value that was typed but not confirmed with Enter is now added when the field loses focus.
A component set via `componentName` in the field config of `RuleConfig::taggedField()` is kept.
If your extension overrides the Twig blocks `sw_condition_billing_zip_code_field_zip_codes` or `sw_condition_shipping_zip_code_field_zip_codes`, or styles `.sw-tagged-field` in these conditions, check your customization.

### Overrides keep their own methods and props across component builds

Repeated `Component.build()` calls no longer remove methods, props or other options that an override defines from components built earlier. Components with three or more overrides, such as the base of a `Component.extend()` that is mounted after other builds, failed with `this.<method> is not a function` or lost props before. No changes to extensions are required.

### `sw-chart` loads only the chart locale it needs

`sw-chart` now loads the ApexCharts locale of the current Administration language on demand instead of importing all 33 locales up front.
English uses the locale built into ApexCharts and loads nothing.
The chart renders once the locale has loaded.
`createdComponent()` and `loadLocaleConfig()` of `sw-chart` now return a promise.
If your override reads `localeConfig` after calling the base method, await it:

```js
async loadLocaleConfig() {
    await this.$super('loadLocaleConfig');
    // this.localeConfig is set here
}
```

### Sales channel product assignment is no longer capped at 500 products

Assigning products to a sales channel through the "Categories" or "Product group selection" tab of the product assignment modal now adds every matching product.
Previously only the first 500 products were assigned, without any notice.
The Administration sends the selected categories and product groups to the new product assignment route instead of loading the products itself, and shows the number of assigned products afterwards.
### More Administration components declare their emitted events

About 30 Administration components now list the events they emit in `emits`, for example `sw-datepicker`, `sw-password-field`, `sw-url-field`, `sw-textarea-field` and `sw-string-filter`.
Listeners for these events are no longer part of the component's `$attrs`, so they fire once per event instead of twice.
If you override the template of one of these components and render your own field with `v-bind="$attrs"`, forward `update:modelValue` explicitly:

```html
<mt-text-field v-bind="$attrs" @update:model-value="$emit('update:modelValue', $event)" />
```

### Known core deprecations log an error in next-major mode

Core usages that are not migrated yet are listed in `src/Administration/Resources/app/administration/src/core/deprecation-baseline.json`.
In next-major mode, a deprecation with a listed message logs a console error instead of throwing, so the Administration stays usable.
Any other deprecation still throws.

### Search types can supply their own criteria and result link

Extensions that add an entity to the Administration search bar can now configure how its results are loaded and linked through `searchTypeService.upsertType`, without overriding `sw-search-bar` or `sw-search-bar-item`. Before, only `product` could get custom criteria, and results of other entities could only link to the detail route of their module.

- `criteria`: a function that receives the result limit and returns the `Criteria` for the entity, for example to add associations. It applies to the global search and to recently searched items.
- `itemRoute`: a function that receives the result item and returns the route location its search result links to.

```js
Shopware.Service('searchTypeService').upsertType('my_entity', {
    entityName: 'my_entity',
    criteria: (limit) => new Shopware.Data.Criteria(1, limit).addAssociation('parent'),
    itemRoute: (item) => ({ name: 'my.entity.detail', params: { id: item.parentId } }),
});
```

Results with an `itemRoute` use the new Twig block `sw_search_bar_item_custom_route` in `sw-search-bar-item`. Entities without a module manifest no longer break the result label.

### Empty snippet filter ignores snippets with the value `0`

The "Show empty snippets only" filter in the snippet list now only lists snippets without a value.
A snippet whose value is `0` counts as translated and is no longer listed.
### Administration deprecation notices go through the feature lifecycle

The hand-rolled deprecation warnings in the Administration now go through `Shopware.Feature.triggerDeprecationOrThrow()`, so they throw once their major flag is active instead of staying a console message forever.
This covers `sw-tabs`, `sw-loader`, `sw-popover`, `sw-skeleton-bar`, the `items` prop of `sw-entity-listing`, the Options API compatibility shim and the legacy theme config labels and help texts in `sw-theme-manager-detail`.

Deprecation notices for the legacy Twig override shim and for deprecated extension SDK position identifiers and data sets still only warn and do not throw, because no removal version exists for them yet.

### Deprecated Administration APIs warn when they are used

Deprecated Administration JavaScript APIs now call `Shopware.Feature.triggerDeprecationOrThrow()` when they are used: deprecated `Shopware.*` globals including `Shopware.State`, services, exported functions, component `methods` and `computed` members, also through `this.$super()`, as well as deprecated components and props.
In development builds, a use logs a warning naming the API and its replacement.
With the next major flag active, it throws unless baselined.

### Unused runtime packages removed from the Administration

The Administration no longer ships these packages:

* `app-module-path`
* `optional-chaining-codemod`
* `path-browserify`
* `uuid`
* `vite-plugin-dynamic-import`

If the Administration code of your extension imports one of them without declaring it, add it to the `package.json` of your extension.
### vue-i18n 11 in the Administration

The Administration uses vue-i18n 11 instead of 10, which fixes the advisories GHSA-83rm-6c8r-g728 and GHSA-8rc2-428q-7ww3.
In snippets, a backslash now escapes `{`, `}`, `@`, `|` and the backslash itself, so `\{name\}` renders as `{name}`.
If a snippet of your extension needs to display such a backslash, escape it with a second backslash.

### Promotion code filter in the order list only matches promotion line items

The "Promotion code" filter in the order list now only checks line items of type `promotion`.
Together with a new index on `order_line_item.type`, the database no longer reads every line item, so the filter stays fast on shops with many orders.
Line items of other types that carry a `code` in their payload, for example from extensions, no longer match this filter.

### Meteor radio group components are available globally

`mt-radio-group-root`, `mt-radio-group-item`, `mt-radio-group-custom-item` and `mt-radio-group-indicator` are registered globally, so extensions can use them in their templates without importing them.
The CMS layout selection modal (`sw-cms-layout-modal`) uses them instead of checkboxes; its `gridPreSelection` and `selectInGrid()` are deprecated.

### Bulk order status handler results

`bulkEditStatus()` waits for every selected status field and loads at most 100 order IDs per request, with at most five orders transitioning concurrently. Successful responses are returned in ID-batch order, repository-result order within each batch, then selected status-field order. Failures identify the order and status field and distinguish unavailable orders, loading failures, and transition failures; failed HTTP transitions are not automatically replayed. When a status change fails, `bulkEditStatus()` rejects with a `BulkEditOrderStatusError` instead of the api error: its `failures` list every failed order and status field, with the api error in `failures[].error`, and its `response` is the response of the first failed request.

### Dynamic product groups filter by product documents

Dynamic product groups have a new "Has documents" condition with the values "Yes" and "No".
It stores a filter on `documents.id` being null or not null; variants count the documents they inherit from their parent.
With Elasticsearch, run `bin/console es:index` after the update; until then the condition gives wrong results.

### Meteor Component Library updated to 5.10.0

The Administration now uses Meteor Component Library `5.10.0`, Meteor Admin SDK `6.17.0` and Meteor Icon Kit `5.12.0`.

Check your Administration extensions for these changes:

- Clicks on links, buttons and form controls inside `mt-radio-group-custom-item` no longer select it.
- `mt-radio-group-root` is labelled by its `label` and described by its `hint` and `error`.
- `mt-radio-group-item`, `mt-radio-group-card-item`, `mt-radio-group-custom-item` and `mt-status-dot` have a new `disabled` prop.
- New component `mt-extension-icon`.

### Product documents in the Administration

You can add documents on the product detail page, and they are saved in the public folder "Product Document Media" by default.

### TypeScript Administration scaffolding

`bin/console plugin:create --create-admin-module` now generates `main.ts` and TypeScript module and page implementations.
Generated modules and components are checked against the installed Administration types.
After installing and activating the plugin, run `bin/console bundle:dump`, `composer admin:setup-extension-tooling` and `composer admin:check-extensions -- --only=YourPlugin --fail-on-skipped` in a platform checkout to typecheck and lint it.
Existing plugin files are unchanged.

### Order detail shows every shipment in 6.8

With the major feature flag `v6.8.0.0`, the order detail tells shipments and shipping discounts apart by their shipping costs.
A delivery with negative shipping costs is a discount, every other delivery is a shipment.
Until now, every delivery besides the primary one was shown as a shipping discount.
The general tab lists the shipping costs of each shipment with its number and shipping method, and the details tab shows one delivery card per shipment, sorted like `OrderDeliveryCollection::getShipments()`.
Overrides of the Twig blocks inside `sw_order_detail_details_shipping` of `sw-order-detail-details` render once per shipment, see `UPGRADE-6.8.md`.

## Storefront

### Checkout and account pages list every shipment

When a cart or order has more than one shipment, the confirm, finish and edit order pages and the account order history list each shipment with its shipping method, address, shipping costs and delivery period, and the account order list shows the state of every shipment.
Deliveries with negative shipping costs are shipping discounts and are not listed as shipments.
`AccountOrderPageLoader` and `AccountOverviewPageLoader` now load the shipping address and the state of every delivery, independent of the `v6.8.0.0` feature flag.
`CheckoutFinishPageLoader` and `AccountEditOrderPageLoader` load the shipping method and the shipping address of every delivery, also with the flag active.
Carts and orders with one shipment render as before.
The new component `@Storefront/storefront/component/checkout/shipment.html.twig` renders a single shipment.
The lists sit in the new blocks `page_checkout_confirm_address_shipping_shipments`, `page_checkout_finish_address_shipping_shipments`, `page_checkout_finish_order_dispatch_method_shipments` and `page_account_order_item_detail_shipments`.

### Guest customers can create an account from the account menu

The header account menu now shows a "Create account" button for guest customers in the new block `layout_header_actions_account_widget_dropdown_guest_convert` in `storefront/layout/header/account-menu.html.twig`.
It leads to the guest conversion page (`frontend.account.convert.page`), which was previously only linked from the checkout finish page.

### New shipping method blocks added

The following new blocks have been added to the shipping method template in `storefront/component/shipping/shipping-method.html.twig` to match the payment method template structure:

- `component_shipping_method_name`
- `component_shipping_method_description_text`

### Skip link for listing filters

Category, landing and search pages with a filtered product listing now offer a "Skip to products" link in the skip-to-content bar, so keyboard users can jump past the filters to the products.
The link targets the new `id="product-listing"` on `.cms-element-product-listing-wrapper` and is only shown from the `lg` breakpoint, where the filters are not collapsed into the off-canvas button.
Themes that override the `product_listing` block in `storefront/component/product/listing.html.twig` without `parent()` must keep `id="product-listing"` on their wrapper, otherwise the link has no target.
`storefront/component/skip-to-content.html.twig` has a new `productListing` parameter (default `null`) and the new block `component_skip_to_content_product_listing`.

### AI usage preferences in robots.txt

The robots.txt rules accept the `Content-Usage` directive of the [IETF AI preferences drafts](https://datatracker.ietf.org/doc/draft-ietf-aipref-attach/) and the `Content-Signal` directive of [Content Signals](https://contentsignals.org/).
Both are rendered inside their `User-agent` block with the value unchanged, for example `Content-signal: search=yes, ai-train=no`.
A path in front of the `Content-Usage` preference gets the domain path like `Allow` and `Disallow`, for example `Content-usage: /de/blog/ train-ai=n`.
`RobotsDirectiveType` has the new cases `CONTENT_USAGE` and `CONTENT_SIGNAL`;
extensions that handled these lines through `RobotsUnknownDirectiveEvent` no longer receive that event for them.

### Static theme compilation refreshes the theme runtime configuration

With `StaticFileConfigLoader`, compiling a theme now refreshes the whole theme runtime configuration, including the script files and the import map, like the `DatabaseConfigLoader` does.
Activating, updating or removing an extension with storefront JavaScript, or running `theme:compile`, updates the scripts the storefront loads, so running `theme:refresh` afterwards is no longer necessary.
Without a reachable database, theme compilation still works and skips the runtime configuration refresh.

### Cookie provider removal postponed to 6.9

The deprecated cookie-provider API and the `snippet_name` and `snippet_description` cookie template fields remain available throughout 6.8.
Their removal was postponed to 6.9.
Extension and theme developers should migrate to `CookieGroupCollectEvent` and the `name` and `description` fields before 6.9; see [the migration guidance](UPGRADE-6.9.md#refactor-of-providing-cookies).

### `app.request` is the current request

The Twig variable `app.request` now always returns the request that is currently rendered.
Before, it kept the first request it was read in, so long-running workers like FrankenPHP showed the host and URL of an earlier request.
This also applies to the header and footer, which are rendered in their own requests.
Templates in the header and footer that read page data from `app.request`, for example the page route, now get the header or footer request.
Pass page data through `headerParameters` and `footerParameters` instead.

### CMS sliders and image galleries respect vertical alignment

Image gallery, image slider, and product slider CMS elements now apply their configured vertical alignment in the Storefront.
Themes overriding their alignment blocks should preserve the alignment wrapper when vertical alignment is configured.

### CMS buy boxes select the configured variant

Select-style variant configurators in CMS buy boxes now mark the assigned product's option as selected on landing pages and other CMS pages.
Themes that override `buy_widget_configurator_select_option` can use `selected` to reflect the assigned product.

### CMS section background images use thumbnails

A CMS section background image is now rendered as a responsive `<img class="cms-section-background">` element with the media thumbnails, like a CMS block background, instead of an inline `background-image` style on the `.cms-section` element.
The new Twig block `page_content_section_background_image` in `storefront/page/content/detail.html.twig` wraps the image.
Themes that style the section background through the removed inline style should target `.cms-section-background` and its `media-mode--cover` and `media-mode--contain` classes instead.
The template variables `sectionBgImg` and `sectionBgImgMode` are deprecated and will be removed in 6.8.0.0, use `section.backgroundMedia` and `section.backgroundMediaMode` instead.
The browser now picks the thumbnail that fits the viewport, so the thumbnail sizes configured for the media folder of the background image matter.
Check that the folder provides a size large enough for full-width sections, otherwise the background looks pixelated.

### Storefront analytics send GA4 ecommerce events

Storefront analytics now send ecommerce events in the format Google documents for GA4.
Tracking setups have to adapt to these changes:

* With a `GTM-` tracking ID, ecommerce events are pushed to the data layer as `{ event, ecommerce }`.
  Google Tag Manager setups that read parameters from `eventModel` must use the `ecommerce` data layer variables instead.
* Items use `item_id`, `item_name` and `item_brand` instead of `id`, `name` and `brand`, and numeric values are numbers instead of strings.
  Amounts keep the decimals of the currency.
* The event `value` of cart, checkout and `purchase` events is the position price including promotion discounts, and the applied promotion codes are reported as `coupon`.
  Discounts are no longer reported as items.
* `login` and `sign_up` are reported again, and adding a product by its number on the cart page reports `add_to_cart`.
  `login` is now reported on the page after the login and only for a successful login, so a wrong password no longer counts as a login.
  The same holds for `sign_up`, which a guest checkout no longer reports.
  A guest who creates an account with "Create account" on the checkout finish page reports `sign_up` as well.

The `.hidden-line-items-information` element is only rendered for a sales channel with active analytics.
Its block `component_hidden_line_item_information` is only rendered for product line items, and `LineItemHelper.getLineItems()` returns items with the GA4 keys `item_id`, `item_name` and `item_brand`.
The guide [Storefront analytics with Google Analytics 4](https://developer.shopware.com/docs/guides/plugins/plugins/storefront/advanced/storefront-analytics.html) describes the full payload.

### Storefront analytics recognize product elements of extensions

Storefront analytics now treat every element with a `data-product-information` attribute as a product, not only the `.product-box`.
Products that extensions render in their own markup are reported as well.
The guide [Storefront analytics with Google Analytics 4](https://developer.shopware.com/docs/guides/plugins/plugins/storefront/advanced/storefront-analytics.html#products) describes the expected attribute.
The product box now reports the price of a matching price rule or the first graduated price, the same price as the product detail page, instead of the default price.

### Deprecation of `ListingPlugin` properties

The Storefront listing plugin now supports updating multiple filter panels on the same page. Due to these changes, the following properties of the `ListingPlugin` class in `listing.plugin.js` carrying single elements have been deprecated and are replaced respectively by new properties carrying `NodeList`s:

- `_filterPanel` → `_filterPanels`
- `activeFilterContainer` → `activeFilterContainers`
- `ariaLiveContainer` → `ariaLiveContainers`

Listing result counts now update only one accessible live region to avoid duplicate screen-reader announcements across filter panels.
While the mobile filter dialog is open, its live region is preferred over background regions.

`ListingPlugin.createResetAllButton(activeFilterContainer)` now accepts the target active-filter container as an argument.
Update custom calls and overrides to pass this argument, including calls to `super.createResetAllButton(activeFilterContainer)`.
Omitting the argument still falls back to `this.activeFilterContainer` in 6.7, but this fallback is deprecated and will be removed in 6.8.

### Deprecation of unused custom `$offcanvas-zindex` SCSS variable

The custom offcanvas z-index SCSS variable `$offcanvas-zindex` is not used anymore and is therefore deprecated. To override the offcanvas z-index or calculate your own z-index based on it, use the bootstrap variable `$zindex-offcanvas` instead. The deprecated `$offcanvas-zindex` SCSS variable and its respective `--offcanvas-zindex` CSS root variable now reflect the actual Bootstrap offcanvas z-index (`1045` instead of `1050`). Additionally, a new `--offcanvas-backdrop-zindex` CSS root variable has been added.

### Storefront analytics report brand and category of products added from a product box

With active analytics, adding a product from a product box now posts its brand and categories in the line item payload, like the buy widget does.
Cart, checkout and purchase events report them as `item_brand` and `item_category`.

The reorder of an order in the account now reports one `add_to_cart` with the products it added, priced with the current prices and the currency of the cart it returns.
The reorder form posts only the order, so product number, quantity, brand and categories of the ordered products are rendered into the form as `[data-analytics-line-item]` elements while analytics is active.

### Storefront analytics report each checkout step once

`add_shipping_info` and `add_payment_info` are now reported once per selected method of a checkout, instead of on every reload of the confirm page.
A new customer reports `add_shipping_info` when registering in the checkout.

### Storefront analytics report item variants and graduated prices

Storefront analytics now report the selected options of a variant as `item_variant`.
`add_to_cart` on the product detail page reports the graduated price of the quantity the cart holds after the add.

### Storefront analytics request the categories of products outside a category

For a product the page breadcrumb does not describe, such as on the homepage or the wishlist, or in a product slider of a category page, `add_to_cart` and the wishlist events now report the categories of the product.
They are requested from the new HTTP cached route `frontend.analytics.product-categories`, which returns a 404 for a sales channel without active analytics.
The cart, checkout and purchase events report these categories as well, without requesting them again.

The wishlist page holds the removal of a product back for at most one second, until `remove_from_wishlist` is sent.

### Storefront analytics report `select_item` and the list of a product

Storefront analytics now report `select_item`, and `view_item_list`, `select_item` and `view_item` report the list of a product as `item_list_id`, `item_list_name` and `index`.
The list IDs, such as `category:<id>` or `search`, are a contract that Google Tag Manager triggers can rely on.
For the search result, these events also report the query as `search_term`, so GA4 shows which products a search found.
The guide [Storefront analytics with Google Analytics 4](https://developer.shopware.com/docs/guides/plugins/plugins/storefront/advanced/storefront-analytics.html#lists) lists them and shows how extensions identify their own lists.
### Product box information is extendable

The new Twig block `component_product_box_product_information` in `storefront/component/product/card/box-standard.html.twig` renders the `data-product-information` attribute of the product box.
Override it to add or change values:

```twig
{% block component_product_box_product_information %}{{ productInformation|merge({ customKey: 'value' })|json_encode }}{% endblock %}
```

### Cookie consent is only requested again for new or changed cookies

The Storefront now asks visitors for renewed cookie consent only when a cookie is added or the configuration of a cookie they already saw changes.
Removing a cookie keeps the existing consent and removes the cookie.

### Theme compilation completion is notified once

With asynchronous theme compilation, saving a theme or activating an extension notifies the Administration user once when the compilation is completed, instead of once per sales channel. Code that compiles several themes or sales channels at once can do the same by passing `false` as the new sixth argument `$notifyOnAsyncCompletion` of `ThemeService::compileTheme()` for all but the last call. Classes overriding `compileTheme()` should add the parameter `bool $notifyOnAsyncCompletion = true`; it becomes part of the signature in 6.8.0.0.

### Guests can open the profile page

Guests can now open and save the profile page to correct their personal data, company and VAT ID, for example when the cart reports `vat-id-missing`.
The e-mail, password and account deletion sections stay hidden for guests, and their routes still reject them.
The profile form keeps a `redirectTo` parameter, which the `vat-id-missing` error uses to send the customer back to the checkout after saving.
Themes that override blocks of the personal data form in `page/account/profile/index.html.twig` should check that the content also suits guests.

### Business customers keep company and VAT ID when saving the profile

The profile page now shows company and VAT ID for business customers even when "Show selection between company and customer account" is disabled, and saving it keeps their account type.
Before, saving the profile without that setting removed the company and the VAT IDs of business customers.
Themes that override `component_address_personal_company_section`, `component_address_personal_company` or `component_address_personal_vat_id` in `component/address/address-personal.html.twig` should check that the content also suits this case.

### `pathIdList` option in NavbarPlugin stays

The `pathIdList` option of `NavbarPlugin` is no longer deprecated and stays in 6.8.
`window.activeNavigationPathIdList` still takes precedence.
If neither is set, the plugin marks the top level item that contains the current page as active.

`layout_head_javascript_navigation` in `layout/meta.html.twig` supplies missing navigation window variables after `layout_head_javascript_router`.
Themes that replace the router block without `parent()` receive the navigation values, while custom values supplied by router overrides take precedence.
The plugin logs a warning when it uses the option or DOM fallback, with guidance to render `window.activeNavigationPathIdList` in the page head.

The `pathIdList` key of `navbarOptions` in `layout/navbar/navbar.html.twig` stays deprecated and is removed with 6.8, because the ESI-cached navbar holds the path of another page.
Use `shopware.navigation.pathIdList` or `window.activeNavigationPathIdList` instead.

### `.btn-link-inline` follows the link decoration variables

`.btn-link-inline` now uses `$link-decoration` and `$link-hover-decoration` for its underline, like regular links, instead of always being underlined.
The default Storefront looks the same.
Themes that change these variables now also change the decoration of inline link buttons.

### Guests change their account type with their billing address

When a guest saves their active billing address in the checkout address manager, their account type, company, VAT ID and name now follow it.
Rules on the account type, such as the commercial customer condition, and the tax-free detection then apply to the next cart calculation.
The save goes through the profile route, so extensions that hook into `ChangeCustomerProfileRoute` or its validation also run for it.
Other addresses and registered customers behave as before.
The address manager shows the VAT ID field for that address again, through the block `component_address_form_company_vatId` in `component/address/address-form.html.twig`, which is no longer deprecated.
Store API clients get the same result by calling `/store-api/account/change-profile` after saving the billing address.

### Breadcrumb template variables prepared for 6.8

Templates that extend `layout_breadcrumb_list_item` in `@Storefront/storefront/layout/breadcrumb.html.twig` can now use `activeId` for the active category in every breadcrumb mode.
Switch comparisons against `categoryId` to `activeId`, because `categoryId` holds the current entry with the `BREADCRUMB_REWORK` or `v6.8.0.0` flag.

With the `v6.8.0.0` flag active, the template no longer sets the deprecated `breadcrumbCategory` and `breadcrumbKeys` variables and ignores the `breadcrumbCollection` input.
Use `breadcrumb` and `loop.last` instead, and pass the entries as `breadcrumb`.
See `UPGRADE-6.8.md` for the full variable mapping.

### Legal guarantee notice on the registration form

Disabling the new setting `core.loginRegistration.showLegalGuaranteeNotice` (enabled by default) hides the legal guarantee notice on the registration form while the checkout keeps it.
The notice still requires `core.cart.showLegalGuaranteeNotice` as well.

With the `v6.8.0.0` flag active, the notice of `component/privacy-notice.html.twig` renders before the privacy `<fieldset>` instead of under the "Privacy" heading.
The blocks `component_privacy_legal_guarantee_notice_paragraph` and `component_privacy_legal_guarantee_notice_modal` are deprecated in their place inside `component_privacy_dpi` and move out of it with 6.8.
See `UPGRADE-6.8.md` for what themes have to adjust.

### Legal guarantee notice disabled by default

`core.cart.showLegalGuaranteeNotice` now declares `false` as its default.
This matches how shops behaved so far: the declared `true` never took effect, so the notice only appeared where it was enabled in the cart settings.
Shops that sell goods to consumers in the EU should enable "Show legal guarantee notice on checkout page" to show the notice at checkout, on the registration form, in the order confirmation mail and in `/store-api/legal-guarantee-notice`.

### Link categories no longer get new SEO URLs

Link categories no longer get new SEO URLs during category indexing, so a link category named like its target does not take over the target's SEO URL anymore.
Their existing SEO URLs are kept and still redirect to the link target.

When several canonical SEO URLs match a request, the storefront now resolves the one stored exactly as requested.
This ends the endless redirect between a link category and its target when their URLs differ only in case or a trailing slash.

If category indexing ran on 6.7.13.0 or later, a target category can still show under a write-protected fallback URL, while a link category of the same name holds the target's URL.
Indexing does not repair this, because the fallback is marked as modified.
List the affected categories with:

```bash
bin/console seo:repair:link-category-takeover
```

A category whose SEO URL was set manually can appear in the list as well.
The "Likely cause" column guesses whether the indexing locked the URL (`indexing`) or it was set manually (`manual`).
With `--apply`, the command asks for each listed category whether it should get its URL back:

```bash
bin/console seo:repair:link-category-takeover --apply
```

To repair without being asked, for example in a script, pass the ids of the categories to repair:

```bash
bin/console seo:repair:link-category-takeover --apply --no-interaction <category-id>...
```

The categories get their SEO URLs back, and their fallback URLs redirect to them.
The command is deprecated and will be removed in 6.9.0.0.

### `ThemeConfigChangedEvent` is dispatched after the theme is saved

`ThemeService::updateTheme()` now dispatches `ThemeConfigChangedEvent` after the new theme configuration is written to the database.
Before, it was dispatched before the write, so with the static theme config loader a theme save dumped and compiled the `theme.json` defaults instead of the saved values.
Subscribers that load the theme while handling the event now get the saved configuration instead of the previous one.

### Enabling maintenance mode again no longer traps visitors in a redirect loop

When maintenance mode was switched off, the redirect from the maintenance page into the shop was stored in the HTTP cache.
Switching maintenance mode on again then sent every visitor not on the IP allowlist back and forth between the shop and that cached redirect (`ERR_TOO_MANY_REDIRECTS`) until the entry expired.
The redirect is no longer cached. A shop that is already in this state gets out of it by running `bin/console cache:clear:http`.

### New documents tab on the Storefront product detail page

The product detail page has a new "Documents" tab that lists the documents of the product, which customers can click to download.

## Hosting & Configuration

### Admin search reindexes products after queued inheritance updates

With `ENABLE_OPENSEARCH_FOR_ADMIN_API`, the admin search index also reindexes the products whose inherited data the product indexer updates in the message queue.
This covers the variants of product families with 50 or more products.
A full `bin/console dal:refresh:index` leaves the products to the admin search index rebuild that runs after it.
`ProductIndexerEvent::$isFullIndexing` tells whether the event comes from such a full indexing run.

### Password recovery is rate limited per IP

Customer and admin password recovery requests are now also limited per client IP (`reset_password_client`, `user_recovery_client`), so setups behind a proxy or a headless frontend must configure trusted proxies to keep the real client IP

### Translations can be downloaded as one archive

`bin/console translation:download` and `bin/console translation:install --all` download all locales as one archive when `shopware.translation.archive_manifest_url` is set.
The translations repository publishes the manifest of its latest archive at `https://github.com/shopware/translations/releases/latest/download/manifest.json`.

```yaml
shopware:
    translation:
        archive_manifest_url: 'https://github.com/shopware/translations/releases/latest/download/manifest.json'
```

When the archive cannot be used, both commands download every file of each locale as before.
`translation:install --all` also downloads every file when the archive is older than the translation metadata.
Decorators of `AbstractTranslationLoader::download()` are not called for the locales that come from the archive.

### Sitemaps skip inactive sales channels and `sitemap:generate` continues after a failure

The scheduled sitemap task and `bin/console sitemap:generate` no longer generate sitemaps for inactive sales channels.
`sitemap:generate` now continues with the other sales channels and languages when the generation of one fails, prints the error and exits with a failure code at the end.
A sitemap generation that is locked by another process is still reported without failing the command.

### Readiness checks isolate their virtual requests

Pre-rollout system checks now reset services between virtual Administration and Storefront requests, including redirects and failed requests.
This prevents theme and Twig context from leaking between probes and failed probes from leaving a PHP session open for the next check.

### FTP sources for media upload by URL are accepted again

`POST /api/_action/media/{mediaId}/upload` and `POST /api/_action/media/upload_by_url` accept `ftp://` URLs again, which were rejected since 6.7.13.1.
All connections of the download go to the checked address, so `shopware.media.enable_url_validation` and `shopware.media.url_upload_max_size` apply to FTP as they do to HTTP.
FTP transfers credentials unencrypted, so HTTPS remains the recommended source.
The accepted schemes are configured with `shopware.media.allowed_protocols`, which defaults to `['http', 'https', 'ftp']`.

### Storefront readiness checks skip pages restricted by extensions

The `ProductDetailReadiness` and `ProductListingReadiness` system checks only probe product and listing pages an anonymous visitor can see.
Pages that extensions such as Dynamic Access restrict by rules no longer fail `bin/console system:check --context=pre_rollout`.
If a sales channel has no visible page, the check reports `SKIPPED`.
A sales channel whose domain cannot be resolved is now reported as its own failure, and the other sales channels are still checked.

### Shop ID changes require a verified `APP_URL`

The shop ID change strategies `move-shop-permanently` and `reinstall-apps` now verify that the new `APP_URL` reaches this installation, and leave the shop ID unchanged when it fails.
The shop must be able to reach itself under `APP_URL`, including `/api/app-system/shop/verify` when it sits behind HTTP authentication or an IP allowlist.
The error code `FRAMEWORK__APP_URL_FAILED_VERIFICATION` (HTTP 502) means the verification request did not reach this installation; `FRAMEWORK__APP_URL_VERIFICATION_UNAVAILABLE` (HTTP 503) means it failed temporarily, for example on a timeout or rate limit, and can be retried.
Run `bin/console app:url:verify` to check the configuration.

The verification stores its token in the `cache.app_url_verification` cache pool, which uses `cache.app` by default. With several app servers, this pool must be shared between them, for example on Redis.

`bin/console system:check` and the `recurrent` system health check now include an `AppUrlVerification` check.

### Elasticsearch errors no longer fail `system:update:finish`

`system:update:finish` no longer fails when the Elasticsearch mapping update or the scheduling of a reindex fails.
The error is logged on the `elasticsearch` channel, and the update continues.
`SHOPWARE_ES_THROW_EXCEPTION` no longer affects the system update.
`bin/console es:mapping:update` still fails on a mapping error when `SHOPWARE_ES_THROW_EXCEPTION` is enabled.

When the mapping update hits a field type conflict, the entity is scheduled for a reindex, and the system update dispatches it.
If the reindex cannot be scheduled, it is retried on the next system update.
Entities that are no longer registered, for example because their plugin was uninstalled, are dropped from the scheduled reindex.

### Elasticsearch reindex is limited to the affected entities

The reindex that `system:update:finish` dispatches after a field type conflict now rebuilds only the indices of the affected entities.
The other indices stay as they are.

`bin/console es:index --only=<entities>` now creates new indices only for the given entities.
It no longer leaves an empty index for every other entity, and it keeps the pending alias switches of other entities.

### Configurable last-modified version strategy for theme assets

The `FlysystemLastModifiedVersionStrategy` used for theme assets can now be disabled per-shop in `config/packages/shopware.yaml`.
When disabled, theme asset URLs use an empty version strategy instead of fetching the last-modified timestamp from the filesystem on every request, eliminating the associated cache lookups.

This is safe to disable whenever the default `SeedingThemePathBuilder` is active, because the seed already rotates on every theme compilation and serves as the cache-invalidation mechanism.
It is particularly useful for shops with a remote theme filesystem (S3, GCS, or similar) where last-modified lookups involve additional latency.

```yaml
shopware:
  filesystem:
    theme:
      use_last_modified_version_strategy: false
```

The option defaults to `true`, preserving the existing behavior for all existing installations.

### Elasticsearch searches use at most 10 words of a search term

Searches over Elasticsearch or OpenSearch now use only the first 10 distinct words of a search term, because longer terms made OpenSearch reject the query with `too_many_nested_clauses`.
Punctuation and one-letter words do not count.
Change the limit with `elasticsearch.search.term_max_words`:

```yaml
elasticsearch:
    search:
        term_max_words: 10
```

Raise it only when your cluster allows more clauses through `indices.query.bool.max_clause_count`, and lower it when searches with fewer words still fail.

# 6.7.16.2

## Critical Fixes

### Shopware can be installed with Composer again

Twig 3.31.1 fixes security issues in the Twig sandbox, and Composer now refuses to install older Twig versions. Together with the Twig version cap in `shopware/conflicts` 0.6.3, no installable Twig version was left, so installing or updating Shopware 6.7.15.0 to 6.7.16.1 with Composer failed.

Shopware now requires `shopware/conflicts` 0.6.4 and `twig/twig` ^3.31.1, so it can be installed and updated again.

# 6.7.16.1

## Security Fixes

### Improved API access protection

Fixed an API access-control vulnerability that could expose protected data.
API responses and Store API searches now consistently respect field visibility restrictions.
Validation errors with code `FRAMEWORK__ACCESSOR_NOT_ALLOWED` now use HTTP status 400 instead of 500.
Entity aggregations in the Admin API and in app scripts now also require the read privilege of the aggregated entity.

Association visibility is checked against the API scope of the caller.
This applies to Admin API and Store API requests, as well as app scripts using `services.repository` or `services.store`.
In 6.7, associations in the `associations` parameter that are not visible in that scope are ignored, including their nested criteria.
Selections in the `fields` parameter that traverse a non-visible association are also ignored; valid selections and fields added by server code are preserved.
If no field selections remain, the normal read behavior applies, with API response visibility still enforced.
With debug mode enabled, these requests emit a deprecation notice identifying the ignored association or field selection.
Starting with 6.8, these requests fail with HTTP 400 and `FRAMEWORK__ACCESSOR_NOT_ALLOWED`; remove non-visible associations and field selections that traverse them from requests and app scripts before upgrading.
Filters, sorting and aggregations retain their existing validation.
App permissions do not grant additional access to protected associations through `services.store`.

### ExtensionAPI repository operations no longer expose Administration access tokens

Fixed an ExtensionAPI vulnerability that could expose the signed-in Administration user's access token to an app.
The `save`, `saveAll`, and `delete` repository operations no longer return raw HTTP responses.
Apps should await completion of these operations to detect success.

### Clone overwrites enforce field protection and association permissions

The Admin API clone action and `CloneBehavior` validate explicit root, nested association, translation and extension overwrites using the caller's field write protection and create/update permissions.
Association overwrites remain supported, including partial payloads and `null` values that suppress copying.
Copied source values retain their existing clone behavior without requiring additional association write privileges.
Creating the root clone still requires create permission; updating an existing associated entity requires its update permission, while creating a new associated entity requires its create permission.

### Recovery associations removed

Remove criteria using the `user.recoveryUser` or `customer.recoveryCustomer` associations, which were removed in a security update.
`UserEntity::getRecoveryUser()`, `UserEntity::setRecoveryUser()`, `CustomerEntity::getRecoveryCustomer()`, and `CustomerEntity::setRecoveryCustomer()` are deprecated and will be removed in 6.8.
The outgoing `user_recovery.user` and `customer_recovery.customer` associations remain available.

### Extension XML files are parsed without resolving document types

App manifests, plugin `config.xml` files, custom entity, admin UI, flow, CMS and custom field XML files are now read through `Shopware\Core\Framework\Util\XmlParser`.
It rejects any document type declaration before libxml can load an external DTD or entity.
Previously the DTD was resolved before the document type was rejected, so an administrator who may upload extensions could read local files through a crafted manifest (XML external entity injection).

Empty, missing or malformed extension XML files now fail with a `UtilException` (`UTIL__XML_PARSING_FAILED`, HTTP 400) instead of Symfony's `InvalidArgumentException`.
The error messages are unchanged.
The PHPStan rule `NoXmlUtilsParsingRule` in the core rule set reports direct calls to `XmlUtils::parse()` and `XmlUtils::loadFile()` outside tests.
Use `XmlParser` for XML that may come from an extension.
`XmlParser` is public API, so extensions that parse XML from an untrusted source should use it instead of `XmlUtils` as well.

### Twig templates only read the request context

Twig templates can no longer call methods that change the request context or the request, such as setters.
Reading them stays possible, for example `context.languageId`, and so does adding an extension with `addExtension()` or `addArrayExtension()`.
Such a call fails with the error code `FRAMEWORK__TWIG_METHOD_CALL_NOT_ALLOWED`; make the change in PHP instead, for example in an event subscriber.

### App Script services use a separate context for each call

The `repository` and `writer` App Script services now use their own context for every call.
Context changes made during one call no longer carry over to later calls.

### Aggregation identifiers and JSON paths reject comment and quote characters

Aggregation names and range aggregation keys containing a single or double quote, the `--`, `/*`, or `*/` SQL comment markers, a backslash, or a semicolon are now rejected with a `FRAMEWORK__INVALID_AGGREGATION_QUERY` (HTTP 400), in addition to the previously rejected backtick, question mark, colon, and control characters.
JSON field access paths used in filters, sortings, and aggregations now reject the `/*` and `*/` SQL comment markers and control characters.
From 6.8.0.0 this fails as a `FRAMEWORK__DBAL_INVALID_IDENTIFIER` (HTTP 400); on 6.7 the same input is rejected with an `InvalidArgumentException` (HTTP 500).
Either way the request is blocked and no data is returned.
These characters could desynchronise PDO placeholder parsing from the database server under emulated prepares on PHP 8.2 and 8.3 leading to SQL Injection.

### Store API criteria field paths are resolved per path segment

Field paths in Store API criteria (filters, sortings, and aggregations) are resolved per path segment.
A path that uses `extensions` as a whole segment keeps working;
a segment that only contains the text `extensions` is treated literally and rejected when it is not a real field.
Integrations that use valid field paths are unaffected.

### Content Security Policy for Storefront documents

Storefront document responses now send a `Content-Security-Policy` header that blocks scripts, embedded documents, base URL changes and form submissions. Custom HTML document templates must work without these capabilities; styles and images remain permitted. Admin API and Store API responses retain their existing CSP.

The Storefront document policy can be overridden through the container parameter `shopware.security.private_media_csp` in `config/services.yaml`.

### HTML files are no longer accepted as public media

`html` was removed from the default `shopware.filesystem.allowed_extensions`. Public media is served from the shop's own domain, so an uploaded HTML file ran its scripts in the same origin as the Administration and could read the session of an administrator who opened it.

HTML files are still accepted as private media, for example for accessible HTML documents. Uploads of HTML files to public media now fail with `CONTENT__MEDIA_FILE_TYPE_NOT_SUPPORTED`. HTML files that were uploaded to public media before this change are still served. Review them and delete the ones you do not need.

S3 and other object storages serve a file with the content type stored at upload time, not with the type of its extension. Uploads whose content is HTML, XHTML, SVG or another XML type are therefore rejected with `CONTENT__MEDIA_INVALID_FILE` unless the file extension belongs to that type. This applies to the regular and the presigned upload flow. For example, an HTML document uploaded as `.jpg` or an SVG uploaded as `.png` is no longer accepted.

If your shop needs HTML files as public media, add `html` to `shopware.filesystem.allowed_extensions` in your own configuration and serve these files from a separate domain or with a `Content-Security-Policy: sandbox` header.

### Media visibility is immutable

The `private` field of media can now only be set when creating the media entity.
Updates that change its value are rejected because toggling the flag does not move the actual file or its thumbnails between the public and private filesystems.
Set the intended visibility during creation.
Updates that resend the existing value remain supported.

The DAL `Immutable` flag now correctly rejects changes to falsy values such as `false`, `0`, and an empty string.

### Media paths and file names are validated on API writes

Admin API and Sync API writes can no longer set `media.path` or `media_thumbnail.path` to a relative path or reset it to `null`.
These writes are rejected with `400` and `CONTENT__MEDIA_ILLEGAL_PATH`.
External media keep working with an absolute `http` or `https` URL.
The external media link action and the creation of external thumbnails reject URLs that are not a plain absolute `http` or `https` URL with a host.
`media.fileName` is validated like the file name of an upload and is rejected with `CONTENT__MEDIA_ILLEGAL_FILE_NAME` when it contains characters such as `/` or `\`.
Writing back the unchanged stored path or file name is still accepted.
To store a file in the shop's own storage, use the media upload actions or the presigned upload.

`POST /api/_action/clone/{entity}/{id}` validates `path` and `fileName` of `media` and `path` of `media_thumbnail` in `overwrites`, also inside nested associations and `extensions`.
`path` must be an absolute `http` or `https` URL, and `fileName` follows the rules of an upload file name.
Invalid values are rejected with `400` and `FRAMEWORK__API_INVALID_CLONE_OVERWRITE`.
This media check applies to the Admin API clone action only, not to `EntityRepository::clone()` called from code.

Media with an external URL are no longer attached to mails sent with `mediaIds`, because their stored path was read from the public filesystem.
A warning is logged for each skipped media.

The update does not rewrite values stored before it.
Check `media.path` and `media_thumbnail.path` for relative values that the configured path strategy does not produce, for example values containing `..` or a backslash, or starting with `/`.
Correct such paths before deleting or replacing the affected media, because both act on the stored path.

### User, access key and admin integration writes are restricted

A non-admin may only update or delete their own user and their own access keys through the Admin API.
Writes to other users or their access keys are rejected with `403` and `USER__USER_CHANGE_NOT_ALLOWED`.
A non-admin may no longer update or delete an admin integration; these writes are rejected with `403` and `INTEGRATION__ADMIN_INTEGRATION_CHANGE_NOT_ALLOWED`.
Administrators are unaffected.
The user of an access key can no longer be changed after the key was created, also not by administrators.

### Presigned media upload endpoints now require ACL privileges

`POST /api/_action/media/presign-upload` and `POST /api/_action/media/{mediaId}/finalize-upload` now require the `media:update` privilege.
Preparing an upload without a `mediaId`, which creates a new media entity, additionally requires `media:create`.
Requests with tokens lacking a privilege receive a `403` with `FRAMEWORK__MISSING_PRIVILEGE_ERROR`.
Administration users are not affected: the "Media creator" permission already includes `media:update`.
Integrations and API clients with manually assigned privilege lists must add the respective privilege to their ACL role.
When `finalize-upload` fails for a new media, the media and the uploaded file are only removed if the caller also holds `media:delete`.
Otherwise the media stays without a file.
### Integrations no longer act as the user named in `sw-app-user-id`

A standard integration that sends the `sw-app-user-id` header keeps its own identity.
The header only narrows its permissions to those of the named user.
Writes are no longer attributed to that user: `created_by_id` stays empty and `updated_by_id` keeps its previous value.
Naming an inactive or unknown user is rejected with a `403` and the error code `FRAMEWORK__APP_USER_NOT_FOUND`, and requests of a deactivated app are rejected as well.
An app integration still acts for the named user, except that an inactive user is now treated like a user without the required app privilege.

Routes that act on the signed-in Administration user now require a directly authenticated user and reject every integration, including an app that names a user, with a `403` and the error code `FRAMEWORK__API_EXPECTED_USER`.
To read a user, use `GET /api/user/{id}` with `user:read`.
To change a user, use `PATCH /api/user/{id}` with `user:update`.
That route requires an admin integration or a directly authenticated user, because a non-admin caller may only change its own user.

### App files must be inside the App directory

Shopware now only reads App files that are located inside the App directory.
This applies to the App icon, the icons of payment methods, shipping methods and flow actions, and the scripts of rule conditions.
Files outside of the App directory are treated like a missing file, so the icon is skipped.
CMS blocks whose name leaves the `cms/blocks` directory of the App are rejected, so the App cannot be installed or updated.
Until 6.8, both CMS block errors are still thrown as the deprecated `Shopware\Core\Framework\App\Exception\AppCmsExtensionException`.
With 6.8 they are thrown as `Shopware\Core\Framework\App\AppException`.
Apps that keep their files inside their own directory are not affected.

## Core

### MCP servers run on `mcp/sdk` 0.9 and `symfony/mcp-bundle` 0.15

Shopware now requires `mcp/sdk` 0.9 and `symfony/mcp-bundle` 0.15.
Plugins and bundles that register MCP tools are affected in these points:

* A tool that declares an `outputSchema` has its `structuredContent` validated against it.
  A result that does not match is sent as an error result with `isError: true`.
  Return `new \stdClass()` for an empty object, since `[]` is sent as an array.
* A tool whose `inputSchema` has a `properties` member that is not an object, or a `required` member that is not a list, is rejected when it is registered.
* `#[CompletionProvider]` no longer takes `providerClass`; pass the class to `provider` instead.

The SDK classes for an OAuth proxy, client registration and OIDC discovery were removed, see the [mcp/sdk 0.9.0 changelog](https://github.com/modelcontextprotocol/php-sdk/blob/v0.9.0/CHANGELOG.md).
The MCP endpoints match the `Origin` header of browser clients exactly, including scheme and port.
They accept the origins of `APP_URL` and of every sales channel domain.
A loopback origin, for example the MCP Inspector on `http://localhost:6274`, is accepted only for a shop on a loopback host such as `localhost` or `*.localhost`.
Clients without an `Origin` header, such as CLI clients and desktop apps, are not affected.
Allow further origins with `shopware.mcp.allowed_origins`.
An entry is an exact origin, an origin with `:*` for any port, or `*` for any origin:

```yaml
shopware:
    mcp:
        allowed_origins:
            - 'https://chat.example.com'
            - 'http://localhost:*'
```

The list can also come from an environment variable, for example `allowed_origins: '%env(csv:MCP_ALLOWED_ORIGINS)%'`.
A rejected origin is logged as a warning in the `mcp` channel.

# 6.7.16.0

## Critical Fixes

### Theme configuration updates reach all descendants

Saving a base theme now updates inherited runtime configuration and recompiles assigned descendant themes at every inheritance level.
Child and grandchild themes no longer require a separate save after changing their base theme, and descendant-specific overrides are preserved.
Deactivating or uninstalling a base theme is also blocked while any descendant theme or theme copy is assigned to a sales channel.
The error identifies the affected themes and sales channels; remove or replace those assignments before removing the base theme.

### Content Security Policy for static HTML and SVG assets on Apache

The Apache `.htaccess.dist` template now sends `script-src 'none'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'` for existing `.html` files under `public/media` and `public/thumbnail`, and for SVG files.
Application-rendered HTML and bundled HTML applications retain their existing behavior.
Ensure your deployed `.htaccess` contains the updated Shopware section; installations without the Shopware update markers must merge it manually.
Custom static documents must work without scripts, embedded documents, base URL overrides or form submissions; images and styles remain permitted.

### Sales channel contexts expose the default currency again

`SalesChannelContext::getSalesChannel()->getCurrency()` returns the sales channel's default currency again, including when another currency is selected for the context. This restores the behavior before 6.7.15.0 for extensions that read the default currency. Use `SalesChannelContext::getCurrency()` for the currently selected currency.

### Line item conditions evaluate line items by the data they carry

Since 6.7.14.0, most line item conditions of the Rule Builder evaluated only line items of the type `product`. Custom and credit line items and line items that extensions add to the cart no longer matched them, and a single custom line item could hide shipping methods or block promotions under a negated condition such as "Item with tag / All / Are none of".

The conditions now evaluate a line item by the data it carries instead of by its type, so line items of any type work with the built-in conditions again, with no change needed in extensions.

### "Item with price/list price ratio" no longer matches line items without a list price

Since 6.7.9.0, the Rule Builder condition "Item with price/list price ratio" treated line items without a list price as having a ratio of `0`.
Conditions such as "Is less than 1" therefore also matched every line item without a list price,
so promotions meant for reduced products applied to all products.

Line items without a list price no longer have a ratio, so only the operators "Is not equal to" and "Is empty" match them.
If you used "Is equal to 0" to target line items without a list price, use "Is empty" instead.

## Features

### Digital products can use external file assignment

In the Administration, digital products can be saved without uploaded files when file assignment is handled externally. When editing a product, the option is enabled by default if it has no downloads and disabled if it has downloads.

### System configuration tabs

With the newly added tabs feature, plugin developers can now add another layer of organization to the already existing cards in the system configuration. This allows to group related cards into individual tabs and provide a better overview for merchants when configuring a plugin. The feature is fully optional to use and works with partial usage as well - any cards not added to a tab are automatically gathered in a "General" tab.

**Example usage:**
```xml
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="https://raw.githubusercontent.com/shopware/shopware/trunk/src/Core/System/SystemConfig/Schema/config.xsd">
    <tab>
        <name>product</name>
        <title>Product</title>
        <title lang="de-DE">Produkt</title>

        <card>
            <title>Listing settings</title>
            <title lang="de-DE">Listing-Einstellungen</title>

            <input-field type="bool">
                <name>allowBuyInListing</name>
                <label>Display buy buttons in listings</label>
                <label lang="de-DE">Kaufen-Buttons in Produktlistings anzeigen</label>
            </input-field>
        </card>
    </tab>

    <tab>
        <name>cart</name>
        <title>Cart</title>
        <title lang="de-DE">Warenkorb</title>

        <card>
            <title>Cart settings</title>
            <title lang="de-DE">Warenkorbeinstellungen</title>

            <input-field type="bool">
                <name>allowBuyInCart</name>
                <label>Display buy buttons in cart</label>
                <label lang="de-DE">Kaufen-Buttons im Warenkorb anzeigen</label>
            </input-field>
        </card>
    </tab>
</config>
```

## Core

### Document-type deprecations

Constructing the deprecated document-type definitions, entities and collections, including empty collections, throws when `v6.9.0.0` is active. Their getters and setters emit no deprecation notices. Use `document.typeName` and the document v2 type registry instead of the legacy DAL entities.

### Import/export profile translation construction in major mode

Constructing the deprecated `ImportExportProfileTranslationDefinition`, `ImportExportProfileTranslationEntity` or `ImportExportProfileTranslationCollection`, including an empty collection, now throws when `v6.8.0.0` is active. All remain usable before removal, without per-accessor deprecation notices. Profile label translations are being removed in 6.8; use the profile's technical name instead.

### Invalid price definition exception factory

Use `DataAbstractionLayerException::invalidPriceFieldType()` instead of constructing the deprecated `InvalidPriceFieldTypeException`. The factory preserves the legacy exception in 6.7 and returns `DataAbstractionLayerException` with the same error code and message when `v6.8.0.0` is active.
### Preview three 6.8 behavior changes independently

Set `MEDIA_URL_PATH_ENCODING=1` to test encoded media URL paths, `PROPORTIONAL_CART_TAXES=1` to test proportional tax calculation for percentage prices and split line items, or `DELETE_CART_AFTER_ORDER_CREATION=1` to test the earlier persisted-cart deletion during checkout. Each flag can be enabled without the other 6.8 changes. When `V6_8_0_0=1`, all three activate unless explicitly disabled. The corresponding migration guidance is in `UPGRADE-6.8.md`.

### New `ProductBackInStockEvent` replaces `ProductNoLongerAvailableEvent` for products that become available

The new `Shopware\Core\Content\Product\Events\ProductBackInStockEvent` is dispatched with the ids of products whose `available` flag changed from `false` to `true`, for example after a restock of a closeout product.

`Shopware\Core\Content\Product\Events\ProductNoLongerAvailableEvent` now only contains products whose `available` flag changed from `true` to `false`. If your subscriber reacts to both directions, for example to invalidate caches, subscribe to both events.

### Homepage hreflang links restored for existing `HreflangLoaderParameter` callers

When `HreflangLoaderParameter` is constructed without the `$homepage` argument, `isHomepage()` again detects the homepage from the `frontend.home.page` route name, so homepage hreflang links are generated for these callers. This fallback is deprecated and will be removed in 6.8. If you construct `HreflangLoaderParameter` yourself, pass `$homepage` explicitly.

### Snippets can be provided through the private filesystem

Administration and storefront snippets are now also loaded from the private filesystem (`shopware.filesystem.private`, by default `files/`):

- Administration: `snippets/administration/<source>/<language>.json` (or `<locale>.json`), for example `files/snippets/administration/MyIntegration/de.json`
- Storefront: `snippets/storefront/<source>/<name>.<language>.json` (or `.<locale>.json`, optionally `.base.json`), for example `files/snippets/storefront/MyIntegration/storefront.de.json`

They form the lowest-priority layer, so snippet files shipped by the core, plugins or apps always win. Use them for keys nobody else provides. The source directory becomes the author and technical name of storefront snippets. Files survive updates and deployments and are never cleaned up by Shopware, except for the administration subdirectories it writes itself for themes, which are named after the theme's technical name, so pick a different source name. Run `cache:clear` after adding or changing a file (for administration snippets, invalidating the `admin-snippet` cache tag is enough). The constants live in `Shopware\Core\System\Snippet\Files\FilesystemAdministrationSnippets` and `FilesystemStorefrontSnippets`. `snippet:validate` ignores these files.
### Asset installation on S3-compatible storage

Asset installation now overwrites existing files without deleting their directory first when using `--force` or rebuilding a missing asset manifest. This prevents delayed storage deletions from removing freshly uploaded files. Obsolete files are still removed, and no configuration changes are required.

Deactivating a plugin now removes its asset manifest entry but retains its public files until uninstall. This avoids a pending directory deletion removing files uploaded after reactivation. Uninstall still removes the plugin's public files.

### Product stream builders can migrate without dropping the legacy contract

`AbstractProductStreamBuilder` now implements the deprecated `ProductStreamBuilderInterface` and forwards `buildFilters()` to `enrichCriteria()`. Extensions can therefore migrate their implementations to the abstract class while remaining compatible with code that still consumes the legacy interface.

### Dynamic product groups without usable filters

Cross-selling, category listings and CMS product sliders no longer fail on such a group. An empty group selects all products, like the product export, and a broken one selects none and logs a warning.

### Feature flags can belong to a major version

Feature flags such as `JSON_LD_DATA` and `CACHE_REWORK` now activate automatically when `V6_8_0_0=1` is set. An explicit setting for the individual flag still takes precedence, so `JSON_LD_DATA=0` keeps that feature off. Standalone major flags are recognized by their version-shaped names; the `major` field is only for sub-features and must name a parent version flag. Flags without a parent omit `major` from their metadata and the feature-flag API response. `FEATURE_ALL` now activates every registered feature for any truthy value; use a version flag to test only that major's changes.

### Order age rule condition

The Rule Builder condition `orderDaysSincePlaced` compares the order's `orderDate` with the current date in calendar days. It supports numeric comparison operators and requires a numeric `daysPassed` value, for example `operator: <=` and `daysPassed: 30` to match orders placed within the last 30 days.

Extensions can evaluate `Shopware\Core\Content\Flow\Rule\OrderDaysSincePlacedRule` in a `FlowRuleScope` or a derived scope to apply date limits to existing orders.

### Unlimited DAL searches with next-pages totals

Database-backed DAL searches using `Criteria::TOTAL_COUNT_MODE_NEXT_PAGES` without a limit now return all matching entities after the requested offset and report the exact total, as `TOTAL_COUNT_MODE_EXACT` does.
Previously, these searches returned at most one entity.
Searches with a limit continue to use bounded lookahead totals.

### System activity logging

System activities now produce Monolog records at the `info` level on the `system_activity` channel. By default, records are stored in the `log_entry` database table through the buffered business-event handler. You can also route the channel to a file or another logging destination.

**Logged activities**

| Area | Log messages | Context fields |
| --- | --- | --- |
| Users and integrations | `user:create`, `integration:create` | `entityId` |
| Plugin uploads | `plugin:upload` | `filename`, `pluginName`, `pluginVersion` |
| Plugin lifecycle | `plugin:install`, `plugin:update`, `plugin:enable`, `plugin:disable`, `plugin:uninstall` | `pluginName`, `pluginVersion`; updates also include `previousPluginVersion` |
| App uploads | `app:upload` | `filename`, `appName`, `appVersion` |
| App lifecycle | `app:install`, `app:update`, `app:enable`, `app:disable` | `appName`, `appVersion` |
| App removal | `app:uninstall` | `appId`, `appName`, `appVersion`, `keepUserData` |

Upload metadata comes from the ZIP's `composer.json` for plugins and `manifest.xml` for apps. App updates log the target manifest version; the previous version is not available. App deactivation and removal records follow the existing event timing and are emitted before the operation completes. If an app is already missing, its removal record omits the unavailable name and version.

**Actor information**

Each record includes actor details where available:

| `actorType` | Actor fields |
| --- | --- |
| `user` | `userId`, `username` |
| `integration` | `integrationAccessKey` |
| `system` | No additional identity fields; includes CLI commands and background jobs |

Fields with `null` values are omitted, including plugin upload versions absent from `composer.json`. Passwords and secret access keys are excluded.

**Route activities to a separate file**

Add a handler in `config/packages/monolog.yaml`:

```yaml
monolog:
    handlers:
        system_activity:
            type: rotating_file
            path: '%kernel.logs_dir%/system_activity.log'
            level: info
            max_files: 30
            channels: ['system_activity']
```

To exclude these records from other handlers, add `!system_activity` to their channel filters while preserving existing exclusions.

**Disable database storage for activities**

Keep business-event database logging and remove system activities from its buffered handler:

```yaml
monolog:
    handlers:
        business_event_handler_buffer:
            channels: ['business_events']
```

### Feed sales channels are saved without a currency list again

Sales channels of types other than storefront and headless, such as product comparison, Agentic Commerce and types added by extensions, are no longer rejected with `SYSTEM__NO_GIVEN_DEFAULT_CURRENCY_ID` when their default currency is missing from their currency list, as they were since 6.7.15.0. Storefront and headless sales channels still need their default currency in their currency list.

### Filtered listings show the main variant only if it matches the active filters

Filtered product listings show a variant product's main variant only if it matches all active filters, such as property, price or manufacturer filters. Otherwise, a matching variant is shown. Products configured to display their parent always show the parent.

`core.listing.findBestVariant` now only affects search results. With it enabled, filtered listings show a matching main variant or the parent instead of another matching variant.

Extensions that replace the preview resolution via `LoadPreviewExtension` can read the active post filters from the new `postFilters` property to apply the same rule.

### Feature flags can remove legacy service definitions

Extensions can tag a PHP service definition with `shopware.inactiveFeature` and a `flag` attribute, for example `v6.8.0.0`. The service remains registered while the flag is inactive and is absent from the container once the flag is active. Use this for services that are removed with a major version; `shopware.feature` continues to register services only while their flag is active. Changing `FEATURE_ALL` or a version-shaped major flag in the environment selects a separate container on a fresh kernel boot or explicit reboot when the default build directory is used. If `APP_BUILD_DIR` is configured, provide a different directory for each major mode. Reboot the kernel or restart long-running processes to apply the new mode.

Deprecated service aliases with an announced removal version are removed when that major flag becomes active. Their target services remain available.

### System config schema endpoints now require system config read access

The deprecated endpoint `GET /api/_action/system-config/schema` and its successor `GET /api/_action/system-config/get-schema` now require the existing `system_config:read` privilege. Integrations and API clients that call these endpoints must add this privilege to their ACL role.

### Deprecation of legacy `ConfigurationService` getters

The `getConfiguration()` and `getResolvedConfiguration()` methods of `Shopware\Core\System\SystemConfig\Service\ConfigurationService` are deprecated and will be removed in Shopware 6.8.
Use `getSystemConfigDefinition()` and `getResolvedSystemConfigDefinition()`, respectively.

### Property sorting keeps its default locale

The BC attribute for `PropertyGroupCollection::sortByConfig()` now correctly marks the upcoming `localeCode` parameter as optional, with the default `'en_GB'`. Calls without arguments remain compatible with 6.8. Overrides need to declare the optional parameter when the parent signature changes.

### Array values in static system configuration

`shopware.system_config` entries in `config/packages` now accept arrays, including `[]`. An empty sales-channel value clears an array from the default scope; a more specific sales-channel key still overrides an empty default parent.

### VAT ID constraints of the registration can be modified via `BuildValidationEvent`

`RegisterRoute` now adds the `vatIds` constraints (`NotBlank` for countries with a required VAT ID, `Type` and `CustomerVatIdentification`) before dispatching `framework.validation.customer.create`. Subscribers of this event can now adjust or remove them, for example to make the VAT ID optional for certain business customers. Previously the constraints were added after the event and could not be changed. This matches the existing behaviour of `ChangeCustomerProfileRoute`.

### `JsonField` supports typed properties with additional extension data

`JsonField` accepts the new `allowAdditionalProperties: true` constructor argument. Use it for a JSON field with stable, mapped properties whose types should be validated while extension-owned keys must remain writable:

```php
new JsonField('config', 'config', [new IntField('position', 'position')], allowAdditionalProperties: true);
```

Mapped properties continue through their field serializers; additional properties are retained unchanged.

### Plain text fields are sanitized with HTMLPurifier

`StringField` and `LongTextField` values without the `AllowHtml` flag are now sanitized with HTMLPurifier instead of PHP's `strip_tags()`. A `<` that does not start a tag is kept, so `I <3 Kisses` or `5 < 10` are stored as typed. The text inside removed `<script>` and `<style>` elements is dropped instead of being stored, and HTML entities such as `&lt;` stay verbatim. A `<` directly followed by a letter still starts a tag and is removed.

A value consisting only of markup now sanitizes to an empty string; on a required field the write is rejected with a constraint violation.

Extensions can apply the same behaviour with the new `Shopware\Core\Framework\Util\HtmlSanitizer::stripTags()`.

### Search keeps the text behind a stray `<`

The search tokenizer used `strip_tags()` as well, so a product named `I <3 Kisses` was indexed as `i` and was not found by searching for "kisses". Product names, search terms and every other tokenized field now keep everything a `<` cannot turn into a tag. Run `bin/console dal:refresh:index` to rebuild the search keywords of existing products.

### Dompdf page count placeholder replaced for core and fallback fonts

In PDF document generation, Dompdf falls back to standard 14 built-in AFM fonts (such as `Helvetica`) when external web fonts are unavailable behind a firewall, or when documents are styled with core PDF fonts. Dompdf encodes those fonts using single-byte strings instead of UTF-16BE. `PdfRenderer` now replaces both encodings in the CPDF stream, ensuring `DOMPDF_PAGE_COUNT_PLACEHOLDER` is reliably replaced with the actual total page count regardless of active font encoding or network availability.

### Moved PHP classes retain backwards-compatible aliases

The following classes moved to their canonical Core namespaces. Their previous names remain available as runtime class aliases throughout 6.7 and are removed with 6.8:

| Previous name | Canonical name |
|---|---|
| `Shopware\Administration\Controller\NotificationController` | `Shopware\Core\Framework\Notification\Api\NotificationController` |
| `Shopware\Administration\Notification\NotificationCollection` | `Shopware\Core\Framework\Notification\NotificationCollection` |
| `Shopware\Administration\Notification\NotificationDefinition` | `Shopware\Core\Framework\Notification\NotificationDefinition` |
| `Shopware\Administration\Notification\NotificationEntity` | `Shopware\Core\Framework\Notification\NotificationEntity` |
| `Shopware\Core\Framework\Plugin\Util\AssetService` | `Shopware\Core\Framework\Adapter\Asset\AssetService` |
| `Shopware\Elasticsearch\Product\SearchConfigLoader` | `Shopware\Core\Framework\DataAbstractionLayer\Search\SearchConfigLoader` |

Update imports, type declarations, static references, and service IDs to the canonical names.
The aliases preserve runtime class identity during the transition; they do not create compatibility subclasses.
`NotificationController` remains internal, and `AssetService` becomes internal with 6.8.
Neither should be introduced as a new extension dependency.

### Shared document classes moved to `DocumentV2`

The legacy document classes that document generation v2 keeps moved into `Shopware\Core\Checkout\DocumentV2`. Their previous names remain available as runtime class aliases throughout 6.7 and 6.8 and are removed with 6.9. The previous service IDs remain as deprecated service aliases for the same period.

| Previous name | Canonical name |
|---|---|
| `Shopware\Core\Checkout\Document\DocumentEntity` | `Shopware\Core\Checkout\DocumentV2\DocumentEntity` |
| `Shopware\Core\Checkout\Document\DocumentDefinition` | `Shopware\Core\Checkout\DocumentV2\DocumentDefinition` |
| `Shopware\Core\Checkout\Document\DocumentCollection` | `Shopware\Core\Checkout\DocumentV2\DocumentCollection` |
| `Shopware\Core\Checkout\Document\Aggregate\DocumentBaseConfig\DocumentBaseConfigEntity` | `Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigEntity` |
| `Shopware\Core\Checkout\Document\Aggregate\DocumentBaseConfig\DocumentBaseConfigDefinition` | `Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigDefinition` |
| `Shopware\Core\Checkout\Document\Aggregate\DocumentBaseConfig\DocumentBaseConfigCollection` | `Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigCollection` |
| `Shopware\Core\Checkout\Document\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelEntity` | `Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelEntity` |
| `Shopware\Core\Checkout\Document\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelDefinition` | `Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelDefinition` |
| `Shopware\Core\Checkout\Document\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelCollection` | `Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelCollection` |
| `Shopware\Core\Checkout\Document\Renderer\RenderedDocument` | `Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument` |
| `Shopware\Core\Checkout\Document\SalesChannel\AbstractDocumentRoute` | `Shopware\Core\Checkout\DocumentV2\SalesChannel\AbstractDocumentRoute` |
| `Shopware\Core\Checkout\Document\SalesChannel\DocumentRoute` | `Shopware\Core\Checkout\DocumentV2\SalesChannel\DocumentRoute` |
| `Shopware\Core\Checkout\Document\Service\ReferenceInvoiceLoader` | `Shopware\Core\Checkout\DocumentV2\Service\ReferenceInvoiceLoader` |

Update imports, type declarations, static references, and service IDs to the canonical names. Entity names, repositories, and the `/store-api/document/download` route are unchanged.

A decorator of the route takes effect only when it decorates the canonical service ID. `RenderedDocument::getApiAlias()` keeps returning `shopware_core_checkout_document_renderer_rendered_document` until 6.9.

### Merged document downloads have a speaking file name

Downloading several order documents at once from the order bulk edit delivered one merged PDF named with a 32 character random string, so merchants could not tell their downloads apart in the download folder.

The merged file is now named after its document type and the date of the download, for example `delivery_note_2026-09-10.pdf`. A download that mixes document types is called `documents_<date>.pdf`, and a single document keeps the name it was rendered with. Unlike the random string, that name is no longer unique per download.

### An unset MCP allowlist no longer grants unrestricted MCP access

`user.mcp_allowlist` and `integration.mcp_allowlist` used to mean "everything is allowed" when they were unset, so every existing integration and non-admin user could reach the full MCP capability surface without anyone selecting it. They now mean the opposite: nothing is allowed until capabilities are selected explicitly. Only administrator users still bypass the allowlist; integrations never do.

Existing integrations and non-admin users therefore lose MCP access until an allowlist is granted, in the Administration under Settings > System > Integrations or on the user detail page.

### Order contexts keep the order's own addresses

When an address of an order no longer matches an address of its customer, for example because the customer edited it, `OrderConverter::assembleSalesChannelContext()` now uses the order's own address instead of the customer's default address. This applies to the billing address and to the shipping address of the order's delivery. Orders without a delivery still fall back to the customer's default shipping address. Recalculations, flows and payment handling of that order therefore use the tax state, tax rules, cash rounding and address rules of the address the order was placed with.

In that case, `getActiveBillingAddress()` and `getActiveShippingAddress()` of the order context's customer return the order's address as a `CustomerAddressEntity`. Its ID is the ID of the `order_address`, not of a `customer_address`. Payment handlers and checkout gateway apps that load or update a customer address by this ID have to handle IDs that are not customer address IDs.

The options passed to `AbstractSalesChannelContextFactory::create()` and returned by `BeforeSalesChannelContextAssembledEvent::getOptions()` can now contain `CustomerAddressEntity` objects under the internal keys `SalesChannelContextService::BILLING_ADDRESS` and `SalesChannelContextService::SHIPPING_ADDRESS`. Decorators and listeners that read these options should not assume that every value is a string or an array.

### Sales-channel scoped limits for `system_config` rate limiters

The cart setting "Maximum addable products to cart per minute through API" can be set per sales channel, but only the global value took effect.
Per-sales-channel values now apply, a global value counts per sales channel instead of shop-wide, and cart-add counters restart once on update.
Rate limiters with the `system_config` policy can resolve limits per sales channel when the caller passes the sales channel ID.

To make use of it, you can already pass the sales channel ID to the following class methods:
- `Shopware\Core\Framework\RateLimiter\RateLimiter::ensureAccepted()`
- `Shopware\Core\Framework\RateLimiter\RateLimiterFactory::create()`

The optional parameter will be part of the method signatures with 6.8.

### Order transaction state machine gained a transition

The order transaction state machine now allows transitions from the state "unconfirmed" to "in_progress".
This will allow async payment methods to leave the order transaction in "unconfirmed" after the pay step and transition to "in_progress" in the finalize step.

### Promotion redemptions are recounted faster

Recounting a promotion's redemptions on order placement is faster, through a new index on `order_line_item` and a query that matches promotion line items by `promotion_id` alone.

### Large MCP tool results from extensions are offloaded like core results

MCP tools from plugins and bundles that extend `McpToolResponse` now store results larger than 100 KB in the tool-result cache on the Admin API endpoint, like core tools already did. The response then contains `_meta.resourceUri` instead of the full data, and the model reads the data with `resources/read`. Before, these results were always returned inline. On the Store API endpoint, results stay inline until it has a tool-result resource to read them back.

### The MCP `discovery` tool group is reserved for the core discovery tools

A fresh MCP session advertises the tools in the `discovery` group on every connection. That group is now limited to `shopware-tool-search`, `shopware-toolsets-list` and `shopware-toolset-enable`. A plugin or bundle tool that declares `#[McpToolGroup('discovery')]` is moved to the `other` toolset: it stays callable and can be enabled, but is no longer on the default surface. `bin/console debug:mcp` lists such tools, and the new PHPStan rule `shopware.mcpReservedToolGroup` reports them. To show your tools on the first `tools/list`, give them a group of their own and select it at connect time with `?toolsets=<group>`.

agentic-commerce 1.3.0 and earlier put their UCP tools in `discovery`. Update to agentic-commerce 1.4.0 or later, which pins its own `ucp` toolset on `/ucp/mcp`; with an older version, UCP agents only see the discovery tools on the first `tools/list`.

### `dal:validate` checks attribute entities

`bin/console dal:validate` no longer skips attribute entities. They are held to the same rules as `EntityDefinition` classes, for example that a many-to-one must not cascade deletes, and violations name them by their entity class instead of `AttributeEntityDefinition`, also when another definition's check mentions them. If your CI fails on `dal:validate`, or ignores messages that contain `AttributeEntityDefinition`, run it against your extension before updating.

### `SalesChannelContextRestorer::restoreByOrder()` is deprecated

`SalesChannelContextRestorer::restoreByOrder()` now builds the context with `OrderConverter::assembleSalesChannelContext()` and re-evaluates the rules afterwards, as before. Its contexts therefore match every other order context: they use the customer addresses that match the order's addresses instead of the customer's default addresses, and dispatch `BeforeSalesChannelContextAssembledEvent` and `SalesChannelContextAssembledEvent`. They also keep the order's tax status, except that the re-evaluation still drops tax-free when the order no longer qualifies for it. Like the converter, it now fails with `CHECKOUT__CUSTOMER_ADDRESS_NOT_FOUND` when the order's billing address does not exist.

`restoreByOrder()` and `SalesChannelContextRestorerOrderCriteriaEvent` are deprecated and will be removed in 6.8.0.0. Load the order yourself and pass it to `OrderConverter::assembleSalesChannelContext()` instead.

### Creating a language no longer fails on a drifted Elasticsearch/OpenSearch mapping

Creating a language could return an uncaught `500` when an Elasticsearch/OpenSearch-indexed entity's live index mapping had drifted from its current definition, for example a sales channel created after the last full reindex. `LanguageSubscriber` now catches the same known-unresolvable mapping conflicts `IndexMappingUpdater` already handles elsewhere, schedules the affected entity for a reindex instead of throwing, and only logs unexpected errors. The language is created successfully; the delayed reindex is picked up by the next indexing run or a manual `es:index`.

### MCP servers run on `symfony/mcp-bundle` 0.14

Shopware now requires `symfony/mcp-bundle` 0.14.1, still on `mcp/sdk` 0.8. The extension tags and the registration described for 6.7.15.0 are unchanged.

One behaviour changes for plugins and bundles that register MCP tools, prompts or resources through the `shopware.mcp.*` or `shopware.store_api_mcp.*` tags: a `%` in their metadata, for example in a tool description or schema such as "5%-10%", is now kept as written. Before, the bundle read text between two `%` without whitespace in between as a container parameter placeholder, so the MCP endpoint failed with a "non-existent parameter" error, and a `%%` was shown as a single `%`. Text with a single `%`, or with whitespace between two `%` such as "between 5% and 10%", was not affected. If your plugin wrote `%%` to work around that, remove the workaround, otherwise the description now shows `%%`. App MCP capabilities are read from the app at runtime and are not affected.

### MCP endpoints are rate-limited with a sliding window

`mcp_admin_api` and `mcp_store_api` in `shopware.api.rate_limiter` now use the `sliding_window` policy: 300 requests per minute per OAuth token on `/api/_mcp`, and 120 per minute per sales-channel context and per IP on `/store-api/_mcp`. Before, they used `time_backoff`, which accepts only one request per interval once the first limit is reached and keeps that state for an hour. A busy MCP client therefore got HTTP 429 on almost every call, including the handshake of a new session.

If you override these limits in your configuration, set `policy`, `limit` and `interval` for the new policy. The `reset` and `limits` keys only apply to `time_backoff`.

The additional 10-minute limits of the old configuration (1000 and 600 requests) are gone, so the sustained maximum is now 300 and 120 requests per minute.

### Every Store API route publishes an extension event

All Store API routes in core now publish an extension event, so you can extend a route with a subscriber instead of decorating its abstract route class. Each route has a `<Route>Extension` in the `Extension` namespace of its domain that carries the route's input parameters, for example `Shopware\Core\Content\Product\Extension\ProductListingRouteExtension`:

```php
public static function getSubscribedEvents(): array
{
    return [ProductListingRouteExtension::onPre() => 'addFilter'];
}
```

Use `onPre()` to change input objects such as the `Criteria` in place or to replace the result, `onPost()` to change the result, and `onError()` to provide a fallback. Decorating the abstract route classes keeps working.

### Digital products follow their max. order quantity again

Digital products are no longer limited to one unit per order regardless of `maxPurchase`, as they were since 6.7.14.0. Digital products without a `maxPurchase`, for example created through the API, now fall back to `core.cart.maxQuantity`. Set `maxPurchase` to `1` to keep one unit per order.

### GARAN labels in mails come from the `garanLabels` template variable

The order confirmation mail reads the GARAN label from the new `garanLabels` template variable. The `sw_garan_label_mail` Twig filter is deprecated. A migration updates the template for shops that never edited it.

If you customized the order confirmation mail, replace `nestedItem.productId|sw_garan_label_mail(context)` with `garanLabels[nestedItem.productId] ?? null`, and `lineItem.productId|sw_garan_label_mail(context)` with `garanLabels[lineItem.productId] ?? null` in the plain text version. `garanLabels` is passed to every mail template that references it and has an `order` in its data.

### Order line items keep the GARAN label they were ordered with

When an order is placed, its product line items now store the GARAN label values in `payload.garanLabel`. The storefront shows the label the order was placed with. Editing an order keeps the stored values; products added while editing get their current label. Cart line items and order line items from before this change have no `garanLabel` key and show the product's current label.

Headless frontends can read the stored values from the order line item's payload instead of `/store-api/product/{productId}/garan-label`.

### GARAN guarantee terms per product

Product's new fields for the guarantee terms, inherited by variants: `guaranteeTermsMediaId` for a PDF and `guaranteeTermsUrl` for a web page. `guaranteeTermsUrl` only accepts `http://` and `https://` URLs; other values are rejected with the `INVALID_GARAN_GUARANTEE_TERMS_URL` violation.

Each `garanLabels` entry has a new `termsUrl` key: the URL, or the PDF's URL if no URL is set. Mails that reference `garanLabels` attach the PDFs of the products. A migration adds the terms link to the order confirmation mail for shops that never edited it.
If you customized the template, add the link below the GARAN label:

```twig
{% if garanLabel.termsUrl %}<a href="{{ garanLabel.termsUrl }}">Guarantee terms</a>{% endif %}
```

The product detail page links the terms below the GARAN label, in the new block `buy_widget_garan_label_terms_link`.

### Customer login publishes an extension event

`AccountService::loginByCredentials()`, which the login route uses, now publishes `LoginByCredentialsExtension`. Subscribe to `LoginByCredentialsExtension::onPre()` to check the credentials yourself, for example against an external identity provider: assign the context token to `$extension->result` and call `stopPropagation()`.

### Telemetry updates

- Default metrics prefix was changed from `io.opentelemetry.contrib.php.shopware` to `shopware.platform`.
- `http.server.request.duration` now shows client-facing latency without post-response processing.
- `cart.calculation.duration` records failed calculations (added `result=success|failed` label).
- `Telemetry::instrument()` now collects duration metrics also for failed callbacks.
- Added support for lazy labels calculation in `DurationMetric` and `ConfiguredMetric` (see instrumentors for usage examples).
- New methods `Telemetry::isMetricEnabled()` / `Meter::isEnabled()` saying if a metric would be emitted, so expensive calculations may be skipped for disabled metrics.
- Metrics are flushed after all other terminate tasks.

Metrics are still behind the feature flag `TELEMETRY_METRICS`.

### Order recalculation keeps an open payment transaction in sync with the order total

Recalculating an order, for example after editing it in the Administration, now moves the order's primary transaction to the new order total while the customer could still change the order's payment, so in the states of `OrderService::ALLOWED_TRANSACTION_STATES`: `open`, `cancelled`, `reminded`, `failed`, `chargeback` and `unconfirmed`. The transaction keeps its ID and state, and payment extensions reading `order_transaction.amount` of an order that isn't paid yet get the edited total instead of the amount the transaction was created with. Transactions in any other state keep their amount, also when the payment completes while the order is being edited.

`OrderConverter::convertToCart()` now converts the order's transactions too, with the primary transaction first. With the new cart permission `CheckoutPermissions::KEEP_ORDER_TRANSACTION`, the cart processor keeps that transaction and moves it to the cart total instead of creating a new one, and `OrderConverter::convertToOrder()` writes it back as an update of its amount and payment method.

### Product reviews will require an author and a rating

With `v6.8.0.0`, `POST /store-api/product/{productId}/review` rejects a review without `points`, and the `product_review` entity marks `externalUser` and `points` as required and only accepts `points` from 1 to 5, so creating a review through the Admin API, the Sync API or a repository without them fails. The destructive migration step of the 6.8 update fills `product_review.external_user` for existing reviews without an author, with the first name of the review's customer or an empty string, sets `points` to `0` for existing reviews without a rating, and makes both columns `NOT NULL`. `0` points stands for a review without a rating: `product.ratingAverage` already ignores such reviews, like it ignores reviews without `points` today. Integrations, imports and headless frontends that create reviews should send both fields now, and those that read `points` should treat `0` like a missing rating; enable the `v6.8.0.0` feature flag to test it.

### `FloatField` accepts a value range

`FloatField` takes an optional `minValue` and `maxValue`, like `IntField`. A write with a value outside the range fails with a `WriteConstraintViolationException`.

### Shared order restoration for Store API routes

`Shopware\Core\Checkout\Cart\Order\OrderRestorer::restore()` builds the sales channel context and cart of an existing order through `OrderConverter`, so its decorators and the context assembled events keep being invoked; `addRequiredAssociations()` adds the associations the order has to be loaded with. Read-only Store API routes opt in with the route default `_allowOrderRestoration`. For a request with an `orderId`, the restored objects are stored as `sw-effective-sales-channel-context`, `sw-effective-context` and `sw-effective-cart` and injected by the `SalesChannelContext`, `Context`, `Cart` and `Criteria` argument resolvers; the session attributes and `sw-context-token` stay untouched. A failing restoration answers `CHECKOUT__ORDER_RESTORATION_FAILED`.

`AccountEditOrderPageLoader` and `SetPaymentOrderRoute` take `OrderRestorer` instead of `OrderConverter` and `CartService` in their constructors; the restored cart they pass to the checkout gateway now carries the order's deliveries.

### Sorting by `product.price` works with Elasticsearch

The product index now contains `product.price`, so sorting, filtering and aggregating on it work with Elasticsearch. Before, a sorting on `product.price` (e.g. the "Default price" listing sorting) failed with `No mapping found for [price.c_....gross]`.

Run `bin/console es:index` after deploying. Existing documents have no price until they are reindexed.

### Reduced remote thumbnail URL generation overhead

Remote thumbnail URL generation now avoids unnecessary extension dispatching when no listeners are registered. Existing extensions that listen to remote thumbnail URL events continue to work unchanged.

### MCP list change notifications reach sessions on every server

When an app adds, changes or removes MCP tools, prompts or resources, every open MCP session on the Admin API endpoint now receives `notifications/tools/list_changed` (or the prompt or resource variant) after its next request, whichever server it is connected to. Before, only sessions known to the server that processed the app change were notified, because each server kept its own list of sessions.

The list of sessions is gone, together with the `Shopware\Core\Framework\Mcp\Notification\McpSessionRegistry` and `mcp.store_api.session_registry` services and their caches `shopware.mcp.session_registry_cache` and `mcp.store_api.session_registry_cache`. If you overrode them to share the list between servers, remove the override. A shared `framework.lock` is no longer needed for MCP notifications.
### MCP removes many-to-many links through the mapping entity

`shopware-entity-delete` now accepts mapping entities such as `product_category`, so an MCP client can remove a product from a category, or a property option from a product, without deleting either side. `ids` is then a list of objects that name every key field, for example `[{"productId": "…", "categoryId": "…"}]`. `shopware-entity-schema` reports the `mappingEntity` of each many-to-many association. Deleting rows that don't exist is now reported: as an error when none of them existed, and in `_meta.notFound` when only some did.
### Stored MCP tool results are removed after 24 hours

MCP tool results larger than 100 KB are stored in `mcp_tool_result_cache` and read back by the client with `resources/read`. Until now they were only removed when the client ended its session with `DELETE /api/_mcp` or `DELETE /store-api/_mcp`, so results of clients that never sent it stayed in the database. The new hourly scheduled task `mcp_tool_result_cache.cleanup` removes results older than 24 hours.

Stored results can contain customer and order data. To keep them shorter, set `shopware.mcp.tool_result_cache_ttl` (in seconds, at least 60). The cleanup only runs where scheduled tasks are consumed, see [Scheduled tasks](https://developer.shopware.com/docs/guides/hosting/infrastructure/scheduled-task.html).

### Mail sent and mail error events carry the mail context

`MailSentEvent` and `MailErrorEvent` now expose the data a mail was sent with, so subscribers can tell which template, event and sales channel a mail belongs to:

- `MailSentEvent`: `getData()` (the mail data, e.g. `templateId`), `getTemplateData()`, `getMessage()`, `getEventName()`, `getTemplateId()` and `getSalesChannelId()`
- `MailErrorEvent`: `getData()`, `getMail()` (the mail as far as it was built, `null` if the error happened earlier), `getEventName()`, `getTemplateId()` and `getSalesChannelId()`

### Extensions can add their own spatial media types

A media type that implements `Shopware\Core\Content\Media\MediaType\SpatialMediaTypeInterface` is shown by the spatial viewer instead of as a picture. `MediaEntity::isSpatial()` checks for it in PHP and in Twig, while `MediaEntity::isSpatialObject()` still matches GLB files only. `SpatialObjectType` implements the interface.

Both are experimental and become stable with 6.8.0.

### GLB uploads with external references are rejected

GLB files are now validated on upload. A file is rejected with `CONTENT__MEDIA_INVALID_FILE` if it is not a valid binary glTF 2.0 container or if the `uri` of a buffer or image points to something other than an embedded `data:` URI. Self-contained models, which keep their buffers and textures in the binary chunk, are not affected and URLs in other fields such as `extras` or `asset.copyright` are still allowed.
### `ProductCartDataContextHashEvent` for state that product cart data depends on

The data context hash of the cart products only covers the sales channel context and the tax rules.
The cart reloads product data only when this hash changes, so extensions whose product data or prices depend on other state get stale cart data.
Listeners can add parts to this event to include additional state in the hash for every state outside the sales channel context to force a reload of product data when that state changes.

### Apps without permissions can't declare required privileges for MCP tools

An app's MCP tool may only list `<required-privileges>` in `mcp.xml` that the app declares in the `<permissions>` of its manifest, because the tool's script runs with the app's integration role. Apps without a `<permissions>` block skipped this check, although they have no privileges at all. They are now checked like every other app, so such an app fails to install or update with the message naming the missing permission. Add the permissions to the manifest, or remove the required privileges from the tool.

### `AssertValuesTrait` deprecated in favour of `ArrayValues`

The test helper trait `\Shopware\Core\Framework\Test\Api\Serializer\AssertValuesTrait` is deprecated and will be removed in 6.8. Its `assertValues()` method now triggers a deprecation, and throws when the `v6.8.0.0` flag is active. Extension tests that use the trait should call `\Shopware\Core\Test\Assert\ArrayValues::assertValues($expected, $actual)` instead; the comparison is unchanged.

### `PromotionItemBuilder::buildPlaceholderItem()` is deprecated

`PromotionItemBuilder::buildPlaceholderItem()` is deprecated and will be removed in 6.8.0.0, because `PromotionLineItemFactory::create()` builds the same promotion placeholder line item.
Create the placeholder through the `LineItemFactoryRegistry` with the `promotion` type instead, as the Storefront and the order recalculation now do:

```php
$lineItem = $lineItemFactoryRegistry->create([
    'type' => LineItem::PROMOTION_LINE_ITEM_TYPE,
    'referencedId' => $code,
], $salesChannelContext);
```

### Public constant for the MCP connect-URL toolset selection

`McpToolsetRegistry::QUERY_PARAMETER` now names the `toolsets` query parameter that selects toolsets in the MCP connect URL, on `/api/_mcp` and `/store-api/_mcp`. The parameter exists since 6.7.15.0, the constant since 6.7.16.0. Code that also supports 6.7.15 detects the parameter with `\defined(McpToolsetRegistry::class . '::ALL_TOOLSETS')` and uses the literal `'toolsets'`. Do not probe the internal `McpRequestedToolsetResolver` class, which can be renamed without notice.

`shopware-toolsets-list` now reports the toolsets selected in the connect URL as enabled. A tool group named `all` now belongs to the `other` toolset, because `?toolsets=all` selects every toolset. `McpToolsetRegistry::advertisedTools()` resolves `all` the same way as `advertisedToolsForNames()`.

## API

### MCP tool results carry `structuredContent` and `isError`

Tool calls on `/api/_mcp` and `/store-api/_mcp` now return the result data as `structuredContent` next to the existing text block, so clients can read it without parsing JSON out of the text. Clients that negotiate a protocol revision before 2025-06-18 get no `structuredContent`, because that revision introduced it. A failed call sets `isError: true` and puts a stable code in `structuredContent.error.code`, for example `missing_privilege`, `invalid_arguments` or `tool_error`. The error envelope in the text block gains the same `code` key. Every result also carries `_meta["shopware/generatedAt"]`.

The text block is unchanged, so clients that parse `{"success": ..., "data": ...}` keep working. Plugin tools that extend `McpToolResponse` get the new fields without any change. Tools can pass a stable code as the second argument of `McpToolResponse::error()`.

With the `v6.8.0.0` feature flag, the first text block holds the plain data or the error message instead of the `success` envelope, followed by the summary and the metadata (`{"_meta": …}`) as blocks of their own. See `UPGRADE-6.8.md` for how to switch a client.

### Large MCP tool results are linked with `resource_link` and work without a session

A tool result larger than 100 KB is stored and linked instead of returned inline. The link is now a signed pointer for the caller: the integration or user on `/api/_mcp`, the sales channel and `sw-context-token` on `/store-api/_mcp`. It expires after an hour and can be read on any later request of the same caller, with or without an MCP session. Another caller gets "not found".

The result keeps `_meta.resourceUri` in the text block and adds `_meta.expiresAt`. Clients on protocol 2025-06-18 or later also get the link as a `resource_link` content block. The Store API endpoint can now read these results with `resources/read`; before, its links could not be resolved. Store API clients have to send the same `sw-context-token` on the read. A Store API call without `sw-context-token` gets its result inline, because the token minted for that one request could never read it back.

### Parents without an available variant are not found

`/store-api/product/{productId}` now responds with HTTP 404, like for an inactive product, when the requested product is a parent and none of its variants can be shown: all variants are inactive or not visible in the sales channel, or they are out-of-stock closeouts while `core.listing.hideCloseoutProductsWhenOutOfStock` is active. Previously the parent was returned as a product without a buyable variant, so the storefront rendered a detail page that could not be ordered from.

For the same reason, `/store-api/product/{productId}/cross-selling` no longer returns such a parent in a cross-selling with manually assigned products.

### Generated document number in the V2 creation response

The `POST /api/_action/order/document-v2/create` response now includes `documentNumber`, allowing clients to compare the assigned number with a previously displayed preview.

### HTML in customer name and address fields is rejected with a dedicated violation

Registration and address routes now reject HTML in `firstName`, `lastName`, `title`, `company`, `department`, `street`, `additionalAddressLine1`, `additionalAddressLine2` and `city` with the violation code `VIOLATION::CONTAINS_HTML_ERROR` and a source pointer to the offending field. Previously such input was emptied while being sanitized and then surfaced as a generic error that the storefront could not attach to a field, so a first name like `<John` failed registration with "Something went wrong".

Input that only looks like markup, for example `I <3 you` or `5 > 3`, still passes. The check is available as the reusable constraint `Shopware\Core\Framework\Validation\Constraint\NoHtml` for your own validation definitions.

### A required birthday is enforced by the Store API

When `core.loginRegistration.birthdayFieldRequired` is active, `POST /store-api/account/register` and `POST /store-api/account/change-profile` now reject a request without `birthdayDay`, `birthdayMonth` or `birthdayYear` with a `VIOLATION::IS_BLANK_ERROR` on the missing field. Previously the customer was saved without a birthday. Headless frontends must send the birthday when the setting is active.

### Store API OpenAPI schema matches the actual responses

The Store API OpenAPI schema was corrected where it contradicted the real responses; the responses themselves are unchanged. If you generate types or validate responses from the schema, regenerate them. Notable changes:

- `aggregations`, `Cart.errors`, `paymentChangeable`, `validationData` and `OrderLineItem.translated` allow an empty array; order price `calculatedTaxes`/`taxRules` and `CmsSlot.fieldConfig` are arrays.
- `OrderLineItem.payload` can be an empty array; its `options` are `{ group, option }` pairs, its dates use the storage format `Y-m-d H:i:s.v`, and its ID lists can be `null`. `PropertyGroupOption` no longer declares `option` or requires `group`.
- `Country.addressFormat` and `currentFilters.navigationId` are no longer required, and `redirectUrl` can be `null`.
- `POST /product/{productId}/review` and `GET /breadcrumb/{id}` document their `204` responses.

### Store API reads every field of the compressed `_criteria` parameter

On every Store API `GET` route, `_criteria` is now a compressed form of the query string. A `GET` request with `_criteria` reads the same fields as the `POST` request with that body, for example `limit`, `includes`, `slots`, `depth` or `options`. Before, many routes ignored these fields inside `_criteria`. Fields that a route reads from the `POST` body only, such as the listing filter flags, are still not read.

If you send `_criteria`, note:

- A field in `_criteria` wins over a query parameter of the same name. Other query parameters are applied next to it, also on the Admin API.
- Values are read as strings, as in a query string, also by listing filters of extensions. `null` counts as not sent.
- The `sw-include-search-info` header is respected together with `_criteria`.
- An invalid `_criteria` value is answered with `400` on every Store API `GET` route.

On the Store API, `includes` and `excludes` that are not an array are answered with `400` instead of `500`.

The OpenAPI schema declares `_criteria` on more `GET` operations and no longer marks `search` of `searchSuggestGet`, `ids[]` of `readMediaGet` and `options[]` of `searchProductVariantIdsGet` as required.
### Store API schema describes line item payloads per type

The Store API schema no longer restricts the line item `type` to the core values, because extensions add their own types such as `customized-products` or `subscriptionDiscount`. `payload` is an open object whose keys depend on `type`. The new `ProductLineItemPayload` and `PromotionLineItemPayload` schemas describe the payloads of `product` and `promotion` line items, and `LineItem` and `OrderLineItem` apply them through `if`/`then` conditions on `type`. Both mark every key core always writes as required, except `productType` and `composition`. An order keeps the payload of the version that placed it, so orders from older versions can lack keys added since. The cart `LineItem.payload` no longer references `ProductJsonApi`. That schema was removed, along with the JSON:API resource and relationship schemas that only it used.

Show a line item whose `type` you don't know from its common fields, such as `label`, `quantity` and the price, and ignore its `payload`. If you generate types from the schema, cast `payload` to `ProductLineItemPayload` or `PromotionLineItemPayload` after checking `type`. Extensions that add a line item type can describe its payload the same way by adding an `if`/`then` entry to `allOf` of `LineItem` and `OrderLineItem` in their own Store API schema files. Keys an extension adds to a core payload go into the `properties` of `ProductLineItemPayload` or `PromotionLineItemPayload` in those files. Undeclared keys aren't part of the schema, so generated types don't contain them.

### Store API resolves the context from the storefront session on request

A Store API request that sends the storefront session cookie together with `sw-access-key` and the new header `sw-context-source: session` is resolved with the context token held in that session, so a client embedded in a storefront page shares the shopper's cart and login without managing a token. Login, registration, logout and password changes made this way are written back into the session.

The session is resumed, never created, so this only works alongside a storefront. When it cannot be used the request fails with `FRAMEWORK__ROUTING_SESSION_CONTEXT_NOT_RESOLVABLE` (HTTP 400) instead of falling back to a new context, for example without a session cookie, when `sw-context-token` is sent alongside, or when the session holds no token for the sales channel. Requests without the header are unaffected. Deployments that widen the default CORS configuration must keep `sw-context-source` out of the allowed headers.

Session-resolved responses carry no `sw-context-token` header. The HTTP cache treats these requests like any other, keyed by the `sw-cache-hash` cookie they share with the storefront page, so a cacheable route can be answered from the cache without the session being resolved. The responses also keep the storefront's HTTP cache cookies current, so the next storefront page reflects a login or cart change made this way.

### Regulation price contains the saving

`regulationPrice` of a calculated price now contains `discount` and `percentage` next to `price`, calculated against the unit price like `listPrice`. `percentage` is negative when the unit price is above the regulation price, so only show a saving when it is greater than `0`.

Store API responses contain the new properties wherever they contain a regulation price: in `calculatedPrice`, `calculatedPrices` and `calculatedCheapestPrice` of products, for example in the product listing, search and detail responses, and in `price` of cart and order line items.

`Shopware\Core\Checkout\Cart\Price\Struct\RegulationPrice` is created with `RegulationPrice::createFromUnitPrice($unitPrice, $regulationPrice)`, which calculates both values. Its constructor becomes private in `v6.8.0`.

### REST API indexing behavior header is honored

The `indexing-behavior` header now supports `use-queue-indexing` and `disable-indexing` on REST API writes, matching the existing Sync API behavior. Requests without this header retain the current synchronous indexing behavior.

### Store API payment, shipping and checkout gateway routes accept an `orderId`

`/store-api/payment-method`, `/store-api/shipping-method` and `/store-api/checkout/gateway` accept an optional `orderId` (query or body). Combined with `onlyAvailable`, they evaluate availability for that order instead of the session: the order's currency, language, customer, addresses and stored rule IDs, without re-evaluating rules. The order must be loadable through `/store-api/order` for the logged-in customer or guest; unknown and foreign orders both answer `CHECKOUT__ORDER_ORDER_NOT_FOUND`. These responses are not cacheable. `POST /store-api/order/payment` validates on the same basis.

### New Store API route to add the products of an order to the cart

`POST /store-api/checkout/cart/reorder/{orderId}` adds an order's products to the cart, and the `checkout.cart.collect-reorder-line-items` extension lets you add or drop items before they reach the cart

## Administration

### Import/export profile language tooltip deprecated

The snippet key `sw-import-export.profile.addNewProfileTooltipLanguage` was deprecated and will be removed in 6.8.0 without replacement. Profiles can now be created in any content language, so extensions should remove references to this tooltip.

### `sw-empty-state` stays available until 6.9

The removal of the deprecated `sw-empty-state` component was moved from 6.8 to 6.9, so extensions using it keep working with 6.8. Development builds log a deprecation warning once per usage site, including the component path that renders it. Migrate to `mt-empty-state` before 6.9, see `UPGRADE-6.9.md`.

The new ESLint rule `sw-deprecation-rules/no-sw-empty-state-usage` of the Administration extension tooling migrates most usages automatically:

```bash
bin/console administration:check-extensions -- --only=MyPlugin --fix
```

Usages with custom `icon` slot content, markup in the default slot, conditional `icon` or default slot templates or dynamic bindings are only reported and have to be migrated manually.
Check the `TODO Codemod` comment the rule adds above each converted usage.

### Native setup components support defineModel()

`defineModel()` was rejected at build time inside a Shopware `<script setup>` block, so a base component had to declare the prop and the `update:` emit of a `v-model` binding by hand. It is now supported in base components and behaves as in any Vue component — the prop, the emit, the modifiers object and `{ default }` are all Vue's own:

```vue
<script setup lang="ts">
const modelValue = defineModel<string>();

swDefinePublic({ modelValue });
</script>
```

The binding is ordinary base state: private unless listed in `swDefinePublic({ ... })`, and a write to it still emits, from the template, from a parent holding a template ref, and through an override that replaced it.

`defineModel()` stays rejected in an override component, which declares neither props nor emits. Base components can use Vue's conventional binding names, including `const title = defineModel('title')` and `[modelValue, modelModifiers] = defineModel()`.

### [Internal] Native `<sw-block>` names are isolated per component

Native `<sw-block>` blocks are now identified by `componentName + blockName`, matching how TwigJS identifies a `{% block %}`. Previously they matched on the block name alone, so a `<sw-block extends="foo">` or a legacy Twig override of `foo` could apply to a `<sw-block name="foo">` in an unrelated component. Blocks with the same name in different components are now isolated, and a `name` / `extends` pair only resolves against each other within the same component. No action is required from core or plugin developers.

### Custom-field set loader computed properties deprecated

The following Administration components now load custom-field sets through `customFieldDataProviderService`. This replaces their separate loaders with one shared implementation and gives each component cached results by entity, language, and requested limit. Their previous loader computed properties remain available in 6.7 but are deprecated for v6.8.0:

| Component | Deprecated computed properties |
|---|---|
| `sw-category-detail` (categories and landing pages) | `customFieldSetRepository`, `customFieldSetCriteria`, `customFieldSetLandingPageCriteria` |
| `sw-customer-detail-base` | `customFieldSetRepository`, `customFieldSetCriteria` |
| `sw-customer-detail-addresses` | `customFieldSetRepository` |
| `sw-manufacturer-detail` | `customFieldSetRepository`, `customFieldSetCriteria` |
| `sw-order-detail-details` | `customFieldSetRepository`, `customFieldSetCriteria` |
| `sw-sales-channel-detail` | `customFieldRepository` |
| `sw-settings-units-detail` | `customFieldSetRepository`, `customFieldSetCriteria` |
| `sw-bulk-edit-customer`, `sw-bulk-edit-order`, `sw-bulk-edit-product` | `customFieldSetRepository`, `customFieldSetCriteria` |

Extensions that load renderable custom-field sets should use `Shopware.Service('customFieldDataProviderService').getCustomFieldSets(entityName)` instead.

The `repositoryFactory` injection in `sw-customer-detail-base` remains available only for its deprecated `customFieldSetRepository` property and will be removed in 6.8.

### New extension points for the Shopping Experiences layout list

The "Set as default" context menu item in `sw-cms-list` is now wrapped in its own Twig block, in both the grid and the list view:

- `sw_cms_list_listing_list_item_option_set_as_default` (grid view)
- `sw_cms_list_listing_list_data_grid_actions_set_as_default` (list view)

It was previously the only context menu item in either view without a block, so extensions that had to change it were forced to replace the surrounding `sw_cms_list_listing_list_item` or `sw_cms_list_listing_list_data_grid_actions` block completely. That removed every other extension point inside those blocks for all other extensions.

In addition, `sw-cms-list` has a new `isDefaultLayout(page)` method that decides whether a layout is a default layout. It backs the `is-default` property of `sw-cms-list-item`, the label built in `getPageType()`, and the visibility of the delete action in both views, all of which previously repeated the same check inline. Extensions that add their own default layout type can override this single method instead of the template, and their default layout is then marked and protected from deletion like the built-in ones:

```js
Shopware.Component.override('sw-cms-list', {
    methods: {
        isDefaultLayout(page) {
            return this.myDefaultLayoutId === page.id || this.$super('isDefaultLayout', page);
        },
    },
});
```

Together, these two changes remove the need to override the surrounding blocks, so several extensions can add items to the layout context menus at the same time.

### `$tc` stays available until 6.9 and reports its usages

The removal of `$tc()` was moved from 6.8 to 6.9, so extensions using it keep working with 6.8. `$tc()`, the root instance `$tc()`, and `Shopware.Snippet.tc()` are deprecated in favor of `$t()` and `Shopware.Snippet.t()`.

In development builds, the Administration now logs a deprecation once per component and snippet key that is translated with `$tc()`, naming the component and the replacement call. The deprecations use `Shopware.Feature.triggerDeprecationOrThrow()` with the `V6_9_0_0` major flag.

Calls in the vue-i18n 8 argument order `$t(key, plural, namedParameters)` lost their named parameters since the vue-i18n 10 update. They are now converted to `$t(key, namedParameters, plural)` and reported with a deprecation warning. The conversion will be removed in 6.9.

The ESLint rule `sw-core-rules/no-tc-translation` in the Administration extension tooling reports and autofixes both patterns in JavaScript, TypeScript, Vue templates, and bound attributes of Twig templates. `{{ }}` interpolations in `.html.twig` templates are not checked and have to be migrated manually. The locale argument of `$tc(key, plural, locale)` becomes the `locale` option of `$t(key, plural, { locale })`. Calls whose named parameters are no object literal or contain spread or computed keys, e.g. `$t(key, 1, params)` or `$t(key, 1, { ...params })`, are reported without an autofix. Like the other deprecation rules of the extension tooling, it follows `internalApiSeverity`:

```bash
bin/console administration:check-extensions -- --only=MyPlugin --fix
```
### Category and product SEO forms show the recommended meta length

The meta title and meta description fields of the category and product SEO forms show how many characters they contain against the recommended length, and highlight the hint when the recommendation is exceeded.

- Category: 70 characters for the meta title and 150 for the meta description. The `n/255` counter for the stored maximum stays unchanged.
- Product: 56 characters for the meta title and 155 for the meta description, as named in their help texts. Inherited values are counted as well.

Extensions can customize the hints through the new Twig blocks `sw_category_seo_form_meta_title_hint` and `sw_category_seo_form_meta_description_hint` for categories, and `sw_product_seo_form_meta_title_hint` and `sw_product_seo_form_meta_description_hint` for products.

### Admin list and card empty states use `mt-empty-state`

The prominent empty states of the Administration render `mt-empty-state` instead of `sw-empty-state`, plain text or illustration markup. List pages whose empty state means "nothing exists yet" offer their create action in its `button` slot, and the customer group, flow and rule lists hide their listing while the empty state shows, so blocks nested inside those listings no longer render.

The Twig blocks that wrapped the former icon, image or label are now empty anchors, deprecated for removal in v6.8.0; pass a custom icon through the `icon` prop by overriding the surrounding `*_empty_state` block instead. `sw_promotion_v2_individual_codes_behavior_empty_state_actions` fills the `button` slot now, so overrides must switch from `<template #actions>` to `<template #button>`, and the former icon and label classes of these empty states no longer exist. The `assetFilter` computed of these components is deprecated for removal in v6.8.0; use `Shopware.Filter.getByName('asset')` instead.

#### Deprecated Twig blocks and computed properties

These Twig blocks are empty extension anchors now and are removed in v6.8.0:

- `sw-flow-list`: `sw_flow_list_empty_state_icon`
- `sw-mail-header-footer-list`: `sw_mail_header_footer_list_grid_empty_state_icon`
- `sw-mail-template-list`: `sw_mail_template_list_grid_empty_state_icon`
- `sw-order-create-address-modal`: `sw_order_create_address_modal_empty_state_content`
- `sw-order-customer-grid`: `sw_order_customer_grid_empty_state_icon`
- `sw-product-detail-context-prices`: `sw_product_detail_prices_empty_state_image`, `sw_product_detail_prices_price_empty_state_text`, `sw_product_detail_prices_price_empty_state_text_child`, `sw_product_detail_prices_price_empty_state_text_inherited`, `sw_product_detail_prices_price_empty_state_text_link`, `sw_product_detail_prices_price_empty_state_text_not_inherited`, `sw_product_detail_prices_price_empty_state_text_empty`
- `sw-product-detail-cross-selling`: `sw_product_detail_cross_selling_empty_state_actions`, `sw_product_detail_cross_selling_empty_state_icon`, `sw_product_detail_cross_selling_empty_state_content`, `sw_product_detail_cross_selling_empty_state_content_child`, `sw_product_detail_cross_selling_empty_state_content_child_inherited`, `sw_product_detail_cross_selling_empty_state_content_child_inherited_link`, `sw_product_detail_cross_selling_empty_state_content_child_not_inherited`, `sw_product_detail_cross_selling_empty_state_content_empty`
- `sw-promotion-v2-individual-codes-behavior`: `sw_promotion_v2_individual_codes_behavior_empty_state_icon`
- `sw-sales-channel-products-assignment-dynamic-product-groups`: `sw_sales_channel_products_assignment_dynamic_product_groups_listing_empty_icon`
- `sw-settings-listing`: `sw_settings_listing_content_card_view_options_card_empty_state_icon`
- `sw-settings-listing-option-criteria-grid`: `sw_settings_listing_option_criteria_card_empty_state_icon`
- `sw-settings-product-feature-sets-values-card`: `sw_product_feature_set_card_empty_state_image`, `sw_product_feature_set_card_empty_state_label`
- `sw-tax-rule-card`: `sw_tax_rule_card_empty_state_image`, `sw_tax_rule_card_empty_state_label`

The `assetFilter` computed property is removed in v6.8.0 in these components; use `Shopware.Filter.getByName('asset')` instead:

- `sw-cms-layout-assignment-modal`
- `sw-flow-list`
- `sw-mail-header-footer-list`
- `sw-mail-template-list`
- `sw-order-customer-grid`
- `sw-promotion-v2-individual-codes-behavior`
- `sw-sales-channel-products-assignment-dynamic-product-groups`
- `sw-settings-listing`
- `sw-settings-listing-option-criteria-grid`
- `sw-settings-product-feature-sets-values-card`
- `sw-tax-rule-card`

### Main menu group "Catalogues" is now "Products"

The first main menu group is labelled "Products", its product list entry is labelled "Overview", and the matching group in Settings > Users & permissions is labelled "Products" as well. Menu ids and privilege parent keys are unchanged: entries still hook into the `sw-catalogue` menu id, and privileges still use `parent: 'catalogues'`.

The category menu entry moved from position `20` to `25` so that it no longer ties with the reviews entry at `20`. Extension entries in the group that relied on the tie order need an explicit position.

### Permission groups follow the main navigation

The group order in the permissions grid of Settings > Users & permissions follows the main navigation (Products, Orders, Customers, Content, Marketing, Settings) instead of the alphabetical order of the translated labels, with groups of extensions sorted alphabetically after them and "Other" last.

The order is the `parentOrder` computed of `sw-users-permissions-permissions-grid`, and label lookups go through its `parentLabel()` method; both can be overridden to place an extension's group.

### Runtime guards for Administration deprecations

`Shopware.Feature.triggerDeprecationOrThrow(majorFlag, message)` warns about a deprecated Administration API in development builds and throws once the major flag is active, like its PHP counterpart.

The `deprecated` option of components and props now follows the same lifecycle: it used to only warn and now throws in next-major mode. See the [coding guidelines](coding-guidelines/administration/feature-flags-and-deprecations.md#runtime-guards) for usage.
### Order line items are paginated

The line item list on the order detail page shows 10 items per page once an order has more than 10 top-level line items. A pagination with an items-per-page selection appears below the list. Searching or adding a line item returns to the first page.

In `sw-order-line-items-grid`, the `orderLineItems` computed property still returns all line items that match the search. The grid renders the new `paginatedLineItems` computed property, and the pagination lives in the new `sw_order_line_items_grid_pagination` block. Extensions that need the full list keep using `orderLineItems`.

### Order state selects show a status dot

`sw-order-state-select-v2` renders an `mt-select` instead of `sw-single-select`. The field shows the current state as its value with a status dot, and each option shows the status dot of its target state. The dot color comes from the new optional `stateName` prop, which takes the technical name of the current state. Without `stateName`, the field shows no dots and renders the placeholder as the current state in the regular text color, so pass it to get the value and the colors. The `state-select` event and the `sw_order_state_select_v2_field` block are unchanged. Styles that targeted `sw-single-select` elements inside this component no longer apply.

### Native-setup build errors point at the author's source

Errors raised by the native-setup transform now carry the line and column of the offending code in the original `.vue` file and print a code frame, in Vite, Jest and the `valid-shopware-setup` ESLint rule alike. Syntax errors previously reported block-relative Babel coordinates, and marker or reserved-name errors pointed at the start of the file or block.

The transform now also rejects `v-model` on a forwarded override binding inside `<sw-block extends>` content, the same way it rejects `count++` or `count = 1` there. Such a binding arrives read-only through the slot scope, so the write never took effect. Member writes such as `v-model="form.name"` remain allowed; mutate override state from a handler defined in the override setup instead.

### Import the global Shopware object with `shopware:*` modules (experimental)

Administration code and extensions can now import selected APIs from the global `Shopware` object:

```ts
import { createId } from 'shopware:utils';
import { warn } from 'shopware:utils/debug';
import { Criteria } from 'shopware:data';
import swFormFieldMixin from 'shopware:mixins/sw-form-field';
import useSwOrderDetailStore from 'shopware:stores/swOrderDetail';
```

This surface is **experimental** and not covered by the backwards-compatibility promise: the available
specifiers, what each one exports, and their types can change in any release without a deprecation cycle.
It is annotated `@experimental stableVersion:v6.8.0`, and becomes stable public API with Shopware 6.8.
`Shopware.*` access is stable, so code that keeps using the global needs no change.

The `shopware:utils` and `shopware:data` roots provide named exports. Their subpaths provide default
exports, and declared utility namespaces can also provide named exports. Mixins and stores only provide
subpaths for Administration registrations. A store subpath returns a composable that resolves the store
when called.

Existing `Shopware.*` access remains supported. Use `Shopware.Store.get()` and
`Shopware.Mixin.getByName()` for registrations that an extension creates at runtime.

### Use the mixin-replacing composables in extensions (experimental)

The composables that replace Administration mixins, such as `useListing`, `useNotification` and
`useValidation`, are now available to extensions through `Shopware.Composables` and the
`shopware:composables` module:

```ts
import { useListing } from 'shopware:composables';
import useNotification from 'shopware:composables/useNotification';

const { page, limit, total } = useListing({ getList });
```

Call them in `setup()` only. They are annotated `@experimental stableVersion:v6.9.0`, so their names and
signatures can change before Shopware 6.9.

An extension that imports `shopware:composables` requires Shopware 6.7.16.0 or later, so require
`shopware/administration` `>=6.7.16.0` in its `composer.json`. On an older Administration, the import throws
an error that names the required and the installed version. An extension that still supports older versions
keeps using the mixins.

The SFC migration codemod now imports the composables from `shopware:composables`, so a migrated
extension component looks like a migrated Administration one. In an extension, a component that uses
the `cms-element` mixin is skipped, because its `useCmsElementDeprecated` replacement is not published;
migrate it to `useCmsElement` by hand.

### Mail template trigger event is preselected

The trigger event select in the mail template detail sidebars is now preselected with the event of the active flows sending a template of the selected type, if they all use the same event. Preselection requires the `flow:read` privilege.

### `mt-divider` and `mt-help-text` are registered globally

`mt-divider` and `mt-help-text` from the Meteor Component Library are now registered globally and can be used in Administration templates.

### `sw-order-state-select-v2` can render a regular size select

`sw-order-state-select-v2` has a new `small` prop. It defaults to `true`, so existing usages keep the small select. Pass `:small="false"` to render a regular size select, for example in a form next to other fields.
### Result descriptions for entity selects and rule conditions

`sw-entity-single-select` and `sw-entity-multi-select` accept the new props `descriptionProperty`, `descriptionFormatter` and `descriptionFormatterArgs`. They render a description below each search result: the value of `descriptionProperty`, optionally passed through the `Shopware.Filter` named in `descriptionFormatter`, with `descriptionFormatterArgs` as additional arguments. A new `breadcrumb` filter joins a breadcrumb with an optional separator, which defaults to ` / `.

Rule conditions using `RuleConfig::entitySelectField()` can set the same keys in their field config to show a description in the rule builder:

```php
->entitySelectField('categoryIds', CategoryDefinition::ENTITY_NAME, true, [
    'descriptionProperty' => 'breadcrumb',
    'descriptionFormatter' => 'breadcrumb',
]);
```

The "Item in category" condition uses this to show the category breadcrumb again.

### Meteor Component Library updated to 5.8.0

The Administration now uses Meteor Component Library `5.8.0`, Meteor Admin SDK `6.15.0` and Meteor Icon Kit `5.11.0`.
Autofilled form fields are now readable in dark mode.

Check your Administration extensions for these changes:

- The global font settings changed, so some glyphs look different and text renders slightly narrower, for example a single-storey `a` and closed digits.
- `mt-select` centers its content, and small selects (`size="small"`) have a height of 32px. Remove custom paddings that only compensated for the previous alignment.
- The time zone hint of datetime `mt-datepicker` fields is rendered by `mt-field-hint`. Styles targeting `.mt-datepicker__hint-icon` or `.mt-datepicker__hint p` no longer apply; `data-testid="time-zone-hint"` is unchanged.
- The search input of `mt-select` gets the field's `name`, or a generated id, as its `id` and opts out of browser autofill.
- Text-entry fields forward the `autocomplete` attribute to the native input.

### Order quantities of digital products can be set in the Administration

The deliverability card of digital products has a new "Allow multiple units per order" switch. Turn it on to set `minPurchase`, `purchaseSteps` and `maxPurchase`, or off to limit the digital product to one unit per order. Bulk edit no longer hides these fields for digital products.

### Extensions can add items to the product media grid

`sw-product-media-form` has new extension points for showing further items between the product media without replacing the whole grid:

- The computed property `galleryItems` returns the grid items in display order. The grid and its placeholders are built from it.
- The Twig block `sw_product_media_form_grid_item` renders a single grid item, so an override can render its own items and keep `{% parent %}` for the product media.
- The method `moveGalleryItem(item, position)` moves a grid item when it is dragged or marked as cover. Override it together with `galleryItems` when your items share the position space with the product media.

### Snippet set selection for sales channel domains is grouped by language

The snippet set select in the sales channel domain modal now lists all snippet sets, grouped by the languages of the sales channel.
The group of the selected domain language comes first, followed by the groups of the other sales channel languages and one group with all remaining sets.
Within a language group, sets matching a sales channel locale exactly are listed first.
Selecting a language sets the snippet set with the same locale, or the first set of the same language, unless the selected set already belongs to that language.

`sw-sales-channel-detail-domains` renders the select with `sw-grouped-single-select` instead of `sw-entity-single-select` inside the block `sw_sales_channel_detail_domains_input_snippet_set`.
Overrides of that block or of the computed `snippetSetCriteria` need to be adjusted:
the component now loads all snippet sets and locales once in `createdComponent` and builds the options in the computed `snippetSetOptions`.

## Storefront

### Category Twig function removal postponed to 6.9

The deprecated `category_url` and `category_linknewtab` Twig functions remain available throughout 6.8 and will be removed in 6.9.0. Extension and theme developers should migrate to `category.seoUrl` (available on `SalesChannelCategoryEntity`) and `category.shouldOpenInNewTab`. See the [migration instructions](UPGRADE-6.9.md#removed-category_url-and-category_linknewtab-twig-functions).

### Essential characteristics label custom fields with their snippet

Essential characteristics of a product now label a custom field with its `customFields.<name>` snippet, which Shopware creates in every snippet set when the custom field is created. Editing that snippet in Settings > Snippets, or overriding it in a theme's snippet files, changes the label shown in the cart, the off-canvas cart and the checkout. Before, only the label from the custom field's configuration was used and changes to the snippet had no effect.

The snippet is read in the language of the context, so Store API carts and orders recalculated in the Administration are labelled in their own language as well. The label of the custom field's configuration is still used when the snippet is missing, empty, or holds the technical name of the custom field, which is the value Shopware writes for a snippet set whose language had no label when the custom field was created. Shops that changed the label in Settings > Custom fields without updating the snippet now see the snippet value, which still holds the label from the time the custom field was created. Update the snippet to the new label in this case.

### Improved extensibility of buy widget form

Extensibility of the `buy-widget-form.html.twig` template has been improved for extension developers. It is now possible to extend `data-add-to-cart-options` and `data-quantity-selector-options` objects via the respective twig variables `addToCartOptions` and `quantitySelectorOptions`. Additionally, the following new blocks have been added to the quantity selector input group:

- `buy_widget_buy_quantity_input_group_legend`
- `buy_widget_buy_quantity_input_group_button_minus`
- `buy_widget_buy_quantity_input_group_input`
- `buy_widget_buy_quantity_input_group_button_plus`
- `buy_widget_buy_quantity_input_group_unit`

### Legacy theme.json translations keep working and can be migrated with a command

Themes that still define `label` or `helpText` in their `theme.json` show their labels in the theme manager again. On `theme:refresh`, plugin installation and plugin update, Shopware generates the matching administration snippets from those properties into the private filesystem (`snippets/administration/<technicalName>/<locale>.json`, see "Snippets can be provided through the private filesystem") and loads them as the lowest-priority snippet layer, so snippet files shipped by the theme always win. A warning is logged while a theme relies on the generated snippets. Snippet files shipped with the theme are the recommended way to provide these translations. The `labels` and `helpTexts` fields of the `theme` and `theme_translation` entities, which carried the legacy translations, are deprecated and will be removed in 6.8.

The new command `theme:migrate-translations <technicalName>` writes the snippets into `Resources/app/administration/src/snippet/<locale>.json` of the theme and keeps every snippet the theme already maintains there. Use `--strip` to also remove the deprecated properties from the `theme.json`, and `--dry-run` to preview the result.

### Extension component aliases work in the dev server

The unified Storefront component dev server now applies aliases from each extension's `vite.components.config.mts` only to imports from that extension's resource tree. Extensions can use the same alias name for different module paths, including imports between modules under `Resources/app/storefront/src`, in development and production builds.

### Anonymous index components use their directory name

Asset entry names for index components were not resolved correctly to the directory name and still used "index" in their names. Storefront components using an `index.js` or `index.ts` layout are now registered under their directory name, for example `Sw:Comp`. The former `Sw:Comp:index` import-map key is no longer generated, including for existing build manifests. If you used `data-component="Sw:Comp:index"` as a workaround, change it to `data-component="Sw:Comp"`.

### New line item reference price block

A new block `component_line_item_reference_price` has been added to the template `storefront/component/line-item/element/total-price.html.twig`. This allows easier customization of the already existing reference price display for line items without having to override the entire total price value block.

### Display the complete legal guarantee notice at checkout

Cart settings now offer `core.cart.showLegalGuaranteeNoticeInline` to display the complete localized legal guarantee notice below the checkout terms and conditions. The setting is disabled by default and requires `core.cart.showLegalGuaranteeNotice` to be enabled. Themes can customize its placement through the `page_checkout_confirm_legal_guarantee_notice_inline` and `page_checkout_confirm_legal_guarantee_notice_inline_bottom` blocks.

### Unused theme directories are kept for 24 hours after the switch

After a theme recompile, the previously active `public/theme/<hash>` directory was deleted as soon as its files were older than 24 hours. That age is measured from the compilation, not from the moment the sales channel switched to the new directory, so a theme compiled weeks ago was removed by the next cleanup right after the recompile. Pages still served from an HTTP cache or CDN then referenced CSS and JS files that returned 404.

The `theme.delete_files` scheduled task now works in two steps. On the first run after a directory became unused, it marks the directory with a `.retired` file, provided all of its files are older than 24 hours. On a later run, it deletes the directory once that marker is at least 24 hours old. With the daily task interval, an unused directory is therefore removed 24 to 48 hours after the switch, never earlier. A directory that becomes active again, for example via `theme:change --no-compile`, loses the marker and stays. A directory that a queued compilation is still writing has fresh files and is left alone. Directories from before this change are handled the same way.

`theme:compile` and `theme:change` no longer run that cleanup themselves; compiling and cleaning up are separate jobs again. Both commands still accept `--no-cleanup`, but the option is deprecated, has no effect and will be removed in 6.8.0.0. Drop it from deploy scripts.

### Preserve theme assets on S3-compatible storage

Theme compilation now preserves current images and fonts on storage providers that apply deletions asynchronously. Obsolete theme assets are removed only after the replacement files have been uploaded successfully.

### Checkout form data is kept in the session storage

The `CheckoutCustomerStorage` plugin stores the consent checkboxes of the confirm page, terms of service and revocation, together with the customer comment, in the browser's session storage instead of the local storage. They survive the page reloads within a checkout, for example after picking another payment method, but no longer outlive the browsing session they were entered in. The revocation checkbox moves here from `FormPreserverPlugin`, which no longer persists it.

The new `CheckoutCustomerStorageReset` plugin drops that data and is bound via `data-checkout-customer-storage-reset`. It sits on the emptied cart, as both a page and an off-canvas, on the order confirmation page, and on the login page a logout lands on. Themes that replace those templates should keep the attribute, and can add it to any further place that ends a checkout.

### Separate legal guarantee notice

The combined `checkout.confirmTermsTextModalWithGuarantee` snippet was replaced by `checkout.confirmTermsTextModal` for terms and `checkout.confirmLegalGuaranteeNotice` for the separate guarantee notice. Update theme overrides accordingly.

### Storefront session handling moved to Core

`Shopware\Core\Framework\Routing\SessionContextTokenSubscriber` now starts the storefront session, keeps its context token and follows token rotations on login, registration, logout and password changes; `Shopware\Storefront\Framework\Routing\StorefrontSubscriber` no longer handles the session. The `sw-sales-channel-id` session key is no longer written. With `core.systemWideLoginRegistration.isCustomerBoundToSalesChannel` enabled, a password change now updates the sales channel bound session token instead of leaving a revoked one behind.

### Legal guarantee notice on the registration and other privacy notices

`component/privacy-notice.html.twig` now shows the same legal guarantee notice paragraph and modal as the checkout confirmation, whenever `core.cart.showLegalGuaranteeNotice` is enabled and the form requires terms-of-service acceptance (for example the registration form), independent of the `core.loginRegistration.requireDataProtectionCheckbox` setting.

### Reorder resolves its line items from the order

The reorder form no longer posts `lineItems`, so its two hidden input blocks are empty and deprecated; add or drop reorder items with the `checkout.cart.collect-reorder-line-items` extension instead

### Savings percentage is based on the regulation price

When a regulation price (lowest price of the last 30 days) is set, the storefront calculates the savings percentage against it instead of the list price and no longer renders the crossed-out list price, as required by Art. 6a of Directive 98/6/EC (CJEU C-330/23). The sale price styling and the discount badges follow the same reference, so they are only shown while the unit price is below the regulation price, also for products without a list price. Without a regulation price nothing changes.

The snippet `general.listPricePreviously` now reads "Lowest price (last 30 days): %price%" instead of "previously %price%", and "Niedrigster Preis (letzte 30 Tage): %price%" instead of "vorher %price%".

If you override `buy-widget-price`, `block-price`, `price-unit` or `badges`: `isListPrice` is `false` while a regulation price is set, the new `isRegulationPriceSaving` tells whether there is a saving against it, and the regulation price section renders a `list-price-percentage` element.

### Nested GARAN label opens the full label

The nested GARAN label is now a button that shows the full label. On line items it opens a modal loaded from the new route `frontend.product.garan-label` (template `storefront/component/product/garan-label-modal.html.twig`); on the product detail page it expands the full label.

If you override `component_line_item_garan_label`, `buy_widget_garan_label_preview` or `buy_widget_garan_label_full`, take over the new button and link markup.
### The image gallery renders every spatial media type

`cms-element-image-gallery.html.twig` now shows every media for which `isSpatial()` is true in the spatial viewer, and derives the slider options for spatial slides from its own items instead of `page.product.media`, so static galleries get them as well. The AR button and the QR code modal are only rendered for spatial objects.

To pass different options to the viewer, override the new blocks `element_image_gallery_inner_item_spatial_canvas_viewer`, `element_image_gallery_inner_single_spatial_canvas_viewer` and `element_image_gallery_inner_zoom_modal_slider_item_zoom_container_spatial_canvas_viewer`. To build the viewer from something other than a model URL, override `SpatialBaseViewerPlugin::createQuickView()`; returning `null` leaves the canvas empty.

The zoom modal no longer waits for images without a source before it opens.

These additions are experimental and become stable with 6.8.0.

## App system

### App requests keep body and signature across redirects

Shopware now follows a `301` or `302` from an app endpoint without dropping the `POST` method, the request body or the `shopware-shop-signature` header, so the redirect target receives the same signed request.

### SEO URLs for app storefront routes

Apps can give their script-rendered storefront pages SEO URLs by declaring `<seo-url>` and `<entity-seo-url>` elements inside `<storefront>` in `manifest.xml`.

```xml
<storefront>
    <seo-url name="imprint">
        <path>imprint</path>
        <path lang="de-DE">impressum</path>
    </seo-url>
    <entity-seo-url name="blog-detail" entity="ce_blog">
        <default-template>blog/{{ ceBlog.translated.title }}</default-template>
    </entity-seo-url>
</storefront>
```

A `<seo-url>` maps its path to the script hook `storefront-<name>` on every storefront sales channel domain, using the path of the domain's language; the `hook` attribute overrides the hook name. Installing or updating an app fails when one of its paths is already used by a storefront route, another app or an existing SEO URL.

An `<entity-seo-url>` generates one SEO URL per entity. The app needs `read` permission for the entity and for every association its default template uses, otherwise the install or update fails; its own custom entities are covered automatically. A script hook can be claimed by one app only. Its default template is only seeded: merchants adjust it per sales channel in Settings > SEO, where the route is listed as `storefront.app.<appName>.<name>`, and app updates don't overwrite it. Changing the entity of a route resets all of its templates, including sales channel overrides. The template context exposes the entity under its camel-cased name, for example `ceBlog`. The URLs follow entity writes and the indexing behaviour like the core SEO URLs, get rebuilt by `dal:refresh:index`, and are marked as deleted while the app is inactive or after it is uninstalled.

The script receives the entity id as `hook.query.id`. Templates link to such pages with `seoUrl('frontend.script_endpoint', { hook: 'blog-detail', id: entity.id })`; the placeholder is replaced with the SEO path like for products and categories.

Four supporting changes apply to all SEO URLs: query parameters stored in `seo_url.path_info` are merged into the request when the SEO URL is resolved and take precedence over the browser's query string, `seo_url.route_name` now allows 255 characters, updating the SEO URLs of one route no longer marks the SEO URLs of other routes for the same entity as deleted or restores them, and the SEO URLs of an entity follow a changed technical target (`path_info`) without losing merchant-edited paths. Editing a canonical URL via `PATCH /api/_action/seo-url/canonical` now keeps the requested route when several storefront routes serve one entity.

### App translations fall back to the closest language

If an app doesn't provide a translation for the shop's default language, Shopware now uses the closest one the app provides: the main region of the same language (`de-DE` for `de-AT`), then any other region of that language (`en-GB` for `en-US`), then `en-GB`, then the first translation.

This applies to all translated app texts, including flow actions and their configuration fields, Administration modules, custom fields, rule conditions and document types. Installing an app no longer fails when its `flow.xml` has no label in the shop's default language.

### App events are only delivered to the app they are about

The app events `app.installed`, `app.updated`, `app.activated`, `app.deactivated`, `app.deleted`, `app.permissions.updated` and `app.config.changed` are now only delivered to app webhooks. Webhooks created through the Admin API no longer receive them. Apps keep subscribing to them in their manifest, as before.

### App MCP capabilities use generic feature storage

App-declared MCP tools, prompts, and resources are now persisted through the generic app feature storage. Installed apps do not need to change their `mcp.xml`, but their existing MCP tools, prompts, and resources are not migrated. Reinstall or update affected apps after upgrading to re-register them.

The dedicated app MCP DAL aggregates (`app_mcp_tool`, `app_mcp_prompt`, `app_mcp_resource` and their translation tables) and their accessors on `AppEntity` and `LanguageEntity` were experimental and have been removed.

# 6.7.15.0

## Features

### Connect-time toolset selection for the MCP server

MCP toolsets can now be named in the URL an agent connects to, so their tools are advertised on the first `tools/list` instead of after a `shopware-toolset-enable` round trip:

```
https://<shop>/api/_mcp?toolsets=order,media
https://<shop>/api/_mcp?toolsets=all
```

This is for agents that read `tools/list` once per connection. It changes visibility only: the MCP allowlist and the assigned role still decide what may be called, and a connection that passes no parameter behaves as before.

### Browser login for CLI tools and other public OAuth clients

The Admin API now supports the OAuth 2.0 authorization code grant with PKCE for registered public clients such as CLI tools and native apps. Users sign in to the Administration and approve access in the browser. The client receives access and refresh tokens with the approving user's permissions, without storing the user's password or an integration secret.

Shopware ships the `shopware-cli` client. Operators can register their own public clients, see the Hosting & Configuration section.

### Document generation v2 (experimental)

Shopware ships a new, opt-in implementation of order document generation. It replaces the legacy pipeline, which is marked with the `#[ExperimentalReplacement]` attribute, will be deprecated with Shopware 6.8 and removed with Shopware 6.9. Enable it with the `DOCUMENT_GENERATION_REWORK` feature flag. Without the flag, Shopware runs purely on the legacy implementation.

The architecture and all extension points are documented in the [Document (v2) concept guide](https://developer.shopware.com/docs/concepts/commerce/checkout-concept/document/). The coexistence and migration strategy is defined in the [migration ADR](adr/2026-08-05-document-generation-v1-to-v2-migration-strategy.md).

Classes intended to become public API are annotated `@experimental stableVersion:v6.8.0 feature:DOCUMENT_GENERATION_REWORK` and may change in any release. With Shopware 6.8, v2 becomes the default and the annotated surface becomes the stable public API.

#### One document, multiple formats

A document type (invoice, cancellation invoice, delivery note, credit note) can produce several formats in a single generation call: HTML, PDF, ZUGFeRD XML, and PDF with embedded ZUGFeRD XML. All formats of one document are rendered from the same data, share the same document number, and are persisted as separate files. Merchants configure per document type which formats are generated.

ZUGFeRD is no longer a document type of its own. It is a file format of the invoice, cancellation invoice, and credit note types. Mail attachments and the archive download include all generated formats by default, Flow Builder mail actions can select specific formats.

Each generation snapshots the order into a dedicated order version. A document always renders the order state at generation time. Generated files receive unique, readable filenames with configurable per-format infixes. Infixes that would give two formats with the same file extension the same filename are rejected on write with the violation code `DOCUMENT_BASE_CONFIG_DUPLICATE_FILENAME_INFIX`. An empty sales-channel infix inherits the global one, as the prefix and suffix do.

#### Opting in

The flag switches all Shopware-driven surfaces to v2: the order documents section in the Administration, Flow Builder document actions, mail attachments, bulk edit, and the customer-facing download routes. The legacy APIs stay functional in both flag states and remain a public contract until their removal in 6.9. Merchants can switch back at any time.

#### Company information moves to basic information

The company data printed on documents (name, address, tax and bank details, logo) moves to a new "Company information" card in Settings > Basic information. It is configured per sales channel, no longer per document type. Existing values are not migrated. When the card is empty for a sales channel, v2 reads the legacy document settings.

Generation now fails with a clear error when name, street, zip code, city, or country is missing, instead of silently producing an incomplete document. This guarantees valid seller data on every document, including ZUGFeRD invoices.

#### New Admin API routes

The v2 routes are available regardless of the flag state:

- `POST /api/_action/order/document-v2/create`
- `POST /api/_action/order/document-v2/upload`
- `POST /api/_action/order/document-v2/preview`
- `GET /api/_action/order/document-v2/{documentId}/download/{format}`
- `POST /api/_action/order/document-v2/download-archive`
- `GET /api/_action/order/document-v2/available-types`

### New document lifecycle business events

Two new events give extensions a hook into the document lifecycle without polling or fetching the document to discover its type, number, order and file:

- `document.generation.completed` (`Shopware\Core\Checkout\DocumentV2\Event\DocumentGeneratedEvent`) is dispatched when a document is generated or uploaded for an order. It exposes `documentId`, `orderId`, `orderVersionId`, `documentType` and `documentNumber`.
- `document.generation.deleted` (`Shopware\Core\Checkout\DocumentV2\Event\DocumentDeletedEvent`) is dispatched when a document is deleted, for both legacy and Document V2 documents. It exposes `documentId`, `orderId`, `orderVersionId`, `documentNumber` and `deletedAt`.

Both events are selectable as triggers in Flow Builder. `document.generation.completed` fires for both the legacy document pipeline (`Shopware\Core\Checkout\Document\Service\DocumentGenerator::generate()` and `::upload()`) and the Document V2 pipeline (`POST /_action/order/document-v2/create` and `POST /_action/order/document-v2/upload`); `document.generation.deleted` already covers both, since deletion goes through the shared `document` entity regardless of which pipeline created it.

#### Extending document generation with a plugin

Plugins register document types, data providers, and renderers as tagged services: `shopware.document_v2.type`, `shopware.document_v2.provider`, and `shopware.document_v2.renderer`. Twig template overrides keep working. v2 renders the same `@Framework/documents/*.html.twig` templates.

The legacy extension points (the `document.renderer` and `document_type.renderer` tags, the legacy document events, decorators of the legacy `DocumentGenerator`) are never invoked by the v2 pipeline. Both variants can be registered side by side during the transition. See the [extension points guide](https://developer.shopware.com/docs/concepts/commerce/checkout-concept/document/extension-points.html).

#### Apps can register document types

Apps register custom document types through the new `<documents>` manifest block:

```xml
<documents>
    <document-type>
        <identifier>swag_warranty</identifier>
        <label>Warranty certificate</label>
        <formats>
            <format>html</format>
            <format>pdf</format>
        </formats>
    </document-type>
</documents>
```

Shopware seeds a number range per app document type and blocks install or update when the identifier collides with a core type or another app. The new `document-generation` app script hook runs after the order is loaded and the number is allocated. Apps can enrich the render data and override template blocks via `sw_extends`.

#### Storefront and customer account

Customers download v2 documents through the existing storefront and Store API routes. The URLs do not change. The document type's "display in customer account" setting applies to v2 documents as well. The file format is selected via the `Accept` header as before.

#### Documents can be persisted without an order reference

The `document.orderId` and `document.orderVersionId` fields are now optional. Extensions that read documents directly should not assume every document belongs to an order. Use the `order` association only when it is available.

#### Marking of the legacy implementation

The legacy PHP document domain in `Shopware\Core\Checkout\Document` is superseded by v2 but not deprecated yet. Its classes carry `#[ExperimentalReplacement(version: 'v6.9.0', feature: 'DOCUMENT_GENERATION_REWORK', ...)]`, which stays silent for static analysis. The `@deprecated tag:v6.9.0` annotation follows with Shopware 6.8 once v2 is stable. The legacy Administration services and modals and the `document_type` and `document_type_translation` entities are deprecated with `@deprecated tag:v6.9.0` already. Document types and formats become code-registered strings. Surviving shared classes move into the `DocumentV2` namespace with 6.9.

Timeline: 6.7 opt-in, 6.8 default (opt-out), 6.9 legacy implementation and flag removed. Migration steps are in `UPGRADE-6.9.md`.

## Core

### New `#[ExperimentalReplacement]` BC-change attribute

Core classes that are superseded by a feature which is still `@experimental` are no longer deprecated ahead of time. A `@deprecated` annotation asks you to migrate now, but an experimental replacement has no backwards-compatibility promise yet. Such classes now carry `#[ExperimentalReplacement]` from `Shopware\Core\Framework\Deprecation\BCChange` instead.

### Configurator groups can be built from a supplied combination result

`ProductConfiguratorLoader::load()` loads the variant combinations itself, so a caller that has to narrow which variants may be offered had no way in: it either constructed the loader with its own `AbstractAvailableCombinationLoader` or rebuilt the group assembly.

`ProductConfiguratorLoader::loadFromCombinations(SalesChannelProductEntity $product, AvailableCombinationResult $combinations, SalesChannelContext $context)` takes the result as an argument and builds the groups from it. `load()` is unchanged and now delegates to it after loading the combinations, so existing callers behave exactly as before.

### Store API responses vary on `sw-include-seo-urls`

The `sw-include-seo-urls` request header adds `seoUrls` to Store API responses, but it was not part of `Vary` or of the built-in HTTP cache key. A cached response without `seoUrls` could be served to a request that asked for them. The header is now listed in `HttpCacheVariantHeaders::HEADERS`, so it is emitted in `Vary` and folded into the cache key. Reverse proxies that honor `Vary` need no change. Setups with a custom cache key should add the header. An empty header value now counts as absent, matching the cache key.
### Shopware Services reconcile their full state daily

A service that missed an account login or logout, a consent change, a failed update, or a deactivation during a system update stayed in that state until the next event for it fired. The daily `services.install` task now completes compatible service updates and repairs activation and permissions of every installed service according to its current requirements, even when no new revision is available. Account-bound services stay active while their permissions follow the account state. Permitted manual deactivation is preserved. A failure in one service no longer prevents the others from being reconciled. No configuration change is required.

### Extensions can change the API CORS header lists

The API answers CORS preflight requests with a fixed list of allowed and exposed headers, so a custom request header of an extension was rejected by the browser on cross-origin calls.
An extension can now contribute its own header names by registering a service implementing `Shopware\Core\Framework\Api\Cors\CorsHeaderProviderInterface`; autoconfigured services are picked up automatically, otherwise tag them with `shopware.api.cors_header_provider`.
Every provider receives the same `Shopware\Core\Framework\Api\Cors\CorsHeaders` instance and can add to or remove from `Access-Control-Allow-Headers` and `Access-Control-Expose-Headers`, matching header names case-insensitively.
Shopware's own header names are unchanged and are now contributed the same way, by `CoreCorsHeaderProvider`; it runs first, so a provider with a lower tag priority can remove one of them.

### Authorization code grant on the Admin API authorization server

Decorators of `ClientRepository` or `ScopeRepository` should handle the new `authorization_code` grant identifier. Public clients may use only the `authorization_code` and `refresh_token` grants; the `write` scope is granted as for the password grant.

`Shopware\Core\Framework\Api\OAuth\Client\ApiClient` accepts optional `$redirectUris` and `$grantTypes` constructor arguments and exposes `supportsGrantType()`. Existing constructor calls remain compatible; `getRedirectUri()` returns an empty array when no redirect URIs are configured.

### New method `IdSearchResult::getPrimaryKeyData`

The new `Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult::getPrimaryKeyData()` method returns IDs in repository write format.
Single ID lists are formatted like this: `list<['id' => $id]>`.
Composite primary keys remain unchanged.
E.g: The returned array can then be passed directly to `EntityRepository::delete()`:

```php
$result = $repository->searchIds($criteria, $context);
$repository->delete($result->getPrimaryKeyData(), $context);
```

### GARAN guarantee duration is capped at 600 months

`product.guaranteeMonths` accepted any positive half-year value above 24 months, so a product could carry a 500 year guarantee.
Writes now also have to stay at or below 600 months (50 years) and are otherwise rejected with the existing `INVALID_GARAN_GUARANTEE_MONTHS` violation.
The Administration's product detail page enforces the same range.

Values already stored above 600 months are untouched and keep rendering their label;
they only have to be corrected the next time that product is written.

### GARAN label in the order confirmation mail is sized and sits next to the line item

The GARAN label that 6.7.14.0 added to the `order_confirmation_mail` template (see "GARAN commercial guarantee label and EU legal guarantee notice") rendered without dimensions on a full width row of its own, so mail clients scaled the SVG data URI up to the width of the mail and cut it off. The label now carries explicit `width`/`height` attributes and renders inside the line item's description cell, with a translated `alt` text instead of an empty one.

As with the original change, a migration re-applies the template only for shops that never edited their order confirmation mail template. If you customized that template and copied the label markup from 6.7.14.0, replace your `<tr><td colspan="6">` label row with the markup from `src/Core/Migration/Fixtures/mails/order_confirmation_mail/en-html.html.twig`.

### GARAN label in the order confirmation mail is embedded as an inline PNG

The order confirmation mail now attaches the GARAN label as an inline PNG instead of an SVG `data:` URI, which Gmail and Outlook do not display. If you customized that template, replace `sw_garan_label_nested_uri` with the new `sw_garan_label_mail` filter as shown in `src/Core/Migration/Fixtures/mails/order_confirmation_mail/en-html.html.twig`.

### Primary/replica connections switch back to the replica between requests

When database replicas are configured (`DATABASE_REPLICA_*_URL`), the connection now keeps the replica connection open next to the primary one and switches back to the replica between HTTP requests and Messenger messages. Previously a request that wrote to the primary pinned the connection to the primary — in long running runtimes (for example FrankenPHP worker mode) for the whole lifetime of the worker, which silently disabled replica reads. A worker that has written to the primary may now hold two open database connections instead of one; add `?keepReplica=0` to the `DATABASE_URL` to restore the previous behaviour.

### State machine transitions resolve deterministically

When a state machine contains multiple transitions with the same action name and source state but different destination states, firing that action now deterministically resolves to the oldest transition instead of an undefined one. Such conflicting transitions are deprecated: resolving or writing them triggers a deprecation notice, and with v6.8.0.0 existing duplicates are removed and new ones are prevented by a unique database constraint. If your extension needs its own destination state, register the transition under its own action name instead of reusing an existing one.

### `translation:install --all` no longer installs pseudo-locales

`--all` now covers every configured locale except the pseudo-locales. A pseudo-locale such as `ach-UG` exists for in-context proofreading and translatability audits, not as a language a shop offers, and installing it created an active "Acholi (Pseudo Language)" alongside the real ones.

It stays installable by naming it explicitly, which is how the audits it exists for ask for it:

```
translation:install --locales=ach-UG
```

Installations that ran `--all` before this change and do not want the pseudo-language can remove it in the administration, or through `DELETE /api/_action/translation/{locale}` to drop its files as well.

### `system:install` dispatches `SystemInstallCompletedEvent`

`Shopware\Core\Framework\Event\SystemInstallCompletedEvent` is dispatched after a successful `bin/console system:install`. The event exposes the CLI `Context`. Extensions can subscribe to run post-install work.

When Elasticsearch indexing is enabled and the cluster is reachable, the Elasticsearch bundle listens to this event and creates empty storefront indices and aliases. Storefront search after a fresh install no longer fails with `index_not_found_exception` because the alias is missing. Population stays a later `es:index` run.

### Sitemap generation for headless sales channels

Sitemaps are now generated for headless (API type) sales channels that have a domain flagged as external storefront (introduced in 6.7.14.0, see "SEO URLs for headless sales channels"). This applies to all refresh strategies: the scheduled task and `sitemap:generate` now include such sales channels, and the live strategy on `GET /store-api/sitemap` generates their files on request. The `<loc>` entries point at the external storefront domain and use the headless SEO URL paths; the file URLs returned by `GET /store-api/sitemap` point at the configured sitemap filesystem (the Shopware host or its CDN), since the external storefront does not serve the files — headless frontends can serve or proxy them from there, or download them via `GET /store-api/sitemap/{filePath}`.

Headless sales channels without an external storefront domain for the requested language are skipped silently — matching the behavior of the SEO URL generation — instead of failing with `CONTENT__INVALID_DOMAIN` under the live strategy. Storefront sales channels are unaffected.

### Concurrent sitemap generation is skipped gracefully again

`sitemap:generate` (without `--force`) no longer aborts with `CONTENT__SITEMAP_ALREADY_LOCKED` when another process is currently generating the sitemap of the same sales channel and language — the affected channel is skipped with an error message and the command continues, as originally intended. The generation lock throws `Shopware\Core\Content\Sitemap\Exception\AlreadyLockedException` again (now extending `SitemapException`, error code and HTTP status 400 unchanged), so existing `catch (AlreadyLockedException)` blocks — including those in plugins — work as they did before the sitemap exceptions were consolidated into `SitemapException`.

### Customer imports validate customer number patterns

Customer import records whose `customerNumber` does not match the configured customer number range pattern for the resolved sales channel are now rejected and written to the invalid-records file. Adjust the imported customer numbers or the number range pattern before retrying the import.

Custom number range increment storages can implement `AbstractIncrementStorage::increaseToAtLeast()` to raise an existing increment state without lowering higher values.

### Dynamic product group assignments follow condition changes

Deleting, editing or moving a condition now updates `product_stream_mapping` and the derived `product.streamIds`; previously only adding one did, so rules, promotions and product exports could match on removed conditions.

A group left without conditions, or invalid for another reason, now loses its assignments. A product export bound to such a group fails instead of exporting what it matched before.

### Longer advanced postal code patterns for countries

`country.advancedPostalCodePattern` now accepts up to 1024 characters instead of 255, matching `defaultPostalCodePattern`.

### `JsonField::addPropertyMapping()` for entity extensions

`Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField` now has `addPropertyMapping()`. Plugins can call it from `EntityExtension::modifyFields()` to extend an existing JSON schema, for example to add another entity key to a structured `hitCount` map. The field collection passed to `modifyFields()` is keyed by property name, so `$collection->get('hitCount')` returns the field.

```php
public function modifyFields(FieldCollection $collection): void
{
    $hitCount = $collection->get('hitCount');
    if (!$hitCount instanceof JsonField) {
        return;
    }

    $hitCount->addPropertyMapping(new JsonField('landing_page', 'landing_page', [
        new IntField('maxSuggestCount', 'maxSuggestCount'),
        new IntField('maxSearchCount', 'maxSearchCount'),
    ]));
}
```

### App payment method translations are preserved

Installing or updating an app no longer overwrites existing payment method name and description translations. Manifest texts are only applied to languages without a translation.

### New event to register product listing sortings at runtime

`Shopware\Core\Content\Product\Events\ProductListingCollectSortingEvent` is dispatched while the product listing, search and suggest criteria are built, before the requested sorting is resolved. Add a `ProductSortingEntity` to `$event->getSortings()` to make it selectable and applicable at runtime:

```php
public static function getSubscribedEvents(): array
{
    return [ProductListingCollectSortingEvent::class => 'addSorting'];
}

public function addSorting(ProductListingCollectSortingEvent $event): void
{
    $event->getSortings()->add($mySorting);
}
```

### Adding a product to an existing order applies line item factory decorators

`POST /api/_action/order/{orderId}/product/{productId}` now builds the line item through the `LineItemFactoryRegistry` instead of creating a plain `product` line item directly, so extensions that decorate a `LineItemFactoryInterface` are applied when a product is added to an existing order, the same way they already are in the cart. A decorator that returns a different line item type — or a cart collector that replaces the line item with several others — therefore takes effect in the administration order detail page as well.

When the calculation replaces the added line item, or adds further line items next to it, those receive the delivery positions as well. Adding a product that stays a single product line item is unchanged, including its delivery position.

### `PromotionCartInformationTrait` helper methods deprecated

The helper methods `\Shopware\Core\Checkout\Promotion\Cart\PromotionCartInformationTrait::{addPromotionNotFoundError,addPromotionNotEligibleError}` are deprecated and will be removed in Shopware 6.8, call `$cart->addErrors()` directly instead:

```php
// Before
$this->addPromotionNotFoundError($code, $cart);
$this->addPromotionNotEligibleError($name, $cart);

// After
$cart->addErrors(new PromotionNotFoundError($code));
$cart->addErrors(new PromotionNotEligibleError($name));
```

### Installing translations from files that are already present

`translation:install` accepts a new `--offline` option. It creates the languages and snippet sets for translation files that are already on the filesystem, without contacting the translation repository at all — not even for the metadata lookup that normally runs first.

```
translation:install --offline --locales=es-ES,fr-FR
```

This completes the pairing with `translation:download`, which fetches the files without touching the database. Together they cover setups where the two halves happen at different times or in different places: an installation with restricted egress where the files are copied in by hand, or a deployment that fetches them once while building its artifact and then only needs each installation to point at them.

The presence of the files is verified per locale before anything is installed. Locales named with `--locales` are installed as a unit: if one of them has no files, the command fails and lists every missing locale instead of leaving a language with no translations behind it. `--offline --all` instead installs every locale that is provisioned and reports the rest, because a locale the translation repository does not offer must not make the command unusable for the others. The metadata store is neither read nor written in this mode, so a later regular `translation:install` or `translation:update` behaves exactly as before.

`Shopware\Core\System\Snippet\Service\AbstractTranslationLoader` gained `link()` and `hasTranslationFiles()` for this, and decorators inherit both from the abstract class without being adjusted. Installing now calls `download()` and `link()` instead of `load()`, so a decorator that wraps `load()` to observe installs has to wrap `link()` as well; `translation:update` keeps going through `load()`. Extensions that listen to `TranslationLoadedEvent` need no change, because `link()` dispatches it exactly like `load()` does.

### Installing a translation ensures its language and snippet set again

Installing a translation used to decide from the state of the translation *files* whether there was anything to do, and stopped when they were up to date — before creating any language or snippet set. A locale whose files were current but whose `language` record had been removed, for example by a database restore, could therefore not be reinstalled: `translation:install` reported success without doing anything, and `POST /api/_action/translation/install` answered `200` with an empty `updated` list, which the Administration showed as a successful install.

Whether a translation is current and whether it is actually installed are separate questions, and both entry points now answer both. Files are fetched only when the repository has something newer, or when they are missing locally; the language and snippet set are ensured for every requested locale either way.

Two consequences for operators:

- `translation:install` now exits with a non-zero code when none of the requested locales can be installed — that is, when neither the repository offers them nor the filesystem carries them. Previously it printed "All translations are already up to date." and exited `0`. Scripts that check the exit code are affected. The install route already answered such a request with an error.
- A requested locale that the repository does not offer and that has no files on the filesystem is reported and left out rather than installed as a language without translations. `POST /api/_action/translation/install` keeps reporting those locales in its `unavailable` list, but a locale whose files were provisioned offline no longer appears there, because it can be installed. Its `skipped` list now names the requested locales that were installed without a download, instead of every locale in the local metadata that was not updated.

### Product breadcrumbs work with categories hidden from navigation

Product breadcrumbs are generated again when the product's main category — or its only assigned category — is configured with "Hide in navigation". The flag only removes a category from the navigation menus; it no longer prevents the category from serving as the breadcrumb source on product detail pages, in `GET /store-api/breadcrumb/{id}`, and in product exports. When the breadcrumb category is determined automatically from several assigned categories, visible categories are still preferred over hidden ones. Inactive categories remain excluded.

### Order and category tags are versioned

Tag assignments of orders and categories are now part of the entity version. Creating a version copies the existing assignments into it, and reading, filtering or aggregating `tags` returns the assignments of the version in the context instead of the live ones. Assignments made in a version reach the live entity on merge and are dropped when the version is discarded.

The tag association routes and a nested `tags` payload on the order or category both write the mapping for the version in the request context. Writing `order_tag` or `category_tag` rows directly assigns the live version unless the payload carries `orderVersionId` or `categoryVersionId`.

### An already ordered cart cannot be ordered a second time

`POST /store-api/checkout/order` re-checks inside its cart lock whether the cart is still stored, and answers `404 CHECKOUT__CART_TOKEN_NOT_FOUND` when it is not. Two overlapping submits of the same cart — two browser tabs on the checkout confirm page, a retried request — previously produced two orders whenever the second request had loaded its cart before the first one deleted it, because that stale cart still passed the cart hash check.

`Shopware\Core\Checkout\Cart\AbstractCartPersister` gained `exists()` for this. The abstract class carries a default implementation that delegates to the decorated persister, so existing implementations keep working, but the method becomes abstract with 6.8.0.0 — implement it in every cart persister of yours before upgrading.

### Storefront snippets of apps are served from a persisted snapshot

Storefront snippet files (`Resources/snippet/storefront.*.json`) shipped by an app are written to the translation filesystem on install and update, and removed on uninstall. A snippet catalogue build reads them from there instead of from the app's location, so a self-managed app's source is no longer downloaded during a storefront request.

Changed snippets of an app reach the storefront on update: raise the manifest version and run `app:refresh` (or `app:update`). Apps installed before this release are written to the snapshot the first time their snippets are requested, which reads the app source once.

### `MailService` renders mails with the snippets of their sales channel

`MailService` now configures the translator for the mail's sales channel while it renders the subject and content. Previously the Flow Builder mail action and `SendMailTemplate` did this before calling it; now it applies to every mail sent through `MailService`.

If you replace `AbstractMailService` without calling the decorated service, configure the translator in your implementation with `AbstractTranslator::injectSettings()` and `resetInjection()`. Because the settings only apply during rendering, listeners of `FlowSendMailActionEvent` and `MailBeforeValidateEvent` see the translator's default configuration.
### MCP servers are registered declaratively

Shopware runs on `symfony/mcp-bundle` 0.13 with `mcp/sdk` 0.8, which register both MCP servers declaratively. The extension tags `shopware.mcp.tool`, `shopware.mcp.prompt`, `shopware.mcp.resource` and their `shopware.store_api_mcp.*` equivalents are unchanged, so plugins and apps that register tools, prompts, or resources need no adjustment. Code that integrates with the MCP internals has to be updated; those classes are marked `@experimental stableVersion:v6.8.0`. The motivation, the considered alternatives, and the consequences are described in [MCP capability registration via the container](adr/2026-08-31-mcp-capability-registration-via-container.md).

The bundle registers one set of services per server, so the flat service IDs are gone:

| Before | After (Admin API) | After (Store API) |
|---|---|---|
| `mcp.server` | `mcp.server.admin` | `mcp.server.store_api` |
| `mcp.server.builder` | `mcp.server.admin.builder` | `mcp.server.store_api.builder` |
| `mcp.registry` | `mcp.server.admin.registry` | `mcp.server.store_api.registry` |
| `mcp.session.store` | `mcp.server.admin.session.store` | `mcp.server.store_api.session.store` |

The hand-built `mcp.store_api.registry`, `mcp.store_api.server.builder` and `mcp.store_api.server` services were removed, as was `StoreApiMcpServerBuilderCompilerPass`.

Protocol request and notification handlers are scoped per server. Use `mcp.admin.request_handler` instead of `mcp.request_handler`, and `mcp.admin.notification_handler` instead of `mcp.notification_handler`, to target the Admin API server. The Store API tags `mcp.store_api.request_handler` and `mcp.store_api.notification_handler` are unchanged. A handler on the bundle's global `mcp.request_handler` tag reaches neither server.

The `discovery.scan_dirs` option of the `mcp` extension was removed. Capabilities are registered from their DI tag at compile time, so an in-tree bundle capability needs no directory listing. Each server declares the namespace prefixes it exposes under `mcp.servers.<name>.registry`, and a capability whose namespace no server names is not registered. Run `bin/console debug:mcp --native` to list capabilities that ended up assigned to no server. Capabilities of plugins and third-party bundles are assigned by `McpToolDiscoveryCompilerPass` instead of by prefix.

The bundle's `mcp.pagination_limit` parameter was removed. Shopware sets both servers from its own `shopware.mcp.pagination_limit` parameter (default 50).

The MCP bundle ships a `debug:mcp` command of its own. Shopware keeps that name for its command and moves the bundle's command to `debug:mcp:native`, also reachable as `bin/console debug:mcp --native`.

Each server owns its own session store, defaulting to `%kernel.cache_dir%/mcp-sessions/<server>`. Store API MCP sessions that existed before the update are not carried over, so clients re-initialize once.

Both endpoints stay pinned to the protocol revision they served before, so the negotiated `protocolVersion` and the `Mcp-Session-Id` behaviour are unchanged.

## API

### OAuth authorization endpoint

- `GET /api/oauth/authorize` starts the authorization code flow. It validates `response_type=code`, `client_id`, `redirect_uri`, `code_challenge` and `code_challenge_method=S256` and redirects the browser to the consent page of the Administration. Errors are only redirected to a redirect URI registered for the client; otherwise a JSON error is returned.
- `GET /api/oauth/authorize/info` and `POST /api/oauth/authorize` are used by the consent page and require authentication. Approval additionally requires an access token associated with an admin user. The `POST` route returns `{ "redirectUri": … }` containing the authorization code, or `error=access_denied` when the user declined.
- `POST /api/oauth/token` accepts `grant_type=authorization_code` with `client_id`, `code`, `redirect_uri` and `code_verifier`. Codes are single use. Refreshing works with `grant_type=refresh_token` and the same `client_id`; refresh tokens rotate, and reusing an old token revokes its token family. The OpenAPI schema lists the new routes and the `authorizationCode` security flow.
- An unregistered redirect URI on the authorization, consent-info, or approval endpoint returns HTTP 400 with error code `FRAMEWORK__OAUTH_INVALID_REDIRECT_URI` and a readable `detail` message. No redirect is performed for these errors.

### Store API currency headers validate sales channel availability

Store API requests that supply `sw-currency-id` now reject currencies that are not available on the requested sales channel.

### Stale persisted sales channel context options are recovered

When a sales channel no longer provides the language or currency saved for a context token, Store API and storefront requests now remove that stale saved option and continue with the sales channel default. Explicitly requested unavailable languages and currencies still return their existing errors.

### Store API context token response header is restricted on cacheable reads

Store API responses no longer echo the request `sw-context-token` header on cacheable reads when `CACHE_REWORK` or `v6.8.0.0` is active. The response header is returned by endpoints that provide or bootstrap shopper state, for example reading or switching context, login, logout, registration, password change, guest-order login, adding cart items, and context gateway login/register commands. Clients should keep using their existing token unless a response explicitly provides a `sw-context-token`.

### The Store API cart route no longer loads the cart twice

`GET|POST /store-api/checkout/cart` returns the cart that the sales channel context resolution already loaded and calculated for the context token, instead of reading and calculating it a second time. `CartLoadedEvent` is therefore dispatched once per request instead of twice, and the cart processors run once. The response itself is unchanged.

`Shopware\Core\Checkout\Cart\SalesChannel\CartLoadRoute::load()` takes the cart as an optional third argument for this, filled by the `CartValueResolver` like on the other cart routes. Calling the route without a cart, or with a `token` that differs from the passed cart, still reads from the cart storage.

`AbstractCartLoadRoute::load()` is unchanged for now, so decorations keep working, but the parameter is added there in 6.8. Add it to your own `load()` declaration and forward it to the decorated route before you upgrade. Until you do, the route reads and calculates the cart again behind your decoration, because the resolver has no parameter to fill.

### Sales channel file routes require read access

The list, detail and preview routes under `/api/_action/sales-channel-file/{fileFamily}/{salesChannelId}` now require `sales_channel_file:read`. Clients with that privilege receive previews using the saved template overrides; supplying unsaved `templateOverrides` additionally requires `sales_channel_file:update`.
Resolving the sales channel context now calculates the cart through `CartCalculator` rather than the `CartRuleLoader` underneath it. The cart that `CartService` holds for the current request, and with it every cart the `CartValueResolver` hands to a controller, therefore carries the context hash of its current state instead of the one stored at its last persist, and its line items are no longer flagged as modified. Read `Cart::getHash()` if you compare a cart against `/store-api/checkout/order`; a cart calculation is also measured once per request now, where the context resolution used to calculate without emitting `cart.calculation.duration`.

### Dedicated error code for invalid child line item quantity

`CartException::invalidChildQuantity()` now returns the error code `CHECKOUT__CART_INVALID_CHILD_LINE_ITEM_QUANTITY` (constant `CartException::CART_INVALID_CHILD_LINE_ITEM_QUANTITY_CODE`) instead of reusing `CHECKOUT__CART_INVALID_LINE_ITEM_QUANTITY`. Previously both `invalidChildQuantity()` and `invalidQuantity()` shared the same error code, so the shared storefront message `The quantity (%quantity%) is incorrect.` was rendered with an empty `%quantity%` placeholder for the child quantity case (`invalidChildQuantity()` never provided that parameter). If you match on the previous error code to detect invalid child quantities, switch to the new code.

### Headless sales channels return their SEO URLs via `sw-include-seo-urls`

Store API responses requested with the `sw-include-seo-urls` header now also include the SEO URLs generated for headless (API type) sales channels. Previously only the storefront SEO URL routes were considered when loading the `seoUrls` of products, categories and landing pages, so the association stayed empty on headless sales channels even though SEO URLs had been generated for them (see "SEO URLs for headless sales channels" in 6.7.14.0). Storefront sales channels are unaffected.

### Remote media request timeouts are configurable

Installations can configure `shopware.media.url_upload_timeout` and
`shopware.media.external_link_timeout` in seconds to bound remote media URL
uploads and external-media link checks. Both values default to `0.0`, which
preserves the previous unlimited behavior.

## Administration

### An empty string can be saved on fields that allow one

The changeset generator turned an empty string into `null` for every field. Fields flagged `Required` and `AllowEmptyString` reject `null` but accept an empty string, so clearing such a field in the Administration always failed with "This value should not be null." The generator now keeps the empty string for exactly those fields; every other field is unchanged.

The entity validation service follows the same rule and no longer reports an empty string on such a field as missing. This affects `snippet.value` and `app_administration_snippet.value`, where clearing the field now saves an empty value instead of returning an error.
### Update wizard recommends Shopware CLI

The administration update wizard now asks you to choose an update method before starting the web installer. `shopware-cli project upgrade` is the recommended path for developers and managed deployments. The existing web installer flow remains available.

On cluster setups (`shopware.deployment.cluster_setup: true`) the web installer is no longer offered: the update button in the wizard is disabled with a hint towards Shopware CLI, and `GET /api/_action/update/download-recovery` responds with `403` (`FRAMEWORK__UPDATE_CLUSTER_SETUP_NOT_SUPPORTED`).

### Update module can be hidden from the Administration

Operators who manage updates through Shopware CLI or their deployment pipeline can now remove the update module from the Administration entirely. Set `shopware.auto_update.hide_module: true` or the environment variable `SHOPWARE_AUTO_UPDATE_HIDE_MODULE=1` and the module is no longer registered: the "Shopware updates" settings item and its wizard route do not exist, and the update-available notification is suppressed. The flag is also exposed to API consumers as `settings.hideUpdateModule` in `GET /api/_info/config`.

The update API endpoints enforce both flags server-side: all `GET /api/_action/update/*` endpoints respond with `403` (`FRAMEWORK__UPDATE_MODULE_HIDDEN`) while the module is hidden, and the mutating `download-recovery` and `deactivate-plugins` actions respond with `403` (`FRAMEWORK__AUTO_UPDATE_DISABLED`) while `shopware.auto_update.enabled` is `false`.
### Consent page for OAuth clients

The new route `#/oauth/authorize` renders a standalone consent page showing which client wants access to the shop as which user, with Approve and Deny buttons. Logged-out users are sent through the login first and return to the consent page afterwards. The page is backed by the new `oauthAuthorizeApiService`.

### Order drafts are cleaned up when leaving the detail page

Reloading or leaving an order detail page now reliably removes the temporary order version created by the Administration. This prevents unused order versions from accumulating; no action is required.

### Optional order confirmation mail for Administration-created orders

When creating an order in the Administration, the options step now includes a "Send order confirmation email to customer" switch. It is enabled by default to preserve the existing behavior; clearing it creates the order normally without sending the order confirmation mail for that order. Storefront checkout behavior is unchanged.

### Shipping prices can be linked to the tax rate

The shipping price matrix now renders `sw-price-field` per currency instead of two separate number fields. Gross and net can be linked with the lock button, and a linked net price is calculated from the gross price using the shipping method's tax rate. New shipping prices are linked by default; existing ones keep their stored state.

Extensions that override the `sw_settings_shipping_price_matrix_price_grid_currencies_list` block or style the removed `.sw-settings-shipping-price-matrix__price-input` class must be adjusted to the `sw-price-field` markup. The gross and net input `name` attributes are unchanged.

### Admin UI shell rework (sidebar, top bar, smart bar)

The Administration shell — main menu sidebar, top bar, search bar, and smart bar — has been modernized and improved in behavior and responsiveness. Extensions that override these areas via Twig blocks, style them via the removed CSS classes, or rely on the previous color props need to adapt.

#### Removed Twig blocks

The following blocks have been removed and can no longer be extended:

- `src/app/component/structure/sw-admin-menu/sw-admin-menu.html.twig`
  - `sw_admin_menu_toggle_sidebar`
  - `sw_admin_menu_toggle_sidebar_icon`
  - `sw_admin_menu_toggle_sidebar_text`
  - `sw_admin_menu_user_actions`
  - `sw_admin_menu_user_actions_label`
  - `sw_admin_menu_user_actions_list`
- `src/app/component/structure/sw-admin-menu-item/sw-admin-menu-item.html.twig`
  - `sw_admin_menu_item_arrow_indicato` (sic)
  - `sw_admin_menu_item_arrow_indicator`
  - `sw_admin_menu_item_external_arrow_indicato` (sic)
  - `sw_admin_menu_item_external_icon`
  - `sw_admin_menu_item_external_text`
- `src/app/component/base/sw-version/sw-version.html.twig`
  - `sw_version_name`
  - `sw_version_name_text`
  - `sw_version_status`
  - `sw_version_status_badge`
- `src/app/component/structure/sw-search-bar/sw-search-bar.html.twig`
  - `sw_search_bar_version_display`
- `src/module/sw-sales-channel/component/structure/sw-sales-channel-menu/sw-sales-channel-menu.html.twig`
  - `sw_sales_channel_menu_context_button_collapsed`

#### Repurposed block: `sw_admin_menu_user_actions_items`

The user menu in the sidebar footer became an `mt-action-menu` dropdown. The block `sw_admin_menu_user_actions_items` still exists, but its content now renders inside `mt-action-menu` instead of a `<ul>` navigation list. Overrides that add `<li><router-link>` entries produce broken markup inside the dropdown and need to render `mt-action-menu-group` / `mt-action-menu-item` elements instead:

```twig
{% block sw_admin_menu_user_actions_items %}
    {% parent %}

    <mt-action-menu-group>
        <mt-action-menu-item
            icon="regular-cog"
            @click="onMyAction"
        >
            My entry
        </mt-action-menu-item>
    </mt-action-menu-group>
{% endblock %}
```

#### Restructured blocks in `sw-page.html.twig`

- A new `sw_page_top_bar` block wraps the top bar. `sw_page_top_bar_actions` is no longer nested inside `sw_page_search_bar` — overrides that copied the previous markup render the top bar actions twice.
- The root element of `sw_page_smart_bar` changed from a `<template>` to a `<div class="sw-page__smart-bar">`.

#### Smart bar back button styling removed

The `.smart-bar__back-btn` CSS ruleset was removed from `sw-page.scss`. `#smart-bar-back` slot overrides that render a bare `<router-link class="smart-bar__back-btn">` with icons lose their styling. Migrate to the pattern the default back button uses:

```twig
<template #smart-bar-back>
    <router-link
        v-slot="{ href, navigate }"
        :to="myBackRoute"
        custom
    >
        <mt-button
            is="a"
            class="smart-bar__back-btn"
            variant="secondary"
            size="default"
            square
            :href="href"
            :aria-label="$t('global.sw-page.backButton')"
            @click="navigate"
        >
            <mt-icon
                name="solid-long-arrow-left"
                size="12px"
            />
        </mt-button>
    </router-link>
</template>
```

#### Removed snippets and static asset

- `global.sidebar.buttonCollapse` has been removed.
- `sw-extension.sw-extension-app-module-error-page.error.phrase` and `.error.info` have been removed; the app module error page uses `mt-empty-state` with the new `.error.description` snippet.
- The static asset `static/img/error-pages/app-error.svg` has been removed. External URLs pointing to it return a 404.

#### Extension SDK: `ui.sidebar.close()` closes asynchronously

Closing a sidebar via the Extension SDK now plays a close animation (~400 ms) before the sidebar deactivates, instead of removing it immediately. With `prefers-reduced-motion` the sidebar still closes without delay. Do not rely on the sidebar being gone synchronously after calling `close()`.

#### `sw-page` and `sw-meteor-page` are CSS containers

Both page components declare `container-type: inline-size`. This creates a new containing block and stacking context: plugin content inside a page that uses `position: fixed` is now positioned relative to the page container instead of the viewport, and `z-index` values no longer compete with elements outside the page.

#### Color props without effect

- `sw-search-bar`: `entitySearchColor` and the `entityIconColor` prop of `sw-search-bar-item` are only applied while the user set the "Module colors" preference to "Colored" (see below). By default search results use the standard icon colors.

#### Optional module icon colors

The main menu and the search bar no longer color their icons by the `color` of the registered module. Users who prefer the previous look can switch the icons back to their module color with the "Module colors" setting in their profile settings (Profile settings > User interface). It defaults to "Neutral" and is stored per user in the `core.userModuleIconColors` user configuration.

The `color` property of `Module.register()` is unchanged and keeps feeding these icons, so extensions do not need to adapt.

### Individual promotion codes are released again when their promotion line item is deleted

Deleting a promotion line item from an order (or deleting the order) now releases the redeemed individual promotion code, so the customer can use it again. This restores the 6.6 behaviour that was lost in the 6.7 rewrite of `PromotionRedemptionUpdater`: since 6.7.0.0 a used individual code stayed permanently redeemed even after a merchant removed the promotion from the order — a common workflow when a payment fails and the order is edited, which previously forced merchants to generate and send a new code. The release is scoped to codes whose redemption payload references the order the line item is deleted from; the promotion usage counters were already recalculated correctly and are unchanged.

### Bulk operations in the My Extensions listing

The "My Extensions" listing can now act on several extensions at once instead of one card at a time, which noticeably speeds up maintaining shops with many extensions. Selecting one or more extensions replaces the listing controls with a bulk actions bar.

The bar offers the same actions already available per card:
- **Install**, **activate**, **deactivate**, **update**, and **uninstall** for all selected extensions in one step.
- Each action is enabled only when it applies to at least one selected extension (for example, *activate* counts only "installed but inactive" extensions) and shows how many of the selection it affects.
- All actions respect the existing `system.plugin_maintain` permission and the runtime extension-management setting, exactly like the single-card actions.

The listing reloads once after the batch finishes rather than after every individual extension. With nothing selected, the listing behaves exactly as before, so the feature is fully opt-in.

### Product detail empty states use `mt-empty-state`

The empty states of the product detail tabs "Advanced pricing" and "Cross Selling" now render `mt-empty-state` instead of custom markup with an illustration. The headline, description, icon and the link to the parent product are `mt-empty-state` props.

The Twig blocks of `sw-product-detail-context-prices.html.twig` and `sw-product-detail-cross-selling.html.twig` that wrapped the image, icon and description texts still exist with their previous render conditions, but are empty and deprecated for removal in v6.8.0.

`sw_product_detail_cross_selling_empty_state_icon` and `sw_product_detail_cross_selling_empty_state_actions` no longer wrap a `<template #icon>` / `<template #actions>`; overrides that reproduced these slot wrappers must drop them. The add button lives in `sw_product_detail_cross_selling_empty_state_actions_add` inside the `button` slot of `mt-empty-state`.

The `assetFilter` computed of both components is deprecated for removal in v6.8.0; use `Shopware.Filter.getByName('asset')` instead.

The classes `.sw-product-detail-context-prices__parent-prices-link` and `.sw-product-detail-cross-selling__parent-cross-sellings-link` no longer exist; the parent link is rendered as `.mt-empty-state__link`.

### Native-setup editor support comes from the extension tooling

Editor support for native-setup authoring is now generated by the extension tooling instead of copied by hand. Run `composer admin:setup-extension-tooling` (or `bin/console administration:setup-extension-tooling` in a Composer install): the generated ESLint config declares the compile-time macro globals (`swDefinePublic`, `swDefineOverride`, `useSwPreviousState`, `useSwProps`, `useSwContext`) and enables the `sw-core-rules/valid-shopware-setup` and `sw-core-rules/native-setup-filename` guards, and the generated type surface carries the macro declarations so they type-check.

The workspace templates in `build/vue-setup-transform/templates/custom-plugin-workspace` are removed with it. They imported `eslint-plugin-vue` and `@typescript-eslint/parser` through explicit paths into the Administration's `node_modules`, so a dependency bump broke every copied workspace at once. If you copied `eslint.config.mjs` to `custom/eslint.config.mjs` or `plugin-tsconfig.json` to `custom/plugins/<PluginName>/tsconfig.json`, delete them and run the setup command instead.

### Extension pages use `mt-empty-state`

The empty states of Extensions > My extensions (previously a `sw-meteor-card` with custom markup) and the extension store landing page (previously custom markup with an illustration) now render `mt-empty-state`. The existing Twig blocks are unchanged and wrap the new markup.

The `assetFilter` computed of `sw-extension-my-extensions-listing` and `sw-extension-store-landing-page` is deprecated for removal in v6.9.0; use `Shopware.Filter.getByName('asset')` instead.

The landing page copy moved to the new snippets `sw-extension-store.landing-page.activationHeadline` and `.activationDescription`; shops that overrode the removed keys below need to move their text there. The "Now available" badge (`landing-page.label`) was removed without replacement:

- `sw-extension-store.landing-page.label`
- `sw-extension-store.landing-page.activationDescriptionTitleFirst`
- `sw-extension-store.landing-page.activationDescriptionTitleSecond`
- `sw-extension-store.landing-page.activationDescriptionTitleDescription`

The class `.sw-extension-store-landing-page__wrapper-label` no longer exists; `.sw-extension-store-landing-page__wrapper` no longer carries a background, border or fixed width, and `__wrapper-content` / `__wrapper-activated` no longer carry styles.

### Native-setup components expose their `swDefinePublic()` bindings to parents

`swDefinePublic({ ... })` now also calls `defineExpose()` internally with the same arguments to make its exposure symmetrical to the override surface call:

```js
const opened = ref(false);

swDefinePublic({ opened });
// a parent: treeItem.value.opened = false;
```

The component's props are exposed alongside them and need no declaration, so `ref.value.label` keeps working; they are read-only, as they are for the component itself.

Calling `defineExpose()` yourself is rejected in base and override components: in base mode `swDefinePublic()` already calls it for you, in override mode you're unnable to use it.

### Extension empty states use `mt-empty-state`

The empty states of Extensions > My extensions and the Shopware Store activation page render `mt-empty-state`. The Twig blocks and snippet keys are unchanged, but overrides that build on the previous markup need to adapt: the listing empty state is no longer a `sw-meteor-card`, and on the activation page the "Now available" badge (`.sw-extension-store-landing-page__wrapper-label`) and the `sw-label` of the success and error states no longer exist.

The `assetFilter` computed of both components is deprecated for removal in v6.9.0; use `Shopware.Filter.getByName('asset')` instead.

## Storefront

### Static theme compilation without a database

Theme compilation with `StaticFileConfigLoader` now refreshes runtime configuration values when a database is available, while continuing to work without a reachable database in build environments.

### `robots.txt` allows crawling thumbnails

The default storefront `robots.txt` now contains `Allow: /thumbnail/*?ts=` alongside the existing rules `Disallow: /*?` and `Allow: /media/*?ts=` to allow crawling thumbnails by bots.

### Passive privacy notices without a checkbox

Storefront privacy notices now use passive wording when `core.loginRegistration.requireDataProtectionCheckbox` is disabled. Contact and newsletter forms use the privacy-only snippet keys `contact.privacyNoticeTextModal` and `contact.privacyNoticeInformation`, while forms that include the terms of service use `general.privacyNoticeTextModal` and `general.privacyNoticeInformation`. Themes and custom snippet sets can override the new `*.privacyNoticeInformation` keys to adjust the non-blocking notice.

The regular registration action now uses `account.registerSubmit`, while the checkout registration and guest-order authentication use `checkout.registerSubmit`.

### Semantic footer markup

With v6.8.0.0 the footer (`layout/footer/footer.html.twig`) will use semantic elements.

- Collapse section headlines will become `<h2>` instead of `<div role="heading">`.
- Footer columns wrapper will become `<ul>` instead of `<div role="list">` (`role="list"` is kept so Safari/VoiceOver still exposes it as a list).
- Footer column will become `<li>` instead of `<div role="listitem">`.

### Clear message when adding a second code of the same promotion

Applying a second (individual) code that belongs to a promotion already present in the cart no longer fails silently or shows a generic error. The redundant code is dropped and the customer is informed with a dedicated notice, because a promotion can only be applied once per order. The message uses the new snippet key `checkout.promotion-not-eligible-already-added`, which theme and translation developers can override.

### Edit order page selects the payment method of the order

The payment selection on `/account/order/edit/{orderId}` belongs to the order instead of the session. `Shopware\Storefront\Page\Account\Order\AccountEditOrderPage::getSelectedPaymentMethodId()` returns the payment method of the order, or the one the customer picked on the page, and the templates of that page use `page.selectedPaymentMethodId` instead of `context.paymentMethod.id`. Themes that override `page_checkout_aside_actions_payment_method_id` or `page_checkout_change_payment_form` should do the same.

`frontend.account.edit-order.change-payment-method` passes the selected method to the edit order page as the `paymentMethodId` query parameter. It still switches the payment method of the sales channel context, so templates that render `context.paymentMethod` on that page keep working, but that context switch is deprecated and will be removed with v6.8.0.0.

### Postal codes are validated in the browser

The country `<option>` rendered by `component/address/field/address-country-field.html.twig` now carries `data-zipcode-pattern` and `data-check-zipcode-pattern`, next to the existing `data-zipcode-required`. `CountryStateSelectPlugin` reads them and applies the pattern to every `[data-input-name="zipcodeInput"]` field, so an invalid postal code is reported on submit instead of only after the rest of the form passes.

If your theme overrides `component_address_field_country` and renders its own `<option>` markup, add both attributes to keep postal code validation working in the browser. Server-side validation is unchanged.

### Essential characteristics render select, entity and price custom fields

Custom fields of the types `select`, `entity` and `price` are now rendered when they are part of a product's essential characteristics. Their line item payload gained an optional `display` key next to the untouched `content`:

```
lineItem.payload.features[].value = { id, type, content, display }
```

`display` holds a list of resolved option or entity labels for `select` and `entity`, and the price of the current currency and tax state as a float for `price`. It is only present on line items built after the update, so templates overriding `component/product/feature/types/feature-custom-field.html.twig` must treat it as optional. A characteristic that cannot be resolved is dropped from the payload, and `component/product/feature/item.html.twig` no longer emits an empty list item for a characteristic its template renders nothing for.

### Accessibility improvements for cart quantity changes

Changing a quantity in the cart, off-canvas cart and checkout confirm no longer submits the form on every arrow key press; the value is applied once the edit is finished or confirmed with `Enter`. Custom `change` listeners on the quantity form therefore only see the finished value. These committed events carry `detail.submitImmediately: true`, allowing form handlers to bypass their delay and cancel pending updates while retaining their configured submission behavior.

### The buy button shows a loading indicator while the product is added

`AddToCartPlugin` puts a loading indicator on the buy button when the form is submitted and removes it once the off-canvas cart has opened or the request is through. The button is disabled in the meantime, so a second click can no longer add the product a second time.

The button is looked up with the plugin's existing `buyButtonSelector` option, which defaults to `button[type="submit"].btn-buy`. The new `loadingIndicatorPosition` option (`before`, `after` or `inner`, default `inner`) controls where the indicator is rendered. A buy button that does not match `buyButtonSelector` is left untouched.

Dispatching a `removeLoader` event on the form removes the indicator and re-enables the button, the same as with `FormHandler` and `FormSubmitLoader`. Use it when your own code needs to release the button before the request is through; `removeLoadingIndicator()` on the plugin instance does the same.

### Themes inherit snippets from every theme in `configInheritance`

A theme that lists several ancestors in the `configInheritance` of its `theme.json` now receives the snippets of all of them. Storefront texts can change where an intermediate theme defines a snippet key that was dropped until now.

`theme.parent_theme_id` now points to the nearest listed ancestor. Run `bin/console theme:refresh` to apply it outside a plugin or update cycle.

## Hosting & Configuration

### `No-Vary-Search` header on cacheable responses

With `CACHE_REWORK` active, cacheable storefront and store-api responses send [`No-Vary-Search: key-order`](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/No-Vary-Search), declaring that the order of query parameters does not change the response. The server already normalizes the query order before it looks up its cache entry, so the header only tells clients what was always true.

The header is a specification draft, support differs per browser and per cache, and it does not replace query sorting in a reverse proxy such as Varnish or Fastly. A client that ignores it keeps treating a reordered query string as a different URL, which is the behaviour you have today.

Set your own value per policy under `headers.no_vary_search`, for example `no_vary_search: 'key-order, params=("gclid")'`. It is passed through verbatim, validated only for being a single line of printable ASCII. If the key is omitted from the policy, no `No-Vary-Search` header is sent, and any value a controller or plugin set earlier in the request is removed. Unlike `Cache-Control`, the header cannot be influenced by a `#[HttpCache]` attribute. The policy is its only source.

Never list parameters that change the rendered content, such as `p`, `order`, `search` or filter names. A client would then match a stored response against the wrong URL and show page 1 at a `?p=2` URL. Tracking parameters are safe, because reuse does not rewrite the document URL.

### Registering public OAuth clients

Public OAuth clients that may use the authorization code grant are configured under `shopware.api.oauth_clients`. Shopware ships `shopware-cli` with the loopback redirect URIs `http://127.0.0.1/callback` and `http://[::1]/callback`. Loopback URIs accept any port (RFC 8252), all other redirect URIs must match exactly. Additional clients are added per project:

```yaml
shopware:
    api:
        oauth_clients:
            my-tool:
                name: 'My Tool'
                redirect_uris: ['http://127.0.0.1/callback']
```

The lifetime of authorization codes is configurable with `shopware.api.auth_code_ttl` (default `PT5M`).

## App System

### Target validation can be disabled for local development

The new `shopware.app_system.enable_url_validation` option turns off app system and webhook target validation, including the HTTPS requirement, the private network checks and the DNS pinning. It defaults to `true` and is shipped as `false` for the `dev` environment, so local app and webhook endpoints work over HTTP and on private or unresolvable hosts without further configuration.

While it is `false`, `shopware.app_system.allow_unencrypted_traffic` and `shopware.app_system.allowed_private_ip_addresses` have no effect. Keep the validation enabled in production.

# 6.7.14.2

## Critical Fixes

### Product and promotion duplication works again

Duplicating products could fail because the request resubmitted the protected variant count. Promotion duplication failed for the same reason when it resubmitted the protected total and per-customer redemption counts.

Both duplication flows now succeed. Products keep their correct variant count, while duplicated promotions start with zero total redemptions and no per-customer redemptions instead of inheriting the usage of the original promotion.

# 6.7.14.1

## Security Fixes

### Self-service profile updates accept only an avatar link in `avatarMedia`

`PATCH /api/_info/me` now accepts `avatarMedia` only in the form `{"id": "<media-id>"}`. Every other payload is rejected with a `403` and the error code `FRAMEWORK__MISSING_PRIVILEGE_ERROR`.
### Newsletter subscriptions respect double opt-in

Newsletter subscription activation now consistently enforces the configured double-opt-in requirement.

### Aggregation identifiers reject unsafe characters

Aggregation names and range aggregation keys containing a backtick, question mark, colon, or control character are now rejected with a `FRAMEWORK__INVALID_AGGREGATION_QUERY` (HTTP 400).
### Password recovery and mail events are no longer delivered to webhooks

`user.recovery.request`, `customer.recovery.request`, `mail.before.send` and `mail.after.create.message` are no longer sent to webhooks and are removed from the generated webhook events reference. All of them stay available in Flow Builder.

App manifests subscribing to them keep validating until 6.8, so such apps can still be installed and updated. Doing so triggers a deprecation; from 6.8 the manifest is rejected.

An event opts out of webhook delivery with the `#[Shopware\Core\Framework\Webhook\NotHookable]` attribute.

### Session tokens and opt-in links are no longer sent to webhooks

The following values are no longer part of the webhook payload of their event:

- `contextToken` of `checkout.customer.login`
- `confirmUrl` of `checkout.customer.double_opt_in_registration` and `checkout.customer.double_opt_in_guest_order`
- `url` of `newsletter.register`

They stay available in Flow Builder, so `{{ contextToken }}`, `{{ confirmUrl }}` and `{{ url }}` keep working in mail templates.

A flow event value is kept out of webhook payloads by passing `[EventDataCollection::HIDDEN_FROM_WEBHOOK => true]` as the options argument of `EventDataCollection::add()`.

### Customer confirmation hashes are no longer included in API responses

Customer registration confirmation hashes are no longer included in API responses or webhook customer payloads. The internal registration confirmation flow is unchanged.

## Core

### `EventDataCollection` will become final

`\Shopware\Core\Framework\Event\EventData\EventDataCollection` will be declared `final` in Shopware 6.8.

## API

### User and integration cloning is no longer available

`POST /api/_action/clone/user/{id}` and `POST /api/_action/clone/integration/{id}` now return `403`. User and integration records can no longer be cloned through the Admin API.

# 6.7.14.0

## Features

### New "Automation" administration menu entry

Rule Builder and Flow Builder are now reachable from a dedicated top-level "Automation" menu entry. The existing "Settings > Automation" entries are unchanged.

### New app script hook `cookie-group-collect`

Apps can now modify or remove cookie consent groups and entries with an app script under `Resources/scripts/cookie-group-collect/`. The hook exposes the collected `cookieGroups` collection and the current sales channel context, and provides the `services.repository`, `services.store` and `services.config` script services. Scripts run after cookies from plugins and app manifests were collected, so an app can, for example, declare its cookies in the manifest and remove them when the related payment method is not active in the current sales channel — with full backwards compatibility, since older Shopware versions simply ignore scripts for unknown hooks.

### Order state history records where a state change came from

`state_machine_history` entries now carry a `sourceType` field holding the type of the API context source that triggered the transition (`admin-api`, `sales-channel` or `system`). A custom `ContextSource` contributes whatever its public `$type` property holds. The order detail page and the status history modal use it to show state changes that a customer made in the storefront as "Customer" instead of "System", so a cancellation by the customer can be told apart from one made by a plugin or an integration.

State changes that an administrator performs in a sales channel context, for example while creating an order in the Administration, are now attributed to that administrator instead of to the system.

## API

### Added experimental Store API snippet endpoint

Added new experimental Store API route `GET /store-api/snippet` (not part of the backwards compatibility promise yet, planned to be stable with v6.8.0), which returns the fully resolved snippets (translations) for the current sales channel context as a list of sets, each carrying a flat key-value map (`{"account.loginTitle": "Log in"}`). By default the list contains one set for the language of the `sw-language-id` header; the language fallback chain is merged server-side, so values are never null. The optional `prefixes` query parameter limits the result to namespace prefixes (e.g. `?prefixes=checkout,account`, at most 50 distinct prefixes per request), the optional `languageIds` query parameter fetches multiple sales channel languages in one request. Responses carry an `ETag` header and support `If-None-Match` revalidation, so headless frontends (e.g. Composable Frontends) can bake translations at build time and revalidate them cheaply at runtime.
### Number range admin action endpoints now require ACL privileges

Three admin action endpoints that previously only required authentication now enforce ACL privileges. Requests with tokens lacking the privilege receive a `403` with `FRAMEWORK__MISSING_PRIVILEGE_ERROR`:

* `GET /api/_action/number-range/reserve/{type}/{salesChannelId}` requires `number_range:read`. Without `preview=1` this endpoint permanently advances the number range state, so it was possible for any authenticated backend account to consume invoice, order, delivery-note and credit-note numbers and create gaps in the sequence.
* `GET /api/_action/number-range/{numberRangeId}/preview-pattern` and the deprecated `GET /api/_action/number-range/preview-pattern/{type}` require `number_range:read`.

Administration users are not affected: `number_range:read` is already part of the "Products viewer" and "Number ranges viewer" permissions, it is now also part of the "Orders editor" and "Customers creator" permissions — these are the roles whose users reserve document, order and customer numbers — and a migration grants it to existing roles that already hold one of those permissions. Integrations and API clients with manually assigned privilege lists must add `number_range:read` to their ACL role.

### Added new shop setting endpoint

Added new Store API route `GET /store-api/shop-settings`, which exposes the UI- and validation-relevant, non-sensitive subset of the system configuration (grouped into `general`, `loginRegistration`, `cart`, `listing` and `newsletter`) resolved for the current sales channel, so headless frontends (e.g. Composable Frontends) can render the shop consistently with the administration settings.
### Cache information includes registered indexers

`GET /api/_action/cache_info` now returns an `indexers` map containing the registered normal-refresh indexers and their optional child updaters. Administration clients can use this metadata when offering cache-index refresh controls; post-update-only indexers are excluded.

### Order recalculation and conversion endpoints now require ACL privileges

Thirteen admin checkout endpoints that previously only required authentication now enforce ACL privileges. Requests with tokens lacking the privilege receive a `403` with `FRAMEWORK__MISSING_PRIVILEGE_ERROR`:

* `POST /api/_action/order/{orderId}/recalculate`, `/product/{productId}`, `/creditItem`, `/lineItem`, `/promotion-item`, `/toggleAutomaticPromotions` and `/applyAutomaticPromotions`, plus `PATCH /api/_proxy/modify-shipping-costs`, `/api/_proxy/disable-automatic-promotions` and `/api/_proxy/enable-automatic-promotions`, require `order:update`.
* `POST /api/_action/order-address/{orderAddressId}/customer-address/{customerAddressId}` and `POST /api/_action/order/{orderId}/order-address` require `order_address:update`.
* `POST /api/_action/order/{orderId}/convert-to-cart/` requires `order:read`.

Administration users are not affected: `order:update` and `order_address:update` are part of the "Orders editor" permission that already gates every one of these actions in the order detail page, `order:read` is part of "Orders viewer", and the order creator role depends on both. Integrations and API clients with manually assigned privilege lists must add the respective privilege to their ACL role.

### User uniqueness validation endpoints now require user read access

The `POST /api/_action/user/check-email-unique` and `POST /api/_action/user/check-username-unique` endpoints now require the existing `user:read` privilege. Integrations and API clients that call these endpoints must add this privilege to their ACL role.

### Message queue admin endpoints now require ACL privileges

Three admin endpoints that previously only required authentication now enforce ACL privileges. Requests with tokens lacking the privilege receive a `403` with `FRAMEWORK__MISSING_PRIVILEGE_ERROR`:

* `POST /api/_action/message-queue/consume` and `POST /api/_action/scheduled-task/run` require the new `system:queue:process` privilege.
* `GET /api/_action/scheduled-task/min-run-interval` requires the existing `scheduled_task:read` privilege.

Administration users are not affected: both privileges are granted to every authenticated Administration user at runtime, because these endpoints back the admin worker that processes the message queue in every admin session. Integrations and API clients calling these endpoints must have the respective privilege added to their ACL role — the runtime defaults apply to Administration users only. External workers should keep using the `bin/console messenger:consume` and `scheduled-task:run` CLI commands, which are unaffected.

### Plugin filesystem metadata is read-only through the Admin API

The `plugin.path` and `plugin.managedByComposer` fields can no longer be created or changed through generic Admin API writes. Plugin discovery and extension management continue to maintain these values automatically. Integrations must not write plugin filesystem metadata directly.

### SEO admin action endpoints now require ACL privileges

Four admin action endpoints that previously only required authentication now enforce ACL privileges. Requests with tokens lacking the privilege receive a `403` with `FRAMEWORK__MISSING_PRIVILEGE_ERROR`:

* `PATCH /api/_action/seo-url/canonical` requires `seo_url:update`.
* `POST /api/_action/seo-url/create-custom-url` requires `seo_url:create`.
* `POST /api/_action/seo-url-template/context` and `GET /api/_action/seo-url-template/default/{routeName}` require `seo_url_template:read`.

Administration users are not affected: `seo_url:update` is now part of the "Products editor", "Categories editor", and "Landing pages editor" permissions in the role editor — these are the roles whose users write canonical URLs when saving — and a migration grants it to existing roles that already hold one of those permissions. The template privileges are already part of the system configuration permission that the SEO settings page requires. Integrations and API clients with manually assigned privilege lists must add the respective privilege to their ACL role.

### Increment and queue-stats admin endpoints now require ACL privileges

Seven admin endpoints that previously only required authentication now enforce ACL privileges. Requests with tokens lacking the privilege receive a `403` with `FRAMEWORK__MISSING_PRIVILEGE_ERROR`:

* `POST|GET /api/_action/increment/{pool}`, `POST /api/_action/decrement/{pool}`, `POST /api/_action/reset-increment/{pool}`, and `DELETE /api/_action/delete-increment/{pool}` require the new `increment:manage` privilege.
* `GET /api/_info/queue.json` and `GET /api/_info/message-stats.json` require the existing `message_queue_stats:read` privilege.

Administration users are not affected: `increment:manage` is granted to every authenticated Administration user at runtime (the endpoints back module-usage tracking, which runs in every admin session), and `message_queue_stats:read` already is such a default privilege. Integrations and API clients calling these endpoints must have the respective privilege added to their ACL role — the runtime defaults apply to Administration users only.

### Media action routes now enforce ACL privileges

The Admin API media action routes now enforce their corresponding ACL privileges. Clients must have `media:create` to upload new media, upload from a URL, or create an external media link; `media:update` to upload content to existing media or rename media; `media_thumbnail:create` or `media_thumbnail:delete` to add or remove external thumbnails; and `media:read` to use the media filename lookup route.

The V2 upload and upload-from-URL routes already required `media:create` through their media repository write, and the filename lookup route already required `media:read` through its repository query. The external-link, legacy upload and rename, and external-thumbnail add and delete routes now enforce permissions that their system-scoped DAL writes did not previously require. Integrations and users that call those routes must update their ACL role.

### Template rendering endpoints require update privileges

The `POST /api/_action/product-export/preview` and `POST /api/_action/product-export/validate` endpoints now require the `product_export:update` ACL privilege. The `POST /api/_action/mail-template/simulate` endpoint now requires `mail_template:update`. Admin API integrations and users that use these endpoints must be granted the respective existing privilege.

### Admin action endpoints now require ACL privileges

Four admin action endpoints that previously only required authentication now enforce ACL privileges. Requests with tokens lacking the privilege receive a `403` with `FRAMEWORK__MISSING_PRIVILEGE_ERROR`:

* `POST /api/_action/sso/invite-user` requires the existing `user:create` privilege.
* `POST /api/app-system/shop-id/change` requires the new `system:app:change` privilege.
* `POST /api/_action/trigger-event/{eventName}` requires the new `flow:dispatch` privilege.
* `POST /api/_action/extension-sdk/run-action` requires `app.all` or the app-specific `app.{appName}` privilege.

The new privileges are part of the existing "Plugin maintain" (`system:app:change`) and "Flow editor" (`flow:dispatch`) permissions in the Administration role editor, and a migration grants them to roles that already hold those permissions — existing admin users keep access without manual changes. Integrations calling these endpoints must have the respective privilege added to their ACL role.

### `sw-expect-packages` is rejected on endpoints that do not require authentication

The `sw-expect-packages` header is no longer evaluated on API endpoints that do not require authentication, because the failure messages disclose the installed versions of Shopware and its dependencies. Sending it to such an endpoint now returns `417` with the new error code `FRAMEWORK__API_EXPECTATION_NOT_SUPPORTED` instead of evaluating the constraint. Affected endpoints include `GET /api/_info/health-check`, `POST /api/oauth/token`, `GET /api/app-system/shop/verify`, and the `POST /api/_action/user/user-recovery` routes.

Send the header with an authenticated Admin API request, where the behaviour is unchanged: a violated constraint still returns `417` with `FRAMEWORK__API_EXPECTATION_FAILED` and the installed version. Clients that set the header as a default on their HTTP client must remove it from unauthenticated calls — most importantly from the token request, which otherwise fails before the token is issued. Requests that do not send the header are unaffected.

### Store API schema documents cart totals as a separate `CartPrice` component

The Store API OpenAPI schema previously documented item prices and cart totals as one `CalculatedPrice` component, which marked the cart-level fields `netPrice`, `positionPrice`, `rawTotal`, and `taxStatus` as required on item prices such as `product.calculatedPrice` and `lineItem.price`. The schema now contains a dedicated `CartPrice` component used for `cart.price` and `order.price`, while `CalculatedPrice` only documents the fields item prices actually contain. The `taxStatus` enum also includes the previously missing `gross` value. API responses are unchanged; only clients generated from the schema are affected and now match the actual payloads.

### Store API no longer offers shipping methods without a usable price

`onlyAvailable=1` no longer returns active shipping methods whose prices cannot resolve a cost: an empty matrix, or rows that all lack currency values. One usable row is enough. Requests without the flag are unchanged.
### Sales channel language list validation compares against the incoming default language

Assigning a new `languageId` to a sales channel and removing the previous default language from its `languages` list in the same write is now accepted. It previously failed with `SYSTEM__CANNOT_DELETE_DEFAULT_LANGUAGE_ID`, and the two steps had to be sent as separate requests.

Removing the language that the same write assigns as the new default is now rejected with that error code instead of being applied. Such a write previously succeeded and left the sales channel with a default language that was missing from its language list.

## Core

### Document V1/V2 file compatibility

Document V1 and Document V2 can now open and download each other's files, including legacy files in the V2 archive download.

### An active shipping method must keep at least one usable price

Removing, reassigning or emptying the last usable `shipping_method_price`, or activating a method without one, now returns a `400` (`active_shipping_method_without_price`). Creating a method without prices still works. To remove a matrix, deactivate the method in an earlier request first.

Replace a matrix in a single request, so the method is never priceless in between:

```json
[
  { "key": "delete-prices", "entity": "shipping_method_price", "action": "delete", "payload": [{ "id": "…" }] },
  { "key": "write-prices", "entity": "shipping_method_price", "action": "upsert", "payload": [{ "id": "…", "shippingMethodId": "…", "calculation": 1, "quantityStart": 0, "currencyPrice": [{ "currencyId": "…", "net": 0, "gross": 0, "linked": false }] }] }
]
```

### E-invoice line positions state the correct price base quantity

ZUGFeRD invoices previously wrote the product's purchase unit (`product.purchaseUnit`, the package content used for base price display) as the item price base quantity (BT-149). Recipients validating against EN16931 saw `PEPPOL-EN16931-R120` violations for every line whose product has a purchase unit other than 1, and Peppol access points may have rejected such invoices. Line positions now always state a base quantity of 1, matching the per-unit item net price. Additionally, the item net price (BT-146) is now written with 4 decimals instead of 2, so the line amount calculation stays within the rule's rounding tolerance for higher quantities.
### New shop settings route classes
- Added `Shopware\Core\System\SystemConfig\SalesChannel\AbstractShopSettingsRoute` as a decoratable extension point.
- Added `Shopware\Core\System\SystemConfig\SalesChannel\ShopSettingsRoute`.
- Added `Shopware\Core\System\SystemConfig\SalesChannel\ShopSettingsRouteResponse` and the structs `ShopSettings`, `ShopGeneralSettings`, `ShopLoginRegistrationSettings`, `ShopCartSettings`, `ShopListingSettings`, `ShopNewsletterSettings` in the same namespace.
### Plugins can customize version cleanup

Plugins can subscribe to the new `CleanupVersionEvent` to protect version records from scheduled cleanup. The event provides the cleanup cutoff through `getCleanupTime()`, allowing plugins to apply retention rules consistently with the scheduled cleanup task.
### Force thumbnail regeneration and deletion via `--force`

The `media:generate-thumbnails` command now accepts a `--force` (`-f`) option that regenerates thumbnails for all configured sizes even when a thumbnail already exists — for example after changing the thumbnail quality or sizes of a media folder. The option works with both synchronous and `--async` execution. Previously, existing thumbnails were always skipped.

Note that regenerated thumbnails are written to the same physical path, so their URLs do not change: browsers and CDNs may keep serving the previously cached files until their cache expires or is invalidated manually.

The `media:delete-local-thumbnails` command also accepts a new `--force` (`-f`) option that deletes all thumbnail records and files even when remote thumbnails are disabled — previously the command refused to run in that case. The command now removes the whole physical thumbnail directory, which also cleans up orphaned files without a database record (e.g. left behind after their media was uploaded again), and prints the number of deleted files. Note that the storefront is missing thumbnails until they are regenerated; prefer `media:generate-thumbnails --force` to replace them without such a gap.

A new `--orphans` (`-o`) option deletes only those orphaned files. Referenced thumbnails and their records are kept, so this cleanup is safe in every setup and works regardless of the remote thumbnail configuration. The two options cannot be combined.

`ThumbnailService::updateThumbnails()` accepts a matching optional `$force` argument; classes overriding this method must add the parameter with Shopware 6.8 (see `UPGRADE-6.8.md`).
### New `Criteria::resetFields()` and `Criteria::resetExcludedFields()`

`Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria::resetFields()` drops an allowlist added via `addFields()`, `Criteria::resetExcludedFields()` drops a denylist added via `excludeFields()`. Both selections are mutually exclusive, so the new methods also allow switching a criteria from one to the other.

They affect the database read, unlike `includes` and `excludes`, which only shape the API response.

### Failed payment mail flow

Shopware now ships a default Flow Builder flow, flow template, and mail template for `state_enter.order_transaction.state.failed`.

### GARAN commercial guarantee label and EU legal guarantee notice

- Products get a new `guaranteeMonths` field for an optional commercial durability guarantee beyond the statutory two years (must be empty, or a half-year value greater than 24 months).
- New Store API route `GET /store-api/product/{productId}/garan-label` renders the EU-harmonised GARAN label as SVG (full and nested variants) for products with a manufacturer and complete label data.
- New Twig filters `sw_garan_label`, `sw_garan_label_nested`, `sw_garan_label_data_uri`, `sw_garan_label_nested_uri`, `sw_garan_label_duration` render the label as inline SVG or as a base64 `data:` URI — the latter for mail clients, which strip inline `<svg>` markup.
- Separately, new Store API route `GET /store-api/legal-guarantee-notice` renders the EU-harmonised statutory legal guarantee notice, translated into all 24 official EU languages, toggleable via the new `core.cart.showLegalGuaranteeNotice` system config, and exposed via `sw_legal_guarantee_notice` / `sw_legal_guarantee_notice_link` Twig filters.
- Both labels/notices are wired into the storefront (checkout confirmation, buy-widget, cart line items) and into the Administration product detail page (new guarantee form).
- The `order_confirmation_mail` template is updated to include both the GARAN label (as a data URI) and the legal guarantee notice link. **This update only applies to shops whose order confirmation mail template is still the unmodified system default** — i.e. new installations, and existing shops that never edited that template. Merchants who have customized their order confirmation mail template must add `{{ nestedItem.productId|sw_garan_label_nested_uri(context) }}` and `{{ context.languageId|sw_legal_guarantee_notice_link }}` to their template manually if they want these notices.

### Category and SEO URL indexing cause fewer database deadlocks

Concurrent category writes through the Sync API frequently hit InnoDB deadlocks in the SEO URL and child-count updaters (`1213 Deadlock found when trying to get lock`). Three changes reduce the lock footprint while keeping the default `REPEATABLE READ` isolation: the `seo_url` table is written with `INSERT ... ON DUPLICATE KEY UPDATE` instead of `REPLACE INTO`, so a colliding row is updated in place — keeping its `id` and `created_at` — instead of being deleted and re-inserted with the wide next-key locks that `REPLACE` takes on both unique indexes; rows whose `is_deleted` flag already holds the target value are no longer rewritten; and child counts are computed with a non-locking read followed by a primary-key-only update instead of a self-joined update. No configuration or database changes are required.

### Deprecated XML configuration

Loading Symfony configuration from XML files is deprecated for Shopware bundles, plugins, and the project-level `config/` directory of an installation, and will stop working with Shopware 6.8, because Symfony 8 removes XML configuration support entirely. This covers service definitions (`Resources/config/services.xml`, `services_test.xml`, `config/services.xml`), route definitions (`Resources/config/routes.xml`, `routes_<env>.xml`, `routes_overwrite.xml`, and any XML file below a `routes/` config directory), and package configuration (`packages/**/*.xml`). Symfony already logs a runtime deprecation for every loaded XML file since Symfony 7.4; Shopware now additionally reports which file — and for bundles and plugins, which bundle — is affected. Shopware-specific XML formats such as `config.xml`, `custom-fields.xml`, or app manifests are not affected.

**Plugin authors:** migrate your `services.xml` to `services.php` using Symfony's `ContainerConfigurator` and your `routes.xml` to `routes.php` using the `RoutingConfigurator`; package configuration can move to YAML or PHP. PHP configuration has been fully supported by the plugin system for years, service ids and wiring stay identical, and both formats can coexist during the transition. YAML definitions remain supported. See the migration example in `UPGRADE-6.8.md`.

### Document templates use the DocumentV2 VAT display condition behind the 6.8 feature flag

The document templates now use the shipping-based `intraCommunityDelivery` condition for displaying VAT information when the `v6.8.0.0` feature flag is active, matching the DocumentV2 document generation path. With the feature flag disabled, the existing billing-address and configured delivery-country behavior remains unchanged. Extensions and themes that render or assert the legacy document templates should test their output with the feature flag enabled before upgrading to Shopware 6.8.

### Line item rule conditions only evaluate product line items

Product specific line item rule conditions (manufacturer, category, tags, properties, dimensions, stock, list price, and similar) now skip non-product goods such as custom product options. Those line items carry no product data, so evaluating them could produce false matches.

### `EntitySearchResult` retains its entity name in v6.8.0

`EntitySearchResult` keeps the `$entity` constructor argument, property, and `getEntity()` method in v6.8.0. Removing the constructor argument would not have provided a forward-compatible migration path: extensions could not construct a result today that also works after the major update. The required call-site changes were therefore disproportionate to the benefit.

The property becomes `readonly`; use the constructor rather than the deprecated `setEntity()` method to provide the entity name. For a non-empty collection, the constructor asserts that the supplied entity name matches the collection's entity name.
### Media path cache busting is configurable

The new `shopware.cdn.path_cache_buster` setting defaults to `true`, preserving timestamped media paths. Set it to `false` to keep paths stable for future media uploads and replacements while retaining `?ts=` query-string cache busting. Configure the CDN to include query strings in its cache key. Existing media paths are not migrated.

### `product-export:generate --force` now regenerates scheduler-managed exports

`--force` promises to ignore the cache and force generation, but for scheduler-managed exports it was a no-op. This aligns the flag with its documented behavior.

### Elasticsearch index updates schedule a reindex when analysis settings change

When updating an Elasticsearch/OpenSearch mapping references an analyzer/normalizer that the live index's analysis settings do not define (for example after an update introduced a new analyzer), `putMapping` fails with `analyzer [...] has not been configured in mappings`. Analysis settings are fixed at index creation and cannot be added to a live index, so this is now handled like the other unrecoverable mapping errors: the affected entity is scheduled for a reindex into a freshly created index, which rebuilds it with the current analysis settings instead of leaving the outdated mapping in place.

### Built-in translation system configurable via `shopware.translation`

The built-in translation system's configuration (previously only editable by decorating `AbstractTranslationConfigLoader`) can now be overridden through the standard Symfony configuration in `config/packages`. Add a `shopware.translation` section to override individual options; any option left unset falls back to the shipped defaults in `translation.yaml`:

```yaml
# config/packages/translation.yaml
shopware:
    translation:
        repository_url: 'https://example.com/translations'
        metadata_url: 'https://example.com/crowdin-metadata.json'
        community_translations_url: 'https://translate.shopware.com'
        documentation_url_snippet_key: 'sw-settings-language.addModal.docsUrl'
        completeness_threshold: 90
        plugins:
            - 'MyPlugin'
        excluded_locales:
            - 'de-DE'
            - 'en-GB'
        pseudo_locales:
            - 'ach-UG'
        plugin_mapping:
            - plugin: 'MyPlugin'
              name: 'MySnippetName'
        languages:
            - name: 'Deutsch'
              locale: 'de-DE'
```

List options (`plugins`, `excluded_locales`, `pseudo_locales`, `plugin_mapping`, `languages`) replace the shipped default entirely rather than merging; provide the full list you want. Setting a list to `[]` clears the shipped default. Decorating `AbstractTranslationConfigLoader` continues to work; a decorator that fully replaces `load()` bypasses these config overrides.

### Product export body media URLs are RFC 3986 encoded

Product export body templates now receive RFC 3986-encoded `MediaEntity::url` and `MediaThumbnailEntity::url` values from their data context. This applies to media URLs such as `product.cover.media.url` and `product.media.*.media.url` in built-in and custom body templates, so feeds such as Google Merchant Center exports can use them without manually encoding their paths.

Other URL-valued strings, including custom fields, are unchanged. Custom body templates that render those values can explicitly encode them with the `sw_encode_url` Twig filter.

### Community translations auto-update can be configured per language

The `translation.update` scheduled task (`UpdateTranslationsTaskHandler`) refreshes the community translations of installed languages. It can now be controlled per language via the new `translationAutoUpdate` flag.

* The `language` entity gains a boolean `translationAutoUpdate` field (API-aware, **enabled by default**). A migration adds the `language.translation_auto_update` column automatically, defaulting to on, so existing languages keep being updated as before.
* Only linked languages are considered: a language flagged for auto-update whose translation is not installed, or whose locale is not part of the translation set (for example built-in or custom languages), is ignored and never triggers a request.
* The flag can be toggled per language on the Administration language detail page ("Snippet updates" card), letting shops opt individual languages out of automatic updates.

### Product migrations no longer fail on MySQL 8.4 with non-standard foreign keys

Migration DDL now retries once with `restrict_fk_on_non_standard_key` relaxed when MySQL 8.4 rejects a statement through MySQL bug [#118151](https://bugs.mysql.com/bug.php?id=118151). The `MigrationStep` DDL helpers do this automatically; raw DDL statements in extension migrations should go through `MigrationStep::executeDdlStatement()`. The method is `@internal` only because it will be removed once MySQL fixes the bug; it is safe to call in the meantime.

### Polyfill packages are installed as declared dependencies

The `shopware/core` and `shopware/platform` package manifests no longer replace Symfony polyfill packages or `paragonie/random_compat`. Composer now installs the polyfills required by the resolved dependency graph instead of treating them as supplied by Shopware. Extension projects that depend on these packages continue to work; their production dependency tree can gain the required polyfill packages. Projects that guarantee the required native PHP functionality can add relevant packages to their own root `replace` section to avoid installing them and reduce their vendor directory size; they must not replace `symfony/polyfill-mbstring`, which Core requires for `mb_ltrim()` on PHP 8.2 and 8.3.

### OpenAPI generation uses swagger-php 6.4

Shopware now requires `zircote/swagger-php` 6.4 for OpenAPI 3.2 generation.
Most extensions are not affected: OpenAPI annotations and attributes continue to be read by swagger-php 6, and extensions that only define `OpenApi\Annotations` or `OpenApi\Attributes` metadata usually do not need code changes.

Extensions or development tools that call swagger-php programmatically should check for removed v4/v5 APIs such as `OpenApi\Generator::scan()` and `OpenApi\Util::finder()`.
The migration is usually straightforward because the instance API `OpenApi\Generator::generate()` is available in swagger-php 4, 5, and 6.
See `UPGRADE-6.7.md` for concrete examples.

### Locale-aware sorting for product property group options

`Shopware\Core\Content\Product\AbstractPropertyGroupSorter::sort()` is deprecated and will be removed with Shopware 6.8. Use the new `sortUsingLocaleCode()` method instead, which sorts property group options using locale-aware (ICU) collation.

### MCP server no longer requires the `MCP_SERVER` feature flag

The MCP server is now always enabled. The `MCP_SERVER` feature flag has been removed, so the `/api/_mcp` and `/store-api/_mcp` endpoints are available without setting any flag. The MCP classes stay marked `@experimental` until 6.8.0, so the API may still change before then.

### MCP entity tools validate association read privileges

The experimental MCP tools `shopware-entity-read`, `shopware-entity-search`, and `shopware-entity-aggregate` now validate the supplied criteria with the same association ACL checks as the Admin API. Loading, filtering, sorting, or aggregating over an association now requires the `<association-entity>:read` privilege in addition to the top-level `<entity>:read` privilege — for example, reading `order` with the `orderCustomer` association requires both `order:read` and `order_customer:read`. Integrations that relied on the missing check must add the association read privileges to their ACL role; requests without such criteria are unaffected.
### MCP tools can be enabled per session through toolsets

The experimental MCP server now advertises only its default meta-tools until a client enables additional toolsets for the current MCP session. Clients can call `shopware-toolsets-list` to inspect available toolsets and `shopware-toolset-enable` to enable one. Enabling a toolset emits `notifications/tools/list_changed` so clients that support MCP list-change notifications can refresh `tools/list`.

Tool execution is still bounded by the configured MCP allowlist. Enabling a toolset only changes which allowlisted tools are advertised for that session.

### MCP clients are notified when app capabilities change

The experimental MCP server now queues `notifications/*/list_changed` messages for active sessions when an app's MCP tools, resources, or prompts change (install, update, activation, deactivation, deletion), so clients can refresh their discovered capabilities.

### MCP tools can be discovered on demand

A fresh MCP session advertises only the three server-owned discovery meta-tools in `tools/list`: `shopware-tool-search`, `shopware-toolsets-list`, and `shopware-toolset-enable`. Every other tool is deferred and reachable in two ways: `shopware-tool-search` returns relevant tool definitions inline for a free-text query, and `shopware-toolset-enable` enables a whole toolset for the session (see the toolset section above). Tool visibility is derived solely from the tool's group — the `discovery` group is the always-advertised surface — so a tool opts into the default surface via `#[McpToolGroup('discovery')]`, not a per-tool flag.

The per-integration MCP allowlist remains the call-time security boundary. `shopware-tool-search` only returns tools that are already allowed for the current integration, and tools outside the allowlist remain uncallable.

### MCP list responses apply allowlists before pagination

MCP `tools/list`, `resources/list`, and `prompts/list` responses now apply the current integration allowlist before protocol pagination is calculated. Clients using `nextCursor` receive full pages of allowed capabilities instead of pages that may be partially or completely empty because hidden capabilities were filtered after paging.

### MCP tools expose a group for operator-facing selection

MCP tool metadata now includes a `group` value in the `/_action/mcp/tools` and `/_action/mcp/capabilities` responses. The Administration MCP allowlist UI and `bin/console debug:mcp` use this value to group tools for operators without changing tool names or call behaviour.

Tools without an explicit group derive one from the longest name prefix they share with another tool at a hyphen boundary, so tools such as `swag-my-plugin-orders` and `swag-my-plugin-products` use `swag-my-plugin` without being combined with tools from another `swag-*` extension. Existing core, plugin, and app tools continue to work.

### SEO URLs for headless sales channels

Headless (API type) sales channels can now generate SEO URLs and be used for product export feeds. Products, categories and landing pages generate SEO URLs for headless channels via dedicated store-api routes (`store-api.product.detail`, `store-api.category.detail`, `store-api.landing-page.detail`).

- The `seo_url_template` entity gained an `is_headless` flag that discriminates the storefront (`frontend.*`) and headless (`store-api.*`) route families. Storefront channels resolve the non-headless templates, headless channels the headless ones — the two inheritance chains are kept separate.
- Three default `store-api.*` templates are seeded (one per entity), mirroring the relative template of their storefront counterpart. Headless channels inherit these defaults just like storefront channels inherit the `frontend.*` defaults; the resolved path is prefixed with the host of the external storefront domain. A per-channel template may be an absolute URL (`https://…`), which is then used as-is.
- The `sales_channel_domain` entity gained an `is_external_storefront` flag (default `false`). For headless sales channels, SEO URLs are only generated for domains flagged as external storefront, and the resolved relative path is prefixed with that domain's URL (one SEO URL per matching domain). The flag can be set per domain in the Administration when editing a headless sales channel's domains.
- Product export feeds now accept both *Storefront* and *Headless* sales channels.

### New BC-change attributes for planned API changes

Shopware previously used `@deprecated tag:vX.Y.Z - reason:*` PHPDoc annotations to document planned backwards-compatibility-affecting changes that are not actual deprecations, such as return type narrowing, new optional parameters, or classes becoming internal or final. In plugin projects these annotations surfaced as `Call to deprecated method` errors in static analysis, although there is no replacement API to migrate to.

Such changes are now documented with dedicated PHP attributes under `Shopware\Core\Framework\Deprecation\BCChange`, for example `#[ReturnTypeNarrowing]`, `#[NewOptionalParameter]`, or `#[BecomesFinal]`. For your project this means:

* Static analysis no longer reports deprecation errors for core methods that merely carry a BC-planning note, so these errors disappear from your pipelines without configuration changes.
* A `@deprecated` annotation on core code is now always an actual deprecation: the functionality will be removed or replaced, and you should migrate as described in the annotation.
* When a core symbol you use carries a BC-change attribute, the attribute tells you whether your project can be affected: attributes implementing `CallSiteCompatibilityChange` concern code *calling* the symbol (for example a parameter type being narrowed, or a parameter you pass as a named argument being renamed), attributes implementing `ExtenderCompatibilityChange` concern classes in your project that *extend or override* the symbol (for example a return type being narrowed or a class becoming final). Each attribute states the version in which the change happens and the new declaration, so you can prepare ahead of the next major.
* If your code does not use the annotated symbol in the affected way, there is nothing to do.

All existing `reason:*` BC-planning annotations in the core have been migrated to these attributes; the remaining `@deprecated` annotations are actual deprecations.

### Product export scheduling decoupled from the cache timestamp

Cron-driven product export generation no longer derives the next run from `generatedAt`, which also anchors the cache validity of the generated feed file. A new `nextGenerationAt` field on the `product_export` entity is set when the first export chunk starts, and the scheduler prefers it over the legacy `generatedAt` + interval calculation. This keeps the schedule anchored to the export start time without making storefront requests treat in-flight exports as stale. The database column is added automatically by a migration; exports generated before the update fall back to the previous `generatedAt`-based scheduling until their next run. No action is required.

### `debug:mcp` lists Store API capabilities

`bin/console debug:mcp` was wired to the Admin MCP server only, so no capability of the Store API MCP server (`/store-api/_mcp`) appeared in its output, and looking one up by name reported "No capability found". Store API tools registered with `shopware.store_api_mcp.tool` were therefore invisible to the standard debugging command.

The command now inspects both MCP servers and groups the output per server, with every section heading naming the server it belongs to (`Store API: Tools (17)`). A new `--scope` option limits it to one of them:

```bash
bin/console debug:mcp                          # both servers
bin/console debug:mcp --scope=store-api        # /store-api/_mcp only
bin/console debug:mcp --scope=api              # /api/_mcp only
bin/console debug:mcp shopware-store-api-context
```

Looking up a capability by name resolves across both servers and the detail view names the owning server. `--integration` still applies to the Admin server only, because integration allowlists are not evaluated for Store API requests; a note points this out when both servers are listed.

### Whole-phrase product-search matches rank higher

Elasticsearch product search now adds an explicit phrase-proximity boost for multi-word searches, weighted above single-word matches. A product whose field contains the full search phrase in order now ranks above one that only contains the individual words scattered around. The same documents still match — this only re-ranks — but `_score` values and borderline orderings shift, which can affect a configured `core.search.minScore`. The per-match-type boosts are configurable via `elasticsearch.search.boost.*`.

### Product export pagination changed to keyset; `getTotal()` deprecated

The product export now paginates products by an `autoIncrement` keyset cursor instead of `LIMIT`/`OFFSET`, removing the `getTotalCount()` timeout on large catalogs.

- `ProductExportResult::getTotal()` and its `$total` constructor argument are deprecated; the export no longer computes a grand total. Use `hasNextBatch()` and `getOffset()` instead.
- The read buffer size is now configurable via `shopware.product_export.read_buffer_size` (default 200). Raise it to reduce per-batch overhead, lower it if a batch hits the worker memory limit.

### `SalesChannelRepositoryIterator` supports autoIncrement keyset pagination

`SalesChannelRepositoryIterator` now seeks by an `autoIncrement` keyset instead of `OFFSET` when the entity has an autoIncrement field and the criteria defines no sorting (mirroring `RepositoryIterator`); a criteria with its own sorting keeps offset iteration. `SalesChannelRepository::getDefinition()` was added for parity with `EntityRepository`.

### Cross-selling by dynamic product group excludes the whole variant family

A cross-selling that uses a dynamic product group no longer returns the product it is displayed on. For variants, the complete variant family is excluded — the currently viewed variant, its parent, and all sibling variants — because variant grouping and main variant resolution would otherwise resolve a sibling back to the viewed product. Previously only the product the cross-selling is assigned to was excluded, which had no effect on variants that inherit their cross-sellings from the parent.

Cross-sellings with a manual product assignment are unchanged. Extensions that need the old result can adjust the criteria in `ProductCrossSellingStreamCriteriaEvent`.
### Changing an SEO URL template regenerates the existing SEO URLs

Writing the `template` field of a `seo_url_template` row now regenerates the SEO URLs of the affected route automatically, instead of leaving them on the old template until the SEO indexer is run manually. The new `SeoUrlTemplateChangeSubscriber` queues `SeoUrlTemplateIndexingMessage` on the `async` transport, and the handler walks the route's entities in batches of 250, chaining one message per batch.

This affects every write path, not just Settings > Shop > SEO:

- Both storefront routes (registered in the `SeoUrlRouteRegistry`) and headless store-api routes (tagged `shopware.entity.seo_url.route`) are covered.
- Writes that do not change the stored `template` value do not queue anything: update commands request a DAL change set, so an idempotent Sync API push of an identical template stays inert. Inserts with an empty or `null` template are skipped as well.
- Extensions and deployment scripts that write `seo_url_template` rows on every install or update will therefore queue a full regeneration pass for the affected route each time. Guard such writes with a value comparison if that is not intended.

### Newsletter route methods keep the `StoreApiResponse` return type

`subscribeWithResponse()`, `confirmWithResponse()` and `unsubscribeWithResponse()` keep
`StoreApiResponse` as their return type in the abstract newsletter routes, in the next major as well.
This withdraws the return type change announced with 6.7.9.0.

A decorator that puts its logic in these methods answers with the response containing the `status`
field, and keeps working on 6.8, where the deprecated `subscribe()`, `confirm()` and `unsubscribe()`
are removed. Those are still required in 6.7 and have to answer with `NoContentResponse`.
### Admin search falls back to the database for entities without an Elasticsearch admin indexer

With Elasticsearch for the Administration enabled, `POST /api/_admin/es-search` silently returned no results for entities that have no admin search indexer, because those entities were dropped from the request. They are now searched over the DAL instead, so an entity registered in the Administration search (`searchTypeService.upsertType()` or a module `defaultSearchConfiguration`) is findable without shipping an indexer. Registering an `AbstractAdminIndexer` for the entity is still the faster option.

### Admin Elasticsearch listings fall back to the database on deep pagination

Admin Elasticsearch searches (`ENABLE_OPENSEARCH_FOR_ADMIN_API`) now fall back to the database searcher when a request's `offset + limit` exceeds the configured admin index `max_result_window`, instead of sending a request that OpenSearch rejects with `Result window is too large`. This previously broke listings such as the customer grid when jumping to a deep or last page.

## Administration

### Admin Worker loads correctly when the Administration is hosted under a base path

The Vite `asset-path-plugin` now also prefixes the literal `Worker`/`SharedWorker` script URLs that Vite bakes into the Administration bundle with `window.__sw__.assetPath`, the same prefix that is already applied to every other admin asset through the `assetsURL()` helper. Previously these worker URLs were emitted as absolute paths against the domain root (e.g. `new SharedWorker("/bundles/administration/administration/assets/adminWorker-*.js")`) and never passed through `assetsURL()`, so on any Shopware install served from a subdirectory / base path — including Shopware-hosted staging environments mounted under a subpath such as `/staging` — the Admin Worker's `SharedWorker` failed to load (404 against the domain root instead of the base path). This broke admin-worker-driven message-queue and scheduled-task processing in the Administration. Operators running the Administration under a base path now get a working Admin Worker; no action is required.

### Vue Single File Components for Administration extensions

Administration components can now be written as Vue Single File Components. `.vue` files were previously not supported at all: components were registered through the component factory with Twig templates, and there was no way to author or override one as an SFC.

A build-time transform lowers these files onto the Composition-API extension system before Vue compiles them, so an override receives the base component's state instead of replacing its implementation. It runs in every extension build — no configuration needed in your plugin.

Filename decides both identity and role: `sw-my-component.vue` (or `sw-my-component/index.vue`) declares the base component `sw-my-component`, and `sw-my-component.override.vue` overrides it. Two markers declare the extension surface, and both are mandatory in their mode — pass an empty object when there is nothing to declare:

```vue
<!-- sw-my-component.vue -->
<script setup lang="ts">
import { ref } from 'vue';

const count = ref(0);
const internalValue = ref('private');

swDefinePublic({ count });   // `count` is overrideable, `internalValue` is not
</script>
```

```vue
<!-- sw-my-component.override.vue -->
<script setup lang="ts">
import { computed } from 'vue';

const previousState = useSwPreviousState();
const count = computed(() => previousState.count.value * 2);

swDefineOverride({ count });
</script>
```

A few things to know before you start:

* **Every `.vue` file in your own source needs a `<script setup>` block.** A plain `<script>` (Options API) SFC or a template-only SFC is rejected at build time, because the markers that make a component extendable only exist in `<script setup>`. Options-API components continue to work as before through the component factory; this applies to `.vue` files only. SFCs inside `node_modules` are exempt — a dependency's components are not yours to make extendable.
* **An override only works when the base component is itself native-setup.** `sw-my-component.override.vue` extends a base declared with `swDefinePublic()`; it cannot override a component registered through the component factory (Twig / Options API). The base must be authored as a native-setup SFC for `useSwPreviousState()` and the override to resolve.
* **The API is experimental until 6.8.0.** It is marked `@experimental stableVersion:v6.8.0` and may still change.

Rejections surface in your editor as well as in the build: the `valid-shopware-setup` ESLint rule runs the same validation, and `build/vue-setup-transform/templates/custom-plugin-workspace` contains ESLint and TypeScript templates to copy into `custom/` for local plugin development. Full authoring reference: `src/Administration/Resources/app/administration/technical-docs/03-extensibility/07-native-setup-authoring.md`.

### SFC migration codemod now emits native setup components

The `codemod:sfc-migration` developer tool has been rewritten to output the native setup SFC format (`<script setup>` with `swDefinePublic`) instead of the previous `createExtendableSetup()` form, which the build toolchain no longer accepts. The default remains a read-only preview; `--write` creates validated Vue drafts only. Replacing an eligible legacy entry point requires the separate explicit `--replace-originals` option, and Twig templates are retained.

What changed for users of the tool: every generated file must pass the build transform and Vue's compiler before it is written; components that convert only partially receive a `.vue` draft with `TODO(sfc-migration)` comments while their original `index.js` + `.html.twig` stay in place and keep working; components using `mixins` or `Component.extend()` are skipped and reported instead of receiving an Options API `<script>` fallback, which the build now rejects. See `src/Administration/Resources/app/administration/scripts/codemods/sfc-migration/README.md`.

### System config forms show validation errors for the selected sales channel scope

Extension and app configuration forms, and any settings page built on `sw-system-config`, now display server-side validation errors on the field that caused them, for the sales channel selected in the scope switcher. Previously these errors were returned by `POST /api/_action/system-config/batch` but did not reach the field: for sales-channel-specific scopes they were stored under a key that did not match the lookup, the lookup only ever used the initially passed scope, and most field types were never passed the error at all. If your `config.xml` uses `required`, `minLength`, `maxLength`, `min`, `max` or `dataType`, merchants now see why a save was rejected on the scope they have selected. No API changes; the error resolver and error store remain `@private`. (shopware/shopware#18741)
### System config component exposes the selected sales channel scope

The `sw-system-config` component now exposes which sales channel is selected in its scope switcher. The value is seeded from the `salesChannelId` prop and afterwards follows the switcher; later changes to the prop are ignored. It is `null` while the global scope is selected.

The value is available on two surfaces, because they reach different consumers:

* Slot props: the `card-element`, `beforeElements` and `afterElements` slots receive an additional `currentSalesChannelId` prop, and `card-element-last`, which had no slot props, now provides it too. A template override that replaces one of these slots keeps its own copy of the `v-bind` expression and will not see the new prop until it is re-synced against this version.
* Injection: descendants of the component, in particular custom components rendered through a plugin's `config.xml` component elements, can inject the value. Use the defaulted forms below, so your component stays warning-free and crash-free when it renders outside a system config form. With the default in place, a component rendered outside the form reads the same value as the global scope:

```js
// Options API: the injected value is unwrapped, read it directly
inject: {
    swSystemConfigCurrentSalesChannelId: { default: null },
},

// Composition API: you receive the ref itself, read `.value`
const salesChannelId = inject('swSystemConfigCurrentSalesChannelId', ref(null));
```

The provided value is a read-only computed ref. Note that the form body is torn down and rebuilt while the configuration of a not yet visited sales channel loads, so embedded components must not assume instance continuity across a switch.

Existing slot usages keep working unchanged. Previously, following the switcher required traversing `$parent` into private component state or overriding `sw-system-config` itself, both of which break across Administration refactors. (shopware/shopware#18731)
### Conditional visibility for app-registered tabs

`sw.ui.tabs('<position>').addTabItem()` now accepts an optional `visible` boolean, so an app can show or hide its own registered tab depending on the current context (for example the currently opened entity). When omitted, the tab is shown as before, so existing extensions are unaffected.

Re-calling `addTabItem()` for the same `componentSectionId` now updates the existing entry (label and visibility) instead of adding a duplicate, so an app can toggle a tab's visibility for the current context by re-registering it.

```javascript
sw.ui.tabs('sw-order-detail').addTabItem({
    label: 'my-plugin.tabTitle',
    componentSectionId: 'my-plugin-tab',
    visible: order.stateMachineState.technicalName === 'open',
});
```

### Administration caches shared user configuration and lookup data

Administration now reuses a generic cache layer for current-user configuration and frequently loaded lookup data such as the system currency, currencies, taxes, active languages, sales channel types, number range ids, and custom field sets. This reduces repeated Admin API requests when multiple Administration components need the same data.

Current-user configuration is cached per current user through `userConfigService`. Read individual keys from the shared cached `_info/config-me` response and write changes through the same service:

```js
const userConfigService = Shopware.Service('userConfigService');

const response = await userConfigService.search(['my-plugin.config-key']);
const value = response?.data?.['my-plugin.config-key'];

await userConfigService.upsert({
    'my-plugin.config-key': nextValue,
});
```

Shared entity reads can be cached directly on repository reads by passing a stable `cacheKey`:

```js
const criteria = new Shopware.Data.Criteria(1, 500);
criteria.addSorting(Shopware.Data.Criteria.sort('name', 'ASC', false));

const currencies = await Shopware.Service('repositoryFactory')
    .create('currency')
    .search(criteria, Shopware.Context.api, {
        cacheKey: ['shared-data', 'currencies', Shopware.Context.api.languageId ?? 'default'],
        ttl: 5 * 60 * 1000,
    });
```

If your plugin changes cached data and needs a fresh follow-up read, either invalidate the affected cache key prefix or force the next read to reload:

```js
const cacheService = Shopware.Service('cacheService');
const taxRepository = Shopware.Service('repositoryFactory').create('tax');

cacheService.invalidateCaches({
    // Invalidate only the cached tax entries.
    cacheKey: ['shared-data', 'taxes'],
});

const freshTaxes = await taxRepository.search(criteria, Shopware.Context.api, {
    cacheKey: ['shared-data', 'taxes', Shopware.Context.api.languageId ?? 'default'],
    // true bypasses the cached result for this read and stores the fresh response again.
    forceReload: true,
    ttl: 5 * 60 * 1000,
});

cacheService.invalidateCaches({
    // Custom field sets can be invalidated independently from taxes.
    cacheKey: ['custom-field-sets', 'product'],
});
```

### Plugins can use the global Meteor snackbar

Administration plugins can now add and remove snackbars through `Shopware.Service('snackbarService')`. Use `addSnackbar()` with a Meteor snackbar configuration and `removeSnackbar(id)` to dismiss it. Composition API extensions can use the experimental `useSnackbar()` composable, which becomes stable with Shopware 6.8.
### App action buttons in the Media Manager multiselect sidebar

Apps can now surface a custom action button when multiple media are selected in the Media Manager. Registering an action button via the Admin SDK with `entity: 'media'` and `view: 'list'` renders it in the multiselect sidebar's quick-actions list. The button is only shown when **every** selected media item matches the configured `fileTypes` (case-insensitive; omit `fileTypes` to always show it), and the `callback` receives the full list of selected media entities (`{ id, url, fileName, mimeType, fileSize }`). This complements the existing single-item button (`view: 'item'`) and lets apps offer bulk operations — e.g. exporting or converting all selected files — without an extra API round-trip. No changes are required for existing single-item action buttons.
### New media Quick info extension point and selected-item dataset

The media "Quick info" sidebar now exposes an extension point so apps and plugins
can render their own content next to a selected media file. A new
`sw-extension-component-section` with the position identifier
`sw-media-quickinfo-metadata` is rendered directly below the metadata list, and
the currently selected media entity is published as the `sw-media-quickinfo__item`
dataset (`Shopware.ExtensionAPI.publishData`).

Extensions can register a component at the `sw-media-quickinfo-metadata` position
and read the selected item through the data API. App (iframe) extensions must
request the fields they need via `selectors`, for example:

```js
const { data: media } = useDataset('sw-media-quickinfo__item', {
    selectors: ['id', 'fileName', 'fileExtension', 'mimeType'],
});
```

The dataset updates reactively as the user selects a different media file.

### Opt-in TypeScript and ESLint configuration for Administration extensions (experimental)

This toolchain is **experimental** and not covered by the backwards-compatibility promise: it is shipped early to gather feedback while it is still being shaped, so the command names and their options, the layout of the generated files, and the `manifest.json` schema can change in any release without a deprecation cycle. Re-running setup after a Shopware update is the supported migration path — the generated files are disposable by design, so nothing should be hand-edited or automated on top of. Stabilization is targeted for v6.8.0 (annotated `@experimental stableVersion:v6.8.0 feature:ADMIN_EXTENSION_TOOLING` in the source); the experimental marker is removed once the surfaces have settled. Not running the command leaves a project exactly as it was.

`composer admin:setup-extension-tooling` generates the TypeScript and ESLint configuration that lets an Administration extension be type-checked and linted against the **installed** Shopware version — its live types, its entity schema and its pinned tool versions — instead of against a toolchain the extension vendors itself and that drifts.

- **Every extension is bridged automatically.** Setup discovers every installed extension with Administration sources from `var/plugins.json` and writes a git-ignored, self-explaining `.shopware/` bridge beside each Administration folder — custom and vendor-installed alike — plus small committable `tsconfig.json` / `eslint.config.mjs` that extend it when the extension has none yet. Existing configs are never overwritten — the report prints the single line to add instead. One bridge is written per directory that owns a config, so a multi-bundle package whose shared config governs several Administration roots gets a single shared bridge (`-- --root-config=<Extension>:<dir>` forces one for a layout the grouping cannot infer). Root `tsconfig.json` / `eslint.config.mjs` projections and IDE bootstraps for VS Code and Zed are generated at the project root (PhpStorm settings are printed); editors then resolve the full Administration API, including installation-specific entity types.
- **Unwritable directories degrade gracefully.** A bridge that cannot be written (e.g. a read-only vendor directory) is skipped with a warning; the extension's sources stay covered by the generated root `tsconfig.json`, which includes whatever no extension config governs. Files written under `vendor/` are local only: a composer update removes them and re-running setup restores them.
- **The report says what is missing, not just what happened.** Each extension is classified `ready`, `bridged`, `bridge-unwired` or `not bridged`, changed files are listed by path, git-ignored bridge files are distinguished from committable plugin-owned ones, and only the actually-missing next step is printed.
- **CI can verify the projection is current** with `composer admin:setup-extension-tooling:check` — a guaranteed read-only dry run that writes nothing and exits 1 on drift.

Options belong after Composer's `--` separator; `-- --help` prints the generated reference, and an unknown flag exits 2 before anything is written. In a Composer/Flex install, where the Administration lives under `vendor/shopware/administration` and the Composer scripts do not exist, the same commands are available as `bin/console administration:setup-extension-tooling` and `bin/console administration:generate-entity-schema-types` — run `npm ci` in the Administration directory once, since its Node dependencies are not part of the Composer package.

`composer admin:check-extensions` then runs that configuration: per extension it executes `vue-tsc` and ESLint with the Administration's own pinned tool versions and prints their native, unmodified output under a per-extension header, paths relativized to the project root. Pass `-- --only=<name[,name]>` to narrow it; without that it checks everything. Extension configs that do not compose the Shopware preset are visibly skipped with a reason-specific `why:` and the exact `fix:` — never silently green — and a run that skipped a writable extension carries a prominent warning so `exit 0` cannot be mistaken for full coverage. TypeScript is blocked with the fix command while the entity schema is missing, rather than flooding the report with cascade errors, and a JavaScript-only extension reports an honest qualified pass (`0 TypeScript files — .js is not type-checked`) instead of a vacuous green. `-- --fix` applies ESLint autofixes, including the Shopware `sw-*` → `mt-*` deprecation codemods. Findings in `vendor/`-installed extensions are reported but never fail the run.

Because bridging a large plugin can surface hundreds of findings at once — which would make an exit-1 check useless — `-- --only=<name> --update-baseline` records the current findings into a committed, plugin-relative `.shopware-admin-baseline.json` (custom/plugins only). The check then reports `N new · M baselined` and fails only on new findings, so a fully baselined plugin reads green while regressions still fail. Matching ignores line and column, so a recorded finding survives unrelated line drift; entries that no longer occur are reported as stale and pruned on the next `--update-baseline`. A safety net compares the structured parse against each tool's own counter and disables suppression on any disagreement, so a parser bug can never silently green a real finding. Diagnostics originating outside the extension's own root — a conflict it imposes on the shared type surface — are fatal and cannot be baselined away.

Spec files are type-checked too. A dedicated `vue-tsc` program per extension injects jest types (`describe`/`it`/`expect`, from a shipped `spec-types.d.ts`) and includes only the specs, so the runtime program stays free of runner globals; spec findings are reported on their own `TS (specs)` line and column. ESLint lints specs with the jest globals available, but its type-aware rules stay off for them: the generated `.shopware/` bridges are not solution-style project references, so typescript-eslint's project service has no spec program to resolve them against — `vue-tsc` is what type-checks specs, ESLint is not. Type-checking test code surfaces findings that were previously invisible, which is exactly what the baseline above absorbs: the two features are partners.

In an interactive terminal the check opens a numbered picker (numbers, ranges, `a` for all, `w` for writable-only); `-- --only=<name[,name]>` or `-- --all` skip it, and non-interactive shells check everything. Three flags exist for CI and debugging: `-- --fail-on-skipped` turns any skipped or blocked writable extension into exit 1, so `exit 0` cannot mean "checked nothing" — this is the flag a CI gate should use; `-- --strict-vendor` makes findings in `vendor/`-installed extensions fatal too; and `-- --show-commands` prints the exact underlying `vue-tsc`/ESLint invocation per extension, so any result can be reproduced by hand.

Nothing changes for existing flows: no default build, watch, init or CI pipeline invokes the new command. The full reference — flags, generated-file ownership, troubleshooting — lives in [`extension-tooling/README.md`](src/Administration/Resources/app/administration/extension-tooling/README.md).
Nothing changes for existing flows unless you opt in: in a platform checkout `composer setup` runs the setup command only when the experimental `ADMIN_EXTENSION_TOOLING` feature flag is enabled (e.g. `ADMIN_EXTENSION_TOOLING=1` in `.env`); without the flag the step is a one-line no-op, and no build, watch or CI pipeline invokes the command. The full reference — flags, generated-file ownership, troubleshooting — lives in [`extension-tooling/README.md`](src/Administration/Resources/app/administration/extension-tooling/README.md).

## Storefront

### Google reCAPTCHA failures no longer show an error page on non-AJAX forms

A failed Google reCAPTCHA on a non-AJAX form is now rendered as a form error instead of a `403` error page: a missing token asks the customer to retry (new `CaptchaException::RECAPTCHA_TOKEN_REQUIRED_VIOLATION`), other failures show a generic captcha error. Violations without a form field are flashed, field-bound ones keep rendering via `formViolations`. The bot-only honeypot still fails with `403`.

Custom captchas should implement the new `AbstractCaptcha::validate(Request $request, array $captchaConfig): ConstraintViolationList` — an empty list means valid. The deprecated `isValid()`/`getViolations()` are removed in 6.8; until then the default `validate()` delegates to them, so a captcha extending `AbstractCaptcha` keeps working.

One case does change: a captcha extending a shipped captcha (`BasicCaptcha`, `HoneypotCaptcha`, `GoogleReCaptchaV2`, `GoogleReCaptchaV3`) and overriding only `isValid()`/`getViolations()` is no longer consulted, because those implement `validate()` themselves. Migrate it to `validate()` — an unmigrated check stops being applied without an error.

### Theme CLI commands clean up unused theme directories

Each theme compilation writes its CSS/JS into a new seeded directory under `public/theme/<hash>`. Removing the now-unused previous directories was handled exclusively by the daily `theme.delete_files` scheduled task (`Shopware\Storefront\Theme\ScheduledTask\DeleteThemeFilesTask`). In environments where that task does not run reliably — e.g. `bin/console theme:compile` during a build/deploy step, or setups relying on the admin worker without an open Administration session — these directories accumulated without bound and could grow to many gigabytes.

`bin/console theme:compile` and `bin/console theme:change` now run the same cleanup once after compilation, deleting unused theme directories whose files are older than 24 hours (recent directories are kept so cached responses still referencing them keep working). Pass `--no-cleanup` to skip this step and preserve the previous behaviour.

The cleanup logic is now provided by the reusable `Shopware\Storefront\Theme\UnusedThemeDirectoryDeleter` service, which the commands and the scheduled task all use. The scheduled task remains unchanged as a fallback.
### `theme:create` gains `--full` and granular scaffold flags

`bin/console theme:create` accepts new options to scaffold more than the default skeleton: `--with-config` generates `src/Resources/config/config.xml`, `--with-snippets` generates storefront snippet files (`src/Resources/snippet/storefront.{de-DE,en-GB}.json`), and `--with-scss` generates a starter SCSS 7-1 folder structure (`abstracts/`, `base/`, `components/`, `layout/`, `pages/`) referenced from `base.scss`. `--full` is shorthand for all three combined. Default `theme:create` output (without any of these flags) is unchanged. The generated `composer.json` also now sets a real package name (`custom/<theme-name>` instead of a hardcoded placeholder) and pins `shopware/core`.

### `PluginManager.override()` now works for async plugins

Overriding a lazily loaded core storefront plugin no longer silently falls back to the core class. Three defects caused the override to be registered but never applied:

* A core plugin class that finished loading after the override was registered overwrote the override in the registry.
* An element kept the plugin instance it was first initialized with, even after the registered class had changed.
* Re-registering an async plugin with a plain (non-lazy) class left it flagged as async, so it was never initialized at all.

Overriding a plugin that is already initialized on the page now replaces its live instances instead of doing nothing. This replacement happens whenever the class registered under a plugin name differs from the class an existing instance was built with, so it is not limited to `PluginManager.override()` and it can happen during any later initialization pass, for example the one that runs after AJAX-loaded content.

Before an outdated instance is replaced, the PluginManager calls its `destroy()` method and resets its `$emitter`.

**Be aware of the current limitation:** the instance being replaced is the previously registered class, which is usually a core plugin, and most core plugins do not implement `destroy()` yet. Anything such an instance registered outside of itself — most importantly listeners added with `addEventListener` — therefore stays active, and both the replaced and the new instance react to the same event. The PluginManager logs a `console.warn` naming every plugin that is replaced without implementing `destroy()`. Registering your override before the storefront initializes its plugins, which is what a theme entry file does by default, avoids the replacement entirely and is the recommended way to override a plugin.

`PluginBaseClass` now declares a `destroy()` method. Implement it in your own plugins to clean up anything `init()` registered outside the instance:

```js
export default class MyPlugin extends window.PluginBaseClass {
    init() {
        this._onClick = this._onClick.bind(this);
        this.el.addEventListener('click', this._onClick);
    }

    destroy() {
        this.el.removeEventListener('click', this._onClick);
    }
}
```

Note that `PluginManager.override()` still requires the exact selector the plugin was registered with. Overriding `FormCmsHandler` for example only takes effect with the selector `.cms-element-form form`.

### `PluginManager.extend()` can extend plugins under a new name again

`PluginManager.extend(fromName, newName, ...)` threw a `TypeError` for every plugin, because it assigned to the non-writable `prototype` property of the generated class. Extending a lazily loaded plugin additionally failed because the unloaded plugin cannot be used as a base class. Both cases now work; for a lazily loaded parent, the extended class is built once the parent has been loaded.

### Storefront extension bundles use their own webpack chunk loading global

Every storefront extension build inherits the core storefront webpack context and therefore used the default `webpackChunk` chunk loading global, the same one the core storefront and all other extensions use. Sharing that global lets one build's webpack runtime process another build's chunks, so a dynamic `import()` can resolve to a module from a different bundle when chunk ids collide.

Extension builds now set `output.uniqueName` to their technical name, which gives each of them its own global, for example `webpackChunkswag_my_theme`. The core storefront bundle intentionally keeps the default `webpackChunk` global, so its emitted runtime stays unchanged. If you relied on the shared `window.webpackChunk` array, for example to inject chunks into another bundle, use the extension specific global instead. Rebuild your storefront assets to pick up the change.

### The "Top results" sorting label is translatable

`score` is a locked product sorting, so its label could not be edited in Settings > Products > Sorting and only ever existed for `en-GB` and `de-DE`. Every other language fell back to one of those two.

`@Storefront/storefront/component/sorting.html.twig` now renders the `filter.sortByScore` snippet for the `score` sorting instead of its database label, so it can be translated for any language through snippet management or a theme snippet file. All other sortings keep rendering the label configured in the administration.

## App System

### App installation recovers ambiguously failed registrations

A newly registered or rotated app secret only becomes active once the app confirms it. If an installation or secret rotation is interrupted before that confirmation — a crash, a timeout, or an unreachable app server — re-running `bin/console app:install <app-name>` now recovers the app instead of reporting it as already installed.

Recovery also survives an uninstall. An app that adopted a secret the shop never committed rejects everything the shop signs afterwards, including the `app.deleted` webhook, so it keeps its registration across an uninstall and a plain reinstall used to fail with a signature error. The unconfirmed secrets are now kept alongside the committed one when an app is removed, and reinstalling authenticates with them.
### Apps can register custom fields on media folders

Apps can now register custom fields on the `media_folder` and `media_folder_configuration` entities. Previously these entities were not part of the allowed `related-entities` for app custom field sets, so custom fields could only be attached to entities such as `product`, `order`, or `media`.

Relating a custom field set to `media_folder_configuration` is particularly useful because it inherits Shopware's existing folder configuration inheritance: folders that inherit their parent's configuration (`useParentConfiguration`) automatically share these custom field values.

Define the fields in `Resources/config/custom-fields.xml`, the preferred format.
The inline `<custom-fields>` element in `manifest.xml` works as well, its deprecation was withdrawn in 6.7.17.0:

```xml
<custom-fields xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
               xsi:noNamespaceSchemaLocation="https://raw.githubusercontent.com/shopware/shopware/trunk/src/Core/System/CustomField/Schema/custom-fields-1.0.xsd">
    <custom-field-set>
        <name>my_app_folder_settings</name>
        <label>My App</label>
        <related-entities>
            <media_folder_configuration/>
        </related-entities>
        <fields>
            <bool name="my_app_enabled">
                <label>Enabled</label>
            </bool>
        </fields>
    </custom-field-set>
</custom-fields>
```

### Media folder settings modal publishes its data sets for app extensions

The administration media folder settings modal (`sw-media-modal-folder-settings`) now publishes its `mediaFolder` and `configuration` entities as data sets. Meteor Admin SDK apps that add a tab or component section to the modal can read and modify them — for example to render folder-level settings and persist them (as custom fields on `media_folder_configuration`) through the modal's native save:

* `sw-media-modal-folder-settings__mediaFolder`
* `sw-media-modal-folder-settings__configuration`

### App permissions restrict Extension SDK requests and Administration modules

Extension SDK action and URI-signing requests now require `app.all` or `app.<appName>` ACL rights for the selected app.
Target URLs must be absolute and use a host declared in the app manifest's `allowed-hosts`.
The Administration module response omits modules for apps the current user cannot access.
Assign the relevant app privilege to users or integrations that need to use an app's Administration features, and keep the app's target hosts declared in its manifest.

## Hosting & Configuration

### Local translation files and optional automatic updates

The translation system can store downloaded translation files locally instead of on the configured private filesystem. Set `shopware.translation.use_local_filesystem` to `true` and include `var/translation` in the deployed release. Run `translation:download` during the build to populate that directory without creating language or snippet-set records.

The daily translation update task can be disabled with `shopware.translation.scheduled_task.enabled: false`. Use this for immutable deployments that update translation files only during builds. Both options retain their previous behavior by default.

### Optional `Clear-Site-Data` header on customer logout

On customer logout the storefront can send a [`Clear-Site-Data`](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Clear-Site-Data) header, so the browser drops data left over from the session. Disabled by default:

```yaml
# config/packages/storefront.yaml
storefront:
    security:
        clear_site_data_on_logout: ['storage']
```

Allowed directives are `cache`, `cookies` and `storage`; anything else is rejected at container build time. Choose them deliberately, as the header applies to the whole origin and not just to the storefront:

* `cookies` covers the registrable domain (eTLD+1), so on a shared domain it also logs the merchant out of the Administration and resets the cookie consent.
* `storage` clears `localStorage`, `sessionStorage`, IndexedDB and service workers, which breaks a PWA on the same origin.
* `cache` makes the browser download all assets again after every logout.

The header requires a trustworthy origin (HTTPS or `http://localhost`) and is ignored by Safari on the logout redirect.

### Fallback thumbnail sizes for remote thumbnails

When remote thumbnails are enabled, operators can optionally configure `shopware.media.remote_thumbnails.fallback_sizes`. It defaults to `[]` and accepts entries with `width` and `height`:

```yaml
# config/packages/shopware.yaml
shopware:
    media:
        remote_thumbnails:
            fallback_sizes:
                - { width: 400, height: 400 }
```

Fallback sizes apply only in remote-thumbnail mode to media in known folders whose configuration has `createThumbnails: true` but no assigned thumbnail sizes. Configured folder-specific sizes remain the normal source when thumbnail creation is enabled. A folder with `createThumbnails: false` is an explicit opt-out and receives no thumbnail URLs, even when fallback sizes are configured. Media without a known folder mapping also receives no fallback thumbnail URLs.

### `SERVICE_REGISTRY_URL` is limited to Shopware domains in production

The service registry decides which Shopware Services a shop installs and where their code is downloaded from. With `APP_ENV=prod`, `SERVICE_REGISTRY_URL` is now only used when its host is `shopware.io` or a subdomain of it. Any other value is ignored and `https://registry.services.shopware.io` is used instead, so a mistyped registry URL no longer breaks service installation on a live shop.

Other environments are unrestricted, so local setups and tests can still point at their own registry.

# 6.7.13.1

## Security Fixes

### Twig templates can no longer call arbitrary PHP functions through `find`, `has some`, and `has every`

The Twig `find` filter and the `has some` / `has every` operators now reject string callables that are not listed in `shopware.twig.allowed_php_functions`, matching the existing behaviour of the `map`, `filter`, `reduce`, and `sort` filters. Templates passing arrow functions (`v => ...`) are unaffected; add any string callable a template legitimately needs to the allowlist.

### Administration password recovery links use a trusted origin

Administration password recovery links are now built from `APP_URL` when no trusted hosts are configured. If trusted hosts are configured, Shopware can continue to use the request host after Symfony has validated it. Ensure that `APP_URL` contains the public HTTP or HTTPS URL of the shop.

### Custom entity and field names are validated before the schema is built

Entity and field names in `Resources/entities.xml` become table and column names in the generated schema. They are now validated when the app or plugin is installed or updated, and may only contain letters, digits, underscores, `$`, and non-ASCII bytes supported by MySQL/MariaDB identifiers. A manifest using whitespace or punctuation such as `-` is rejected with a clear error.

### Store API aggregation names reject control characters

Aggregation names supplied through Store API criteria can no longer contain control characters. Invalid names are rejected before the aggregation query is built. Integrations must use printable names for aggregations.

### ACL roles and protected Administration fields use authorized write paths

Generic Admin API writes can no longer create or update `acl_role` entities. Direct DAL writes to the `admin` fields of users and integrations remain system-only; the authenticated Administration API controllers continue to authorize these changes, while self-profile and integration management work as before.

The Administration service method `Shopware.Service('integrationService').updateAdmin()` is deprecated and will be removed in Shopware 6.8. Use the integration repository instead:

```javascript
const integrationRepository = Shopware.Service('repositoryFactory').create('integration');
await integrationRepository.save(integration);
```

### Nested `productReviews` associations follow the same visibility rules as the top-level association

Store API criteria that load product reviews through a nested association now apply the same review visibility rules as the top-level `productReviews` association: approved reviews, plus the pending reviews of the logged-in customer. Previously those rules were applied to the top-level association only. Integrations that read reviews through a nested association can receive fewer reviews than before.

### Oversized sales channel criteria are rejected

`SalesChannelRepository` applies the restrictions of the sales channel definitions — the sales channel scope and entity-specific filters such as product availability — to the first 99 criteria nodes it walks. Criteria with more nested associations than that kept the remaining nodes unrestricted. Such criteria are now rejected with a `400` and the error code `SYSTEM__CRITERIA_TOO_MANY_NESTED_CRITERIA` instead of being answered with partially restricted data. No storefront request produces criteria of that size; integrations that build them must split them into several requests.

### Media file extensions are validated on every write

Direct writes to `media.fileExtension` now use the same configured extension allowlist as media uploads. Invalid public or private media extensions are rejected with the error code `MEDIA_ILLEGAL_FILE_EXTENSION`.

### Media import URL checks apply to the address that is connected to

Media imports send the request to the address the URL check resolved, and check every resolved address instead of only the first IPv4 one. A `FileUrlValidatorInterface` implementation can still reject a URL, but can no longer allow a private or reserved address. To import media from a host in such a range, set `shopware.media.enable_url_validation` to `false`.

### Webhook target validation hardened

Webhook delivery now validates outbound targets before every request and before every followed redirect. By default, webhook targets must use HTTPS and resolve only to public IP addresses. HTTP endpoints, IP-literal targets, and internal network targets are rejected unless the operator explicitly allows the required traffic through `shopware.app_system.allow_unencrypted_traffic` or `shopware.app_system.allowed_private_ip_addresses` in `shopware.yaml`.

Shopware pins the DNS result used during validation to the actual webhook HTTP request, reducing DNS rebinding risk between validation and connection.

### Guest document downloads are rate limited

Guest document download requests using a deep link code are now covered by the guest login rate limiter. Repeated invalid authentication attempts are rejected once the configured limit is reached; a successful authentication resets the limit.

## Critical Fixes

### Elasticsearch index updates schedule a reindex when analysis settings change

When an Elasticsearch/OpenSearch mapping update references an analyzer or normalizer that the live index's analysis settings do not define, updating the mapping fails. Analysis settings cannot be added to a live index, so the affected entity is now scheduled for a reindex into a freshly created index with the current analysis settings instead of leaving the outdated mapping in place.

### Document rendering supports decorated Twig environments

The document renderer now type-hints the base `Twig\Environment` instead of Shopware's `TwigEnvironment`, so a decorated `twig` service no longer breaks document generation. The sales channel business timezone override applies only when Shopware's `TwigEnvironment` is in use. With a decorator that does not extend it, documents render in Twig's default timezone.

# 6.7.13.0

## Critical Fixes

### Store API requests no longer start PHP sessions

Store API requests now remain stateless unless application or extension code explicitly starts a session. Previously, several sales channel and Storefront event subscribers could initialize Symfony's lazy session factory during Store API requests, causing unnecessary session storage growth and potentially taking PHP session locks. Storefront session handling, including customer imitation, remains unchanged.

## Core

### Product `descriptionTeaser` backfill runs once as a post-update indexer

The `product.description_teaser.indexer` that fills `descriptionTeaser` for products predating the column (introduced in 6.7.12) is now a one-time post-update indexer: it runs once through the post-update flow after the update and is no longer executed by `bin/console dal:refresh:index`. It rebuilds each teaser from the current description and rewrites only the rows whose stored value is missing or out of date. Ongoing changes continue to be kept in sync synchronously on write by the product description-teaser subscriber.

### Agentic file names are matched case-insensitively

Agentic file names are now matched case-insensitively. Core uses the standard `/AGENTS.md` spelling, while existing `/agents.md` URLs, lowercase extension templates, enabled states, and merchant overrides continue to work.

### Shopware Services are updated by the scheduled service task

The daily `services.install` scheduled task now runs a reconcile pass: in addition to installing newly-registered Shopware Services, it converges every already-installed service to the latest revision advertised by the service registry. Previously an installed service was only updated when it pushed an update via `POST /api/services/trigger-update`, so a shop that missed a push stayed on a stale revision until the next push. Updates are idempotent — a service already on the latest revision is a no-op — and no configuration change is required (services must be enabled as before).

### Per-thumbnail post-processing event and progressive JPEG thumbnails

Thumbnail generation gained a new extension point and two output improvements:

- A new event `Shopware\Core\Content\Media\Event\ThumbnailGeneratedEvent` is dispatched after each individual thumbnail is written to disk. Until now there was no hook for post-processing a single thumbnail — `MediaPathChangedEvent` only fires once for the whole batch — so plugins that want to optimise thumbnails (e.g. `jpegoptim`, `pngquant`) had nowhere to attach. The event exposes the `mediaId`, `thumbnailId`, thumbnail `path`, `mimeType` and the `FilesystemOperator` the thumbnail was written to, so a subscriber can read the file back, optimise it and write it again.
- JPEG thumbnails are now written as progressive (interlaced) JPEGs. Progressive JPEGs show a full low-quality preview immediately and sharpen as they load, improving perceived load time (LCP) on slow connections; file size stays equal or slightly smaller. This is transparent — no action required.
- Batch thumbnail generation is now resilient: a single unprocessable media (corrupt source, unsupported format, filesystem error or a throwing `ThumbnailGeneratedEvent` subscriber) is logged and skipped, and its partially written files are cleaned up, so the remaining media in the batch still get their thumbnails instead of the whole run aborting. The single-media path (`Shopware\Core\Content\Media\Thumbnail\ThumbnailService::updateThumbnails()`) still surfaces the exception to its caller. (shopware/shopware#18250)

### Installed translations are refreshed automatically by a scheduled task

A new `translation.update` scheduled task now keeps installed translations up to date without manual intervention. It runs once a day by default and does the same work as the `translation:update` console command / `POST /api/_action/translation/update` route: it fetches the latest remote metadata and re-downloads every installed locale whose translation changed. Shops without any installed translation are a no-op and make no remote request.

Operators can change the interval like any other scheduled task (`scheduled_task.run_interval`) or disable it entirely with `bin/console scheduled-task:deactivate translation.update`.

The translation update orchestration was extracted into the new internal service `Shopware\Core\System\Snippet\Service\TranslationUpdater`, which the Admin API route and the scheduled task share. The HTTP contract of `POST /api/_action/translation/update` is unchanged, except that it now short-circuits without a remote request when no translation is installed (the response is identical).

### Cloning an entity no longer fails on the write-protected `wasModifiedByUser` field

Cloning any entity that carries a `wasModifiedByUser` field previously always failed with `FRAMEWORK__WRITE_CONSTRAINT_VIOLATION` on `wasModifiedByUser`, because the clone copied that write-protected field's value into the insert payload. In the Core this affected mail templates (e.g. via `POST /api/_action/clone/mail-template/{id}`), and it applies equally to any extension entity using the field. The clone process now omits the field, so the cloned entity is correctly created as a fresh, non-user-modified record. (shopware/shopware#18233)

### Standard integrations now honor `sw-app-user-id`

Admin API requests authenticated with a standard integration access key now support the `sw-app-user-id` header the same way app integrations already do. When the header contains a valid user id, the resolved permissions are restricted to the intersection of the integration ACL privileges and the user's ACL privileges. Invalid or empty `sw-app-user-id` values continue to be ignored.

### Cache invalidated on cross-selling updates and deletions

Editing or deleting a product cross-selling entry, including assigned products and translations, now correctly invalidates the product detail route cache and prevents stale storefront results.

### Enforce "Allow payment change after checkout" when re-paying an order

`Shopware\Core\Checkout\Order\SalesChannel\SetPaymentOrderRoute` now rejects payment methods whose `afterOrderEnabled` ("Allow payment change after checkout") flag is disabled, matching the methods offered on the edit-order page. Previously the flag was only applied as a UI filter, so a payment method that renders its own JavaScript payment button (e.g. PayPal smart buttons) could still be used to pay an existing order. The store-api route `POST /store-api/order/payment` now returns `CHECKOUT__ORDER_PAYMENT_METHOD_NOT_CHANGEABLE` (HTTP 403) for such methods. (shopware/shopware#17495)

### ZUGFeRD correction documents derive shipping handling from document metadata

For cancellation and other correction-style ZUGFeRD documents, delivery amounts are now serialized according to their business meaning:
- refunded shipping is emitted as an allowance
- charged return shipping is emitted as a charge
- zero-value shipping is omitted from the XML entirely

Plugins that build `Shopware\Core\Checkout\Document\Zugferd\ZugferdDocument` instances manually should set document metadata via `withDocumentInformation()` before adding deliveries when they expect correction-specific shipping output. The delivery serialization now derives from the document type that was set there.

### Text-based media is stored and served with an explicit charset

Text-based media files (`text/plain`, `text/csv`, `text/html`, `text/xml`, `application/json`, `application/xml`) are now written to storage with an explicit `Content-Type: …; charset=utf-8`. Previously the charset was missing, so serving such a file directly from object storage / CDN made browsers fall back to a non-UTF-8 encoding and render umlauts and other multi-byte characters as mojibake. This applies to both the server-side upload path and the presigned direct-to-S3 upload path. The `mimeType` persisted on the media entity stays bare (without the charset parameter), so no code reading it needs to change.

### Webhooks are signed with the current app secret after a secret rotation

Webhook deliveries now resolve the app's HMAC signing secret at delivery time instead of reusing the secret captured when the webhook was queued. A webhook that was queued or retried across an app-secret rotation was previously still signed with the stale secret, so the receiving app rejected it with a signature error until the message was dropped. Apps no longer need to do anything — deliveries that span a rotation are signed with the secret the app currently verifies against.

### SVG validator accepts more passive extension assets

SVG media validation now accepts additional passive SVG elements, attributes, metadata, inline fonts, safe animation attributes, known editor namespaces, public SVG doctypes without internal subsets, and embedded raster image data URIs. This allows more SVG assets shipped by extensions and themes to pass validation while still rejecting active content such as external references, processing instructions outside scoped metadata, `foreignObject`, and entity definitions.

### DAL validation now checks for non-standard foreign keys (MySQL 8.4)

`dal:validate` detects foreign keys that reference something other than a complete PRIMARY or UNIQUE key of the target table.
MySQL 8.4 rejects such FKs when `restrict_fk_on_non_standard_key=ON`, which breaks schema imports.

**Plugin authors:** if `dal:validate` newly fails for your plugin, the fix is to extend the FK to cover all columns of the referenced key (typically adding the missing `version_id` column).
If you need to temporarily suppress a specific constraint name while migrating, pass `--tolerate-foreign-key=<constraint_name>` to the command.

### Plugin activation rolls back when post-activation fails

Plugin activation now restores the plugin's `active` flag when a post-activation subscriber fails. Previously, a failure after the active flag was persisted, for example during storefront theme refresh, could leave the plugin marked active even though activation failed.

### Deprecated `maintenanceIpWhitelist` wording of the sales channel

The non-inclusive `maintenanceIpWhitelist` wording on the sales channel is deprecated in favor of `maintenanceIpAllowlist`.
The deprecated members keep working and will be replaced in Shopware 6.8. Migrate your code now:

- DAL: use the new field `maintenanceIpAllowlist` instead of `maintenanceIpWhitelist`. Both fields are available and kept in sync during the transition.
- `Shopware\Core\System\SalesChannel\SalesChannelEntity`: use `getMaintenanceIpAllowlist()` / `setMaintenanceIpAllowlist()` instead of `getMaintenanceIpWhitelist()` / `setMaintenanceIpWhitelist()`.
- `Shopware\Core\SalesChannelRequest`: use the constant `ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST` instead of `ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_WHITLELIST`.
- `Shopware\Core\Framework\Adapter\Kernel\HttpCacheKernel`: use the constant `MAINTENANCE_ALLOWLIST_HEADER` instead of `MAINTENANCE_WHITELIST_HEADER`.

The new `sales_channel.maintenance_ip_allowlist` database column is added and kept in sync with the deprecated `maintenance_ip_whitelist` column. The deprecated field and column will be removed with Shopware 6.8.

### Deprecated `BeforeCacheControlEvent` and the administration cache-control marker

`Shopware\Core\Framework\Adapter\Cache\Http\Event\BeforeCacheControlEvent`, `Shopware\Administration\Controller\AdministrationController::CACHE_ID_HEADER` and `Shopware\Administration\Controller\AdministrationController::CACHE_ID_ADMINISTRATION` are deprecated and will be removed in Shopware 6.8.0.0, together with the internal dispatching and consuming code.

The event and related headers only existed to skip the `CacheControlListener`. With the new caching (the `CACHE_REWORK` feature flag, which becomes the default in 6.8.0) the response `Cache-Control` headers will be returned to the calling client and whole construction will be removed.

### Deprecated core script response rendering

`Shopware\Core\Framework\Script\Api\ScriptResponseFactoryFacade::render()` is deprecated and will be removed in Shopware 6.8.0.0.
The method remains available in 6.7 for backwards compatibility when the Storefront bundle and a `SalesChannelContext` are available.

Extension authors should type the script `response` service for the hook they implement:
use `Shopware\Core\Framework\Script\Api\ScriptResponseFactoryFacade` for admin-api and store-api hooks and avoid `render()` there;
use `Shopware\Storefront\Framework\Script\Api\StorefrontScriptResponseFactoryFacade` for Storefront hooks that render Twig templates.

```twig
{# admin-api and store-api hooks #}
{# @var services.response \Shopware\Core\Framework\Script\Api\ScriptResponseFactoryFacade #}

{# Storefront hooks #}
{# @var services.response \Shopware\Storefront\Framework\Script\Api\StorefrontScriptResponseFactoryFacade #}
```

### Deprecated unused Composer dependencies

The following Composer dependencies are deprecated as Shopware dependencies and will be removed with the next major version:

- `doctrine/inflector`
- `symfony/monolog-bridge`
- `symfony/proxy-manager-bridge`

If your extension uses classes from one of these packages, declare the package explicitly in your extension's `composer.json`.
Generally, do not rely on Shopware dependencies being installed transitively.

### Declarative custom fields via `Resources/config/custom-fields.xml`

Plugins and apps can now define custom fields declaratively in a `Resources/config/custom-fields.xml` file.
Shopware automatically handles creation, updates, and removal during the extension lifecycle (install, update, uninstall).

This eliminates the boilerplate `CustomFieldsInstaller` service and plugin lifecycle hooks that were previously required for plugins.
For apps, the same file-based approach is the preferred alternative to the inline `<custom-fields>` section in `manifest.xml`.
The deprecation of the inline section announced here was withdrawn in 6.7.17.0.

The XML format is the same one already used by apps in the manifest:

```xml
<?xml version="1.0" encoding="utf-8"?>
<custom-fields xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
               xsi:noNamespaceSchemaLocation="https://raw.githubusercontent.com/shopware/shopware/trunk/src/Core/System/CustomField/Schema/custom-fields-1.0.xsd">
    <custom-field-set>
        <name>my_plugin_fields</name>
        <label>My Fields</label>
        <label lang="de-DE">Meine Felder</label>
        <related-entities>
            <product/>
        </related-entities>
        <fields>
            <int name="my_plugin_weight">
                <label>Weight</label>
                <position>1</position>
            </int>
        </fields>
    </custom-field-set>
</custom-fields>
```

New classes:
- `Shopware\Core\System\CustomField\CustomFieldSetPersister` — shared persistence logic for custom field sets
- `Shopware\Core\System\CustomField\CustomFieldXmlLoader` — loads and validates `custom-fields.xml` files

The custom field XML DTO classes have been moved from `Shopware\Core\Framework\App\Manifest\Xml\CustomField` to `Shopware\Core\System\CustomField\Xml` to make them properly reusable outside the app system.

### Custom fields can be marked searchable declaratively

Apps and plugins can now flag a custom field as searchable directly in XML via a new `<include-in-search>` element, setting the field's `includeInSearch` property on creation. For apps, declare it inside the `<custom-fields>` section of `manifest.xml`:

```xml
<custom-fields>
    <custom-field-set>
        <name>swag_example_set</name>
        <label>Example</label>
        <related-entities>
            <product/>
        </related-entities>
        <fields>
            <text name="swag_example_field">
                <label>Example field</label>
                <include-in-search>true</include-in-search>
            </text>
        </fields>
    </custom-field-set>
</custom-fields>
```

The same element also works in the file-based `Resources/config/custom-fields.xml` format used by plugins and apps.

Previously `includeInSearch` defaulted to `false` and could only be toggled through the Admin UI or the Admin API — and for app-owned custom fields that was not possible at all, because their field sets are not editable in the Administration. A searchable custom field is picked up by the product search indexing and becomes selectable for ranking configuration under Settings → Search. The element defaults to `false`, so existing extensions are unaffected.

### Scheduled task execution moved to `ScheduledTaskExecutor`

The orchestration logic of `ScheduledTaskHandler::__invoke()` (loading the task, marking it running or failed, and rescheduling it) has moved into the new `ScheduledTaskExecutor` service.
The executor is injected into every scheduled task handler tagged as `messenger.message_handler` via the new `ScheduledTaskExecutorCompilerPass`.
Scheduled task handlers registered through the container — the standard way plugins register them — require **no changes** and keep working as before.

The inline execution logic in `ScheduledTaskHandler::__invoke()` is deprecated and will be removed in Shopware 6.8.0.0.
This only affects code that instantiates a `ScheduledTaskHandler` manually instead of resolving it from the container (for example in tests).
In that case, set the executor explicitly to opt into the new behaviour, otherwise the handler falls back to the deprecated inline logic and triggers a deprecation warning:

```php
$handler = new MyScheduledTaskHandler($scheduledTaskRepository, $logger);
$handler->setScheduledTaskExecutor(new ScheduledTaskExecutor($scheduledTaskRepository, $logger, $clock));
$handler($task);
```

The protected `markTaskRunning()`, `markTaskFailed()`, and `rescheduleTask()` hooks are deprecated and will be removed in Shopware 6.8.0.0. They remain overridable until then — the executor still routes through an overridden `rescheduleTask()` for backwards compatibility — but new code should not rely on them, as the executor owns the status transitions and rescheduling.

If you need to control when a task runs next (instead of the default `now + runInterval` schedule), implement the new `DynamicallyScheduledTaskHandler` interface rather than overriding `rescheduleTask()`. The executor asks the handler for the next execution time via `getNextExecutionTime()` and persists it, so the handler only answers the "when", not the "how":

```php
use Shopware\Core\Framework\MessageQueue\ScheduledTask\DynamicallyScheduledTaskHandler;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;

class MyScheduledTaskHandler extends ScheduledTaskHandler implements DynamicallyScheduledTaskHandler
{
    public function getNextExecutionTime(ScheduledTask $task, ScheduledTaskEntity $taskEntity): ?\DateTimeInterface
    {
        // return the next execution time, or null to fall back to the default `now + runInterval` schedule
        return $this->nextPendingRecordTimestamp();
    }
}
```

### Sales Channel business timezone

Sales Channels now have an optional business timezone setting. When configured, document rendering for that Sales Channel uses this timezone instead of Twig's default timezone.

Without a value, document rendering keeps its previous behaviour, which depends on the entry point: documents generated during a Storefront request can pick up the customer's browser timezone, while documents generated from the Administration or the message queue use Twig's configured default timezone. Starting with Shopware 6.8, this entry-point dependency is removed: without a business timezone, documents always render in Twig's configured default timezone (UTC unless changed via the `twig.date.timezone` configuration), regardless of how the document is generated.

### `EntitySearchResult` and result subclasses deprecated

`EntitySearchResult`, `ProductListingResult`, and `ProductReviewResult` are deprecated for v6.8.0.
In v6.8.0 `EntitySearchResult` will no longer extend `EntityCollection`, and the two subclasses will no longer extend `EntitySearchResult`. The classes remain `Struct`, so extensions, states, and JSON serialization keep working.

To prepare, for all three classes:

- Call collection methods (`first`, `last`, `filter`, `getElements`, `slice`, …) on `$result->getEntities()` instead of directly on the result.
- In Twig, use `{% for x in searchResult.entities %}` instead of `{% for x in searchResult %}`, and `searchResult.entities` instead of `searchResult.elements`.
- Stop relying on `instanceof EntityCollection` for any result, or on `instanceof EntitySearchResult` for a `ProductListingResult` / `ProductReviewResult`. Parameter and return types declared as those will reject results in v6.8.0.

For `EntitySearchResult`:

- The wrapper becomes immutable: `$total`, `$entities`, `$page`, `$limit`, `$criteria`, `$context`, and `$aggregations` become `readonly`, and the setters (`setPage()`, `setLimit()`, `setEntity()`, `setCustomFields()`) will be removed.
- Stop using `getEntity()` / `setEntity()` and the `$entity` field. The entity name is no longer exposed by the result wrapper in v6.8.0.
- Code that constructs a result directly (`new EntitySearchResult(...)`) must be updated for the v6.8.0 constructor: the `$entity` parameter is removed and the remaining parameters reorder.

For `ProductListingResult`:

- Build it with the new `ProductListingResult::fromSearchResult(...)` factory instead of `createFrom` + setters. The factory signature is stable across the v6.8.0 cut.
- The listing state (`$sorting`, `$currentFilters`, `$availableSortings`, `$streamId`, `$page`, `$limit`) stays mutable: listing processors modify the result after construction by design, so `addCurrentFilter()`, `setSorting()`, `setAvailableSortings()`, `setStreamId()`, `setPage()`, and `setLimit()` remain supported. Only the surface inherited from `EntitySearchResult` goes away.

For `ProductReviewResult`:

- Build it with the new `ProductReviewResult::fromSearchResult(...)` factory instead of `createFrom` + setters.
- The class becomes fully immutable: `$matrix`, `$productId`, `$customerReview`, `$totalReviewsInCurrentLanguage`, and `$parentId` become `readonly`, and the setters (`setMatrix()`, `setProductId()`, `setCustomerReview()`, `setTotalReviewsInCurrentLanguage()`, `setParentId()`) will be removed — pass the values to `fromSearchResult()` instead.

### Faster category creation and editing

Creating or editing a single category no longer re-indexes unrelated categories. Previously, adding a sub-category or changing a single field (such as the name) of one category re-indexed the whole branch — every sibling and the parent's entire subtree — which produced a large number of SQL queries and noticeably slow saves in shops with many categories. A category write now only re-indexes the affected category and its own descendants (plus the parent's child count when a category is created, deleted, or moved to a different parent). Merchants with large category trees will see significantly faster saving in the Categories module and lower database load.

For extension developers: as a consequence, the `CategoryIndexerEvent` is now dispatched with a smaller id set for these writes. If you subscribe to it and previously relied on receiving sibling categories that were not actually affected by the write, adjust your listener to resolve the categories it needs explicitly.

### Rule Builder: "all / at least one" toggle is now config-driven

Whether a line item condition offers the "all / at least one" match-all toggle is now decided by the condition's `getConfig()` (`isMatchAny`) instead of being shown for every line item condition.

### Rule Builder: line item purchase price uses a net/gross type field

`LineItemPurchasePriceRule` (`cartLineItemPurchasePrice`) now stores the price type as a `type` field (`gross` / `net`) instead of an `isNet` boolean, aligning it with the generic rule configuration and rendering it via `sw-condition-generic`.

### Not-null translation columns accept falsy defaults

`DefinitionValidator` no longer reports a not-null translation column as missing a default when the column has a falsy but set default such as `0`, `'0'`, or `''`. Only a `null` default is now treated as missing. This removes false positives for plugin entity definitions that use such defaults.

### OneToMany association limit now respects sort order across joined tables

When a paginated OneToMany association was loaded with both `setLimit()` and a sort on a field belonging to a joined entity (i.e. `product.media.position`), the limit could select the wrong rows.

No changes to calling code are required, but the sorting of associations with a limit may change for OneToMany associations, as they now reliably return the top-N rows in the requested order.

### Added `--no-scaffold` flag to `plugin:create` command

The `bin/console plugin:create` command now accepts a `--no-scaffold` flag that skips all optional scaffold generators, producing only the minimal required plugin skeleton.

```bash
bin/console plugin:create MyPlugin MyNamespace --no-scaffold
```

### Dynamic product groups can keep matching variants ungrouped

Now, product streams have a new boolean field `displayAsGroup` and a corresponding Administration toggle "Keep matching variants grouped" on the dynamic product group detail page.
When `displayAsGroup` is disabled, matching variants are returned and rendered individually instead of being grouped or remapped.

The new database field `product_stream.display_as_group` defaults to `1`, so existing product streams keep the previous grouped behavior after migration unless they are changed explicitly.
Also, `ProductStreamBuilderInterface` and `buildFilters()` are deprecated and will be removed in `v6.8.0.0`; use the new `AbstractProductStreamBuilder::enrichCriteria()` as the primary extension point instead.

### New `Criteria::excludeFields()` for reduced entity reads

`Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria::excludeFields()` is a denylist counterpart to `addFields()`: it loads the full, typed entity (and its associations) but omits the named storage columns from the read — useful to skip heavy, off-page columns (for example a large `product.description`) without loading them for every row.

Unlike `addFields()`, which is an allowlist that returns `PartialEntity` instances and drops everything not listed, `excludeFields()` returns the regular entity type (e.g. `ProductEntity`) with the excluded properties left at their default value. Typed getters, `instanceof` checks and `*.loaded` subscribers therefore keep working. It cannot be combined with `addFields()` on the same criteria, and required or write-protected top-level fields cannot be excluded — attempting to exclude one (e.g. `stock`) or an unknown field throws a `DataAbstractionLayerException`.

Product listings now use this instead of the previous field allowlist: when reduced listing loading (`core.listing.partialDataLoading`) is enabled, listings load full product entities minus `description`, `keywords` and `customSearchKeywords`, so `customFields`, associations and other data remain available. As a result the `Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader::PARTIAL_LISTING_FIELDS` constant is deprecated and will be removed in `v6.8.0.0`.

### Mail template simulation supports form data

Mail template simulation now provides sample data for the `contactFormData`, `reviewFormData` and `revocationRequestFormData` variables, so simulating these form templates no longer fails.

Extensions that add their own forms can supply sample data for their form variables too. Declare the variable as `Shopware\Core\Framework\Event\EventData\FormDataObjectType` (instead of a schemaless `ObjectType`) in the event's `getAvailableData()`, and provide the data via the new `Shopware\Core\Content\MailTemplate\Service\Event\MailDataSimulatorFormDataEvent`:

```php
public function provideFormData(MailDataSimulatorFormDataEvent $event): void
{
    if ($event->flowEventName === 'my_custom_form.send' && $event->variableName === 'myCustomFormData') {
        $event->setData(['field' => 'value']);
    }
}
```

### Deprecated `UnmappedFieldException` in the DBAL sub-namespace

`Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\UnmappedFieldException` is deprecated in favor of the new `Shopware\Core\Framework\DataAbstractionLayer\Exception\UnmappedFieldException`. The deprecated class keeps working and will be removed in Shopware 6.8.

`DataAbstractionLayerException::unmappedField()` returns the deprecated class while the `v6.8.0.0` flag is off and the new class once it is active. Prepare your code now:

- Switch your `use` and `catch` statements to the new `Shopware\Core\Framework\DataAbstractionLayer\Exception\UnmappedFieldException`.
- While you still support the deprecated version, catch both classes, since they do not share a common parent.

## Storefront

### Deprecated `type` variable in address manager templates

The Twig variable `type` in the address manager modal templates (`address-manager-modal-list.html.twig`, `address-manager-modal-create-address.html.twig`, and `address-manager-item.html.twig`) is deprecated in favor of `addressType`.
The old variable remains available during the transition and will be removed with Shopware 6.8.
Themes and plugins that extend these templates should migrate to `addressType`.

### Form validation messages use Storefront snippets

Validation errors rendered by the Storefront `FormController` for contact, newsletter, and revocation forms are now translated from the violation code through Shopware's snippet system. This ensures that the active Storefront language is used instead of Symfony's validator translation catalogue. Plugin authors using custom constraints in these forms should provide matching `error.<violation-code>` entries in `Resources/snippet/storefront.<locale>.json`.

### Link categories get SEO URLs again and redirect to their target

Categories of type "link" are no longer excluded from SEO URL generation in `NavigationPageSeoUrlRoute`. Since link categories redirect to their configured target when opened, their own SEO URL (e.g. from an old bookmark, an external link, or a category that was switched from type "page" to "link") now resolves to that redirect instead of a 404. Categories of type "folder" remain excluded, and link categories are still omitted from the sitemap. Existing shops get the URLs (re)generated with the next category indexing, e.g. via `bin/console dal:refresh:index`.

### robots.txt allows crawling product feed tracking URLs

The default storefront `robots.txt` now emits `Allow: /*referringSalesChannel=` alongside the existing `Disallow: /*?`. Product feed links (the sales-channel tracking feed used by agentic commerce) carry a `referringSalesChannel` query parameter; the blanket `Disallow: /*?` previously stopped Googlebot from crawling those landing pages, which caused Google Merchant Center to disapprove the products. The clean, parameter-free URL is still what gets indexed via the page's `rel=canonical`. Plugins that emit their own tracking parameters can add an equivalent `Allow` directive by subscribing to `RobotsPageLoadedEvent`.

### Paginated storefront URLs now have unique canonical URLs

Storefront listing pages now include their page number in the canonical URL when pagination is used. This ensures that each paginated page has its own canonical URL, allowing search engines to index the pages in the sequence correctly.

### Deprecated `AbstractDomainLoader::load()` in favor of `loadDomains()`

`Shopware\Storefront\Framework\Routing\AbstractDomainLoader::load()` is deprecated and will be removed with Shopware 6.8. Use the new `loadDomains()` method instead, which returns a `Shopware\Storefront\Framework\Routing\Struct\DomainCollection` of `Shopware\Storefront\Framework\Routing\Struct\DomainStruct` objects, keyed by domain URL.

`loadDomains()` is already available: its default implementation builds the collection from `load()` for backward compatibility, but will become abstract with 6.8. If you decorate `AbstractDomainLoader`, implement `loadDomains()` in your decorator. If you consume the result, look up entries via the collection (e.g. `$domains->get($url)`) and access the values as objects (e.g. `$domain->url`) instead of array keys (`$domains[$url]['url']`).

### FormFieldToggle can toggle related submit button labels

The storefront `FormFieldToggle` plugin now supports optionally updating a related button label when the toggle value changes.

This is useful for dynamic forms (for example subscribe vs unsubscribe flows) where hidden/visible field groups and the submit action label should stay in sync without introducing a dedicated custom plugin.

For extension and theme developers, two optional data attributes are available on the controlling field:

- `data-form-field-toggle-button-target`: CSS selector for the related button.
- `data-form-field-toggle-button-text`: Alternate button text that is applied when the toggle target is hidden.

If those attributes are not provided, `FormFieldToggle` behaves exactly as before.

## API

### Store API OpenAPI: JSON schema files take precedence over generated entity schemas

The `StoreApiGenerator` now checks whether a component schema already exists in the JSON schema files before using the OpenAPI schema generated from the PHP `EntityDefinition`. If a match is found, the PHP-generated OpenAPI component is ignored.

JSON schema files are now the sole source of truth for any entity they define. Properties, required fields, and other schema details from the PHP `EntityDefinition` will not be merged into the JSON schema.

If you maintain a bundle that provides both a PHP `EntityDefinition` and a JSON schema file under `Resources/Schema/StoreApi/components/schemas/` for the same entity, ensure the JSON file is complete. The PHP `EntityDefinition` remains responsible for DAL and internal entity handling.

All core Store API entity components are now JSON-owned. The unused PHP-generated `LanguageJsonApi`, `MainCategoryJsonApi`, `NewsletterRecipientJsonApi`, `PaymentMethodJsonApi`, `SalutationJsonApi`, and `ShippingMethodJsonApi` compatibility components are no longer emitted; use their flat component counterparts instead.

See the [JSON as the Source of Truth for API Schema](https://github.com/shopware/shopware/discussions/15100) RFC for the full rationale and roadmap.

### Purchase prices removed from Store API order line item payloads

Order line item JSON serialization no longer exposes product `purchasePrices` in the payload returned by Store API order responses.
Purchase prices are confidential cost data and were not intended to be part of customer-facing APIs.
Headless storefronts, apps, and integrations must stop reading `orders.elements[].lineItems[].payload.purchasePrices`; there is no Store API replacement for this confidential value.
At PHP level, the raw payload remains available through `LineItem::getPayload()`, `LineItem::getPayloadValue()`, and `OrderLineItemEntity::getPayload()`, but `LineItem::jsonSerialize()` and `OrderLineItemEntity::jsonSerialize()` omit protected purchase prices from API output.
Because the field is removed during JSON serialization, the change applies to existing and new orders without rewriting historical order payloads.

### Image CMS element no longer emits a default `min-height` outside cover mode

The `min-height` of the image CMS element (`cms_slot` of type `image`) is now only meaningful in the `cover` display mode. New image elements default to an empty `minHeight` instead of `340px`, the Administration clears the value when switching away from `cover`, and the Storefront only applies a `min-height` (falling back to `340px`) when the display mode is `cover`. This fixes a forced height being applied in the `standard` and `stretch` display modes.

For the Storefront this is purely a rendering fix. Headless and Composable Frontends that read `config.minHeight.value` from the Store API should gate the value on `config.displayMode.value === 'cover'`, because relying on the previous `340px` default in non-cover modes no longer reflects the rendered behaviour. Existing image elements keep their stored `minHeight`; only newly created elements use the new empty default.

### DAL write event listeners no longer expand API ACL requirements

DAL post-write events such as `EntityWrittenContainerEvent` and entity-specific `.written` events are now dispatched in system scope after Admin API and Sync API writes, while preserving the original context source.

This matters for plugins that subscribe to core write events and update their own entities as a side effect.
Previously, a listener on an event such as `product.written` still ran in the CRUD context of the triggering API request.
When that listener wrote an extension-owned entity, the API user also needed permissions for that extension entity, even though the submitted request only changed products.
Activating such a plugin could therefore change the required ACL permissions for existing Admin API or Sync API clients.

With this change, listener-side DAL writes are treated as trusted system-side follow-up work of the original write.
API consumers only need the privileges required for the submitted write payload; plugin-internal denormalization, synchronization, indexing, or bookkeeping writes performed from DAL write listeners no longer expand the caller's ACL requirements.

Extension authors can still inspect who triggered the write via `$event->getContext()->getSource()`.
If a listener intentionally wants to make a side effect depend on the triggering user or integration, it should check the source explicitly instead of relying on `$event->getContext()->getScope()` being `Context::USER_SCOPE`.
No adoption is required for normal write-event listeners; remove any extra API permission requirements that only existed to satisfy listener-internal entity writes.

Private media visibility is not implicitly widened by this change.
During DAL write-event dispatch, Shopware marks the context with `Context::SYSTEM_SCOPE_DAL_WRITE_EVENT` so private media searches still apply normal visibility restrictions.
If a listener intentionally needs private media access, wrap that specific read in `$context->scope(Context::SYSTEM_SCOPE, ...)`; explicit system-scope reads continue to opt in to private media visibility.

### Manage translation downloads via the Admin API

Translation management — previously only possible through the `translation:list`, `translation:install`, and `translation:update` CLI commands — is now available through the Admin API, so it can be driven from the Administration without shell access:

- `GET /api/_action/translation/list` — lists every configured locale, merging its local install state with the remote metadata (`{ total, items: [{ locale, name, lastUpdate, progress, updateAvailable, isPseudoLanguage }] }`). `lastUpdate` is the local install timestamp (`null` when not installed), while `progress` comes from the remote metadata (`null` when the remote source is unavailable).
- `GET /api/_action/translation/meta` — returns configuration metadata for the translation UI (`{ builtInLocales, communityTranslationsUrl, documentationUrlSnippetKey, completenessThreshold }`).
- `POST /api/_action/translation/install` — downloads and installs translations for the given `locales` (or all configured locales when `all` is `true`); created languages are activated unless `activate` is `false`. Returns `{ updated, skipped, unavailable }`, where `unavailable` lists requested locales that have no translation available.
- `POST /api/_action/translation/update` — updates all installed translations. Returns `{ updated, skipped, unavailable }`.
- `DELETE /api/_action/translation/{locale}` — removes the downloaded translation files and the metadata entry for a locale. The associated `language`, `locale`, and `snippet_set` records are left untouched and remain manageable through their regular entity endpoints.

The routes are guarded by the new `system:translation` ACL privilege (`read` for listing and metadata, `create` for install, `update` for update, `delete` for uninstall).

`install` and `update` process the requested locales synchronously during the request, downloading each locale's snippet files in turn. Installing many locales at once — in particular `all: true`, which covers every configured locale — can therefore take a while, and the operation is not atomic: if one locale fails, the locales processed before it remain installed.

Two events are dispatched from the underlying services (so they fire for both the Admin API and the `translation:*` CLI commands), giving extensions a targeted hook instead of having to filter generic DAL write events:

- `Shopware\Core\System\Snippet\Event\TranslationLoadedEvent` — after a locale's translations are downloaded and installed (carries the locale and the `Context`).
- `Shopware\Core\System\Snippet\Event\TranslationRemovedEvent` — after a locale's downloaded files and metadata entry are removed (carries the locale).

### Download media files via the Admin API

The Admin API provides `GET /api/_action/media/{mediaId}/download` to download the binary file of a media entity.
Depending on the configured media storage and download strategy, the route may either stream the file from Shopware or respond with a redirect to the resolved download URL.

For Administration clients that need to decide whether to trigger a direct browser download or fall back to an authenticated blob request, the Admin API now also provides `GET /api/_action/media/{mediaId}/download/prepare`.
The route is guarded by the existing `media:read` ACL privilege and returns a small JSON payload describing whether the client should use an external URL or perform the authenticated blob download through Shopware.

## App System

### Deprecation of inline `<custom-fields>` in `manifest.xml`

Defining custom fields inline in `manifest.xml` via the `<custom-fields>` element is deprecated. Use a separate `Resources/config/custom-fields.xml` file instead. The inline definition will be removed in v6.8.0.

When an app has a `Resources/config/custom-fields.xml` file, it takes priority over the inline manifest definition. If only the inline definition exists, a deprecation warning is triggered.

This deprecation was withdrawn in 6.7.17.0.
Inline custom fields stay supported in 6.8, see "Inline `<custom-fields>` in `manifest.xml` stay supported" in the 6.7.17.0 section.

### Tax provider priority is preserved across app updates

An app tax provider's `priority` is now only seeded from the manifest when the provider is first installed. App updates no longer touch the priority, so the merchant's manual ordering is retained.

## Hosting & Configuration

### New `GENERATE_SOURCEMAPS` environment variable for production builds

A new `GENERATE_SOURCEMAPS` environment variable controls whether JavaScript sourcemaps are emitted during production builds. Set it to `true` to generate sourcemaps when `NODE_ENV=production`; omit it or set it to any other value to keep the default behaviour (no sourcemaps in production).

This applies to the Storefront webpack build and all Vite builds (Administration core, Administration extension plugins, and Storefront components).

In non-production environments sourcemaps are always generated regardless of this variable.

```bash
GENERATE_SOURCEMAPS=true NODE_ENV=production composer build:js:admin
GENERATE_SOURCEMAPS=true NODE_ENV=production composer build:js:storefront
```

## Administration

### Reworked search behaviour options

The "Search behaviour" card in `Settings > Search` presents the search mode as "Broad search (OR)" and "Exact search (AND)" with short one-line descriptions, replacing the previous "OR"/"AND" labels with example texts. The broad option is now listed first; the stored configuration (`product_search_config.andLogic`) and the template blocks are unchanged. Extensions that override the mode selection (e.g. Advanced Search) can swap the offered options based on their own configuration.

### Digital product upload validation uses backend private media metadata

Administration upload validation for digital products now derives private upload MIME metadata from the effective backend private extension allowlist. Extensions added through `shopware.filesystem.private_allowed_extensions` or `MediaFileExtensionWhitelistEvent` are reflected in `/api/_info/config` and in the digital-product upload UI.

### Snippet inheritance from JSON language files

The snippet detail page (`Settings > Snippets`) now indicates if a snippet is defined in a JSON language file and if it has been changed, displays its original value. Additionally, editors can now restore inheritance from the underlying JSON file.

Clicking the "restore inheritance" icon on an overridden field marks the database record for deletion upon saving. This allows the snippet to fall back to the JSON file value and ensures it stays synchronized with any future updates made to the language file.

### Block additions and renamings

Due to missing blocks and inappropriate block names, the following templates have received new blocks and/or contain blocks which have been deprecated and will be removed in v6.8.0. Use the respective replacements instead:

#### sw-cms-el-config-buy-box.html.twig

Deprecated -> Replacement:

* `sw_cms_element_buy_box_config_product_variant_label` -> `sw_cms_element_buy_box_config_product_selection_label`
* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_buy_box_config_product_select_result_item_inner`

#### sw-cms-el-config-cross-selling.html.twig

Deprecated -> Replacement:

* `sw_entity_single_select_variant_selected_item` -> `sw_cms_element_cross_selling_config_content_products_selection_label`
* `sw_entity_single_select_variant_result_item` -> `sw_cms_element_cross_selling_config_content_products_select_result_item`
* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_cross_selling_config_content_products_select_result_item_inner`

#### sw-cms-el-config-product-box.html.twig

Added:

* `sw_cms_element_product_box_config_product_selection_label`
* `sw_cms_element_product_box_config_product_select_result_item`

Deprecated -> Replacement:

* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_product_box_config_product_select_result_item_inner`

#### sw-cms-el-config-product-description-reviews.html.twig

Deprecated -> Replacement:

* `sw_entity_single_select_variant_selected_item` -> `sw_cms_element_product_description_reviews_config_product_selection_label`
* `sw_entity_single_select_variant_result_item` -> `sw_cms_element_product_description_reviews_config_product_select_result_item`
* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_product_description_reviews_config_product_select_result_item_inner`

#### sw-cms-el-config-product-slider.html.twig

Added:

* `sw_cms_element_product_slider_config_content_products_selection_label`
* `sw_cms_element_product_slider_config_content_products_select_result_item`

Deprecated -> Replacement:

* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_product_slider_config_content_products_select_result_item_inner`

#### sw-product-cross-selling-assignment.html.twig

Added:

* `sw_product_cross_selling_assignment_select_result_item`

Deprecated -> Replacement:

* `sw_entity_single_select_base_results_list_result_label` -> `sw_product_cross_selling_assignment_select_result_item_inner`

# 6.7.12.0

## Features

### Agentic files for sales channels

Sales channels can now publish opt-in agentic files such as `/llms.txt` and `/agents.md`.
Merchants can manage these files in the sales channel details, enable them per sales channel, preview the generated content, and add custom notes without replacing the default content provided by Shopware or extensions.

Core ships the initial `agentic` file family.
The files are rendered from Twig templates, so Shopware, plugins, apps, and themes can contribute or extend content through normal Shopware Twig inheritance.
Extensions can add additional templates under `Resources/views/files/agentic/**.twig`, including nested paths such as `.well-known/*`.

The Admin API exposes documented action routes for listing, reading details, and previewing sales-channel files under `/api/_action/sales-channel-file/{fileFamily}/{salesChannelId}`.

## Storefront

### Optional email fields no longer fail validation when empty

The `FormValidation` helper now treats empty values as valid for the email validator. This aligns with standard `<input type="email">` behavior, ensuring optional email fields are no longer marked invalid when left blank. Fields with the required rule remain unaffected.

### Storefront cache hash no longer varies by language

The HTTP cache hash no longer includes the language id for storefront requests, because the storefront language is derived from the resolved domain URL.
Store API requests still include the language id in the cache hash, as the same Store API URL can return different languages via the `sw-language-id` header.

### Central extension point for content before/after list prices

A new template `@Storefront/storefront/component/product/list-price-affix.html.twig` is rendered inside every list price display (product box, product detail buy widget, advanced pricing table). It replaces the deprecated `listing.beforeListPrice` / `listing.afterListPrice` snippets as the single place to inject content around list prices.

Content can be provided in two ways:

- Without code: create a translation snippet with a custom key and enter that key in the new sales-channel-aware system config settings `core.listing.beforeListPriceSnippetKey` / `core.listing.afterListPriceSnippetKey`. The snippet content is rendered sanitized, wrapped in a `list-price-affix list-price-affix-{before|after}` span.
- In a theme or plugin: override the block `component_list_price_affix_content` once; the `position` variable (`before` / `after`) allows position-specific output.

### Thumbnail `sizes` attribute now emits a value for the XXL breakpoint

The auto-generated `sizes` attribute produced by `thumbnail.html.twig` now includes a value for the XXL breakpoint. The `xxl` key is the open-ended top (`container / columns`), and `xl` is a closed range bounded by `breakpoint.xxl - 1`, matching the pattern used by smaller breakpoints. Templates that pass a manual `sizes` map to `sw_thumbnails` should add an `xxl` entry to keep parity.

### Use Bootstrap variable for headings spacing

The hard-coded CSS `margin-bottom` was removed from HTML headlines H1-H6. The bootstrap variable `$headings-margin-bottom` can now be used to set the bottom spacing of headlines.

### Storefront XHR login failures now keep HTTP 403

Storefront requests that require a logged-in customer no longer redirect to the login page for XMLHttpRequests when the customer session is no longer valid.
The original `403 Forbidden` response is preserved.
Regular page requests still redirect to the login page.
This prevents expired sessions from creating redirect chains from XHR endpoints to page controllers and fixes the follow-up failure where the redirected XHR request reaches the login page, which does not allow XHR access.
JavaScript clients can now handle the failed unauthenticated XHR response explicitly.

### Mail templates can access storefront theme configuration

Mail templates rendered for a sales channel now receive a temporary `salesChannelContext` and the assigned `themeId`.
This allows Twig helpers such as `theme_config()` to resolve storefront theme configuration in mails without replacing the existing core `context` variable.
The shared `MailTemplateRenderContextEvent` is dispatched for both sent mails and preview/simulation rendering so extensions can enrich mail template data through one hook.

### Google Ads Enhanced Conversions

A new Enhanced Conversions option was added to the Google Analytics integration. When enabled in the sales channel analytics settings, the checkout finish page sends the SHA256-hashed customer email address via `gtag('set', 'user_data', ...)` to support Google Ads Enhanced Conversions. Email addresses are normalized according to Google's requirements before hashing.

A new `enhanced_conversions` boolean field was added to `SalesChannelAnalyticsDefinition` and `SalesChannelAnalyticsEntity`.

New extensible Twig block `page_checkout_finish_enhanced_conversions` has been added to `finish-details.html.twig`.

### Country state field visibility in address forms

Storefront address forms now respect the country `displayStateInRegistration` setting.
When disabled, the country state field is hidden unless `forceStateInRegistration` is enabled, in which case the required state field is still shown.
During the update, `displayStateInRegistration` is activated for every country that has at least one configured state/region.
This keeps existing storefront address forms showing their state selector until the setting is disabled explicitly.

### Checkout gateway blocked method fallback

Storefront checkout cart and confirm page loading now resolves payment and shipping methods blocked by the checkout gateway before rendering the page.
The fallback method is selected from the checkout gateway response, preferring the sales-channel default method when available and otherwise using the first available method declared by the gateway.

### Customer address fields are trimmed on new writes

Customer address fields submitted through storefront registration and address updates are now trimmed before they are written.
This prevents leading or trailing whitespace from being stored in standard address fields such as first name, last name, street, city, and zipcode.

Existing customer address records are not changed.

### New `contentSelector` option for the `AlertAriaPlugin`

The `AlertAriaPlugin` now supports a `contentSelector` option to define the content element inside the `aria-live` region that is toggled to trigger the screenreader.
It defaults to `.alert-content-container`. Override it when applying the plugin to custom markup that is not based on the alert template:

```twig
<div class="cart-live-update visually-hidden"
     role="status"
     aria-live="polite"
     data-alert-aria="true"
     data-alert-aria-options='{{ { contentSelector: ".cart-live-update-content" }|json_encode }}'>
    <div class="cart-live-update-content">
        {# ... content that should be announced ... #}
    </div>
</div>
```

## API

### Plain JSON API includes preserve extension wrappers

The Admin API plain JSON encoder now keeps extension association fields inside the `extensions` object when they are selected through `includes`.
For example, including an extension association such as `toOne` on an entity returns `extensions.toOne` instead of promoting `toOne` to the top-level response.
Nested extension entities also respect their own include definitions, so API clients can filter extension payload fields consistently.

### Customer email uniqueness is enforced on writes

Admin API and Sync API customer writes now enforce the same non-guest customer email uniqueness rules as the Administration customer form and Store API registration flows.
When `core.systemWideLoginRegistration.isCustomerBoundToSalesChannel` is disabled, a non-guest customer email must be unique globally.
When the setting is enabled, duplicate non-guest emails are only accepted for customers bound to different sales channels.
Extensions can use `Shopware\Core\Checkout\Customer\Validation\CustomerEmailUniqueChecker` with `CustomerEmailUniqueCheck` to apply the same configuration-aware uniqueness rules.

### Number range previews can target a concrete number range

The Admin API now supports previewing a persisted number range by id via `/api/_action/number-range/{numberRangeId}/preview-pattern`.
Use this route when editing an existing number range, because it reads the state for the concrete `number_range.id`.

The previous type-based preview route `/api/_action/number-range/preview-pattern/{type}` remains available in 6.7 for backwards compatibility, but is deprecated and will be removed in 6.8.
It can only resolve global number ranges and therefore does not support non-global number range state.
The allocation route `/api/_action/number-range/reserve/{type}` is unchanged.

### Empty `sw-*` id headers are treated as unset

Admin API and Store API requests now treat empty ID headers such as `sw-language-id`, `sw-currency-id`, `sw-app-integration-id`, and `sw-app-user-id` the same as missing headers.
Empty values fall back to the default request context instead of being forwarded as invalid UUIDs.
Whitespace-only values are still rejected as malformed IDs.

For cache efficiency, clients should consistently either omit `sw-language-id` and `sw-currency-id` or send them empty when they intentionally want default context resolution, because these headers can participate in reverse-proxy cache keys.

### Administration users receive default runtime privileges

Authenticated Administration users now receive the default privileges required by global Admin helpers: `language:read`, `locale:read`, `message_queue_stats:read`, `log_entry:create`, `currency:read`, and `country:read`.
The Administration role editor also adds these privileges to newly generated role permission sets.

## Core

### Filter DAL entity write results with a typed collection

`EntityWrittenEvent::getResults()` now returns an `EntityWriteResultCollection` that keeps each payload associated with its operation and primary key.
Extension listeners can use `only()` to select write operations, `withPayloadProperties()` to select results containing any of the given payload properties, and `getPrimaryKeys()` to extract the filtered identifiers.
`EntityWrittenContainerEvent::getResults(string $entityName)` provides the same API for one entity in a container event.
The existing `getWriteResults()` methods remain unchanged.

### Rule Builder: new "Quantity per item" condition

A new line item rule condition `LineItemPerItemQuantityRule` (`cartLineItemPerItemQuantity`) was added. It matches the cart against the quantity of each individual line item, without selecting a specific product.

### Storefront snippets of self-managed apps are loaded

Storefront snippet files (`Resources/snippet/*.json`) shipped by self-managed apps (services) are now loaded.
Previously, the snippet loader resolved app snippets only from the local app directory, which self-managed apps do not have, so their storefront snippets were silently ignored.
The snippet files are now resolved through the app source system, the same way assets, scripts, and admin snippets of self-managed apps already are.
Service developers no longer need to work around missing storefront translations; the same app zip now behaves identically whether installed as a regular app or as a service.

### Deprecation of `shopware.cache.cache_compression` and `shopware.cache.cache_compression_method` config options

The `shopware.cache.cache_compression` and `shopware.cache.cache_compression_method` configuration options are deprecated and will be removed in v6.8.0.0. Please use the new `shopware.cache.compress` and `shopware.cache.compression_method` options instead.

#### Before

```yaml
shopware:
    cache:
        cache_compression: true
        cache_compression_method: 'gzip'
```

#### After

```yaml
shopware:
    cache:
        compress: true
        compression_method: 'gzip'
```

### Stored mail template type data deprecated

The persisted `mail_template_type.template_data` column is deprecated and will be removed in Shopware 6.8.
It was only used as stored preview data and is no longer needed after the mail template preview refactoring.

Use explicit `templateData` in the mail preview and send APIs, or generated data from the simulate endpoint, instead.
The mail API request payloads `templateData` and `mailTemplateData` remain supported and are not part of this deprecation.

### Pluggable thumbnail image processor

The thumbnail generation pipeline now uses a `ThumbnailProcessorInterface` instead of a hardwired GD implementation.
Two processors ship out of the box:

- `GdImageThumbnailProcessor` — uses the PHP GD extension and is the default.
- `ImagickThumbnailProcessor` — uses the PHP Imagick extension, if installed.

Switch between them in `config/packages/shopware.yaml`:

    shopware:
      media:
        thumbnail_processor: imagick   # or "gd" (default)

Both processors work with the new `ThumbnailImage` DTO (`Shopware\Core\Content\Media\Thumbnail\DTO\ThumbnailImage`), which is a thin wrapper carrying the underlying image resource.
`ThumbnailService` only ever deals with `ThumbnailImage` objects and is fully agnostic of the concrete library.

### Core Twig `config()` helper

The Twig `config()` helper is now provided by the core Twig environment so non-storefront templates can read sales-channel-aware system configuration.
Twig templates can continue using `config('my.config.key')` unchanged.

The PHP methods `Shopware\Storefront\Framework\Twig\Extension\ConfigExtension::config()` and `Shopware\Storefront\Framework\Twig\TemplateConfigAccessor::config()` are deprecated.
PHP code should use `SystemConfigService` directly instead.

### Number range value generator interface deprecated

`NumberRangeValueGeneratorInterface` is deprecated in favor of `AbstractNumberRangeValueGenerator`.
Custom number range value generator implementations and decorators should extend the abstract class instead.
Implement `previewPatternByNumberRangeId()` for persisted number-range previews and continue using `getValue()` for actual number allocation.

The type-based `previewPattern()` method remains available for backwards compatibility in 6.7, but is deprecated and will be removed in 6.8.
Use `previewPatternByNumberRangeId()` when previewing or editing an existing number range.

### Orders no longer break on missing rule conditions in price definitions

If an order's `AbsolutePriceDefinition`, `CurrencyPriceDefinition`, or `PercentagePriceDefinition` references a rule condition that is no longer registered (e.g. a plugin contributing it has been uninstalled), `PriceDefinitionFieldSerializer` no longer throws `ConditionTypeNotFound`/`InvalidConditionException`. Such conditions are substituted with a new internal `UnknownConditionRule` whose `match()` always returns `false`.

The original rule payload is preserved verbatim on reads, order versioning and normal saves, so the order stays fully accessible and editable in the Administration and is restored automatically once the contributing plugin is reinstalled. Recalculation also succeeds, but because it recomputes the cart, a discount whose missing condition no longer matches any line item is removed (fail-closed) rather than preserved — so an order that is recalculated and saved may lose that discount line. When that happens, the recalculation result now contains a `promotion-discount-unknown-condition` warning (`PromotionDiscountUnknownConditionError`, shown as a notification in the Administration order detail page), so the discount is not removed silently.

Note that `match()` returning `false` only yields a fail-closed result for a standalone condition or inside an `AndRule`. Inside an `OrRule`/`XorRule` the surrounding container can still match through its other branches, and inside a `NotRule` the result is inverted to always-match.

Note for API consumers: writes to price-definition fields that reference an unregistered rule condition are now accepted instead of rejected, so order versioning and saves keep working. A mistyped condition name in an Admin API write is therefore no longer reported as a validation error — the condition is stored as-is and will simply never match.

### Elasticsearch: Dedicated `completion` field for admin-search autocomplete

Admin-search autocomplete now flows through a new `completion` field (ngram-indexed, populated with name-shaped values per entity). The ngram subfield has been dropped from `text`/`textBoosted` so identifiers (EAN, productNumber, orderNumber, etc.) no longer feed ngram scoring — fixing a regression where a full GTIN search could be outranked by unrelated products with overlapping digit substrings.

Run `bin/console es:admin:index` after deploying. Identifier search works immediately on the old index; substring autocomplete is degraded to prefix-only until the reindex completes.

### Type-safe subscription helpers on `Extension`

`Shopware\Core\Framework\Extensions\Extension` now exposes three static helpers — `onPre()`, `onPost()`, and `onError()` — that return the dispatched event name for the corresponding phase. Extensions need `::NAME` constant for the methods to work.

Use them in `getSubscribedEvents()` instead of string concatenation or `ExtensionDispatcher::pre/post/error()`:

```php
public static function getSubscribedEvents(): array
{
    return [
        ResolveListingExtension::onPre()  => 'method1',
        ResolveListingExtension::onPost() => 'method2',
        ResolveListingExtension::onError() => 'method3',
    ];
}
```

Dispatchers and subscribers no longer have to concatenate event-name strings - it gives type safety, IDE autocomplete, and rename-refactor support. Also subscribers don't have to depend on `ExtensionDispatcher`.

The previous styles — `MyExtension::NAME . '.post'` and `ExtensionDispatcher::post(MyExtension::NAME)` — continue to work and are not deprecated. No migration is required.

### Telemetry metrics evolution

The telemetry metrics abstraction behind the `TELEMETRY_METRICS` feature flag received several improvements ahead of stabilization in 6.8.
See [ADR 2026-04-23](./adr/2026-04-23-telemetry-v2-metrics-evolution.md) for the full reasoning.

- **Breaking**: `MetricTransportInterface` now requires a `flush()` method. Implement it as a no-op if the transport does not need lifecycle management. A new `TelemetryFlushListener` calls `flush()` on `kernel.terminate`, `console.terminate`, and (throttled) on `WorkerRunningEvent` so emissions from long-running workers reach the backend.
- Global kill-switch `shopware.telemetry.metrics.enabled` disables emission and removes services tagged `shopware.telemetry.subscriber` / `shopware.telemetry.periodic_metric_collector` via a compiler pass — zero overhead when off.
- Per-label validation policies: each label in a metric definition must declare either `allowed_values` or `policy: open`. Unknown values are handled per `policy` (`replace` / `discard` / `open`), with type-aware defaults (additive types replace, gauges discard). Unknown label names throw in dev/test and log at error level in production; replacements log at notice level in dev/test so typos like `GETT` vs `GET` surface during development.
- `PeriodicMetricCollectorInterface`: tag a service with `shopware.telemetry.periodic_metric_collector` to have its metrics collected by the `telemetry.collect_periodic_metrics` scheduled task (default 5 minutes, tunable via the standard scheduled-task administration). Useful for expensive aggregations and info metrics.
- New `Telemetry` facade: inject `Telemetry` to call `emit(ConfiguredMetric)` and `instrument(callback, DurationMetric?, Span?)` for combined duration metrics and profiler spans through a single entry point.
- Config cleanup: `allow_unknown_labels`, `allow_unknown_label_values`, and `enable_internal_metrics` are deprecated (superseded by per-label policies and per-metric `enabled`).

### Auto-resend double opt-in confirmation email on failed login

When a customer with an unconfirmed double opt-in account tries to log in, Shopware now automatically resends the confirmation email if the original was sent more than a configurable interval ago.

The interval is controlled by the new system config setting `core.loginRegistration.doubleOptInResendInterval` (default: `24` hours). Setting it to `0` disables the auto-resend entirely.

Successful password recovery now also confirms an unconfirmed double opt-in customer account, because completing the recovery flow proves access to the account email address.

### Standardized CLI JSON output flag

CLI commands now consistently use `--format json` to request JSON output. The previously used `--json` and `--output json` options are deprecated and will be removed in Shopware 6.8.0.0.

Affected commands:

- `bin/console user:list --json` → `bin/console user:list --format json`
- `bin/console app:list --json` → `bin/console app:list --format json`
- `bin/console plugin:list --json` → `bin/console plugin:list --format json`
- `bin/console dal:validate --json` → `bin/console dal:validate --format json`
- `bin/console sales-channel:list --output json` → `bin/console sales-channel:list --format json`

### `cache:watch:delayed` shuts down gracefully

The `cache:watch:delayed` command now stops cleanly on `SIGINT`/`SIGTERM` instead of being killed mid-loop, and exposes a configurable `--interval` option (microseconds) for the poll frequency.

### New `sha256` Twig filter

A new `sha256` Twig filter is available alongside the existing `md5` filter. Both accept strings and arrays (arrays are JSON-encoded before hashing) and return the hex-encoded hash.

### Variants can now be searched by parent product name

The new `parent.name` search field allows variants to be found through their parent product name and ranked independently from the variant's own `name`.

The field is disabled by default. Enable `parent.name` in the product search configuration to make this behavior active and adjust its ranking there.

### Reduced product data in listings via description teaser

Product listings can now load a shortened, HTML-free excerpt of the product description instead of the full text, which significantly reduces database load, transfer size and memory usage for catalogs with large descriptions. Previously the complete description was loaded for every product box even though the storefront only displays a few clamped lines.

This reduced loading is **enabled for fresh installations** and **disabled for existing shops**, which keep the full listing loading on update and can opt in per sales channel via the new `core.listing.partialDataLoading` setting (Settings > Products). When enabled, the product listing route loads a curated, reduced field set covering the default product boxes; listing products are then partial entities. Only enable it if your theme and extensions work with the reduced product data in listings.

A new read-only, translatable `descriptionTeaser` field is available on `product` (and `product_translation`). It is derived from the description on write (HTML stripped, truncated to 512 characters) and exposed via the Store and Admin API. The stripping is configurable through the `html_sanitizer` field set `product_translation.descriptionTeaser`. Existing products are backfilled asynchronously: the migration schedules the `product.description_teaser.indexer`, which runs over the message queue after the update (or manually via `bin/console dal:refresh:index`).

### Agentic Commerce product export and tracking classes deprecated

The following classes related to Agentic Commerce product exports, providers, and sales channel tracking are deprecated and will be removed in Shopware 6.8.0:

- `Shopware\Core\Content\ProductExport\Provider\AbstractAgenticCommerceProductExportProvider`
- `Shopware\Core\Content\ProductExport\Provider\AgenticCommerceProductExportProviderRegistry`
- `Shopware\Core\Content\ProductExport\Provider\GoogleProductExportProvider`
- `Shopware\Core\Content\ProductExport\Provider\OpenAiProductExportProvider`
- `Shopware\Core\Content\ProductExport\Validator\JsonlRowParser`
- `Shopware\Core\Content\ProductExport\Validator\OpenAiProductExportValidator`
- `Shopware\Core\Content\ProductExport\Validator\GoogleProductExportValidator`

This functionality will be available in the **Agentic Commerce extension (SwagAgenticCommerce)** instead.

## Administration

### `sw-select-field` forwards `aria-label` to the native select

The deprecated `sw-select-field` now passes through `aria-label` and `aria-labelledby` attributes to the underlying native `<select>` element. Previously these attributes were applied to the wrapping field component but never reached the form control, leaving selects without an accessible name (e.g. the range picker of `sw-chart-card`). Plugins that render a `sw-select-field` without a visible `<label>` can now give it an accessible name by passing `aria-label` / `aria-labelledby`.

### Cache-relevant extension configuration fields

As a follow-up to [Reduced HTTP cache invalidation on system config changes](#reduced-http-cache-invalidation-on-system-config-changes), plugin and app `Resources/config/config.xml` files can now mark fields that affect cached storefront output with the `cache-relevant="true"` attribute on `<input-field>` or `<component>`.

When a marked field is changed in the Administration system config renderer, the save request explicitly sends `silent=false`, so HTTP cache entries tagged with `system.config-{salesChannelId}` are invalidated. Unmarked fields keep the default system config write behavior.

### Storefront icon cache and speculation rules can be configured per sales channel

The Storefront settings Administration page now allows the icon cache and speculation rules settings (`core.storefrontSettings.iconCache` and `core.storefrontSettings.speculationRules`) to be configured per sales channel.
`core.storefrontSettings.asyncThemeCompilation` remains a global setting and was moved into a separate Theme configuration card.

The storefront runtime now resolves the icon cache setting with the active sales channel id, matching the sales-channel-aware speculation rules lookup.
The old `sw_settings_storefront_smtp_settings` block is deprecated and will be removed in v6.8.0.

### Analytics settings split into Configuration and Tracking cards

The analytics settings view in `sw-sales-channel-detail-analytics` was split into two cards: Configuration (general settings like tracking ID, active state, anonymize IP) and Tracking (order tracking, offcanvas cart tracking, enhanced conversions).

New extensible Twig blocks `sw_sales_channel_detail_analytics_configuration`, `sw_sales_channel_detail_analytics_tracking`, `sw_sales_channel_detail_analytics_tracking_description`, and `sw_sales_channel_detail_analytics_fields_enhanced_conversions` have been added.

### Rule Builder cart total condition labels adjusted

Rule Builder cart total condition labels now describe more clearly which cart value they evaluate. The internal condition names remain unchanged for backwards compatibility.

| Internal name | EN old -> new | DE old -> new | What it checks |
| --- | --- | --- | --- |
| `cartCartAmount` | Grand total -> Cart total (incl. shipping) | Gesamtsumme -> Warenkorb-Gesamtsumme (inkl. Versand) | `cart.price.totalPrice` - final cart price incl. shipping/tax/discounts |
| `cartPositionPrice` | Total -> Cart sum of items (excl. shipping) | Summe -> Summe der Positionen (ohne Versand) | `cart.price.positionPrice` - sum of all items, no shipping |
| `cartGoodsPrice` | Subtotal of all items -> Subtotal of goods (excl. discounts/fees) | Zwischensumme aller Positionen -> Zwischensumme der Warenpositionen (ohne Rabatte/Zuschläge) | Sum of goods item prices, excl. shipping/promotions |
| `cartTotalPurchasePrice` | Total of all purchase prices -> Sum of purchase prices | Summe aller Einkaufspreise -> Summe der Einkaufspreise | Sum of purchase/cost prices across all items |
| `cartLineItemTotalPrice` | Item subtotal -> Item total (qty × price) | Positionszwischensumme -> Positionssumme (Menge × Preis) | One item's total, quantity multiplied by unit price |
| `cartLineItemGoodsTotal` | Total quantity of all products -> Total product quantity (units) | Gesamtanzahl aller Produkte -> Gesamtmenge der Produkte (Stück) | Total unit count of goods in the cart |
| `cartGoodsCount` | Total quantity of distinct products -> Number of distinct products | Gesamtanzahl unterschiedlicher Produkte -> Anzahl unterschiedlicher Produkte | Number of distinct products in the cart |

### Rule Builder quantity condition labels disambiguated

| Internal name | EN old -> new | DE old -> new | What it checks |
| --- | --- | --- | --- |
| `cartLineItemWithQuantity` | Item quantity -> Item with quantity | Positionsanzahl -> Position mit Menge | A specific selected product's quantity |
| `cartLineItemsInCartCount` | Quantity of distinct items -> Number of distinct items | Anzahl unterschiedlicher Positionen (unchanged) | Number of distinct line items (all types) |
| `promotionsInCartCount` | Quantity of discounts -> Number of discounts | Anzahl der Rabatte (unchanged) | Number of discount line items |

### `sw-data-grid` column labels fall back to the default locale

Column headers and the column visibility settings in `sw-data-grid` now resolve their labels against the configured i18n fallback locale when the snippet is missing in the current locale, instead of rendering the raw snippet key. This matches the behavior users expect when a translation is only available in English.

### Rule builder shows per-field errors on conditions

Invalid condition inputs are now highlighted individually with a list of the affected fields below the row. All reversed date ranges are reported in one save instead of one at a time.

### Reworked timeframe options in `sw-date-filter`

The order date filter dropdown now offers a 15-entry list, in display order:

1. Today
2. Yesterday
3. Current week
4. Last 7 days
5. Previous week
6. Current month
7. Last 30 days
8. Previous month
9. Current quarter
10. Previous quarter
11. Last 3 months
12. Last 6 months
13. Last 12 months
14. Current year
15. Previous year

"Current ..." entries span the start of the period through today (e.g., current quarter = first day of the quarter through today). "Previous ..." entries cover the full prior period (e.g., previous quarter = the three months before this one). "Last N days/months" remain rolling windows ending today, with calendar-month math (and last-day-of-month clamping) for the months variants so May 31 - 3 months lands on Feb 29 (leap) or Feb 28 (non-leap) rather than rolling forward to March 3.

The previous rolling `lastDay` (-1) and `lastYear` (-365) entries are no longer in the dropdown, but saved filter states keep working: the component now aliases `-1` to `yesterday` and `-365` to `last12Months` on both hydration and programmatic selection. The persisted `from`/`to` are preserved so existing filters continue to resolve the same data, while the dropdown label catches up to the new vocabulary. All boundaries continue to be normalized to the user's timezone.

### Support test file splitting

Administration Jest tests can now be split into multiple files using `*.spec/` directories.
ESLint now warns for Administration test files with 500 lines or more and errors for test files with 1000 lines or more.

### App action button icons are aligned in Administration context menus

App action buttons that use an app manifest icon now render the icon at the normal context-menu size and align it on the same row as the action label.
Previously, the app logo could render oversized or stacked above the action text in Administration action menus, for example on order detail pages.

### Product variants are easier to distinguish in `sw-entity-multi-id-select`

`sw-entity-multi-id-select` now displays product variant option details for product repositories in the selected labels and dropdown results.
This helps extensions and plugin configuration UIs that let merchants select multiple products, because variants with inherited product names no longer appear as identical entries.

### Outside clicks in dropdowns are identified correctly

Administration dropdowns now identify outside clicks correctly when the browser reports a click target outside the dropdown even though the pointer is still over the dropdown.

### Resolving download errors by renaming media

When merchants rename a media file, its URL automatically updates so they can download it without issues.

### Agentic Commerce Administration components deprecated

The following Administration component, methods, and computed properties are deprecated and will be removed in Shopware 6.8:

**`sw-agentic-commerce-tracking-config`** — entire component deprecated.

**`sw-sales-channel-modal-grid`:**
- computed `salesChannelRepository`
- method `isAgenticCommerceSalesChannelType()`
- method `showAgenticCommerceType()`

**`sw-sales-channel-detail`:**
- provide `swSalesChannelDetailGetAgenticCommerceExportConfig`
- data `agenticCommerceExportConfig`
- computed `isAgenticCommerce`
- computed `defaultAgenticCommerceExportConfig`
- method `validateAgenticCommerceExportConfig()`
- method `loadAgenticCommerceExportConfig()`
- method `saveAgenticCommerceExportConfig()`

**`sw-sales-channel-create-base`:**
- method `prefillAgenticCommerceDefaults()`

**`sw-sales-channel-detail-base`:**
- inject `swSalesChannelDetailGetAgenticCommerceExportConfig`
- computed `isAgenticCommerce`
- computed `resolvedAgenticCommerceExportConfig`
- method `getAgenticCommerceExportElementBind()`
- method `getAgenticCommerceExportCardTitle()`
- method `getAgenticCommerceExportCardPositionIdentifier()`
- method `onAgenticCommerceExportFieldUpdate()`

**`sw-sales-channel-detail-product-comparison`:**
- computed `isAgenticCommerce`

This functionality will be available in the **Agentic Commerce extension (SwagAgenticCommerce)** instead.

## App System

### [Opt-in] Webhook delivery rework

Webhook delivery moves to a new dedicated `webhook` Messenger transport, rolled out behind the `WEBHOOKS_REWORK` feature flag.
When the flag is disabled (which is the default), the `webhook` transport forwards to `async` and Messenger owns retries.
When the flag is enabled, every webhook is persisted to a database-backed outbox before the first HTTP attempt, and Shopware controls when and how often each delivery is retried.

With the flag enabled:

- **Failed deliveries are retried for up to four hours.** Failures back off on a fixed `5s → 30s → 5min → 30min → 4h` schedule, so a brief DNS outage or upstream restart does not exhaust retries before the endpoint recovers.
- **Synchronous deliveries are audited.** Deliveries that bypass the queue — those triggered by the admin worker or by forced-sync app lifecycle calls — produce the same audit row as async deliveries, so failures on those paths are inspectable in the database and via the Admin API.
- **In-flight deliveries survive worker crashes.** If a worker dies while sending a webhook, the next worker picks up the in-flight delivery and retries it.
- **Identity headers on every HTTP POST.** Every request carries `X-Shopware-Event-Id`, `X-Shopware-Sequence`, and `X-Shopware-Attempt` headers plus a `source.sequence` field in the body. Consumers can use them to deduplicate retries and reorder events independent of HTTP arrival order. The same headers ship for every webhook, regardless of how it is delivered.

Enabling the flag requires configuration changes — the worker consume command must list the new `webhook` transport, and `shopware.admin_worker.transports` may need updating if it was overridden. Rolling the flag back off also has its own steps. See `UPGRADE-6.7.md` for the full procedure.

Tracked in [shopware/shopware#16560](https://github.com/shopware/shopware/issues/16560).

## Hosting & Configuration

### Google Storage supports application default credentials

Google Storage filesystem configurations can now omit `keyFile` and `keyFilePath`.
When neither option is configured, Shopware lets the Google Cloud PHP SDK resolve credentials through [Application Default Credentials](https://docs.cloud.google.com/docs/authentication/application-default-credentials), such as `GOOGLE_APPLICATION_CREDENTIALS`, local ADC files, or attached service accounts in Google Cloud environments.
See Google's [PHP client authentication guide](https://docs.cloud.google.com/php/docs/reference/help/authentication) for the PHP library lookup behavior.

## Critical Fixes

### Admin worker no longer blocks same-session API requests on PHP session locks

Fixed a session-locking issue that could slow down concurrent Administration requests when the browser-based admin worker is used together with native PHP file session storage.
In that setup, an admin queue worker request could initialize the current PHP session while consuming messages and keep the session file locked until the long-poll request returned.
Concurrent Admin API requests from the same browser session, for example sync or save requests, no longer wait for that admin worker session lock.

# 6.7.11.0

## Features

### [Experimental] MCP Server for AI tool integration

Shopware now includes an experimental MCP (Model Context Protocol) server that lets AI clients like Claude Desktop or Cursor interact with your Shopware instance through a standardized protocol.

The server exposes the full MCP capability set:
- **Tools** for entity management (search, read, create, update, delete), system configuration, state machine transitions, cache management, and storefront product search with sales channel context.
- **Prompts** that give the AI client context about Shopware's data model, criteria format, and best practices.
- **Resources** that expose static reference data (entity list, sales channels, state machines, business events, flow actions) as readable URIs.

All operations respect the authenticated user's ACL permissions and integrate with the Admin API authentication. Integration credentials can be passed directly via `sw-access-key` and `sw-secret-access-key` headers. No separate OAuth token exchange is required. Per-integration allowlists are configurable under Settings -> Integrations to limit which tools, prompts, and resources a given client can see.

To enable this feature, set the `MCP_SERVER` feature flag to `true`. The MCP endpoint is available at `/api/_mcp` and uses the Streamable HTTP transport. Plugins register additional MCP capabilities by tagging services with `mcp.tool`, `mcp.prompt`, or `mcp.resource`. Apps can declare them in their app manifest.

A `debug:mcp` CLI command is available to list all registered MCP tools, prompts, and resources.

### [Experimental] Store API MCP server

A new MCP endpoint at `/store-api/_mcp` accepts standard Store API credentials
(`sw-access-key` + `sw-context-token`) and runs a separate capability registry from
the Admin API endpoint.

Plugins register Store API capabilities via service tags:
`shopware.store_api_mcp.tool`, `shopware.store_api_mcp.prompt`, `shopware.store_api_mcp.resource`.

Browser-based MCP clients are supported: the `mcp-session-id` and `mcp-protocol-version`
headers are allowed and exposed through CORS on API responses.

Both `McpContextProvider` and `StoreApiMcpContextProvider` implement `McpContextProviderInterface`.
Type-hint against the interface in tools that need to work across both API scopes.

Note: endpoint discovery and storefront session authentication are not included. Those
are provided by the UCP SDK.

## API

### New foreign key resolvers for the Sync API

The Sync API now ships seven additional foreign key resolvers, allowing payloads to reference entities by stable human-readable keys instead of UUIDs:

* `currency.iso_code` — resolves a `currency` by its `isoCode` (e.g. `EUR`).
* `locale.code` — resolves a `locale` by its `code` (e.g. `en-GB`). The `en_GB` underscore variant is also accepted.
* `payment_method.technical_name` — resolves a `payment_method` by its `technicalName`.
* `shipping_method.technical_name` — resolves a `shipping_method` by its `technicalName`.
* `document_type.technical_name` — resolves a `document_type` by its `technicalName`.
* `salutation.salutation_key` — resolves a `salutation` by its `salutationKey` (e.g. `mr`).
* `tax.tax_rate` — resolves a `tax` by its `taxRate`. Because `tax_rate` is not unique, the resolver only resolves a value when exactly one tax row matches the given rate; ambiguous rates are left unresolved (combine with `nullOnMissing: true` if appropriate).

Use these inside a Sync payload anywhere a UUID is expected, e.g. `{"currencyId": {"resolver": "currency.iso_code", "value": "EUR"}}`.

### Mail template preview and send routes support richer rendering context

The mail template Admin API now exposes dedicated preview and send routes:

- `/api/_action/mail-template/simulate`
- `/api/_action/mail-template/preview`
- `/api/_action/mail-template/get-data-and-send`
- `/api/_action/mail-template/available-variables`

The preview routes support sales-channel-aware rendering.
`/api/_action/mail-template/preview` accepts `salesChannelId`, `includeHeaderFooter`, and `strictRendering`, and `/api/_action/mail-template/simulate` accepts `salesChannelId` and `strictRendering`.
This allows Administration extensions and custom tooling to preview the final mail output, including sales-channel-specific headers and footers, against the same rendering context used for sending.

`/api/_action/mail-template/get-data-and-send` lets callers resolve a persisted mail template together with entity-based template data before sending.
`/api/_action/mail-template/available-variables` exposes the variable tree for a business event so extensions can build mail-template editing and preview tooling without hardcoding the available data shape.

The `/api/_action/mail-template/send` payload now also has a first-class `extensions` bag for custom mail data.
Arbitrary unknown top-level keys are still forwarded for backwards compatibility in 6.7, but they are deprecated and will stop being forwarded in Shopware 6.8.

## Core

### Backward compatible invalid locales

Added and deprecated `BackwardCompatibleNumberFormatter` to temporarily allow invalid locale strings without throwing exceptions in PHP >=8.4. It will be removed in Shopware 6.8.

### Configurable order deep link expiry

The number of days an order can be accessed via deep link is now configurable via `shopware.yaml`:

    shopware:
      order:
        deep_link:
          expire_days: 30

### Technical media associations can be ignored by `media:delete-unused`

Plugins can now mark technical `media` associations with the new DAL flag `IgnoreInUnusedMediaSearch`.
This prevents `media:delete-unused` from treating metadata-only extensions as real media usage and helps avoid false negatives when removing unused files.
Third-party developers should add this flag to media associations that store technical metadata but do not represent an actual assignment of the media file.

### State machine transitions are locked per entity

State machine transitions now acquire a short-lived lock per entity and context version while the current state is read and the transition history is written.
This prevents concurrent calls to `StateMachineRegistry::transition()` from creating duplicate history entries for the same entity transition.
Extensions that use the registry automatically benefit from the lock; direct SQL or DBAL writes to state fields remain outside this protection.

### Deprecation of RegisterScheduleTaskMessage

The `RegisterScheduleTaskMessage` class and the accompanying message handler `RegisterScheduledTaskHandler` is deprecated and will be removed in Shopware 6.8.0.0, as the message wasn't dispatched anymore.
If you dispatched that message manually, you should call the `TaskScheduler::registerTask()` method directly instead.

### Plugin snippet files are no longer silently dropped when any translation is installed

Plugin snippet files (`.json` files shipped in `Resources/snippet/`) were being skipped for **all** locales as soon as a core translation for **any single locale** was installed via the translation installer.
Installing `pl-PL` for one plugin would cause `de-DE`, `en-GB`, and every other locale to lose that plugin's translations entirely, even though no core translation for those locales existed.

The guard in `SnippetFileLoader` now checks whether a core translation exists for the **specific locale** being loaded, not for the plugin as a whole.

If you have decorated `AbstractTranslationLoader`, override the new `pluginTranslationExistsForLocale(Plugin $plugin, string $locale): bool` method to provide locale-aware behaviour.
The old `pluginTranslationExists(Plugin $plugin)` is deprecated and will be removed in v6.8.0.

### Composer-managed plugins in `TestBootstrapper::addActivePlugins()`

`TestBootstrapper::addActivePlugins()` can now be used with Composer-managed plugins installed below `vendor/`.
Plugins no longer need to be copied into `custom/plugins` or `custom/static-plugins` just to be installed and activated during test bootstrap.
When `TestBootstrapper::getPluginPath()` or `getClassLoader()` is used without bootstrapping the full application, local plugins below `custom/plugins` and `custom/static-plugins` are still resolved from the filesystem.
This keeps static analysis and other tooling that only needs plugin paths or `autoload-dev` registration working without a database-backed kernel.

### Requirement-aware plugin installation order

`plugin:install` now orders the selected plugins by their Composer plugin requirements before installation.
When one selected plugin requires another selected plugin package, the required plugin is installed first.
This ordering only applies to plugins that are known before the command starts.
The command does not reload Composer's autoloader while it is running.
If installing one plugin also installs new PHP packages, plugins installed afterwards in the same command cannot use those packages yet.
Run those installs in separate CLI calls when a plugin depends on code that another plugin adds through Composer during installation.

### Listing configured translations via `translation:list`

A new `translation:list` console command prints every locale configured for `translation:install` / `translation:update`, including its localized name, English name, and the timestamp of the last installed Crowdin snapshot.
`translation:install` without `--all` or `--locales` now drops into an interactive multi-select prompt with autocompletion over the available locale codes, instead of throwing an exception.

### Support for pseudo-locales in `translation:install`

The new `SnippetPatterns::ALLOWED_PSEUDO_LOCALES` and `SnippetPatterns::PSEUDO_LOCALE_TERRITORY` constants register Crowdin pseudo-languages (e.g. `ach-UG`) as valid translation targets for in-context proofreading and translatability audits.
Pseudo-locales bypass Symfony Intl validation in `Language::validateLocale` and `TranslationLoader::getLocalePath`, and a missing `locale` entity is auto-created on install with a display name from the constant map and a fixed `Pseudo Language` territory.

## Administration

### Block renaming

Due to misleading block names, the following blocks have been deprecated and will be removed in v6.8.0. Use the respective replacements instead:

* `sw_settings_listing_option_base_smart_content` -> `sw_settings_listing_option_base_content`
* `sw_settings_listing_option_base_smart_content_general_info` -> `sw_settings_listing_option_base_content_general_info`
* `sw_settings_listing_option_base_smart_bar_actions_grid` -> `sw_settings_listing_option_base_content_criteria_grid`
* `sw_settings_listing_option_base_smart_bar_actions_grid_delete_modal` -> `sw_settings_listing_option_base_content_delete_modal`

### Mail template preview is now sales-channel-aware and uses isolated HTML rendering

The mail template detail page can now preview mails with the selected sales channel and its configured mail header and footer.
This helps developers and merchants validate the final rendered output more accurately, especially for document mails and installations with channel-specific branding.

The HTML preview is now rendered in a sandboxed iframe instead of being injected directly into the Administration DOM.
This keeps the preview close to the actual mail output while reducing the risk of script execution from rendered template content.

### Custom fields respect read-only permissions in Administration detail views

Custom fields on category, landing page, sales channel, customer address, and order address detail views are now disabled when the current user only has read permissions.

### Fixed "Last Quarter" timeframe returning the wrong year in `sw-date-filter`

Selecting the "Last Quarter" timeframe in any listing's date filter (orders, documents, customers, etc.) between January and March now produces a three-month range in the previous year instead of a ~15-month range that spanned both years.
The end boundary is now derived from the quarter's start year rather than the current year.

### Reworked timeframe options in `sw-date-filter`

The order date filter dropdown now offers a 15-entry list, in display order:

1. Today
2. Yesterday
3. Current week
4. Last 7 days
5. Previous week
6. Current month
7. Last 30 days
8. Previous month
9. Current quarter
10. Previous quarter
11. Last 3 months
12. Last 6 months
13. Last 12 months
14. Current year
15. Previous year

"Current ..." entries span the start of the period through today (e.g., current quarter = first day of the quarter through today). "Previous ..." entries cover the full prior period (e.g., previous quarter = the three months before this one). "Last N days/months" remain rolling windows ending today, with calendar-month math (and last-day-of-month clamping) for the months variants so May 31 - 3 months lands on Feb 29 (leap) or Feb 28 (non-leap) rather than rolling forward to March 3.

The previous rolling `lastDay` (-1) and `lastYear` (-365) entries are no longer in the dropdown, but saved filter states keep working: the component now aliases `-1` to `yesterday` and `-365` to `last12Months` on both hydration and programmatic selection. The persisted `from`/`to` are preserved so existing filters continue to resolve the same data, while the dropdown label catches up to the new vocabulary. All boundaries continue to be normalized to the user's timezone.

### Admin menu flyout no longer overflows the viewport

When the sidebar is collapsed, hovering a menu entry near the bottom of the sidebar could cause the flyout submenu to extend beyond the viewport, making lower entries inaccessible.
The flyout now calculates a dynamic `max-height` from the remaining viewport space and scrolls vertically when its content exceeds that limit.

### Meteor Component Library updated to 4.28.6

The Administration now uses Meteor Component Library `4.28.6`.
With this update, disabled Meteor switch fields in system configuration can now unlink inherited sales channel values.
Previously, the switch field itself was disabled as expected, but its inheritance control was disabled as well, preventing merchants from overriding inherited values for that sales channel.

### Administration sidebar off-canvas closes on mobile navigation

The Administration sidebar off-canvas now closes reliably on very small viewports after selecting a navigation entry, clicking outside the sidebar, or changing routes.

### Fix theme manager inheritance for boolean fields

Switch and checkbox fields in theme configuration now render and handle inheritance consistently. Before they wouldn't have shown the inheritance switch.
Also the checkbox field is now positionally aligned with the other components.

## Storefront

### New Component System

We introduced a new component system to the Storefront, which makes it easier to create reusable templates. It is one foundation of a new content system, which will be released at a later stage, but components can also be used anywhere in existing templates. The component system is based on [Twig UX components](https://symfony.com/bundles/ux-twig-component/current/index.html), plus some additional features like SCSS and JS handling for your components.

To dive into the full possibilities, please refer to the [official documentation](https://developer.shopware.com/docs/concepts/framework/storefront-components.html).

### New Dev-Server for development based on Vite

With the new component system we introduced a separate build process based on Vite. With that there is also a new dev-server feature available that also supports usual theme file updates for SCSS and JS. It offers a better developer experience, because it does not need a proxy. You can simply work in your normal Storefront while the dev-server is active.

```
composer storefront:dev-server
```

The current `composer watch:storefront` command is deprecated for the next major version. Use the new dev-server instead.

### Theme config available as native CSS custom properties

With the new content system we want to move away from the PHP-based SCSS compilation. As a first step, we made the theme configuration available as native CSS custom properties. You can start using them instead of SCSS variables for colors and other visual settings in CSS. The CSS custom properties are available under the same name as the SCSS variables.

**Example**
```CSS
.btn-primary {
    background: var(--sw-color-brand-primary);
}
```

Available are all config fields that does not have set `scss: false` in the theme configuration.

### Single file references in theme.json

The `theme.json` file now supports single file references, allowing you to include individual files from other bundles rather than pulling in an entire theme or plugin. This gives themes fine-grained control over exactly which files are compiled.

This is available for both `style` and `script` entries:

**Bundle-relative references** — Include a single specific file from another bundle or theme using `@BundleName/path/to/file`:

```json
{
  "style": [
    "@MyTheme/app/storefront/src/scss/overrides.scss",
    "@MyTheme"
  ],
  "script": [
    "@MyPlugin/app/storefront/dist/storefront/my-plugin.js",
    "@Plugins"
  ]
}
```

### New global JavaScript event system

With the new component system we also start to improve the general possibilities in the Storefront. One of these improvements is a new global event system that is available via a new central `Shopware` object. This system is easier to use than the instance scoped events from the current JS plugin system. The event system is based on the native Node [event emitter](https://nodejs.org/en/learn/asynchronous-work/the-nodejs-event-emitter) and can be used in a similar way. You will find some additional features, like interceptable events which can be used to hook into certain methods, like changing request parameters before they get send. We want to offer this as a new extension system, especially for the new component system.

```JavaScript
window.Shopware.emit('Filter:Change', { foo: 'bar' });
```

```JavaScript
window.Shopware.on('Filter:Change', ({ foo }) => {
    // do something
});
```

For more detailed information, refer to the [documentation](./src/Storefront/Resources/app/storefront/src/component-system/README.md).

### New plugin manager function to call plugin methods

We added a new method to the Storefront plugin manager which allows to call a specific plugin method on all existing instances of that plugin.

```JavaScript
window.PluginManager.callPluginMethod(pluginName, methodName, ...args)
```

### Single-hit search redirect now matches EAN and manufacturer number

The storefront search already redirected to the product detail page when a search term exactly matched a product's number and produced a single result.
The same redirect now triggers when the term exactly matches the product's `ean` or `manufacturerNumber`.
The condition still requires exactly one matching product, so listings with multiple hits remain unaffected.

The set of fields that trigger the redirect is configurable via the `shopware.storefront.redirect_on_single_hit_fields` container parameter (defaults to `['productNumber', 'ean', 'manufacturerNumber']`).
Any string-valued property declared on `ProductEntity` may be configured — unknown or non-string properties are skipped.
Set the parameter to a narrower list (for example `['productNumber']`) to restore the previous behaviour.

## Hosting & Configuration

### Local filesystem permission enforcement can be disabled

Local filesystem adapters now support `config.enforce_file_permissions: false` to preserve existing file permissions after writes.
This is useful for installations that manage permissions outside Shopware, for example with ACLs or shared deployment users, where writes are allowed but `chmod()` calls should not be enforced by the application.

### Partial filesystem visibility overrides preserve adapter configuration

Partial filesystem visibility overrides now keep the previously configured adapter `type` and `config`.
Replacing the adapter `config` block still replaces it as a whole, so adapter-specific config from a previous definition is not mixed into the new adapter.

## Critical Fixes

### Transient Elasticsearch outages no longer break order placement

`ElasticsearchHelper::allowIndexing()` now catches transport-level exceptions thrown from `Client::ping()` (e.g. DNS failures, connection refused, timeouts) and routes them through `logAndThrowException()`.

Previously, a transient Elasticsearch / OpenSearch outage during checkout caused a `ConnectException` to bubble out of `ProductUpdater::update()` (triggered by `ProductStockAlteredEvent` after stock decrement), aborting the request after the order had already been written to the database. With `SHOPWARE_ES_THROW_EXCEPTION=0`, the indexing call is now logged at `critical` and skipped for that request; order placement completes normally. With `SHOPWARE_ES_THROW_EXCEPTION=1` (the default) behavior is unchanged — the exception is still re-thrown.

# 6.7.10.1

## Critical Fixes

### SVG uploads validate against a strict passive allowlist

SVG uploads in the media subsystem are now validated against a strict passive SVG allowlist before persistence.
Active content such as scripts, event handlers, processing instructions, external references, and URL-based references in attributes are rejected.

The default allowlist covers the W3C SVG2 presentation attribute set (https://www.w3.org/TR/SVG2/attindex.html#PresentationAttributes), ARIA accessibility attributes, the `lang` and `xml:lang` accessibility attributes, and the common safe structural elements `a`, `image`, `marker`, `metadata`, `switch`, `symbol`, and `view`. Anchor `href` / `xlink:href` references remain restricted to local document fragments (`#id`), so `javascript:`, `data:`, and remote URLs are rejected. Active content (scripts, event handlers, animations, foreign objects, processing instructions, DOCTYPEs, entities) and any external `url(...)` / `@import` references remain blocked regardless of the attribute that carries them.

The accepted SVG subset can be adjusted on installation level via `shopware.media.svg.allowed_elements`, `shopware.media.svg.allowed_attributes`, and `shopware.media.svg.allowed_reference_attributes` in `shopware.yaml`.

### `external-link` endpoint URL validation aligned with `upload-from-url`

The URL validation for the `external-link` endpoint is now in line with the existing validation in the `upload-from-url` flow.
The static `MediaUploadService::validateExternalUrl()` is deprecated in favour of the new `assertValidExternalUrl()` method on the service.
See `UPGRADE-6.8.md` for migration details.

# 6.7.10.0

## Features

### [Experimental] Agentic Commerce sales channel

A new "Agentic Commerce" sales channel type is available in this release.
The OpenAI Merchant Center integration is the first supported provider for AI-powered product feed exports.
The Administration includes dedicated views for configuration, product mapping, and usage insights.

### [Experimental] Breadcrumb category referrer

Shopware now supports building product breadcrumbs based on the referring category. When a customer lands on a product detail page from a category listing, the breadcrumb can dynamically reflect the category path they came from.

To enable this feature, set the `BREADCRUMB_REWORK` feature flag to `true` and activate the "Build breadcrumb based on referrer category" setting in Settings > Products.

## API

### Store API breadcrumbs include non-navigable folder categories

`GET /store-api/breadcrumb/{id}` now includes folder categories in the returned hierarchy. Folder entries use `type: "folder"`, an empty `path`, and no SEO URLs.

Headless storefronts and integrations must not assume every breadcrumb item is navigable; render folder entries as labels.

### SEO URL paths reject characters that are not URL-allowed on write

Writes to `seo_url.seoPathInfo` now reject strings containing sequences that are not allowed in URLs: a stray `%` that does not form a valid percent-escape (`%XX`), the fragment marker `#`, backslashes, or ASCII control characters (`\x00`–`\x1F`, `\x7F`).
Query strings (`path?foo=bar`) and valid percent-escapes (`caf%C3%A9`) remain allowed — they are URL-valid and resolvable by the SEO resolver.
The validation runs in three places backed by a single rule (`ValidSeoPathInfo::containsDisallowedCharacters`):

* the admin `POST /api/_action/seo-url/create-custom-url` and `PATCH /api/_action/seo-url/canonical` endpoints (via `SeoUrlValidationFactory`),
* raw `POST /api/seo-url` DAL writes (via a new `PreWriteValidationEvent` subscriber, `SeoUrlWriteValidator`),
* and the inline admin UI form (`sw-seo-url`).

API consumers that currently persist any of these sequences in `seoPathInfo` will receive a `CONTENT__SEO_URL_INVALID_CHARACTERS` violation where the write previously succeeded.
Percent-encode the value (`%25` for a literal `%`) or sanitise it on the client side before sending.

### Per-user and per-IP rate limiters for login and OAuth

The login and OAuth token endpoints now support optional per user (`login_user`, `oauth_user`) and per IP (`login_client`, `oauth_client`) rate limiters, in addition to the existing combined user and IP limiter.
These are optional and can be enabled via `shopware.api.rate_limiter` in `shopware.yaml`.

### Store API routes for shipping cost calculation

The Store API now provides dedicated shipping-cost endpoints for product and cart previews. This allows headless storefronts and integrations to fetch shipping prices and delivery dates for multiple shipping methods without changing the customer's persisted cart or selected shipping method.

For product previews, `/store-api/shipping-cost/product/{productId}` uses Shopware criteria parameters to select which shipping methods should be loaded for the calculation.
For cart previews, `/store-api/shipping-cost/cart` returns the shipping costs for the current cart across the available shipping methods.

The response contains the calculated shipping price, delivery date, and shipping method data for each result, which makes it easier to build shipping-method selectors or delivery previews in custom storefronts and apps.

### `Price` schemas now describe percentage and reference price fields

The generated Admin API and Store API `Price` schemas now include property descriptions for `percentage`, `listPrice`, `regulationPrice`, and their nested values.
This improves the generated OpenAPI and Stoplight documentation for integrations that inspect raw price payloads and need to distinguish between the current price, list price, discount percentage, and regulation price fields.

## Core

### Elasticsearch: Configurable minimum score threshold for search results

A new system configuration key `core.search.minScore` (float, default `0.0`, per sales channel) lets merchants drop low-relevance Elasticsearch hits. When the value is above `0.0`, it is applied as the native `min_score` parameter on the product term-search query.

The setting is most useful for cutting the long tail of fuzzy or ngram-only matches on single-token queries. There is no universally correct value — the effective BM25 score range depends on field weights, analyzer configuration, and catalog size — so start with a low threshold and increase it gradually while watching how noisy queries behave. Leave at `0.0` to disable.

Adjust via the System Config API using the key `core.search.minScore`.

### Elasticsearch: Disabled BM25 field-length normalization for structured search fields

Elasticsearch product search now uses a custom BM25 similarity with `b=0` (no field-length normalization) as the index default. This prevents short product names like "Sony TV" from ranking unfairly above descriptive ones like "Sony 65-inch 4K Ultra HD Smart OLED TV" when both match the same search terms.

Long-form text fields (`description`, `metaDescription`) retain the standard BM25 normalization (`b=0.75`) via the `sw_length_norm` similarity, since document length is a meaningful relevance signal for prose content.

Both similarities are configurable via `elasticsearch.similarity` in `elasticsearch.yaml`. This change requires a full reindex (`bin/console es:index`).

### Product `display_group` values use SHA-256

The `display_group` field on the `product` entity (available via the Admin API and Store API) is now computed with SHA-256 for variant listing instead of MD5.
Stored values are 64 hexadecimal characters instead of 32. The database column was widened to `VARCHAR(64)`.

A migration registers the product indexer so that only the variant listing updater (`product.variant-listing`, the step that maintains `display_group`) is queued.
That pass runs with the usual deferred indexing after an update or installation finishes, not inside the migration.
If your integration or plugin assumes a 32-character `display_group`, compares against previously stored MD5 values, or relies on custom SQL with the old column width, update it to accept 64-character hashes and the new column definition.

### "Find best variant setting" is now applied for storefront filtering

Users can now control which representative of variant products is shown in filtered listings via the Product settings "Preview best matching variant in search results and filtered listings".

### Deprecation of `permisionsLocked` property of `SalesChannelContext`

The `permisionsLocked` property of the `SalesChannelContext` is deprecated.
Use `permissionsLocked` property or the new `SalesChannelContext::isPermissionsLocked()` getter method instead.

### Elasticsearch: Extracted field query builders from TokenQueryBuilder

The `TokenQueryBuilder` has been refactored to use a decoration-based architecture for field query generation. A new `AbstractFieldQueryBuilder` abstract class serves as the public extension point, with internal implementations for:
- base field matching (`FieldQueryBuilder`)
- translated field handling (`TranslatedFieldQueryBuilder`)
- nested field wrapping (`NestedFieldQueryBuilder`)
- and explain metadata for preview mode(`ExplainFieldQueryBuilder`).

Additionally, `TokenQueryBuilder` now extends a new `AbstractTokenQueryBuilder` abstract class, enabling decoration of token-level query composition. The old `Shopware\Elasticsearch\TokenQueryBuilder` service ID is preserved as an alias for backward compatibility.

Plugins that need to customize Elasticsearch field query generation can now decorate either `Shopware\Elasticsearch\AbstractFieldQueryBuilder` or `Shopware\Elasticsearch\AbstractTokenQueryBuilder` instead of replacing the entire token query builder.

### Elasticsearch: Added configurable tie_breaker to dis_max queries

Elasticsearch `dis_max` queries now include a `tie_breaker` parameter at the field level, translated field level, and token combination level. Previously, `dis_max` only considered the single best-matching clause. With `tie_breaker`, scores from other matching clauses contribute partially to the overall score, improving ranking for documents that match across multiple fields or language variants.

The value is configurable via `elasticsearch.search.dismax_tie_breaker` in `elasticsearch.yaml` (default `0.2`).

### Salutation ordering

A new `position` column was added to the `salutation` entity so merchants can control the order in which salutations appear in forms (registration, address, checkout, and CMS forms).
Salutations are sorted ascending, meaning lower values appear first.

This replaces the previous alphabetical sorting.
Default salutations (`not_specified`, `mrs`, `mr`) are migrated automatically to positions `1`, `2`, and `3`.
Custom salutations keep the default value of `100` - review them in Administration → Settings → Shop → Salutations after upgrading and assign explicit positions, otherwise they will appear grouped together at the end.

### Deprecated non-used `MAIL_TEMPLATE_SALES_CHANNEL_*_EVENT` constants

Deprecated the constants `Shopware\Core\Content\MailTemplate\MAIL_TEMPLATE_SALES_CHANNEL_{WRITTEN,DELETED,LOADED,SEARCH_RESULT_LOADED,AGGREGATION_LOADED,ID_SEARCH_RESULT_LOADED}_EVENT` as the entity has been removed with Shopware 6.5 and the events were not fired anymore.

### JSONL product export format

Product exports now support `ProductExportEntity::FILE_FORMAT_JSONL` as a third file format.

### [Experimental] Agentic Commerce product export provider abstraction

The new `AbstractAgenticCommerceProductExportProvider` can be used to implement custom Agentic Commerce export providers.

## Administration

### SFC migration codemod for Administration components

A new developer tool is available to migrate Shopware Administration components from the legacy two-file format (`index.js` + `.html.twig`) to single-file components (`.vue` SFCs).

Run it via:

```bash
npm run codemod:sfc-migration -- <target-directory>        # dry-run preview
npm run codemod:sfc-migration -- --write <target-directory> # write .vue files
```

The codemod converts Options API to Composition API (`data` → `ref`, `computed`, `watch`, `methods`, lifecycle hooks), rewrites Twig block syntax to `<sw-block>` elements, and merges template + script into a single `.vue` file.
Components with `render()` functions are skipped; components using `mixins` or `Shopware.Component.extend()` receive a backoff to plain `<script>` so they can be migrated manually.

See `src/Administration/Resources/app/administration/scripts/codemods/sfc-migration/README.md` for full usage, flags, and known limitations.

### [Internal] Twig to Native Block Runtime Adapter

A runtime adapter has been added that bridges legacy Twig block overrides (`{% block %}` / `{% parent %}`) with the new native `<sw-block>` / `<sw-block-parent />` system. When core components migrate from `.html.twig` blocks to `<sw-block name="...">`, existing plugin overrides continue to work automatically. A deprecation warning is emitted to guide plugin developers toward the new native syntax.

### Fixed mixin-based route guards for lazy-loaded administration routes

Mixin-defined route guards such as `beforeRouteLeave` are now executed reliably for lazy-loaded Administration route components.
This fixes cases where cleanup logic in shared mixins, for example in listing pages, was skipped during navigation to detail pages.

### Re-render iframe integrations when location changes

Iframe-based Administration extensions now re-render correctly when their `locationId` changes.
This fixes stale iframe content when switching locations in Meteor Admin SDK integrations and also prevents unnecessary full-page reloads.

### Internal comments visible in the order list

The Administration order list now shows internal order comments via a dedicated tooltip icon.
This helps merchants spot internal notes directly from the list view without opening the order detail page.

### [Experimental] Agentic Commerce sales channel views and tracking entities

New Agentic Commerce sales channels types can be created.
These sales channels have dedicated configuration options in the administration for property mapping, and usage insights.
New entities for monitoring orders and customers for Agentic Commerce sales channels are included.

## Storefront

### Order cancellation only shown for open orders

The account order cancellation action is now only shown for orders in state `open`.
This prevents customers from being offered an invalid cancel action for completed orders.

### Earlier focus for cookie bar

To improve the accessibility of the cookie bar, it receives automatic focus when it is shown.
This improves discoverability for screenreader and keyboard users.
A new option `autoFocus` (default: `true`) was added to the `cookie-permission.html.twig` template and `CookiePermissionPlugin`.

In addition to this the cookie bar will be moved to the top of the body element.
* Deprecated block position of `base_cookie_permission` Cookie permission bar will be moved to top of the body element.

### Live purchase limits for closeout products on the product detail page

The buy-widget quantity selector now fetches live `minPurchase`, `purchaseSteps`, and `maxPurchase` values for closeout products (internally uses new Store API endpoint `GET /store-api/product/purchase-limit`) on first user interaction (focus or click).
This ensures the selector reflects actual stock even when the PDP HTML is served from HTTP cache.

The fetch is triggered by the `QuantitySelectorPlugin` when a `purchaseLimitUrl` option is set on the quantity selector element.
This is injected via `data-quantity-selector-options` by `buy-widget-form.html.twig` for closeout products.
If you override `buy_widget_buy_container` or related blocks in `buy-widget-form.html.twig`,
preserve the `data-quantity-selector-options` attribute with a `purchaseLimitUrl` key and the `js-quantity-stock-adjusted-template` `<template>` element to use this functionality.

### GLTF Animations

User are now able to play animations from their 3D models in the Storefront.
Simply upload a model with one or multiple animations baked into the file, bind the file to a product, and display it in the Storefront.

### Show child line items if available

New block `component_line_item_type_product_children` added to template `storefront/component/line-item/type/product.html.twig` to display child line items if available

## App System

### App requirements validation

Apps can now declare requirements in their manifest via a new `<requirements>` element.
Requirements are validated during app installation and updates in production.
If a requirement is not met, the process fails with `FRAMEWORK__APP_REQUIREMENTS_NOT_MET` and an actionable message.

The first introduced requirement, `<public-access/>`, verifies that `APP_URL` uses HTTPS, does not point to an IP or reserved/local development host, and that `/api/_info/health-check` returns HTTP 200 when called from the Shopware server.
This helps catch misconfigurations before apps that rely on webhooks or other external communication fail silently.

```xml
<requirements>
    <public-access/>
</requirements>
```

Unknown requirements are ignored and logged as warnings.

## Hosting & Configuration

### Possibility to disable product search keyword indexing

The new configuration key `shopware.product.search_keyword.indexing` can be used to disable the product search keyword indexing.
This is helpful for stores that do not require search keywords and want to avoid the overhead of maintaining those indices while still having basic search functionality or using third-party search solutions.

### Configurable product search keyword relevance limit

The new configuration key `shopware.product.search_keyword.relevant_keyword_count` can be used to configure how many interpreted product search keywords are used for MySQL product search queries.
The default value remains `8` to preserve the current performance characteristics.
Increasing the value can improve result completeness for reordered search terms with AND logic, but can also increase query complexity.

# 6.7.9.0

## Features

### Product Open Graph fields for SEO and social sharing

Merchants can now set custom Open Graph title, description, and image per product in the product SEO tab in the administration.
These values are used for the storefront product detail page meta tags (`og:title`, `og:description`, `og:image`), improving how product links appear when shared on social media and in search results.
The fields are stored in the database, exposed via the Admin and Store API on the product entity, and default to the product meta title, meta description, and cover image when not set.

### Default CMS page ID now persisted for categories

Previously, when a category had no CMS page assigned, the default CMS page ID was only set at runtime during entity loading.
This caused missing `cmsPage` association data when loading categories with criteria that included the `cmsPage` association.

Now the default CMS page ID is automatically written to the database when a category is saved without a `cmsPageId`.
A migration also backfills all existing categories that have no CMS page assigned.

The `categoryLoaded` event listener has been removed from `CategorySubscriber` since the default CMS page ID is now always present in the database.
Sales channel-specific CMS page defaults continue to be applied at runtime during `salesChannelCategoryLoaded`.

The runtime-only field `cmsPageIdSwitched` on `CategoryDefinition` and `CategoryEntity` has been deprecated and will be removed in v6.8.0. It is no longer used internally.

### New internal comment for state machine state history entries

A new internal comment field was added to the state change modal which can be used to add additional information about a state change.
The internal comment is only visible in the administration and not shown to customers.
It can be found in the state machine state history modal (state change modal) on the detail page of an order.

### Use JSON-LD format for Structured Data

The Storefront now emits structured data as JSON-LD (`<script type="application/ld+json">` in the `<head>`) instead of scattered inline microdata attributes (`itemscope`, `itemtype`, `itemprop`).
JSON-LD is the preferred format and keeps structured data cleanly separated from the HTML markup.

In addition to replacing the existing microdata, several schema types that were missing entirely are now included:
a `WebSite` schema with `SearchAction` (enabling the Google Sitelinks Searchbox), a top-level `Organization` schema with the shop logo, an `ItemList` schema on category and search result pages, and `VideoObject` entries for product video media.

The migration is controlled by the new `JSON_LD_DATA` feature flag. When the flag is **off** (default), the existing microdata is rendered as before.
When the flag is **on**, JSON-LD is injected and all microdata is removed.
The old microdata is deprecated and will be removed with the next major release (v6.8.0).

The following schema types are now emitted as JSON-LD:

| Schema                                                             | Pages                                          |
|--------------------------------------------------------------------|------------------------------------------------|
| `WebSite` + `SearchAction`                                         | All pages (enables Google Sitelinks Searchbox) |
| `Organization` with logo                                           | All pages                                      |
| `WebPage` / `ProductPage` / `CollectionPage` / `SearchResultsPage` | All pages (type narrows per context)           |
| `BreadcrumbList`                                                   | All pages with a navigation breadcrumb         |
| `Product`                                                          | Product detail page                            |
| `ItemList`                                                         | Category pages, search results                 |

The `Product` schema on the product detail page is significantly more complete compared to the previous microdata:

- All product images are listed (previously only cover image via `itemprop`)
- `VideoObject` entries are emitted for any video media in the product's media collection
- `AggregateRating` now includes the required `ratingCount` (total number of approved reviews), sourced via an efficient aggregation query in `ProductPageLoader`
- Individual `Review` items (up to 10 most recent) are included alongside `AggregateRating`
- `OfferShippingDetails` with `ShippingDeliveryTime` is included for single-price products
- Dimensions (`weight`, `height`, `width`, `depth`) are typed as `QuantitativeValue` nodes
- `itemCondition` and a typed `seller` (`Organization`) are set on every `Offer`
- `gtin13` (EAN) and `mpn` (manufacturer number) are included when present

#### Extending the schema templates

Each schema lives in its own Twig template under `storefront/layout/structured-data/`. Every template exposes two blocks: an outer block that contains the full data-building logic, and an inner `_script` block that wraps just the `<script>` output. Plugins and themes can override either level using Shopware's standard template extension mechanism.

To add or change properties, override the `_script` block, merge your changes into the data variable (`productData`, `orgData`, `webPageData`, etc.), and call `{{ parent() }}`.

```twig
{# MyPlugin/Resources/views/storefront/layout/structured-data/json-ld-organization.html.twig #}
{% sw_extends '@Storefront/storefront/layout/structured-data/json-ld-organization.html.twig' %}

{% block layout_structured_data_organization_script %}
    {% set orgData = orgData|merge({
        'contactPoint': {
            '@type': 'ContactPoint',
            'contactType': 'customer service',
            'email': config('core.basicInformation.email')
        }
    }) %}
    {{ parent() }}
{% endblock %}
```

The available outer / script block pairs are:

| Template                         | Outer block                           | Script block                                 |
|----------------------------------|---------------------------------------|----------------------------------------------|
| `json-ld-webpage.html.twig`      | `layout_structured_data_webpage`      | `layout_structured_data_webpage_script`      |
| `json-ld-breadcrumb.html.twig`   | `layout_structured_data_breadcrumb`   | `layout_structured_data_breadcrumb_script`   |
| `json-ld-organization.html.twig` | `layout_structured_data_organization` | `layout_structured_data_organization_script` |
| `json-ld-website.html.twig`      | `layout_structured_data_website`      | `layout_structured_data_website_script`      |
| `json-ld-item-list.html.twig`    | `layout_structured_data_item_list`    | `layout_structured_data_item_list_script`    |
| `json-ld-product.html.twig`      | `page_product_detail_json_ld`         | `page_product_detail_json_ld_script`         |

### [Experimental] Use OpenSearch for Admin API searches

When the data in your store grows larger the administration might become slower, especially when searching for entities in lists.
This is because the administration relies only on the DB fulltext search. For larger stores, this can lead to performance issues and even timeouts.
Now it is possible to use OpenSearch for the administration and Admin API searches, which can significantly improve the performance of searches in the administration, especially for larger stores.
To enable this feature, you can set the `ENABLE_OPENSEARCH_FOR_ADMIN_API` feature flag to `true`. For more technical guidelines refer to the section in the [Hosting & Configuration updates](#feature-flag-for-enabling-opensearch-globally-in-the-admin-api).

### Online revocation request form

Customers can now conveniently submit revocation requests through an online form.
Similar to the existing Contact Form, the revocation form can be integrated and used via Shopping Experiences, allowing flexible placement within the storefront.

### External media thumbnail support

External media entities can now have external thumbnail URLs attached to them, which is useful for CDNs that provide pre-generated thumbnails alongside the main media file.

Two new API endpoints have been added:
- `POST /api/_action/media/{id}/external-thumbnails` - Add thumbnails to existing external media
- `DELETE /api/_action/media/{id}/external-thumbnails` - Remove all external thumbnails from media

Both endpoints require the target media entity to be external (i.e. its path must be an HTTP/HTTPS URL). Attempting to call them on regular file-based media returns an error.

When creating external media via `POST /api/_action/media/external-link`, you can now provide an optional `thumbnails` array directly in the request body:

```json
{
  "url": "https://cdn.example.com/image.jpg",
  "thumbnails": [
    { "url": "https://cdn.example.com/image-200x200.jpg", "width": 200, "height": 200 },
    { "url": "https://cdn.example.com/image-400x400.jpg", "width": 400, "height": 400 }
  ]
}
```

The same `thumbnails` payload shape is accepted by `POST /api/_action/media/{id}/external-thumbnails`.

### Support of long-running MySQL connections

It is now possible to use libraries like [`doctrine-mysql-come-back`](https://github.com/facile-it/doctrine-mysql-come-back), which wrap the default DBAL connection.
More information on how to set up, can be found here: https://developer.shopware.com/docs/guides/hosting/infrastructure/database.html#setup-for-long-running-environments

### System config overrides in staging mode

The `system:setup:staging` command now supports pre-configuring system config keys during staging setup. Both global and sales channel-specific values can be set, following the same YAML structure used for [static system configuration](https://developer.shopware.com/docs/guides/hosting/configurations/shopware/static-system-config.md).

Use `default` for global config values and sales channel IDs for channel-specific overrides:

```yaml
shopware:
  staging:
    system_config:
      default:
        core.mailerSettings.smtpHost: "smtp.staging.local"
        core.listing.allowBuyInListing: false
      0188da12724970b9b4a708298259b171:
        core.mailerSettings.smtpHost: "smtp.other.staging.local"
```

When `bin/console system:setup:staging` is executed, the configured keys are written to the database via `SystemConfigService`.

### Deprecation of newsletter route methods

The following methods are deprecated and will be removed with the next major version:

- `AbstractNewsletterSubscribeRoute::subscribe()` → use `subscribeWithResponse()` instead
- `AbstractNewsletterConfirmRoute::confirm()` → use `confirmWithResponse()` instead
- `AbstractNewsletterUnsubscribeRoute::unsubscribe()` → use `unsubscribeWithResponse()` instead

The new methods currently return `StoreApiResponse` in the abstract classes. In the next major version, the return types will change to their explicit types:

- `subscribeWithResponse()` → `NewsletterSubscribeRouteResponse`
- `confirmWithResponse()` → `SuccessResponse`
- `unsubscribeWithResponse()` → `SuccessResponse`

The Store API newsletter routes now return `200 OK` with a response body instead of `204 No Content`:

| Route                               | Response                                                       |
|-------------------------------------|----------------------------------------------------------------|
| `/store-api/newsletter/subscribe`   | `{"success": true, "status": "notSet\|optIn\|optOut\|direct"}` |
| `/store-api/newsletter/confirm`     | `{"success": true}`                                            |
| `/store-api/newsletter/unsubscribe` | `{"success": true}`                                            |

### OpenAPI enums via DAL `Choice` flag

DAL fields can now declare a finite set of allowed values using the `Choice` flag.
This information is used to enrich the generated OpenAPI schema with `enum` values for better API documentation and client generation.

By default, `Choice` is non-strict and does not affect write validation.
If you want to enforce values on write, set `strict: true` when creating the flag; the write layer will then validate the input for supported field types (string, int, float).

### Deprecated `/api/_action/mail-template/validate` route

The `/api/_action/mail-template/validate` route is deprecated and will be removed without replacement in v6.8.0.0, as it was not used and did not provide any significant value.

## Core

### Changed behaviour of default fields in EntityDefinition

Currently, it is not possible to overwrite the default fields `createdAt` and `updatedAt` of an entity in the definition.
This is because the default fields are applied on top of the fields defined in the `defineFields` method.
From the next major version on, the logic is turned around and the defined fields will be applied after the default fields.
This makes it possible to overwrite the current default fields `createdAt` and `updatedAt`.
Check your EntityDefinitions if this change will have an effect on your entities' behaviour. (Only applicable if you manually add `CreatedAtField` and/or `UpdatedAtField`)

### Product stream deletion is blocked while product exports exist

Deleting a product stream that's been used in a product export raises a dedicated delete restriction.
This rule is additionally enforced on database level by changing the foreign key delete action from `CASCADE` to `RESTRICT`.

### Reduced HTTP cache invalidation on system config changes

`SystemConfigService::set()`, `setMultiple()`, and `delete()` now accept an optional `$silent` parameter. When `silent=true`, the internal config cache is still cleared immediately, but the broad HTTP cache tag `system.config-{salesChannelId}` is not invalidated.

This prevents "invalidation storms" where writing internal config values (e.g. timestamps, license keys, store secrets) would wipe big amount of HTTP-cached pages.

Internal Shopware call sites that write non-storefront config values now pass `silent=true`. The `ConfigSet` CLI command accepts `--silent`, and the Admin API `POST /_action/system-config` and `POST /_action/system-config/batch` accept a `?silent` query parameter.

In v6.8.0.0, `silent` parameter in SystemConfigService methods will default to `true`. Clients should pass value explicitly to prepare for changes.

### Scheduled cleanup of expired customer recovery records

A new scheduled task `customer.cleanup_customer_recovery` has been added that automatically removes expired customer recovery records from the database on a daily basis.

Customer recovery records (password reset tokens) expire after 2 hours. Previously these records were never removed, causing the `customer_recovery` table to grow indefinitely. The new task deletes all records older than 48 hours.

### New attribute field types for entity definitions

The attribute-based entity definition system now supports additional field types:

- `FieldType::EMAIL` maps to `EmailField` for email validation
- `#[Password]` attribute for password fields with configurable hashing algorithm, hash options, and scope
- `#[ListField]` attribute for storing lists with optional typed field specification
- `FieldType::PRICE` maps to `PriceField` for price storage

### Inheritance added to product main categories

Product main categories are now inherited from parent product if not explicitly defined on the variant itself.

### CategoryIndexer doesn't dispatch IndexingMetaEvent when only index irrelevant data changes

The CategoryIndexer did already check for changed payload and only triggered the tree/child-count updaters when the `parentId` changed and the breadcrumb updater when the `name` changed.
But it still dispatched the `CategoryIndexingMessage`, even though all relevant Updaters would be skipped. For performance and efficiency reasons that event is not thrown anymore in the case of an update when only irrelevant data has changed.
This saves resources, as we don't need to fetch any child categories, dispatch unneeded messages and create DB transactions when it's not needed, especially as this whole handling was also triggered when you only assign products to a category, which is a quite common action.
Note that this only affects the update case, in the case of newly inserted or deleted categories the event is still dispatched, as all updaters are relevant in that case.

### Existing cart recalculations no longer recreate deleted carts

When an existing cart is recalculated, Shopware now uses the cart's persisted state to avoid recreating carts that were already deleted.
This prevents race conditions where a concurrent request, such as placing an order, deletes the cart and a stale recalculation writes it back afterwards.

### Deprecation of unused `TemplateGroup` class

The class `\Shopware\Core\Content\Seo\SeoUrlTemplate\TemplateGroup` has been deprecated as it is unused and will be removed in the next major version v6.8.0.

### New criteria events for product slider CMS element

Two new events are dispatched when the product slider CMS element resolves its product criteria, allowing subscribers to modify the criteria:

- `Shopware\Core\Content\Product\Events\ProductSliderStaticCriteriaEvent` is fired by the `StaticProductProcessor` when resolving a static product list.
- `Shopware\Core\Content\Product\Events\ProductSliderStreamCriteriaEvent` is fired by the `ProductStreamProcessor` when resolving a product stream.

### Allow custom HTTP client injection for S3 client creation

The S3 client creation flow (`S3ClientFactory`, `AwsS3v3Factory`, `PresignedUploadUrlGenerator`)
now accepts an optional `HttpClientInterface` parameter. When provided, this HTTP client is
forwarded to the underlying AsyncAws `S3Client` instead of letting it create its own default.

Both `AwsS3v3Factory` and `PresignedUploadUrlGenerator` are wired via DI to the new
`shopware.filesystem.s3.client` service ID. This service is not registered by default, so
`null` is injected and AsyncAws uses its own internal HTTP client. Integrators can register
the `shopware.filesystem.s3.client` service to provide a custom Symfony HTTP client with
custom timeouts, retry strategies, or HTTP protocol version for S3 operations.

### Events gain `Context` and implement `ShopwareEvent`

The events below now accept an optional `Context` as the last constructor argument and implement `ShopwareEvent`. Shopware's own dispatch sites already pass the context. Third-party code that instantiates these events without `$context` will see a deprecation notice; in 6.8, the parameter becomes required. A temporary `getNullableContext()` method is available for consumers who cannot guarantee the dispatcher passed context.

- `Shopware\Core\Content\ImportExport\Event\EnrichExportCriteriaEvent`
- `Shopware\Core\Content\ImportExport\Event\ImportExportBeforeExportRecordEvent`
- `Shopware\Core\Content\ImportExport\Event\ImportExportExceptionImportExportHandlerEvent`
- `Shopware\Core\Content\Seo\Event\SeoUrlUpdateEvent`
- `Shopware\Core\Content\Media\Event\MediaFileExtensionWhitelistEvent`
- `Shopware\Core\Content\Media\Event\UnusedMediaSearchEvent`
- `Shopware\Storefront\Theme\Event\ThemeAssignedEvent`
- `Shopware\Storefront\Theme\Event\ThemeConfigChangedEvent`
- `Shopware\Storefront\Theme\Event\ThemeConfigResetEvent`

### `#[Field]` attribute supports custom `maxLength` for string fields

The `maxLength` parameter is now available on `#[Field]` for `FieldType::STRING` and `FieldType::EMAIL` fields. Previously the max length was always 255, matching `StringField`'s default, with no way to override it. Setting `maxLength` passes the value through to the underlying `StringField` constructor and the `StringFieldSerializer` validation.

```php
#[Field(type: FieldType::STRING, maxLength: 4096)]
public ?string $url = null;
```

A value of `0` disables length validation entirely. This is pre-existing `StringFieldSerializer` behavior where any value below `1` is treated as unconstrained.

## Administration

### CMS data mapping source for media custom fields

Fixed media custom fields not being available as data mapping source for image elements in category and product CMS layouts. Shop Administrators can now reliably bind media custom fields to images in CMS pages without workarounds.

## Storefront

### Block renaming

* Deprecated block `page_product_detail_product_buy_button_label` in `Resources/views/storefront/component/product/card/action.html.twig` which will be removed in v6.8.0. Use block `component_product_box_action_buy_button_label` instead.

### Disabled runtime error overlay in webpack dev server

The webpack dev server overlay for runtime errors has been disabled in hot-reload mode. The overlay frequently interrupted the development workflow by covering the entire viewport for non-critical runtime errors, making it difficult to interact with the storefront during development. Error details remain available in the browser console.

### `HEAD`-requests do not trigger the registration double-opt-in

As some mail clients send `HEAD` requests to links which are contained in emails, the registration double-opt-in was sometimes already confirmed, as Symfony treats `HEAD`-requests the same as `GET`-request. Now `HEAD`-requests do not trigger the registration double-opt-in anymore, only "real" `GET`-requests.

### Avoid excessive use of @extend in Storefront SCSS

We have refactored the SCSS of the checkout related routes (cart, confirm, finish, register) to use `@include` mixins instead of `@extend` to apply the Bootstrap grid layout.
Using `@extend` on generic tooling classes was causing very large combined selectors. We are now using the grid mixins that are documented by Bootstrap.

#### Before

```scss
.checkout-main {
    @extend .col-lg-8;
}
```

#### After

```scss
.checkout-main {
    @include make-col-ready();
    @include media-breakpoint-up(lg) {
        @include make-col(8);
    }
}
```

In addition, we have refactored several places to use direct CSS or SCSS variables instead of `@extend`.

#### Deprecate stylings that have no usage in the DOM or no visual effect

* Deprecated `@extend .btn-lg` on `.btn-buy`. The current `.btn-buy` in combination with `.btn-lg` has the same dimensions as a normal button.
    * If you need a larger buy button, you can use the Bootstrap CSS variables or the `button-size` mixin to increase the size.
* Deprecated custom styling on class `.offcanvas-footer`. Class is not used in the DOM.

#### New stylelint rule to avoid `@extend`

Because of the side-effects with large combined selectors, we have added a new stylelint rule `scss/at-extend-no-missing-placeholder` that does not allow the use of `@extend` on generic selectors.
The use of `@extend` is still allowed on SCSS placeholder selectors (`%my-selector`) that are not included in the compiled CSS.
If you have good reasons to use `@extend` and can ensure that the combined selectors do not grow too large, the rule can still be ignored via inline comment.

## Hosting & Configuration

### Add custom HTML element configuration for HTML Sanitizer

A new config option `custom_tags` was added, to allow the usage of custom HTML elements using the Shopware CMS Pages and other text fields.

```yaml
shopware:
    html_sanitizer:
        sets:
            - name: basic
              custom_tags:
                  - tag: "your-custom-element"
                    type: "Block"
                    contents: "Flow"
                    attr_collections: ["Common"]
                    attributes:
                        - custom-attribute
```

# 6.7.8.2

## Critical Fixes

### Webhook for order state change

Fixed an undefined array key warning within the webhook handling, which could lead to a server error, if strict error displaying is set up.

### Digital product legacy states repair after update

We fixed a bug in the indexer for the `product.states` field, which lead to issues where rules (and flows depending on those rules) with the `line item with product state` condition did not work as expected. This especially affected the flows to deliver digital download products after purchase.

This release repairs digital products with missing legacy `states` via a one-time `UpdatePostFinishEvent` subscriber.

The repair runs automatically once per installation and is marked as completed in `app_config`.

# 6.7.8.1

## Critical Fixes

### Double signature verification in app-reregistration flow

Introduces a secure, asynchronous app secret rotation feature to the app system, including both API and CLI interfaces.
Added a new API endpoint and command for rotating app secrets, implemented the underlying rotation logic, and adjusted the app registration process to support secret updates and dual signature confirmation.
This increases security by enforcing a two-step verification process during app re-registration, ensuring that only authorized parties can update app secrets.

### LoginRoute and AccountService don't throw CustomerNotFoundException

The `LoginRoute` and `AccountService` have been updated to no longer throw a `CustomerNotFoundException` when a login attempt is made with an email address that does not exist in the system.
Instead, they will now throw a generic `BadCredentialsException` without revealing whether the email address is registered or not.
This change enhances security by preventing potential attackers from enumerating valid email addresses through error messages.

### Improve OrderRoute deepLinkCode filter type validation

Improve the logic in `\Shopware\Core\Checkout\Order\SalesChannel\OrderRoute::load` to ensure the `deepLinkCode` filter is an instance of `\Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter`.

# 6.7.8.0

## Features

### New internal comment for state machine state history entries

A new internal comment field was added to the state change modal which can be used to add additional information about a state change.
The internal comment is only visible in the administration and not shown to customers.
It can be found in the state machine state history modal (state change modal) on the detail page of an order.

## Core

### Indexing the product's custom fields

Custom fields used in product sorting and product streams, as well as those belonging to apps, are now included when indexing products with Elasticsearch.

### Deprecation of increment-based message queue statistics

The increment-based message queue statistics system is deprecated and will be removed in v6.8.0.0.

**What's changing:**
- The Administration notification center will no longer show indexing progress notifications (e.g., "X products will be indexed")
- API endpoint `GET /api/_info/queue.json` is deprecated - use `GET /api/_info/message-stats.json` instead

**Deprecated configuration options:**
- `shopware.admin_worker.enable_queue_stats_worker`
- `shopware.increment.message_queue`

**Deprecated code:**
- `IncrementGatewayRegistry::MESSAGE_QUEUE_POOL` constant
- Increment-based handling in `MessageQueueStatsSubscriber::onMessageHandled()`

**Why?**
The increment-based statistics were often inaccurate due to hardcoded multipliers and missing decrements in edge cases. The replacement functionality was introduced in https://github.com/shopware/shopware/pull/8698

**Immediate disable:**
To disable the deprecated functionality before v6.8.0.0:
```yaml
shopware:
    admin_worker:
        enable_queue_stats_worker: false
```

### Internal product streams

A new boolean field `internal` has been added to product streams with a default value of `false`.
This allows you to mark product streams as internal for system or plugin use, preventing them from appearing in merchant-facing selection lists throughout the Administration (e.g., in categories, cross-selling, CMS elements, or sales channels).

Use this feature when you need to create product streams programmatically that should not be modified or selected by shop administrators.

### Database table helper class

A new helper class `\Shopware\Core\Framework\Util\Database\TableHelper` was introduced,
which could be used to check the table for existence, columns, indexes, and foreign keys.

#### Deprecation of helper methods in `\Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper`

As consequence of the introduction of the new table helper class following methods are deprecated and will be removed with the next major version:
- \Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper::columnExists
- \Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper::columnIsNullable
- \Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper::tableExists

### Migration generator improvements

The migration generator previously used a fixed format: `fk.<table-name>.<column>` for foreign key names.
Doctrine does not support this format and creates broken migrations; therefore, we changed to the format `fk__<table-name>__<column>` for foreign key names.

Also, the generator now sets `CASCADE DELETE` on foreign keys for the translation table references.

### CategoryIndexer selective indexing optimization

The `CategoryIndexer` now skips tree/child-count updaters when `parentId` hasn't changed, and breadcrumb updater when `name` hasn't changed. All updaters still run for `INSERT` and `DELETE` operations.

### Updated `doctrine/dbal` dependency

The `doctrine/dbal` dependency was updated to the new 4.4 minor version.
They introduced many deprecations, especially in the SchemaManager tool, which also might affect you.
Read more about it in their [upgrade guide](https://github.com/doctrine/dbal/blob/4.4.x/UPGRADE.md#upgrade-to-44).

### Primary key validation in `dal:validate` command

The `dal:validate` command now includes validation to detect mismatches between database PRIMARY KEY constraints and entity definition PrimaryKey flags.
This validation prevents silent failures where queries return correct `total` counts but empty `data` arrays due to entity hydration failures caused by inconsistent primary key definitions.
When a mismatch is detected, the command provides a clear error message indicating which fields differ between the database schema and the entity definition.

### Deprecation of default value for `serializer` in `#[Serialized]` field attribute

When you use `#[Serialized]` field in your attribute entity you should always pass the serializer explicitly, as the default serializer does not work as expected.
Additionally, the `SerializerField` will become internal in the next major release, as that field should be only used for attribute entities, but never directly in classic `EntityDefinitions`.

## Administration

### Options API backward-compatibility shim for Composition API components

When a Shopware core component is migrated from Options API to Composition API using `createExtendableSetup()`, existing plugin overrides written with `Shopware.Component.override()` now continue to work automatically via a compatibility shim — no immediate changes to your plugin are required.

The shim is activated transparently whenever an Options API override (containing `methods`, `computed`, `data`, `watch`, `mixins`, or lifecycle hooks) targets a component that has been converted to Composition API. It converts the override at runtime and logs a deprecation warning in the browser console directing developers to migrate to `Shopware.Component.overrideComponentSetup()`.

**What this means for you:**

- **No immediate action required.** Your existing `Shopware.Component.override()` calls continue to work, including `this.$super()` chaining, `data`, `computed`, `watch`, and `mixins`.
- **A deprecation warning will appear** in the browser console for each affected override. This is your signal to migrate.
- **Lifecycle hooks** (`mounted`, `created`, etc.) are supported by the shim and mapped to their Composition API equivalents.
- Dot-notation watch paths (e.g. `watch: { 'a.b.c': handler }`) are not supported and will be skipped with a console warning.

To migrate proactively or to silence the warnings, see the [Composition API Extension System migration guide](UPGRADE-6.8.md#migrating-options-api-overrides-to-the-composition-api-extension-system) in `UPGRADE-6.8.md`.

This feature is part of the experimental Composition API Extension System (`ADMIN_COMPOSITION_API_EXTENSION_SYSTEM` feature flag) and will become stable in v6.8.0.

### Product detail variants: `configSettingGroups` as computed and deprecations

In `sw-product-detail-variants`, the following changes were made:

* **`configSettingGroups`** (now computed): Previously a `data()` property set by `loadConfigSettingGroups()`. It is now a computed property derived from `productEntity.configuratorSettings` and `groups`.
* **`loadConfigSettingGroups()`** (deprecated): Marked as `@deprecated tag:v6.8.0`. It will be removed in 6.8.0 without replacement.

### Deprecation of `items` prop in `sw-entity-listing` component

The `items` prop in the `sw-entity-listing` component has been deprecated and will be removed in v6.8.0.
Please use the `dataSource` prop instead to align with the parent `sw-data-grid` component.

**Before (deprecated):**
```html
<sw-entity-listing
    :items="entityList"
    :repository="entityRepository"
    :columns="columns"
/>
```

**After (recommended):**
```html
<sw-entity-listing
    :data-source="entityList"
    :repository="entityRepository"
    :columns="columns"
/>
```

The component will continue to work with the `items` prop for backward compatibility, but you will see a deprecation warning in the browser console.

### Notification translations now update when language changes

Notifications now store translation keys directly in their title and message fields instead of translating them immediately.
The template checks if the text is a translation key and translates it reactively, allowing notifications to update automatically when the user changes the interface language.

### Help text support for color picker custom fields

The color picker type for custom fields now supports adding a help text. When creating or editing a custom field of type "Colorpicker" in Settings > Content > Custom fields, you can now specify a help text that will be displayed to users in the Administration.

### `sw-select-base` clearable button default behavior changed

The `showClearableButton` prop in `sw-select-base` now defaults based on the `required` attribute:
- When `required` is `false` or not set: clearable button is shown by default
- When `required` is `true`: clearable button is hidden by default

Previously, the clearable button was always hidden by default (`showClearableButton: false`).

**Migration:** If you relied on the previous behavior where the clearable button was hidden by default, explicitly set `:show-clearable-button="false"` on your select components.

## Storefront

### Form validation now supports the native HTML `pattern` attribute

The form validation helper (`FormValidation`) now automatically validates input fields with the native HTML `pattern` attribute. This allows you to specify regex patterns for input validation without additional JavaScript code.

**Example usage:**
```html
<input
    type="text"
    name="zipCode"
    pattern="[0-9]{5}"
    data-validation="required,pattern"
/>
```

The pattern validator will:
- Automatically activate when a `pattern` attribute is present on an input field
- Validate the input value against the specified regex pattern
- Show the appropriate error message if validation fails
- Skip validation for empty values (use the `required` validator to check for emptiness)

**Note:** The pattern attribute is now automatically included in the validation rules when present, similar to how the `required` attribute works. You can explicitly add it to `data-validation` for clarity, but it's not required.

### Selling and packaging information in the product detail page

* Display the selling and packaging information with the product that has advanced pricing.
* Deprecated block `buy_widget_price_unit` and it childrens in `Resources/views/storefront/component/buy-widget/buy-widget-price.html.twig`, will be moved into `Resources/views/storefront/component/buy-widget/buy-widget.html.twig`.

### Default theme breakpoints now available in theme config

The default layout breakpoints in the Storefront were hard-coded before and couldn't easily be overriden. Now you will find new theme config fields in the default config, which serve as the default values. The fields are hidden in the visual configuration, so they serve as a feature for theme developers for now. You can override the following config fields in your custom `theme.json` file to change the default breakpoints. The fields are mapped to the existing hard-coded configuration. The configuration is only passed in Twig and JS currently and there is no direct usage in SCSS, as they represent the Bootstrap default breakpoints. If you want to make a full override, you can simply configure the Bootstrap breakpoints in your custom SCSS and use the theme config values for that.

*  `sw-breakpoint-xs`
*  `sw-breakpoint-sm`
*  `sw-breakpoint-md`
*  `sw-breakpoint-lg`
*  `sw-breakpoint-xl`
*  `sw-breakpoint-xxl`

### Make static alerts announced in the screenreader

Static alert boxes that are rendered in the DOM on page load were previously not read out by screenreaders.
The `role="alert"` did not have an effect. Only `role="alerts"` added to the DOM by JavaScript were read out.

To solve the screenreader issue with static alerts, we introduced a new parameter `announceOnLoad`.
When `announceOnLoad` is set to true, the alert box content will be announced in the screenreader right after the page is loaded.
The alert box will apply an additional JavaScript plugin that attempts to trigger the screenreader.
This is done by changing the DOM within the `aria-live` region after a short delay, which tells the screenreader to read it.

```
{% sw_include '@Storefront/storefront/utilities/alert.html.twig' with {
    type: "primary",
    content: "An important message on initial page load",
    announceOnLoad: true
    ariaLive: 'assertive' {# Define the priority of the alert #}
} %}
```

## App System

### Fixed custom headers for app flow action webhooks in async mode

Custom headers defined in app flow action configurations are now correctly sent when webhooks are processed asynchronously via message queue (when `admin_worker` is disabled). Previously, these headers were only sent when `admin_worker` was enabled (synchronous processing).

### New webhook event: `app.system_heartbeat`

A new hookable event `app.system_heartbeat` was added to indicate that a Shopware instance is up and running.
This gives app developers a lightweight, platform-native heartbeat signal they can use for operational monitoring or connectivity checks without relying on custom polling.

The heartbeat is emitted by a recurrent scheduled task on a weekly basis, so apps should treat it as a periodic liveness signal, not as a strict scheduling mechanism or real-time telemetry signal.
No additional ACL privileges are required for this event.

## Hosting & Configuration

### OpenSearch PHP client updated to 2.6

Shopware now uses `opensearch-project/opensearch-php` `^2.6.0` and `shyim/opensearch-php-dsl` `^1.1.4` (PR #15832).
The Elasticsearch integration was migrated to the newer OpenSearch client transport for regular single-host configurations, and query generation now uses newer DSL APIs for tracked totals, result collapsing, and nested sorting.

Existing installations that configure a single OpenSearch endpoint via `OPENSEARCH_URL` or `ADMIN_OPENSEARCH_URL` do not need to change their configuration.
Comma-separated multiple-host values still work in 6.7 through the legacy OpenSearch client builder, but this fallback is deprecated and will be removed in 6.8.
If you currently configure multiple OpenSearch nodes directly, switch to a single load-balanced OpenSearch endpoint before upgrading to 6.8.

### Feature flag for enabling OpenSearch globally in the Admin API

The new feature flag `ENABLE_OPENSEARCH_FOR_ADMIN_API` (see `adr/2026-01-28-apply-opensearch-in-admin-api.md`) can be used to activate that now all supported searches and reads from the administration and Admin-API are handled by OpenSearch instead of the DB.
Especially when you have a large amount of data in your shop, this can lead to significant performance improvements in the administration.
The downside is that the indexing of the data into OpenSearch takes slightly longer, and the results you see might be slightly delayed as they are not read directly from the DB anymore, but need to be indexed to OpenSearch first.
When the flag is disabled (which is the default), Administration lists, filters, and DAL searches continue to use MySQL exactly as in previous releases.
Once enabled, supported Admin API entities reuse the Admin OpenSearch indices for criteria-based searches, which requires admin OpenSearch to be configured and re-indexed via `bin/console es:admin:index`.

### New config option to fine tune Admin OpenSearch indexing

There is a new config option `elasticsearch.admin.indexing_batch_size` that allows you to configure the batch size for Admin OpenSearch indexing.
The same config can be set via environment variable `SHOPWARE_ADMIN_ES_INDEXING_BATCH_SIZE`. The default value is `1000`, which means that entities will be indexed in batches of 1000.
This should reduce the overhead needed when running the admin index process.
Before the admin indexing process shared the same config `elasticsearch.indexing_batch_size` (default value: 100) with the Storefront/Store API indexing, which could lead to performance issues when you had a large amount of data in your shop, as the admin indexing process is usually way faster and therefore can benefit from higher batch sizes.

### Optional precision threshold for grouped OpenSearch product counts

There is a new optional config option `elasticsearch.search.precision_threshold` that allows you to configure the `precision_threshold` sent for grouped Storefront product count aggregations in OpenSearch.
When the config is not set, Shopware keeps the current OpenSearch behavior and does not send `precision_threshold`.
This can be useful for large catalogs that use grouped product listings and need to trade higher count accuracy against additional OpenSearch memory usage.

### Deprecated HTTP cache reverse proxy configuration

The following HTTP cache reverse proxy configuration options have been doing nothing since 6.7.0.0 and are therefore now deprecated. They will be removed in version 6.8.0.0:

- `shopware.http_cache.reverse_proxy.use_varnish_xkey`
- `shopware.http_cache.reverse_proxy.ban_method`
- `shopware.http_cache.reverse_proxy.ban_headers`
- `shopware.http_cache.reverse_proxy.purge_all`
  - `shopware.http_cache.reverse_proxy.purge_all.ban_method`
  - `shopware.http_cache.reverse_proxy.purge_all.ban_headers`
  - `shopware.http_cache.reverse_proxy.purge_all.urls`

If you are currently using any of these options, you can safely remove them from your configuration.

### Configurable Elasticsearch shard and replica counts

The `number_of_shards` and `number_of_replicas` settings for Elasticsearch indices are now configurable via environment variables instead of being hardcoded.

For the Storefront/Store API Elasticsearch:
- `SHOPWARE_ES_NUMBER_OF_SHARDS` (default: empty, meaning Elasticsearch default)
- `SHOPWARE_ES_NUMBER_OF_REPLICAS` (default: empty, meaning Elasticsearch default)

For the Admin Elasticsearch:
- `SHOPWARE_ADMIN_ES_NUMBER_OF_SHARDS` (default: `3`, will also be empty with next major)
- `SHOPWARE_ADMIN_ES_NUMBER_OF_REPLICAS` (default: `3`, will also be empty with next major)

## Critical Fixes

### Session deadlock fix for file-based sessions

A new configuration option `shopware.cache.disable_stampede_protection` has been added to prevent deadlocks when using file-based sessions with Symfony's cache stampede protection.

**Problem**: A deadlock (ABBA pattern) can occur when:
- Process 1: Acquires Session File Lock → Needs Cache → Tries to acquire Cache Lock
- Process 2: Acquires Cache Lock (stampede protection) → Needs Session → Tries to acquire Session File Lock

**Solution**: Set `shopware.cache.disable_stampede_protection: true` in your configuration to disable file-based cache locking when file-based sessions are in use.

```yaml
shopware:
    cache:
        disable_stampede_protection: true
```

**Note**: This is an opt-in fix for environments where Redis is not available. Using Redis for both sessions and cache is the recommended solution. Disabling stampede protection may increase database load under high concurrency when cache entries expire.

# 6.7.7.1

## Core

### Dependency on Elasticsearch Bundle

Removed dependency of the Core bundle to the Elasticsearch bundle, so that the Core bundle can be used without Elasticsearch again.

# 6.7.7.0

## Features

### Symfony 7.4 update

All Symfony packages have been updated to version 7.4.
Take a look at the [Symfony 7.4 release post](https://symfony.com/blog/symfony-7-4-0-released) for more information.
Especially note that Symfony now requires php-redis extension v6.1 or higher: https://github.com/symfony/symfony/blob/7.4/UPGRADE-7.4.md#cache.
If you note compatibility issues with the Redis extension please check the installed version php-redis.

### Changed maintenance mode redirect

After maintenance ends, users are now redirected back to the page they were on before maintenance.
Previously, users were always redirected to the shop homepage.

### Support of media paths with up to 2046 characters

Previously the maximum length for media paths was limited to 255 characters (due to default StringField limit) while the database field already supported up to 2046 characters.
This limitation has now been lifted, and media paths can be up to 2046 characters long.

### Configurable Custom Field Searchability

Custom fields are now **not searchable by default**.
To make a custom field searchable, you need to enable the "Include in search" option in the custom field detail modal when creating or updating a custom field in Settings > System > Custom fields.
This change helps optimize index storage size and improve search performance, especially for stores with many custom fields.

**Important:** When enabling searchability for an existing product custom field, you must rebuild the search index or update the products manually to include the custom field data in search results.

### Media Model Viewer

From now on you are able to inspect your 3D models directly in the Media module in the Administration.
Simply select a model file and you will find an interactive 3D viewer in the Preview collapsable in the item sidebar on the right.
This new component is called `sw-model-viewer`.

### Media Model Editor

The Model Editor lets you make quick adjustments to your 3D models directly in the Administration. No external software needed.
Simply select a 3D model in the sidebar and click the Expand button on the Model Viewer.
A modal will open where you can move, rotate, and scale the model.
You can also use the sidebar to type in specific values for position, rotation, and scale.
Click Save, and your changes are applied instantly.

## API

### Improved tagged-based cache invalidation

The following routes now support cache tagging, enabling automatic invalidation when relevant entities are written:
* `/store-api/breadcrumb/{id}`
* `/store-api/media`
* `/store-api/product/{productId}/find-variant`
* `/store-api/product/{productId}/cross-selling`

## Core

### Rework of DAL query generation for nested filters groups

The DAL criteria builder has been adjusted to generate `EXISTS` subqueries instead of `LEFT JOIN`s for nested filter groups.

Previously, each level of nested filters resulted in an additional `LEFT JOIN`, even when the join was only required to check for the existence of a related entity subject to some filter.
In complex criteria trees with multiple filters on the same entity, this led to an exponential explosion of joins and significant performance degradation (e.g., the same table being joined multiple times only to evaluate existence conditions).

An example of this is a query such as "find orders that have a line item of type A and one of type B and one of type C".
According to [aadr/2020-11-19-dal-join-filter.md](adr/2020-11-19-dal-join-filter.md), this would look like:
```php
$criteria->addFilter(
    new EqualsFilter('lineItems.type', 'product'),
    new EqualsFilter('lineItems.type', 'custom'),
    new EqualsFilter('lineItems.type', 'other'),
);
```
Previously, the generated query would `LEFT JOIN` `order_line_item` multiple times onto `order`, causing the query to be extremely slow. The new `EXISTS` checks prevent this, making the query much faster.

### Introduce Immutable DAL flag

A new `Immutable` flag is available for Data Abstraction Layer fields.
Fields marked as immutable can be set during entity creation but cannot be updated later.
This prevents accidental renames of technical identifiers that other subsystems rely on.
Core entities now using the flag include:

* `custom_field.name`
* `custom_field.type`
* `custom_field_set.name`

Trying to update these columns now results in a `WriteConstraintViolationException` with the message `The field foo is immutable and cannot be updated.`, giving developers clear feedback when attempting to change these values.
If the value is not set in the payload, or the value won't change, no exception is thrown.

### Performance Improvement for `ProductCategoryDenormalizer`

The SQL Query inside the `ProductCategoryDenormalizer` has been optimized to run faster, especially on large catalogues.
Previously MySql needed to perform a full table scan based on the where condition, now the result set is already limited by indexed columns.
This lead to performance improvements from up to 3s for the query down to less than 1ms on large catalogues (3000%).

### Deprecation of product states in favor of the new product type

The `product.states` field is deprecated and will be removed in the next major release.
A new field `product.type` was introduced to clearly indicate whether a product is `digital` or `physical`, or other types registered by third-party developers.

As part of this change, the following deprecations were made:
- The `order_line_item.states` field is deprecated in favor of `order_line_item.payload.product_type`.
- `\Shopware\Core\Checkout\Cart\LineItem\LineItem::$states` is deprecated in favor of `\Shopware\Core\Checkout\Cart\LineItem\LineItem::$payload['productType']`.
- The `LineItemProductStatesRule` is deprecated in favor of the new `LineItemProductTypeRule`.
- The `StatesUpdater` service and its related dispatched events (`ProductStatesBeforeChangeEvent`, `ProductStatesChangedEvent`) are deprecated.
- A new parameter `shopware.product.allowed_types` was introduced to allow third-party developers to register additional product types.
- For more details, please refer to the [2025-11-14-introduce-product-type-and-deprecate-states.md](adr%2F2025-11-14-introduce-product-type-and-deprecate-states.md)

If you are using the rule `LineItemProductStatesRule`, product stream filters, or product listing filters that rely on `product.states`, you should update them to use the new `product.type` field instead.
If you create digital products using admin api, you should explicitly set the `type` field to `digital` when creating new products instead of relying on backend handling.

### New `RequestParamHelper`

Symfony deprecated the "magic" `Request::get()` method, which was used to retrieve parameters from the request, by checking the `attribute`, `query` or `request` parameter bags.
For easier backward compatibilty we backported the old behaviour in the new `RequestParamHelper` class, however, it should only be used in explicit cases, where the parameter could be in any of those parameter bags.
The best practice is to check the explicit parameter bag, where you expect the parameter to be.
However, as we have a lot of API routes that support being called by `GET` and `POST` methods both, the helper is handy in such cases.

Before:
```php
$parameter = $request->get($parameterName, $default);
```
After:
```php
$parameter = RequestParameterHelper::get($request, $parameterName, $default);
```

To provide full backward compatibility, the helper currently also checks the `attribute` bag for the parameter first.
However, it should be possible to strictly differentiate between request attributes (which are generally controlled and set by the application itself) and input parameters (which are provided by the client, and based on how they are passed are either part of the query bag or the request bag) in the future.
Therefore the check of the `attribute` bag is deprecated and will be removed in the next major release.
When you need to get a value from the request attributes, you should use the `Request::attributes->get()` method directly.
In case you used to set request attributes to override specific parameters, you should instead overwrite the parametes in the `query` or `request` parameter bags directly.

### The `TranslationLoader` class is now decoratable

The `TranslationLoader` class extends from the new `AbstractTranslationLoader` class and implements the decoratable pattern. This allows third-party developers to decorate the loader to add custom logic when a translation is loaded.

### DomainExceptions don't create \RuntimeException anymore

All factory methods for domain exceptions now return specific exception classes instead of creating a generic `\RuntimeException`.
Changing the type of the thrown exception from `\RuntimeException` to a specific domain exception is not considered a breaking change, since all Domain Exceptions extend from `\RuntimeException`.

This means code like this will stay valid:
```php
try {
    $this->someService->willThrowDomainException();
} catch (\RuntimeException $e) {
    // handle exception
}
```

Additionally all changed factory methods were marked as deprecated, because the `\RuntimeException` return type will be removed in the next major release.
This affects the following exception factory methods:
* `DataAbstractionLayerException::cannotBuildAccessor(...)`
* `DataAbstractionLayerException::onlyStorageAwareFieldsAsTranslated(...)`
* `DataAbstractionLayerException::onlyStorageAwareFieldsInReadCondition(...)`
* `DataAbstractionLayerException::primaryKeyNotStorageAware(...)`
* `DataAbstractionLayerException::missingTranslatedStorageAwareProperty(...)`
* `DataAbstractionLayerException::noTranslationDefinition(...)`
* `DataAbstractionLayerException::missingVersionField(...)`
* `DataAbstractionLayerException::unexpectedFieldType(...)`
* `WebhookException::invalidDataMapping(...)`
* `WebhookException::unknownEventDataType(...)`

### More fine-grained caching control in `HttpCacheCookieEvent`

A new `doNotStore` property was added to the `HttpCacheCookieEvent` to allow fine-grained control over caching behavior.
This new property allows preventing the current response from being stored in the cache.
This behaviour differs from the existing ìsCacheable` property, which will also prevent the following requests from that session being cached.

### Logging for invalidated cache tags

Added logging for invalidated cache tags at the info level, with the ability to enable or disable the logging via configuration for debugging and transparency.

### Removed `CacheInvalidationSubscriber::getChangedPropertyFilterTags` due to performance issues

The `getChangedPropertyFilterTags` method has been removed from `CacheInvalidationSubscriber` due to performance issues where it could cause invalidation storms by selecting all product IDs for popular property options.

Changing a property group or option will no longer automatically invalidate product and product list caches. It's recommended to rely on TTLs for bigger shops. If you experience issues after changing a property group, a manual cache clear may be required.

## Administration

### Refactored media modal from `sw-modal` to `mt-modal`

The media modal in Shopping Experiences has been refactored from `sw-modal` to `mt-modal`. This fixes an issue where elements inside the "open media" modal could not be focused when the CMS extension was installed.

### Deprecations in mail template components

The mail template index will be split into separate tabs for templates and headers/footers in v6.8.0.0.

The following deprecations apply to `sw-mail-template-list` and `sw-mail-header-footer-list`:
* `searchTerm` prop and watcher will be removed in v6.8.0.0
* `getList()` method: `searchTerm` variable will be replaced with `this.term` in v6.8.0.0
* `@page-change` handler will change to `onPageChange` in v6.8.0.0

The following deprecations apply to `sw-mail-template-index`:
* The `listing` mixin will be removed in v6.8.0.0
* `term` data property will be removed in v6.8.0.0
* `onChangeLanguage` method: the if/else block will be replaced with just the if-branch logic in v6.8.0.0

### Fixed `sw-entity-multi-id-select` crash when used in plugin system config with sales channel inheritance

When `sw-entity-multi-id-select` was used via the `<component>` tag in a plugin's `config.xml`, switching to a non-default sales channel caused a TypeError because the inheritance system passed `null` as the value instead of an array. The component now handles `null` gracefully, aligning with the convention that components used via `<component>` in system config must accept `null` as their value.

### Admin boot loading spinner shows error instead of infinite loading

The loading spinner shown while the admin is booting up no longer spins indefinitely when an error occurs. The error is now displayed instead.

## Storefront

### Cookie consent now language-aware

The cookie consent banner now tracks cookie configuration per language. Previously, switching languages would cause the cookie banner to reappear because the configuration hash changed due to translated cookie descriptions. Now, switching back to a previously accepted language will not show the banner again.

The Store API endpoint `/store-api/cookie-groups` now includes a `languageId` field in the response.

### New `window.activeNavigationPathIdList` variable

A new global JavaScript variable `window.activeNavigationPathIdList` is now available, containing the IDs of parent categories for the current page. This can be used by plugins or themes to implement custom navigation highlighting.

### Improved cookie consent dialog UI and accessibility

The cookie consent dialog now uses toggle switches instead of checkboxes for a more modern look. Additionally, accessibility improvements were made by adding proper ARIA attributes (`role="switch"`, `aria-disabled`, `aria-labelledby`) and converting links to semantic buttons where appropriate.

### HTTP caching policies update

The following changes are relevant when HTTP caching policies feature is enabled (`CACHE_REWORK` or `v6.8.0.0` feature flag):

* HTTP caching policy system now takes into account `_noStore` route attribute to apply `no-store` directive in Cache-Control header.
* `Cache-Control` header set by policies is sent to the client for all responses, even when no reverse proxy is enabled. Previously, headers were replaced with `no-cache` when no reverse proxy was configured. **Important**: Verify your cache policy configuration is appropriate for client-side caching, as browser caches cannot be invalidated on-demand unlike reverse proxies that use tag-based invalidation.

### First tap on iOS Safari did not trigger call-to-action buttons on product detail page

Fixes an issue on iOS Safari where the first tap does not trigger the desired action on the product detail page after scrolling over the image gallery.
The `touchmove` event listener was removed from `zoom-modal.plugin.js` because it stopped the tap/click event.
A regular `click` event is used instead to open the Zoom-Modal. The browser itself can determine via the `click` event if the user is still scrolling or clicking/taping.

### Better handling of JS plugin initialization for async content

When content was loaded asyncronously within offcanvas elements or modals, all JS plugins of the page were initialized again, causing that update methods of all plugins to be called. We added a new method `initializePluginsInParentElement()` to the plugin manager to enable plugin initialization scoped to a parent element. This creates the possibility to initlize plugins only within newly added or async fetched content. The correposnding calls were updated in the following plugins:

*  `ajax-offcanvas.plugin.js`
*  `offcanvas-cart.plugin.js`
*  `offcanvas-menu.plugin.js`
*  `offcanvas-tabs.plugin.js`
*  `ajax-modal.plugin.js`

### Google Analytics 4 Integration Update

The Google Analytics integration has been updated to align with `GA4` standards, enhancing e-commerce tracking capabilities.

- The event parameters for `add_to_cart`, `begin_checkout`, `purchase`, `view_item`, and `remove_from_cart` have been enriched with additional data such as `currency`, `value`, `item_brand`, and a hierarchical `item_category` structure.
- Furthermore, new events for `add_to_wishlist`, `remove_from_wishlist`, `view_cart`, `add_shipping_info`, and `add_payment_info` have been implemented to provide a more comprehensive view of user interactions.
- The checkout funnel now tracks shipping and payment method selections, including when users change their selections.
- The `view_item_list` and `add_to_cart` events now fire when users navigate through product listings via pagination or apply filters, not just on initial page load.

#### New Configuration: Track Offcanvas Cart

A new configuration option `Track offcanvas cart` has been added to the Sales Channel Analytics settings. When enabled, the `view_cart` GA4 event will fire whenever the offcanvas cart is opened or its content is updated (e.g., quantity changes, product removals, promotions).

#### New Configuration: Open Offcanvas Cart After Add to Cart

A new configuration option `Open offcanvas cart after adding a product` has been added to the Cart settings (Settings → Shop → Cart). This setting is enabled by default. When disabled:

1. The offcanvas cart will **not open automatically** after adding items to the cart
2. A success message will be shown instead
3. The cart widget in the header will still update to show the new item count

**Recommended for accurate funnel tracking:** Disable "Open offcanvas cart after adding a product" and enable "Track offcanvas cart". This ensures `view_cart` events only fire when users intentionally click the cart button, providing accurate funnel metrics.

## App System

## Hosting & Configuration

## Critical Fixes

### Flash messages are not cached anymore

As soon as a flash message is displayed, the response won't be stored in the HTTP cache anymore, thus preventing the message from being displayed to other users.
Additionally, the cache will be passed as soon as there is a flash message that still needs to be displayed. This ensures that flash messages are always displayed on the next request, and not only on the next request to an uncached page.

# 6.7.6.0

## Features

### HTTP caching rework

- Support for HTTP caching policies was added. It allows defining HTTP cache behavior per area (storefront, store_api)
  and per route using configuration. The feature is experimental and can be enabled with the `CACHE_REWORK` feature flag
  together with other HTTP caching improvements.
- Selected Store API routes were marked as cacheable and now support HTTP caching with Cache-Control headers.

### Send email on customer password change

A new flow has been introduced which sends a confirmation email whenever a customer changes their password. This helps to identify any suspicious account activity more quickly.

## API

### Video cover management `/api/_action/media/{mediaId}/video-cover`

Added endpoint to assign or remove cover images for video media files. Requires `media.editor` ACL permission.
Accepts `coverMediaId` (string or null) in request body.
Cover image reference is stored in `metaData.video.coverMediaId`.
When a cover image is deleted, all video references are automatically cleaned up via `VideoCoverCleanupSubscriber`.

### StoreAPI HTTP caching support

HTTP caching support was added for the following Store API endpoints:
- `/store-api/breadcrumb/{id}`
- `/store-api/category`
- `/store-api/category/{navigationId}`
- `/store-api/navigation/{activeId}/{rootId}`
- `/store-api/cms/{id}`
- `/store-api/product`
- `/store-api/seo-url`
- `/store-api/country`
- `/store-api/country-state/{countryId}`
- `/store-api/currency`
- `/store-api/language`
- `/store-api/salutation`

`GET` methods and HTTP caching support were added for the following Store API endpoints:
- `/store-api/media`
- `/store-api/product/{productId}/cross-selling`
- `/store-api/product/{productId}`
- `/store-api/product/{productId}/find-variant`
- `/store-api/product-listing/{categoryId}`
- `/store-api/product/{productId}/reviews`
- `/store-api/search`
- `/store-api/search-suggest`
- `/store-api/landing-page/{landingPageId}`

It's intended to work with the new HTTP caching policy system, and should increase performance for cacheable Store API requests.

### Store API: compressed criteria parameter support

Criteria can be passed in the GET requests as single query parameter, encoded as JSON -> gzip -> base64url. This allows
sending complex criteria without hitting URL length limits. Also, ProductListingCriteria fields are supported.
Please note that this is a temporary workaround intended to be used until `QUERY` request method is standardized and supported.
Check the [ADR](adr/2025-09-15-store-api-cache-strategy.md) for more details.

### Document download `/store-api/document/download/`

The endpoint now selects the document file type based on the `Accept` header.
When no `Accept` header is set or with `*/*`, `PDF` will be returned. (PR #12944)

## Core

### PHP 8.5 support

Shopware is now fully compatible with PHP 8.5.

### Deprecation of `sw-states` and `sw-currency` handling and new way to disable caching

The `sw-states` and `sw-currency` handling is deprecated, which means by default the HTTP-Cache will also be active for logged in customers or when the cart is filled in the next major version.
You can opt in to the new behaviour by activating either the `v6.8.0.0` (all upcoming breaking changes),  `PERFORMANCE_TWEAKS` (all performance related breaks) or `CACHE_REWORK` (only the HTTP-Cache related breaks) feature flag.

Due to the rework of the contained rules in the cache hash, this becomes efficiently possible. The complete caching behaviour is now controlled by the `sw-cache-hash` cookie.

You should rework you extensions to also work with enabled cache for logged in customers and when the cart is filled.
To modify the default behaviour there are several extension points you can hook into, for a detailed explanation please take a look at the [caching docs](https://developer.shopware.com/docs/guides/plugins/plugins/framework/caching/#manipulating-the-cache-key).

The following classes and constants were deprecated as they will not be used anymore:
* `\Shopware\Core\Framework\Adapter\Cache\Http\CacheStateValidator`
* `\Shopware\Core\Framework\Adapter\Cache\CacheStateSubscriber`
* `\Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator::SYSTEM_STATE_COOKIE`
* `\Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator::INVALIDATION_STATES_HEADER`
* `\Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator::CURRENCY_COOKIE`
* `\Shopware\Core\Framework\Adapter\Cache\CacheStateSubscriber::STATE_LOGGED_IN`
* `\Shopware\Core\Framework\Adapter\Cache\CacheStateSubscriber::STATE_CART_FILLED`

Additionally, the following configuration was deprecated:
* `shopware.cache.invalidation.http_cache`

### HTTP Caching Policies

Added support for caching policies to define HTTP cache behavior via configuration.

You can now configure named caching policies that define how the Cache-Control header is formed. These policies can be assigned per area (`storefront`, `store_api`) and per route. The header controls how caches (browser, reverse proxy, CDN, Symfony cache layer) should cache the response.

The feature is enabled using the `CACHE_REWORK` feature flag. For more details see the [caching policies documentation](https://developer.shopware.com/docs/guides/hosting/performance/caches.html#http-caching-policies).

### Add recursive assign method to AssignArrayTrait

A new method `assignRecursive` has been added to `Shopware\Core\Framework\Struct\AssignArrayTrait`. Along with it, the new `Shopware\Core\Framework\Struct\AssignArrayInterface` has been introduced.
To make full use of `assignRecursive`, every class using `AssignArrayTrait` must also implement the new `AssignArrayInterface`.
The `assignRecursive` method enables deeply nested, JSON-serialized data structures - for example, a fully serialized `ProductEntity` including associations such as `properties` - to be converted back into a fully populated `ProductEntity` instance, including all nested `Struct` and `Collection` objects.

Note: `assignRecursive` uses reflection and creates nested struct instances, so it is noticeably slower than the classic shallow `assign` and is intended for import/export and (re-)hydration scenarios rather than tight, performance-critical loops.

### Improved translation installation

Installing a translation now will always create a corresponding snippet set. This fixes issues with shop instances that are migrating from translations provided by a plugin to the core, where uninstalling the plugin could lead to a missing snippet set.

### Performance improvements for generating category SEO-Urls

We don't synchronously fetch and generate the SEO-Urls for all child categories anymore.
Instead, we rely on the CategoryIndexer to trigger the re-index of children asynchronously.
This prevents cases where SEO-Urls were generated multiple times for the same category, and thus it considerably improves the performance of category indexing.

### Make the find best variant on searching as non default behaviour

Since [6.7.2.0](https://github.com/shopware/shopware/pull/11107), the "find best variant" feature was always the default behaviour on the search. It means that if a product has variants, the best matching variant is returned instead of what merchant has configured in the product's Storefront presentation > Product listings > "Show main product or variant" setting.
This behaviour is now optional and can be enabled by setting the `core.listing.findBestVariant` config to `true` or setting it via the admin interface under Settings > Products > "Preview best matching variant for search results"

## Administration

### Axios upgrade with dual-client dispatcher

The Administration now supports axios 1.x alongside the existing axios 0.30.2 to address security vulnerability CVE-2023-45857. A dual-client dispatcher pattern has been implemented that allows both versions to coexist, enabling a gradual migration path for plugins and custom code.

**Current behavior (6.7.x):**
- Default: axios 0.30.2 (backward compatible)
- Opt-in: Add `useAxiosV1: true` to request configuration to use axios 1.x
- Repository requests use axios 1.x internally. Their transport is not configurable through repository options because repositories do not expose axios as part of their public contract.
- Existing `httpClient.interceptors` and `httpClient.defaults` customizations are mirrored to both internal clients, so extensions do not need version-specific setup.
- The Shopware HTTP client remains structurally compatible with the previous `AxiosInstance` type and `axios-mock-adapter`, while new code can use Shopware's `HttpClient` contract.

**Future behavior (6.8.0+):**
- Direct HTTP request default: axios 1.x (when `V6_8_0_0` feature flag is active)
- Direct HTTP request opt-out: Add `useAxiosV1: false` if axios 0.30.2 is still needed

**Key differences between versions:**
- **Cancellation**: axios 0.x uses `CancelToken`, axios 1.x uses `AbortController` (modern standard)
- **Error codes**: axios 1.x provides more standardized error codes like `ERR_CANCELED`

Plugin developers should test their code with `useAxiosV1: true` to ensure compatibility before the 6.8 release. The migration guide is available at `technical-docs/09-security/axios-migration-guide.md`.

### Loading indicator for whole page

When the initial page takes more than two seconds to load, a loading indicator appears instead of a blank page.

### Search filter for settings module

In the settings module, there is now a search bar in the top right. It can be used to filter settings based on a search term to quickly find what you need.

## Storefront

### The email validation supports IDN email addresses

The domain part of email addresses may now contain internationalized domain names (IDN). The Storefront validation will properly check these domains. The form validation in PHP may still deny IDN emails addresses, but the default Shopware forms already allow them.

### BuyBox JavaScript Plugin

The options `modalTriggerSelector` and `urlAttribute` as well as the former private methods `_initModalTriggerEvent()` and `_openTaxInfoModal()` have been removed from `buy-box.plugin.js` and have no effect anymore. The Ajax modal now reinitializes event handlers via `initializePlugins()` after the request, which also resolves an issue where changing a product variant in the buy box was not possible when the cms-element was used in a shopping experience.

## App System

### App Script caching control

As before, app developers can control caching via in app scripts using syntax `{% do response.cache.<directive> %}`, which map to `ResponseCacheConfiguration` methods.
Next changes were made to `ResponseCacheConfiguration` methods:
- added `sharedMaxAge(seconds)` - set shared (reverse proxy/CDN) cache TTL, equivalent to `s-maxage` cache control directive.
- added `clientMaxAge(seconds)` - set client-side (browser) cache TTL, equivalent to `max-age` cache control directive. Has effect only if `CACHE_REWORK` feature flag is enabled.
- deprecated `maxAge(seconds)` - use sharedMaxAge() instead.

Admins can override policies per script using `route_policies` with `route#hook` pattern in configuration (see HTTP caching policies description in the Core section).

## Hosting & Configuration

### Control language analyzer usage in Elasticsearch search queries

A new environment variable `SHOPWARE_ES_USE_LANGUAGE_ANALYZER` has been added to control whether language-specific analyzers (like `sw_english_analyzer`, `sw_german_analyzer`) are used for search queries.

By default (`SHOPWARE_ES_USE_LANGUAGE_ANALYZER=1`), search queries use the same analyzer as the indexed field, which includes language-specific features like stopword filtering and stemming. This provides broader, more fuzzy search results.

When set to `0` (`SHOPWARE_ES_USE_LANGUAGE_ANALYZER=0`), search queries use `sw_whitespace_analyzer` instead, providing less fuzzy search results with fewer matches.

**Note:** This setting only affects search queries, not indexing. Indexed data continues to use language analyzers for proper tokenization.

### Possibility to disable extensions when setting up staging mode

A new config option `shopware.staging.extensions.disable` was added to allow configuring extensions that should be automatically disabled when the staging mode gets activated via `system:setup:staging` command.

```yaml
shopware:
    staging:
        extensions:
            disable: ["TheExtensionName", "AnotherExtensionName"]
```

### Deprecated HTTP cache configuration

- `SHOPWARE_HTTP_DEFAULT_TTL` environment variable.
- `shopware.http.cache.default_ttl` parameter.
- `shopware.http_cache.stale_while_revalidate` parameter.
- `shopware.http_cache.stale_if_error` parameter.

Deprecated parameters will have no effect when `CACHE_REWORK` feature flag is enabled, and will be removed in 6.8.0.0.

# 6.7.5.0

## Features

### Tax Calculation Logic

The tax-free detection logic if the cart changed to handle B2B and B2C customers separately.
Previously, enabling "Tax-free for B2C" in the country settings also affected B2B customers.
Now, tax rules are applied **correctly** based on the customer type.

### Robots.txt configuration

The rendering of the `robots.txt` file has been changed to support custom `User-agent` blocks and the full `robots.txt` standard.
For a detailed guide on how to use the new features and extend the functionality, please refer to our documentation guide [Extend robots.txt configuration](https://developer.shopware.com/docs/guides/plugins/plugins/content/seo/extend-robots-txt.html).

### Scheduled Task for cleaning up corrupted media entries

A new scheduled task `media.cleanup_corrupted_media` has been introduced.
It detects and removes corrupted media records, such as entries created by interrupted or failed file uploads that have no corresponding file on the filesystem.

## API

### Add the possibility to specify indexer in context

When you want to specify which indexer should run, you can add the `EntityIndexerRegistry::EXTENSION_INDEXER_ONLY` extension to the context as follows:

```php
$context->addExtension(EntityIndexerRegistry::EXTENSION_INDEXER_ONLY,
    new ArrayEntity([
        ProductIndexer::STOCK_UPDATER // Only execute STOCK_UPDATER.
    ]),
);
```

When making a call to the Sync API, specify the required indexer in the header:

```bash
curl -X POST "http://localhost:8000/api/_action/sync" \
-H "indexing-only: product.stock" \
#...
```

## Core

### Automatic indexer execution for plugin migrations

The `IndexerQueuer` now runs automatically during plugin install, update, and uninstall events.
This ensures that registered indexers are executed when plugin migrations have run.

### Improved Store API OpenAPI documentation with field descriptions

The OpenAPI schema generator for Store API endpoints now includes descriptions for entity fields, making it easier for developers to understand the available fields and their purposes.

Additionally, available associations for each entity are now automatically listed in the OpenAPI operation descriptions, showing developers which relationships can be loaded.

To add descriptions to fields in your custom entity definitions, use the `setDescription()` method:

```php
(new ManyToOneAssociationField('group', 'customer_group_id',
    CustomerGroupDefinition::class, 'id', false))
    ->addFlags(new ApiAware())
    ->setDescription('Customer group determining pricing and permissions')
```

### Allow overwriting Doctrine wrapperClass on Primary/Replica setups

It's now possible to overwrite the `wrapperClass` of the `Doctrine\DBAL\Connection` instance.
This is useful if you want to use e.g. `Doctrine MySQL Comeback` to automatically reconnect if the MySQL connection is lost.

```bash
composer require facile-it/doctrine-mysql-come-back ^3.0
```

Then specify the `wrapperClass` in the `.env` file:

```
DATABASE_URL=mysql://root:root@database/shopware?driverOptions[x_reconnect_attempts]=5&wrapperClass=Facile\DoctrineMySQLComeBack\Doctrine\DBAL\Connection
```

### Robots.txt parsing

A new `Shopware\Storefront\Page\Robots\Parser\RobotsDirectiveParser` has been introduced to parse `robots.txt` files. This new service provides improved error tracking and adds new events for better extensibility.
As part of this change, the constructor for `Shopware\Storefront\Page\Robots\Struct\DomainRuleStruct` is now deprecated for string parameters. You should use the new parser to create a `ParsedRobots` object to pass to the constructor instead.

### new JWT helper

Added new `Shopware\Core\Framework\JWT\SalesChannel\JWTGenerator` and `Shopware\Core\Framework\JWT\Struct\JWTStruct` to build general structure for encoding and decoding JWT.

### Added PHP 8.5 polyfill

The new dependency `symfony/polyfill-php85` was added, to make it possible to already use PHP 8.5 features, like `array_first` and `array_last`

### Removal of old `changelog` handling

As we changed how we process and generate changelogs the "old" changelog files are no longer needed.
Therefore, we removed all the internal code used to generate and validate them.
The whole `Shopware\Core\Framework\Changelog` namespace was removed.
The code is not needed anymore, you should adjust the `RELEASE_INFO` and `UPGRADE` files manually instead.

### Deprecated the `\Shopware\Core\Framework\Test\TestCaseHelper\ReflectionHelper`

Refection has significantly improved in particular since PHP 8.1, therefore the `Shopware\Core\Framework\Test\TestCaseHelper\ReflectionHelper` was deprecated and will be removed in the next major release.
See below for the explicit replacements:

```diff
- $property = ReflectionHelper->getProperty(MyClass::class, 'myProperty');
+ $property = \ReflectionProperty(MyClass::class, 'myProperty');
```

```diff
- $method = ReflectionHelper->getMethod(MyClass::class, 'myMethod');
+ $method = \ReflectionMethod(MyClass::class, 'myMethod');
```

```diff
- $propertyValue = ReflectionHelper->getPropertyValue($object, 'myProperty');
+ $propertyValue = \ReflectionProperty(MyClass::class, 'myProperty')->getValue($object);
```

```diff
- $fileName = ReflectionHelper->getFileName(MyClass::class);
+ $fileName = \ReflectionClass(MyClass::class)->getFileName();
```

### New constraint to check for existing routes

The new constraint `\Shopware\Core\Framework\Routing\Validation\Constraint\RouteNotBlocked` checks if a route is available or already taken by another part of the application.

### Multiple payment finalize calls allowed

With the feature flag `REPEATED_PAYMENT_FINALIZE`, the `/payment-finalize` endpoint can now be called multiple times using the same payment token.
This behaviour will be the default in the next major release.
If the token has already been consumed, the user will be redirected directly to the finish page instead of triggering a PaymentException.
To support this behavior, a new `consumed` flag has been added to the payment token struct, which indicates if the token has already been processed.
Payment tokens are no longer deleted immediately after use. A new scheduled task automatically removes expired tokens to keep the `payment_token` table clean.

### Added sanitized HTML tag support for app snippets

Added sanitized HTML tag support for app snippets. App developers can now use HTML tags for better formatting within their snippets. The sanitizing uses the `basic` set of allowed HTML tags from the `html_sanitizer` config, ensuring that security-related tags such as `script` are automatically removed.

### App custom entity association handling

The behaviour creating associations with custom entities in apps changed.
Now an exception will be thrown if the referenced table does not exist, instead of creating a reference to the non-existing table.

To allow the schema updater to skip creating associations if the referenced table does not exist, improving flexibility and robustness during schema updates, a new optional attribute `ignore-missing-reference` was added to association types (`one-to-one`, `one-to-many`, `many-to-one`, `many-to-many`).

Example usage:
```xml
<one-to-many name="custom_entity" reference="quote_comment" ignore-missing-reference="true" store-api-aware="false" on-delete="set-null" />
```

### Translatable product manufacturer links

The `link` property of the product manufacturer entity is now translatable.

## Administration

### URL restrictions for product and category SEO URLs

When creating a SEO URL for a product or category, the URL is now checked for availability. Before it was possible to override existing URLs like `account` or `maintenance` with SEO URLs. Existing URLs are now blocked to be used as SEO URLs.

## Refactor filters for the newsletter recipients list.

We now use the `<mt-select>` instead `administration/src/module/sw-newsletter-recipient/component/sw-newsletter-recipient-filter-switch`.
Because of that, we deprecate these twig blocks:
* `sw_newsletter_recipient_list_sidebar_filter_status_not_set`
* `sw_newsletter_recipient_list_sidebar_filter_status_direct`
* `sw_newsletter_recipient_list_sidebar_filter_status_opt_in`
* `sw_newsletter_recipient_list_sidebar_filter_status_opt_out`

These blocks will be removed in v6.8.0.0 without replacement. Use the parent blocks instead.
We also deprecate
`administration/src/module/sw-newsletter-recipient/component/sw-newsletter-recipient-filter-switch` which will be removed with v6.8.0.0 and
`administration/src/module/sw-newsletter-recipient/page/sw-newsletter-recipient-list/index.js` which will be private in v6.8.0.0.

## Storefront

### Language selector twig blocks

New extensible Twig blocks `layout_header_actions_language_widget_content_inner` and `layout_header_actions_languages_widget_form_items_flag_inner` have been added to the language selector to allow custom flag implementations.

### `context.token` is no longer available in twig rendering context

The `context.token` variable is no longer available in twig rendering context to prevent potential security vulnerabilities. If you need to access the token, consider using alternative methods that do not expose it in the rendered HTML.
Usually inside the Twig storefront there is no need to handle the context token manually, as it is handled automatically via the session handling in the Storefront.

### Added specific `add-product-by-number` template

The `page_checkout_cart_add_product*` blocks inside `@Storefront/storefront/page/checkout/cart/index.html.twig` are deprecated and a new template `@Storefront/storefront/component/checkout/add-product-by-number.html.twig` was added.

Instead of overwriting any of the `page_checkout_cart_add_product*` blocks inside `@Storefront/storefront/page/checkout/cart/index.html.twig`,
extend the new `@Storefront/storefront/component/checkout/add-product-by-number.html.twig` file using the same blocks.

Change:
```
{% sw_extends '@Storefront/storefront/page/checkout/_page.html.twig' %}

{% block page_checkout_cart_add_product %}
    {# Your content #}
{% endblock %}
```
to:
```
{% sw_extends '@Storefront/storefront/component/checkout/add-product-by-number.html.twig' %}

{% block page_checkout_cart_add_product %}
    {# Your content #}
{% endblock %}
```

## Hosting & Configuration

### Sales Channel Replace URL Command

A new `sales-channel:replace:url` command was added to replace the url of a sales channel.
```bash
bin/console sales-channel:replace:url <previous_url> <new_url>
```

### Changed `CACHE_CONTEXT_HASH_RULES_OPTIMIZATION` feature flag to `CACHE_REWORK`

The `CACHE_CONTEXT_HASH_RULES_OPTIMIZATION` feature flag was renamed to `CACHE_REWORK` to better reflect its purpose, as more changes will be toggled by that flag, to enable the new cache behaviour.

To enable the new cache behaviour, set the `CACHE_REWORK` feature flag to `1` in your `.env` file:
Before:
```
CACHE_CONTEXT_HASH_RULES_OPTIMIZATION=1
```

Now:
```
CACHE_REWORK=1
```
To not break plugins that might check for the old flag unnecessarily, the old flag will be kept until the next major release, however, the flag has no effect anymore.

### Staging configuration

The disabled delivery check in `MailSender` now checks for the Staging Mode `core.staging`, the `shopware.staging.mailing.disable_delivery` configuration and the config setting `shopware.mailing.disable_delivery`.
Regardless of mode the config setting `shopware.mailing.disable_delivery` always allows disabling mail delivery.

## Critical fixes

### Product weight precision

The database column `product.weight` now uses `DECIMAL(15,6)` instead of `DECIMAL(10,3)` to keep gram-based measurements accurate when values are stored in kilograms.

# 6.7.4.0

### Plugin config default values

The default values for plugin config fields are now parsed according to the type of the field.
This means default values for `checkbox` and `bool` fields are parsed as boolean values, `int` fields are parsed as integer values, and `float` fields are parsed as float values.
Everything else is parsed as string values. With this the default values are now consistent based on the type of the field and the type does not depend on the actual value.
This makes it more consistent as otherwise the types could change when they are configured in the Administration.

### Deprecated SystemConfig exceptions

The exceptions

* `\Shopware\Core\System\SystemConfig\Exception\InvalidDomainException`
* `\Shopware\Core\System\SystemConfig\Exception\InvalidKeyException`
* `\Shopware\Core\System\SystemConfig\Exception\InvalidSettingValueException`

are now deprecated and will be removed in v6.8.0.0.
Use the respective factory methods in `\Shopware\Core\System\SystemConfig\SystemConfigException` instead.

### Deprecated SystemConfigService tracing methods

The methods `\Shopware\Core\System\SystemConfig\SystemConfigService::trace()` and `\Shopware\Core\System\SystemConfig\SystemConfigService::getTrace()` are deprecated and will be removed.
The tracing is not needed anymore since the cache rework for 6.7.0.0.
For now the methods are still available, but they do nothing.

### Add the correct interface to filterable price definitions

If a price definition should be filterable, explicitly implement the `Shopware\Core\Checkout\Cart\Price\Struct\FilterableInterface`, which defines the required `getFilter()` method.

## Storefront

### Vimeo and YouTube Cookie Consent Separation

With this change, Vimeo and YouTube videos now use separate cookie consent entries and load immediately when cookies are accepted, improving user experience and GDPR compliance.

### Cookie offcanvas links in dynamically loaded content

Links to open the cookie offcanvas that are loaded dynamically (e.g., within the navigation offcanvas) now work correctly.
The `CookieConfiguration` plugin now uses event delegation instead of direct event listeners.

If you have extended the `CookieConfiguration` plugin and override `_registerEvents()`, you may need to update your
implementation to use event delegation as well.

# 6.7.3.0

## Improvements

### Language handling

#### American English can be used in installer

American English can now be downloaded in the installer and can become the default shop language like any other language in Shopware.

#### Available languages can be managed from Shopware core

No plugin is needed anymore to install languages available from the Shopware translation platform.
The entire plugin has been built into the core.
Simply fetch and activate the language of your choice via the new bin/console commands.
Later, this feature will become available in the administration.

However, for any other language pack not available from the Shopware translation platform, you will still need a plugin.

You can fetch Shopware translations from the Shopware translation platform, which are stored on Github.
You can even help provide translations and use them in your shop a short time later!

Please note: As these are community-provided translations, we cannot guarantee that everything is translated 100% correctly.

Good news: The Language Pack plugin will continue to be maintained under our usual release policy.

Please see the [ADR](adr/2025-06-03-integrating-the-language-pack-into-platform.md) for more details.

#### Country-Agnostic Language Layer

Working with language codes in Shopware, such as en-GB (a combination of language and country), generally works well.
However, this approach can be quite maintenance-heavy: using multiple dialects, for example, British and American English, always leads to duplicated language snippets and can quickly become frustrating for translators.

To address this, we introduced an additional translation layer that reduces dialects to patch files, limiting duplication to only a small portion of the snippets.

Read the full story in this [ADR](adr/2025-09-01-adding-a-country-agnostic-language-layer.md). You can also find a detailed concept document for further reference.

### CMS / Shopping Experience

#### Block type labels

See the type of blocks directly when working with it as an editor.
This is especially useful if using third party plugins.
Thanks to @amenk!

https://github.com/shopware/shopware/pull/12334

#### 3D/canvas switching

Slider viewers are now rendered in respect to their visibility modus. This gives us a bit of more performance.
Thanks to @ffrank913 😉

https://github.com/shopware/shopware/pull/12642

#### Performance: Faster product category loading with a new index

Thanks to this pull request, queries on product.categories shall run ways faster than before: See https://github.com/shopware/shopware/pull/12657 by @vienthuong

#### Checkout & Promotions: More reliable shipping price matrix, credit notes, and promotion discount calculations

https://github.com/shopware/shopware/pull/12560 by @untilu29 actually fixes Shipping method cannot be applied to products below 1 EUR due to “Cart price from” default by @cramytech.

https://github.com/shopware/shopware/pull/12589 by @ennasus4sun fixes Credit notes are created cumulatively by @swagTKA.

https://github.com/shopware/shopware/pull/12603 by @socrec fixes Fixed Price delivery promotions cannot be excluded by janobi

#### 3D Viewer: Improved visuals with better camera distance and model placement

https://github.com/shopware/shopware/pull/12682 by ffrank913 fixes Incorrect model focus in SW6 standard CMS by himself

https://github.com/shopware/shopware/pull/12654 by ffrank913 fixes Incorrect frontend display of 3D glb files in SW6 standard CMS by MaximilianFo

### More tech updates

* Framework & API: Store-API cookie groups, new route exception handling, cleaner query parsing
* Platform ops / DX: Environment variable improvements, cache directory configurability, profiler disabled by default in production
* Build tooling: Admin build target updated to ES2023 (plugin authors should check compatibility)
* Deprecations / Breaking changes:
  * Removal of `controllerName` and `controllerAction` variables in templates
  * Deprecation of `Shopware\Core\System\SalesChannel\SalesChannel\SalesChannelContextSwitcher`
* Upgrade notes: DB migration for the new category index, admin build target upgrade, profiler defaults
