---
title: Share hydration templates through independent copy-on-write wrappers
date: 2026-12-10
area: framework
tags: [dal, hydration, serialization, performance]
---

## Context

The product indexer stores a PHP-serialized cheapest-price container on the parent product.
That container describes the prices of the whole variant family and is inherited by its variants.
A DAL read of sibling variants therefore receives the same potentially large serialized value in several rows.
Without reuse, PHP expands that value into an independent object graph for every hydrated product.
The cost grows with both the family size and the number of products returned.

[The original optimization, #20732](https://github.com/shopware/shopware/pull/20732), caches decoded values by payload hash and byte length.
It skips values below 64 KiB, retains up to eight entries in insertion order, and clears its strong cache on kernel reset.
For object payloads, a cache hit returns the same mutable object to several entities.
An extension that modifies one product's container can therefore modify sibling products and subsequent reads that reuse that cached object.
Price-on-request filtering is one example of a legitimate extension mutation; correct hydration must not depend on every consumer treating the container as immutable.

The decision in [#23977](https://github.com/shopware/shopware/pull/23977) must preserve independent mutable entities while retaining the benefit of avoiding repeated deserialization.
It must also avoid retaining a second full price-data template after a unique container has been modified.

## Decision

### Share data, not mutable wrappers

Only objects implementing the internal `HydrationCopyInterface` opt into template reuse.
For eligible values, the serializer keeps the first decoded object pristine and returns an independent copy for every decode, including the first one.
A cache hit must never return that pristine object to a consumer.
Non-participating values use ordinary deserialization; a declined copy also falls back to a fresh deserialization rather than returning the template.

`HydrationCopyStruct` supplies the common implementation for structs with scalar, enum and array state.
Assigning an array property to another wrapper shares its underlying storage until PHP separates the affected arrays on a write.
Read-only siblings can therefore share price data while retaining distinct object identities.
The generic copy bypasses constructors, setters and clone hooks and preserves concrete types and private/readonly state through native-property hydration.
Ordinary Struct cloning would eagerly copy arrays and lose the intended memory savings.

The serializer depends on the opt-in contract rather than a specific product struct.
`CheapestPriceContainer` inherits the copying lifecycle from the internal base.
Subclasses inherit the same contract and may return `null` from `copyForHydration()` when their state needs different handling.

### Let copies own the template lifetime

```mermaid
flowchart LR
    Lookup["Serializer lookup"] -. "weak reference" .-> Entry["Cache entry"]
    A["Hydrated copy A"] -->|"strong property"| Entry
    B["Hydrated copy B"] -->|"strong property"| Entry
    Entry --> Template["Pristine template"]
    Template --> Arrays["Shared PHP array storage"]
    A --> Arrays
    B --> Arrays
```

Each copy holds its `HydrationCacheEntry` in a private nullable property.
The entry strongly owns the pristine template, while the serializer's lookup holds only a weak reference to the entry.
The entry retains the lookup array by reference so its destructor can remove its slot even when copies outlive the serializer.
This ownership graph introduces no strong reference cycle.

Both `assign()` and `assignRecursive()` release ownership on every call before assigning state.
This includes empty or unrelated assignments: conservatively losing a later cache hit is preferable to tracking mutations field by field.
Custom mutators must do the same through `releaseHydrationSource()`.
The last release destroys the entry and frees the pristine template if no other owner needs it; otherwise remaining read-only copies continue to own it.
This prevents an otherwise unshared, modified container from retaining both its old template and its modified state for the rest of its lifetime.

`releaseHydrationSource()` clears that property; repeated releases are harmless.
The entry passes itself to `copyForHydration()` so the copy owns the same entry targeted by the weak lookup.
Holding only the pristine template would not keep that lookup entry alive.
The entry's destructor checks the exact weak-reference identity before removing a lookup slot, so an older entry cannot remove a replacement under the same hash.

### Guardrails

- **Mutation isolation:** every successful copy is a distinct mutable object.
  Changing one entity must leave siblings, the pristine template and later decodes unchanged.
- **Array contents:** PHP copy-on-write does not isolate mutable objects or explicit references inside arrays.
  Their absence is part of the opt-in contract; the hot path does not recursively scan every payload on each copy.
  Standard Struct extensions are cloned separately using their normal clone behavior.
  Other object-valued properties are declined, except immutable enums.
- **Subclass behavior:** custom mutators must release ownership before mutation.
  Subclasses that require different copying, constructor or clone behavior must override the opt-in method or decline copying.
  Inheriting from the public product struct does not make the internal hydration base a supported extension API.
- **Ordinary clones:** preserve existing Struct clone behavior and clear only the clone's entry reference.
  A deep clone must not retain an unnecessary pristine template or release the original copy's ownership.
- **Serialization:** omit the runtime entry property without mutating the live object's ownership.
  Preserve native property names, including visibility prefixes and private descendant properties, to retain existing serialized state.
- **Fallback:** an ineligible value or a declined cache hit must be independently deserialized.
  Generic serialized classes must not become shared mutable cache entries accidentally.
- **Hash matching:** use the existing `xxh128` hash and check byte length, without retaining complete serialized strings as keys.
  This is probabilistic matching, not proof of byte equality: a same-length collision is not detected.

### Acceptance criteria

1. Independent object identity and mutation isolation hold for siblings, later reads and inherited copy implementations.
   Filtering one copy must not remove prices from another; applying a +5 adjustment must apply once per entity rather than once per shared object reference.
2. The last assignment or destruction removes the entry without another decode, explicit reset or garbage-collector cycle introduced by this cache.
   Multiple owners keep the template available until the final owner releases it, and replacement entries survive destruction of older entries.
3. Unique and fully modified price containers do not retain a second full pristine price-data graph after ownership has been released.
   Small bookkeeping overhead per live copy is acceptable; a second data-size allocation is not.
4. Native serialization preserves data and excludes cache-entry references; normal cloning preserves existing semantics and does not retain the template unnecessarily.
   Private/readonly state, inherited state, independent extensions, explicit opt-outs and declined cache hits have regression coverage.
5. Existing behavior must remain unchanged, including response data and mutation isolation.
   An optimization that changes behavior is not accepted, regardless of improvements in time or memory usage.
6. Performance evaluation covers small/large families, small/large result sets, shared/unique payloads and modification.
   Report complete HTTP latency, PHP CPU and peak PHP memory with pinned sources and balanced samples.
   Investigate and disclose repeatable workload-specific regressions instead of hiding them in an aggregate or inventing a universal speedup claim.

The focused regressions live in [HydrationCopyStructTest](../tests/unit/Core/Framework/DataAbstractionLayer/FieldSerializer/HydrationCache/HydrationCopyStructTest.php), [HydrationCacheEntryTest](../tests/unit/Core/Framework/DataAbstractionLayer/FieldSerializer/HydrationCache/HydrationCacheEntryTest.php), [PHPUnserializeFieldSerializerTest](../tests/unit/Core/Framework/DataAbstractionLayer/FieldSerializer/PHPUnserializeFieldSerializerTest.php) and [CheapestPriceContainerHydrationTest](../tests/unit/Core/Content/Product/DataAbstractionLayer/CheapestPrice/CheapestPriceContainerHydrationTest.php).

### Benchmark method

Compare three implementations in the same application runtime and database, selecting their pinned serializer/container sources before kernel boot:

| Arm | Source | Behavior |
| --- | --- | --- |
| Trunk | `0c5a42d281e1062dab98ddd38b7993ebfb241b66` | Deserialize each row independently |
| Original cache | Serializer from `82a8a54edd038cee9609b0858fa559e63c29b209`, with the same trunk container | Strong hash cache, 64 KiB minimum, eight entries, shared object on hits |
| Copy-on-write approach | `d4b4a69ccc1e7eb0db032d252de2946c2e50a3b8` | Independent HydrationCopyStruct wrappers and ownership-driven weak entries, using the earlier callback ownership |

These are comparisons of the hydration algorithms in one runtime, not whole historical Shopware checkouts.
The fixture has 72,270 actual products: 100 families of 20 variants, 100 families of 659 variants, one family of 4,167 variants, and setup products.
The production indexers generate inherited serialized containers of 11,132, 340,601 and 2,156,330 bytes respectively.
It uses one currency, the default price rule, 19% tax, child stock 100 and ascending child prices starting at 10.
The original PR reported approximately 3.5 MB for its 4,167-variant family; this fixture has the same family size but a smaller serialized payload.

Measurements use actual `POST /store-api/product` requests through Caddy, PHP-FPM, the production kernel, DAL loading, product-loaded events, price calculation, response normalization and JSON output.
There is no fields restriction; total-count-mode is 0 and products sort by productNumber.
Shared reads return siblings, while unique reads select one child from each of 20 or 100 different families.
For 20-variant families, a 100-row shared request spans five families.

The 24 main cases combine 20/659-variant families, 20/100 returned products, shared/unique payloads and three subscriber behaviors:

- Normal reads return calculated cheapest price 10.
- Filtering removes the cheapest variant through `assign()`, returning 11, and includes one database blocklist query.
  This models the relevant price-on-request mutation without installing the complete plugin.
- Full modification changes every nested price by +5 gross through `assign()`, which must return 15 for each product.

Four additional normal reads cover the 4,167-variant family at limits 10, 20, 40 and 100.
A separate probe modifies only one loaded product to check sibling isolation directly.
The benchmark records distinct container identities as well as response values, since an idempotent filter can mask aliasing in the final JSON.

The runtime is PHP 8.4.28 on ARM64 with MariaDB 11.8.9, production mode, OPcache, HTTP cache disabled, one FPM worker and a 4 GiB PHP limit.
Two complete warmup rounds precede 12 measured samples per arm and case, using all six implementation orders twice.
The 28-case matrix therefore contains 1,008 measured requests.
HTTP time includes the response body; CPU is worker user plus system CPU; memory is peak PHP-managed usage across the request.
Allocator peaks and paired descriptive timing intervals are recorded separately.
Other Docker projects remain running, so these serial local measurements do not establish production throughput or tail latency.
Each HTTP request starts with fresh service state; the original cache's kernel-reset behavior in a long-lived worker is not measured by this run.

### Benchmark results

All 1,008 measured requests returned HTTP 200.
Trunk and the current approach returned correct, byte-identical JSON in every measured case.
The original cache produced 24 incorrect responses in the two shared, fully modified cases and exposed aliased container objects in 120 measured responses.

Selected medians below use **trunk / original cache / current** order within each cell.
Memory is median per-request peak PHP used memory, not retained container size or process RSS.
`invalid` means the original cache returned incorrect prices; its lower resource use is not a performance win.

| Family size / returned products | Scenario | HTTP ms | PHP CPU ms | Peak MiB |
| --- | --- | --- | --- | --- |
| 20 / 20 | Shared, read | 34.6 / 31.6 / 31.2 | 20.3 / 18.9 / 19.2 | 6.7 / 6.7 / 5.8 |
| 20 / 100 | Shared, read | 50.5 / 51.2 / 49.1 | 42.8 / 43.1 / 40.6 | 21.3 / 21.3 / 17.1 |
| 20 / 100 | Unique, read | 52.7 / 52.1 / 53.5 | 43.0 / 43.7 / 43.3 | 21.3 / 21.3 / 21.5 |
| 659 / 20 | Shared, read | 81.1 / 68.8 / 66.2 | 73.9 / 59.0 / 59.2 | 72.7 / 46.1 / 46.2 |
| 659 / 100 | Shared, read | 334.0 / 251.2 / 264.2 | 320.4 / 240.1 / 252.9 | 351.7 / 213.2 / 213.3 |
| 659 / 100 | Shared, filter cheapest | 321.9 / 254.0 / 255.8 | 309.4 / 243.8 / 243.3 | 351.2 / 212.8 / 216.8 |
| 659 / 100 | Shared, modify every price | 364.2 / invalid / 303.4 | 352.6 / invalid / 290.4 | 352.1 / invalid / 330.9 |
| 659 / 100 | Unique, read | 330.6 / 341.8 / 328.4 | 308.7 / 313.4 / 314.9 | 351.8 / 351.8 / 351.9 |
| 659 / 100 | Unique, modify every price | 366.5 / 372.1 / 367.3 | 351.3 / 358.3 / 352.4 | 352.1 / 352.1 / 352.1 |
| 4,167 / 20 | Shared, read | 421.8 / 338.8 / 342.3 | 396.6 / 313.2 / 316.4 | 440.1 / 271.1 / 271.1 |
| 4,167 / 100 | Shared, read | 2,812.0 / 1,918.2 / 1,756.9 | 2,760.6 / 1,859.5 / 1,706.6 | 2,188.8 / 1,307.7 / 1,307.8 |

Large shared reads retain the original optimization's main benefit with independent wrappers.
Against trunk, the current 659-family/100-row read has a paired median HTTP change of -17.6%, with descriptive interval -22.3% to -15.5%, and peak memory falls from 351.7 to 213.3 MiB.
The 4,167-family/100-row case has paired median -35.3%, with interval -44.6% to -29.5%.
Filtering one entry preserves most sharing savings; changing every price consumes most of the memory savings, as expected from copy-on-write.
Unique, fully modified containers remain close to trunk memory use rather than approaching twice its footprint.
The small shared case also saves memory even though its 11 KiB payload is below the original cache's 64 KiB threshold.

The current approach is not uniformly faster than either alternative.
The 659-family/20-row unique full-modification case has a paired median HTTP increase of 3.3% against trunk, with interval 0.3% to 5.4%.
The 659-family/100-row shared read has a paired median increase of 2.8% against the original cache, with interval 0.8% to 12.2%.
These are exploratory per-case intervals without multiple-comparison correction; small and unique cases do not support a blanket speedup claim.
Percentages use within-round ratios and can differ from ratios of the medians displayed in the table.

### Observable mutation failures of the original cache

In the full-modification cases, the original cache applies +5 repeatedly to the same container before price calculation.
Twenty shared products return cheapest price 110, and 100 shared products return 510, instead of the expected 15 for each product.
Trunk and the current approach return 15 correctly.

The separate first-product-only probe makes the isolation failure visible without repeated adjustments:

| Operation on one of 20 sibling products | Trunk: changed products | Original cache: changed products | Current: changed products |
| --- | ---: | ---: | ---: |
| Remove the cheapest variant | 1 | 20 | 1 |
| Add +5 to every contained price | 1 | 20 | 1 |

All arms deliberately mutate only one container in this probe.
The original cache nevertheless changes all 20 products' returned cheapest prices because they share one object.
An idempotent filter applied to every sibling can happen to produce matching JSON while still sharing that unsafe mutable object; matching one such response alone is not sufficient acceptance evidence.
The focused regression suite at that measured revision passes all 126 tests and 396 assertions.

### Direct entry ownership compared with callbacks

The implementation now stores the cache entry directly instead of allocating a bound closure for every copy.
The comparison above records the earlier callback implementation; the following paired comparison isolates this ownership simplification.
The callback arm uses `68f72d9a72d5e0731e3b574893c3174405e54a65`.
The direct-reference arm uses this implementation, with HydrationCopyStruct source blob `92a46cb0ca4a4e80715e481cb9d42f75d8bec81c`.
Both arms load their serializer, container and hydration support classes before kernel boot in the same runtime described above.
The harness verifies the loaded base-class source and ownership property for every request.

Two warmup rounds precede 20 measured samples per arm and case across the same 28 cases, for 1,120 measured requests.
Each arm runs first ten times per case, and the case order rotates between rounds.
Response status, product count, expected prices and identical JSON are checked alongside HTTP latency, PHP CPU and both used and allocated peak PHP memory.
All 1,120 measured requests return HTTP 200, correct prices and byte-identical JSON between implementations.

Selected medians use **callback / direct entry reference** order within each cell.
The final column shows the change in peak used memory, making the small ownership overhead visible despite MiB rounding.

| Family size / returned products | Scenario | HTTP ms | PHP CPU ms | Peak MiB | Peak change KiB |
| --- | --- | --- | --- | --- | --- |
| 20 / 20 | Shared, read | 26.2 / 27.9 | 17.1 / 16.9 | 5.8 / 5.8 | -7.48 |
| 20 / 100 | Shared, read | 43.7 / 43.5 | 37.6 / 37.5 | 17.1 / 17.0 | -37.48 |
| 20 / 100 | Unique, modify every price | 47.5 / 47.2 | 41.0 / 41.1 | 21.3 / 21.3 | +0.02 |
| 659 / 20 | Unique, read | 75.4 / 75.3 | 67.8 / 67.4 | 72.8 / 72.8 | -7.48 |
| 659 / 100 | Shared, read | 243.7 / 243.2 | 233.1 / 233.5 | 213.3 / 213.2 | -37.48 |
| 659 / 100 | Shared, filter cheapest | 239.5 / 235.2 | 230.4 / 227.1 | 216.8 / 216.8 | +0.02 |
| 659 / 100 | Shared, modify every price | 290.0 / 289.2 | 280.0 / 280.6 | 330.9 / 330.9 | +0.02 |
| 659 / 100 | Unique, read | 312.9 / 313.0 | 294.9 / 300.0 | 351.9 / 351.9 | -37.48 |
| 659 / 100 | Unique, modify every price | 353.9 / 348.9 | 340.2 / 336.7 | 352.1 / 352.1 | +0.02 |
| 4,167 / 100 | Shared, read | 1,711.7 / 1,759.9 | 1,666.4 / 1,720.0 | 1,307.8 / 1,307.8 | -37.48 |

Unmodified reads save approximately 384 bytes per returned product by avoiding the per-copy closure allocation.
Filtered and fully modified cases have already released ownership before the request peak; their used-memory peaks differ by only 16 bytes.
Unique and modified payloads retain the same data-size footprint as the callback implementation.
Allocated peaks vary substantially even when used-memory peaks are stable; this run does not attribute those allocator differences to the ownership change.

There is no clear request-level timing improvement or regression in this run: all 28 paired HTTP intervals include zero.
For example, the shared 659-family/100-row read has a paired median change of +0.1%, with descriptive interval -1.9% to +2.1%.
The largest read has +6.1%, with a wide interval of -21.1% to +26.3%, despite the +2.8% ratio of displayed HTTP medians.
The small shared 20-row read also has wide timing variation while median PHP CPU changes from 17.1 to 16.9 ms.
These measurements support the simpler ownership representation and its small allocation saving, without a speedup claim.

The final focused regression suite passes 127 tests and 410 assertions; focused PHPStan and PHP coding standards also pass.

## Consequences

The optimization preserves per-entity mutation semantics while sharing large read-only arrays.
It removes lifecycle bookkeeping from the product struct and keeps the serializer independent of a particular product container.
It introduces a copy contract that must be respected by every participating descendant and any custom mutator.
Direct mutable object properties are rejected, but nested object/reference safety remains an implementation responsibility.

There is per-copy wrapper/reference overhead and per-template entry metadata.
Active templates may remain alive while any unmodified copy still owns them; the design bounds retention by ownership rather than a fixed number of entries.
Normal clones and serialized values must continue to exclude runtime ownership appropriately.

The cache only removes repeated PHP deserialization and unnecessary retained templates.
It does not remove repeated inherited BLOBs from database results, PDO buffering, price calculation or response normalization.
In particular, StructNormalizer currently JSON-encodes and decodes the entity graph before Store API field filtering; internal container data can still contribute to peak memory even when it is absent from the final response.
Early response-field filtering and reducing repeated database payloads are separate optimizations.
This decision does not promise that arbitrary family sizes or page limits fit a 512 MiB process.
