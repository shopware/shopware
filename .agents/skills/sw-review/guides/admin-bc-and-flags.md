---
guide: admin-bc-and-flags
title: Are Administration feature flags and deprecations easy to test, announce and remove?
personas: [architecture, ux]
rules:
  - { id: ADMF-002, since: 2026-10-09, source: "coding-guidelines/administration/feature-flags-and-deprecations.md#feature-flags", fixture: "" }
  - { id: ADMF-003, since: 2026-10-09, source: "coding-guidelines/administration/feature-flags-and-deprecations.md#feature-flags", fixture: "tests/guide/admin-bc-and-flags/catch" }
  - { id: ADMF-004, since: 2026-10-09, source: "coding-guidelines/administration/feature-flags-and-deprecations.md#feature-flags", fixture: "" }
  - { id: ADMF-005, since: 2026-10-09, source: "coding-guidelines/administration/feature-flags-and-deprecations.md#feature-flags", fixture: "" }
  - { id: ADMF-008, since: 2026-10-09, source: "coding-guidelines/core/backward-compatibility.md#administration", fixture: "tests/guide/admin-bc-and-flags/catch" }
---

## Why this guide exists

Administration flags and deprecations decide whether extension developers can test against the next major and whether core can delete the legacy path cleanly. Unlike PHP, no PHPStan rule checks flag nesting or deprecation guards in Administration code, and the generated snapshot in `public-api/`, with the block trees, the position identifiers, the data sets, the module routes, the snippet keys, the filters, the directives and the ACL privileges, is the only record of what extensions may rely on. This guide covers flags, the deletable legacy branch and that snapshot; the component API, the deprecation format and runtime guard, the Meteor migration path and intended public breaks belong to the bc-admin guide. Removed entries in it and in the lists it replaced were the most frequent Administration BC comment between August and October 2026 (12 comments).

## Check

- **ADMF-002** Look for one flag switching several unrelated behaviours. It cannot be enabled for one change without the others, and removing it touches unrelated screens. Rule: [Feature flags](../../../../coding-guidelines/administration/feature-flags-and-deprecations.md#feature-flags). Example: none recorded yet.
- **ADMF-003** Look for a flag check inside another flag's branch. Each nesting doubles the states to test, and the inner branch is easily left behind when the outer flag is removed. Combine the condition or separate the branches. Rule: [Feature flags](../../../../coding-guidelines/administration/feature-flags-and-deprecations.md#feature-flags). Example: none recorded yet.
- **ADMF-004** Look at where the old behaviour lives. It must sit in the branch that is deleted with the flag (an explicit `else` or an early return when the flag is off), so removing the flag is a pure deletion. Mixed code keeps legacy behaviour alive after the major. Rule: [Feature flags](../../../../coding-guidelines/administration/feature-flags-and-deprecations.md#feature-flags). Example: in the order list, the flag check wrapped the new code and left the legacy code outside it, so removing the flag would have meant rewriting the method instead of deleting an `if (!isActive) return legacy` branch. The document v2 flow builder had to mark its legacy and new paths by the rework flag in the same way.
- **ADMF-005** Look at the Jest spec of flagged code: both supported flag states need a test, without copying identical tests for both. An untested branch breaks unnoticed when the flag flips at the major. Rule: [Feature flags](../../../../coding-guidelines/administration/feature-flags-and-deprecations.md#feature-flags). Example: the product media form spec copied identical tests for the flag-on and the deprecated path, which doubles maintenance without testing the difference. A cleanup of the major Jest tests dropped tests of a CMS element config whose legacy path still ships until 6.8.
- **ADMF-008** Look for removed or renamed blocks, position identifiers, data sets, module routes, navigation ids, snippet keys, filters, directives and ACL privileges in the snapshot below `public-api/`, for a new placeholder of a snippet key, and for a filter that loses a parameter. Each one is a block, a position, a data set, a route, a menu entry, a text, a filter, a directive or a role that extensions override, render into, read, open, hang their own entries below, translate, call, use in their templates or name as a dependency; regenerating the snapshot makes the tests pass, and merchants lose the app or plugin content on that screen without notice, or see a raw snippet key. Deprecate instead, a snippet key in the `deprecated.json` of its folder, and document it in UPGRADE and RELEASE_INFO. Rule: [Administration](../../../../coding-guidelines/core/backward-compatibility.md#administration). Example: the Administration UI shell rework removed entries from `blocks-list.json`, the predecessor of the snapshot, and regenerated the list, so the meta test stayed green; reviewers asked for deprecations and UPGRADE and RELEASE_INFO entries. Another change removed entries from `position-identifiers.json`, which the snapshot replaced as well, and was flagged as breaking several times in review.

## Do not flag

### CI covers

- Jest `scripts/generate-public-api/snapshot/committed-snapshot.spec.ts`: fails when the sources and the committed snapshot disagree. It cannot see a removal that also regenerates the snapshot; that is ADMF-008.
- ESLint `sw-deprecation-rules/no-deprecated-components`, `no-sw-tabs-usage` and `private-feature-declarations` (core using deprecated components, new exports not `@private`), `sw-test-rules/stabilize-feature-flag` (tests activating shipped flags).

### Legitimate patterns

- Bug fixes and non-breaking changes shipped without a flag; not every change needs the major flag.
- `@private` members and `_`-prefixed identifiers: no deprecation duty.
- Removal of the flag checks and the legacy branch at the major, together with their tests in one PR; the flag stays registered in `feature.yaml`.
- Component API breaks (removed props, slots, methods, required props, Twig blocks inside templates), intended public breaks without discussion (BCADM-001), the deprecation tag format and runtime guard (BCADM-006) and the Meteor `mt-*` migration path (BCADM-007) belong to the bc-admin guide.

## Severity

- `blocking`: a block, a position identifier, a data set, a module route, a navigation id, a snippet key, a filter, a directive or an ACL privilege removed from the snapshot in `public-api/` in a minor without deprecation. Extension content vanishes, or shows a raw snippet key, after the update.
- `major`: nested flags, legacy code outside the deletable branch, or a flagged branch without a test.
- `minor`: one flag covering several behaviours.

## Retired

- ADMF-001 (2026-10-13): flag id spelling is no settled convention; ADR 2026-08-10 uses `V6_X_0_0`, the core guideline `v6.X.0.0`, and both resolve.
- ADMF-006 (2026-10-09): duplicate of BCADM-006 in bc-admin.md.
- ADMF-007 (2026-10-09): duplicate of BCADM-006 in bc-admin.md.
- ADMF-009 (2026-10-09): duplicate of BCADM-001 and its `requires_human` severity anchor in bc-admin.md.
- ADMF-010 (2026-10-09): duplicate of BCADM-007 in bc-admin.md.
