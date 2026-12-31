---
title: Join nested transactions instead of creating savepoints
date: 2026-12-29
area: framework
tags: [dal, database, performance, transaction]
---

## Context

Doctrine DBAL 4 creates a savepoint for every nested transaction.
Each one costs two round trips, `SAVEPOINT` and `RELEASE SAVEPOINT`.
Every DAL write opens a transaction.
An operation which creates an order, writes two more entities and changes the order state twice in one transaction creates nine savepoints.

A savepoint is only useful when a nested part fails, the caller catches the exception and the outer transaction is committed.
Most operations rethrow, so their savepoints have no effect.

On a deadlock MySQL rolls back the whole transaction with its savepoints.
DBAL then fails with error 1305 for each nesting level, which hides the deadlock (https://github.com/doctrine/dbal/issues/6651).

DBAL 3 joined the outer transaction by default.
DBAL removed that, because a caught exception made the outer commit fail in a surprising way.
Without an explicit choice of the caller, joining is therefore not safe.

## Decision

* `RetryableTransaction::atomic()` executes a closure as one all-or-nothing unit.
  Transactions which are nested through `RetryableTransaction` or `RetryableWriteTransaction`, and with them all DAL writes, join it.
  If a joined part fails and the exception is caught, the unit is rolled back and an exception with the original error is thrown.
  Inside a transaction which is not atomic it creates one savepoint, so code which did not choose `atomic()` keeps its behaviour.
* After a deadlock in a nested part the database has ended the transaction, so further nested transactions are refused.
* `RetryableTransaction::recoverable()` creates a savepoint even inside `atomic()`, for writes which are allowed to fail.
* Flows, sales channel tracking, usage data and the cache invalidation storage log or ignore their errors.
  They stay recoverable inside `atomic()`.

We considered these alternatives:

* Joining every nested transaction breaks code which catches errors of DAL writes, for example the dry run of the import.
* Skipping only `RELEASE SAVEPOINT` saves half of the round trips at most and keeps the deadlock problem.
* A parameter on the DAL write methods does not reach the writes of event subscribers.

## Consequences

* Nothing changes for code which does not use `atomic()`.
* Extensions can use `atomic()` for their business operations.
  They must wrap writes whose errors they catch in `recoverable()`, otherwise the whole operation fails.
* Subscribers of other extensions which catch errors of their DAL writes make a surrounding `atomic()` fail.
  The same applies to the import, which repeats a failed batch record by record, and to the document renderers, which collect errors per order.
  This is not silent, and the exception names the solution.
* Transactions which are opened on the connection directly still create a savepoint, for example in the Doctrine transport of Symfony Messenger.
