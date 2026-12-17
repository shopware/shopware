# Administration feature flags and deprecations

Follow the general feature-flag rules in [core feature flags](../core/feature-flags.md). These Administration-specific rules cover JavaScript, Vue, and Admin extension APIs.

## Feature flags

- Use feature flags for temporary rollout or deprecation branches, not as permanent configuration.
- Use uppercase flag names for Administration JavaScript flags, for example `V6_8_0_0` or `ADMIN_COMPOSITION_API_EXTENSION_SYSTEM`.
- Keep each flag focused on one behavior or migration path.
- Avoid nested feature flags; they create hard-to-test state combinations.
- Keep the old behavior inside the branch that will be deleted when the flag is removed.
- Test both relevant flag states when both branches are still supported.

## Template changes

Twig blocks, slot content, rendered components, CSS classes and `$refs` of a public component template are extension points.
Keeping the block names is not enough:
replacing the component inside a block, removing slot content or renaming classes breaks extensions that override, style or reach into it.
Search for precedents before changing such markup, for example with `grep -rn "feature.isActive('v6.8.0.0')" --include=*.twig src/Administration`.

Put such a change behind the major flag and keep the old markup in the branch that is removed at the major.
This is the pattern [Rename](#rename) for blocks:

```twig
<template v-if="feature.isActive('v6.8.0.0')">
    {% block sw_example_entity_select %}
    <sw-entity-single-select ... />
    {% endblock %}
</template>

<template v-else>
    {% block sw_example_select %}
    <sw-single-select ... />
    {% endblock %}
</template>
```

- Give the new markup new blocks, because a template cannot define a block twice; keep the old blocks unchanged in the `v-else` branch.
- Mark each old block with ``{# @deprecated tag:v6.8.0 - Use `sw_example_entity_select` instead. #}``.
- Inject `feature` in the component, the template reads it.
- Keep the old JavaScript path running while the flag is inactive, for example the loading in `created` or a watcher, behind `!this.feature.isActive('V6_8_0_0')`.
- Deprecate the members that only the old path needs.
  Core calls them from the old path on purpose, so wrap these calls in `Shopware.Feature.silence('V6_8_0_0', () => ...)`.
  The callback must be synchronous, so also silence deprecated calls inside a `.then()` of the old path.
- A deprecated member that the old markup calls directly, like a `@search` handler, runs on every use before the major.
  It has no guard and states why, see [Runtime guards](#runtime-guards).
- Test the new markup with `it.activeFeatureFlags(['v6.8.0.0'])` and the old one with `it.deprecated('v6.8.0.0')`, see the [Jest helper ADR](../../adr/2026-08-06-administration-jest-feature-flag-helpers.md).
  Tests of the old markup can live in a separate `<component>.legacy.spec.js` next to the main spec.
- Document the new blocks and the switch in the release notes and the removed markup in the upgrade notes.

## Deprecations

- Mark deprecated Administration APIs with `@deprecated tag:vX.Y.Z - ...` and name the replacement.
  An element that stays but changes gets a `@bc-change` marker instead, see [Change patterns](#change-patterns).
- A snippet key has no comment, so mark it in a `deprecated.json` beside the `en.json` of its folder, for example `{ "sw-order.detail.title": "@deprecated tag:v6.8.0 - Use {@link sw-order.detail.headline} instead." }`.
  The server does not load that file.
- Mark an ACL privilege in the comment above its role, or above the `addPrivilegeMappingEntry` call for all roles of the entry.
- Guard a deprecated public API at runtime where it is consumed, see [Runtime guards](#runtime-guards). `sw-deprecation-rules/require-deprecation-guard` enforces this, and that every runtime guard has a `@deprecated tag:` marker.
- Document the migration path when deprecating public Administration extension points.
- Do not introduce new internal callers of deprecated APIs; move core/Admin code to the replacement.
- At the major, remove the flag checks, the legacy branch, obsolete tests, and stale documentation in the same change.
  The major flag itself stays registered in `feature.yaml` (default on, not toggleable), because plugins use it as a version switch.
  Every other flag is removed from `feature.yaml` once it is enabled.

### Runtime guards

Call `Shopware.Feature.triggerDeprecationOrThrow()` first thing in a deprecated global API, service method, exported function, or component `methods` / `computed` member. It warns in development builds before the major and throws once the major flag is active:

```ts
Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-example.oldMethod() is deprecated. Use newMethod() instead.');
```

Annotate a deprecated component or prop with the `deprecated` option instead. The deprecation plugin guards the component every time it is created, and the prop every time a parent supplies it:

```js
Component.register('sw-example', {
    deprecated: { version: 'v6.8.0.0', comment: 'Use "mt-example" instead.' },

    props: {
        emptyImagePath: {
            type: String,
            required: false,
            deprecated: { version: 'v6.8.0.0', comment: 'Use "emptyIcon" instead.' },
        },
    },
});
```

Pass a registered major flag and a version like `v6.8.0.0`. Anything else could never throw, so it logs a console error instead.

The guard is the first statement, so no early return or condition skips it.

`@private` symbols and identifiers starting with `_` are no public contract and need no guard.
Neither do values, types, lifecycle hooks, `data`, `watch`, `provide`, `inject`, store `state` and `getters`, which core runs for every instance or have no use to guard.
Any other deprecated function that core itself runs on every use states why it has no guard:

```ts
// eslint-disable-next-line sw-deprecation-rules/require-deprecation-guard -- the boot sequence runs it until Vuex is removed
export default function initState() {}
```

See the [ADR](../../adr/2026-08-10-administration-javascript-deprecation-guards.md).

For now, only specs inside the platform's `src/` fail on unasserted deprecations.
In the Jest run of an extension that reuses core's test setup, they are still recorded, so `toHaveTriggered()` works, and majors a test activates still throw.
See the [ADR](../../adr/2026-10-23-fail-on-administration-deprecations-only-in-core-tests.md).

### Deprecation baseline

Jest lets known usages of deprecated APIs pass when they are listed in the deprecation baseline.
In the running Administration, a deprecation whose message is listed in the baseline logs a console error instead of throwing once the major flag is active.
To update it, run both commands:

```bash
DEPRECATION_BASELINE=update composer admin:unit
```

```bash
DEPRECATION_BASELINE=update composer admin:unit:major
```

## Change patterns

A change pattern is the one way core makes a kind of change to the public API of the Administration.
The public API break check names the pattern in the `Fix:` line of a break, for example `Fix: pattern "Block move". ...`, and fills in the names and the marker to add.
The grammar of the markers and the kinds of `@bc-change` are in [the public API snapshot docs](../../src/Administration/Resources/app/administration/technical-docs/11-code-quality/03-public-api-snapshot.md#markers).

Every pattern follows these rules:

- Additive first: the new name, block or parameter exists before the old one goes.
  Without it, a plugin cannot change its code once and run on both versions.
- While the major flag is off, core keeps using the old way, so plugin overrides of the old way keep running.
  Core switches behind the major flag.
- Jest tests cover both flag states as long as both paths exist.
- Where the legacy use is detectable at runtime, guard it, see [Runtime guards](#runtime-guards).

| Pattern | For | Marker |
| --- | --- | --- |
| [Removal](#removal) | An element that goes away | `@deprecated tag:vX.Y.Z - <what to do instead>` |
| [Rename](#rename) | An element that gets a new name, type or place | `@deprecated tag:vX.Y.Z - Use {@link <new name>} instead.` |
| [Parameter removal](#parameter-removal) | A method that loses a parameter | `@bc-change ParameterRemoval` |
| [New required parameter](#new-required-parameter) | A method that gets a required parameter | `@bc-change NewRequiredParameter` |
| [Prop becomes required](#prop-becomes-required) | An optional prop that becomes required | `@bc-change PropBecomesRequired` |
| [Block move](#block-move) | A block that moves under another parent block | `@bc-change BlockMoved` |
| [Scope variable removal](#scope-variable-removal) | A block that loses a template variable | `@bc-change ScopeVariableRemoval` |
| [Category change](#category-change) | An ACL privilege that moves to another category | `@bc-change RegistryGroupChange` |
| [Becomes private](#becomes-private) | A public element that becomes `@private` | `@bc-change BecomesPrivate` |

The other kinds of `@bc-change`, such as `ParameterDefaultValueChange` or `ReturnTypeNarrowing`, have no pattern of their own.
Announce such a change with its marker, which the `Fix:` line of the finding prints, and make it in the major.

When no pattern fits, ask the Administration team in the pull request before making the break.
Once they agree, a person adds an entry with the reason to `src/Administration/Resources/app/administration/public-api-accepted-breaks.json`, which has a code owner.
The format is in [the public API snapshot docs](../../src/Administration/Resources/app/administration/technical-docs/11-code-quality/03-public-api-snapshot.md#groups).

### Removal

- Keep the element and mark it `@deprecated tag:vX.Y.Z - <what to do instead>`.
- Keep a block even when it is empty.
  An extend child that inherits the block can keep `{% parent %}` instead.
- Mark a snippet key in the `deprecated.json` of its folder, and an ACL privilege, or a privilege it depends on, in the comment above it, see [Deprecations](#deprecations).
- Core moves to the replacement behind the major flag.
  While the flag is off, core keeps calling a member that plugins override, see the rules above.
- The element gets a runtime guard.
- In the major, remove it.

### Rename

- Add the element under its new name and keep the old one.
  Mark the old one `@deprecated tag:vX.Y.Z - Use {@link <new name>} instead.`.
- Use the same pattern for a change that plugin code cannot follow in place:
  - a member whose type changes gets a new member with the new type
  - a snippet key whose placeholders or meaning change gets a new key with the new text
  - a template ref or a position identifier stays on its element, and the new element gets another one
- For markup inside blocks, see [Template changes](#template-changes).
- In the major, remove the old name.

### Parameter removal

- Keep the parameter and mark the method `@bc-change ParameterRemoval version:vX.Y.Z parameter:<name>`.
- In the major, remove the parameter.

### New required parameter

- Add the parameter as optional, call `Shopware.Feature.triggerDeprecationOrThrow()` when it is missing, and mark the method `@bc-change NewRequiredParameter version:vX.Y.Z parameter:<name>`.
- In the major, make it required.

### Prop becomes required

- Keep the prop optional, call `Shopware.Feature.triggerDeprecationOrThrow()` when it is missing, and mark it `@bc-change PropBecomesRequired version:vX.Y.Z`.
- In the major, make it required.

### Block move

- Keep the block under its old parent while the major flag is off, and move it only with the flag on.
- Mark it `{# @bc-change BlockMoved version:vX.Y.Z parent:<new parent> #}`.
- Plugin overrides of either parent keep working when they render `{% parent %}`.

### Scope variable removal

- Keep the variable available in the block while the major flag is off.
- Mark the block `{# @bc-change ScopeVariableRemoval version:vX.Y.Z variable:<name> #}`.
- In the major, remove the variable.

### Category change

- Keep the ACL privilege entry in its old category while the major flag is off, and register it in the new category only with the flag on.
- Mark it `/** @bc-change RegistryGroupChange version:vX.Y.Z group:<new category> */`.

### Becomes private

- Keep the element public and mark it `@bc-change BecomesPrivate version:vX.Y.Z`.
  `@deprecated tag:vX.Y.Z - Will be private` counts as the same marker.
- In the major, make it `@private`.
