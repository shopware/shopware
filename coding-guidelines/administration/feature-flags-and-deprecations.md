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
{# @deprecated tag:v6.8.0 - The `v-else` branch with `sw_example_select` will be removed. #}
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

- Either branch may come first, see [Removable flag branches](#removable-flag-branches) for the shapes and the marker above the branch.
- Give the new markup new blocks, because a template cannot define a block twice; keep the old blocks unchanged in the old branch.
- Mark each old block with ``{# @deprecated tag:v6.8.0 - Use `sw_example_entity_select` instead. #}``.
- Inject `feature` in the component, the template reads it.
- Keep the old JavaScript path running while the flag is inactive, for example the loading in `created` or a watcher, behind `!this.feature.isActive('V6_8_0_0')`.
- Deprecate the members that only the old path needs.
  Core calls them from the old path on purpose, so wrap these calls in `Shopware.Feature.silence('V6_8_0_0', () => { ... })`.
  The callback must be synchronous, so also silence deprecated calls inside a `.then()` of the old path.
  `sw-deprecation-rules/silence-callback-shape` checks the flag and the callback.
- A deprecated member that the old markup calls directly, like a `@search` handler, runs on every use before the major, and no template can silence it.
  It has no guard and states why, see [Runtime guards](#runtime-guards).
  Bound outside of the old branch, give its element a marker that names the attribute, see [Using deprecated APIs](#using-deprecated-apis).
  Lint does not check this marker, because the member has no guard.
- Test the new markup with `it.activeFeatureFlags(['v6.8.0.0'])` and the old one with `it.deprecated('v6.8.0.0')`, see the [Jest helper ADR](../../adr/2026-08-06-administration-jest-feature-flag-helpers.md).
  Tests of the old markup can live in a separate `<component>.legacy.spec.js` next to the main spec.
- Document the new blocks and the switch in the release notes and the removed markup in the upgrade notes.

## Removable flag branches

At the major, the branches of the major flag are removed mechanically.
The side of a branch that runs once the flag is active stays, the other side goes.
That only works where the major flag decides the branch on its own, whatever the other operands of the condition are.
`sw-deprecation-rules/deprecation-branch-shape` checks this in scripts and templates.

These shapes are removable:

- `if` and `else` in either order, also an early exit like `if (Shopware.Feature.isActive('V6_8_0_0')) { …; return; }`
- a ternary like `Shopware.Feature.isActive('V6_8_0_0') ? newValue : oldValue`
- a condition the flag decides alone: `isActive(…) || other` is always true in the major, `!isActive(…) && other` always false
- `v-if` with `v-else`, and `v-show`, with the new or the old branch first
- the flag on the first link of an `else if` or `v-else-if` chain

A named flag may stand beside the major flag in such a condition, but only the major flag decides the branch.

These shapes are rejected, because the sweep would have to rewrite logic:

- a condition the flag leaves open, like `hasTabs && feature.isActive('v6.8.0.0')`.
  Branch on the flag alone and keep `hasTabs` inside the branch.
- the flag read as a value: returned, assigned, passed as an argument, bound to a prop, or used as a `??` default.
  The sweep cannot follow the value to the code it switches, so branch where that code is.
  A check inside a `{{ }}` interpolation is always rejected, also as the test of a ternary, so branch around the markup with `v-if` and `v-else`.
- the flag on a later link of an `else if` or `v-else-if` chain
- a flag that is not a string literal, because lint cannot tell which major it checks

Every branch carries a marker of the flag's major directly above it, so a reader sees what the major removes:

```js
// @deprecated tag:v6.8.0 - The loading of the old settings will be removed.
if (!Shopware.Feature.isActive('V6_8_0_0')) {
    this.loadOldSettings();
}
```

A ternary takes the marker directly before itself, or above the innermost statement or object property around it.
Put it before the ternary when the ternary is the value of a member, like a `data()` entry or `provide`,
because the public API snapshot reads a marker above the member as the member's own deprecation:

```js
data() {
    return {
        label:
            // @deprecated tag:v6.8.0 - The old label will be removed.
            Shopware.Feature.isActive('V6_8_0_0') ? this.newLabel : this.oldLabel,
    };
},
```

In a template the marker is a Twig comment `{# … #}` or an HTML comment `<!-- … -->` directly above the element with the condition, inside its block.
A branch directly inside a member whose doc comment marks it `@deprecated` for the same major needs no marker of its own, because the major deletes the whole member.
A member marked for another major does not mark the branch, so the branch needs its own marker.

A `@deprecated tag:` comment above a plain statement in a function removes nothing, so `sw-deprecation-rules/require-deprecation-guard` reports it.
Put the statement into a branch of that major's flag with the comment above the branch, as above, or into a member marked `@deprecated` for that major, also into a callback in it or the `get` or `set` of a marked computed.
The rule leaves out a comment above a branch of a major flag, a runtime guard or an `if` that starts with one, a local function or class, which needs a guard of its own, and `this.x = …` in a constructor, which declares a class member.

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
A deprecated `async` member hops a microtask right after its guard, so a caller's `Feature.silence()` covers only the guard and the body still reports its own deprecated calls.
`sw-deprecation-rules/require-deprecation-guard` checks the hop, and the editor offers to insert it:

```js
Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'sw-example.saveOld() is deprecated. Use save() instead.');
// Ends the caller's `Feature.silence()` before the body, so it silences only this guard.
await Promise.resolve();
```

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

### Using deprecated APIs

Core code that still uses a deprecated API keeps the use in a branch that the major removes, and silences it there.
`sw-deprecation-rules/no-unguarded-deprecated-use` checks every use that reports at runtime:
a call or read of a member with a runtime guard, of the component itself, a component it extends, an injected or `Shopware.Service()` service or the `Shopware` object,
and in a template a deprecated component, a deprecated prop or the old usage of a component.
It reads the deprecations from the public API snapshot and the guards from the sources.

- `unguarded`: the use still runs once the major flag is active.
  Move it into a branch that the flag of its major or an earlier one removes, like `if (!Shopware.Feature.isActive('V6_8_0_0')) { … }` or `<template v-if="!feature.isActive('v6.8.0.0')">`, or into a member marked `@deprecated` for that major.
  A named flag removes nothing at the major, and `v-show` still renders.
  The `v-if` or `v-else-if` of an element runs before it decides, so a use in it counts as removed only after the check, like `oldTotal` in `v-if="!feature.isActive('v6.8.0.0') && oldTotal"`.
- `unsilenced`: the use only runs before the major, but reports its deprecation there.

A use is silenced:

- synchronously inside `Shopware.Feature.silence()` of its major, up to the first `await` or a callback that runs later, like a `.then()`;
- in the body of a member marked `@deprecated` for its major, whose caller silences the call, up to the first `await`;
- through a private `deprecated…` wrapper, which reads the member inside `Feature.silence()` or with `readDeprecatedComputed()`;
- as a component or a passed prop on the first level of `<sw-silence-deprecations flag="V6_8_0_0">`, which the editor offers to wrap around the element.

A component that is itself deprecated still silences its deprecated children.

A binding or a handler outside of a flag branch, like `:rule-filter="ruleFilterDeprecated"`, runs only what its member allows, but the major leaves the attribute behind when it deletes the member.
Name the attribute or the member in backticks, in a marker of the member's major directly above the element:

```twig
{# @deprecated tag:v6.8.0 - Remove `@loading-change`. #}
<sw-order-promotion-field
    @loading-change="updateLoading"
/>
```

A marker that starts with `Remove` and names the attribute, like this one, lets [the sweep of the major](../../src/Administration/Resources/app/administration/technical-docs/05-global-object/02-feature-flags-deprecations.md#sweeping-a-major) remove it.

What only runtime knows stays the job of Jest: `<component :is>`, `<router-view>`, `this[name]`, `$refs`, mixins, decorated services, and which handler a deprecated emit reaches.

### Deprecation baseline

Jest lets known usages of deprecated APIs pass when they are listed in the deprecation baseline.
In the running Administration, a deprecation whose message is listed in the baseline logs a console error instead of throwing once the major flag is active.
The baseline only shrinks: CI fails a pull request that adds an entry, see the [lint gate](../../src/Administration/Resources/app/administration/technical-docs/11-code-quality/01-lint-gate.md#deprecation-baseline).
After removing a use, drop its entries with both commands:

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

Some kinds of `@bc-change`, such as `ParameterDefaultValueChange` or `ReturnTypeNarrowing`, have no pattern of their own.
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
