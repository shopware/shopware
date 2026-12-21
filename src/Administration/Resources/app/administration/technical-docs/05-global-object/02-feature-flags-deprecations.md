# Feature Flags & Deprecations

## Purpose

The feature flag system in Shopware 6 administration serves two primary purposes:

1. **Feature Rollout Control**: Enable gradual rollout of new features, allowing for A/B testing, beta releases, and controlled feature activation
2. **Deprecation Lifecycle Management**: Manage the deprecation process by providing warnings and controlling the removal timeline of deprecated functionality

For normative rules, see [Administration feature flags and deprecations](../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md).

## Feature Flag System

### Architecture

The feature flag system is built around the `Feature` class located in `src/core/feature.ts`. This static class provides a centralized registry for all feature flags and their activation states.

```typescript
// Core Feature class structure
export default class Feature {
    static flags: { [featureName: string]: boolean } = {};
    
    static init(flagConfig: { [featureName: string]: boolean }): void
    static getAll(): { [featureName: string]: boolean }
    static isActive(flagName: string): boolean
    static triggerDeprecationOrThrow(majorFlag: string, message: string): void
}
```

### Flag Sources

Feature flags are sourced from multiple locations:

1. **Backend Configuration**: Flags are passed from the backend via the global `_features_` object
2. **Build-time Configuration**: Flags can be set during the build process
3. **Runtime Evaluation**: Flags are evaluated at runtime through the `Feature.isActive()` method

### Initialization

Feature flags are initialized early in the application bootstrap process in `src/core/shopware.ts`:

```typescript
/** Initialize feature flags at the beginning */
if (window.hasOwnProperty('_features_')) {
    Feature.init(_features_);
}
```

The `_features_` object is a global window property that contains all feature flag configurations passed from the backend.

### Global Type Definition

Feature flags are properly typed in the global type definitions:

```typescript
interface Window {
    _features_: {
        [featureName: string]: boolean;
    };
}

const _features_: {
    [featureName: string]: boolean;
};
```

## Usage Patterns

### 1. Conditional Component Rendering

Feature flags can be used in Vue templates for conditional rendering:

```vue
<template>
    <div v-if="isFeatureActive('NEW_FEATURE')" class="new-feature">
        <!-- New feature content -->
    </div>
    <div v-else class="legacy-feature">
        <!-- Legacy content -->
    </div>
</template>

<script>
export default {
    methods: {
        isFeatureActive(flagName) {
            return Feature.isActive(flagName);
        }
    }
}
</script>
```

### 2. Enabling Alternative Services/Logic Branches

Feature flags can control service behavior and logic branches:

```typescript
// In service or component logic
if (Feature.isActive('USE_NEW_API')) {
    // Use new API implementation
    return this.newApiService.getData();
} else {
    // Use legacy API implementation
    return this.legacyApiService.getData();
}
```

### 3. Runtime Feature Detection

Access feature flags directly through the global object:

```typescript
// Direct access to feature flags
if (window._features_.V6_8_0_0) {
    // Execute version-specific logic
}
```

## Deprecation Management

### Deprecation Annotation Standard

Deprecated Administration APIs use the standard deprecation annotation format:

```typescript
/**
 * @deprecated tag:v6.8.0 - Will be removed, use NewComponent instead
 */
```

The annotation format includes:
- `@deprecated` tag
- `tag:vX.X.X` version when the deprecation was introduced
- Description of the deprecation and recommended replacement

### Deprecation Process

See [Administration feature flags and deprecations](../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md) for the required process.

### ESLint Deprecation Rules

The codebase uses ESLint rules to enforce deprecation standards:

```typescript
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
```

This rule ensures proper handling of deprecated features and prevents inappropriate usage.

### Runtime Deprecation Guards

`Feature.triggerDeprecationOrThrow(majorFlag, message)` guards a deprecated API where it is consumed. While
`majorFlag` is inactive it warns in development builds, once per message. Once the flag is active it throws:

```typescript
Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'oldMethod() is deprecated. Use newMethod() instead.');
```

Code that has to stay backward compatible until the major, in core or in an extension, keeps the old path in
an `if (!Feature.isActive(...))` and runs it inside the experimental `Feature.silence()`, like the PHP
`Feature::silent()`. The old path may still call deprecated APIs without reporting them, while calls outside
of it still report:

```typescript
// @deprecated tag:v6.8.0 - The old locale registration will be removed.
if (!Shopware.Feature.isActive('V6_8_0_0')) {
    Shopware.Feature.silence('V6_8_0_0', () => {
        this.initModuleLocales();
    });
} else {
    registerModuleLocales();
}
```

Templates wrap the deprecated components of the old path in the renderless `sw-silence-deprecations` component.
It silences only the first level of components inside of it, ignoring plain HTML elements and `<template>`.
Those components are silenced with everything they render themselves: the deprecation plugin's report of them and
their deprecated props, and what they report while Vue knows the running component (`setup`, `data`, lifecycle
hooks, rendering). Everything below them in the same template, their slot content, reports:

```twig
<sw-silence-deprecations flag="V6_9_0_0">
    <div>
        <sw-tabs>          {# level 1: silenced, including all of sw-tabs' own insides #}
            <sw-card />    {# level 2: reports #}
        </sw-tabs>
    </div>
</sw-silence-deprecations>
```

So a wrapper like `sw-popover` silences its deprecated implementation, but not what its users put into its
`<slot />`:

```twig
{# @deprecated tag:v6.8.0 - The `sw-popover-deprecated` branch will be removed. #}
<sw-silence-deprecations v-if="!feature.isActive('V6_8_0_0')" flag="V6_8_0_0">
    <sw-popover-deprecated v-bind="$attrs"><slot /></sw-popover-deprecated>
</sw-silence-deprecations>
<mt-floating-ui v-else v-bind="$attrs"><slot /></mt-floating-ui>
```

A component that an extension's block override puts on the first level is silenced too; one on a deeper level
reports. The
wrapper renders no element of its own, so attributes on it go nowhere.

Both silence nothing once the major is active, so a use outside of its branch still throws, and an unknown flag
silences nothing and logs an error. `Feature.silence()` only covers synchronous code: the silencing ends when the
callback returns, so a returned promise throws. The component does not reach the bindings the template evaluates
itself, like `:value="deprecatedComputed"`, nor event handlers, watchers that are not `immediate`, and code after an
`await`, which run while Vue knows no running component. Wrap those in `Feature.silence()`.

`sw-deprecation-rules/silence-callback-shape` keeps core's `Feature.silence()` calls in this shape.
The flag is a major flag as a string literal, like `'V6_8_0_0'` or `'v6.8.0.0'`, and the callback is written in place and is not `async`.
A callback whose result is unused has a block body, because an override of the method it calls may return a promise.
The autofix turns `() => this.oldMethod()` into `() => { this.oldMethod(); }`.
An old path that is async assigns its promise inside the callback and awaits it outside:

```typescript
let loading;
Shopware.Feature.silence('V6_8_0_0', () => {
    loading = this.loadSalesChannels();
});
await loading;
```

Components and props carry a `deprecated` option instead, which `src/app/plugin/deprecation.plugin.ts`
checks in a global `beforeCreate()` hook: a deprecated component on every creation, a deprecated prop
whenever the parent supplies it. The message names the path of components that use it. As the error is
thrown inside a Vue hook, Vue's error handling applies: a development build aborts the mount, a
production build logs the error and keeps rendering.

A `majorFlag` that is not registered, like the typo `V6_8_0` or the minor `V6_7_5_0`, can never become
active. It logs a console error instead of the warning. So does a `deprecated` option that is no version,
like `true`.

Jest silences the `[Deprecation]` warnings through `global.allowedErrors`, because the suite runs both
sides of a flag. A test that asserts a warning spies on `console.warn`.

Deprecated APIs that stay usable past the next major, like the deprecated `$tc` and the vue-i18n 8 argument
order, use the major of their removal, e.g. `V6_9_0_0`. Put the caller and the replacement into the message, so
every call site is reported once and stays actionable. See `src/core/helper/i18n-legacy-syntax.helper.ts`.

A `Component.override()` of a guarded `computed` or method reports a deprecation of its own when a development build
builds the component, with or without `this.$super()`, because the override stops working once the member is removed.
The component factory finds the guard as the first statement of the overridden member.
A `Component.extend()` that redefines a guarded `computed` or method of its parent reports one as well, because the
redefinition keeps the name of a removed member that overrides of the extending component rely on.
Rename the redefinition, or deprecate it with a guard of its own, which ends the report.
Once the major is active, each report logs an error instead of throwing, as a throw would keep the whole component
from rendering.
An override or extension registered inside `Feature.silence()` of the member's major is not reported, so an
extension can keep a backward compatible override for older versions:

```typescript
if (!Shopware.Feature.isActive('V6_8_0_0')) {
    const register = () => Shopware.Component.override('sw-example', { methods: { oldMethod() { /* … */ } } });
    // `Feature.silence()` exists since 6.7.17.0.
    Shopware.Feature.silence ? Shopware.Feature.silence('V6_8_0_0', register) : register();
} else {
    Shopware.Component.override('sw-example', { methods: { newMethod() { /* … */ } } });
}
```

`sw-deprecation-rules/require-deprecation-guard` keeps every `@deprecated tag:vX.Y.Z` declaration on this
lifecycle. What the marker sits on decides what it requires:

| The marker sits on | Required |
|---|---|
| a function, method, `computed` accessor, getter or class constructor | `triggerDeprecationOrThrow()` with the tag's major as its **first** statement |
| a component, in its file header or on its `export default` | the root `deprecated` option, with the tag's version |
| a prop | the prop's `deprecated` option, with the tag's version |
| a value, type, import, lifecycle hook, `data`, `watch`, `provide`, `inject`, store `state` or `getters`, or a statement at the top level of a file, like a `Component.register()` call | nothing |
| a statement inside a function | a branch of the tag's major around it, or a member marked for that major that holds it, see below |

A file header without a component covers every export of the file. `@private`, `_`-prefixed and `#private`
declarations are skipped. A class core creates on its own, like an API service, may guard each method instead of
its constructor. Any other function core runs on its own takes an
`eslint-disable-next-line sw-deprecation-rules/require-deprecation-guard -- <reason>`.

A deprecated component carries its marker in its own file, because the rule only reads the file it lints.
A marker on its `Component.register()` call does not mark the component.

The rule also checks the other way round: every `triggerDeprecationOrThrow('<flag>', …)` call needs a
`@deprecated tag:` marker on a declaration or statement that encloses it, or in the file header, and the nearest
of them has to announce the major of the flag. A guard of a deprecated argument or usage pattern takes a
`// @deprecated tag:vX.Y.Z - …` comment right above it.
Such a marker announces no public element.

A marker alone removes nothing, so a `@deprecated tag:` marker above a statement inside a function needs something that removes the statement in the tag's major:
a branch of that major's flag around it, like `if (!Shopware.Feature.isActive('V6_9_0_0')) { … }` with its own marker above it, code after an early exit of that major, or a member marked for that major that holds the statement, also in a callback inside it or in the `get` or `set` of a marked computed.
The marker names the major of that branch or member.
Markers that belong to something else are left to the checks that own them: above a branch of a major flag (`deprecation-branch-shape`), above a guard or an `if` that starts with one, above a local function or class, which needs a guard of its own, and above `this.x = …` in a constructor, which declares a class member.

A deprecated `async` function follows its guard with a microtask hop, so a caller's `Feature.silence()` covers only the guard and the body still reports its own deprecated calls:

```typescript
async saveOld(): Promise<void> {
    Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'sw-example.saveOld() is deprecated. Use save() instead.');
    // Ends the caller's `Feature.silence()` before the body, so it silences only this guard.
    await Promise.resolve();
    await this.repository.save(this.entity);
}
```

The guard stays the first statement, where the component factory finds it for overrides, and a function with nothing after its guard needs no hop.
The rule reports a missing hop, and the editor offers to insert it.
`--fix` does not insert it, because the hop runs the rest of an existing member a microtask later, which a change of its own has to test.

The `deprecated` option is an object literal with a string `version`, so the rule can compare it with the marker.
A marker counts once it follows the grammar of `valid-api-markers`, which reports any other.
The inline config of a `Component.register('sw-x', { … })` call is not covered.

A `@deprecated tag:vX.Y.Z - Will be private` marker counts as `@bc-change BecomesPrivate` and needs no guard.
A method that only loses a parameter carries `@bc-change ParameterRemoval version:vX.Y.Z parameter:<name>`
instead of `@deprecated`, because the method stays. The guard of that parameter takes a `// @deprecated tag:` comment
right above it, see [the public API snapshot ADR](../../../../../../../adr/2026-11-10-administration-public-api-snapshot.md).

Pair runtime warnings with an autofixable ESLint rule where the migration is mechanical, like
`sw-core-rules/no-tc-translation`, and enable it in the extension tooling (`extension-tooling/eslint.mjs`).

## Coding Guidelines

See [Administration feature flags and deprecations](../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md).

## Migration Path When Flag Removed

See [Administration feature flags and deprecations](../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md).
At a major, [the sweep](#sweeping-a-major) does the mechanical part.

## Sweeping a major

`npm run codemod:sweep-major -- v6.8.0` removes what a major deprecated wherever a mechanical edit can do it.
It runs `sw-deprecation-rules/sweep-major-deprecations` over `src/`, pass after pass until nothing changes, and writes the files.
The lint never runs that rule.
When files still change after the last pass, it lists them and exits with 1; run it again.

Keep the major flag in `feature.yaml` until its legacy branches are gone, the ones the sweep removes and the ones a person rewrites.
The public API break check reports breaks otherwise.

The sweep makes these changes:

- It keeps the side of a branch that runs with the major flag on and deletes the `@deprecated tag:v6.8.0` marker comments directly above it.
  That covers `if`/`else` in either order, early exits with the dead code after them, ternaries, decided `&&` and `||`, `v-if`/`v-else` chains and `v-show`.
  A bare `<template>` that held the kept side is unwrapped.
- It removes `it.deprecated('v6.8.0.0')` tests, the `describe()` blocks they leave without a test, with their hooks, and the spec files it left without a test.
  A marker of the major in the file header of such a spec goes with its tests.
- It removes members of `props`, `computed`, `methods`, `watch` and classes marked `@deprecated tag:v6.8.0` that start with their runtime guard or are `@private`, once neither their file nor the template it imports uses them.
- It removes the attributes and elements that a template marker names with one of these wordings:

  ```twig
  {# @deprecated tag:v6.8.0 - Remove `:rule-filter`, the rule select then uses its default rule filter. #}
  {# @deprecated tag:v6.8.0 - The `@loading-change` handler will be removed. #}
  {# @deprecated tag:v6.8.0 - Remove `<sw-help-text>`. #}
  ```

- On the files it changed, it removes the imports, the constants without side effects, the destructured names, the functions and the types that nothing uses any more.

It leaves these for a person and lists them at the end:

- a condition the flag does not decide, like `hasTabs && feature.isActive('v6.8.0.0')`, a flag read as a value, and a flag on a later link of an `else if` chain,
- a condition that runs code before the flag check, like `this.load() && !feature.isActive('v6.8.0.0')`,
- a `v-if` chain with a Twig tag between its links, like a `v-else` in the next block, and a `v-show` or an element marker that would remove an element more links of its chain follow,
- a marked member that its file or template still uses, and a marker that names nothing on its element,
- a spec without a test that had none before, and a spec it removed the tests from that still calls code, which may register tests.

It does not touch these at all:

- public members without a runtime guard, `data()` entries, and whole components, files and Twig blocks marked for the major,
- uses in other files, like a component that extends the one it changed,
- `allowDeprecation()` patterns of the removed deprecations, unused parameters, and tests the removal left without an assertion.
  The lint reports these after the sweep.

After the sweep, review `git diff` and work through the list:

```bash
npm run codemod:sweep-major -- v6.8.0
npm run lint:fix
npm run format:fix
npm run lint:types
npm run unit
composer admin:generate-public-api
git grep -n "tag:v6.8.0" -- src
```

Remove the flag from `feature.yaml` once `git grep` finds no branch of it any more.

## Common Patterns

### Version-Based Flags

Version-based feature flags are commonly used for deprecation management:

```typescript
// Flag naming pattern for versions
V6_8_0_0  // Enables features/warnings for version 6.8.0.0
V6_7_0_0  // Features that were introduced in 6.7.0.0
```

### Component Replacement

Feature flags are often used when replacing components:

```typescript
/**
 * @deprecated tag:v6.8.0 - Will be removed, use mt-button instead
 */
export default {
    name: 'sw-button',
    // Legacy component implementation
};
```

### Service Evolution

Feature flags help evolve services while maintaining compatibility:

```typescript
// Service method with feature flag
getData() {
    if (Feature.isActive('NEW_DATA_SOURCE')) {
        return this.getDataFromNewSource();
    }
    return this.getDataFromLegacySource();
}
```

## Debugging and Development

### Accessing Feature Flags in DevTools

Feature flags can be inspected and modified in browser DevTools:

```javascript
// View all active feature flags
console.log(window._features_);

// Check specific flag
console.log(Feature.isActive('FEATURE_NAME'));

// View all flags via Feature class
console.log(Feature.getAll());
```

### Testing with Feature Flags

For testing rules, see [Administration feature flags and deprecations](../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md). Feature flags can be initialized in tests:

```javascript
describe('Component with feature flag', () => {
    beforeEach(() => {
        Feature.init({ NEW_FEATURE: false });
    });

    it('should show legacy behavior when flag is off', () => {
        // Test legacy behavior
    });

    it('should show new behavior when flag is on', () => {
        Feature.init({ NEW_FEATURE: true });
        // Test new behavior
    });
});
```

This comprehensive system ensures smooth feature rollouts and manageable deprecation cycles while maintaining code quality and developer experience.
