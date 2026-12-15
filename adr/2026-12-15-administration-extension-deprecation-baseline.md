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

* Once the exit plan lets its unasserted deprecations fail, every one of them fails at once.
* Outside a test, for example while a spec file imports the extension's modules, nothing records a deprecation.
  The production guard throws there once the major flag is active, and the extension cannot baseline it.
  An extension that reads `Shopware.State` while its modules load fails most of its suites in the major run.

Core's own baseline, `src/core/deprecation-baseline.json`, is core's debt and is not the place for an extension's usages.

## Decision

An extension keeps its own deprecation baseline in `.shopware-admin-deprecation-baseline.json` beside its Jest config, in the config's `rootDir`.
It has the format of core's baseline: the deprecation message, then the usage site, then the runs (`default`, `major`) that need it.
A usage site in the extension's files is the path relative to the baseline's folder, so the baseline travels with the extension.

The shared Jest setup picks the file up when it exists:

* A deprecation the baseline lists for the current run passes, in a test and outside a test, where it does not throw either.
* A deprecation that core's baseline lists is core's debt: it passes and stays out of the extension's baseline.
* A full run under `DEPRECATION_BASELINE=update` writes the usages of its run into the baseline, and creates the file when it is missing.
* A full run fails on usages the baseline lists that no spec needs anymore, like core's run.

The baseline does not decide whether unasserted deprecations fail: they still fail only in the platform's own run, with or without the file.
The Administration's own run keeps core's baseline only.

## Consequences

* An extension creates its baseline with `DEPRECATION_BASELINE=update composer admin:test-extensions -- --only=<extension>`, once without and once with the major flag, for example `V6_8_0_0=1`, and commits it.
* Extensions can record their deprecations before any of them fail, and fix them at their own pace.
* Core's run, core's baseline and its reporter configuration are unchanged.
* When the earlier decision's exit plan removes `isPlatformDeprecationRun()`, every extension fails on the unasserted deprecations its baseline does not list, and this baseline is how it keeps the ones it cannot fix yet.
