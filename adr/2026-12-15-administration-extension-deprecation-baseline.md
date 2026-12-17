---
title: Administration extensions keep their own deprecation baseline in Jest
date: 2026-12-15
area: administration
tags: [administration, deprecation, extension-api, jest]
---

## Context

[Fail on Administration deprecations only in core's own tests](2026-10-23-fail-on-administration-deprecations-only-in-core-tests.md) stops extension Jest runs from failing on unasserted deprecations.
Its exit plan expects extensions to baseline the deprecations they cannot fix yet, once they run their specs on the extension tooling's shared Jest setup (`extension-tooling/jest.mjs`).

An extension on that setup has no baseline to record them in:

* Once its unasserted deprecations fail, every one of them fails at once.
* Outside a test, for example while a spec file imports the extension's modules, nothing records a deprecation.
  The production guard throws there once the major flag is active, and the extension cannot baseline it.
  An extension that reads `Shopware.State` while its modules load fails most of its suites in the major run.

Core's own baseline, `src/core/deprecation-baseline.json`, is core's debt and is not the place for an extension's usages.

## Decision

An extension keeps its own deprecation baseline in `.shopware-admin-deprecation-baseline.json` beside its Jest config, in the config's `rootDir`.
It has the format of core's baseline: the deprecation message, then the usage site, then the runs (`default`, `major`) that need it.
A usage site in the extension's files is the path relative to the baseline's folder, so the baseline travels with the extension.

An extension's run on the shared Jest setup fails on unasserted deprecations, like the platform's own run, and checks them against that baseline:

* An unasserted deprecation the baseline does not list fails the test.
  Without the file, the baseline lists nothing.
* A deprecation the baseline lists for the current run passes, in a test and outside a test, where it does not throw either.
* A deprecation that core's baseline lists is core's debt: it passes and stays out of the extension's baseline.
* A full run under `DEPRECATION_BASELINE=update` writes the usages of its run into the baseline, and creates the file when it is missing.
* A full run fails on usages the baseline lists that no spec needs anymore, like core's run.
  A run split into shards checks this across all of them, also like core's run: each shard writes the usages it needed to the folder in `DEPRECATION_BASELINE_SHARD_DIRECTORY`, and `checkDeprecationBaselineShards.js` checks the baseline against the files of all shards.

Moving to the shared setup is what makes an extension's unasserted deprecations fail: the setup that lets it baseline them also enforces them.
An extension with its own Jest setup that loads core's test setup keeps the earlier decision until its exit plan.
The Administration's own run keeps core's baseline only.

## Consequences

* An extension that moves to the shared setup creates its baseline in the same change, with `DEPRECATION_BASELINE=update composer admin:test-extensions -- --only=<extension>`, once without and once with the next major as `--target`, for example `--target=6.8`, and commits it.
* From then on, a new unasserted deprecation fails its run, and it fixes the baselined ones at its own pace.
* An extension already on the shared setup fails on its unasserted deprecations after the update, until it creates its baseline.
  The setup is experimental, so this does not wait for a major.
* Core's run, core's baseline and its reporter configuration are unchanged.
* The earlier decision's exit plan, removing `isPlatformDeprecationRun()`, then only changes the runs of extensions with their own Jest setup.
