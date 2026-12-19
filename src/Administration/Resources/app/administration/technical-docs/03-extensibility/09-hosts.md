# Hosts

> **Status:** Experimental — `@experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM`.

A host is a named hook point on something the Administration loads or does: the criteria of a page, saving an entity, deleting records.
Core creates it, and plugins hook in from an override instead of rewriting core's methods.
Plugins depend on the intent ("load the warehouses too", "don't delete bundled products"), so core can change the implementation behind a host without breaking them.

Method overrides keep working.
They stay the escape hatch for what no host covers yet.

---

## Five hooks

Every action host offers the same five hooks, and a value host such as the criteria offers `modify` only.

| Hook        | Gets                           | May                                            | Returns         |
|-------------|--------------------------------|------------------------------------------------|-----------------|
| `modify`    | a copy of the request          | change the copy, `stop()`                      | nothing         |
| `onBefore`  | the final request, read-only   | check, `stop()`                                | nothing         |
| `wrap`      | the final request and `next()` | replace or extend the step, `stop()` before `next()` | the result |
| `onSuccess` | `{ request, result }`          | react                                          | an outcome      |
| `onError`   | `{ request, error }`           | react                                          | an outcome      |

`modify` is the only hook that changes anything.
Every registration returns a function that removes the hook again.

## One run

```text
modify → onBefore → wrap → step → refresh → onSuccess | onError → messages
```

- `onBefore` runs after every `modify`, so a check sees what will really happen.
- The refresh runs before `onSuccess`, so a hook that compares data after the save sees the reloaded state.
  Work that belongs to the save itself, such as deleting removed assignments, goes into a `wrap` around `next()`.
- A run never rejects.
  `run()` resolves with a report whose `status` is `success`, `error` or `stopped`.

## Stopping and failing

A throw is treated as a bug.
The override that registered the throwing hook is skipped for the rest of the run, the error is reported with its name, and the run continues as if the override were not installed.
A throw in a `wrap` is the exception: a wrap is the step, so its throw is a failed step and reaches `onError`.

`stop(outcome)` ends a run on purpose.
It is passed to `modify`, `onBefore` and `wrap`, and it aborts the run's `signal`.
Pass that signal to your own requests so they are cancelled with the run.
An outer wrap's `next()` rejects when an inner wrap stops, so code after `await next()` does not run for a step that never happened.

## Run-scoped hooks

`modify`, `onBefore` and `wrap` also receive `onSuccess` and `onError`.
Hooks registered there apply to the current run only, which is how a value computed early in the run reaches its end:

```ts
deletion.modify(async (request, { onSuccess }) => {
    const blocked = await getBlockedProductIds(request.ids);
    if (!blocked.length) return;

    request.ids = request.ids.filter((id) => !blocked.includes(id));
    onSuccess(() => ({ messages: [blockedMessage(blocked)] }));
});
```

## Outcomes

`onSuccess` and `onError` return what the user should see.
Every host shares `successMessage`, `errorMessage` and `messages`; a host extends them flat, for example the deletion host with `keepSelection`.
`messages` of several plugins are concatenated, any other field is taken from the last plugin that sets it.
Return messages instead of calling `createNotification`, so the host shows them once, after the refresh.

## Criteria

`criteria.modify()` receives a draft of the criteria: associations, filters, includes, fields and aggregations.
Paging, the search term and the root sorting stay with core; an association's sorting is the plugin's to set.
The hook runs every time core builds the criteria and must be synchronous.

## Where hosts live

A host lives where the meaning is.
The product list page owns the deletion of products, not the generic `sw-entity-listing` it renders, so the page creates the host and passes it down:

```twig
<sw-entity-listing :deletion="productListing.deletion" … />
```

Generic components accept a host as an optional prop and keep their default behaviour without one.

Atoms (`useCriteriaHost`, `useSaveHost`, `useDeletionHost`) are composed into molecules (`useEntityListingHost`, `useEntityDetailHost`), so a page built on a molecule offers every host in it.
A page keeps its hosts in a `<page>.hosts.ts` file next to it, which also exports their type for plugins.

## Using a host from a plugin

A plugin reaches a page's hosts through `useSwPreviousState()` in a native override.
On components that are not migrated yet, the extension system hands a host over as it is, so the same code works on both.

```vue
<!-- sw-product-detail.override.vue -->
<script setup lang="ts">
import type { SwProductDetailHosts } from 'src/module/sw-product/page/sw-product-detail/sw-product-detail.hosts';

const { productDetail } = useSwPreviousState<SwProductDetailHosts>();

productDetail.criteria.modify((criteria) => {
    criteria.addAssociation('warehouses');
});

swDefineOverride({});
</script>
```

## Creating a host in core

Options API pages create their hosts in `setup()`.
The component factory lifts a base's `setup()` to the outermost config, so legacy overrides and `Component.extend()` keep it.
A page whose step depends on `this` passes it to `run()`:

```js
saveProduct() {
    return this.productDetail.save.run(
        { entity: this.product },
        {
            step: ({ entity }) => this.persistProduct(entity),
            refresh: ({ persisted }) => (persisted ? this.loadAll() : undefined),
            errorOutcome: (error) => this.getSaveErrorOutcome(error),
        },
    );
},
```

New hosts are built with `createActionHost()` and turned into a `useXHost()` composable with `defineHost()`.
Every field of a request and of an outcome is public API, so keep them small.
