---
name: shopware-admin-js
description: >
  Apply Shopware Administration JS/TS/Vue coding rules. Use when editing Admin UI code
  (.js/.ts/.vue) under src/Administration, including Jest specs and ACL-backed
  components. Also use for issue-style requests that change Admin behavior, such as
  "#12345: Improve the filter settings in the product listing config", or "add a button
  to the product detail page", even when no file is named. Not for PHP/server code,
  Storefront code, or PR text.
license: MIT
---

# Shopware Admin JS

Keep general Administration structure, tech stack, docs links, and scripts in `src/Administration/Resources/app/administration/AGENTS.md`.

## Code

- Use TypeScript for new code.
- Do not introduce public API breaks without prior discussion.
- Model new code on the reference implementations listed in `src/Administration/Resources/app/administration/AGENTS.md`, not on the code next to it.
- For Admin UI that reads or persists DAL entities or associations, update matching ACL privilege mapping and migrations for existing roles when needed.
- After adding, renaming, moving or removing a block, a position identifier or a data set, registering a component, or changing a prop, a method, a service, a store, a member of the `Shopware` object, a route or navigation entry of a module, a key of an English snippet file, its placeholders, its plural forms or whether it is a list, a filter, a directive, or an ACL privilege, run `composer admin:generate-public-api` and commit the updated files in `src/Administration/Resources/app/administration/public-api/`.
  `scripts/generate-public-api/snapshot/committed-snapshot.spec.ts` fails with "The snapshot in public-api/ is stale" otherwise, and Jest runs limited to the changed module do not catch it.
- After adding, removing or updating a package in `src/Administration/Resources/app/administration/package.json`, run `composer admin:generate-commonjs-dependencies` and commit the updated `eslint-rules/deprecation-rules/no-vite-8-pitfalls.packages.json`.
  `scripts/extensionTooling/generate-commonjs-dependencies.spec.ts` fails with "no-vite-8-pitfalls.packages.json is stale" otherwise.
- To remove, rename or change a public element, follow its change pattern in `coding-guidelines/administration/feature-flags-and-deprecations.md` ("Change patterns").
  `composer admin:check-public-api -- <base> <head>` names the pattern of every break in its `Fix:` line and prints the marker to copy.

## Tests

- Write Jest tests for new frontend behavior and for bug fixes that change behavior; style-only changes need none.
- For snippet-only changes or new translations using an existing error-rendering path, run snippet linting instead of adding tests that only assert translated text.
- Keep tests next to the code under test with `.spec.ts` when adding new TypeScript tests.
- Split very large specs into a `.spec/` directory by behavior group.
- Tag every new test with `@regression`, `@behavior` or `@characterization` in a doc comment; the first two link their source with `@see`.
  Read `src/Administration/Resources/app/administration/technical-docs/11-code-quality/04-test-annotations.md` before tagging.

## Detailed Guidelines

- Read `coding-guidelines/administration/architecture.md` when changing Admin architecture, component registration, services, state, or module patterns.
- Read `coding-guidelines/administration/testing.md` when adding or restructuring Administration Jest tests.
- Read `coding-guidelines/administration/feature-flags-and-deprecations.md` when touching Admin feature flags, deprecations, or BC behavior, including markup changes inside the blocks of a public component template.
