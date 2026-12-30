# 6.8.0.0

# New System Requirements and Dependency Updates

## Minimum PHP version 8.5

The minimum PHP version was raised from 8.2 to 8.5. PHP 8.5 is already supported by Shopware 6.6.10.11 and 6.7.6.0, so you can update PHP and test your extensions before upgrading to 6.8. Review the [PHP 8.3](https://www.php.net/manual/en/migration83.php), [8.4](https://www.php.net/manual/en/migration84.php), and [8.5](https://www.php.net/manual/en/migration85.php) migration guides for deprecations between your current PHP version and 8.5.

Check any locale codes passed to number and currency formatting. The temporary fallback for invalid locale codes was removed in 6.8; see "Invalid locale codes no longer supported" in the Storefront section.

## Minimum MySQL 8.4 and MariaDB 11.4

The minimum database versions were raised from MySQL 8.0.22 to 8.4 and from MariaDB 10.11 to 11.4. Both newer versions are already supported by earlier Shopware releases, so you can upgrade your database server and test extension migrations before upgrading to 6.8.

On MySQL 8.4, foreign keys must reference a complete primary or unique key. Check custom schemas and migrations, especially references to versioned entities that omit `version_id`.

## Symfony components updated to 8.x

Symfony components were updated from 7.4 to 8.x. Resolve Symfony deprecations in your extensions before upgrading, and consult the [Symfony 8.0 upgrade guide](https://github.com/symfony/symfony/blob/8.0/UPGRADE-8.0.md). In particular, migrate XML service and route configuration as described under "XML configuration is no longer supported" in the Core section. Symfony also removed `Request::get()`; read from the specific request bag or use Shopware's compatibility helper as described under "`Request::get()` removal and request parameter migration" in the Core section.

## Twig 4.x and Symfony UX Twig Component 3.x

Twig was updated from 3.x to 4.x, and Symfony UX Twig Component from 2.x to 3.x. Review deprecations in custom templates and Twig extensions against the [Twig deprecations guide](https://twig.symfony.com/doc/3.x/deprecated.html). Shopware's components were migrated as part of the upgrade; migrate custom components and test extensions that override or consume Shopware components against the [Symfony UX 3 upgrade guide](https://github.com/symfony/ux/blob/3.x/UPGRADE-3.0.md#twigcomponent).

## PHPUnit 13

The PHPUnit version provided by the Shopware platform was upgraded to 13. If your extension's test pipeline uses the platform's `vendor/bin/phpunit`, adapt your test suites and PHPUnit configuration to PHPUnit 13 before upgrading to Shopware 6.8. Projects using their own PHPUnit installation do not need to upgrade solely because of this change.

Alternatively, decouple your test runner from the platform by explicitly requiring the PHPUnit version you expect in your plugin and using that separate installation in your test pipeline. Managing PHPUnit separately can be preferable when testing across multiple Shopware and PHP versions: choose a PHPUnit version compatible with your supported PHP versions and any Shopware test helpers your tests use, rather than adopting PHPUnit 13 for every test run.

## Administration build updated to Vite 8

The Administration and the Administration code of plugins and apps were built with Vite 6 before and are built with Vite 8 now. Vite 8 uses Rolldown and Oxc instead of Rollup and esbuild. Building the Administration requires Node.js `^20.19.0 || >=22.12.0`.

In Shopware 6.7, you can already build with Vite 8 by activating the `ADMIN_VITE_8` feature flag, for example with `ADMIN_VITE_8=1 composer watch:admin`.

Check the Administration code of your plugin or app for these changes:

* `import.meta.glob` with extglob patterns like `!(*.spec)` matches no files in production builds, and depending on the pattern also in the watcher. Replace them with negated patterns:

  ```js
  // Before
  import.meta.glob('./**/!(*.spec).{j,t}s', { eager: true });
  // After
  import.meta.glob(['./**/*.{j,t}s', '!./**/*.spec.{j,t}s'], { eager: true });
  ```

  If your Jest setup transforms `import.meta.glob` with `babel-plugin-shopware-vite-meta-glob`, update it to 0.0.6 or newer first. Older versions ignore negated patterns in arrays and exclude nothing. A `^0.0.x` range does not pick up 0.0.6 automatically.

  `bin/console administration:upgrade-extensions -- --only=YourPlugin --target=6.8 --write` rewrites them for you.

  With the `ADMIN_VITE_8` flag in 6.7, Shopware still rewrites negated extglobs in plugins and apps and logs a warning for each one. 6.8 no longer rewrites them.

* A default import of a CommonJS module resolves to `module.exports` if the importing file is an `.mjs`/`.mts` file, the nearest `package.json` sets `"type": "module"`, or the module does not set `__esModule`. Otherwise it resolves to `module.exports.default`. Check default imports of CommonJS dependencies.

If your plugin or app ships its own `vite.config.*` or Vite plugins, follow the [Vite 7](https://v7.vite.dev/guide/migration) and [Vite 8](https://vite.dev/guide/migration) migration guides.

# Changed Functionality

## UUID cursors for entity indexing

Indexing iterators switched from row offsets to hex UUID cursors for entities whose only primary key is `id` and which have no auto-increment field.
The cursor returned by `IterableQuery::getOffset()` and carried by `EntityIndexingMessage`, `IterateEntityIndexerMessage` and `IndexerOffset` can contain a string as well as an integer.
Update custom `EntityIndexer::iterate()` implementations and cursor consumers to accept `array{offset: int|string|null}|null` and pass the cursor through unchanged instead of casting or incrementing it.
Update all indexing workers before starting new indexing runs.

<details>

## Reorder form line item blocks removed

`frontend.checkout.cart.reorder` resolves the reordered products from the order itself, so the reorder form no longer posts any `lineItems`. These two blocks in `storefront/page/account/order-history/order-item.html.twig` were emptied in 6.7 and are now removed:

- `page_account_order_item_context_menu_reorder_form_line_items_input`
- `page_account_order_item_context_menu_reorder_form_line_item_input`

In 6.7 the reorder still added the non-product line items an override posted.
To change what a reorder adds, listen to the `checkout.cart.collect-reorder-line-items` extension, which hands you the `OrderEntity` and the built `list<LineItem>`:

```php
public static function getSubscribedEvents(): array
{
    return [CheckoutCartCollectReorderLineItemsExtension::onPost() => 'addMyLineItems'];
}

public function addMyLineItems(CheckoutCartCollectReorderLineItemsExtension $extension): void
{
    $extension->result = [...($extension->result ?? []), $myLineItem];
}
```

## Document generation v2 is the default

The `DOCUMENT_GENERATION_REWORK` feature flag now defaults to `true`. All Shopware-driven surfaces use document generation v2: the order documents section in the Administration, Flow Builder document actions, mail attachments, bulk edit, and the customer-facing download routes.

The flag became an opt-out. Set it to `false` to keep running the legacy implementation during 6.8. The legacy implementation and the flag are removed with Shopware 6.9, so verify your document related extensions are v2 ready before upgrading. Migration guidance is in `UPGRADE-6.9.md`.

The `@experimental` annotations on the v2 surface were removed. The classes listed in `UPGRADE-6.7.md` ("Document generation v2 experimental public surface", section 6.7.15.0) are now the stable public API. Everything else in the `DocumentV2` namespace stays `@internal`.

The shared document classes moved into `Shopware\Core\Checkout\DocumentV2` with 6.7.16.0 (see "Shared document classes moved to `DocumentV2`" in `UPGRADE-6.7.md`). Their previous class names and service IDs remained available as aliases throughout 6.8 and were removed with 6.9.

## Product indexing batch-size constant removed

`ProductIndexer::UPDATE_IDS_CHUNK_SIZE` was removed.
Use `ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE` for the default of 500, or inject `shopware.dal.indexing_batch_size` for the configured batch size.
The deprecated constant retained the legacy value of 50 throughout 6.7.

## State machine actions enforce a single destination per source state

A state machine action now maps to exactly one destination state per source state:

- A migration removed existing duplicates, keeping the oldest transition per state machine, source state, and action name, and replaced the unique key on `state_machine_transition` over `(action_name, state_machine_id, from_state_id, to_state_id)` with `uniq.state_machine_transition.action_name_from_state` over `(action_name, state_machine_id, from_state_id)`.
- Writing a `state_machine_transition` that has the same state machine, source state, and action name as an existing transition, but a different destination state, now fails against that unique key instead of silently making the action's destination undefined.

If your extension registered a transition that reuses an existing action name (for example `authorize`) from the same source state with its own destination state, register it under its own action name instead. Find affected installations with:

```sql
SELECT sm.technical_name, f.technical_name AS from_state, t.action_name, COUNT(*) AS destinations
FROM state_machine_transition t
JOIN state_machine sm ON sm.id = t.state_machine_id
JOIN state_machine_state f ON f.id = t.from_state_id
GROUP BY t.state_machine_id, t.from_state_id, t.action_name
HAVING COUNT(*) > 1;
```

## Password recovery and mail events can no longer be received by webhooks

`user.recovery.request`, `customer.recovery.request`, `mail.before.send` and `mail.after.create.message` were removed from the events an app may subscribe to with a webhook. They have not been delivered since 6.7; a manifest with a `<webhook>` for any of them is now rejected on install and update with a `WebhookNotPermittedError`.

Remove the webhook from your manifest. The events remain available in Flow Builder.

Events are opted out of webhook delivery with the `#[Shopware\Core\Framework\Webhook\NotHookable]` attribute.

## Password recovery tokens are no longer stored in plaintext

`customer_recovery.hash` holds a keyed HMAC-SHA256 digest of the recovery token instead of the token itself, so a copy of the database no longer yields a usable reset link.
The link the customer receives is unchanged.
For admin users see "Administration password recovery" and "The Administration `user_recovery` DAL entity was removed".
A reset requested before the update, or before a rotation of `APP_SECRET`, has to be requested again.

Nothing changes for code that resets passwords through the Store API or the Storefront form.
Code that works with the recovery rows directly has to change:

- **Rows written with the plaintext token are not accepted, and a lookup by the submitted token finds nothing.**
  Use `Shopware\Core\Checkout\Customer\Service\CustomerRecoveryService`.
  It exists since 6.7.18.0 and works with and without the digest, so you can migrate before updating.
  To support older versions from the same plugin build, inject `CustomerRecoveryService` as optional (`on-invalid="null"`) and keep the previous code as the fallback while it is `null`.
- **`CustomerRecoveryEntity::getHash()` returns the digest.**
  A custom mail template that builds its own link from `customerRecovery.hash` gets the digest; use `resetUrl` as the core templates do.

`CustomerRecoveryService::generateRecovery($customerId, $salesChannelContext, $storefrontUrl)` replaces writing the row, building the URL and dispatching `CustomerAccountRecoverRequestEvent`;
`$storefrontUrl` is the sales channel domain the link is built on.
`resetPassword($token, $newPassword, $context)` redeems the token and returns the customer; `isTokenExpired($token, $context)` checks it.
To mail a customer that passes the Store API checks (active, no guest, bound to the sales channel), `AbstractSendPasswordRecoveryMailRoute::sendRecoveryMail()` exists on all supported versions.

<details>
<summary>Example: replacing a self-written customer recovery row</summary>

```php
// Before:
$this->customerRecoveryRepository->create([['customerId' => $customerId, 'hash' => Random::getAlphanumericString(32)]], $context->getContext());
$recovery = $this->customerRecoveryRepository->search($criteria, $context->getContext())->getEntities()->first();
$resetUrl = $storefrontUrl . '/account/recover/password?hash=' . $recovery->getHash();
$this->eventDispatcher->dispatch(new CustomerAccountRecoverRequestEvent($context, $recovery, $resetUrl), CustomerAccountRecoverRequestEvent::EVENT_NAME);
```

```php
// After:
$this->customerRecoveryService->generateRecovery($customerId, $context, $storefrontUrl);
```

</details>

## `EventDataCollection` is final

`\Shopware\Core\Framework\Event\EventData\EventDataCollection` is now `final` and `add()` takes `array $options = []` as third parameter.

## Composition API extension system is no longer a public entry point

The Administration's Composition API extension system is now internal. `Shopware.Component.createExtendableSetup()` and `Shopware.Component.overrideComponentSetup()` were previously annotated `@experimental stableVersion:v6.8.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM`; both are now `@private`, together with the new `Shopware.Component.attachOverrides()`.

The same applies to the override-component mounting hooks `Shopware.Component.registerOverrideComponent()` and `Shopware.Component.getOverrideComponents()`, which exist so a generated override component can be rendered once, hidden, at boot — that is what causes its setup body to run and register its override callback.

Nothing is removed from the `Shopware.Component` global — generated component code resolves these at runtime — but they are no longer intended to be called directly, and their signatures may change without a deprecation.

Write native setup SFCs instead. The build-time transform emits these calls for you: a base component (`sw-thing.vue`) keeps its `<script setup>` body and gains a generated `attachOverrides(...)` footer, and an override (`sw-thing.override.vue`) registers its callback through `overrideComponentSetup()`. Extension points are declared with `swDefinePublic({ ... })` in the base and consumed with `swDefineOverride({ ... })` in the override.

`Shopware.Component.override()` and `Shopware.Component.extend()` are not affected.

See `src/Administration/Resources/app/administration/technical-docs/03-extensibility/07-native-setup-authoring.md` for the authoring rules.

## Locale-aware sorting for product property group options

To ensure product property group options are sorted more precisely based on locale code:
- `/Shopware/Core/Content/Product/AbstractPropertyGroupSorter`: The `sort` method will be removed, use `sortUsingLocaleCode` instead.
- `Shopware\Core\Content\Property\PropertyGroupCollection::sortByConfig()` now declares the optional parameter `string $localeCode = 'en_GB'`. Calls without arguments remain valid. If you override this method, add the optional parameter to your signature. Passing `null` is no longer supported.

## Webhook Messenger transport — explicit receiver configuration required

Webhook delivery now uses a dedicated `webhook` Messenger transport. Add it to your `messenger:consume` receiver list and to `shopware.admin_worker.transports` if you override that key.

> [!NOTE]
> Already opted into `WEBHOOKS_REWORK` on 6.7? No action needed — the flag is gone and the new transport is permanent.

> [!IMPORTANT]
> Workers that don't list `webhook` will stop consuming webhooks after upgrading.

### Consume command

Put `webhook` first so retries do not wait behind async backlog:

```bash
bin/console messenger:consume webhook async low_priority --{other-options}....
```

The webhook transport has built-in fairness, so it never starves async. You can run multiple `messenger:consume webhook` processes in parallel — delivery is IO-bound and scales up to `num_apps + 1` partitions (one per app, plus the `default`). Beyond that, extra workers sit idle. Most installs need only one or two.

### Admin worker transports

If you override `shopware.admin_worker.transports`, prepend `webhook`:

```yaml
shopware:
    admin_worker:
        transports: ["webhook", "async", "low_priority"]
```

## `--no-validate` removed from `app:install` and `app:refresh`

The option had no effect since 6.7.
Passing it now fails with an unknown-option error.

## Minimum value constraints added to quantity fields in ProductPriceDefinition

The fields `quantityStart` and `quantityEnd` of ProductPriceDefinition now require a minimum value of `1`.

## Minimum value constraint added to restockTime field in ProductDefinition

The field `restockTime` of ProductDefinition now requires a minimum value of `0`. Writing a negative value via the API is rejected. Existing negative values are set to `NULL` by a migration, as they previously broke cart calculation for out-of-stock products.

## `RegulationPrice` constructor is private

Matching `ListPrice`, `Shopware\Core\Checkout\Cart\Price\Struct\RegulationPrice` is built through its factory, which also computes `discount` and `percentage`:

```php
// before
$regulationPrice = new RegulationPrice($price);

// after
$regulationPrice = RegulationPrice::createFromUnitPrice($unitPrice, $price);
```

## Default CMS page ID now persisted for categories

The default CMS page ID is now automatically written to the database when a category is saved without a `cmsPageId`.

The runtime-only field `cmsPageIdSwitched` on `CategoryDefinition` was removed without replacement.

## Storefront template config PHP helpers removed

The PHP methods `Shopware\Storefront\Framework\Twig\Extension\ConfigExtension::config()` and `Shopware\Storefront\Framework\Twig\TemplateConfigAccessor::config()` were removed.
Use `Shopware\Core\System\SystemConfig\SystemConfigService` directly in PHP code.

Twig templates can continue using the `config()` helper, which is now provided by the core Twig environment.

## Tax calculation for percentage discounts, surcharges, and split line-item quantities

Taxes of percentage prices are not recalculated anymore, but use the existing tax calculation of the referenced line items.
This prevents rounding errors when calculating taxes for percentage prices.

The same applies when a line item is split into multiple quantities, for example while distributing a promotion across line items.
The calculated taxes of the original line item are now distributed proportionally instead of recalculating the taxes for each split quantity.
This can change cent-level rounding compared to previous versions.

If an extension relies on recalculated taxes for percentage prices or split line items, review the resulting taxes for mixed tax rates, net and gross prices, promotions, and partial quantities.

## Edit order page selects the payment method of the order

`frontend.account.edit-order.change-payment-method` no longer switches the payment method of the sales channel context.
It passes the selected method to the edit order page as the `paymentMethodId` query parameter, and the page selects the payment method of the order when that parameter is absent.

Storefront templates of the edit order page that render `context.paymentMethod` have to use `page.selectedPaymentMethodId` instead, which is the payment method of the order or the one the customer selected on the page.

Extensions that reacted to the context switch can listen to `Shopware\Core\Checkout\Order\Event\OrderPaymentMethodChangedEvent`, which is dispatched when the customer confirms the change and the payment method of the order really changes.

## Payment: Removal of Payment Method "Debit Payment"

The payment method `DebitPayment` has been removed as it did not fulfill its purpose.
If the payment method is and was not used, it will be removed.
Otherwise, the payment method will be disabled.

## Use orders primary delivery and primary transaction

For user interfaces that display only one delivery & transaction, there is now a new reference in the order for a `primaryOrderDelivery` or `primaryOrderTransaction`.
If an extension modifies or adds new deliveries or transactions, this should be taken into account.
To partly comply with old behaviour, primary deliveries are ordered first and primary transactions are ordered last wherever appropriate.

### Administration order list and detail page

The order list `sw-order-list` no longer loads the `addresses`, `deliveries` and `transactions` associations, nor `primaryOrderTransaction.paymentMethod`, `primaryOrderDelivery.shippingMethod` and `primaryOrderDelivery.shippingOrderAddress.country`.
The order detail page `sw-order-detail` no longer loads `transactions.paymentMethod`.
Read the primary delivery and transaction instead, or add the associations you need to the criteria in your override.

The delivery and transaction helpers of `sw-order-list` were removed.
Use the order properties instead, which the list already loads in 6.7:

| Removed method | Replacement |
|---|---|
| `transaction(order)` | `order.primaryOrderTransaction` |
| `getDelivery(order)` | `order.primaryOrderDelivery` |
| `getDeliveryAddress(order)` | `order.primaryOrderDelivery?.shippingOrderAddress` |
| `getDeliveryState(order)` | `order.primaryOrderDelivery?.stateMachineState` |
| `getTransactionState(order)` | `order.primaryOrderTransaction?.stateMachineState` |
| `getBillingAddress(order)` | `order.billingAddress` |
| `deliveryTooltip(deliveries)` | No replacement, format `order.primaryOrderDelivery?.shippingOrderAddress` yourself |

An override that builds its own `orderCriteria` without `this.$super('orderCriteria')` has to add these associations itself.

The data property `filterLoading` and the computed property `filterSelectCriteria` of `sw-order-list` were removed without replacement.

## Flow Builder executions run after the main business process

Flows triggered during an HTTP request, Messenger message, or console command are now buffered and executed after the current unit of work has finished.
For HTTP requests, buffered flows run during kernel termination; for Messenger and console execution, they run after the message or command has been handled.
The flows still run in the same process and are not automatically dispatched to a message queue.

This protects the main business process from failures and unexpected state mutations caused by flow actions, and avoids delaying it with expensive actions such as sending mail.
Keeping execution in the same process, but after the main unit of work, also avoids the unpredictable delay of dispatching every flow through the message queue.
The motivation, considered alternatives, and consequences are described in the [architecture decision record](adr/2025-01-31-move-flow-execution-after-business-process.md) and the [public RFC discussion](https://github.com/shopware/shopware/discussions/6750).

This changes the ordering of Flow Builder actions relative to synchronous event subscribers and the initiating business operation:

- Code that dispatches a `FlowEventAware` event returns before matching flows have run.
- For HTTP requests, the response can be sent before flow side effects are completed.
- Entity data used by flow actions is restored after the main business operation and can therefore reflect the subsequently persisted state instead of the original in-memory entity state.
- Request-scoped state and an open transaction from the initiating operation must not be assumed to still be available to a custom flow action.

If an operation must happen synchronously as part of the business transaction, implement it in a synchronous event subscriber instead of relying on a Flow Builder action.
Review integrations that expect mail delivery, state transitions, webhooks, or custom flow actions to have completed when the initiating call returns.
Tests that dispatch flow-aware events directly must also trigger the corresponding termination phase before asserting flow side effects.

### Replace `BeforeLoadStorableFlowDataEvent`

The deprecated `Shopware\Core\Content\Flow\Events\BeforeLoadStorableFlowDataEvent` and its dynamic event names are removed.
To modify the criteria used to restore entity data for mail-related flow actions, subscribe to `Shopware\Core\Content\Shared\MailFlow\Event\MailFlowDataCriteriaEvent` instead.
This replacement lets mail preview, direct mail sending, and mail-related flow actions use the same entity data providers and criteria extension point, keeping extension-added associations consistent across those paths.

The dynamic event name changes as follows:

```diff
-flow.storer.<entity-name>.criteria.event
+mail-flow.data.<entity-name>.criteria.event
```

Use the public `$criteria` and `$entityName` properties and the `getContext()` method on `MailFlowDataCriteriaEvent`.

## Cart is deleted immediately after the order is created

During checkout, the persisted cart is now deleted directly after the order has been created and before `CheckoutOrderPlacedCriteriaEvent` and `CheckoutOrderPlacedEvent` are dispatched.
Subscribers to these events can no longer reload the cart by its context token.
Deleting it at this point prevents the already-converted cart from remaining available if later order loading or an order-placed subscriber fails after the order was persisted.
Otherwise, the cart and order lifecycle could become inconsistent.

Read required information from the created order instead.
Associations needed by `CheckoutOrderPlacedEvent` can be added through `CheckoutOrderPlacedCriteriaEvent`.
If information exists only in the cart, persist or transfer it during order conversion or before the order is placed instead of loading the cart from an order-placed subscriber.

## Cart errors created during SalesChannelContext construction are deferred

Cart errors that occur while the `SalesChannelContext` is constructed are now persisted with the cart.
They remain available until the cart is processed by the next cart-related Store API request, so temporary errors are not consumed before a client can display them.

Store API clients should process the errors returned by the next cart response even if the operation that originally caused the error happened while the sales-channel context was created.
Custom cart persisters and processors must preserve existing cart errors until that subsequent cart processing has taken place.

## Standardized CLI JSON output flag

CLI commands now consistently use `--format json` to request JSON output. The previously used `--json` and `--output json` options are removed.

Affected commands:

| Old | New |
| --- | --- |
| `bin/console user:list --json` | `bin/console user:list --format json` |
| `bin/console app:list --json` | `bin/console app:list --format json` |
| `bin/console plugin:list --json` | `bin/console plugin:list --format json` |
| `bin/console dal:validate --json` | `bin/console dal:validate --format json` |
| `bin/console sales-channel:list --output json` | `bin/console sales-channel:list --format json` |

## Agentic Commerce sales channel features removed

The Agentic Commerce sales channel features — including product export providers, sales channel tracking, and related classes — have been removed from Shopware's core and are no longer available out of the box.

> Install the **Agentic Commerce extension (SwagAgenticCommerce)** from the Shopware Store **before** updating to 6.8 to retain this functionality and preserve any already configured Agentic Commerce sales channels.

### Administration

The Agentic Commerce parts of the sales channel module were removed from the Administration; SwagAgenticCommerce provides them instead:

- the component `sw-agentic-commerce-tracking-config`
- `sw-sales-channel-detail`: the provide `swSalesChannelDetailGetAgenticCommerceExportConfig`, the data `agenticCommerceExportConfig`, the computed properties `isAgenticCommerce`, `hasSwagAgenticCommercePlugin`, `showAgenticCommerceDeprecationBanner` and `defaultAgenticCommerceExportConfig`, the methods `onClickInstallAgenticCommercePlugin()`, `validateAgenticCommerceExportConfig()`, `loadAgenticCommerceExportConfig()` and `saveAgenticCommerceExportConfig()`, and the deprecation banner in block `sw_sales_channel_detail_agentic_commerce_deprecation_banner`
- `sw-sales-channel-detail-base`: the inject `swSalesChannelDetailGetAgenticCommerceExportConfig`, the computed properties `isAgenticCommerce` and `resolvedAgenticCommerceExportConfig`, and the methods `getAgenticCommerceExportElementBind()`, `getAgenticCommerceExportCardTitle()`, `getAgenticCommerceExportCardPositionIdentifier()` and `onAgenticCommerceExportFieldUpdate()`
- `sw-sales-channel-modal-grid`: the methods `isAgenticCommerceSalesChannelType()` and `showAgenticCommerceType()`
- `sw-sales-channel-create-base`: the method `prefillAgenticCommerceDefaults()`
- `sw-sales-channel-detail-product-comparison`: the computed property `isAgenticCommerce`
- the view `sw-sales-channel-detail-agentic-commerce-integration` with its route `sw.sales.channel.detail.agenticCommerceIntegration`
- `Shopware.Defaults.agenticCommerceTypeId`

## Document rendering no longer falls back to the Storefront browser timezone

When no Sales Channel business timezone is configured, document rendering no longer uses the Storefront browser timezone in Shopware 6.8. Documents now render with Twig's configured default timezone (`UTC` unless changed via `twig.date.timezone`) regardless of how they are generated. Set the Sales Channel business timezone if documents should use a merchant-controlled timezone.

## Nullable order reference on `DocumentEntity`

The order reference on `Shopware\Core\Checkout\DocumentV2\DocumentEntity` became nullable. `getOrderId()` and `getOrderVersionId()` returned `?string` instead of `string`; documents that are not based on an order returned `null`.

`DocumentEntity::setOrderId()` and `setOrderVersionId()` accepted `?string`. Extensions overriding these setters had to widen their parameter types accordingly.

## Removed document template variables

The following variables in `src/Core/Framework/Resources/views/documents/includes/position_header.html.twig` have been deprecated and were removed without replacement:

- `companyTaxEnabled`
- `displayAdditionalNoteDelivery`
- `isDeliveryCountry`

Extensions that rely on these variables in document template overrides must remove their usage without replacement.

The variable `displayCustomerVatIdForDelivery` in `src/Core/Framework/Resources/views/documents/includes/letter_header.html.twig` was deprecated and removed without replacement. Extensions that rely on this variable in document template overrides must remove its usage without replacement.

## `sw_garan_label_mail` Twig filter removed

The `sw_garan_label_mail` Twig filter and `Shopware\Core\Content\Product\Garan\GaranLabelTwigFilter::resolveMailLabel()` were removed. Mail templates read the GARAN label from the `garanLabels` template variable instead: replace `productId|sw_garan_label_mail(context)` with `garanLabels[productId] ?? null`. Order confirmation mail templates that were never edited had already been migrated.

## GARAN label only from the line item payload

Cart line items show only the GARAN label stored in their `payload.garanLabel`, as order line items do since 6.7.17.0.
The Storefront no longer looks up the product of line items without that key, they show no GARAN label.
The `sw_garan_label_nested` Twig filter and `Shopware\Core\Content\Product\Garan\GaranLabelTwigFilter::renderNestedLabel()` were removed.
Render the label from `lineItem.payload.garanLabel` instead, as `storefront/component/line-item/element/garan-label.html.twig` does.

## Shipping price matrix ranges use currency conversion

Price-based shipping method price matrix ranges are now compared in the default currency. When a cart is calculated in a currency with a factor, Shopware converts the cart price back to the default currency before matching the configured `quantityStart` and `quantityEnd` range.

Enable the `SHIPPING_PRICE_RANGE_CURRENCY_CONVERSION` feature flag in 6.7 to preview the behavior before updating to 6.8.

</details>

## `HtmlSanitizer` no longer repairs double-encoded entities

Since 6.7.6.0, `\Shopware\Core\Framework\Util\HtmlSanitizer::sanitize()` repaired double-encoded entities, for example `&amp;ouml;` to `ö`.
This repair is removed. Double-encoded input is kept as text and shown as `&ouml;`.
It affects fields with `AllowHtml` on write, and CMS text elements, the `sw_sanitize` Twig filter and product description teasers on render.
Make sure the sender of your data, for example an import or an API integration, sends single-encoded HTML.
Fix CMS text elements that still contain double-encoded entities, because they are sanitized again on every render.

## Storefront session continues on the token returned by the logout route

After a customer logs out, the storefront session now holds the context token that `\Shopware\Core\Checkout\Customer\SalesChannel\LogoutRoute` created and returned in its response body, instead of a separately generated one. Both are fresh anonymous tokens, so no action is required unless an extension relied on the session token differing from the one the logout response returned.

## Input field names in `config.xml` are unique across tabs

`config.xsd` rejects a `config.xml` whose `<input-field>` names repeated across cards inside `<tab>` elements, or between a card inside a tab and one outside.
Before, only cards directly under `<config>` were checked.
Installing, updating or uninstalling a plugin or app with such a duplicate fails with an XML parsing error, and so does loading its configuration page in the Administration.

Give each input field a unique name across all cards and tabs of your `config.xml`.

# API

## Product export validation returns HTTP 422 for invalid exports

`POST /api/_action/product-export/validate` changed from HTTP 200 to HTTP 422 when the export renders but fails validation.
Handle HTTP 422 in your client's error path and read `content` and `errors[].message` from the response body.
Template rendering failures return the standard HTTP 400 error response.
Successful validation returns HTTP 204.

## Business account registration requires a company

`POST /store-api/account/register` was changed to reject a business account without a company in its billing address with `400`, also while the `core.loginRegistration.showAccountTypeSelection` setting is off.
Send `billingAddress.company` when you register a business account, or `shippingAddress.company` when the registration has no billing address.

## Throttled Admin API logins return `FRAMEWORK__AUTH_THROTTLED`

Throttled requests to `/api/oauth/token` and `/api/oauth/authorize` changed from the error code `FRAMEWORK__NOTIFICATION_THROTTLED` to `FRAMEWORK__AUTH_THROTTLED`.
The message changed from "Notification throttled for N seconds." to "Auth throttled for N seconds.".
The status code `429` and the wait time in `meta.parameters.seconds` stayed the same.
If your API client checks the error code of these endpoints, check for `FRAMEWORK__AUTH_THROTTLED` instead.
`ApiException::notificationThrottled()` and `ApiException::API_NOTIFICATION_THROTTLED` were removed, use `ApiException::authThrottled()` and `ApiException::API_AUTH_THROTTLED` instead.

<details>

## Administration password recovery

`GET /api/_action/user/user-recovery/hash` was removed, because it carried the reset token in the query
string where proxies, access logs and browser history record it.
Use `POST /api/_action/user/user-recovery/token/check` with the token in the JSON body's `token` field.

`PATCH /api/_action/user/user-recovery/password` no longer accepts the token under `hash`; send it under
`token` alongside `password` and `passwordConfirm`.

Start recovery with `POST /api/_action/user/user-recovery` and the user's email address. If your integration
created recovery records through the Admin API or Sync API, use that route instead; the 6.7 security update
already restricted direct DAL access to user and system scope.

The class `Shopware\Core\System\User\Recovery\UserRecoveryService` is now marked as internal and is supposed
to be used for internal purposes only. Use the recovery routes above instead.

## Plain JSON is the default Admin API response format

Admin API entity responses switched to plain JSON when the `Accept` header is missing or contains only `*/*`.
Integrations that parse JSON:API responses must explicitly send `Accept: application/vnd.api+json`.
This header also works on earlier Shopware 6 versions.
Plain JSON detail responses contain the entity in `data`, with fields directly on the entity instead of under `attributes`.
Listing responses contain `data`, `total`, and `aggregations`.

## Non-visible API associations are rejected

Admin API and Store API requests, as well as app scripts using `services.repository` or `services.store`, now reject associations in the `associations` parameter that are not visible in the caller's API scope with HTTP 400 and `FRAMEWORK__ACCESSOR_NOT_ALLOWED`.
Selections in the `fields` parameter that traverse a non-visible association are also rejected.
In 6.7, these requested associations and their nested criteria, and these field selections, were ignored with a deprecation notice in debug mode.
Remove associations that are not exposed in the relevant API scope and field selections that traverse them from your criteria before upgrading.
App permissions do not change association visibility through `services.store`.

## Product reviews require a rating

`POST /store-api/product/{productId}/review` rejects a request without `points`, or with `"points": null`, with `400` and a `VIOLATION::IS_BLANK_ERROR` on `/points`. Before, such a review was saved without a rating. Headless frontends that let customers skip the rating have to send `points` between 1 and 5.

The `product_review` entity marks `externalUser` and `points` as required and only accepts `points` from 1 to 5, so creating a review through the Admin API, the Sync API or a repository without them, or with `points` outside that range, fails. Integrations and imports that create reviews have to send both fields.

The columns `product_review.external_user` and `product_review.points` become `NOT NULL` in the destructive migration step, so code of the previous version keeps working until then. That step fills `external_user` for existing reviews without an author, with the first name of the review's customer or an empty string for reviews without a customer, and sets `points` to `0` for existing reviews without a rating. `0` points now stands for a review without a rating: the rating average ignores these reviews, and integrations, apps and headless frontends that read `points` have to treat `0` the way they treated `null` before.

## Type-based number range preview Admin API removed

The type-based Admin API number range preview route `/api/_action/number-range/preview-pattern/{type}` has been removed.
It resolved number ranges only by technical type and could only preview global number range state.
When previewing or editing an existing persisted number range, call `/api/_action/number-range/{numberRangeId}/preview-pattern` with the concrete `number_range.id` instead.

The allocation route `/api/_action/number-range/reserve/{type}` is unchanged and should still be used when reserving the next number for a business context.

In the Administration, `numberRangeService.previewPattern(typeName, pattern, start)` is removed together with the route.
Use `numberRangeService.previewPatternByNumberRangeId(numberRangeId, pattern, start)` with the id of a saved number range;
it returns the same `{ number }` response.

## Mail payload custom data must use `extensions`

When calling `/api/_action/mail-template/send`, arbitrary unknown top-level payload keys are no longer forwarded to the mail service in Shopware 6.8.
Use the dedicated `extensions` field for custom mail payload data instead.

Before:

```json
{
  "recipients": {
    "test@example.com": "Test"
  },
  "subject": "Subject",
  "myPluginFlag": true
}
```

After:

```json
{
  "recipients": {
    "test@example.com": "Test"
  },
  "subject": "Subject",
  "extensions": {
    "myPluginFlag": true
  }
}
```

If your plugin, app, or integration relied on reading custom top-level keys from the mail payload in `MailBeforeValidateEvent`, `MailBeforeSentEvent`, or deeper mail-service extensions, migrate those reads to `extensions`.

## Changed returned status code for `/store-api/document/download/` when no documents are found

The Store API route `/store-api/document/download` returns now a standard Shopware domain exception with status code `404` and the code `DOCUMENT_FILETYPE_UNAVAILABLE` when the document has no generated document with the requested mime type, instead of returning a `204` status code.

## Search requests without `limit` report the full `total`

A Store API or Admin API search request without `limit` and without `total-count-mode` was cut off at `shopware.api.store.max_limit` (Store API) or `shopware.api.max_limit` (Admin API), and `total` was the number of returned entities.
Such a request now uses the `exact` total count mode: `total` is the number of all entities that match the request's filters and search term, for example the addresses of `/store-api/account/list-address`.
Counting costs an additional count query when the result reaches the max limit.
If your client does not need the total, send `"total-count-mode": "none"` to keep the previous behaviour.
Requests that send `limit` or `total-count-mode` are unchanged.

## Removal of `/api/_info/queue.json` endpoint

The `/api/_info/queue.json` endpoint has been removed. You may `/api/_info/message-stats.json` as alternative to get statistics for message queues.

## Newsletter route methods removed

`AbstractNewsletterSubscribeRoute::subscribe()`, `AbstractNewsletterConfirmRoute::confirm()` and
`AbstractNewsletterUnsubscribeRoute::unsubscribe()` have been removed. Their replacements
`subscribeWithResponse()`, `confirmWithResponse()` and `unsubscribeWithResponse()` are now abstract
and have to be implemented by every class that extends one of those routes.

The return type is `StoreApiResponse`, so an implementation written against 6.7 needs no change. A
leftover implementation of the removed method is harmless.

## Removed `/api/_action/mail-template/validate` route

The `/api/_action/mail-template/validate` route has been removed without replacement, as it was not used and did not provide any significant value.
To check that a mail template renders, call `/api/_action/mail-template/preview`, for example through `mailService.previewMailTemplate()`.

## Reference-based Admin API detail routes use one-to-one associations

The Admin API detail routes `/api/customer/{customerId}/default-billing-address`, `/api/customer/{customerId}/default-shipping-address`, and `/api/order/{orderId}/billing-address` now resolve their configured reference only.
Previously, these routes could return unrelated records or fail because the underlying DAL associations were not modeled as one-to-one associations.

## Store API OpenAPI error for invalid `type`

For an invalid `type` query parameter on `/store-api/_info/openapi3.json`, the exception changed from `RoutingException` to `SalesChannelException`.
Update error handlers to use `SYSTEM__INVALID_REQUEST_PARAMETER` in place of `FRAMEWORK__INVALID_REQUEST_PARAMETER`.

</details>

# Core

## Cheapest-price blob storage

Serialized cheapest prices started migrating from `product.cheapest_price` to `product.cheapest_price_blob` during normal product indexing.
Each indexing write stores the blob and clears the legacy value atomically.
Reads prefer a non-null legacy value, which can be newer than the blob after an older application instance wrote it, and otherwise use the blob.
This fallback remains available throughout 6.8, including for inherited product prices.
There is no full-table cheapest-price backfill during the 6.8 upgrade.

Update extensions that read these SQL columns directly to handle both storage states; prefer the product APIs instead.
Writes should use the product APIs and indexing instead of modifying the serialized payload.
The JSON data in `cheapest_price_accessor` is unchanged.

Upgrade all remaining 6.7 instances and workers to a release with the blob read fallback before starting 6.8 indexing writes, or stop those instances.
Older releases that only read `cheapest_price` cannot read products whose legacy values have been cleared.
Clearing legacy payloads allows InnoDB to reuse storage after purge, but does not automatically shrink its tablespace files.
The remaining legacy values are copied without recalculating prices during the 6.9 upgrade, before removal of the legacy column.
## Removed the denormalized media thumbnail column

The destructive migration removed `media.thumbnails_ro`.
Use the DAL thumbnails association or query `media_thumbnail` by `media_id`.
Remove calls and decorators targeting the deprecated `MediaIndexer` and remove `media.indexer` from indexing jobs.
Replace subscriptions to `MediaIndexerEvent` with `media.written`, `media.deleted` or `ThumbnailGeneratedEvent` as appropriate.
Remove direct calls to `CacheInvalidationSubscriber::invalidateMedia()`; DAL media writes invalidate affected caches automatically.

## Recovery entity accessors

`UserEntity::getRecoveryUser()`, `UserEntity::setRecoveryUser()`, `CustomerEntity::getRecoveryCustomer()`, and `CustomerEntity::setRecoveryCustomer()` were removed.
Remove criteria using the `user.recoveryUser` or `customer.recoveryCustomer` associations, which were removed in a security update.

## The Administration `user_recovery` DAL entity was removed

`UserRecoveryDefinition`, `UserRecoveryEntity` and `UserRecoveryCollection` were removed, together with the
`user_recovery.repository` service, the `user_recovery` DAL events, and the mail data provider for that
entity. The table remains and is written only by `UserRecoveryService`, which stores a SHA-256 verifier of
the reset token rather than the token.

Keep subscribing to `user.recovery.request`. `UserRecoveryRequestEvent::getUserRecovery()` was removed; read
`getRecoveryData()` instead, which returns a `Shopware\Core\System\User\Recovery\UserRecoveryStruct`:

```php
$recovery = $event->getRecoveryData();

$recovery->getRecoveryId();          // identifies the record a queued flow refers to
$recovery->getUserId();
$recovery->getUsername();
$recovery->getUser()->getEmail();
$recovery->getUser()->getFirstName();
$recovery->getUser()->getLastName();
```

The event constructor now takes that struct as its first argument instead of the entity.

`UserRecoveryRequestEvent::getUserId()` returns the user's id. It previously returned the recovery record's
id, which never matched the `UserAware` contract. Use `getRecoveryId()` where the record id is what you need.

Listeners that detected issuance through DAL write events must move to `user.recovery.request`. Extensions
relying on DAL searches, hydration or deletion hooks for this entity need to be reviewed separately, because
the issuance event only covers new requests.

Flow mail templates need no change: `userRecovery.user.firstName`, `userRecovery.user.lastName` and
`resetUrl` keep resolving. Custom templates that referenced other fields of the removed entity, or that
rebuilt the reset link from `userRecovery.hash`, must be updated — the token is no longer stored.

### Renamed recovery methods

All of these were deprecated in 6.7.

| Removed | Replacement |
| --- | --- |
| `UserRecoveryService::checkHash()` | `UserRecoveryService::checkToken()` |
| `UserRecoveryService::getUserByHash()` | `UserRecoveryService::getRecoveryByToken()` |
| `UserRecoveryService::updatePassword($hash, …)` | `UserRecoveryService::updatePassword($token, …)` |
| `userRecoveryService.checkHash()` (Administration) | `userRecoveryService.checkToken()` |

`getUserByHash()` returned a `UserEntity`; `getRecoveryByToken()` returns the recovery struct. Only callers
using named arguments are affected by the `updatePassword()` parameter rename.

<details>

## Shipping rules are evaluated per cart delivery

The rule based rows of the shipping price matrix and the availability rule of a shipping method are evaluated for each cart delivery with its own shipping address and shipping method, instead of once for the whole cart with the address and shipping method of the sales channel context.
A cart with a single delivery gets the same result as before.

Custom rules that read the shipping location or the shipping method from the sales channel context were evaluated against the context for every delivery.
Read them from the delivery when the rule is matched in a `Shopware\Core\Checkout\Cart\Rule\DeliveryRuleScope`:

```php
// Before
$location = $scope->getSalesChannelContext()->getShippingLocation();

// After
$location = $scope instanceof DeliveryRuleScope
    ? $scope->getDelivery()->getLocation()
    : $scope->getSalesChannelContext()->getShippingLocation();
```

A rule without the branch keeps working and decides by the sales channel context for every delivery.

## Existing order deliveries keep their state

`Shopware\Core\Checkout\Cart\Order\Transformer\DeliveryTransformer` no longer returned a `stateId` for a cart delivery with the `OrderConverter::ORIGINAL_ID` extension, the same as `TransactionTransformer` for transactions.
Upserting the converted order kept the state of every existing delivery, so a recalculation no longer reset shipped deliveries.
Code that wrote such a delivery as a new `order_delivery` row had to set `stateId` itself or remove the extension, because the state is required.

## Multiple SQL statements restricted to migrations and installation

Application database connections no longer accepted multiple SQL statements in a single call.
The restriction was controlled by `DISABLE_SQL_MULTI_STATEMENTS`, which was enabled by the 6.8 major flag unless explicitly disabled.
Replace batches such as `executeStatement('UPDATE ...; DELETE ...')` with separate calls and keep any required transaction around them.
Separating read and write statements also improved compatibility with SQL proxies that could not route mixed read/write batches in a single query.

Migration execution, discovery, and bookkeeping used a dedicated connection to the primary database.
Use the connection passed to `MigrationStep::update()` and `MigrationStep::updateDestructive()` for migration queries; these methods and installer schema imports continued to support multiple statements.

## Services are reset between requests

Services tagged with `kernel.reset` are reset between two requests handled by the same kernel instance, as in a plain Symfony application.
This was opt-in with the `LONGRUNNING_ENVIRONMENT` feature flag in 6.7; the flag is removed.
Extensions that relied on state surviving across requests in long running runtimes (for example FrankenPHP worker mode, RoadRunner, or Swoole) must move that state to an explicit cache or store.

Symfony's own `http_cache` service is no longer available, even if `framework.http_cache.enabled` is set in the project configuration.
HTTP caching is handled by Shopware's own cache layer.
Remove references to the `http_cache` service from your project.

## `event_dispatcher` is no longer a `TraceableEventDispatcher` in debug mode

If your tests used the `event_dispatcher` service as a `TraceableEventDispatcher`, for example to call `getCalledListeners()`, get the `debug.event_dispatcher` service instead.

## Customer group price fields are required

`customer_group.display_gross` and `customer_group.price_basis` are required fields now. Both carry entity defaults (`displayGross: true`, `priceBasis: "gross"`), so create payloads that omit them keep working, and an explicit `null` is rejected. A create that omits `priceBasis` gets `gross` regardless of `displayGross`, it is no longer derived from the display mode: send `'net'` explicitly for net-display groups whose net prices should stay fixed. Accordingly, `CustomerGroupEntity::$priceBasis`, `getPriceBasis()` and `setPriceBasis()` are narrowed to non-nullable `string`.

## Rule container `__wakeup()` hooks are no longer called

`Shopware\Core\Framework\Rule\Container\Container::__unserialize()` no longer calls subclass `__wakeup()` hooks.
Move custom rule container initialization from `__wakeup()` into `__unserialize(array $data): void` and call `parent::__unserialize($data)` before running it.
Remove the old `__wakeup()` implementation to avoid duplicate initialization when supporting earlier Shopware versions that provide the compatibility call.

## Rule conditions with a float constraint require numbers

Acceptance of numeric strings in fields validated by `RuleConstraints::float()` was removed.
When creating or updating affected rule conditions, pass an integer or float in PHP and a JSON number in API requests.

## Invalid price definition exceptions

`PriceDefinitionFieldSerializer` now throws `DataAbstractionLayerException` for invalid price-definition types instead of the removed `InvalidPriceFieldTypeException`. Update exception catches and use `DataAbstractionLayerException::invalidPriceFieldType()` to construct this error. Its error code, status, and message remain unchanged.

## Import CSV reader exception for invalid resources

`CsvReader::read()` throws `ImportExportException` with the error code `CONTENT__IMPORT_EXPORT__INVALID_RESOURCE` instead of `\InvalidArgumentException` when the given argument is not a resource.
Update exception catches accordingly.

## `ReverseProxyCompilerPass` removed

`Shopware\Core\Framework\Adapter\Cache\ReverseProxy\ReverseProxyCompilerPass` was removed without replacement. Remove any manual registration of the compiler pass, and do not rely on reverse proxy services being absent from the container when the reverse proxy is disabled.
## Removal of legacy `ConfigurationService` getters

The `getConfiguration()` and `getResolvedConfiguration()` methods of `Shopware\Core\System\SystemConfig\Service\ConfigurationService` have been removed.
Replace calls with `getSystemConfigDefinition()` and `getResolvedSystemConfigDefinition()`, respectively.

## `Feature` is final

`Shopware\Core\Framework\Feature` is `final` and cannot be extended. It is a static utility class, call its methods directly instead of subclassing it.

## `AbstractCartPersister::exists()` is abstract

`Shopware\Core\Checkout\Cart\AbstractCartPersister::exists()` was introduced in 6.7.15.0 with a default implementation that delegated to the decorated persister. It is abstract now, so every cart persister declares it itself:

```php
public function exists(string $token, SalesChannelContext $context): bool
{
    return $this->getDecorated()->exists($token, $context);
}
```

Answer it from the storage a persister that does not decorate another one owns. Placing an order rejects a cart token that `exists()` reports as gone, so a persister that always answers `true` reintroduces duplicate orders on overlapping checkout submits.

## `AbstractCartLoadRoute::load()` takes the cart

`Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartLoadRoute::load()` takes the cart to respond with as an optional third parameter. Call sites are unaffected, but decorations had to add the parameter to their own `load()` declaration and forward it, otherwise the declaration is no longer compatible:

```php
public function load(Request $request, SalesChannelContext $context, ?Cart $cart = null): CartResponse
{
    return $this->getDecorated()->load($request, $context, $cart);
}
```

A decoration that drops the parameter still works but gives up the optimization behind it, because the route then reads and calculates a cart the request already holds. Pass a cart wherever you have one: in a controller, type a `Cart` argument and the `CartValueResolver` provides the cart of the current request, elsewhere read it from `CartService::getCart()`.

## `DocumentRoute::resolveRequest()` is private

`Shopware\Core\Checkout\Document\SalesChannel\DocumentRoute::resolveRequest()` is private, it only served the file type negotiation of the route itself. Download documents through `DocumentRoute::download()` or `/store-api/document/download/{documentId}/{deepLinkCode}`, which negotiate the file type from the `fileType` parameter or the `Accept` header.

## XML configuration is no longer supported

Symfony 8 removes support for XML configuration, and loading it for Shopware bundles, plugins, and the project-level `config/` directory of an installation is removed with Shopware 6.8. This affects service definitions (`Resources/config/services.xml`, `services_test.xml`, `config/services.xml`), route definitions (`Resources/config/routes*.xml` and XML files below a `routes/` config directory), and package configuration (`packages/**/*.xml`). Plugins that still ship such files are no longer loaded correctly and fail with an exception; XML files in the project `config/` directory are silently no longer loaded. Shopware-specific XML formats such as `config.xml`, `custom-fields.xml`, or app manifests are not affected.

Migrate service definitions to PHP format. The service ids, arguments, and tags stay exactly the same, only the notation changes:

Before (`src/Resources/config/services.xml`):

```xml
<container xmlns="http://symfony.com/schema/dic/services">
    <services>
        <service id="Swag\Example\Service\MyService">
            <argument type="service" id="Doctrine\DBAL\Connection"/>
            <tag name="kernel.event_subscriber"/>
        </service>
    </services>
</container>
```

After (`src/Resources/config/services.php`):

```php
<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Swag\Example\Service\MyService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->services()
        ->set(MyService::class)
        ->args([service(Connection::class)])
        ->tag('kernel.event_subscriber');
};
```

Migrate route definitions the same way, using the `RoutingConfigurator`.

Before (`src/Resources/config/routes.xml`):

```xml
<routes xmlns="http://symfony.com/schema/routing">
    <import resource="../../Storefront/Controller/**/*Controller.php" type="attribute" />
</routes>
```

After (`src/Resources/config/routes.php`):

```php
<?php declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->import('../../Storefront/Controller/**/*Controller.php', 'attribute');
};
```

XML package configuration below `Resources/config/packages/` can be migrated to YAML or PHP. YAML configuration (`services.yaml`, `routes.yaml`, package YAML files) remains supported.

## `EntityRepository` no longer has the lazy ghost methods of Symfony

`EntityRepository` no longer used `Symfony\Component\VarExporter\LazyGhostTrait`, because Symfony 8 removed the trait.
The methods `createLazyGhost()`, `initializeLazyObject()`, `isLazyObjectInitialized()` and `resetLazyObject()` of `EntityRepository` were removed.
Create a lazy repository with the native lazy objects of PHP:

```php
// Before
$repository = EntityRepository::createLazyGhost($initializer);
$initialized = $repository->isLazyObjectInitialized();
$repository->initializeLazyObject();
$repository->resetLazyObject();

// After
$reflection = new \ReflectionClass(EntityRepository::class);
$repository = $reflection->newLazyGhost($initializer);
$initialized = !$reflection->isUninitializedLazyObject($repository);
$reflection->initializeLazyObject($repository);
$reflection->resetAsLazyGhost($repository, $initializer);
```

Note that `ReflectionClass::isUninitializedLazyObject()` returns the inverse of `isLazyObjectInitialized()`, and `ReflectionClass::resetAsLazyGhost()` requires `$initializer` again and returns `void` instead of `bool`.

## `ThumbnailService::updateThumbnails()` received a new optional `$force` parameter

`Shopware\Core\Content\Media\Thumbnail\ThumbnailService::updateThumbnails()` received a new optional parameter `bool $force = false` that regenerates thumbnails for all configured sizes even when a thumbnail already exists. Call sites are not affected. Classes overriding this method had to add the parameter to keep a compatible signature:

Before:

```php
public function updateThumbnails(MediaEntity $media, Context $context, bool $strict): int
```

After:

```php
public function updateThumbnails(MediaEntity $media, Context $context, bool $strict, bool $force = false): int
```

## Landing page slot config must not be null

`LandingPageEntity::setSlotConfig()` and `LandingPageTranslationEntity::setSlotConfig()` no longer accept `null` for their `$slotConfig` argument. Pass the slot configuration array when writing a landing page or its translation.

## `EntitySearchResult`, `ProductListingResult` and `ProductReviewResult` no longer expose a collection API

`EntitySearchResult` no longer extends `EntityCollection`. It remained a supported result wrapper and a `Struct`, so extensions, states, and JSON serialization kept working. `ProductListingResult` and `ProductReviewResult` still extend `EntitySearchResult`, so they lost the collection API together with it.

Previously, a result had two mutable entity lists: the collection inherited from `EntityCollection` and its typed `entities` collection. Collection helpers could operate on a different list from `getEntities()`, so the two lists could drift apart and callers could observe different entities depending on the method they used. The result wrapper is now separate from its one authoritative `entities` collection.

Changes affecting all three classes:

- Collection methods (`first`, `last`, `filter`, `getElements`, `slice`, `map`, `getIds`, `merge`, `sortBy`, …) were removed from the results. Call them on `$result->getEntities()`; the `entities` property remained available in PHP and Twig as the single collection of result entities.
- The results are no longer iterable or countable: use `foreach ($result->getEntities() as $entity)` instead of `foreach ($result as $entity)`, and `$result->getEntities()->count()` (or `getTotal()` for the overall match count) instead of `count($result)` or `$result->count()`.
- Twig: iterate `searchResult.entities` instead of `searchResult`, and read `searchResult.entities` instead of `searchResult.elements`.
- A parameter or return type declared as `EntityCollection` no longer matches a result — narrow it to `EntitySearchResult`. A type declared as `EntitySearchResult` still matches a `ProductListingResult` or a `ProductReviewResult`.

`EntitySearchResult`:

- The wrapper is immutable: `$entity`, `$total`, `$entities`, `$page`, `$limit`, `$criteria`, `$context`, and `$aggregations` are `readonly`; the setters `setPage()`, `setLimit()`, `setEntity()`, and `setCustomFields()` were removed.
- The entity name remains available through `$entity` and `getEntity()`. `setEntity()` was removed; construct the result with the correct entity name instead.
- The protected `createNew()` method was removed together with the collection methods that called it. Subclass overrides of it are no longer called.

`ProductListingResult`:

- `fromSearchResult()` was removed. Build the result with `ProductListingResult::createFrom($searchResult)` and the setters.
- The listing state (`$sorting`, `$currentFilters`, `$availableSortings`, `$streamId`) stayed mutable: listing processors (`AbstractListingProcessor`) modify the result after construction by design, so `addCurrentFilter()`, `setSorting()`, `setAvailableSortings()`, and `setStreamId()` remained available.
- `setPage()` and `setLimit()` were removed with the parent. A result reports the page and limit of the criteria that was searched, so page the criteria in `AbstractListingProcessor::prepare()` instead:

```php
$criteria->setOffset(($page - 1) * $limit);
$criteria->setLimit($limit);
```

`ProductReviewResult`:

- Convert from a base search result with `ProductReviewResult::fromSearchResult(...)`.
- The setters (`setMatrix()`, `setProductId()`, `setCustomerReview()`, `setTotalReviewsInCurrentLanguage()`, `setParentId()`) were removed. Pass the values to `fromSearchResult()` instead.

## Scheduled task execution moved to `ScheduledTaskExecutor`

The execution orchestration of `Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler::__invoke()` (loading the task, marking it running or failed, and rescheduling it) was moved into the new `Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskExecutor` service.
The inline fallback logic in `__invoke()` was removed; the handler now always delegates to a `ScheduledTaskExecutor`.

The executor is injected into every scheduled task handler tagged as `messenger.message_handler` via the `ScheduledTaskExecutorCompilerPass`, so handlers registered through the container — the standard way plugins register them — require no changes.

If you instantiate a `ScheduledTaskHandler` manually (for example in tests), set the executor explicitly:

```php
$handler = new MyScheduledTaskHandler($scheduledTaskRepository, $logger);
$handler->setScheduledTaskExecutor(new ScheduledTaskExecutor($scheduledTaskRepository, $logger, $clock));
$handler($task);
```

The protected `markTaskRunning()`, `markTaskFailed()`, and `rescheduleTask()` hooks were **removed**. The executor now owns the status transitions and rescheduling, so overriding these hooks no longer has any effect.

If you previously overrode `rescheduleTask()` to compute a custom next execution time, implement the `Shopware\Core\Framework\MessageQueue\ScheduledTask\DynamicallyScheduledTaskHandler` interface instead. The executor asks the handler for the next execution time and persists it for you — the handler only answers the "when", not the "how":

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
## Removal of `shopware.cache.cache_compression` and `shopware.cache.cache_compression_method` config options

The deprecated `shopware.cache.cache_compression` and `shopware.cache.cache_compression_method` configuration options were removed. Please use the new `shopware.cache.compress` and `shopware.cache.compression_method` options instead.

### Before

```yaml
shopware:
    cache:
        cache_compression: true
        cache_compression_method: 'gzip'
```

### After

```yaml
shopware:
    cache:
        compress: true
        compression_method: 'gzip'
```

## Removed unused Composer dependencies

Shopware no longer requires the following Composer packages:

- `doctrine/inflector`
- `symfony/monolog-bridge`
- `symfony/proxy-manager-bridge`

If your extension uses classes from one of these packages, declare the package explicitly in your extension's `composer.json`.

## Removed stored `mail_template_type.template_data`

The deprecated `template_data` column on `mail_template_type` was removed.
Do not read or write stored template data on mail template types anymore.

Use explicit `templateData` in the mail preview and send APIs, or generated data from the simulate endpoint, instead.
The mail API request payloads `templateData` and `mailTemplateData` are still supported and are not part of this removal.

## Number range value generator interface removed

`Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface` was removed.
Use `Shopware\Core\System\NumberRange\ValueGenerator\AbstractNumberRangeValueGenerator` instead.

If your extension implemented the old interface, update the service to extend `AbstractNumberRangeValueGenerator`.
Implement `getValue()` for actual number allocation and `previewPatternByNumberRangeId()` for persisted number-range previews.

If your extension decorates the number range value generator, decorate `AbstractNumberRangeValueGenerator`, implement `getDecorated()`, and forward `getValue()` and `previewPatternByNumberRangeId()` to the decorated service where appropriate.

The type-based `previewPattern()` method is removed.
Replace calls to `previewPattern($type, ...)` with `previewPatternByNumberRangeId($numberRangeId, ...)` when previewing or editing an existing number range.

## Changed behaviour of default fields in EntityDefinition

From now on, the defined fields of an EntityDefinition are applied after the default fields.
This makes it possible to properly overwrite the current default fields `createdAt` and `updatedAt`.
Check your EntityDefinitions if your entities still behave like intended. (Only applicable if you manually add `CreatedAtField` and/or `UpdatedAtField`)

## `CreatedByField` and `UpdatedByField` default write scopes changed

The default write scopes of `Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedByField` and `Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedByField` now include `Context::CRUD_API_SCOPE` in addition to `Context::SYSTEM_SCOPE`.

If you rely on the previous system-only behavior, pass the desired scopes explicitly when instantiating the field, for example:

```php
new CreatedByField([Context::SYSTEM_SCOPE]);
new UpdatedByField([Context::SYSTEM_SCOPE]);
```

## Multiple payment finalize calls allowed

Multiple calls to the `/payment-finalize` endpoint using the same payment token are now allowed.
If the token has already been consumed, the user is redirected to the finish page without triggering a PaymentException.
To support this behavior, a new `consumed` flag has been added to the payment token struct, which indicates if the token has already been processed.
Since tokens are no longer deleted after use, a new scheduled task runs daily to remove all expired tokens and keep the system clean.

## Automatic promotions are no longer removable

Automatic promotions without a code are no longer removable as it adds more confusion as to how one gets it back than it helps.
The blocked-promotion handling in `\Shopware\Core\Checkout\Promotion\Cart\Extension\CartExtension` has been removed.

### Admin API and Administration

The route `POST /api/_action/order/{orderId}/toggleAutomaticPromotions` was removed.
Use `POST /api/_action/order/{orderId}/applyAutomaticPromotions`, available since 6.7.1.0; it takes no body and responds with `{ errors }` instead of a cart.
The JS method `orderService.toggleAutomaticPromotions(orderId, versionId, skipAutomaticPromotions)` was removed in favor of `orderService.applyAutomaticPromotions(orderId, versionId)`.

On the order detail page, `sw-order-promotion-field` no longer has a switch to disable automatic promotions.
Its block `sw_order_promotion_field_switch` renders a button that calls `applyAutomaticPromotions()`.
These members of `sw-order-promotion-field` were removed without replacement:

- computed `automaticPromotions`, `hasAutomaticPromotions`, `changesetGenerator` and `hasOrderUnsavedChanges`
- the watchers `disabledAutoPromotions` and `automaticPromotions`; nothing reads the data `disabledAutoPromotions` anymore
- methods `createdComponent()`, `handleUnsavedOrderChangesResponse()` and `getLineItemByPromotionCode()`
- methods `deleteAutomaticPromotions()` and `toggleAutomaticPromotions(state)`; use `applyAutomaticPromotions()`
- method `emitLoadingChange(state)`; use `Shopware.Store.get('swOrderDetail').setLoading(['recalculation', state])`

`toggleAutomaticPromotions()` of `sw-order-create-details` belongs to creating an order and stays.

## Removal of `PromotionCartInformationTrait` helper methods

The helper methods `\Shopware\Core\Checkout\Promotion\Cart\PromotionCartInformationTrait::{addPromotionNotFoundError,addPromotionNotEligibleError}` and `addPromotionNotEligibleError()` are removed, replace any calls in classes that use this trait with `$cart->addErrors()`:

```php
// Before
$this->addPromotionNotFoundError($code, $cart);
$this->addPromotionNotEligibleError($name, $cart);

// After
$cart->addErrors(new \Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotFoundError($code));
$cart->addErrors(new \Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotEligibleError($name));
```

## Removal of `PromotionItemBuilder::buildPlaceholderItem()`

`\Shopware\Core\Checkout\Promotion\Cart\PromotionItemBuilder::buildPlaceholderItem()` was removed.
Create the promotion placeholder line item through the `LineItemFactoryRegistry` with the `promotion` type, or call `PromotionLineItemFactory::create()` directly:

```php
// Before
$lineItem = $promotionItemBuilder->buildPlaceholderItem($code);

// After
$lineItem = $lineItemFactoryRegistry->create([
    'type' => LineItem::PROMOTION_LINE_ITEM_TYPE,
    'referencedId' => $code,
], $salesChannelContext);
```

## Removal of the `$hash` parameter of the customer recovery hash exceptions

The submitted recovery token is a secret and is no longer part of the exception message or parameters, so the `$hash` parameter of these methods is removed:

```
\Shopware\Core\Checkout\Customer\CustomerException::customerNotFoundByHash()
\Shopware\Core\Checkout\Customer\CustomerException::customerRecoveryHashExpired()
\Shopware\Core\Checkout\Customer\Exception\CustomerNotFoundByHashException::__construct()
\Shopware\Core\Checkout\Customer\Exception\CustomerRecoveryHashExpiredException::__construct()
```

```php
// Before:
throw CustomerException::customerNotFoundByHash($hash);
throw new CustomerRecoveryHashExpiredException($hash);
```

```php
// After:
throw CustomerException::customerNotFoundByHash();
throw new CustomerRecoveryHashExpiredException();
```

Catching the exceptions, their error codes and their HTTP status codes are unchanged.

## Removal of `$options` parameter in custom validator's constraints

The `$options` of all Shopware's custom validator constraint are removed, if you use one of them, please use named argument instead

```php
// Before:
new CustomerEmailUnique(['salesChannelContext' => $context])
```
to

```php
new CustomerEmailUnique(salesChannelContext: $context)
```

Affected constraints are:

```
\Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerEmailUnique
\Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerPasswordMatches
\Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerVatIdentification
\Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerZipCode
\Shopware\Core\Framework\DataAbstractionLayer\Validation\EntityExists
\Shopware\Core\Framework\DataAbstractionLayer\Validation\EntityNotExists
```

## Removal of `StoreApiRouteCacheKeyEvent` and `StoreApiRouteCacheTagsEvent` and all it's child classes

With the removal of the separate Store-API caching layer with Shopware 6.7, those events where not used and emitted anymore, therefore we are removing them now without any replacement.

The concrete events being removed:
- `\Shopware\Core\Framework\Adapter\Cache\StoreApiRouteCacheKeyEvent`
- `\Shopware\Core\Framework\Adapter\Cache\StoreApiRouteCacheTagsEvent`
- `\Shopware\Core\Content\Category\Event\CategoryRouteCacheKeyEvent`
- `\Shopware\Core\Content\Category\Event\CategoryRouteCacheTagsEvent`
- `\Shopware\Core\System\Country\Event\CountryRouteCacheKeyEvent`
- `\Shopware\Core\System\Country\Event\CountryRouteCacheTagsEvent`
- `\Shopware\Core\System\Country\Event\CountryStateRouteCacheKeyEvent`
- `\Shopware\Core\System\Country\Event\CountryStateRouteCacheTagsEvent`
- `\Shopware\Core\Content\Product\Events\CrossSellingRouteCacheKeyEvent`
- `\Shopware\Core\Content\Product\Events\CrossSellingRouteCacheTagsEvent`
- `\Shopware\Core\System\Currency\Event\CurrencyRouteCacheKeyEvent`
- `\Shopware\Core\System\Currency\Event\CurrencyRouteCacheTagsEvent`
- `\Shopware\Core\Content\LandingPage\Event\LandingPageRouteCacheKeyEvent`
- `\Shopware\Core\Content\LandingPage\Event\LandingPageRouteCacheTagsEvent`
- `\Shopware\Core\System\Language\Event\LanguageRouteCacheKeyEvent`
- `\Shopware\Core\System\Language\Event\LanguageRouteCacheTagsEvent`
- `\Shopware\Core\Content\Category\Event\NavigationRouteCacheKeyEvent`
- `\Shopware\Core\Content\Category\Event\NavigationRouteCacheTagsEvent`
- `\Shopware\Core\Checkout\Payment\Event\PaymentMethodRouteCacheKeyEvent`
- `\Shopware\Core\Checkout\Payment\Event\PaymentMethodRouteCacheTagsEvent`
- `\Shopware\Core\Content\Product\Events\ProductDetailRouteCacheKeyEvent`
- `\Shopware\Core\Content\Product\Events\ProductDetailRouteCacheTagsEvent`
- `\Shopware\Core\Content\Product\Events\ProductListingRouteCacheKeyEvent`
- `\Shopware\Core\Content\Product\Events\ProductListingRouteCacheTagsEvent`
- `\Shopware\Core\Content\Product\Events\ProductSearchRouteCacheKeyEvent`
- `\Shopware\Core\Content\Product\Events\ProductSearchRouteCacheTagsEvent`
- `\Shopware\Core\Content\Product\Events\ProductSuggestRouteCacheKeyEvent`
- `\Shopware\Core\Content\Product\Events\ProductSuggestRouteCacheTagsEvent`
- `\Shopware\Core\System\Salutation\Event\SalutationRouteCacheKeyEvent`
- `\Shopware\Core\System\Salutation\Event\SalutationRouteCacheTagsEvent`
- `\Shopware\Commercial\AISearch\ImageUploadSearch\Event\SearchTerm\SearchTermRouteCacheKeyEvent`
- `\Shopware\Commercial\AISearch\ImageUploadSearch\Event\SearchTerm\SearchTermRouteCacheTagsEvent`
- `\Shopware\Commercial\AISearch\NaturalLanguageSearch\Event\SearchTerm\SearchTermRouteCacheKeyEvent`
- `\Shopware\Commercial\AISearch\NaturalLanguageSearch\Event\SearchTerm\SearchTermRouteCacheTagsEvent`
- `\Shopware\Core\Checkout\Shipping\Event\ShippingMethodRouteCacheKeyEvent`
- `\Shopware\Core\Checkout\Shipping\Event\ShippingMethodRouteCacheTagsEvent`
- `\Shopware\Core\Content\Sitemap\Event\SitemapRouteCacheKeyEvent`
- `\Shopware\Core\Content\Sitemap\Event\SitemapRouteCacheTagsEvent`

## Theme Configuration Changes

As part of optimizing theme configuration loading, several changes are being made to the theme system:

* The `\Shopware\Storefront\Theme\CachedResolvedConfigLoader` has been removed. This class was previously used to cache theme configurations but has been replaced by a more efficient database-based solution using the new `theme_runtime_config` table.
* The `\Shopware\Storefront\Theme\Exception\ThemeAssignmentException` has been removed. Instead, use `\Shopware\Storefront\Theme\Exception\ThemeException::themeAssignmentException` for handling theme assignment errors.
* The `\Shopware\Storefront\Theme\ThemeLifecycleService` is now marked as final and cannot be extended. Additionally, its `refreshTheme` method now accepts an optional `$configurationCollection` parameter.

## `filterByActiveRules` in Payment- and ShippingMethodCollection removed

The `filterByActiveRules` methods in `Shopware\Core\Checkout\Payment\PaymentMethodCollection` and `Shopware\Core\Checkout\Shipping\ShippingMethodCollection` were removed.
Use the new `Shopware\Core\Framework\Rule\RuleIdMatcher` instead.
It allows filtering of `RuleIdAware` objects in either arrays or collections.

## Added `primaryOrderDelivery` and `primaryOrderTransaction`

Currently, there are multiple order deliveries and multiple order transactions per order.
If only one, the "primary", order delivery and order transaction is displayed and used in the administration.
There is now an easy way to make use of this by using the `primaryOrderDelivery` and `primaryOrderTransaction` properties.
All existing orders will be updated with a migration so that they also have the primary values.
From now on, the `OrderTransactionStatusRule::match` will always use the `primaryOrderTransaction` instead of the most recently successful transaction.
Starting with 6.8, integrations and API users that write orders through the Admin API, Sync API, or DAL must set `primaryOrderDeliveryId` and `primaryOrderTransactionId` when they write deliveries or transactions.
Otherwise, the delivery address, delivery state, or payment state will be missing for those orders in the Administration.

### Use `primaryOrderDelivery`

Get the first order delivery with `order.primaryOrderDelivery` so you should replace methods like `order.deliveries.first()` or `order.deliveries[0]`

### Use `primaryOrderTransaction`

Get the latest order transaction with `order.primaryOrderTransaction` so you should replace methods like `order.transactions.last()` or `order.transactions[length - 1]`.

### The order detail renders every shipment

The Administration's order detail no longer treats every delivery besides the primary one as a shipping discount.
A delivery with negative shipping costs is a discount, every other delivery is a shipment, which matches how `Shopware\Core\Checkout\Cart\Order\RecalculationService` already tells the two apart.
The general tab shows one shipping cost row per shipment and the details tab one delivery card per shipment, sorted by delivery `position` like the storefront, mails and documents.
The order overview, the order list and the bulk edit keep showing and changing the primary delivery.
The state history leaves out shipping discounts and names the shipment of each delivery state change.
Each of its rows shows the state of every shipment that existed by then; a shipment created after the first state change of the order gets a row of its own when it was created.

Overrides of the Twig blocks inside `sw_order_detail_details_shipping` of `sw-order-detail-details` run once per shipment and must use the loop variable `shipment` instead of the `delivery` computed, which still points at the primary delivery.
App component sections at the `sw-order-details-state-delivery` positions are rendered in every shipment card as well.
Overrides of the `sw_order_state_history_modal_content_columns_delivery_state` block of `sw-order-state-history-modal` replace that list of shipment states; each row carries it in `shipmentStates`, which holds `undefined` for a shipment that did not exist yet.
A row's `delivery` holds the state of the first shipment.

## Fixed `ListField` overwrites during entity clone

`VersionManager::cloneEntity()` previously merged `CloneBehavior` overwrites with `array_replace_recursive`, which index-merges array values.
For entity fields declared as `ListField` (including `ListField` properties nested inside a `JsonField`), this produced incorrect results: an overwrite like `['value2']` against `['value1', 'value2', 'value3']` yielded `['value2', 'value2', 'value3']` instead of replacing the list.
Overwrites are now applied with a field-aware merge that fully replaces `ListField` values and recurses through nested property mappings.
Behaviour for all other field types is unchanged.

## Removal of helper methods in `\Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper`

Following helper methods have been removed from the `EntityDefinitionQueryHelper`:
- \Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper::columnExists
- \Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper::columnIsNullable
- \Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper::tableExists

## Behavior change in migration helper traits for missing tables

`\Shopware\Core\Framework\Migration\ColumnExistsTrait::columnExists` no longer throws a `\Doctrine\DBAL\Exception\TableNotFoundException` when the given table does not exist — it returns `false` instead.
`\Shopware\Core\Framework\Migration\AddColumnTrait::addColumn` still throws a `\Doctrine\DBAL\Exception\TableNotFoundException` for missing tables (from the executed `ALTER TABLE` statement).

## Cache improvements

### Selected Store API routes now use the HTTP cache

Cacheable GET Store API routes now participate in Shopware's regular HTTP cache and use the same cache policies and `sw-cache-hash` variations as the Storefront.
This applies to routes marked with the `_httpCache` route attribute, including product, category, navigation, CMS, country, currency, language, salutation, and SEO data routes.
The change improves response times for headless storefronts while reusing the Storefront's configurable HTTP cache infrastructure instead of reintroducing a separate Store API caching layer.

This is separate from the old Store API route cache that was removed in 6.7.
The removed configuration listed under [Removed Store-API Route caching configuration](#removed-store-api-route-caching-configuration) still has no replacement; selected Store API responses are now cached by the standard HTTP cache instead.

If an extension adds context-dependent data to a cacheable Store API response, ensure every relevant variation is represented in the HTTP cache key or prevent the response from being cached.
In particular, review data that depends on the current customer, cart, permissions, custom rules, system configuration, or external state.
Custom Store API routes are only cached when they explicitly opt in through the `_httpCache` route attribute.

### Only rules relevant for product prices are considered in the `sw-cache-hash`

In the default Shopware setup the `sw-cache-hash` cookie will only contain rule ids which are used to alter product prices, in contrast to previous all active rules, which might only be used for a promotion.

If the Storefront content changes depending on a rule, the corresponding rule ids should be added using the extension `Shopware\Core\Framework\Adapter\Cache\Http\Extension\ResolveCacheRelevantRuleIdsExtension`.
In the extension it is either possible to add specific rule ids directly or add them to the `ResolveCacheRelevantRuleIdsExtension::ruleAreas` array directly, i.e.

```php
class ResolveRuleIds implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            ResolveCacheRelevantRuleIdsExtension::NAME . '.pre' => 'onResolveRuleAreas',
        ];
    }

    public function onResolveRuleAreas(ResolveCacheRelevantRuleIdsExtension $extension): void
    {
        $extension->ruleAreas[] = RuleExtension::MY_CUSTOM_RULE_AREA;
    }
}
```

If some custom entity has a relation to a rule, which might alter the storefront, you should add them to either an existing area, or your own are using the DAL flag `Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RuleAreas` on the rule association.

### Removed unused `RuleAreas` constants

The constants `Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RuleAreas::{CATEGORY_AREA,LANDING_PAGE_AREA}` are not used anymore and will therefore be removed

### Removed `sw-states` and `sw-currency` cache cookie handling

The `sw-states` and `sw-currency` cache cookie handling is removed, which means by default the HTTP-Cache is also active for logged in customers or when the cart is filled.
Due to the rework of the contained rules in the cache hash (see above), this becomes efficiently possible.
The complete caching behaviour is now controlled by the `sw-cache-hash` cookie.

You should rework your extensions to also work with enabled cache for logged in customers and when the cart is filled.
To modify the default behaviour there are several extension points you can hook into, for a detailed explanation please take a look at the [caching docs](https://developer.shopware.com/docs/guides/plugins/plugins/framework/caching/#manipulating-the-cache-key).

The following classes and constants were removed as they are no longer used:
  * `\Shopware\Core\Framework\Adapter\Cache\Http\CacheStateValidator`
  * `\Shopware\Core\Framework\Adapter\Cache\CacheStateSubscriber`
  * `\Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator::SYSTEM_STATE_COOKIE`
  * `\Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator::INVALIDATION_STATES_HEADER`
  * `\Shopware\Core\Framework\Adapter\Cache\Http\HttpCacheKeyGenerator::CURRENCY_COOKIE`
  * `\Shopware\Core\Framework\Adapter\Cache\CacheStateSubscriber::STATE_LOGGED_IN`
  * `\Shopware\Core\Framework\Adapter\Cache\CacheStateSubscriber::STATE_CART_FILLED`

Additionally, the following configuration was removed:
* `shopware.cache.invalidation.http_cache`

## Changed URL generation of `MediaUrlGenerator` to properly encode the file path to produce valid URLs

For example media files with spaces in their name now should be properly URL-encoded with `%20` by default, without doing URL-encoding only with the return value of the `MediaUrlGenerator`.
Make sure to remove extra URL-encoding (e.g. usage of twig filter `encodeUrl`) on media entities to not accidentally double encode the URLs.
The twig filter `encodeMediaUrl` in `Storefront/Framework/Twig/Extension/UrlEncodingTwigFilter.php` will now return the URL in its already encoded form and is basically the same as `$media->getUrl()` with some extra checks.

## Removal of properties in `ResolveRemoteThumbnailUrlExtension`

The properties `$mediaPath` and `$mediaUpdatedAt` from `Shopware\Core\Content\Media\Extension\ResolveRemoteThumbnailUrlExtension` were removed.
Set the values directly into the `mediaEntity` property.

## Improved fetching of language information for SalesChannelContext

The `\Shopware\Core\System\SalesChannel\Context\BaseSalesChannelContextFactory` now uses the language repository directly to fetch language information.
As a consequence the query with the title `base-context-factory::sales-channel` no longer adds the `languages` association,
which means the `salesChannel` property of the `BaseSalesChannelContext` no longer contains the current language object.

## Removal of `permisionsLocked` property of `SalesChannelContext`

The `permisionsLocked` property of the `SalesChannelContext` was removed.
Use `permissionsLocked` property or `SalesChannelContext::isPermissionsLocked()` instead.

## `Request::get()` removal and request parameter migration

Symfony removed `Request::get()`, which previously searched route attributes, query parameters, and submitted form data. Read from the known source instead:

```php
$request->attributes->get('productId'); // Route placeholder or custom attribute
$request->query->get('search');          // Query parameter
$request->request->get('search');        // Submitted form data
```

For array-valued query or form parameters, use `$request->query->all('ids')` or `$request->request->all('ids')` instead. The corresponding `get('ids')` calls reject arrays.

If an action intentionally accepts the same input from either the query string or submitted form data, use `Shopware\Core\Framework\Adapter\Request\RequestParamHelper::get($request, 'search')`. The helper checks the query bag first, then the form data bag (`$request->request`), preserves array values, and returns the supplied default if neither contains the key.

In 6.8, `RequestParamHelper::get()` no longer checks request attributes. Previously an attribute with the same name took precedence over both input bags. Read route placeholders and custom attributes with `$request->attributes->get()`; if code sets an attribute to override a client-supplied parameter, update the appropriate input bag instead.

## Removal of `ZugferdDocument::getPrice()`

The method `\Shopware\Core\Checkout\Document\Zugferd\ZugferdDocument::getPrice()` was removed, replace calls to `ZugferdDocument::getPrice()` with `ZugferdDocument::getPriceWithFallback()`.

## Removal of the intra-community delivery helpers in `AbstractDocumentRenderer`

`Shopware\Core\Checkout\Document\Renderer\AbstractDocumentRenderer::isAllowIntraCommunityDelivery()` and `isValidVat()` were removed.
Inject `Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver` and call `isIntraCommunityDelivery($order)` instead.
It replaces both checks and only returns `true` for tax-free orders (`order.price.taxStatus` is `tax-free`).
The renderer still reads the `displayAdditionalNoteDelivery` document config itself and passes the result to the templates as `intraCommunityDelivery`.
Orders whose products are all digital and whose cart was decided by the billing address are no intra-community delivery: call `isReverseCharge($order)` for those and pass the result to the templates as `reverseCharge`.

## Removed `TaskScheduler::getNextExecutionTime()`

The `\Shopware\Core\Framework\MessageQueue\ScheduledTask\Scheduler\TaskScheduler::getNextExecutionTime()` method was not used anymore and was removed.

## OpenAPI builders are internal

The classes `OpenApiSchemaBuilder`, `OpenApiPathBuilder` and `OpenApiDefinitionSchemaBuilder` in `Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi` are internal, and `DeactivateValidationAnalysis` was removed without replacement.
Do not call, extend or decorate the builders.
Contribute API schema through the bundle schema JSON files under `Resources/Schema/`, which did not change.

## SnippetValidator becomes internal

The class `Shopware\Core\System\Snippet\SnippetValidator` is now marked as internal and is supposed to be used for internal purposes only.
Use on own risk as it may change without prior notice.

## CheapestPriceContainer became final

`Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer` became final and remains public for direct use.
Do not subclass it: PHP serialization stores the concrete class name in `product.cheapest_price`, so a persisted plugin subclass cannot be restored as a usable container after its class is removed.
Plugins with persisted subclasses must stop writing them and regenerate affected cheapest-price data with the standard product indexer while those classes are still available, before removing them.

## Persistent search configuration cache removed

`CachedSearchConfigLoader` was deprecated and is removed in 6.8.
Its service registration was removed; move existing service references and decorators to `SearchConfigLoader`.
Inject `Shopware\Core\Framework\DataAbstractionLayer\Search\SearchConfigLoader` instead; its service memoizes configuration per language fallback chain and resets between requests and worker messages.
Custom cache invalidation for the removed persistent search configuration cache is no longer necessary.

## Removal of default value for `serializer` parameter in `#[Serialized]`field attribute

The default value for the `serializer` parameter in the `#[Serialized]` field attribute was removed.
You need to explicitly set the serializer to use for your field.
Additionally, the `SerializedField` class is now internal, as you should not use it directly in classic `EntityDefinitions`. It's only intended use case is in combination with the `#[Serialized]` attribute in attribute entities.

## Removal of `RegisterScheduledTaskMessage`

The class `\Shopware\Core\Framework\MessageQueue\ScheduledTask\MessageQueue\RegisterScheduledTaskMessage` and it's accompanying handler `\Shopware\Core\Framework\MessageQueue\ScheduledTask\MessageQueue\RegisterScheduledTaskHandler` were removed, as the message was no longer dispatched.
If you dispatched that message manually, you should call the `TaskScheduler::registerTask()` method directly instead.

## Removal of `EntityDefinition` constructor

The constructor of the `EntityDefinition` has been removed, therefore the call of child classes to it need to be removed as well, i.e:
```diff
 <?php declare(strict_types=1);

 namespace MyCustomEntity\Content\Entity;

 use Shopware\Core\Content\Media\MediaDefinition;
 use Shopware\Core\Content\Product\ProductDefinition;
 use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;

 class MyCustomEntity extends EntityDefinition
 {
     // snip

     public function __construct(private readonly array $meta = [])
     {
-        parent::__construct();
         // ...
     }

     // snip
 }
```

## Updated By Field is cleared on API updates

Now the `UpdatedBy` field will be cleared when an object is updated via the API.
This change ensures that the `UpdatedBy` field reflects the user who last modified the object through the API, rather than retaining the previous value.

## Remove FK delete exception handler

All foreign key checks are now handled directly by the DAL, therefore the following exception handler did not any effect anymore and are removed:
* `OrderExceptionHandler`
* `NewsletterExceptionHandler`
* `LanguageExceptionHandler`
* `SalesChannelExceptionHandler`
* `ThemeExceptionHandler`

This also means that the following exceptions are not thrown anymore and were removed as well:
* `LanguageOfOrderDeleteException`
* `LanguageOfNewsletterDeleteException`
* `LanguageForeignKeyDeleteException`
* `ThemeException::themeMediaStillInUse`
* `SalesChannelException::salesChannelDomainInUse`

## Removal of `CartBehavior` recalculation API

The `$isRecalculation` constructor parameter and `CartBehavior::isRecalculation()` were removed.
Use the applicable granular permission from `Shopware\Core\Checkout\CheckoutPermissions` when constructing `CartBehavior` instead.
Create new `CartBehavior` instances with the permissions from the `SalesChannelContext`.

## Removal of `NavigationRoute::buildName()`

The method `\Shopware\Core\Content\Category\SalesChannel\NavigationRoute::buildName()` was removed, navigation routes are now only tagged with `NavigationRoute::ALL`.

## Remove method Shopware\Core\Content\Seo\SalesChannel\SeoResolverData::get

The method `Shopware\Core\Content\Seo\SalesChannel\SeoResolverData::get` was removed as it's no longer used because it only returns the first entity found, which can lead to inconsistencies when multiple items share the same entity and identifier.
A new method `Shopware\Core\Content\Seo\SalesChannel\SeoResolverData::getAll` was introduced which returns all items with the given entity and identifier.
This change ensures that all relevant items are considered, preventing potential seoUrls loss or misrepresentation.
If you use the method `get` in your code, you have to use the `getAll` method instead.

Before

```php
$url = 'https://example.com/cross-selling/product-123';
// Only a single entity is retrieved
$entity = $data->get($definition, $url->getForeignKey());
$seoUrls = $entity->getSeoUrls();
$seoUrls->add($url);
```

After

```php
$url = 'https://example.com/cross-selling/product-123';
$entities = $data->getAll($definition, $url->getForeignKey());

// Now you have to loop through all entities to add the SEO URL
foreach ($entities as $entity) {
    $seoUrls = $entity->getSeoUrls();
    $seoUrls->add($url);
}
```

## Removed translation of import/export profile label

The translation of the import/export profile label has been removed.
Profiles are now identified and displayed only by their technical name.

Direct construction of `ImportExportProfileTranslationDefinition`, `ImportExportProfileTranslationEntity` and `ImportExportProfileTranslationCollection`, including empty collections, already throws when the `v6.8.0.0` feature flag is active. Remove these constructions and use the profile's technical name instead of translated labels.

- The `$label` property and the following methods in `Shopware\Core\Content\ImportExport\ImportExportProfileEntity` have been removed:
  - `getLabel()`
  - `setLabel()`
  - `getTranslations()`
  - `setTranslations()`
- The following classes have been removed:
  - `Shopware\Core\Content\ImportExport\ImportExportProfileTranslationCollection`
  - `Shopware\Core\Content\ImportExport\ImportExportProfileTranslationDefinition`
  - `Shopware\Core\Content\ImportExport\ImportExportProfileTranslationEntity`
- The `importExportProfileTranslations` association has been removed from `Shopware\Core\System\Language\LanguageDefinition`, and the following methods in `Shopware\Core\System\Language\LanguageEntity` have been removed:
  - `getImportExportProfileTranslations()`
  - `setImportExportProfileTranslations()`
- `createLog()` and `getConfig()` in `Shopware\Core\Content\ImportExport\Service\ImportExportService` now use `$technicalName` instead of `$label` when generating filenames.
- `generateFilename()` in `Shopware\Core\Content\ImportExport\Service\FileService` now uses `$technicalName` instead of `$label` as profile name.

## ApiClient confidential flag

* You must explicitly pass a boolean value to the `confidential` parameter  of `\Shopware\Core\Framework\Api\OAuth\Client\ApiClient`.
* You must pass the `confidential` parameter as the third parameter of the constructor.
* You must pass the `name` parameter as the fourth parameter of the constructor.

## OAuth concrete classes are internal

The following concrete OAuth classes are internal. Do not type-hint, instantiate, or extend them; rely on the corresponding League OAuth interface instead:

* `\Shopware\Core\Framework\Api\OAuth\AccessTokenRepository` → `\League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface`
* `\Shopware\Core\Framework\Api\OAuth\RefreshTokenRepository` → `\League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface`
* `\Shopware\Core\Framework\Api\OAuth\ScopeRepository` → `\League\OAuth2\Server\Repositories\ScopeRepositoryInterface`
* `\Shopware\Core\Framework\Api\OAuth\UserRepository` → `\League\OAuth2\Server\Repositories\UserRepositoryInterface`
* `\Shopware\Core\Framework\Api\OAuth\ClientRepository` → `\League\OAuth2\Server\Repositories\ClientRepositoryInterface`
* `\Shopware\Core\Framework\Api\OAuth\Client\ApiClient` → `\League\OAuth2\Server\Entities\ClientEntityInterface`
* `\Shopware\Core\Framework\Api\OAuth\AccessToken` → `\League\OAuth2\Server\Entities\AccessTokenEntityInterface`
* `\Shopware\Core\Framework\Api\OAuth\RefreshToken` → `\League\OAuth2\Server\Entities\RefreshTokenEntityInterface`
* `\Shopware\Core\Framework\Api\OAuth\User\User` → `\League\OAuth2\Server\Entities\UserEntityInterface`

## Removed unused `ImportExport` exceptions

The following unused exceptions were removed:
* `\Shopware\Core\Content\ImportExport\Exception\LogNotWritableException`
* `\Shopware\Core\Content\ImportExport\Exception\MappingException`

## Removed `RuleException::unsupportedCommandType()`

The factory method `\Shopware\Core\Content\Rule\RuleException::unsupportedCommandType()` was removed without replacement.
The data abstraction layer reports unsupported write commands with `\Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException::unsupportedCommandType()`.

## SystemConfigService: `$silent` parameter changed default value from `false` to `true`

`SystemConfigService::set()`, `setMultiple()`, and `delete()` changed the default value for the `$silent` parameter from `false` to `true`, meaning config writes **no longer invalidate the HTTP cache** (`system.config-{salesChannelId}` tag) by default. The internal config cache (`system-config`) is always cleared regardless.

If your code writes config values that require immediate cache invalidation (e.g. display settings, feature toggles read via `SystemConfigService::get()` in templates), pass `silent: false` explicitly:

```php
$this->systemConfigService->set('MyPlugin.config.showBanner', true, $salesChannelId, false);
```

Please pass `false` only when absolutely necessary, as it leads to invalidation of a huge number of HTTP pages and decreases overall system performance.

For plugin and app configuration fields rendered through `Resources/config/config.xml`, mark fields that affect cached storefront output with `cache-relevant="true"` so Administration saves continue to invalidate HTTP cache entries:

```xml
<input-field type="bool" cache-relevant="true">
    <name>showBanner</name>
</input-field>
```

## Removed SystemConfig exceptions

The following exceptions were removed:
* `\Shopware\Core\System\SystemConfig\Exception\InvalidDomainException`
* `\Shopware\Core\System\SystemConfig\Exception\InvalidKeyException`
* `\Shopware\Core\System\SystemConfig\Exception\InvalidSettingValueException`

Use the respective factory methods in `\Shopware\Core\System\SystemConfig\SystemConfigException` instead.

## Removal of SystemConfigService tracing methods

The methods `\Shopware\Core\System\SystemConfig\SystemConfigService::trace()` and `\Shopware\Core\System\SystemConfig\SystemConfigService::getTrace()` were removed.
The tracing is not needed anymore since the cache rework for 6.7.0.0.

## Filterable price definitions now require an explicit interface

Previously, a price definition was treated as filterable when it implemented a `getFilter()` method.
From now on, price definitions must explicitly implement the
`Shopware\Core\Checkout\Cart\Price\Struct\FilterableInterface`, which defines the required `getFilter()` method.

## Symfony validator is not used to validate the honeypot captcha

The Symfony validator is not used to check the validity of the honeypot captcha, so if it was used to change the validity of the honeypot captcha, overwrite the `validate` method of the honeypot captcha directly (`isValid` is removed in 6.8, see "Removed `AbstractCaptcha::isValid()` and `AbstractCaptcha::getViolations()` in favor of `validate()`" in the Storefront section).

## `CmsPageLoadedEvent::$result` now requires `CmsPageCollection` type

The `$result` property of `Shopware\Core\Content\Cms\Events\CmsPageLoadedEvent` now enforces the `Shopware\Core\Content\Cms\CmsPageCollection` type instead of the generic `Shopware\Core\Framework\DataAbstractionLayer\EntityCollection`.

The event constructor now requires `CmsPageCollection` explicitly, and `CmsPageLoadedEvent::getResult()` return type has changed from `EntityCollection` to `CmsPageCollection`.

## Removal of `\Shopware\Core\Framework\Test\TestCaseHelper\ReflectionHelper`

Refection has significantly improved in particular since PHP 8.1, therefore the `Shopware\Core\Framework\Test\TestCaseHelper\ReflectionHelper` was removed, see below for the explicit replacements:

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

## Removal of `\Shopware\Core\Framework\Test\Api\Serializer\AssertValuesTrait`

The test helper trait `AssertValuesTrait` is removed. Use the static assertion class `\Shopware\Core\Test\Assert\ArrayValues` instead, which compares the same way:

```diff
- use Shopware\Core\Framework\Test\Api\Serializer\AssertValuesTrait;
+ use Shopware\Core\Test\Assert\ArrayValues;

  class MyTest extends TestCase
  {
-     use AssertValuesTrait;

      public function testSomething(): void
      {
-         $this->assertValues($expected, $actual);
+         ArrayValues::assertValues($expected, $actual);
      }
  }
```

## Removal of ErrorRoutes

`Shopware\Core\Checkout\Cart\Error\ErrorRoute` is specific to the standard Storefront and therefore should not be in the Core package.
At the same time, the Storefront does not properly use this class.
Therefore, the class, and the `route` property of `Shopware\Core\Checkout\Cart\Error\CartError` have been removed.

## Removal of string parameter in `DomainRuleStruct` constructor

The deprecated string parameter in the `Shopware\Storefront\Page\Robots\Struct\DomainRuleStruct` constructor was removed.
If your plugin or theme instantiates `DomainRuleStruct` with a string parameter, it will no longer work.
Use `Shopware\Storefront\Page\Robots\Parser\RobotsDirectiveParser::parse()` to create a `ParsedRobots` object instead.

```php
// Before:
new DomainRuleStruct('Disallow: /admin/', '/en');

// After:
$parser = new RobotsDirectiveParser($eventDispatcher);
$parsed = $parser->parse('Disallow: /admin/', $context);
new DomainRuleStruct($parsed, '/en');
```

## Removed `PlatformRequest::ATTRIBUTE_HTTP_CACHE` states support

The `$states` property in `Shopware\Core\Framework\Adapter\Cache\Http\CacheAttribute` is removed.

**Migration**: Remove usage of `$states`, as state-based invalidation is not supported anymore.

Using `#[Route]` attribute:

```diff
 #[Route(
     path: '/store-api/my-route',
     name: 'store-api.my-route',
     methods: ['GET'],
     defaults: [
         PlatformRequest::ATTRIBUTE_HTTP_CACHE => [
-            'states' => ['cart-filled'],
         ],
     ]
 )]
```

Using request attributes:

```diff
 $request->attributes->set(
     PlatformRequest::ATTRIBUTE_HTTP_CACHE,
     new CacheAttribute(
-        states: ['cart-filled', 'logged-in'],
     )
 );
```

## Removed `ResponseCacheConfiguration` methods
Script\Api\ResponseCacheConfiguration::maxAge()` and
`\Shopware\Core\Framework\Script\Api\ResponseCacheConfiguration::invalidationState()` were removed with no replacement.

## Removal of product manufacturer link column

The column `link` of the table `product_manufacturer` was removed.

Instead of using the `link` property of the `manufacturer` entity directly, the property `manufacturer.translated.link` should be used.

## Removal of increment-based message queue statistics

The increment-based message queue statistics system (displayed indexing progress notifications in the Administration) has been removed.

## Removed deprecated `TemplateGroup` class

The deprecated class `\Shopware\Core\Content\Seo\SeoUrlTemplate\TemplateGroup` has been removed.

**Removed components:**

- `IncrementGatewayRegistry::MESSAGE_QUEUE_POOL` constant and related `message_queue` increment
- `shopware.admin_worker.enable_queue_stats_worker` configuration option
- `shopware.increment.message_queue` configuration section
- `enableQueueStatsWorker` property from `/api/_info/config` response

**Migration:**

If you were using `message_queue` increment - you may configure different one:
```yaml
shopware:
    increment:
        increment_name:
          type: 'mysql'
```

## Events require `Context` constructor parameter

The following events now require `Context` as the last constructor parameter and implement `ShopwareEvent`.
The deprecated `getNullableContext()` method was removed.

```php
// Before
$event = new ThemeAssignedEvent($themeId, $salesChannelId);

// After
$event = new ThemeAssignedEvent($themeId, $salesChannelId, $context);
```

- `Shopware\Core\Content\ImportExport\Event\EnrichExportCriteriaEvent`
- `Shopware\Core\Content\ImportExport\Event\ImportExportBeforeExportRecordEvent`
- `Shopware\Core\Content\ImportExport\Event\ImportExportExceptionImportExportHandlerEvent`
- `Shopware\Core\Content\Seo\Event\SeoUrlUpdateEvent`
- `Shopware\Core\Content\Media\Event\MediaFileExtensionWhitelistEvent`
- `Shopware\Core\Content\Media\Event\UnusedMediaSearchEvent`
- `Shopware\Storefront\Theme\Event\ThemeAssignedEvent`
- `Shopware\Storefront\Theme\Event\ThemeConfigChangedEvent`
- `Shopware\Storefront\Theme\Event\ThemeConfigResetEvent`

### Changed Exception Classes towards domain exceptions

The following exception classes were removed and replaced by domain exceptions:
* `\Shopware\Core\System\NumberRange\Exception\IncrementStorageNotFoundException` -> `\Shopware\Core\System\NumberRange\Exception\NumberRangeException::incrementStorageNotFound()`
* `\Shopware\Core\System\NumberRange\Exception\NoConfigurationException` -> `\Shopware\Core\System\NumberRange\NumberRangeException::noConfigurationForEntity()`

### Removed non-used `MAIL_TEMPLATE_SALES_CHANNEL_*_EVENT` constants

Removed the constants `Shopware\Core\Content\MailTemplate\MAIL_TEMPLATE_SALES_CHANNEL_{WRITTEN,DELETED,LOADED,SEARCH_RESULT_LOADED,AGGREGATION_LOADED,ID_SEARCH_RESULT_LOADED}_EVENT` as the entity has been removed with Shopware 6.5 and the events were not fired anymore.

## `render()` removed from the core script `response` service

`Shopware\Core\Framework\Script\Api\ScriptResponseFactoryFacade::render()` has been removed.
Rendering Storefront templates from scripts is only available in Storefront script hooks (the `/storefront/script/{hook}` endpoint), where the `response` service is provided by `Shopware\Storefront\Framework\Script\Api\StorefrontScriptResponseFactoryFacade`.

Type the script `response` service for the hook you implement:
use `Shopware\Core\Framework\Script\Api\ScriptResponseFactoryFacade` for admin-api and store-api hooks and return JSON or redirects there;
use `Shopware\Storefront\Framework\Script\Api\StorefrontScriptResponseFactoryFacade` for Storefront hooks that render Twig templates.

```twig
{# admin-api and store-api hooks #}
{# @var services.response \Shopware\Core\Framework\Script\Api\ScriptResponseFactoryFacade #}

{# Storefront hooks #}
{# @var services.response \Shopware\Storefront\Framework\Script\Api\StorefrontScriptResponseFactoryFacade #}
```

</details>

## Moved `UnmappedFieldException`

`UnmappedFieldException` was moved out of the DBAL sub-namespace into the DAL exception namespace, and `DataAbstractionLayerException::unmappedField()` now returns it:

* Before: `Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\UnmappedFieldException`
* After: `Shopware\Core\Framework\DataAbstractionLayer\Exception\UnmappedFieldException`

Update your `use` and `catch` statements accordingly:

```php
// Before
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\UnmappedFieldException;

// After
use Shopware\Core\Framework\DataAbstractionLayer\Exception\UnmappedFieldException;
```

## `AbstractTranslationLoader::pluginTranslationExists()` removed

The locale-agnostic method `pluginTranslationExists(Plugin $plugin): bool` has been removed from `Shopware\Core\System\Snippet\Service\AbstractTranslationLoader`.

If you have a decorator that extends `AbstractTranslationLoader`, remove your `pluginTranslationExists()` implementation and override the replacement method instead:

 ```php
 // Before
 public function pluginTranslationExists(Plugin $plugin): bool
 {
     return $this->getDecorated()->pluginTranslationExists($plugin);
 }

 // After
 public function pluginTranslationExistsForLocale(Plugin $plugin, string $locale): bool
 {
     return $this->getDecorated()->pluginTranslationExistsForLocale($plugin, $locale);
 }
 ```

The new method receives the exact locale being loaded, so the check can be scoped to that locale rather than treating any installed locale as a reason to skip all local snippet files.

## MCP tools returning the legacy `{"success": …}` string deprecated

Returning the `{"success": …}` JSON string from an MCP tool was deprecated, whether it was built with `McpToolResponse::success()`, `::error()` and the other string helpers or by hand.
The string can't carry a summary or error details, and a PHP tool that returns it fails.
The string helpers `success()`, `error()`, `requirePrivilege()`, `missingPrivilegesError()`, `invalidCriteriaError()`, `decodeJsonOrError()` and `executeWithDryRun()` of `McpToolResponse` are removed.
Return a `Shopware\Core\Framework\Mcp\Result\McpToolResult` instead, built with the helper of the same name plus `Result`.
Two helpers drop their `Error` suffix: `invalidCriteriaError()` becomes `invalidCriteriaResult()` and `missingPrivilegesError()` becomes `missingPrivilegesResult()`.
`formatWriteEvents()` is removed as well.
Call `formatWriteResults()` instead, which takes only the written event and reports the operation of every record (`insert`, `update` or `delete`) instead of one label for all of them.

```php
// Before
public function __invoke(string $id): string
{
    return $this->success(['id' => $id]);
}

// After
public function __invoke(string $id): McpToolResult
{
    return $this->successResult(['id' => $id]);
}
```

A PHP tool that returns any other string, such as plain text, fails as well.
Return `McpToolResult::text('…')` for a result that is only text for the model; every client gets the text as is.
App tools are not affected: their responses keep the `{"success": …}` envelope or plain text.

**Troubleshooting:** a plugin tool that fails with `MCP tool "…" returned a string` or `returned the legacy {"success": …} JSON string` still returns a string.
Change the return type of `__invoke()` to `McpToolResult` and return `McpToolResult::text()` or the `…Result()` helper instead.

The counterparts are `successResult()`, `errorResult()`, `requirePrivilegeResult()`, `missingPrivilegesResult()`, `invalidCriteriaResult()`, `decodeJsonOrErrorResult()` and `executeWithDryRunResult()`.
App tools are not affected and keep their response format.

The PHPStan rule `McpToolLegacyStringResultRule` (identifier `shopware.mcpToolLegacyStringResult`) moves from `core-rules.neon` to `rules.neon`.
It reports a `#[McpTool]` method whose native return type is `string`, `?string`, a union containing `string`, `mixed`, or missing.

## MCP tools: the privileges declared with `#[McpToolRequires]` are enforced

The MCP tool executor of the Admin API server now checks the privileges a tool declares before it calls the tool.
Before, `#[McpToolRequires]` and the `<required-privileges>` of an app tool were only shown to operators.
A call that lacks one of them fails with the error code `missing_privilege` and the privileges in `details.privileges`, and the tool does not run.

Check that the declaration of your tool lists every privilege it needs, as a privilege that is declared but not needed now blocks the call.
A tool no longer needs to call `requirePrivilegeResult()` for a privilege it declares.

A privilege that not every call needs is declared on the attribute:

```php
#[McpToolRequires('media:create')]
#[McpToolRequires('product:update', whenArgument: 'productId')]
#[McpToolRequires('order:update', whenArgument: 'orderAction', exceptDryRun: true)]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload', modeArgument: 'mode')]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload')]
```

A condition reads an argument the call leaves out with the PHP default of the `__invoke()` parameter, as the tool receives it.
So `exceptDryRun` skips the privilege by default only for `bool $dryRun = true`.
A condition that names an argument the tool method does not have, for example a misspelled `whenArgument`, fails the container build.
So does an `entityParam` that names no parameter of the tool method, except with `operationsArgument`, where it names a key inside each operation.

App tools are checked against `<required-privileges>` of their `mcp.xml` as well.
An integration whose role lacks one of them can no longer call the tool.

## MCP tools: PHPStan checks the annotations of extension tools

The PHPStan rule `McpToolAnnotationRule` (identifier `shopware.mcpToolAnnotation`) moves from `core-rules.neon` to `rules.neon`, so it also checks the MCP tools of plugins and bundles.
It reports a tool whose `#[McpToolRequires]` privileges are all `:read` but whose `#[McpTool]` annotations set no `readOnlyHint`.
It also reports a `readOnlyHint: true` tool that declares a privilege that is not a `:read` privilege, and a `destructiveHint: false` tool that declares a `:delete` privilege.

Set `annotations: new ToolAnnotations(readOnlyHint: true)` on a tool that changes nothing, or `readOnlyHint: false` explicitly when it changes session state or other data no privilege covers.
Add the rule to the `rules` of your PHPStan config before 6.8.0 to fix your tools early.
## MCP tool `shopware-order-state` deprecated in favor of `shopware-state-transition`

The generic MCP tool `shopware-state-transition` moves records through their state machine for every entity that has a `StateMachineStateField`, for example `order`, `order_transaction`, `order_delivery`, `order_transaction_capture` and `order_transaction_capture_refund`, and for the Commercial entities that use Core state machines.
It takes a list of transitions, each with `entity`, `id`, `action` and, only when the entity has more than one state field, `stateField`, and applies them in the given order.
The first action of every record is checked first, and if one is not available, none is applied.
A later action on the same record is checked when it is applied.
Then each transition is applied on its own, and the call stops at the first one that fails.
The result reports every transition with the status `applied`, `failed`, `notAttempted` or `indeterminate`;
after a failure the call is an error whose `details.transitions` holds these statuses, so a caller knows which records changed.
`dryRun` stays `true` by default and returns the current state and the available transitions of each record without changing anything.
The tool declares `<entity>:read` and, outside a dry run, `<entity>:update` for the entities named in `transitions`.

`shopware-order-state` is deprecated and its description says so.
`shopware-tool-search` no longer returns it, so a search for an order state finds `shopware-state-transition`; the tool stays callable by name.
The class `Shopware\Core\Framework\Mcp\Tool\OrderStateTool` is deprecated as well and is removed with 6.8.0.0; with the `v6.8.0.0` feature flag active, the tool is no longer registered.
Switch agents, prompts and integration allowlists that use it to `shopware-state-transition`:

```json
{
    "transitions": "[{\"entity\":\"order\",\"id\":\"<order id>\",\"action\":\"process\"},{\"entity\":\"order_transaction\",\"id\":\"<transaction id>\",\"action\":\"paid\"}]",
    "dryRun": false
}
```

Unlike `shopware-order-state`, which reports a transition the record does not offer as `executed: false` and applies the rest, `shopware-state-transition` applies nothing when the first action of a record is not available, and stops at the first transition that fails while applying.

The attribute `#[McpToolRequires]` gained the argument `entityKey` for tools whose records name their own entity, see `adr/2026-12-03-mcp-conditional-privileges.md`.

## `MediaUploadService::validateExternalUrl()` deprecated

Use the new `assertValidExternalUrl()` instance method instead:

```php
// Before
MediaUploadService::validateExternalUrl($url);

// After
$this->mediaUploadService->assertValidExternalUrl($url);
```

## Removed `maintenanceIpWhitelist` wording of the sales channel in favor of `maintenanceIpAllowlist`

The non-inclusive `maintenanceIpWhitelist` wording on the sales channel was removed and replaced by `maintenanceIpAllowlist`:

* `\Shopware\Core\System\SalesChannel\SalesChannelEntity`: `getMaintenanceIpWhitelist()` / `setMaintenanceIpWhitelist()` were removed. Use `getMaintenanceIpAllowlist()` / `setMaintenanceIpAllowlist()` instead.
* DAL: the field `maintenanceIpWhitelist` was renamed to `maintenanceIpAllowlist` and the database column `sales_channel.maintenance_ip_whitelist` to `sales_channel.maintenance_ip_allowlist`. Update criteria, associations and write payloads accordingly.
* Admin API: the sales channel field `maintenanceIpWhitelist` was renamed to `maintenanceIpAllowlist`.
* `\Shopware\Core\SalesChannelRequest`: the constant `ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_WHITLELIST` was removed. Use `ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST` instead.
* `\Shopware\Core\Framework\Adapter\Kernel\HttpCacheKernel`: the constant `MAINTENANCE_WHITELIST_HEADER` was removed. Use `MAINTENANCE_ALLOWLIST_HEADER` instead.

```php
// Before
$salesChannel->getMaintenanceIpWhitelist();

// After
$salesChannel->getMaintenanceIpAllowlist();
```

## Removal of `ProductListingLoader::PARTIAL_LISTING_FIELDS`

The `Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader::PARTIAL_LISTING_FIELDS` constant has been removed. Reduced listing loading (`core.listing.partialDataLoading`) no longer allow-lists a fixed set of fields; instead it loads full product entities and drops only the heavy, off-page columns via `Criteria::excludeFields()`.

If you referenced this constant, build your own field list or switch to `Criteria::excludeFields(['description', ...])` to omit specific columns while keeping a full, typed entity.

## Rate limiter: `salesChannelId` parameter is now part of the declared signatures

`Shopware\Core\Framework\RateLimiter\RateLimiter::ensureAccepted()` and `Shopware\Core\Framework\RateLimiter\RateLimiterFactory::create()` now accept an optional sales channel ID.
If you extend one of these classes and override the method, add the parameter to your override to keep a compatible signature:

```php
// Before
public function ensureAccepted(string $route, string $key): void

// After
public function ensureAccepted(string $route, string $key, ?string $salesChannelId = null): void
```

## Removed `ProductExportResult::getTotal()`

`\Shopware\Core\Content\ProductExport\Struct\ProductExportResult::getTotal()` and its `$total` constructor argument have been removed. The product export paginates by an `autoIncrement` keyset cursor and no longer computes a grand total per run. Use `hasNextBatch()` to decide whether another batch follows and `getOffset()` for the resume position.

## `AbstractIncrementStorage::increaseToAtLeast()` is now abstract

If your extension extends or decorates `\Shopware\Core\System\NumberRange\ValueGenerator\Pattern\IncrementStorage\AbstractIncrementStorage.php`, implement `increaseToAtLeast(string $configurationId, int $value): void`.

The method must raise the stored increment state to at least the given value without lowering an existing higher state.

## Removed `DocumentException::documentNumberAlreadyExistsException()`

`Shopware\Core\Checkout\Document\DocumentException::documentNumberAlreadyExistsException()` was removed. Use `documentNumberAlreadyExistsExceptionForType()`, which also names the document type:

```php
// Before
throw DocumentException::documentNumberAlreadyExistsException($number);

// After
throw DocumentException::documentNumberAlreadyExistsExceptionForType($number, $documentType);
```

## Removal of `SalesChannelContextRestorer::restoreByOrder()`

`\Shopware\Core\System\SalesChannel\Context\SalesChannelContextRestorer::restoreByOrder()` and `\Shopware\Core\System\SalesChannel\Event\SalesChannelContextRestorerOrderCriteriaEvent` were removed. Load the order with the `orderCustomer`, `transactions.stateMachineState` and `primaryOrderDelivery` associations and pass it to `\Shopware\Core\Checkout\Cart\Order\OrderConverter::assembleSalesChannelContext()`. Add associations you used to add through `SalesChannelContextRestorerOrderCriteriaEvent` to that criteria directly.

`restoreByOrder()` also re-evaluated the rules against the order. The assembled context carries the rules stored on the order instead. If you need them re-evaluated, also load the `lineItems` and `deliveries` associations and run the cart rule loader on it:

```php
$salesChannelContext = $this->orderConverter->assembleSalesChannelContext($order, $context);
$cart = $this->orderConverter->convertToCart($order, $salesChannelContext->getContext());
$this->cartRuleLoader->loadByCart($salesChannelContext, $cart, new CartBehavior($salesChannelContext->getPermissions()), true);
```


## `HreflangLoaderParameter` no longer derives the homepage from the route name

`HreflangLoaderParameter::isHomepage()` only reads the `$homepage` constructor argument and no longer compares the route name with `frontend.home.page`. If you construct `HreflangLoaderParameter` for the homepage, pass `true` as `$homepage`, otherwise no homepage hreflang links are generated:

```php
new HreflangLoaderParameter('frontend.home.page', $routeParameters, $salesChannelContext, true);
```

## Removal of the per-customer redemption counter of promotions

The per-customer redemption counter of promotions was removed:

* DAL: the promotion field `ordersPerCustomerCount` and the database column `promotion.orders_per_customer_count` were removed.
* Admin API: promotions no longer contain `ordersPerCustomerCount`.
* `\Shopware\Core\Checkout\Promotion\PromotionEntity`: `getOrdersPerCustomerCount()`, `setOrdersPerCustomerCount()` and `isOrderCountPerCustomerCountValid()` were removed.

Count the customer's orders that contain a line item of the promotion instead:

```php
// Before
$redemptions = $promotion->getOrdersPerCustomerCount()[$customerId] ?? 0;

// After
$criteria = (new Criteria())
    ->addFilter(new EqualsFilter('orderCustomer.customerId', $customerId))
    ->addFilter(new EqualsFilter('lineItems.promotionId', $promotion->getId()));

$redemptions = $this->orderRepository->searchIds($criteria, $context)->getTotal();
```

## `NotFilter` constructor accepts a single filter

The `$operator` parameter of `\Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter::__construct()` is widened from `string` to `string|Filter`, so `new NotFilter($filter)` negates a single filter like `NotFilter::negate($filter)`. Existing calls keep working unchanged.

## Removed `PluginZipImportCommand::$cacheClearer`

The unused property was removed.

## Cart deliveries and transactions require an identifier

The `identifier` constructor argument of `Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery` and `Shopware\Core\Checkout\Cart\Transaction\Struct\Transaction` became required, and `getIdentifier()` returns a `string`.
Pass an identifier that is unique within the cart and stays the same for the same delivery or transaction in the next calculation:

```php
new Delivery($positions, $deliveryDate, $shippingMethod, $location, $shippingCosts, $warehouseId);
new Transaction($amount, $paymentMethodId, $giftCardId);
```

Subclasses that override `getIdentifier()` declare the `string` return type.

Converting a cart to an order throws `OrderException::duplicateDeliveryIdentifier()` or `OrderException::duplicateTransactionIdentifier()` when two of its deliveries or two of its transactions share an identifier.
A cloned delivery or transaction keeps the identifier of the original, so build the new part with its own identifier instead.
Orders already saved with such duplicates can still be recalculated, converting them to a cart names every repeated delivery or transaction by its id.

## `ImitateCustomerTokenGenerator::HMAC_HASH_ALGORITHM` removed

The constant was unused.
Use `'sha256'` directly if you computed the imitation token hash yourself.

## `RecurringDataStruct::getSubscriptionId()` and `getNextSchedule()` removed

`RecurringDataStruct::getSubscriptionId()` and `RecurringDataStruct::getNextSchedule()` were removed.
Use `RecurringDataStruct::getSubscriptionIds()` instead, and load the subscriptions by these IDs when you need their schedule.

# Administration

## Rebuild Admin OpenSearch indexes for insertion-order sorting

The product, customer and order Admin OpenSearch indexes gained the numeric `autoIncrement` field.
If `ENABLE_OPENSEARCH_FOR_ADMIN_API` is enabled, rebuild the Admin OpenSearch indexes with `bin/console es:admin:index` after upgrading to 6.8 or enabling `v6.8.0.0`.
Custom decorators that replace index mappings or documents must include this field to support insertion-order sorting.

## `sw-media-preview-v2` placeholder images

`sw-media-preview-v2` no longer renders the static placeholder images for media without a preview.
It renders the Meteor `mt-file-icon` instead, which derives the icon and the format label from the file name and the MIME type, and shows a `broken` state for media the browser could not load.

The following were removed:

| Removed | Use instead |
|---|---|
| The `<img class="sw-media-preview-v2__placeholder">` elements in the blocks `sw_media_preview_v2_file_type_image`, `sw_media_preview_v2_file_type_video`, `sw_media_preview_v2_file_type_audio` and `sw_media_preview_v2_file_type_placeholder` | The blocks `sw_media_preview_v2_file_type_image_file_icon`, `sw_media_preview_v2_file_type_video_file_icon`, `sw_media_preview_v2_file_type_audio_file_icon` and `sw_media_preview_v2_file_type_placeholder_file_icon`, which render `mt-file-icon` inside `.sw-media-preview-v2__file-icon` |
| The computed properties `placeholderIcon` and `placeholderIconPath` | The props of `mt-file-icon`: `fileIconName`, `fileIconMimeType`, `fileIconFormat`, `fileIconLabel` and `fileIconBroken` |
| The component options `placeHolderThumbnails` and `placeholderThumbnailsBasePath` | `mt-file-icon` resolves the icon from the file name and the MIME type itself |
| The files `src/Administration/Resources/app/administration/static/img/media-preview/icons-multicolor-file-thumbnail-*.svg` | `mt-file-icon`, which is registered globally and can be used in any Administration template |

A video the browser could not load shows the broken file icon instead of the video element and its play button.
Styles and selectors that target `.sw-media-preview-v2__placeholder` no longer match.
Use `.sw-media-preview-v2__file-icon` for the box of the icon.

## `sw-media-preview-v2` play button

`sw-media-preview-v2` no longer renders the play button `.sw-media-preview-v2__play-button` on a video or audio preview without `show-controls`.
The event `media-preview-play` of `sw-media-preview-v2` and the event `media-item-play` of `sw-media-media-item` are therefore no longer emitted.
To play a file, render the preview with `show-controls`, which shows the player controls of the browser.
A click on a media tile selects it through `media-item-click`, as before.

## `sw-media-upload-v2` preview blocks

In the `regular` variant, the single file preview of `sw-media-upload-v2` no longer renders every selected file through `sw-media-preview-v2`.
A file without an image or video preview shows the Meteor `mt-file-icon` instead, and a video is previewed without a play button.

The blocks `sw_media_upload_v2_regular_preview_file` and `sw_media_upload_v2_regular_preview_fallback` were removed.
Each replacement block renders its element under its own `v-if`, so an override of one block no longer continues a `v-if` chain of another.
Move overrides to the block that renders the part you change:

| Removed block | Replacement | Renders |
|---|---|---|
| `sw_media_upload_v2_regular_preview_file` | `sw_media_upload_v2_regular_preview_file_icon` | `mt-file-icon` for a file without an image or video preview |
| `sw_media_upload_v2_regular_preview_file` | `sw_media_upload_v2_regular_preview_media` | `sw-media-preview-v2` for an image or a video |
| `sw_media_upload_v2_regular_preview_fallback` | `sw_media_upload_v2_regular_preview_placeholder` | The image placeholder when no file is selected |

Styles and selectors that target `.sw-media-preview-v2` inside the upload box no longer match a file shown as an icon.
Use `.sw-media-upload-v2__preview.is--file-icon` and `.sw-media-upload-v2__file-icon` for it.

## Administration path fixed to `/admin`

The `SHOPWARE_ADMINISTRATION_PATH_NAME` environment variable and the `shopware_administration.path_name` container parameter were removed.
Remove both settings from your deployment configuration and update bookmarks, reverse proxy rules, and integrations that use a custom path to use `/admin`.
Extensions that need the Administration URL can generate it using the `administration.index` route.

## Product prices card extension points

The product prices card renders the new `sw-product-price-card-form` instead of `sw-product-price-form`.
Display prices and purchase prices are separate sections with their own inheritance, and the advanced pricing link is a button in the card header.

Move your extensions as follows:

| Component | Removed | Use instead |
| --- | --- | --- |
| `sw-product-price-form` | The whole component | `sw-product-price-card-form` |
| `sw-product-price-form` | Block `sw_product_price_form` | Block `sw_product_price_card_form` |
| `sw-product-price-form` | Block `sw_product_price_form_tax_field` | Block `sw_product_price_card_form_tax_field` |
| `sw-product-price-form` | Blocks `sw_product_price_form_fields` and `sw_product_price_form_price_field` | Blocks `sw_product_price_card_form_tax_field`, `sw_product_price_card_form_display_prices` and `sw_product_price_card_form_purchase_prices` |
| `sw-product-price-form` | Blocks `sw_product_price_form_link` and `sw_product_price_form_maintain_currencies_link` | Block `sw_product_price_card_form_currency_link` |
| `sw-product-price-form` | Block `sw_product_price_form_advanced_prices_link` | Block `sw_product_detail_base_price_card_advanced_prices_button` of `sw-product-detail-base` |
| `sw-product-price-form` | Block `sw_product_price_form_maintain_currencies_modal` | Block `sw_product_price_card_form_maintain_currencies_modal` |
| `sw-product-price-form` | Computed `prices` and `parentPrices` | `product.price`, `product.purchasePrices`, `parentProduct.price` and `parentProduct.purchasePrices`, or `displayPrices` for the effective display prices |
| `sw-product-price-form` | Method `removePriceInheritation()` | `copyDefaultPrice(prices)` or `copyDefaultPurchasePrice(prices)` |
| `sw-product-price-form` | Method `inheritationCheckFunction()` | `isPriceInherited(prices)` |
| `sw-product-price-form` | CSS classes `sw-product-price-form__*` | CSS classes `sw-product-price-card-form__*` |
| `sw-product-detail-base` | Block `sw_product_detail_base_advanced_prices_link` | Block `sw_product_detail_base_price_card_advanced_prices_button` |
| `sw-list-price-field` | Props `purchasePrices` and `hidePurchasePrices`, blocks `sw_product_price_form_purchase_price_field` and `sw_product_price_form_purchase_price_field_content` | A separate `sw-purchase-price-field` |
| `sw-product-detail` | Method `getDefaultPurchasePrices()` | Nothing, products without purchase prices keep `purchasePrices` as `null`; set a default yourself if you need one |
| `sw-product-detail` | Method `syncVariantPriceInheritance()` | Nothing, display and purchase prices of a variant inherit independently; move load-time customizations to `loadProduct()` |

The price sections of `sw-product-price-card-form` bind a single price array to their inheritance wrapper.
In a slot override, `currentValue` is that array instead of an object with `price` and `purchasePrices`.

## Jest helper `test/_helper_/majorFeatureFlags` removed

Extension Jest setups that require `src/Administration/Resources/app/administration/test/_helper_/majorFeatureFlags` to activate the major feature flags should run on the Jest harness of the extension tooling instead.
It registers the feature flags of the installed Shopware version, including the major flags of a major run.

```js
import { shopwareAdminJestConfig } from './.shopware/jest.mjs';

export default shopwareAdminJestConfig({
    moduleNameMapper: { '^MyPlugin/(.*)$': '<rootDir>/src/$1' },
});
```

`composer admin:setup-extension-tooling` generates the `.shopware/jest.mjs` bridge.
See *Running specs with Jest* in `src/Administration/Resources/app/administration/extension-tooling/README.md` for the accepted options.

## Sales channel detail components load fewer visibilities and sales channels

- `sw-sales-channel-detail-base`: the currencies of the *Currency* select are loaded without `salesChannels`.
- `sw-sales-channel-detail-products`: the products contain only the visibility of the current sales channel, without its `salesChannel`.
- `sw-sales-channel-products-assignment-single-products`: the products are loaded without `visibilities`.

Extensions that read other sales channel or visibility data in these components must load it with their own `sales_channel` or `product_visibility` request.

## Sales channel lists removed from `sw-settings-search-live-search` and `sw-newsletter-recipient-list`

The `salesChannels` data property, the `salesChannelRepository` computed property and the `fetchSalesChannels()` method of `sw-settings-search-live-search` were removed without replacement.
The `salesChannelFilters` data property of `sw-newsletter-recipient-list` was removed without replacement.
Both components no longer load sales channels when they are created, because their sales channel selects load their options themselves.
Extensions that read these properties must load the sales channels themselves, for example with `repositoryFactory.create('sales_channel')`.

## Custom field set lookup removed from `sw-settings-listing-option-criteria-grid`

The `sw-settings-listing-option-criteria-grid` component filters custom fields by `customFieldSet.relations.entityName` directly.
The `customFieldSetIDs` data property, the `customFieldSetRelationsRepository` and `customFieldsRelationsCriteria` computed properties and the `fetchCustomFieldSetIds()` method were removed without replacement.

## `sw-sales-channel-detail-products.saveProductVisibilities()` removed

The `saveProductVisibilities()` method of the `sw-sales-channel-detail-products` component was removed.
The component assigns products through the `salesChannelProductAssignmentApiService.assign()` service method, which resolves product groups and categories on the server.
Extensions that called or overrode `saveProductVisibilities()` must use `salesChannelProductAssignmentApiService.assign(salesChannelId, { productIds })` instead.
The method repeats the request until the server reports the assignment as complete and resolves with `{ assigned, complete }`.

## Import/export profile language tooltip removed

The deprecated snippet key `sw-import-export.profile.addNewProfileTooltipLanguage` was removed without replacement. Remove references to this tooltip from extensions, as profile creation no longer requires the system language.

## Removal of deprecated `config` data property in `sw-system-config` component

The deprecated data property `config` in `sw-system-config` component with the legacy card structure was removed. Please use the new data property `schema` with the tab structure instead.

Removed together with it:
* the data properties `isSyncingFromSchema` and `isSyncingFromConfig`
* the `schema` and `config` watchers that kept both structures in sync
* the methods `getSchemaForDomain()`, `assignConfigIds()`, `schemaToConfig()`, `getTabIndexByElementOverlap()` and `configToSchema()`
* the `<template v-for="config in [tab.cards]">` wrapper in `sw-system-config.html.twig`, which scoped `config` to the active tab's cards for block overrides

`systemConfigApiService.getConfig()` was removed as well; use `systemConfigApiService.getSchema()` instead.
`sw-system-config` loads its schema only from `getSchema()`, so a decorated or overwritten `getConfig()` is no longer merged into the form.

The route `GET /api/_action/system-config/schema` of `getConfig()` was removed as well.
`getSchema()` and its route `GET /api/_action/system-config/get-schema` are available since 6.7.16.0.
They take the same parameters but return tabs instead of cards: `[{ name, title, cards }]`.
To keep working with the flat list, use `(await systemConfigApiService.getSchema(domain)).flatMap((tab) => tab.cards)`.
Extensions that add cards by decorating `getConfig()` must decorate `getSchema()` and return the tab structure.
Instead of `getSchemaForDomain()`, call `this.systemConfigApiService.getSchema(this.domain)`.

Overrides of block `sw_system_config_content_card` or its inner blocks that read `config` must iterate `tab.cards` instead.
Slot props named `config` (`beforeElements`, `card-element` and `afterElements`) carry the config values and stay.

## Rule select filters removed from promotion and shipping components

The following computed properties were removed:

| Component | Removed computed properties |
|---|---|
| `sw-promotion-v2-settings-rule-selection` | `ruleCriteria`, `ruleCriteriaDeprecated` |
| `sw-promotion-v2-settings-trigger` | `ruleCriteria`, `ruleCriteriaDeprecated` |
| `sw-promotion-discount-component` | `ruleFilter`, `ruleFilterDeprecated` |
| `sw-promotion-v2-cart-condition-form` | `ruleFilter`, `ruleFilterDeprecated` |
| `sw-promotion-v2-conditions` | `personaRuleFilter`, `personaRuleFilterDeprecated`, `cartConditionsRuleFilter`, `orderConditionsFilter`, `orderConditionsFilterDeprecated` |
| `sw-settings-shipping-price-matrix` | `shippingRuleFilterCriteria`, `shippingRuleFilterCriteriaDeprecated` |

The promotion components use the default rule filter of the rule select instead, which filters the same way.

In `sw-settings-shipping-price-matrix`, bind `ruleFilterCriteria` instead of `shippingRuleFilterCriteria`.
The rule selects of the price matrix no longer offer rules that are only assigned to the `shipping` module type. They list rules assigned to the `price` module type or to no module type.

`sw-promotion-discount-component.maxValueAdvancedPricesTooltip` was removed without replacement.

## Custom-field set loader computed properties removed

The deprecated custom-field set loader computed properties were removed from these Administration components:

| Component | Removed computed properties |
|---|---|
| `sw-category-detail` (categories and landing pages) | `customFieldSetRepository`, `customFieldSetCriteria`, `customFieldSetLandingPageCriteria` |
| `sw-customer-detail-base` | `customFieldSetRepository`, `customFieldSetCriteria` |
| `sw-customer-detail-addresses` | `customFieldSetRepository` |
| `sw-manufacturer-detail` | `customFieldSetRepository`, `customFieldSetCriteria` |
| `sw-order-detail-details` | `customFieldSetRepository`, `customFieldSetCriteria` |
| `sw-sales-channel-detail` | `customFieldRepository` |
| `sw-settings-units-detail` | `customFieldSetRepository`, `customFieldSetCriteria` |
| `sw-bulk-edit-customer`, `sw-bulk-edit-order`, `sw-bulk-edit-product` | `customFieldSetRepository`, `customFieldSetCriteria` |

These components switched to a shared loader to remove their duplicate custom-field queries and reuse cached results across them. Extensions that used the removed properties to load renderable custom-field sets must use `Shopware.Service('customFieldDataProviderService').getCustomFieldSets(entityName)` instead.

`sw-customer-detail-base` no longer injects `repositoryFactory`, which was retained only for its removed `customFieldSetRepository` property. Extensions that still need `repositoryFactory` must inject it themselves.

## Media default folder lookup computed properties removed

The deprecated computed properties that loaded the media default folder were removed from these Administration components:

| Component | Removed computed properties |
|---|---|
| `sw-cms-detail` | `defaultFolderRepository` |
| `sw-cms-list` | `defaultFolderRepository` |
| `sw-product-detail-base` | `mediaDefaultFolderRepository`, `mediaDefaultFolderCriteria` |
| `sw-bulk-edit-product-media` | `mediaDefaultFolderRepository`, `mediaDefaultFolderCriteria` |

Use `mediaDefaultFolderService.getDefaultFolderId(entityName)` to get the id of an entity's default media folder.

## `customFieldSetRepository` computed property removed from `sw-product-stream-detail`

The deprecated computed property `customFieldSetRepository` was removed from `sw-product-stream-detail`.
The component loads the product custom fields with the new `customFieldRepository` computed property instead.

## Product states in the Administration are replaced by the product type

The Administration replaces the list of product states with one product type: `is-physical` becomes `physical`, `is-download` becomes `digital`.
The replacements are available since 6.7.7.0.

| Removed | Use instead |
|---|---|
| Store `swProductDetail`: getter `productStates`, state `creationStates`, `product.states` | Getter `productType`, state `creationType`, `product.type` |
| `sw-product-detail`: prop `creationStates` (array), computed `productStates` | Prop `creationType` (string, default `physical`), computed `productType` |
| Route `sw.product.create`: query `creationStates` | Query `creationType` |
| `sw-product-detail-base`, `sw-product-detail-specifications`: computed `productStates` | Computed `productType` |
| `sw-product-detail-variants`: computed `currentProductStates` | Computed `currentProductType` |
| `sw-product-variants-overview`: prop `productStates` (default `['all']`) and its watcher | Prop `productType` (default `all`) |
| `sw-product-modal-variant-generation`: `productStates` of the generated variants | `type` of the generated variants |
| `sw-product-list`: filter `product-states-filter` (property `states`), data `productTypeOptions` | Filter `product-type-filter` (property `type`), computed `productTypes` |
| `sw-product-stream-value`: computed `productStateOptions`, field type `product_state_list` | Computed `productTypeOptions`, field type `product_type` |
| Product stream filter field `states` | Field `type` |
| Rule condition type `cartLineItemProductStates` | `cartLineItemProductType` |

## Order detail loading and editing state moved to the `swOrderDetail` store

Since 6.7.1.0 the order detail page keeps its loading and editing state in the Pinia store `swOrderDetail`.
The members that synced the old component state were removed:

- `sw-order-detail`: the provides `swOrderDetailOnCreatedByIdChange`, `swOrderDetailOnLoadingChange` and `swOrderDetailOnEditingChange`
- `sw-order-detail`: the data `isEditing` (use the computed `editing`) and `createdById` (read `order.createdById`), and the computed `isLoading` (read `loading.order`)
- `sw-order-detail`: the methods `updateCreatedById()`, `onChangeLanguage()`, `onStartEditing()`, `onSaveAndReload()` (use `saveAndReload()`), `onUpdateLoading()` and `onUpdateEditing()` (use `updateEditing(value)`)
- `sw-order-detail-general` and `sw-order-detail-details`: the prop `isSaveSuccessful`, the computed `isLoading` and the method `updateLoading()`
- `sw-order-detail-documents`: the computed `isV68Active`

The `<router-view>` in block `sw_order_detail_content_view` no longer gets `is-editing` and `is-save-successful`, and no longer listens to `created-by-id-change`, `loading-change` and `editing-change`.
Views that emitted these events or read the props use the store instead:

```js
const orderDetailStore = Shopware.Store.get('swOrderDetail');

orderDetailStore.setLoading(['order', true]); // instead of $emit('loading-change', true)
orderDetailStore.editing = true; // instead of $emit('editing-change', true)
const saved = orderDetailStore.savedSuccessful; // instead of the isSaveSuccessful prop
```

The store getters `isLoading` (true while any part of the order loads) and `isEditing` stay.

## Removed unused order create and state history components

These order components were removed without replacement, because the core no longer uses them:

- `sw-order-create-base`, `sw-order-create-details-header`, `sw-order-create-details-body`, `sw-order-create-details-footer` and `sw-order-create-address-modal`; the order create page consists of `sw-order-create-initial`, `sw-order-create-general` and `sw-order-create-details`
- `sw-order-state-history-card` and `sw-order-state-history-card-entry`; the order detail page shows the state history in `sw-order-state-history-modal`

## Shipping costs are edited in the general order view

`sw-order-detail-details` no longer edits shipping costs.
Its computed properties `shippingCosts` and `currency` and its method `onShippingChargeEdited(amount)` were removed.
Shipping costs are edited in `sw-order-detail-general`: the data `shippingCosts` and the methods `onShippingChargeUpdated(amount)` and `onShippingChargeEdited()`.
Read the currency from `order.currency`.

## Product detail advanced mode is removed

The advanced mode of the product detail page was removed without replacement.
All tabs and cards of the product detail page are always visible; the `modeSettings` state of the `swProductDetail` store keeps listing all cards.

These parts were removed:

- `sw-product-detail`: the computed properties `advancedModeSetting`, `getModeSettingGeneralTab`, `getModeSettingSpecificationsTab`, `showAdvanceModeSetting`, `showModeSetting` and `advanceModeEnabled`, and the methods `initAdvancedModeSettings()`, `createUserModeSetting()`, `getAdvancedModeDefaultSetting()`, `getAdvancedModeSetting()`, `saveAdvancedMode()`, `onChangeSetting()`, `changeModeSettings()` and `onChangeSettingItem()`
- the store `swProductDetail`: the state `advancedModeSetting`, the loading key `advancedMode` and the getters `showModeSetting` and `advanceModeEnabled`
- the user config `mode.setting.advancedModeSettings`, which is no longer read or written
- the component `sw-product-settings-mode`
- the computed property `showModeSetting` of `sw-product-detail-base`, `sw-product-detail-specifications`, `sw-product-price-form`, `sw-product-deliverability-form`, `sw-product-deliverability-downloadable-form` and `sw-product-category-form`

Remove conditions on these members from your overrides, for example `v-if="showModeSetting"`, because the content they guarded always shows.

## Legacy rule condition components are removed

The rule builder condition components `sw-condition-line-item-in-category`, `sw-condition-line-item-purchase-price`, `sw-condition-time-range` and `sw-condition-is-net-select` were removed.
The core renders `cartLineItemInCategory` and `cartLineItemPurchasePrice` with `sw-condition-generic-line-item` and `timeRange` with `sw-condition-generic`, configured by `Rule::getConfig()` of the PHP rule.
Since 6.7.13.0 `cartLineItemPurchasePrice` stores `type` (`gross` or `net`) instead of `isNet`.

Extensions that extend or override these components, render `<sw-condition-is-net-select>` or register them with `ruleConditionDataProviderService.addCondition(type, { component })` must use `sw-condition-generic-line-item` for line item conditions and `sw-condition-generic` otherwise, and describe their fields in `Rule::getConfig()`.

## `sw-media-grid` no longer clears the selection on an outside click

`sw-media-grid` no longer clears the media selection when the user clicks outside of it.
The event `media-grid-selection-clear`, the computed `nonDeselectingComponents` and the methods `createdComponent()`, `beforeDestroyComponent()`, `clearSelectionOnClickOutside()`, `originatesFromExcludedComponent()`, `isEmittedFromChildren()` and `emitSelectionCleared()` were removed without replacement.
The media sidebar clears the selection explicitly: `sw-media-quickinfo-multiple` emits `media-item-selection-clear`, which `sw-media-index` and `sw-media-modal-v2` handle.

## Removed settings module members

These members of the settings module were removed:

| Component | Removed | Use instead |
|---|---|---|
| `sw-settings-index` | data `hideSettingRenameBanner`, methods `getUserConfig()` and `onCloseSettingRenameBanner()`, the user config `settings.hideRenameBanner` | The rename notice comes from the computed `changeNotices` and `sw-dismissible-notices` |
| `sw-settings-customer-group-detail` | computed `seoUrlRepository` and `seoUrlCriteria`, methods `loadSeoUrls()` and `getSeoUrl()` | The template builds the SEO URLs from `salesChannel.seoUrls` and `domain.url` |
| `sw-settings-number-range-detail` | computed `selectedNumberRangeSalesChannels`, method `loadSalesChannels()` | Data `selectedSalesChannelsCollection`, method `buildSelectedSalesChannelsCollection()` |
| `sw-settings-listing-option-base` | computed `productSortingEntityCriteria` | Nothing, it was not used |
| `sw-settings-language-list` | data `filterSidebarItem`, methods `registerFilterSidebarItem()` and `openFilterSidebar()` | Nothing, the list has no filter sidebar anymore |
| `sw-settings-snippet-set-list` | methods `onClone()`, `closeCloneModal()` and `getNoPermissionsTooltip()` | The duplicate action calls `onConfirmClone(id)` directly |
| `sw-settings-snippet-list` | methods `inlineSaveSuccessMessage()` and `createSuccessMessage()` | Nothing |
| `sw-settings-cache-index` | data `processSuccess`, method `resetButtons()` | Nothing |
| `sw-settings-services-dashboard-banner` | the component | Nothing, the dashboard no longer shows the services banner |

## Removed product module members

These members of the product module were removed without replacement:

| Component | Removed |
|---|---|
| `sw-product-cross-selling-form` | computed `productCrossSellingRepository`, `crossSellingAssigmentRepository` and `disablePositioning`, which were not used |
| `sw-product-clone-modal`, `sw-product-modal-variant-generation` | computed `progressInPercentage` |
| `sw-product-packaging-form` | computed `isLoading`, which was not used |

## Removed promotion module members

These members of the promotion module were removed:

| Component | Removed |
|---|---|
| `sw-promotion-discount-component` | computed `maxValueAdvancedPricesTooltip` |
| `sw-promotion-detail-discounts` | data `deleteDiscountId` and `repository` |

## Behaviour changes behind the `v6.8.0.0` flag in the Administration

These Administration changes are active with the `v6.8.0.0` feature flag in 6.7 and become the default in 6.8:

- `sw-media-library` sorts media by `createdAt` descending instead of `fileName` ascending by default, and `sw-media-display-options` defaults to `createdAt` descending instead of ascending.
  Overrides that need the old order must set `sorting` explicitly.
- `sw-media-preview-v2.buildSourceSet()` uses `thumbnail.url` as it is, because the server returns encoded URLs, see `Changed URL generation of MediaUrlGenerator`.
  Running `encodeURI()` on a thumbnail URL encodes it twice.
- `mailService.sendMailTemplate()` no longer falls back to `mailTemplate.mailTemplateType.templateData` when `templateData` is empty, see `Removed stored mail_template_type.template_data`.
  Pass `templateData` explicitly, or use `getDataAndSendMailTemplate()`, `previewMailTemplate()` or `simulateMailTemplate()`, which load the data on the server.
- `sw-order-send-document-modal.onMailTemplateChange()` no longer writes the order into `mailTemplate.mailTemplateType.templateData`.
  The preview loads the order through the `entities` of `previewMailTemplate()`.

## Deprecated password verification members in `sw-users-permissions-user-listing`

The `loginService` injection, the `confirmPassword` and `isConfirmingPassword` data properties, and the `sw_settings_user_list_delete_modal_input__confirm_password` Twig block in `sw-users-permissions-user-listing` are deprecated and will be removed. Extensions that customize user verification should extend `sw-verify-user-modal` instead.

## Removed `ssoSettingsService` injection from the profile and role pages

The `ssoSettingsService` injection of `sw-profile-index`, `sw-users-permissions-role-detail` and `sw-users-permissions-role-listing` is deprecated and will be removed.
These components verify the user through `userVerificationService.verify()`, which handles SSO sessions itself.
Extensions that read `this.ssoSettingsService` in an override of these components should inject the service themselves.

## Address and canonical variant selects based on `sw-entity-single-select`

The address select of `sw-order-customer-address-select` and the canonical variant select of `sw-product-seo-form` are based on `sw-entity-single-select`.
The members that loaded the options for the old `sw-single-select` were removed.
Change the loaded options through `customerAddressCriteria` and `canonicalVariantCriteria`.
The Twig blocks `sw_product_seo_form_canonical_url_select`, `sw_product_seo_form_canonical_url_select_selection` and `sw_product_seo_form_canonical_url_select_result` were removed.
Override `sw_order_customer_address_select_entity_select`, `sw_product_seo_form_canonical_url_entity_select`, `sw_product_seo_form_canonical_url_entity_select_selection` and `sw_product_seo_form_canonical_url_entity_select_result` instead.

## Product indexing members removed from `sw-category-tree`

The `syncProducts()` and `indexProducts()` methods and the `productRepository` computed property were removed from `sw-category-tree` without replacement.
The server re-indexes the products of a moved category itself, so extensions should stop calling or overriding these members.

## Index request members removed from the variant generator

The `indexProducts()` method and the `productIds` and `cacheService` properties were removed from the variant generator in `src/module/sw-product/helper/sw-products-variants-generator.js` without replacement.
Its sync requests queue the indexing of the products they write, so extensions should stop calling these members.

## Deprecated `sw-media-upload-v2.getUploadFailureMessage()`

The `getUploadFailureMessage()` method on `sw-media-upload-v2` is deprecated and will be removed without replacement. Upload failure notifications are handled centrally by `sw-upload-status`; extensions should stop calling or overriding this method.

## Removed `sw-media-field.popoverConfig`

The `popoverConfig` computed property of `sw-media-field` was removed without replacement.
The media picker renders in `mt-floating-ui`, which positions itself and does not read a popover configuration.

## Deprecated state select styling members in the order module

The `backgroundStyle` and `roundedStyle` props and the `selectStyle` computed property of `sw-order-state-select-v2` were removed without replacement. The select derives the status color from its `stateName` prop instead. For the same reason, the `backgroundStyle()` method of `sw-order-general-info` and the `stateSelectBackgroundStyle` computed property of `sw-order-details-state-card` were removed.

Pass the technical name of the current state instead of `background-style` and `rounded-style`:

```html
<sw-order-state-select-v2
    state-type="order"
    :state-name="order.stateMachineState.technicalName"
/>
```

## Removed `integrationService.updateAdmin()`

`Shopware.Service('integrationService').updateAdmin()` was removed. Use the integration repository instead:

```javascript
const integrationRepository = Shopware.Service('repositoryFactory').create('integration');
await integrationRepository.save(integration);
```

Set `integration.admin` on the entity before you save it; the repository needs the entity, not only its id.

## Removed `validationService.email()`

`Shopware.Service('validationService').email()` is removed.
Use `Shopware.Service('validationApiService').validateEmailAddress(value)` instead.
It returns a promise and validates the address on the server through `POST /api/_action/validation/email`, so the calling code has to become async.

The `email` rule of the `validation` mixin goes away with the method.
A component that uses the mixin, like `sw-vector-field`, and gets `validation="email"` then always reports the value as invalid.
Check email addresses with `validateEmailAddress()` instead, for example before saving.

## Vuex and `Shopware.State` are removed

The Administration no longer ships Vuex.
All core stores are Pinia stores, which you reach through `Shopware.Store`.
The following APIs are removed:

* `Shopware.State` and its factory `src/core/factory/state.factory.ts`
* the `state` factory of the container, `Shopware.Application.getContainer('factory').state`
* `$store` on components
* the component helpers `mapVuexState`, `mapVuexGetters`, `mapVuexMutations` and `mapVuexActions` of `Shopware.Component.getComponentHelper()`
* the `vuex` package
* the global type `VuexRootState`; declare the types of your stores in `PiniaRootState`

Replace them like this:

| Vuex | Pinia |
|---|---|
| `Shopware.State.registerModule('acme', { namespaced: true, state, getters, mutations, actions })` | `Shopware.Store.register({ id: 'acme', state: () => ({ … }), getters, actions })`; mutations become actions |
| `Shopware.State.unregisterModule('acme')` | `Shopware.Store.unregister('acme')` |
| `Shopware.State.get('acme').value`, `this.$store.state.acme.value` | `Shopware.Store.get('acme').value` |
| `Shopware.State.getters['acme/total']` | `Shopware.Store.get('acme').total` |
| `Shopware.State.commit('acme/setValue', value)` | `Shopware.Store.get('acme').setValue(value)` or `Shopware.Store.get('acme').value = value` |
| `Shopware.State.dispatch('acme/load', id)` | `Shopware.Store.get('acme').load(id)` |
| `Shopware.State.watch((state) => state.acme.value, callback)` | `watch(() => Shopware.Store.get('acme').value, callback)` with `watch` from `vue` |
| `Shopware.State.subscribe(callback)` | `Shopware.Store.get('acme').$subscribe(callback)` |
| `Shopware.State.subscribeAction(callback)` | `Shopware.Store.get('acme').$onAction(callback)` |
| `mapVuexState('acme', ['value'])`, `mapVuexGetters('acme', ['total'])` | `mapState(() => Shopware.Store.get('acme'), ['value', 'total'])` |
| `mapVuexMutations('acme', ['setValue'])`, `mapVuexActions('acme', ['load'])` | `mapActions(() => Shopware.Store.get('acme'), ['setValue', 'load'])` |

`mapState` and `mapActions` come from `Shopware.Component.getComponentHelper()` as well.
All of these Pinia APIs already exist in Shopware 6.7.

These core stores have a different id in Pinia; all others kept their Vuex id:

| Vuex module | Pinia store |
|---|---|
| `cmsPageState` | `cmsPage` |
| `swFlowState` | `swFlow` |
| `paymentOverviewCardState` | `paymentOverviewCard` |

The Vuex module `usageData` has no Pinia store.

## Removed CMS page override helpers

The following component methods are removed:

* `resetCmsPageState()` of `sw-cms-detail`, which `sw-cms-create` inherits.
  Override or call `resetRelatedStores()` instead; it resets the Pinia stores `cmsPage`, `swCategoryDetail` and `swProductDetail`.
* `extractSlotOverrides()`, `getCmsPageOverrides()` and `deleteSpecifcKeys()` of `sw-category-detail`
* `getCmsPageOverrides()` and `deleteSpecifcKeys()` of `sw-product-detail`

The methods of `sw-category-detail` and `sw-product-detail` have no replacement.
The layout editor now writes slot config changes back to the category or product itself.

The action `resetCmsPageState()` of the Pinia store `cmsPage` stays.

## Removed Twig blocks with misleading names in CMS element configs

The following blocks of CMS element configs and of `sw-product-cross-selling-assignment` were named after other components and have been removed.
Override the blocks listed below instead.

### sw-cms-el-config-buy-box.html.twig

* `sw_cms_element_buy_box_config_product_variant_label` -> `sw_cms_element_buy_box_config_mt_product_variant_label`
* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_buy_box_config_mt_product_select_result_label`

### sw-cms-el-config-cross-selling.html.twig

* `sw_entity_single_select_variant_selected_item` -> `sw_cms_element_cross_selling_config_mt_product_variant_label`
* `sw_entity_single_select_variant_result_item` -> `sw_cms_element_cross_selling_config_mt_product_select_result_item`
* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_cross_selling_config_mt_product_select_result_label`

### sw-cms-el-config-image-slider.html.twig

* `sw_cms_element_image_gallery_config_settings_display_mode` -> `sw_cms_element_image_slider_config_mt_settings_display_mode`
* `sw_cms_element_image_gallery_config_settings_display_mode_select` -> `sw_cms_element_image_slider_config_mt_settings_display_mode_select`
* `sw_cms_element_image_gallery_config_settings_min_height` -> `sw_cms_element_image_slider_config_mt_settings_min_height`
* `sw_cms_element_image_gallery_config_settings_vertical_align` -> `sw_cms_element_image_slider_config_mt_settings_vertical_align`

### sw-cms-el-config-product-box.html.twig

* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_product_box_config_product_select_result_item_inner`

### sw-cms-el-config-product-description-reviews.html.twig

* `sw_entity_single_select_variant_selected_item` -> `sw_cms_element_product_description_reviews_config_mt_product_variant_label`
* `sw_entity_single_select_variant_result_item` -> `sw_cms_element_product_description_reviews_config_mt_product_select_result_item`
* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_product_description_reviews_config_mt_product_select_result_label`

### sw-cms-el-config-product-slider.html.twig

* `sw_entity_single_select_base_results_list_result_label` -> `sw_cms_element_product_slider_config_mt_entity_single_select_base_results_list_result_label`

### sw-product-cross-selling-assignment.html.twig

* `sw_entity_single_select_base_results_list_result_label` -> `sw_product_cross_selling_assignment_select_result_item_inner`

<details>

## Migrating Options API overrides to the Composition API Extension System

`Shopware.Component.overrideComponentSetup()` is private now, see "Composition API extension system is no longer a public entry point".
Move its calls to an experimental override SFC (`<component>.override.vue`) as described in `src/Administration/Resources/app/administration/technical-docs/03-extensibility/08-native-overrides-on-twig-components.md`.

## Removal of `loadConfigSettingGroups()` in `sw-product-detail-variants`

The method `loadConfigSettingGroups()` in the product detail variants view has been removed without replacement since `configSettingGroups` became a computed property.

* If your code called `loadConfigSettingGroups()`, remove that call.
* `configSettingGroups` is derived automatically from `productEntity.configuratorSettings` and `groups`.

## Removal of `items` prop in `sw-entity-listing` component

The `items` prop in the `sw-entity-listing` component has been removed.
Please use the `dataSource` prop instead to align with the parent `sw-data-grid` component.

**Before:**
```html
<sw-entity-listing
    :items="entityList"
    :repository="entityRepository"
    :columns="columns"
/>
```

**After:**
```html
<sw-entity-listing
    :data-source="entityList"
    :repository="entityRepository"
    :columns="columns"
/>
```

## Administration HTTP client ships only Axios 1.x

The Administration HTTP client (`httpClient`) became a single Axios 1.x instance.
The legacy Axios 0.x dependency and the `axios-v1` package alias were removed.
The compatibility mode for Axios 0.x behaviour, the `CancelToken` shim and the version-specific aliases were removed with 6.8.

### Axios 1.x behaviour for every request

The `useAxiosV1` request option was removed.
Every request now behaves like Axios 1.x:

- **Query encoding.** `[` and `]` are percent-encoded (`?ids%5B%5D=1&ids%5B%5D=2`), Axios 0.x kept them literal (`?ids[]=1&ids[]=2`).
  This also applies to `httpClient.getUri()`.
  Pass an own `paramsSerializer` if a request depends on the literal form.
- **Response headers.** `response.headers` is an `AxiosHeaders` instance instead of a plain object.
  Lower-case property access such as `response.headers['content-type']` works as before.

Remove the option from your requests:

```javascript
// Before
this.httpClient.get('/api/endpoint', { useAxiosV1: false });

// After
this.httpClient.get('/api/endpoint');
```

### Request interceptors and header groups

Request interceptors see the headers after Axios 1.x merged the `common` and method groups.
An interceptor that wrote `config.headers.common[...]` or `config.headers.post[...]` failed with a `TypeError`, already on 6.7.
Set the header on `config.headers` directly:

```javascript
// Before
httpClient.interceptors.request.use((config) => {
    config.headers.common['x-my-header'] = 'value';
    return config;
});

// After
httpClient.interceptors.request.use((config) => {
    config.headers['x-my-header'] = 'value';
    return config;
});
```

### `CancelToken` replaced by `AbortController`

`httpClient.CancelToken`, the `cancelToken` request option, and the `CancelToken` and `Cancel` exports of `src/core/factory/http.factory` were removed.
Use `AbortController`:

```javascript
// Before
const source = httpClient.CancelToken.source();
httpClient.get('/api/endpoint', { cancelToken: source.token });
source.cancel();

// After
const controller = new AbortController();
httpClient.get('/api/endpoint', { signal: controller.signal });
controller.abort();
```

Detect cancellations with `httpClient.isCancel(error)`.

`Shopware.Service('messageQueueService').consume(receiver, signal)` accepts only an `AbortSignal` as second argument.

### Version-specific escape hatches

`httpClient.axiosV0`, `httpClient.axiosV1`, `httpClient.interceptorsV0`, `httpClient.interceptorsV1`, `httpClient.defaultsV0` and `httpClient.defaultsV1` were removed.
Use `httpClient`, `httpClient.interceptors` and `httpClient.defaults` directly:

```javascript
// Before
httpClient.interceptorsV1.request.use(handler);

// After
httpClient.interceptors.request.use(handler);
```

### TypeScript

Type imports from `axios-v1` no longer resolve.
Use Shopware's HTTP types instead of Axios types:

```typescript
import type { HttpClient, HttpError, HttpRequestConfig, HttpResponse } from 'src/core/factory/http-client.types';
```

`HttpClient` stays structurally compatible with `AxiosInstance`, so passing the client to `axios-mock-adapter` keeps compiling.

See the migration guide at `src/Administration/Resources/app/administration/technical-docs/09-security/axios-migration-guide.md` and the [single-transport ADR](adr/2026-09-11-administration-http-client-single-transport.md).

## Removed empty state Twig block anchors

The empty Twig anchors left behind when Administration empty states moved to `mt-empty-state` were removed: `sw_flow_list_empty_state_icon`, `sw_mail_header_footer_list_grid_empty_state_icon`, `sw_mail_template_list_grid_empty_state_icon`, `sw_order_create_address_modal_empty_state_content`, `sw_order_customer_grid_empty_state_icon`, `sw_promotion_v2_individual_codes_behavior_empty_state_icon`, `sw_sales_channel_products_assignment_dynamic_product_groups_listing_empty_icon`, `sw_settings_listing_option_criteria_card_empty_state_icon`, `sw_settings_listing_content_card_view_options_card_empty_state_icon`, `sw_product_feature_set_card_empty_state_image`, `sw_product_feature_set_card_empty_state_label`, `sw_tax_rule_card_empty_state_image` and `sw_tax_rule_card_empty_state_label`. The product detail anchors went the same way: `sw_product_detail_prices_empty_state_image`, `sw_product_detail_prices_price_empty_state_text`, `sw_product_detail_prices_price_empty_state_text_child`, `sw_product_detail_prices_price_empty_state_text_inherited`, `sw_product_detail_prices_price_empty_state_text_link`, `sw_product_detail_prices_price_empty_state_text_not_inherited`, `sw_product_detail_prices_price_empty_state_text_empty`, `sw_product_detail_cross_selling_empty_state_actions`, `sw_product_detail_cross_selling_empty_state_icon`, `sw_product_detail_cross_selling_empty_state_content`, `sw_product_detail_cross_selling_empty_state_content_child`, `sw_product_detail_cross_selling_empty_state_content_child_inherited`, `sw_product_detail_cross_selling_empty_state_content_child_inherited_link`, `sw_product_detail_cross_selling_empty_state_content_child_not_inherited` and `sw_product_detail_cross_selling_empty_state_content_empty`. Override the surrounding `*_empty_state` block and pass the icon through the `icon` prop of `mt-empty-state` instead.

## Removed the `assetFilter` computed of the empty state components

The `assetFilter` computed became unused when the Administration empty states moved to `mt-empty-state`, and was removed from `sw-cms-layout-assignment-modal`, `sw-flow-list`, `sw-mail-header-footer-list`, `sw-mail-template-list`, `sw-order-customer-grid`, `sw-product-detail-context-prices`, `sw-product-detail-cross-selling`, `sw-promotion-v2-individual-codes-behavior`, `sw-sales-channel-products-assignment-dynamic-product-groups`, `sw-settings-listing-option-criteria-grid`, `sw-settings-listing`, `sw-settings-product-feature-sets-values-card` and `sw-tax-rule-card`.

An override that read it resolves the filter directly instead:

```js
Shopware.Filter.getByName('asset');
```

Templates cannot reach `Shopware`, so an override whose template still calls `assetFilter(…)` defines the computed itself:

```js
computed: {
    assetFilter() {
        return Shopware.Filter.getByName('asset');
    },
},
```

## Removed unused `dateFilter` computeds

The `dateFilter` computed became unused when the Administration templates switched to `sw-time-ago` for past dates, and was removed from `sw-advanced-selection-rule`, `sw-cms-layout-modal`, `sw-cms-list`, `sw-dashboard-statistics`, `sw-extension-card-base`, `sw-import-export-activity`, `sw-import-export-activity-log-info-modal`, `sw-import-export-activity-result-modal`, `sw-media-folder-item`, `sw-media-media-item`, `sw-newsletter-recipient-list`, `sw-order-document-card`, `sw-order-general-info`, `sw-order-list`, `sw-order-send-document-modal`, `sw-order-state-history-card-entry`, `sw-product-detail-reviews`, `sw-product-list`, `sw-product-stream-list`, `sw-promotion-v2-individual-codes-behavior`, `sw-review-detail`, `sw-review-list`, `sw-sales-channel-detail-base`, `sw-sales-channel-list`, `sw-settings-logging-list`, `sw-settings-rule-list` and `sw-settings-snippet-set-list`.

An override that still calls `dateFilter(…)`, in its script or in its template, defines the computed itself:

```js
computed: {
    dateFilter() {
        return Shopware.Filter.getByName('date');
    },
},
```

## `sw-loader`, `sw-skeleton-bar` and `sw-progress-bar` are replaced by `mt-*`

Use `mt-loader`, `mt-skeleton-bar` and `mt-progress-bar` instead of the deprecated `sw-loader`, `sw-skeleton-bar` and `sw-progress-bar`.
The `mt-*` components are available in 6.7 already.

Keep these differences in mind:

- `mt-progress-bar` takes `model-value` instead of `value` and emits `update:model-value` instead of `update:value`.
- `mt-progress-bar` has no default for `max-value`.
  Set `:max-value="100"` to keep the previous scale.
- `mt-progress-bar` no longer updates the last user activity when its value changes.
- `mt-loader` shows a backdrop by default.
  Set `:backdrop="false"` to show the loader without it.
- The CSS classes change from `.sw-loader*`, `.sw-skeleton-bar*` and `.sw-progress-bar*` to `.mt-loader*`, `.mt-skeleton-bar*` and `.mt-progress-bar*`.

## `sw-text-editor` is replaced by `mt-text-editor`

`sw-text-editor` and its sub-components `sw-text-editor-toolbar`, `sw-text-editor-toolbar-button`, `sw-text-editor-toolbar-table-button`, `sw-text-editor-table-toolbar` and `sw-text-editor-link-menu` have been removed.
Use `mt-text-editor` instead, which is available in 6.7 already.

Map the props, events and slots of `sw-text-editor` like this:

| `sw-text-editor` | `mt-text-editor` |
|---|---|
| `value`, `v-model:value` | `model-value`, `v-model` |
| `@update:value` | `@update:model-value` |
| `button-config` | `custom-buttons` with `CustomButton` objects (`name`, `label`, `icon`, `action(editor)`, `children`, `position`) |
| `allow-inline-data-mapping` | `:custom-buttons="[createTextEditorDataMappingButton(() => dataMappings)]"` |
| `label` slot | `label` prop |
| `is-inline-edit`, `label`, `placeholder`, `disabled`, `error` | Unchanged |
| `vertical-align`, `sanitize-input`, `sanitize-field-name`, `sanitize-info-warn`, `enable-transparent-background` | No replacement |

`createTextEditorDataMappingButton` is available through `Shopware.Component.getComponentHelper()`.
The toolbar sub-components have no tag replacement.
Configure the toolbar of `mt-text-editor` with `custom-buttons`, `excluded-buttons` and the `#button_<name>` slots instead.
`mt-text-editor` supports tables itself and edits links with `sw-text-editor-toolbar-button-link` in its `#button_link` slot.

## Removed form components `sw-select-number-field`, `sw-entity-many-to-many-select` and `sw-help-sidebar`

The deprecated Administration components `sw-select-number-field`, `sw-entity-many-to-many-select` and `sw-help-sidebar` have been removed.

### Replace `sw-select-number-field` with `mt-select`

Pass the options as `:options` with numeric values, and use `v-model` or `model-value` instead of `value`.
An `options` array in the old format keeps working with `value-property="id"` and `label-property="name"`.
Option names as locale objects need to be translated before they are passed to `mt-select`, and `aside` has no replacement.

Before:

```html
<sw-select-number-field v-model:value="columns" :label="$t('acme.columns')">
    <option value="1">1</option>
    <option value="2">2</option>
</sw-select-number-field>
```

After:

```html
<mt-select v-model="columns" :label="$t('acme.columns')" :options="[{ value: 1, label: '1' }, { value: 2, label: '2' }]" />
```

### Replace `sw-entity-many-to-many-select` with `sw-entity-multi-select`

`sw-entity-multi-select` takes the same props, events and slots, except `local-mode`.
In `local-mode`, both components only emit the updated entity collection, so the tag can be replaced.
Without `local-mode`, `sw-entity-many-to-many-select` saved the association immediately.
`sw-entity-multi-select` does not, so handle `update:entity-collection` and save the parent entity.

### Remove `sw-help-sidebar`

`sw-help-sidebar` has been removed without replacement.
The help center content is part of `sw-help-center-v2`, which keeps the Twig blocks `sw_help_sidebar`, `sw_help_sidebar_support_content`, `sw_help_sidebar_support_documentation`, `sw_help_sidebar_support_create_support_request` and `sw_help_sidebar_support_placeholder`.
Move overrides of `sw-help-sidebar` to `sw-help-center-v2`, and check their markup, because the entries are `mt-action-menu-item` components now.

## `sw-popover` `resize-width` is replaced by `match-reference-width`

The `resize-width` prop of `sw-popover` has been removed.
Use `match-reference-width` instead, which `sw-popover` accepts since 6.7.6.0.

`sw-popover` itself is deprecated in favor of `mt-floating-ui`.
When you move to `mt-floating-ui`, keep these differences in mind:

- Replace `v-if` with `:is-opened`, because `mt-floating-ui` is closed by default.
- `popover-class` becomes `class`.
- `popover-config-extension` roughly maps to `floating-ui-options`.
- `z-index` has no replacement.
- `mt-floating-ui` positions itself at its `#trigger` slot or `anchor-element` instead of the parent element.

## `sw-tabs` automatic wrapper switch deferred

The previously announced automatic switch from the deprecated Administration `sw-tabs` wrapper to `mt-tabs` when the `v6.8.0.0` feature flag is active will not happen. `sw-tabs` keeps rendering its legacy implementation regardless of the feature flag and remains deprecated for removal in 6.9.

When an extension has already prepared for the Meteor API, it can opt in to the wrapper's temporary compatibility path with `use-meteor-component`. This renders the underlying `mt-tabs` implementation regardless of the `v6.8.0.0` feature flag:

```html
<sw-tabs use-meteor-component />
```

Prefer migrating directly to `mt-tabs`. The opt-in only helps validate a prepared migration while retaining the wrapper; it does not replace the migration required before 6.9.

The `mt-tabs` API uses an `items` prop instead of `sw-tabs-item` child components.

### Replace `sw-tabs-item` children with the `items` prop

Each `sw-tabs-item` becomes an entry of the Meteor `TabItem` type:

| `sw-tabs-item` | `TabItem` |
|---|---|
| `name` | `name` |
| Slot text or `title` | `label`; keep `$t(…)` as an expression, so that the label stays translated |
| `route` | `name` with the route name and `onClick: () => $router.push(route)`; set `:default-item="$route.name"` on `mt-tabs` |
| `has-error` | `hasError` |
| `disabled` | `disabled` |
| `has-warning` | `badge: 'warning'` |
| `v-if` | Add the entry conditionally, for example `...(condition ? [item] : [])`, because 6.7 ignores the `hidden` flag of `TabItem` |
| `v-for` | Map the list to entries, for example in a computed property |
| `@click` | `onClick` |
| `active`, `active-tab`, `error-tooltip`, `warning-tooltip` | No replacement; `mt-tabs` tracks the active item itself |

Before:

```html
<sw-tabs position-identifier="acme-tabs">
    <sw-tabs-item name="general">{{ $t('acme.tabs.general') }}</sw-tabs-item>
    <sw-tabs-item :route="{ name: 'acme.detail.seo' }" :has-error="seoError">{{ $t('acme.tabs.seo') }}</sw-tabs-item>
</sw-tabs>
```

After:

```html
<mt-tabs
    position-identifier="acme-tabs"
    small
    :default-item="$route.name"
    :items="[
        { name: 'general', label: $t('acme.tabs.general') },
        { name: 'acme.detail.seo', label: $t('acme.tabs.seo'), hasError: seoError, onClick: () => $router.push({ name: 'acme.detail.seo' }) },
    ]"
/>
```

### Use the item name from `new-item-active`

`mt-tabs` emits the name of the new active item, while `sw-tabs` emitted the `sw-tabs-item` component.
Replace `$event.name` with `$event`, and adjust methods that receive the item.
`new-item-active` of `sw-meteor-page` emits the name as well, because the component renders `mt-tabs` with 6.8.

Before:

```html
<sw-tabs position-identifier="acme-tabs" @new-item-active="onTab($event.name)" />
```

After:

```html
<mt-tabs position-identifier="acme-tabs" :items="items" @new-item-active="onTab($event)" />
```

### Set `small` and `position-identifier`

`sw-tabs` rendered small tabs by default, `mt-tabs` does not.
Add `small` to keep the previous size.
`mt-tabs` requires `position-identifier`, because extensions add their tabs through it.

### Keep the `content` slot

The `content` slot still works with the Administration `mt-tabs` and receives the name of the active item as `active`.

### Replace `is-vertical` and `align-right`

Use `vertical` instead of `is-vertical`.
`mt-tabs` has no replacement for `align-right`, so remove it.

## Removed Administration Twig blocks from legacy `sw-tabs` branches

The affected core Administration components use `mt-tabs` in their `v6.8.0.0` branches. Their legacy `sw-tabs` fallback branches have been removed. Extensions can no longer extend these areas through the removed Twig blocks. Custom tab entries need to migrate to the new `mt-tabs` item API or to the tab item data provided by the corresponding Administration component.

The legacy `sw-tabs` branches of `sw-meteor-page`, `sw-meteor-card`, `sw-extension-component-section`, `sw-cms-list`, `sw-generic-custom-entity-detail`, `sw-product-detail-variants`, `sw-users-permissions-role-detail` and `sw-settings-usage-data` have been removed as well.
They contain no Twig blocks, but overrides that rely on their `sw-tabs` markup need to move to the `mt-tabs` items.
`sw-tabs-item` children in the `page-tabs` slot of `sw-meteor-page` and in the `tabs` slot of `sw-meteor-card` keep working, because both components convert them into `mt-tabs` items.

The following Twig blocks have been removed:

- `src/Administration/Resources/app/administration/src/app/component/form/sw-custom-field-set-renderer/sw-custom-field-set-renderer.html.twig`
  - `sw_custom_field_set_renderer_card_tabs`
  - `sw_custom_field_set_renderer_card_tabs_content`
  - `sw_custom_field_set_renderer_card_form_renderer`
- `src/Administration/Resources/app/administration/src/app/component/media/sw-media-modal-folder-settings/sw-media-modal-folder-settings.html.twig`
  - `sw_media_modal_folder_settings_tab_item_settings`
  - `sw_media_modal_folder_settings_tab_item_thumbnails`
  - `sw_media_modal_folder_settings_tab_content_settings`
  - `sw_media_modal_folder_settings_name_field`
  - `sw_media_modal_folder_settings_default_folder`
  - `sw_media_modal_folder_settings_tab_content_thumbnails`
  - `sw_media_modal_folder_settings_tab_content_thumbnails_left_container`
  - `sw_media_modal_folder_settings_inherit_settings_field`
  - `sw_media_modal_folder_settings_generate_thumbnails_field`
  - `sw_media_modal_folder_settings_keep_proportions_field`
  - `sw_media_modal_folder_settings_thumbnails_quality_field`
  - `sw_media_modal_folder_settings_tab_content_thumbnails_right_container`
  - `sw_media_modal_folder_settings_thumbnail_list_caption`
  - `sw_media_modal_folder_settings_thumbnail_list_container`
  - `sw_media_modal_folder_settings_thumbnail_list`
  - `sw_media_modal_folder_settings_thumbnail_size`
  - `sw_media_modal_folder_settings_thumbnail_size_switch`
  - `sw_media_modal_folder_settings_thumbnail_size_delete_button`
- `src/Administration/Resources/app/administration/src/module/sw-category/component/sw-category-view/sw-category-view.html.twig`
  - `sw_category_view_tabs_general`
  - `sw_category_view_tabs_products`
  - `sw_category_view_tabs_cms`
  - `sw_category_view_tabs_seo`
- `src/Administration/Resources/app/administration/src/module/sw-category/component/sw-landing-page-view/sw-landing-page-view.html.twig`
  - `sw_landing_page_view_tabs_general`
  - `sw_landing_page_view_tabs_cms`
- `src/Administration/Resources/app/administration/src/module/sw-cms/component/sw-cms-layout-assignment-modal/sw-cms-layout-assignment-modal.html.twig`
  - `sw_cms_layout_assignment_modal_tab_categories`
  - `sw_cms_layout_assignment_modal_tab_shop_pages`
  - `sw_cms_layout_assignment_modal_tab_landing_pages`
  - `sw_cms_layout_assignment_modal_landing_page_select`
  - `sw_cms_layout_assignment_modal_landing_page_select_field`
  - `sw_cms_layout_assignment_modal_category_select`
  - `sw_cms_layout_assignment_modal_category_select_field`
  - `sw_cms_layout_assignment_modal_shop_pages_select`
  - `sw_cms_layout_assignment_modal_shop_pages_select_sales_channel_field`
  - `sw_cms_layout_assignment_modal_shop_pages_select_field`
  - `sw_cms_layout_assignment_modal_product_detail_pages_select`
  - `sw_entity_many_to_many_assignment_card_select`
  - `sw_cms_layout_assignment_modal_product_detail_pages_column_name`
  - `sw_cms_layout_assignment_modal_product_detail_pages_column_manufacturer`
  - `sw_cms_layout_assignment_modal_product_detail_pages_empty_state`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/buy-box/config/sw-cms-el-config-buy-box.html.twig`
  - `sw_cms_element_buy_box_config_tab_content`
  - `sw_cms_element_buy_box_config_tab_option`
  - `sw_cms_element_buy_box_config_content_warning`
  - `sw_cms_element_buy_box_config_product_select`
  - `sw_cms_element_buy_box_config_product_selection_label`
  - `sw_cms_element_buy_box_config_product_variant_label`
  - `sw_cms_element_buy_box_config_product_select_result_item`
  - `sw_cms_element_buy_box_config_product_select_result_item_inner`
  - `sw_entity_single_select_base_results_list_result_label`
  - `sw_cms_element_buy_box_config_options`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/cross-selling/config/sw-cms-el-config-cross-selling.html.twig`
  - `sw_cms_element_cross_selling_config_tab_content`
  - `sw_cms_element_cross_selling_config_tab_options`
  - `sw_cms_element_cross_selling_config_content`
  - `sw_cms_element_cross_selling_config_content_warning_text`
  - `sw_cms_element_cross_selling_config_content_products`
  - `sw_cms_element_cross_selling_config_content_products_selection_label`
  - `sw_entity_single_select_variant_selected_item`
  - `sw_cms_element_cross_selling_config_content_products_select_result_item`
  - `sw_entity_single_select_variant_result_item`
  - `sw_cms_element_cross_selling_config_content_products_select_result_item_inner`
  - `sw_entity_single_select_base_results_list_result_label`
  - `sw_cms_element_cross_selling_config_options`
  - `sw_cms_element_cross_selling_config_options_box_layout`
  - `sw_cms_element_cross_selling_config_options_display_mode`
  - `sw_cms_element_cross_selling_config_options_min_width`
  - `sw_cms_element_cross_selling_config_options_speed`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/form/config/sw-cms-el-config-form.html.twig`
  - `sw_cms_el_config_form_tab_content`
  - `sw_cms_el_form_config_tab_options`
  - `sw_cms_el_form_config_content`
  - `sw_cms_el_form_config_content_form_type`
  - `sw_cms_el_form_config_content_form_title`
  - `sw_cms_el_form_config_content_form_confirmation_text`
  - `sw_cms_el_form_config_options`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/image-gallery/config/sw-cms-el-config-image-gallery.html.twig`
  - `sw_cms_element_image_gallery_config_tab_content`
  - `sw_cms_element_image_gallery_config_tab_options`
  - `sw_cms_element_image_gallery_config_content`
  - `sw_cms_element_image_gallery_config_media_selection`
  - `sw_cms_element_image_gallery_config_media_list_selection`
  - `sw_cms_element_image_gallery_config_media_mapping_preview`
  - `sw_cms_element_image_gallery_config_media_preview_list`
  - `sw_cms_element_image_gallery_config_media_preview_item`
  - `sw_cms_element_image_gallery_config_media_preview_info`
  - `sw_cms_element_image_gallery_config_media_upload_listener`
  - `sw_cms_element_image_gallery_config_media_modal`
  - `sw_cms_element_image_gallery_config_settings`
  - `sw_cms_element_image_gallery_config_settings_display_mode`
  - `sw_cms_element_image_gallery_config_settings_display_mode_select`
  - `sw_cms_element_image_gallery_config_settings_min_height`
  - `sw_cms_element_image_gallery_config_settings_vertical_align`
  - `sw_cms_element_image_gallery_config_settings_navigation`
  - `sw_cms_element_image_gallery_config_settings_navigation_arrow_position`
  - `sw_cms_element_image_gallery_config_settings_navigation_dots_position`
  - `sw_cms_element_image_gallery_config_settings_navigation_preview_position`
  - `sw_cms_element_image_gallery_config_settings_zoom_toggles`
  - `sw_cms_element_image_gallery_config_settings_toggle_zoom`
  - `sw_cms_element_image_gallery_config_settings_toggle_fullscreen`
  - `sw_cms_element_image_gallery_config_settings_aspect_ratio_magnifier_over_gallery_toggles`
  - `sw_cms_element_image_gallery_config_settings_toggle_keep_aspect_ratio_on_zoom`
  - `sw_cms_element_image_gallery_config_settings_toggle_magnifier_over_gallery`
  - `sw_cms_element_image_gallery_config_settings_use_fetch_priority_on_first_item`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/image-slider/config/sw-cms-el-config-image-slider.html.twig`
  - `sw_cms_element_image_slider_config_tab_content`
  - `sw_cms_element_image_slider_config_tab_options`
  - `sw_cms_element_image_slider_config_content`
  - `sw_cms_element_image_slider_config_media_selection`
  - `sw_cms_element_image_slider_config_media_upload_listener`
  - `sw_cms_element_image_slider_config_media_modal`
  - `sw_cms_element_image_slider_config_settings`
  - `sw_cms_element_image_slider_config_settings_display_mode`
  - `sw_cms_element_image_gallery_config_settings_display_mode`
  - `sw_cms_element_image_slider_config_settings_display_mode_select`
  - `sw_cms_element_image_gallery_config_settings_display_mode_select`
  - `sw_cms_element_image_slider_config_settings_min_height`
  - `sw_cms_element_image_gallery_config_settings_min_height`
  - `sw_cms_element_image_slider_config_settings_vertical_align`
  - `sw_cms_element_image_gallery_config_settings_vertical_align`
  - `sw_cms_element_image_slider_config_settings_navigation`
  - `sw_cms_element_image_slider_config_settings_navigation_arrow_position`
  - `sw_cms_element_image_slider_config_settings_navigation_dots_position`
  - `sw_cms_element_image_slider_config_settings_speed`
  - `sw_cms_element_image_slider_config_settings_auto_slide`
  - `sw_cms_element_image_slider_config_settings_autoplay_timeout`
  - `sw_cms_element_image_slider_config_settings_use_fetch_priority_on_first_item`
  - `sw_cms_element_image_slider_config_settings_links`
  - `sw_cms_element_image_slider_config_settings_link_url`
  - `sw_cms_element_image_slider_config_settings_link_aria_label`
  - `sw_cms_element_image_slider_config_settings_link_target`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/product-description-reviews/config/sw-cms-el-config-product-description-reviews.html.twig`
  - `sw_cms_element_product_description_reviews_config_tab_content`
  - `sw_cms_element_product_description_reviews_config_tab_options`
  - `sw_cms_element_product_description_reviews_config_content`
  - `sw_cms_element_product_description_reviews_warning`
  - `sw_cms_element_product_description_reviews_config_product_select`
  - `sw_cms_element_product_description_reviews_config_product_selection_label`
  - `sw_entity_single_select_variant_selected_item`
  - `sw_cms_element_product_description_reviews_config_product_select_result_item`
  - `sw_entity_single_select_variant_result_item`
  - `sw_cms_element_product_description_reviews_config_product_select_result_item_inner`
  - `sw_entity_single_select_base_results_list_result_label`
  - `sw_cms_el_product_description_rating_config_options`
  - `sw_cms_el_product_description_rating_config_options_alignment`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/product-listing/config/sw-cms-el-config-product-listing.html.twig`
  - `sw_cms_element_product_listing_config_layout_select`
  - `sw_cms_element_product_listing_config_info`
  - `sw_cms_element_product_listing_config_show_sorting`
  - `sw_cms_element_product_listing_config_use_default_sorting`
  - `sw_cms_element_product_listing_config_default_sorting`
  - `sw_cms_element_product_listing_config_available_sortings`
  - `sw_entity_multi_select_base_results_list_result_label`
  - `sw_cms_element_product_listing_config_sorting_grid`
  - `sw_cms_element_product_listing_config_filter_info`
  - `sw_cms_element_product_listing_config_filter_by_wrapper`
  - `sw_cms_element_product_listing_config_filter_by_manufacturer`
  - `sw_cms_element_product_listing_config_filter_by_rating`
  - `sw_cms_element_product_listing_config_filter_by_price`
  - `sw_cms_element_product_listing_config_filter_for_free_shipping`
  - `sw_cms_element_product_listing_config_filter_properties_wrapper`
  - `sw_cms_element_product_listing_config_filter_spacer`
  - `sw_cms_element_product_listing_config_filter_properties_as_filter`
  - `sw_cms_element_product_listing_config_filter_properties_as_filter_switch`
  - `sw_cms_element_product_listing_config_filter_properties_as_filter_info_text`
  - `sw_cms_element_product_listing_config_filter_property_search`
  - `sw_cms_element_product_listing_config_filter_property_grid`
  - `sw_cms_element_product_listing_config_filter_property_grid_columns`
  - `sw_cms_element_product_listing_config_filter_property_grid_column_status`
  - `sw_cms_element_product_listing_config_filter_property_grid_pagination`
  - `sw_cms_element_product_listing_config_filter_empty_state`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/product-slider/config/sw-cms-el-config-product-slider.html.twig`
  - `sw_cms_element_product_slider_config_tab_content`
  - `sw_cms_element_product_slider_config_tab_options`
  - `sw_cms_element_product_slider_config_content`
  - `sw_cms_element_product_slider_config_content_title`
  - `sw_cms_element_product_slider_config_content_product_assignment_type`
  - `sw_cms_element_product_slider_config_content_product_stream_select`
  - `sw_cms_element_product_slider_config_content_product_stream_performance_hint`
  - `sw_cms_element_product_slider_config_content_product_stream_sorting`
  - `sw_cms_element_product_slider_config_content_product_stream_limit`
  - `sw_cms_element_product_slider_config_content_product_stream_preview_link`
  - `sw_cms_element_product_slider_config_content_products`
  - `sw_cms_element_product_slider_config_content_products_selection_label`
  - `sw_cms_element_product_slider_config_content_products_select_result_item`
  - `sw_cms_element_product_slider_config_content_products_select_result_item_inner`
  - `sw_entity_single_select_base_results_list_result_label`
  - `sw_cms_element_product_slider_config_settings`
  - `sw_cms_element_product_slider_config_settings_display_mode`
  - `sw_cms_element_product_slider_config_settings_min_width`
  - `sw_cms_element_product_slider_config_settings_vertical_align`
  - `sw_cms_element_product_slider_config_settings_box_layout`
  - `sw_cms_element_product_slider_config_settings_border`
  - `sw_cms_element_product_slider_config_settings_navigation_arrows`
  - `sw_cms_element_product_slider_config_settings_speed`
  - `sw_cms_element_product_slider_config_settings_rotate`
  - `sw_cms_element_product_slider_config_settings_autoplay_timeout`
- `src/Administration/Resources/app/administration/src/module/sw-cms/elements/text/config/sw-cms-el-config-text.html.twig`
  - `sw_cms_el_config_text_tab_content`
  - `sw_cms_el_text_config_tab_options`
  - `sw_cms_el_text_config_content`
  - `sw_cms_el_text_config_settings`
  - `sw_cms_el_text_config_settings_vertical_align`
- `src/Administration/Resources/app/administration/src/module/sw-customer/page/sw-customer-detail/sw-customer-detail.html.twig`
  - `sw_customer_detail_content_tab_general`
  - `sw_customer_detail_content_tab_addresses`
  - `sw_customer_detail_content_tab_order`
  - `sw_customer_detail_content_tab_after`
- `src/Administration/Resources/app/administration/src/module/sw-flow/component/modals/sw-flow-rule-modal/sw-flow-rule-modal.html.twig`
  - `sw_flow_rule_headers`
  - `sw_flow_rule_modal_tab_detail`
  - `sw_flow_rule_modal_tab_rule`
  - `sw_flow_rule_modal_content`
  - `sw_flow_rule_modal_tab_detail_content`
  - `sw_flow_rule_modal_detail_name`
  - `sw_flow_rule_modal_detail_priority`
  - `sw_flow_rule_modal_detail_description`
  - `sw_flow_rule_modal_detail_type`
  - `sw_flow_rule_modal_tab_rule_content`
  - `sw_flow_rule_modal_conditions_card`
- `src/Administration/Resources/app/administration/src/module/sw-flow/page/sw-flow-detail/sw-flow-detail.html.twig`
  - `sw_flow_tabs_header_general`
  - `sw_flow_tabs_header_builder`
  - `sw_flow_tabs_header_extension`
- `src/Administration/Resources/app/administration/src/module/sw-flow/page/sw-flow-index/sw-flow-index.html.twig`
  - `sw_flow_tabs_header_extension`
- `src/Administration/Resources/app/administration/src/module/sw-import-export/component/sw-import-export-edit-profile-modal/sw-import-export-edit-profile-modal.html.twig`
  - `sw_import_export_edit_profile_modal_tabs_general`
  - `sw_import_export_edit_profile_modal_tabs_field_mappings`
  - `sw_import_export_edit_profile_modal_tabs_field_advanced`
  - `sw_import_export_edit_profile_modal_tabs_general_import_settings`
  - `sw_import_export_edit_profile_modal_tabs_mappings`
  - `sw_import_export_edit_profile_modal_tabs_mappings_text`
  - `sw_import_export_edit_profile_modal_tabs_mappings_mapping`
  - `sw_import_export_edit_profile_modal_tabs_advanced`
  - `sw_import_export_edit_profile_modal_tabs_advanced_text`
  - `sw_import_export_edit_profile_modal_tabs_advanced_identifiers`
- `src/Administration/Resources/app/administration/src/module/sw-import-export/page/sw-import-export/sw-import-export.html.twig`
  - `sw_import_export_tabs_import`
  - `sw_import_export_tabs_export`
  - `sw_import_export_tabs_profiles`
- `src/Administration/Resources/app/administration/src/module/sw-media/component/sw-media-modal-v2/sw-media-modal-v2.html.twig`
  - `sw_media_modal_v2_tab_items`
  - `sw_media_modal_v2_tab_item_library`
  - `sw_media_modal_v2_tab_item_upload`
  - `sw_media_modal_v2_tab_content`
  - `sw_media_modal_v2_tab_content_library`
  - `sw_media_modal_v2_navigation_and_search`
  - `sw_media_modal_v2_folder_breadcrumbs`
  - `sw_media_modal_v2_search_field`
  - `sw_media_modal_v2_media_library`
  - `sw_media_modal_v2_tab_content_upload`
  - `sw_media_modal_v2_upload_component`
  - `sw_media_modal_v2_uploaded_items`
- `src/Administration/Resources/app/administration/src/module/sw-order/component/sw-order-address-modal/sw-order-address-modal.html.twig`
  - `sw_order_address_modal_tabs`
  - `sw_order_address_modal_tab_edit_address`
  - `sw_order_address_modal_tab_select_address`
  - `sw_order_address_modal_tabs_content`
  - `sw_order_address_modal_tabs_content_edit_address`
  - `sw_order_address_modal_tabs_content_select_address`
- `src/Administration/Resources/app/administration/src/module/sw-order/component/sw-order-create-initial-modal/sw-order-create-initial-modal.html.twig`
  - `sw_order_create_modal_tabs_customer`
  - `sw_order_create_modal_tabs_products`
  - `sw_order_create_modal_tabs_options`
  - `sw_order_create_modal_tabs_extension`
  - `sw_order_create_modal_tabs_content`
  - `sw_order_create_modal_tabs_content_customer`
  - `sw_order_create_modal_tabs_content_products`
  - `sw_order_create_modal_tabs_content_options`
- `src/Administration/Resources/app/administration/src/module/sw-order/component/sw-order-new-customer-modal/sw-order-new-customer-modal.html.twig`
  - `sw_order_new_customer_modal_tabs_details`
  - `sw_order_new_customer_modal_tabs_billing`
  - `sw_order_new_customer_modal_tabs_shipping`
  - `sw_order_new_customer_modal_content_details`
  - `sw_order_new_customer_modal_content_details_guest`
  - `sw_order_new_customer_modal_content_details_form`
  - `sw_order_new_customer_modal_content_shipping`
  - `sw_order_new_customer_modal_content_shipping_same_billing`
  - `sw_order_new_customer_modal_content_shipping_form`
  - `sw_order_new_customer_modal_content_billing`
  - `sw_order_new_customer_modal_content_billing_form`
- `src/Administration/Resources/app/administration/src/module/sw-order/page/sw-order-create/sw-order-create.html.twig`
  - `sw_order_create_content_tabs_general`
  - `sw_order_create_content_tabs_details`
- `src/Administration/Resources/app/administration/src/module/sw-order/page/sw-order-detail/sw-order-detail.html.twig`
  - `sw_order_detail_content_tabs_general`
  - `sw_order_detail_content_tabs_details`
  - `sw_order_detail_content_tabs_documents`
  - `sw_order_detail_content_tabs_extension`
- `src/Administration/Resources/app/administration/src/module/sw-product/component/sw-product-variants/sw-product-modal-delivery/sw-product-modal-delivery.html.twig`
  - `sw_product_modal_delivery_sidebar_tabs_items`
- `src/Administration/Resources/app/administration/src/module/sw-product/component/sw-product-variants/sw-product-modal-variant-generation/sw-product-modal-variant-generation.html.twig`
  - `sw_product_modal_variant_generation_sidebar_tabs_items`
  - `sw_product_modal_variant_generation_sidebar_tabs_item_options`
  - `sw_product_modal_variant_generation_sidebar_tabs_item_prices`
  - `sw_product_modal_variant_generation_sidebar_tabs_item_restrictions`
- `src/Administration/Resources/app/administration/src/module/sw-product/page/sw-product-detail/sw-product-detail.html.twig`
  - `sw_product_detail_content_tabs_general`
  - `sw_product_detail_content_tabs_specifications`
  - `sw_product_detail_content_tabs_advanced_prices`
  - `sw_product_detail_content_tabs_advanced_variants`
  - `sw_product_detail_content_tabs_layout`
  - `sw_product_detail_content_tabs_seo`
  - `sw_product_detail_content_tabs_cross_selling`
  - `sw_product_detail_content_tabs_reviews`
  - `sw_product_detail_content_tabs_additional`
- `src/Administration/Resources/app/administration/src/module/sw-profile/page/sw-profile-index/sw-profile-index.html.twig`
  - `sw_profile_index_tabs_item_general`
  - `sw_profile_index_tabs_item_search_preferences`
- `src/Administration/Resources/app/administration/src/module/sw-promotion-v2/page/sw-promotion-v2-detail/sw-promotion-v2-detail.html.twig`
  - `sw_promotion_v2_detail_content_tabs_general`
  - `sw_promotion_v2_detail_content_tabs_conditions`
  - `sw_promotion_v2_detail_content_tabs_discounts`
- `src/Administration/Resources/app/administration/src/module/sw-sales-channel/component/sw-sales-channel-products-assignment-modal/sw-sales-channel-products-assignment-modal.html.twig`
  - `sw_sales_channel_products_assignment_modal_tabs_single_products`
  - `sw_sales_channel_products_assignment_modal_tabs_categories`
  - `sw_sales_channel_products_assignment_modal_tab_dynamic_product_groups`
  - `sw_sales_channel_products_assignment_modal_tab_content_single_products`
  - `sw_sales_channel_products_assignment_modal_tab_content_categories`
  - `sw_sales_channel_products_assignment_modal_tab_content_dynamic_product_groups`
- `src/Administration/Resources/app/administration/src/module/sw-sales-channel/page/sw-sales-channel-detail/sw-sales-channel-detail.html.twig`
  - `sw_sales_channel_detail_content_tab_general`
  - `sw_sales_channel_detail_content_tab_product_export_insights`
  - `sw_sales_channel_detail_content_tab_products`
  - `sw_sales_channel_detail_content_tab_theme`
  - `sw_sales_channel_detail_content_tab_agentic_commerce_integration`
  - `sw_sales_channel_detail_content_tab_export_template`
  - `sw_sales_channel_detail_content_tab_product_comparison`
  - `sw_sales_channel_detail_content_tab_analytics`
- `src/Administration/Resources/app/administration/src/module/sw-settings-country/page/sw-settings-country-detail/sw-settings-country-detail.html.twig`
  - `sw_setting_country_tabs_setting`
  - `sw_setting_country_tabs_state`
  - `sw_setting_country_tabs_address_handling`
  - `sw_setting_country_tabs_extension`
- `src/Administration/Resources/app/administration/src/module/sw-settings-custom-field/component/sw-custom-field-translated-labels/sw-custom-field-translated-labels.html.twig`
  - `sw_custom_field_translated_labels_translated_tabs`
  - `sw_custom_field_translated_labels_translated_content`
  - `sw_custom_field_translated_labels_translated_content_field`
- `src/Administration/Resources/app/administration/src/module/sw-settings-logging/component/sw-settings-logging-entry-info/sw-settings-logging-entry-info.html.twig`
  - `sw_settings_logging_entry_info_tab_items`
  - `sw_settings_logging_entry_info_content`
  - `sw_settings_logging_entry_info_raw_content`
- `src/Administration/Resources/app/administration/src/module/sw-settings-rule/page/sw-settings-rule-detail/sw-settings-rule-detail.html.twig`
  - `sw_settings_rule_detail_tab_items`
- `src/Administration/Resources/app/administration/src/module/sw-settings-search/component/sw-settings-search-searchable-content/sw-settings-search-searchable-content.html.twig`
  - `sw_settings_search_searchable_content_general_tab_title`
  - `sw_settings_search_searchable_content_general_tab_item`
- `src/Administration/Resources/app/administration/src/module/sw-settings-search/page/sw-settings-search/sw-settings-search.html.twig`
  - `sw_setting_search_tabs_general`
  - `sw_setting_search_tabs_live_search`
  - `sw_setting_search_tabs_after`
- `src/Administration/Resources/app/administration/src/module/sw-settings-tag/component/sw-settings-tag-detail-modal/sw-settings-tag-detail-modal.html.twig`
  - `sw_settings_tag_detail_modal_tabs_general`
  - `sw_settings_tag_detail_modal_tabs_assignments`
  - `sw_settings_tag_detail_modal_tabs_general_tab`
  - `sw_settings_tag_detail_modal_tabs_assignments_tab`
- `src/Storefront/Resources/app/administration/src/modules/sw-theme-manager/page/sw-theme-manager-detail/sw-theme-manager-detail.html.twig`
  - `sw_theme_manager_detail_content_inheritance`
  - `sw_theme_manager_detail_content_inheritance_icon`
  - `sw_theme_manager_detail_content_inheritance_text`
  - `sw_theme_manager_detail_content_info`
  - `sw_theme_manager_detail_content_info_image`
  - `sw_theme_manager_detail_content_info_content`
  - `sw_theme_manager_detail_content_info_context_button`
  - `sw_theme_manager_detail_context_button_option_rename`
  - `sw_theme_manager_detail_context_button_option_create`
  - `sw_theme_manager_detail_context_button_option_reset`
  - `sw_theme_manager_detail_context_button_option_delete`
  - `sw_theme_manager_detail_content_areas`
  - `sw_theme_manager_detail_content_sections`
  - `sw_theme_manager_detail_content_fields`

## Removed deprecated Administration Twig blocks

The following Administration Twig blocks were deprecated in 6.7 and have been removed.

- `sw-settings-snippet-set-list`: the snippet sets are listed by an `sw-entity-listing` now.
  Extend `sw_settings_snippet_set_list_card_list_grid` instead of these blocks:
  - `sw_settings_snippet_set_list_card_title`
  - `sw_settings_snippet_set_list_card_list_container`
  - `sw_settings_snippet_set_list_card_list_container_header`
  - `sw_settings_snippet_set_list_card_list_container_header_btn_export`
  - `sw_settings_snippet_set_list_card_list_container_header_btn_edit_set`
  - `sw_settings_snippet_set_list_card_list_container_header_btn_split`
  - `sw_settings_snippet_set_list_card_list_container_header_btn_add_set`
  - `sw_settings_snippet_set_list_card_btn_copy_icon`
  - `sw_settings_snippet_set_list_card_list_btn_copy_split`
  - `sw_settings_snippet_set_list_card_btn_copy`
  - `sw_settings_snippet_set_list_card_copy_context_menu`
  - `sw_settings_snippet_set_list_card_copy_context_divider`
  - `sw_settings_snippet_set_list_card_copy_context_menu_items`
  - `sw_settings_snippet_set_list_card_list_grid_template`
  - `sw_settings_snippet_set_list_card_list_grid_column_name`
  - `sw_settings_snippet_set_list_card_list_grid_column_name_link`
  - `sw_settings_snippet_set_list_card_list_grid_column_name_editor`
  - `sw_settings_snippet_set_list_card_list_grid_column_changed`
  - `sw_settings_snippet_set_list_card_list_grid_column_changed_date`
  - `sw_settings_snippet_set_list_card_list_grid_column_base_file`
  - `sw_settings_snippet_set_list_card_list_grid_column_base_file_editor`
  - `sw_settings_snippet_set_list_card_list_grid_column_base_action`
  - `sw_settings_snippet_set_list_card_list_grid_column_base_action_buttons`
  - `sw_settings_snippet_set_list_card_list_grid_column_base_action_btn_edit`
  - `sw_settings_snippet_set_list_card_list_grid_column_base_action_btn_clone`
  - `sw_settings_snippet_set_list_card_list_grid_column_base_action_btn_delete`
  - `sw_settings_snippet_set_list_columns_delete_modal`
  - `sw_settings_snippet_set_list_delete_modal_confirm_delete_text`
  - `sw_settings_snippet_set_list_delete_modal_footer`
  - `sw_settings_snippet_set_list_delete_modal_cancel`
  - `sw_settings_snippet_set_list_delete_modal_confirm`
  - `sw_settings_snippet_set_list_columns_clone_modal`
  - `sw_settings_snippet_set_list_clone_modal_confirm_delete_text`
  - `sw_settings_snippet_set_list_clone_modal_footer`
  - `sw_settings_snippet_set_list_clone_modal_cancel`
  - `sw_settings_snippet_set_list_clone_modal_confirm`
  - `sw_settings_snippet_set_list_card_list_grid_pagination`
  - `sw_settings_snippet_set_list_card_list_grid_pagination_bar`
- `sw-settings-language-list`:
  - `sw_settings_language_list_smart_bar_header_amount`, without replacement
  - `sw_settings_language_list_content_list_column_id`, without replacement
  - `sw_settings_language_list_content_list_delete_confirm_action`: the confirmation is part of `sw_settings_language_list_delete_modal` now
  - the sidebar filter, without replacement: `sw_settings_language_list_grid_sidebar_filter`, `sw_settings_language_list_grid_sidebar_filter_header`, `sw_settings_language_list_grid_sidebar_filter_header_title`, `sw_settings_language_list_grid_sidebar_filter_header_icon`, `sw_settings_language_list_grid_sidebar_filter_header_icon_expanded`, `sw_settings_language_list_grid_sidebar_filter_header_icon_not_expanded`, `sw_settings_language_list_grid_sidebar_filter_content`, `sw_settings_language_list_grid_sidebar_filter_content_root_languages`, `sw_settings_language_list_grid_sidebar_filter_content_inherited_languages`
- `sw-settings-language-detail`: `sw_settings_language_detail_content_language_info`, without replacement, because the language info banner is no longer shown
- `sw-settings-search-excluded-search-terms`: `sw_settings_search_excluded_search_terms_empty_state_image`, extend `sw_settings_search_excluded_search_terms_empty_state` instead
- `sw-settings-search-live-search`: `sw_settings_search_view_live_search_search_icon_wrapper` and `sw_settings_search_view_live_search_search_icon`, extend `sw_settings_search_view_live_search_input` instead
- `sw-settings-search-searchable-content`: `sw_settings_search_searchable_show_example` and `sw_settings_search_searchable_show_example_link_element` -> `sw_settings_search_searchable_show_example_link`
- `sw-settings-search-searchable-content-general`: `sw_settings_search_searchable_content_general_state_image`, extend `sw_settings_search_searchable_content_general_empty_state` instead
- `sw-settings-search-searchable-content-customfields`: `sw_settings_search_searchable_content_customfields_state_image`, extend `sw_settings_search_searchable_content_customfields_empty_state` instead
- `sw-settings-search-search-index`:
  - `sw_settings_search_search_index_warning_top` -> `sw_settings_search_search_index_warning_bottom`
  - `sw_settings_search_search_index_rebuild_progress_text`, extend `sw_settings_search_search_index_rebuild_progress_bar` instead, which shows the text as its label
- `sw-product-packaging-form`: the dimension fields moved to `sw-product-measurement-form`:
  - `sw_product_packaging_form_width_field` -> `sw_product_measurement_form_width_field`
  - `sw_product_packaging_form_height_field` -> `sw_product_measurement_form_height_field`
  - `sw_product_settings_form_length_field` -> `sw_product_measurement_form_length_field`
  - `sw_product_settings_form_weight_field` -> `sw_product_measurement_form_weight_field`
- `sw-bulk-edit-product`: `sw_bulk_edit_product_content_meansures_packaging_card` -> `sw_bulk_edit_product_content_measurement_card` or `sw_bulk_edit_product_content_selling_packaging_card`
- Empty state images and actions, which are props of `mt-empty-state` now.
  Extend the named empty state block instead:
  - `sw-property-search`: `sw_property_search_empty_image` -> `sw_property_search_empty`
  - `sw-product-properties`: `sw_product_properties_filled_state_body_empty_state_image` -> `sw_product_properties_filled_state_body_empty_state` and `sw_product_properties_empty_state_image` -> `sw_product_properties_empty_state`
  - `sw-sales-channel-detail-products`: `sw_sales_channel_detail_products_card_section_primary_image` -> `sw_sales_channel_detail_products_card_section_primary_empty_state` and `sw_sales_channel_detail_products_empty_state_image` -> `sw_sales_channel_detail_products_empty_state`
  - `sw-promotion-v2-list`: `sw_promotion_v2_list_empty_state_actions` -> `sw_promotion_v2_list_empty_state`
- `sw-promotion-v2-cart-condition-form`: `sw_promotion_v2_cart_condition_setgroup_card_title`, without replacement, because the set group title is the `title` property of the card.
  Extend `sw_promotion_v2_cart_condition_setgroup_card` instead.
- `sw-product-detail`: `sw_product_settings_mode`, without replacement.
  The `sw-product-settings-mode` component and its blocks are removed as well.
- `sw-promotion-v2-empty-state-hero`: the component and its blocks are removed without replacement.
- `sw-integration-list`: `sw_integration_list_introduction`, without replacement
- `sw-manufacturer-detail`: `sw_manufacturer_detail_sidebar`, without replacement
- `sw-settings-mailer`: `sw_settings_mailer_headline_agent`, without replacement
- `sw-import-export-new-profile-wizard-csv-page`: `sw_import_export_new_profile_wizard_csv_page_text`, extend `sw_import_export_new_profile_wizard_csv_page_csv_upload` instead
- `sw-import-export-view-import`: `sw_import_export_view_import_activity_title`, extend `sw_import_export_view_import_activity` instead, whose card shows the title
- `sw-import-export-view-export`: `sw_import_export_view_export_activity_title`, extend `sw_import_export_view_export_activity` instead, whose card shows the title
- `sw-mail-template-index`: `sw_mail_template_list_content_card`.
  The page renders `sw-mail-template-list` and `sw-mail-header-footer-list` in `sw_mail_template_list_router_view` now, override these components instead.
- `sw-order-line-items-grid-sales-channel`: `sw_order_line_items_grid_sales_channel_line_item_filter`, its content moved into `sw_order_line_items_grid_sales_channel_header`
- `sw-order-detail-details`:
  - `sw_order_detail_details_shipping_costs` -> `sw_order_detail_general_line_items_summary_shipping_cost` in `sw-order-detail-general`
  - `sw_order_detail_details_order_promotion`, without replacement

## Removed translation of import/export profile label

The translation of the import/export profile label has been removed.
Profiles are now identified and displayed only by their technical name.

- The following Twig blocks have been removed:
  - `sw_import_export_edit_profile_general_container_name` (`sw-import-export-edit-profile-general.html.twig`)
  - `sw_import_export_view_profile_profiles_listing_column_label` (`sw-import-export-view-profiles.html.twig`)
  - `sw_import_export_language_switch` (`sw-import-export.html.twig`)

## Removed admin notification entity + related classes

You should update your code to reference the new classes:

* `Shopware\Core\Framework\Notification\NotificationCollection`
* `Shopware\Core\Framework\Notification\NotificationDefinition`
* `Shopware\Core\Framework\Notification\NotificationEntity`

The old classes are removed:

* `Shopware\Administration\Notification\NotificationCollection`
* `Shopware\Administration\Notification\NotificationDefinition`
* `Shopware\Administration\Notification\NotificationEntity`

## Removed notification controller

`\Shopware\Administration\Controller\NotificationController` has been moved to core: `\Shopware\Core\Framework\Notification\Api\NotificationController` - if you type hint on this class, please refactor, it is now internal.
The HTTP route is still the same. The old class has been removed.

## Removed Elasticsearch search configuration loader alias

`Shopware\Elasticsearch\Product\SearchConfigLoader` was removed.
Use `Shopware\Core\Framework\DataAbstractionLayer\Search\SearchConfigLoader` instead.

## Removed asset service alias

`Shopware\Core\Framework\Plugin\Util\AssetService` was removed.
The canonical `Shopware\Core\Framework\Adapter\Asset\AssetService` is now internal and must not be used as an extension dependency.

## The `snippets` property of `Shopware.Module.register()` is removed

`Shopware.Module.register()` no longer accepts a `snippets` property, and registering a module that still passes it throws an error.

The server already loads the Administration snippets of an active plugin in 6.7, so remove the property and the imports only it used.
It finds JSON files named after the language (`de.json`) or the locale (`de-DE.json`) in any folder below `Resources/app/administration/src` and `Resources/app/meteor-app`, except `node_modules` and hidden folders.

The snippets go missing after removing the property when they are:

- inline objects, JS modules or files with other names, such as `de_DE.json` or `messages.de-DE.json`,
- files registered for another locale than their name, such as `'de-CH': deDE`,
- files outside of these folders, such as `Resources/app/administration/snippet/de-DE.json`.

Move such snippets into files the server finds first.

## Removal of snippets

The following option snippets of the rule builder were removed.
Use the keys of `global.sw-condition-generic` instead:

| Removed key | Replacement |
|---|---|
| `global.sw-condition.condition.cartTaxDisplay.gross` | `global.sw-condition-generic.cartTaxDisplay.taxDisplay.options.gross` |
| `global.sw-condition.condition.cartTaxDisplay.net` | `global.sw-condition-generic.cartTaxDisplay.taxDisplay.options.net` |
| `global.sw-condition.condition.lineItemOfTypeRule.product` | `global.sw-condition-generic.cartLineItemOfType.lineItemType.options.product` |
| `global.sw-condition.condition.lineItemOfTypeRule.discount_surcharge` | `global.sw-condition-generic.cartLineItemOfType.lineItemType.options.promotion` |
| `global.sw-condition.condition.promotionCodeOfTypeRule.global` | `global.sw-condition-generic.promotionCodeOfType.promotionCodeType.options.global` |
| `global.sw-condition.condition.promotionCodeOfTypeRule.fixed` | `global.sw-condition-generic.promotionCodeOfType.promotionCodeType.options.fixed` |
| `global.sw-condition.condition.promotionCodeOfTypeRule.individual` | `global.sw-condition-generic.promotionCodeOfType.promotionCodeType.options.individual` |

`global.sw-condition.condition.cartTaxDisplay.label`, `global.sw-condition.condition.lineItemOfTypeRule.label` and `global.sw-condition.condition.dayOfWeekRule` stay, because the rule builder still uses them.

The following keys were removed in 6.7.17.0 already:

| Removed key | Replacement |
|---|---|
| `sw-settings-customer-group.detail.fieldDisplayGrossLabel` | `sw-settings-customer-group.detail.taxDisplay.label` |
| `sw-ui-shell-update-2026-modal.pages.darkMode.profileSettingsLink` | `sw-ui-shell-update-2026-modal.profileSettingsLink` |
| `sw-app.component.sw-app-wrong-app-url-modal.explanationHeader` | No replacement |
| `sw-app.component.sw-app-wrong-app-url-modal.textDetails` | No replacement |

## The following template blocks of the newsletter recipient filter have been removed
* `sw_newsletter_recipient_list_sidebar_filter_status_not_set`
* `sw_newsletter_recipient_list_sidebar_filter_status_direct`
* `sw_newsletter_recipient_list_sidebar_filter_status_opt_in`
* `sw_newsletter_recipient_list_sidebar_filter_status_opt_out`

Use the parent blocks instead

## Removement of component sw-newsletter-recipient-filter-switch
`administration/src/module/sw-newsletter-recipient/component/sw-newsletter-recipient-filter-switch` are removed without replacement

## File accessibility changed from public to private
* `administration/src/module/sw-newsletter-recipient/page/sw-newsletter-recipient-list/index.js`
* `src/Storefront/Resources/app/administration/src/modules/sw-settings-storefront/index.js`
* `src/Storefront/Resources/app/administration/src/modules/sw-settings-storefront/page/sw-settings-storefront-index/index.js`

## Removal of component sw-settings-storefront-configuration
`sw-settings-storefront-configuration` is removed without replacement.
The Storefront settings Administration page owns its settings fields directly.

## Removal of component `sw-order-user-card`

`sw-order-user-card` was removed without replacement, as no Administration page used it anymore.
The order pages show the customer data in `sw-order-general-info`, `sw-order-detail-details` and `sw-order-create-details-header`; move overrides of `sw-order-user-card` to these components.

## The following template blocks have been replaced due to typos or misleading names:

The new names already exist in 6.7.17.0.

* `sw_condiiton_date_range_field_to_date` -> `sw_condition_date_range_field_to_date`
* `sw_cms_detail_stage_empty_stade_content` -> `sw_cms_detail_stage_empty_stage_content`
* `sw_settings_listing_option_base_smart_content` -> `sw_settings_listing_option_base_content`
* `sw_settings_listing_option_base_smart_content_general_info` -> `sw_settings_listing_option_base_content_general_info`
* `sw_settings_listing_option_base_smart_bar_actions_grid` -> `sw_settings_listing_option_base_content_criteria_grid`
* `sw_settings_listing_option_base_smart_bar_actions_grid_delete_modal` -> `sw_settings_listing_option_base_content_delete_modal`
* `sw_settings_customer_group_detail_content_card_display_gross` -> `sw_settings_customer_group_detail_content_card_tax_display`
* `sw_product_stream_filter` -> `sw_condition_base` in `sw-product-stream-filter`, which inherits the block from `sw-condition-base`
* `sw_product_stream_filter_container` -> `sw_condition_base_content` in `sw-product-stream-filter`, which inherits the block from `sw-condition-base`

The following blocks have no replacement that renders in 6.7 and 6.8:

* `sw_settings_storefront_smtp_settings` in the Storefront component `sw-settings-storefront-index`: override `sw_settings_storefront_settings_icon_cache` and `sw_settings_storefront_settings_speculation_rules` instead.
* `sw_theme_manager_detail_sidebar`, `sw_theme_manager_detail_sidebar_media` and `sw_theme_manager_detail_sidebar_media_items` in the Storefront component `sw-theme-manager-detail`: the media sidebar was replaced by a media modal.
  Override `sw_theme_manager_detail_media_modal` instead.

## Removed .png and .jpg images

In favor of WebP the following images have been removed:

-   `administration/static/img/sw-login-background.png`
-   `administration/static/img/plugin-manager--login.png`
-   `administration/static/img/data-consent-background.png`
-   `administration/static/img/flowbuilder/ui-sample.png`
-   `administration/static/img/cms/preview_plant_small.jpg`
-   `administration/static/img/cms/preview_glasses_large.jpg`
-   `administration/static/img/cms/preview_page_default.png`
-   `administration/static/img/cms/preview_page_sidebar.png`
-   `administration/static/img/cms/preview_glasses_small.jpg`
-   `administration/static/img/cms/preview_youtube.jpg`
-   `administration/static/img/cms/preview_plant_large.jpg`
-   `administration/static/img/cms/preview_custom_entity_detail_default.png`
-   `administration/static/img/cms/preview_mountain_large.jpg`
-   `administration/static/img/cms/default_preview_product_detail.jpg`
-   `administration/static/img/cms/preview_custom_entity_detail_sidebar.png`
-   `administration/static/img/cms/preview_product_detail_sidebar.png`
-   `administration/static/img/cms/preview_product_detail_default.png`
-   `administration/static/img/cms/preview_product_list_default.png`
-   `administration/static/img/cms/preview_product_list_sidebar.png`
-   `administration/static/img/cms/preview_mountain_small.jpg`
-   `administration/static/img/cms/default_preview_product_list.jpg`
-   `administration/static/img/cms/preview_landingpage_sidebar.png`
-   `administration/static/img/cms/vimeo-icon.png`
-   `administration/static/img/cms/preview_landingpage_default.png`
-   `administration/static/img/cms/youtube-icon.png`
-   `administration/static/img/cms/preview_camera_small.jpg`
-   `administration/static/img/cms/preview_custom_entity_list_sidebar.png`
-   `administration/static/img/cms/preview_camera_large.jpg`
-   `administration/static/img/cms/preview_vimeo.jpg`
-   `administration/static/img/cms/preview_custom_entity_list_default.png`
-   `administration/static/img/theme/default_theme_preview.jpg`
-   `administration/static/fixtures/sw-login-background.png`
-   `administration/static/fixtures/sw-test-image.png`
-   `administration/static/fixtures/sw-login-background-2.png`
-   `administration/src/module/sw-login/page/index/assets/sw-login-background.png`
-   `administration/src/module/sw-settings-usage-data/component/sw-usage-data-consent-banner/assets/data-consent-background.png`

Update image references to their `.webp` equivalents.
For example instead of `administration/static/img/sw-login-background.png` use `administration/static/img/sw-login-background.webp`.
`cms/preview_youtube.jpg` and `cms/preview_vimeo.jpg` have no `.webp` version, use `cms/youtube-icon.webp` and `cms/vimeo-icon.webp` instead.
The `.webp` version of `sw-usage-data-consent-banner/assets/data-consent-background.png` is `administration/static/img/data-consent-background.webp`.

## Mail template component changes

The mail template index page now uses separate tabs for templates and headers/footers.

Changes in `sw-mail-template-list` and `sw-mail-header-footer-list`:
* `searchTerm` prop and watcher were removed
* `getList()` method: `searchTerm` variable was replaced with `this.term`
* `@page-change` handler now uses `onPageChange` directly

Changes in `sw-mail-template-index`:
* `onChangeLanguage` method now only calls `tabContent` ref

## Removal of increment-based message queue notifications

The indexing progress notifications in the Administration notification center have been removed without replacement.

**Removed components:**

- `WorkerNotificationListener` class and its exported constants `POLL_BACKGROUND_INTERVAL`, `POLL_FOREGROUND_INTERVAL` (`src/core/worker/worker-notification-listener.js`)
- `enableQueueStatsWorker` property from `Shopware.Context.app.config.adminWorker`
- `Shopware.WorkerNotification` with `register()`, `override()`, `remove()`, `getRegistry()` and `initialize()`
- the `workerNotification` factory of the container, `Shopware.Application.getContainer('factory').workerNotification` (`src/core/factory/worker-notification.factory.ts`), and its types `NotificationService` and `NotificationWorkerOptions`
- the middlewares the core registered for its messages: `DalIndexingMessage`, `EsIndexingMessage`, `generateThumbnailsMessage`, `PromotionIndexingMessage`, `ProductStreamIndexingMessage`, `CategoryIndexingMessage`, `MediaIndexingMessage`, `SalesChannelIndexingMessage`, `RuleIndexingMessage`, `ProductIndexingMessage`, `ElasticSearchIndexingMessage`, `ImportExportMessage`, `FlowIndexingMessage` and `NewsletterRecipientIndexingMessage`

Remove your own middlewares and the overrides or removals of the core ones.
For statistics of the message queue, use `Shopware.Service('messageStatsService').getStats()`, which reads `/api/_info/message-stats.json`.

</details>

## Document settings changes

We've restructured the document settings to make them more intuitive and user-friendly.

### Company information moved from document settings to Basic information

Document company data is now managed globally in the Administration under:

`Settings > Basic information > Company information`

This information is no longer configured per document type in `sw-settings-document-detail`.
Only document-specific display options such as `Company address`, `Return address`, and `Payment due date` remain in the document settings.

> [!IMPORTANT]
> Before or immediately after upgrading to 6.8, review and populate the new Company information section in Basic information.
> Document rendering now uses these global values as the source of truth for company data.

If your extension or customization previously:

- read company fields from document-specific configuration in `document_base_config.config`
- customized the old company-information UI in `sw-settings-document-detail`
- assumed company information could differ per document type

you need to migrate that logic to the global Basic information configuration instead.

The new company settings are stored as flat system-config entries under `core.basicInformation.*`, for example:

- `core.basicInformation.companyName`
- `core.basicInformation.companyStreet`
- `core.basicInformation.companyCountryId`
- `core.basicInformation.companyLogoId`

As part of this update, the following Administration component members have been removed without replacement:

* `src/module/sw-settings-document/page/sw-settings-document-list`:
  * computed `expandButtonClass`
  * computed `collapseButtonClass`
  * data property `sortBy`
* `src/module/sw-settings-document/page/sw-settings-document-detail`:
  * computed `countryRepository`
  * computed `documentTypeRepository`
  * computed `documentBaseConfigSalesChannelRepository`
  * data property `selectedType`
  * data property `isSaveSuccessful`
  * data property `isShowCountriesSelect`
  * method `loadAvailableSalesChannel()`
  * method `showOption()`

## Mail template preview component changes

The mail template preview modal was extracted into its own Administration component: `sw-mail-template-preview-modal`.

If you extend the legacy preview footer blocks in `sw-mail-template-detail`, migrate those customizations to the new component.
The following legacy blocks are removed in Shopware 6.8:

- `sw_mail_template_detail_preview_modal_footer`
- `sw_mail_template_detail_preview_modal_footer_cancel`

The following APIs of the old preview are removed as well:

- `mailService.testMailTemplate()`.
  Call `mailService.sendMailTemplate(recipient, recipient, mailTemplate, mailTemplateMedia, salesChannelId, true, documentIds, templateData, mailTemplateTypeId, mailTemplateId)` instead.
  Pass `templateData` explicitly, at least `{}`.
- `mailService.buildRenderPreview()` and the route `/api/_action/mail-template/build`.
  Use `mailService.previewMailTemplate(mailTemplateId, entities, templateData, salesChannelId)` for a saved template or `mailService.simulateMailTemplate(templateParts, eventName, salesChannelId)` for unsaved content.
- the computed `hasTemplateData` and the methods `mailPreviewContent()` and `replaceContent()` of `sw-mail-template-detail`, without replacement.
  The preview is rendered on the server by `simulateMailPreview()` and shown in `sw-mail-template-preview-modal`.

## `$tc` is deprecated

`$tc()`, the root instance `$tc()` and `Shopware.Snippet.tc()` were deprecated and are removed in 6.9.
Use `$t()` and `Shopware.Snippet.t()` instead, which select the plural form from a number argument as well.
The codemod `tc-translation` of `administration:upgrade-extensions` already rewrites them for 6.8, except in `{{ }}` interpolations of `.html.twig` templates.

## Deprecated unused methods in `sw-order-document-card`

- deprecated method `documentTypeAvailable()` in `src/Administration/Resources/app/administration/src/module/sw-order/component/sw-order-document-card/index.js` without replacement
- deprecated method `invoiceExists()` in `src/Administration/Resources/app/administration/src/module/sw-order/component/sw-order-document-card/index.js` without replacement

## Removed `sw-select-base.computePath()`

The deprecated `computePath()` method on the Administration component `sw-select-base` has been removed.
Use `Element.contains()` to check whether an event target belongs to the select root.

Before:

```javascript
const path = this.computePath(event);
const isInside = path.includes(this.$el);
```

After:

```javascript
const isInside = event.target instanceof Node && this.$el.contains(event.target);
```

## Removed `composer run admin:code-mods`

The `admin:code-mods` Composer script, the `code-mods` npm script and `code-mods.js` of the Administration have been removed.
Use `administration:upgrade-extensions` instead:

```bash
bin/console administration:upgrade-extensions -- --only=YourPlugin --target=6.8          # preview
bin/console administration:upgrade-extensions -- --only=YourPlugin --target=6.8 --write  # apply
```

The old options map to the new ones like this: `-p`/`--plugin-name` becomes `--only`, `-v`/`--shopware-version` becomes `--target`, `-r`/`--shopware-root` becomes `--project-root`, `--fix` becomes `--write`, and `-G`/`--ignore-git` becomes `--skip-git-check`.
`-s`/`--src` has no replacement, because the command finds the Administration source folders of an extension itself.
For 6.8, it also migrates code affected by the Administration changes in this file where it can, and writes a `TODO Codemod(6.8, <id>)` comment above every spot that needs manual work.

## Removed `sw-cms-layout-modal` grid selection methods

The computed property `gridPreSelection` and the method `selectInGrid()` of the Administration component `sw-cms-layout-modal` were deprecated and are removed.
The modal selects layouts with a Meteor radio group in both views and no longer uses the data grid's selection column.
Set `selectedPageObject` through `selectItem(page)` or `onSelectPage(pageId)` instead.

## Removed `sw-product-detail.loadLanguage()` and `languageCriteria`

The method `loadLanguage()` and the computed property `languageCriteria` of the Administration page `sw-product-detail` were deprecated and are removed.
The page no longer calls `loadLanguage()` on a language switch, because `Shopware.Context.api.language` is already loaded at startup and on every language switch.
Read `Shopware.Context.api.language` instead, and watch `Shopware.Context.api.languageId` to react to a language switch.

# Storefront

<details>

## Removal of CMS section background template variables

The Twig variables `sectionBgImg` and `sectionBgImgMode` in `storefront/page/content/detail.html.twig` were deprecated and are removed in 6.8.0.0.
The section background image is rendered through the `page_content_section_background_image` block.
Use `section.backgroundMedia` with `sw_thumbnails` and `section.backgroundMediaMode` instead.

## Removal of deprecated `ListingPlugin` properties

The following deprecated properties of the `ListingPlugin` class in `listing.plugin.js` carrying single elements have been removed and were replaced respectively by new properties carrying `NodeList`s:

- `_filterPanel` → `_filterPanels`
- `activeFilterContainer` → `activeFilterContainers`
- `ariaLiveContainer` → `ariaLiveContainers`

The fallback to `this.activeFilterContainer` in `ListingPlugin.createResetAllButton()` was removed.
Pass the target active-filter container explicitly with `createResetAllButton(activeFilterContainer)`.
Update custom overrides to accept the argument and forward it when calling `super.createResetAllButton(activeFilterContainer)`.

## Removal of deprecated `$offcanvas-zindex` SCSS variable

The custom offcanvas z-index SCSS variable `$offcanvas-zindex` has been removed. To override the offcanvas z-index or calculate your own z-index based on it, use the bootstrap variable `$zindex-offcanvas` instead.

## `ThemeService::compileTheme()` received a new optional `$notifyOnAsyncCompletion` parameter

`Shopware\Storefront\Theme\ThemeService::compileTheme()` received a new optional parameter `bool $notifyOnAsyncCompletion = true`. With asynchronous theme compilation, it controls whether the Administration user is notified once the compilation is completed. Call sites are not affected. Classes overriding this method had to add the parameter to keep a compatible signature:

Before:

```php
public function compileTheme(string $salesChannelId, string $themeId, Context $context, ?StorefrontPluginConfigurationCollection $configurationCollection = null, bool $withAssets = true): void
```

After:

```php
public function compileTheme(string $salesChannelId, string $themeId, Context $context, ?StorefrontPluginConfigurationCollection $configurationCollection = null, bool $withAssets = true, bool $notifyOnAsyncCompletion = true): void
```

## Removed `--no-cleanup` option of `theme:compile` and `theme:change`

The `--no-cleanup` option was removed from both commands. The commands no longer delete unused theme directories themselves, the `theme.delete_files` scheduled task does. Passing the option now fails with an unknown-option error, so drop it from deploy scripts.

## Footer collapse headlines and columns now use semantic elements

In `layout/footer/footer.html.twig`, the following nodes changed to semantic elements.

- Collapse section headlines: `<div role="heading">` became `<h2>`.
- Footer columns wrapper: `<div role="list">` became `<ul>` (`role="list"` is kept so Safari/VoiceOver still exposes it as a list).
- Footer column: `<div role="listitem">` became `<li>`.

## Removed `AbstractDomainLoader::load()` in favor of `loadDomains()`

`Shopware\Storefront\Framework\Routing\AbstractDomainLoader::load()` (and the `DomainLoader` / `CachedDomainLoader` implementations) have been removed. Use `loadDomains()` instead, which returns a `Shopware\Storefront\Framework\Routing\Struct\DomainCollection` of `Shopware\Storefront\Framework\Routing\Struct\DomainStruct` objects, keyed by domain URL, instead of `array<string, array<string, string>>`.

`loadDomains()` is now abstract. If you decorate `AbstractDomainLoader`, implement `loadDomains()` and return a `DomainCollection`. If you consume the result, look up entries via the collection (e.g. `$domains->get($url)`) and access the values as objects (e.g. `$domain->url`) instead of array keys (`$domains[$url]['url']`).

## Removed `AbstractCaptcha::isValid()` and `AbstractCaptcha::getViolations()` in favor of `validate()`

`Shopware\Storefront\Framework\Captcha\AbstractCaptcha::isValid()` and `getViolations()` have been removed. Implement the now abstract `validate(Request $request, array $captchaConfig): ConstraintViolationList` instead — an empty list means valid, a non-empty one is rendered as a form error. If your `isValid()` returned `false` without violations, return a violation whose code maps to an `error.*` snippet.

Throughout 6.7 the default `validate()` delegates to the deprecated pair, so a captcha extending `AbstractCaptcha` keeps working. A captcha extending a shipped captcha does not: those implement `validate()` themselves, so an override of only `isValid()`/`getViolations()` is silently ignored — migrate it now. Implement at least one of `validate()`/`isValid()`; the two defaults delegate to each other, so implementing neither recurses.

## Removal of inline microdata in favour of JSON-LD structured data

All inline microdata attributes (`itemscope`, `itemtype`, `itemprop`) have been removed from Storefront templates. Structured data is now emitted exclusively as JSON-LD via `<script type="application/ld+json">` tags in the document `<head>`.

The following templates no longer contain any microdata attributes:

| Template | What was removed |
|---|---|
| `base.html.twig` | `itemscope`/`itemtype="WebPage"` on `<html>` |
| `layout/meta.html.twig` | `layout_head_meta_tags_schema_webpage` block; `itemprop="name"` on `<title>` |
| `page/content/product-detail.html.twig` | `itemscope`/`itemtype="Product"` on the CMS wrapper |
| `component/buy-widget/buy-widget.html.twig` | Brand, dimensions, identifiers, Offer/AggregateOffer |
| `component/buy-widget/buy-widget-price.html.twig` | Tiered Offer rows |
| `component/delivery-information.html.twig` | Availability `<link>` tags |
| `component/wishlist/delivery-information.html.twig` | Availability `<link>` tags |
| `component/review/review-widget.html.twig` | `AggregateRating` |
| `component/review/review-item.html.twig` | `Review`, `Person` |
| `layout/breadcrumb.html.twig` | `BreadcrumbList` and `ListItem` |
| `layout/navbar/navbar.html.twig`, `categories.html.twig`, `content.html.twig` | `SiteNavigationElement` |
| `layout/navigation/offcanvas/*.html.twig` (5 files) | `SiteNavigationElement` |
| `element/cms-element-image-gallery.html.twig` | `itemprop="image"` / `itemprop="video"` |
| `element/cms-element-product-name.html.twig` | `itemprop="name"` |
| `component/product/description.html.twig` | `itemprop="description"` |
| `page/content/single-cms-page.html.twig` | `WebPage` on `<html>` |
| `page/error/error-maintenance.html.twig` | `WebPage` on `<html>` |

If your plugin or theme adds structured data by extending blocks in the templates above, migrate your overrides to the new JSON-LD template extension points described below.

## Cookie bar moved to the top of the page

The default cookie bar (block `base_cookie_permission`) has been moved from the bottom of the page to the top of the page (after the opening `<body>` element).

## New JSON-LD structured data block system

Structured data is now output from a set of dedicated templates under `storefront/layout/structured-data/`. Each template exposes two Twig blocks: an outer block containing the data-building logic, and an inner `_script` block containing the `<script>` tag output. The `JSON_LD_DATA` feature flag, which guarded the rollout, is now permanently active and has been removed.

The `<head>` of every page now includes the following blocks in `layout/meta.html.twig`:

- **`layout_head_json_ld_global`** — always rendered on every page; includes `json-ld-website.html.twig` (`WebSite` + `SearchAction`) and `json-ld-organization.html.twig` (`Organization`)
- **`layout_head_json_ld`** — page-specific; includes `json-ld-webpage.html.twig` (`WebPage`) and `json-ld-breadcrumb.html.twig` (`BreadcrumbList`) by default. Overridden per page type:
  - `page/product-detail/meta.html.twig` — adds `json-ld-product.html.twig` (`Product`) and sets `WebPage` type to `ProductPage`
  - `page/content/meta.html.twig` — adds `json-ld-item-list.html.twig` (`ItemList`) and sets `WebPage` type to `CollectionPage` (or `WebPage` for landing pages)
  - `page/search/meta.html.twig` — adds `json-ld-item-list.html.twig` and sets `WebPage` type to `SearchResultsPage`

To extend or replace a schema in a plugin or theme, use `sw_extends` on the relevant template and override the `_script` block. The data variable (`productData`, `orgData`, `webPageData`, etc.) built by the outer block is available inside the `_script` block:

```twig
{# MyPlugin/Resources/views/storefront/layout/structured-data/json-ld-product.html.twig #}
{% sw_extends '@Storefront/storefront/layout/structured-data/json-ld-product.html.twig' %}

{% block page_product_detail_json_ld_script %}
    {% set productData = productData|merge({'color': page.product.translated.customFields.my_color ?? null}) %}
    {{ parent() }}
{% endblock %}
```

## Removed block `page_product_detail_product_buy_button_label` from `@Storefront/storefront/component/product/card/action.html.twig`

The block `page_product_detail_product_buy_button_label` has been removed. Use `component_product_box_action_buy_button_label` instead.

## Deprecated `listing.beforeListPrice` / `listing.afterListPrice` snippets

The snippets `listing.beforeListPrice` and `listing.afterListPrice` for injecting markup around the list price are deprecated; their output is removed in 6.8.0. Use one of the following replacements instead:

- Without code, via system config: create a regular translation snippet with a custom key and enter that key in the new system config settings `core.listing.beforeListPriceSnippetKey` / `core.listing.afterListPriceSnippetKey` (Settings > Shop > Listing). The snippet content is rendered sanitized around every list price, per sales channel and language.
- In a theme or plugin: override the central template `@Storefront/storefront/component/product/list-price-affix.html.twig` (block `component_list_price_affix_content`, with `position` set to `before` or `after`) to inject markup into all list price displays at once.

To target a single display only, override the local Twig blocks instead:

- `buy-widget-price.html.twig`: `buy_widget_was_price_before` / `buy_widget_was_price_after`
- `block-price.html.twig`: `component_product_detail_block_list_price_before` / `component_product_detail_block_list_price_after`
- `price-unit.html.twig`: `component_product_box_main_price_before` / `component_product_box_main_price_after`

## TOS checkbox position update
The Terms of Service (TOS) was relocated to the bottom of the order confirmation page. The checkbox is now hidden by default due to not being necessary and replaced with a descriptive label, while its visibility can be controlled using the new configuration option `core.cart.showTosCheckbox`.

## Revocation checkbox position update
The revocation checkbox for digital products was relotaced to the bottom of the order confirmation page. The checkbox is now below the TOS checkbox

## Removal of hardcoded language flags

Hardcoded CSS language flags in `src/Storefront/Resources/app/storefront/src/scss/component/_flags.scss` were removed.

## Removal of `CheckoutProgressEvent` for Google Analytics

The `CheckoutProgressEvent` class in `src/Storefront/Resources/app/storefront/src/plugin/google-analytics/events/checkout-progress.event.js` was removed.

If your plugin or theme relies on the `checkout_progress` event for Google Analytics tracking, it will no longer fire after upgrading to 6.8.0.0.

Migrate to the GA4-compliant events `view_cart`, `add_shipping_info`, and `add_payment_info` instead.

## Removed exceptions

The following exceptions were removed:
* `\Shopware\Storefront\Framework\Media\Exception\MediaValidatorMissingException`
* `\Shopware\Storefront\Theme\Exception\InvalidThemeBundleException`

Use the respective factory methods of the following domain exceptions instead
* `\Shopware\Storefront\Framework\StorefrontFrameworkException`
* `\Shopware\Storefront\Theme\Exception\ThemeException`

## Removal of DomAccess Helper

We removed DomAccess Helper, because it does not add much value compared to native browser APIs and to reduce Shopware specific code complexity.
You simply replace its usage with the corresponding native methods.
Here are some RegEx to help you:

### hasAttribute()

**RegEx**: `DomAccess\.hasAttribute\(\s*([^,]+)\s*,\s*([^,)]+)(?:,\s*[^)]+)?\)`
**Replacement**: `$1.hasAttribute($2)`

### getAttribute()

**RegEx**: `DomAccess\.getAttribute\(\s*([^,]+)\s*,\s*([^,)]+)(?:,\s*[^)]+)?\)`
**Replacement**: `$1.getAttribute($2)`

### getDataAttribute()

**RegEx**: `DomAccess\.getDataAttribute\(\s*([^,]+)\s*,\s*([^,)]+)(?:,\s*[^)]+)?\)`
**Replacement**: `$1.getAttribute($2)`

### querySelector()

**RegEx**: ``DomAccess\.querySelector\(\s*([^,]+)\s*,\s*((?:`[^`]*`|'[^']*'|"[^"]*")|[^,)]+)(?:,\s*[^)]+)?\)``
**Replacement**: `$1.querySelector($2)`

### querySelectorAll()

**RegEx**: ``DomAccess\.querySelectorAll\(\s*([^,]+)\s*,\s*((?:`[^`]*`|'[^']*'|"[^"]*")|[^,)]+)(?:,\s*[^)]+)?\)``
**Replacement**: `$1.querySelectorAll($2)`

### getFocusableElements()

This method was moved to FocusHandler Helper. Use this instead.

```JavaScript
const focusableElements = window.focusHandler.getFocusableElements();
```

### getFirstFocusableElement()

This method was moved to FocusHandler Helper. Use this instead.

```JavaScript
const firstFocusableEl = window.focusHandler.getFirstFocusableElement();
```

### getLastFocusableElement()

This method was moved to FocusHandler Helper. Use this instead.

```JavaScript
const lastFocusableEl = window.focusHandler.getLastFocusableElement();
```

## Invalid locale codes no longer supported

Passing invalid locale codes (esp non localized two letter codes like "US") to the default `format_number` and `format_currency` twig filters will now throw an error.
Please use the proper localized codes like "en-US" instead.
Additionally, you should use the Shopware specific `currency`, instead of the native `format_currency` filter, to already handle configured rounding etc.

## Remove route `widgets.account.order.detail`

Remove all references to `widgets.account.order.detail` and ensure that affected components handle navigation and display correctly

## Removed `@Storefront/storefront/component/checkout/cart-alerts.html.twig`

Remove all references to `@Storefront/storefront/component/checkout/cart-alerts.html.twig` and use `@Storefront/storefront/utilities/alert.html.twig` instead.

**NOTE:** All the breaking changes described here can be already opted in by activating the `v6.8.0.0` [feature flag](https://developer.shopware.com/docs/resources/references/adr/2022-01-20-feature-flags-for-major-versions.html#activating-the-flag) on previous versions.

## Removal of deprecated controller variables

The following variables were removed:
* Twig variables `controllerName` and `controllerAction`
* CSS classes `is-ctl-*` and `is-act-*`
* JavaScript window properties `window.controllerName` and `window.actionName`

## Removal of `pathIdList` from `navbarOptions` in `navbar.html.twig`

The `pathIdList` key was removed from `navbarOptions` in `layout/navbar/navbar.html.twig`.
Use `shopware.navigation.pathIdList` in Twig or `window.activeNavigationPathIdList` in JavaScript.

## Deprecated theme.json translations

The `label` and `helpText` properties of `theme.json` were deprecated in favor of the administration snippet system. The theme manager reads its labels from administration snippets with a constructed key.

Themes that still define the properties keep working: on `theme:refresh` and plugin installation or update, Shopware converts them into administration snippets under `snippets/administration/<technicalName>/<locale>.json` in the private filesystem. That conversion is all Shopware still does with the properties. Snippet files shipped by the theme always win over the generated ones, and a warning is logged while a theme relies on them.

Run the following command to create the snippet files in the theme and remove the deprecated properties from the `theme.json`:

```bash
bin/console theme:migrate-translations <technicalName> --strip
```

The command writes `Resources/app/administration/src/snippet/<locale>.json`, keeps snippets the theme already maintains there, and warns when a generated file would shadow an existing `<language>.json`. Use `--dry-run` to preview. You should prefer the language-agnostic file names (`en.json`, `de.json`) the administration and the storefront use themselves, unless the theme deliberately ships different texts per region. For app themes the files go to `Resources/app/administration/snippet`. Keep the locale file names there, make sure `en-GB.json` exists, and refresh the app afterwards so the snippets are imported.

Labels of tabs, blocks, sections and fields a child theme inherits are placed through the fields of its parent themes, so a theme that only relabels an inherited group or field gets the matching snippet without redefining the field. Labels of blocks or sections that no field of the theme or its parents uses have no snippet key. The command lists them as not migratable, so move the label to a group in use or drop it before running `--strip`.

The snippet keys are constructed as follows.
The mentioned `technicalName` implies the `technicalName` property of the theme, or its respective parent theme name, since snippets are inherited from the parent theme as well.
Also, please notice that unnamed tabs, blocks or sections will be accessible via `default`.

Examples:
* Tab: `sw-theme.<technicalName>.<tabName>.label`
  * e.g.: `sw-theme.swag-shape-theme.colorTab.label`
* Block: `sw-theme.<technicalName>.<tabName>.<blockName>.label`
  * e.g.: `sw-theme.swag-shape-theme.colorTab.primaryColorsBlock.label`
* Section: `sw-theme.<technicalName>.<tabName>.<blockName>.<sectionName>.label`
  * e.g.: `sw-theme.swag-shape-theme.colorTab.primaryColorsBlock.homeSection.label`
* Field:
  * `sw-theme.<technicalName>.<tabName>.<blockName>.<sectionName>.<fieldName>.label`
    * e.g.: `sw-theme.swag-shape-theme.colorTab.primaryColorsBlock.homeSection.sw-color-primary-dark.label`
  * `sw-theme.<technicalName>.<tabName>.<blockName>.<sectionName>.<fieldName>.helpText`
    * e.g.: `sw-theme.swag-shape-theme.colorTab.primaryColorsBlock.homeSection.sw-color-primary-dark.helpText`
* Options: `sw-theme.<technicalName>.<tabName>.<blockName>.<sectionName>.<fieldName>.<index>.label`
  * e.g.: `sw-theme.swag-shape-theme.colorTab.primaryColorsBlock.homeSection.sw-color-primary-dark.0.label`

## ThemeEntity::label & ThemeEntity::helpText removal

Both deprecated fields `label` & `helpText` of `Shopware\Storefront\Theme\ThemeEntity` are removed.
Please use the snippet keys to be found in `\Shopware\Storefront\Theme\ThemeService::getThemeConfigurationStructuredFields` instead.

The legacy translations are no longer persisted in `theme_translation.labels` and `theme_translation.help_texts` either, because `theme:refresh` and the plugin lifecycle stopped writing them. Both columns and the `labels`/`helpTexts` properties of `ThemeTranslationEntity` are removed. Read the labels from the administration snippets instead, which are generated from the `theme.json` as described in "Deprecated theme.json translations" above.

## Removed `ThemeService::getThemeConfiguration` and `ThemeService::getThemeConfigurationStructuredFields`

The `ThemeService::getThemeConfiguration` and `ThemeService::getThemeConfigurationStructuredFields` methods have been removed.
Use the new `ThemeConfigurationService::getPlainThemeConfiguration` and `ThemeConfigurationService::getThemeConfigurationFieldStructure` methods instead.
The new methods return the same data as the old ones, excluding the deprecated fields.

## Removed `sw_breadcrumb_full` and `sw_breadcrumb_full_by_id` Twig functions

The Twig breadcrumb functions `sw_breadcrumb_full` and `sw_breadcrumb_full_by_id` have been removed. On storefront product and navigation pages, use `page.breadcrumb` instead. Its entries provide `name`, `categoryId`, and `type`.

```twig
{% for category in page.breadcrumb|default([]) %}
    {{ category.name }}
{% endfor %}
```

## Changed variables in `@Storefront/storefront/layout/breadcrumb.html.twig`

The breadcrumb template only accepts the breadcrumb entries as the `breadcrumb` input.
The `category` and `categoryId` inputs and the `breadcrumbCollection` input were removed.

Templates that extend the `layout_breadcrumb_list_item` block can rely on these variables:

| Variable | Content |
|----------|---------|
| `breadcrumb` | The current `Shopware\Core\Content\Breadcrumb\Struct\Breadcrumb` entry |
| `categoryId` | The category ID of the current entry |
| `activeId` | The category ID of the last entry, which is the current page |
| `breadcrumbCollection` | All entries |
| `name`, `type`, `categoryUrl`, `shouldOpenInNewTab`, `isActive` | Unchanged |

The following variables were removed:

| Removed variable | Replacement |
|------------------|-------------|
| `breadcrumbCategory` | `breadcrumb`, which is a `Breadcrumb` struct instead of a `CategoryEntity`. Use `breadcrumb.name` instead of `breadcrumbCategory.translated.name`, and `breadcrumb.categoryId` instead of `breadcrumbCategory.id`. |
| `key` | `categoryId` |
| `breadcrumbCategories` | `breadcrumbCollection` |
| `breadcrumbKeys` | `loop.last` |

`categoryId` changed its meaning.
It used to hold the ID of the active category, and now holds the ID of the current entry.
Use `activeId` to compare against the active category.
`activeId` is already available in 6.7, so overrides can switch to it before the update.

The `layout_breadcrumb_placeholder` block was removed, because the separator is rendered with CSS.
Extend `layout_breadcrumb_list_item` to change the separator.

## Removal of DeleteThemeFilesMessage and its handler

The `\Shopware\Storefront\Theme\Message\DeleteThemeFilesMessage` and its handler `\Shopware\Storefront\Theme\Message\DeleteThemeFilesHandler` are removed.
Unused theme files are deleted by using the `\Shopware\Storefront\Theme\ScheduledTask\DeleteThemeFilesTask` scheduled task.

## Remove route `widgets.account.order.detail`:

* Remove all references to `widgets.account.order.detail` and ensure that affected components handle navigation and display correctly

### Removed `page_checkout_cart_add_product*` blocks from `@Storefront/storefront/page/checkout/cart/index.html.twig`

The `page_checkout_cart_add_product*` blocks inside `@Storefront/storefront/page/checkout/cart/index.html.twig` are removed, use the new template `@Storefront/storefront/component/checkout/add-product-by-number.html.twig` instead.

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

## Changed returned status code for route `/account/order/document/{documentId}/{deepLinkCode}`
The error handling for the route `/account/order/document/{documentId}/{deepLinkCode}` has been updated.
Instead of returning `204`, the route now returns `404` (Not Found) when no generated document exists.

## Changed returned status code for route `/account/order/document/{documentId}/{deepLinkCode}/{fileType}`
The error handling for the route `/account/order/document/{documentId}/{deepLinkCode}/{fileType}` has been updated.
Instead of returning `204`, the route now returns:
- `406` (Not Acceptable) for invalid/unsupported `fileType` values
- `404` (Not Found) when no generated document exists for the requested `fileType`.

## Removed block `buy_widget_price_unit` from `@Storefront/storefront/component/buy-widget/buy-widget-price.html.twig`

The block `buy_widget_price_unit` and its children has been moved into `@Storefront/storefront/component/buy-widget/buy-widget.html.twig`.
Instead of overwriting any of those blocks inside `@Storefront/storefront/component/buy-widget/buy-widget-price.html.twig`, extend the new `@Storefront/storefront/component/buy-widget/buy-widget.html.twig` file using the same blocks.

## Removed address book action template
The unused template `@/Storefront/Resources/views/storefront/page/account/addressbook/address-actions.html.twig` was removed.

## Removed `type` variable from address manager templates

The deprecated Twig variable `type` in `address-manager-modal-list.html.twig`, `address-manager-modal-create-address.html.twig`, and `address-manager-item.html.twig` was removed.
Use `addressType` instead.

## Removal of `ThemeLifecycleHandler::STATE_SKIP_THEME_COMPILATION`

The context-state flag that suppresses theme recompilation during app lifecycle operations is now owned by the Core app-lifecycle contract.

Use `Shopware\Core\Framework\App\Lifecycle\AbstractAppLifecycle::STATE_SKIP_THEME_COMPILATION` instead.

## Legal guarantee notice moved out of the privacy section

In `@Storefront/storefront/component/privacy-notice.html.twig`, the blocks `component_privacy_legal_guarantee_notice_paragraph` and `component_privacy_legal_guarantee_notice_modal` were moved out of `component_privacy_dpi`.
The notice paragraph now renders before the privacy `<fieldset>` and the modal after it, so the notice no longer appears under the "Privacy" heading.
Overrides of these blocks keep working.
If your theme overrides `component_privacy_dpi` with a copy that contains these blocks, remove them from the copy, otherwise the notice and its modal render twice.
Styles for `.privacy-notice .legal-guarantee-notice` have to target `.legal-guarantee-notice` directly.

## Affiliate tracking on cached Storefront pages

Storefront pages opened with `affiliateCode` or `campaignCode` can now be served from the HTTP cache.
The `CartWidget` plugin forwards the codes from cached pages with its request to `frontend.checkout.info`, which stores them in the session.
If your theme overrides `CartWidget.fetch()`, use the URL returned by `getInfoUrl()` to forward both codes.
If your theme removes the header cart widget, it must forward the codes to `frontend.checkout.info` itself to track visits to cached pages.
Plugins that make requests on page load and need the same session should wait for the `fetch` event from `CartWidget` so the widget can establish the session first.
If your reverse proxy excludes the codes from its cache key, preserve them in requests it forwards to Shopware, including `/widgets/checkout/info`.

`AffiliateTrackingListener::AFFILIATE_CODE_KEY` and `AffiliateTrackingListener::CAMPAIGN_CODE_KEY` were removed, use `OrderService::AFFILIATE_CODE_KEY` and `OrderService::CAMPAIGN_CODE_KEY` instead.
</details>

# App System

<details>

## Use `sw_macro_function` instead of usual `macro` in app scripts if you return values

Return values over the `return` keyword from usual twig `macro` functions are not supported anymore.
Use the `sw_macro_function` instead, which is available since v6.6.10.0.

```diff
// Resources/scripts/include/media-repository.twig
- {% macro getById(mediaId) %}
+ {% sw_macro_function getById(mediaId) %}
    {% set criteria = {
        'ids': [ mediaId ]
    } %}

     {% return services.repository.search('media', criteria).first %}
- {% endmacro %}
+ {% end_sw_macro_function %}

// Resources/scripts/cart/first-cart-script.twig
{% import "include/media-repository.twig" as mediaRepository %}

{% set mediaEntity = mediaRepository.getById(myMediaId) %}
```

## CountryStateController supports only GET

The `CountryStateController` route `/country/country-state-data` now supports only GET methods.
This change improves compatibility with HTTP caching and aligns with the best practices for data retrieval routes.

## App scripts methods maxAge() and invalidationState() removed

Method `response.cache.maxAge()` was removed.
Use `sharedMaxAge()` to set `s-maxage` instead.
The `clientMaxAge()` method is also available for setting `max-age`.

```diff
-{% do response.cache.maxAge(3600) %}
+{% do response.cache.sharedMaxAge(3600) %}
```

Method `response.cache.invalidationState()` was removed.
State-based invalidation is not supported anymore.

```diff
-{% do response.cache.invalidationState('logged-in', 'cart-filled') %}
+{# No replacement #}
```

## `AppCmsExtensionException` removed

`Shopware\Core\Framework\App\Exception\AppCmsExtensionException` was removed.
A missing CMS block file and a CMS block outside of the `cms/blocks` directory of the App are thrown as `Shopware\Core\Framework\App\AppException` instead.
Catch `AppException` and check the error codes `FRAMEWORK__APP_CMS_BLOCK_FILE_MISSING` and `FRAMEWORK__APP_CMS_BLOCK_OUTSIDE_OF_BLOCKS_DIRECTORY`.

## Old shop ID format no longer read

The system config key `core.app.shopId` is no longer read, read the shop ID from `core.app.shopIdV2` instead.

## `subscriptionId` and `nextSchedule` removed from the payment payload

The `recurring` object of the payment payload no longer contains `subscriptionId` and `nextSchedule`.
Use its `subscriptionIds` field instead of `subscriptionId`, and load the subscriptions by these IDs when you need their schedule.

</details>

# Hosting & Configuration

<details>

## Database: Time zone support required

The database now requires time zone data to be loaded. You can verify whether time zone data is available by running:

```sql
SELECT CONVERT_TZ(NOW(), 'UTC', 'Europe/Berlin');
```

If this returns `NULL`, time zone tables are not populated. Refer to the [MariaDB documentation on time zone tables](https://mariadb.com/docs/server/reference/data-types/string-data-types/character-sets/internationalization-and-localization/time-zones#mysql-time-zone-tables) for instructions on how to import them.

## HTTP Cache Changes

### Removed configuration parameters

The following configuration parameters were removed:

- `SHOPWARE_HTTP_DEFAULT_TTL` environment variable
- `shopware.http.cache.default_ttl` parameter
- `shopware.http_cache.stale_while_revalidate` parameter
- `shopware.http_cache.stale_if_error` parameter

**Migration**: Use cache policies instead:

```diff
-shopware:
-  http:
-    cache:
-      default_ttl: 7200
+shopware:
+  http_cache:
+    policies:
+      my_cacheable:
+        headers:
+          cache_control:
+            public: true
+            ## replaces shopware.http.cache.default_ttl parameter (and related env var)
+            s_maxage: 7200
+            # replaces shopware.http_cache.stale_while_revalidate parameter
+            stale_while_revalidate: 120
+            # replaces shopware.http_cache.stale_if_error parameter
+            stale_if_error: 360
+    default_policies:
+      storefront:
+        cacheable: my_cacheable
```

### CacheControlListener removal

The `CacheControlListener` has been removed.
Previously, when no reverse proxy was configured, this listener replaced all Cache-Control headers with `no-cache` before sending responses to clients.

With this change, Cache-Control headers defined by cache policies are sent directly to browsers. This means:
- Client-side caching (browser cache) now respects your configured policies.
- Ensure your cache policies are configured appropriately for client exposure: unlike reverse proxies that use tag-based invalidation, browser caches cannot be invalidated on-demand.

The following extension points that only existed to steer this listener were removed together with it:

- `Shopware\Core\Framework\Adapter\Cache\Http\Event\BeforeCacheControlEvent`
- `Shopware\Administration\Controller\AdministrationController::CACHE_ID_HEADER` and `::CACHE_ID_ADMINISTRATION`

The `X-Shopware-Cache-Id: administration` response header is therefore no longer emitted for administration responses.

Migration: A listener on `BeforeCacheControlEvent` that called `skipCacheControl()` to protect its own `Cache-Control` headers is no longer needed, because those headers are now sent as-is; remove the listener. If you matched on the `X-Shopware-Cache-Id` response header (for example in a CDN or reverse-proxy rule) to detect administration responses, match on other attributes.

### Removed HTTP cache reverse proxy configuration options

The following HTTP cache reverse proxy configuration options have been removed as they had no effect anymore:

- `shopware.http_cache.reverse_proxy.use_varnish_xkey`
- `shopware.http_cache.reverse_proxy.ban_method`
- `shopware.http_cache.reverse_proxy.ban_headers`
- `shopware.http_cache.reverse_proxy.purge_all.ban_method`
- `shopware.http_cache.reverse_proxy.purge_all.ban_headers`
- `shopware.http_cache.reverse_proxy.purge_all.urls`

If you are still using any of these options in your configuration, you can safely remove them.

## Dropped support for OpenSearch 1.x

OpenSearch 1.x reached end of life on 06 May 2025 is no longer supported.
Please update OpenSearch to the latest supported Version.

## Removed comma-separated multiple OpenSearch hosts

Shopware no longer supports configuring multiple OpenSearch hosts as a comma-separated list in `OPENSEARCH_URL` or `ADMIN_OPENSEARCH_URL`.
This configuration path used the deprecated OpenSearch PHP `ClientBuilder` host pool and was only kept temporarily in 6.7 for backwards compatibility while Shopware moved to the newer OpenSearch PHP client transport.

Before:

```dotenv
OPENSEARCH_URL=http://opensearch-1:9200,http://opensearch-2:9200
ADMIN_OPENSEARCH_URL=http://opensearch-1:9200,http://opensearch-2:9200
```

After:

```dotenv
OPENSEARCH_URL=http://opensearch.example.internal:9200
ADMIN_OPENSEARCH_URL=http://opensearch.example.internal:9200
```

If you need failover or load distribution across multiple OpenSearch nodes, expose them through a single load-balanced endpoint and configure that endpoint in Shopware.

## Changed default Elasticsearch shard and replica counts for Admin ES

The default values for `SHOPWARE_ADMIN_ES_NUMBER_OF_SHARDS` and `SHOPWARE_ADMIN_ES_NUMBER_OF_REPLICAS` changed from `3` to empty (meaning Elasticsearch defaults are used). If you relied on the previous defaults, set these environment variables explicitly in your `.env` file:

```
SHOPWARE_ADMIN_ES_NUMBER_OF_SHARDS=3
SHOPWARE_ADMIN_ES_NUMBER_OF_REPLICAS=3
```

## Removed configuration of Filesystem visibility in config array

The visibility of filesystems cannot be configured in the config array anymore.
Instead, it should be set on the same level as `type`. For example, instead of:

```yaml
filesystems:
  my_filesystem:
    type: local
    config:
      visibility: public
```

You should now use:

```yaml
filesystems:
  my_filesystem:
    type: local
    visibility: public
```

## Snippet Validation command
The command `snippets:validate` has been renamed to `translation:validate`.

## Removal of `app:url-change:resolve` command alias
Use `app:shop-id:change` instead of `app:url-change:resolve`

## Removed Store-API Route caching configuration

With 6.7 the Store-API caching layer was removed, therefore the configuration for it is not needed anymore and has been removed.
In 6.8, selected cacheable Store API GET routes use the standard HTTP cache instead; see [Cache improvements](#cache-improvements).
Concretely this means the following configuration options are removed:
- `shopware.cache.invalidation.product_listing_route`
- `shopware.cache.invalidation.product_detail_route`
- `shopware.cache.invalidation.product_review_route`
- `shopware.cache.invalidation.product_search_route`
- `shopware.cache.invalidation.product_suggest_route`
- `shopware.cache.invalidation.product_cross_selling_route`
- `shopware.cache.invalidation.payment_method_route`
- `shopware.cache.invalidation.shipping_method_route`
- `shopware.cache.invalidation.navigation_route`
- `shopware.cache.invalidation.category_route`
- `shopware.cache.invalidation.landing_page_route`
- `shopware.cache.invalidation.language_route`
- `shopware.cache.invalidation.currency_route`
- `shopware.cache.invalidation.country_route`
- `shopware.cache.invalidation.country_state_route`
- `shopware.cache.invalidation.salutation_route`
- `shopware.cache.invalidation.sitemap_route`

## Removal of product's `states` field in favor of `type` field

The `states` field of the `product` entity has been removed.
Instead, you must use the `type` field to indicate the product type.
The `states` field of the `line_item` and `order_line_item` entity has also been removed.
Use the `productType` field in the `line_item`.`payload` (or `order_line_item`.`payload`) to indicate the product type of a product line item.
Also the rule `LineItemProductStatesRule` has been removed. Use `LineItemProductTypeRule` instead.

The `type` field is required as of 6.8. Products and variants created without an explicit `type` default to `physical`.
Because `type` is immutable, this default cannot be changed afterwards — always send `type` explicitly when creating variants of `digital` products, otherwise they are permanently created as `physical`.
Converting a variant into a standalone product (writing `parentId: null`) requires sending `type` in the same payload, analogous to the other required fields such as `price` and `taxId`.

## Customer group registration flow events no longer use a SalesChannelContext

For customer group registration events, the event context is no longer restored via `SalesChannelContextRestorer`.
This affects:

- `customer.group.registration.accepted` (`\Shopware\Core\Checkout\Customer\Event\CustomerGroupRegistrationAccepted`)
- `customer.group.registration.declined` (`\Shopware\Core\Checkout\Customer\Event\CustomerGroupRegistrationDeclined`)

If your extension relied on a restored `SalesChannelContext` (for example, customer specific rule ids from that restored context), you need to migrate to the event payload and event context:

- Use `getCustomer()` / `getCustomerGroup()` from the event for entity data.
- Use `getContext()` from the event for framework context data.

</details>

## Dynamic product group: "display as group"

`product_stream` has a `display_as_group` flag (default `true`). When it is disabled, category listings, product cross-sellings and CMS product sliders keep matching variants as individual variants instead of grouping them.

`\Shopware\Core\Content\ProductStream\Service\ProductStreamBuilderInterface` and its `buildFilters()` method have been removed. Use `\Shopware\Core\Content\ProductStream\Service\AbstractProductStreamBuilder::enrichCriteria()` instead, which applies both the stream filters and the grouping state to the passed `Criteria`.

If your extension decorates the `ProductStreamBuilder` service or applies variant grouping manually, `extends AbstractProductStreamBuilder` and respect `\Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingLoader::STATE_SKIP_ADD_GROUPING` on the `Criteria` to keep matching variants ungrouped.

## `CountryStateSelectPlugin` shipping address toggle methods removed

`CountryStateSelectPlugin::_getFormFieldToggleInstance()` and `_onFormFieldToggleChange()` were removed, as the VAT ID field follows the billing country in every case. Override `_updateVatIdField()` instead.
