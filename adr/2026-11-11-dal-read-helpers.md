---
title: DAL read helpers for single records, ids and existence checks
date: 2026-11-11
area: framework
tags: [dal, performance, administration]
---

## Context

Many reads in core, in extensions and in the Administration need only one of these answers:

* Does a record exist that matches the criteria?
* What is the id of the first matching record?
* What is the first matching record?
* What is the record with this id?

The DAL has no method for these questions.
Callers build them from `search()`, `searchIds()` and the criteria settings.
The cheap form needs three settings: `searchIds()` instead of `search()`, a limit of 1, and no total count.
Callers often miss one of them:

* `search()` instead of `searchIds()` loads and hydrates the whole entity, with its associations, to read one id or to check for `null`.
* Without a limit, `search()->first()` hydrates every matching row and keeps one.
* In the Administration, the JS `Criteria` uses an exact total count by default.
  The server then runs an extra `SELECT COUNT(*)` over the whole result whenever a page is full, so every `limit 1` check with a hit pays for the count.

## Decision

### PHP: `exists()`, `firstId()`, `first()` and `get()` on the repositories

We add four methods to `EntityRepository` and `SalesChannelRepository`:

```php
public function exists(Criteria $criteria, Context $context): bool;

public function firstId(Criteria $criteria, Context $context): ?string;

public function first(Criteria $criteria, Context $context): ?Entity;

public function get(string $id, Context $context, ?Criteria $criteria = null): ?Entity;
```

`SalesChannelRepository` takes a `SalesChannelContext` instead of a `Context`.

Each method works on a clone of the criteria, so the caller's object does not change:

```
one = clone(criteria) with limit 1, offset null, total count mode NONE

exists(criteria)  = searchIds(one).getIds() !== []
firstId(criteria) = searchIds(one).firstId()
first(criteria)   = search(one).getEntities().first()

get(id, criteria) = search(clone(criteria) ?? new Criteria()
                        with ids [id], limit null, offset null, total count mode NONE
                    ).getEntities().get(id)
```

Filters, associations and sortings of the caller's criteria stay.
The helpers drop the offset, so `first()` returns the first match and `exists()` checks for any match.
A caller that needs a later record uses `search()` with an offset.
`get()` drops the limit and the offset because either one sends `search()` through the entity searcher and adds an id query.
Without them, `search()` reads the entity directly when the criteria has no term, sortings, queries, group fields or filters on to-many associations.

The argument order of `get()` matches `get()` in the Administration.
It is the most common of these reads, with about 140 call sites in core.

`firstId()` returns and `get()` takes a single string id, so they do not support entities with a combined primary key, such as mapping definitions.
`exists()` and `first()` support them.

### Administration: `exists()`, `firstId()` and `first()` on `Repository`

We add three methods to `src/core/data/repository.data.ts`, with the same read options as `search()` and `searchIds()`:

```ts
exists(criteria: Criteria, contextOrOptions?: apiContext | RepositoryCacheOptions, cacheOptions?: RepositoryCacheOptions): Promise<boolean>;

firstId(criteria: Criteria, contextOrOptions?: apiContext | RepositoryCacheOptions, cacheOptions?: RepositoryCacheOptions): Promise<string | null>;

first(criteria: Criteria, contextOrOptions?: apiContext | RepositoryCacheOptions, cacheOptions?: RepositoryCacheOptions): Promise<Entity<EntityName> | null>;
```

Each copies the criteria with `Criteria.fromCriteria()` and sets the page to 1, the limit to 1 and the total count mode to 0.
As in PHP, the copy starts at the first match, even when the caller's criteria is on a later page of a listing.
`exists()` and `firstId()` call `searchIds()`, and `first()` calls `search()`.

`get()` copies its criteria with `Criteria.fromCriteria()` before it sets the ids.
Today it changes the ids of the caller's criteria, and after this change it leaves the caller's criteria as it is.
Its server read does not change.
When the request has ids, the server ignores the limit, the page and the total count mode, so `get()` already runs no count and no limited id search.

## Consequences

### Core

* New callers use `exists()`, `firstId()`, `first()` and `get()` for these reads.
  Existing call sites change when they are touched.

### Extensions

* `EntityRepository` and `SalesChannelRepository` are marked `@final`, so the new methods do not break subclasses.
  Decorating them is already not supported.
* `StaticEntityRepository` extends `EntityRepository`, and `StaticSalesChannelRepository` extends `SalesChannelRepository`.
  Tests can stub the new methods with the existing search queue.
* Subscribers to criteria and search events also see the helper reads.
  `exists()` and `firstId()` show up as `searchIds` reads with a limit of 1.
* Administration plugins that mock `Repository` in Jest only need the new methods when the code under test calls them.

### Administration

* `get()` no longer changes the caller's criteria.
* `exists()`, `firstId()` and `first()` make the cheap read the short one.
  The JS `Criteria` default for `search()` and `searchIds()` does not change.
