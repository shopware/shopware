---
guide: hot-path-writes
title: A write that changes nothing still locks
personas: [architecture]
rules:
  - { id: WRITE-001, since: 2026-12-04, source: ".agents/skills/sw-review/guides/hot-path-writes.md", fixture: "tests/guide/hot-path-writes/catch" }
  - { id: WRITE-002, since: 2026-12-04, source: ".agents/skills/sw-review/guides/hot-path-writes.md", fixture: "" }
---

## Why this guide exists

Indexers and updaters run for every batch of every write and every full reindex, next to checkout and stock updates on the same rows. An `UPDATE`, a `DELETE` or a locking read (`SELECT ... FOR UPDATE`) added there is usually reviewed as "one more query". Under `REPEATABLE READ`, InnoDB locks every row the statement scans, not only the rows it changes. A statement that matches nothing can therefore still block other writers. An unconditional `UPDATE` in `CheapestPriceUpdater::update()` changed 0 rows in the normal case, held row locks on all variants of the batch's parents, and made a concurrent stock update on one of those variants run into a lock wait timeout.

## Check

- **WRITE-001** Look for a new `UPDATE`, `DELETE` or locking read (`SELECT ... FOR UPDATE`, `FOR SHARE`) in code that runs per indexing batch or per request, whose `WHERE` reaches the rows through an index but filters them by a column without one (or scans without an index). InnoDB locks every scanned row, so the statement holds locks even when it changes nothing, and it competes with stock updates and other indexer workers. Read first and write only the rows that need it, addressed by primary key; a locking read locks only the rows the transaction goes on to write, selected by primary key and in a stable order (`ORDER BY id`), so two workers cannot lock them in opposite order; wrapping the write in `RetryableQuery` or `RetryableTransaction` only retries deadlocks and does not remove the lock contention. When neither the diff nor the table's migrations/schema confirm that the `WHERE` is covered by an index, ask for a measurement instead of guessing: the statement run inside an open transaction on a shop with demo data, for the case where it changes no row, with the number of row locks the transaction holds and the `EXPLAIN` output. Set `requires_human: true`. Example: `CheapestPriceUpdater.php` ran `UPDATE product SET cheapest_price = NULL WHERE parent_id IN (:ids) AND version_id = :version AND cheapest_price IS NOT NULL` on every batch; `cheapest_price` has no index, so all variants found through `fk.product.parent_id` were locked while 0 rows changed.
- **WRITE-002** Look for a new write that selects its rows with the same condition as a `SELECT` already running in the same method. The check costs a second round trip per batch although the read already sees the rows. Add the column to the existing `SELECT`, collect the affected ids in PHP and run the write only when the list is not empty. Example: `CheapestPriceUpdater.php` already read the variants with `WHERE parent_id IN (:ids) AND version_id = :version` a few lines below the new `UPDATE`; folding the check into that query halved the queries of the step.

## Do not flag

Legitimate patterns:

- A write or locking read whose `WHERE` narrows the scan via the primary key or a unique key (even with extra guard predicates on those already-matched rows), such as `SELECT ... FROM product WHERE id IN (:ids) AND version_id = :version ORDER BY id FOR UPDATE` in `ProductCategoryDenormalizer.php`.
- Writes in migrations: the migrations guide owns them.
- Writes in commands, scheduled tasks and message handlers that run once and not per batch.
- Inserts through `MultiInsertQueryQueue` (and the `RetryableQuery` / `RetryableTransaction` wrapper itself — it handles deadlocks, though it does not exempt a wrapped write from WRITE-001).
- The number of queries alone, when the PR description already names it: that is a product trade-off, not a finding.

## Severity

- `major`, category `performance`: a write or locking read on a per-batch or per-request path that locks rows the transaction does not change, on a table with concurrent writers such as `product` (WRITE-001).
- `major`, category `performance`, `requires_human: true`: the index coverage of such a statement is unclear and no measurement is given. No finding once the measurement shows no locks beyond the changed rows.
- `minor`, category `performance`: a redundant round trip without a locking effect (WRITE-002).

## Retired

(none yet)
