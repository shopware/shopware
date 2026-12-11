---
title: Share hydration templates through independent copy-on-write wrappers
date: 2026-12-10
area: framework
tags: [dal, hydration, serialization, performance]
---

## Context

Sibling variants inherit the same PHP-serialized cheapest-price container from their parent.
Deserializing that family-wide price data for every product costs CPU and memory.
[The original cache, #20732](https://github.com/shopware/shopware/pull/20732), avoids repeated deserialization but returns the same mutable object on cache hits.
A plugin modifying one product's prices can consequently change siblings and later reads.
Keeping an untouched template permanently would also retain unnecessary data when a unique container is modified.

## Decision

Only objects implementing the internal `HydrationCopyInterface` participate in reuse.
The serializer keeps the first decoded object as an untouched template and returns an independent wrapper for every decode.
`HydrationCopyStruct` shares array storage through PHP's copy-on-write handling: a write separates the affected arrays while siblings retain their original values.
Other values and instances that decline copying use ordinary deserialization.

Copies own the cache entry; the serializer's lookup holds only a weak reference:

```mermaid
flowchart LR
    Lookup["Serializer lookup"] -. "weak reference" .-> Entry["Cache entry"]
    A["Hydrated copy A"] --> Entry
    B["Hydrated copy B"] --> Entry
    Entry --> Template["Untouched template"]
    Template --> Arrays["Shared array storage"]
    A --> Arrays
    B --> Arrays
```

Every `assign()` or `assignRecursive()` releases that copy's entry reference before mutation.
The final release or destruction frees the template and removes its lookup slot immediately.
Remaining unmodified copies can continue sharing their template.
This avoids retaining both old and modified price data for a unique container.

## Guardrails and acceptance criteria

- Existing behavior must remain unchanged, including response data and mutation isolation.
  An optimization that changes behavior is not accepted, regardless of improvements in time or memory usage.
- Copies preserve concrete types and private/readonly state without invoking constructors or clone hooks.
  Mutable Struct extensions are cloned separately; other object-valued properties are declined, except immutable enums.
  Participating array state must not contain mutable objects or explicit references.
- Custom mutators must release ownership before writing; incompatible subclasses can decline copying.
  The public product container becomes final in 6.8: persisting plugin-defined subclasses makes database data depend on those classes surviving plugin removal.
- Ordinary clones retain Struct's deep-clone behavior and release only their own template reference.
  Native serialization preserves visibility-qualified property names and omits the runtime entry without changing live ownership.
- Multiple owners retain a template until the last release, and destroying an older entry must not remove its replacement.
  The hash-plus-length lookup uses probabilistic matching without retaining complete serialized strings.
- Performance checks cover small/large reads, shared/unique payloads and modification, alongside response parity.
  Unique and fully modified containers must not retain a second full template graph.

## Benchmark evidence

The Store API fixture covers 20/659-variant families, 20/100 returned products and a 4,167-variant family.
Reads include normal loading, filtering the cheapest variant and changing every contained price.
The table gives selected medians in **trunk / original cache / current PR** order; `invalid` means incorrect returned prices.
All three implementations were measured in the same runtime and fixture, with response parity and mutation isolation checked alongside resource use.
Runtime, source revisions, sampling and validation details are recorded in [the PR description](https://github.com/shopware/shopware/pull/23977).

| Family / returned products | Scenario | HTTP ms | PHP CPU ms | Peak PHP used MiB |
| --- | --- | --- | --- | --- |
| 20 / 100 | Shared, read | 53.2 / 53.7 / 50.7 | 46.4 / 47.5 / 43.7 | 21.5 / 21.5 / 17.2 |
| 659 / 100 | Shared, read | 355.4 / 273.9 / 267.0 | 340.6 / 263.6 / 259.8 | 351.9 / 213.3 / 213.4 |
| 659 / 100 | Shared, modify every price | 385.9 / invalid / 312.9 | 374.5 / invalid / 303.0 | 352.3 / invalid / 331.1 |
| 659 / 100 | Unique, modify every price | 378.0 / 387.7 / 377.5 | 366.2 / 373.6 / 364.6 | 352.3 / 352.3 / 352.3 |
| 4,167 / 100 | Shared, read | 2,922.5 / 1,874.4 / 1,862.1 | 2,876.9 / 1,818.5 / 1,801.5 | 2,188.9 / 1,307.9 / 1,307.9 |

Large shared reads benefit most; modifying all prices consumes much of the memory saving, while unique modified containers stay close to trunk's footprint.
The standard 20-variant product detail page showed no measurable speedup: it hydrates the selected product rather than all sibling entities.

## Consequences

The serializer stays independent of a particular product struct, at the cost of an internal copying contract and small per-wrapper and per-template metadata.
The optimization does not reduce repeated database BLOBs, price calculation or response normalization, and does not guarantee that arbitrary family sizes fit a 512 MiB process.
