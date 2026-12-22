---
title: Classify the parking rates of the default tax rates
date: 2026-12-22
area: checkout
tags: [tax, vat, tax-rule, migration, defaults]
---

## Context

[Own the default tax rates end to end](2026-11-26-own-the-default-tax-rates-end-to-end.md) stops a country's reduced slots when the published reduced rates change, and keeps a country unresolved when a rate is published both as a parking rate and as a reduced rate.
BE, CY, GR, LU and PT publish a rate as both.
Under that rule they would have stayed unresolved on every run, and the dataset check would have blocked the monthly pull request for good.

## Decision

The dataset stores `publishedParkingRates` beside `publishedReducedRates`.
A country is flagged only when its published reduced set or its published parking set changes.
A rate that is published as both no longer makes a country unresolved by itself.

`unresolved[iso]` holds `publishedReducedRates` and, when it is not empty, `publishedParkingRates`.
The codeowner classifies the change as before and moves both published sets into the dataset.

## Consequences

1. The five countries above no longer block the pull request on every run.
2. A change to either published set still holds the pull request until the codeowner classifies it.
3. The dataset carries one more published set per country, which the codeowner keeps in step when classifying.
