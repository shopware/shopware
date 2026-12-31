## Introduction

Feature flags enable the developer to create new code which is hidden behind the flag and merge it into the trunk branch, even when the code is not finalized.
We use this functionality to merge breaks into the trunk early, without them already being switched active.
To learn more about breaking changes and backward compatibility, read [Backward compatibility](backward-compatibility.md).

Related ADRs: [Feature flags for major versions](../../adr/2022-01-20-feature-flags-for-major-versions.md) and [Major feature flag inheritance](../../adr/2026-09-25-major-feature-flag-inheritance.md).

### Activating the flag

To switch flags on and off you can use the ***.env*** to configure each feature flag.
Using dots inside an env variable are not allowed, so we use underscore instead:
```
V6_5_0_0=1
```

### Activating whole groups of flags

Any truthy `FEATURE_ALL` value enables every registered feature.
To activate only one major and its sub-features, set the version flag directly, for example `V6_8_0_0=1`.
Explicit environment values and persisted toggles for individual features win over both `FEATURE_ALL` and the parent major.

Standalone major flags are identified by their version-shaped name (for example `v6.8.0.0`).
Omit `major` unless the flag is a sub-feature; in that case, set it to the parent version flag:

```yaml
      - name: JSON_LD_DATA
        default: false
        major: v6.8.0.0
        toggleable: true
```

## Major CI

`FEATURE_ALL=1` does not describe a release state: it also activates unrelated experimental features.
Major CI sets the upcoming version flag directly (for example `V6_8_0_0=1`) in `integration-major.yml`, the major arm of `acceptance.yml`, and the migration suite in `php.yml`.
Update these three workflow settings when the target major changes.
The migration suite also sets its Composer root version to that major.
Migration namespace selection follows the installed Composer version;
the feature flag only controls flagged behavior.

The unit suite is the exception: its bootstrap activates every registered flag regardless of `FEATURE_ALL`,
so a unit test always sees the newest major and has to pin itself explicitly — see [Using flags in tests](#using-flags-in-tests).

## Using flags in PHP

The feature flag can be used in PHP to make specific code parts only executable when the flag is active.

Version-shaped feature flag IDs use four parts, for example `v6.8.0.0`.
Pass that full ID to `Feature` methods.
The three-part release label, for example in `@deprecated tag:v6.8.0`, is not a feature flag ID;
PHPStan rejects it in feature checks.
The `version` of a `BCChange` attribute uses the same three-part label, for example `#[ClassMoved(version: 'v6.8.0', ...)]`.

### Using flags for services

Service configuration runs before the feature registry is initialized.
Do not branch on `Feature::isActive()` in a PHP service configuration file.
Tag a service that must disappear when a major flag is active instead:

```php
$services->set(LegacyService::class)
    ->tag('shopware.inactiveFeature', ['flag' => 'v6.8.0.0']);
```

The compiler pass removes the service definition when the flag is active.
`shopware.feature` has the inverse meaning: it removes the service while the flag is inactive.
Changing `FEATURE_ALL` or an environment flag named like a major version (for example, `V6_8_0_0`) selects a separate container cache on a fresh kernel boot or explicit reboot when the default build directory is used.
With `APP_BUILD_DIR`, the caller must select a different build directory for each major mode.
Already booted kernels keep their compiled container until they are rebooted or replaced.

Symfony service aliases cannot be tagged.
For an alias scheduled for removal, add an adjacent `// @deprecated tag:vX.Y.Z` comment and list its ID under the matching `vX.Y.Z.0` key in `FeatureFlagCompilerPass::ALIASES_TO_REMOVE`.
The compiler pass removes listed aliases when the flag is active, and PHPStan checks that annotated aliases are listed under the correct flag.
Keep `->deprecate(...)` for Symfony's deprecation notice; its version argument is when the deprecation was introduced, not the removal version.

### Using flags in methods

PHPStan's feature-guard extension permits deprecated calls inside a legacy branch guarded by the matching removal-version feature flag.
A named flag alone does not prove the major is inactive: an explicit configuration can override the named flag's `major` inheritance.
Check the removal-version flag as well when keeping a legacy path behind a named flag.
This applies to direct conditions and boolean aliases that have not been overwritten.
Literal callbacks passed to `Feature::callSilentIfInactive()` or `Feature::ifNotActive()` also qualify when their flag matches the removal version.
The extension covers deprecated method calls, construction, constants, properties, `instanceof` checks and catch types.
Other deprecation diagnostics follow the configured ignore rules.
Core retains its existing broad ignore for Shopware class/interface deprecations.

Constructors and factories on deprecated exception classes use `Feature::throwIfActive($majorFlag, $message)`: it stays silent before removal and throws when the flag is active, even inside `Feature::silent()`. 
Error metadata methods remain callable so formatting does not mask the original failure. 
Deprecated factory methods on retained domain exception classes use the ordinary `Feature::triggerDeprecationOrThrow()`; silence internal legacy calls with `Feature::silent()`. 
Factories that remain available but change their return type use `ReturnTypeNarrowing`, not a method deprecation.

Deprecated framework callbacks that are still called normally before removal use `Feature::throwIfActive($majorFlag, $message)` as their first statement.
Unlike `triggerDeprecationOrThrow()`, it emits no notice while the flag is inactive and cannot be silenced once the flag is active.
Use the ordinary deprecation helper for APIs whose callers must migrate now.

Framework discovery methods return a neutral value when the removal flag is active:
event subscribers return `[]` from `getSubscribedEvents()`, Twig extensions return `[]` from `getFilters()` and `getFunctions()`, DAL exception handlers return `null` from `matchException()`, and rules return `null` from `getConfig()`.
`ResetInterface::reset()` and DAL `getPriority()` remain callable without deprecation guards.
PHPStan checks these contracts separately from other public subscriber, listener, DAL-handler, and rule methods, which must use `throwIfActive()`.

When there is no option via the container you can use additional helper functions:

```php
use Shopware\Core\Framework\Feature;

class ApiController
{

  public function indexAction(Request $request)
  {
    // some old stuff
    Feature::ifActiveCall('v6.5.0.0', $this, 'handleNewFeature', $request);
    // some old stuff
  }

  private function handleNewFeature(Request $request)
  {
    // awesome new stuff
  }
}
```

You can also do it in a callback:

```php
use Shopware\Core\Framework\Feature;

class ApiController
{
  public function indexAction(Request $request)
  {
    // some old stuff
    Feature::ifActive('v6.5.0.0', function() use ($request) {
      // awesome stuff
    });
    // some old stuff
  }
}
```

And you can use it for conditions:

```php
use Shopware\Core\Framework\Feature;

class ApiController
{
  public function indexAction(Request $request)
  {
    // some old stuff
    if (!Feature::isActive('v6.5.0.0')) {
      //some old stuff
      return;
    }
    // awesome new stuff
  }
}
```
Putting the old behaviuor inside the if block makes it easier to remove the feature flag later on.

And you can use it simply to throw exceptions:

```php
use Shopware\Core\Framework\Feature;

/**
 * @deprecated tag:v6.5.0 - Class is deprecated, use ... instead
 */
class ApiController
{
  public function indexAction(Request $request)
  {
     Feature::triggerDeprecationOrThrow('v6.5.0.0', 'Class is deprecated, use ... instead');
  }
}
```

### Announcing a deprecation before its replacement is stable

A deprecation whose replacement only ships behind a major flag would warn about something that cannot be migrated to yet.
Announce it anyway and mark it with `silentUntil`, naming the flag that makes the replacement available:

```php
use Shopware\Core\Framework\Feature;

/**
 * @deprecated tag:v6.9.0 - Remove with the legacy document implementation
 */
public function getDocumentMediaFile(): ?MediaEntity
{
    Feature::triggerDeprecationOrThrow(
        'v6.9.0.0',
        Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.9.0.0', 'getDocumentFiles()'),
        silentUntil: 'v6.8.0.0',
    );

    return $this->documentMediaFile;
}
```

Until `v6.8.0.0` is active the call returns without doing anything, so there is no need to exclude the method from `DeprecatedMethodsThrowDeprecationRule` via a `reason:*` annotation.
Once the flag is active the deprecation is emitted, and it throws as usual as soon as `v6.9.0.0` is active.
A marked deprecation may name a major flag that is not registered yet, it only warns until that flag exists.

### Removing Twig blocks

Use a Twig documentation comment directly before the block declaration to preview block removal with its major feature flag:

```twig
{## @deprecated tag:v6.8.0 - Use current_block instead. ##}
{% block old_block %}
    ...
{% endblock %}
```

The annotation uses the three-part removal label `vX.Y.0`, mapped to the canonical `vX.Y.0.0` feature flag. An unregistered future flag keeps the block available. Invalid removal annotations on documented blocks raise a Twig syntax error. Ordinary `{# ... #}` comments do not change behavior.

With the flag inactive, the block registers and renders normally. With it active, the declaring template no longer registers the block and skips its normal invocation, including extension overrides. Explicit calls to the missing core block and executed `parent()` calls without a parent definition raise Twig errors. Extensions may still define and explicitly invoke their own block of the same name.

Nested blocks keep their own registrations. If a supported child must still render after removing its wrapper, invoke it separately in the major path. Documentation on templates, macros, and other constructs does not remove blocks. This mechanism does not emit runtime deprecation notices.

The flag is checked when a template instance is constructed and when its block declaration is rendered. Compiled template classes can be reused in either mode. After switching modes, use a fresh Twig environment; already loaded template instances retain their block registrations. Keep the same feature state for the lifetime of a Twig environment.

## Planning public API changes

Plan an API break for the next major with the matching attribute from `Shopware\Core\Framework\Deprecation\BCChange`,
for example `#[ParameterTypeNarrowing(version: 'v6.8.0', parameterName: 'id', newType: 'string')]`.
These attributes describe a future contract change; they are not deprecations and the current API must remain usable until the announced version.
Do not use `@deprecated reason:*` for this purpose:
those annotations are treated as actionable deprecations by third-party static analysis even when there is no replacement today.

Choose the attribute according to the affected audience.
A `CallSiteCompatibilityChange` can break code that invokes a method, including a `parent::` call in a subclass.
An `ExtenderCompatibilityChange` can break a subclass's override declaration or its inheritance relationship.
Some attributes affect both.
Use a real `@deprecated` annotation only when functionality is removed or has a replacement that callers must use now.

For a planned change whose legacy use can be identified while the current API is executed (`BecomesAbstract`, `NewRequiredParameter`, `ParameterRemoval`, or `ParameterTypeNarrowing`),
keep the old behavior and call `Feature::triggerDeprecationOrThrow()` only for the incompatible legacy use.
This provides a runtime migration signal before the declared signature change.
Framework-invoked methods are the exception because the framework would trigger the warning for legitimate calls.

Use a `vX.Y.Z` version, parameter names without `$`, `::class` for class references, and the actual default value for `NewOptionalParameter`.
PHPStan validates these conventions and rejects attributes that do not describe a real future change.

### Moving a class

Use `#[ClassMoved]` when a supported class keeps its implementation but moves to a new fully qualified class name:

```php
use Shopware\Core\Framework\Deprecation\BCChange\ClassMoved;

#[ClassMoved(
    version: 'v6.8.0',
    previousClassName: 'Shopware\OldNamespace\ExampleClass',
)]
class ExampleClass
{
}
```

Move the implementation to the canonical namespace and register the previous and canonical names in `ClassAliasRegistry::ALIASES`.
Use a string literal for `previousClassName`: the previous name is compatibility metadata and must not become a new Core source reference.
Update all Core callers to the canonical name.

When the moved class is a dependency-injection service, keep the previous class name as a deprecated service alias of the canonical service.
Add release information for the available replacement and an upgrade entry for removing the alias in the announced version.

Do not retain a compatibility subclass or duplicate the implementation. `class_alias()` preserves one runtime class identity.
PHPStan validates the attribute, runtime alias, optional service alias, and canonical Core references.

### Using flags in tests

In unit tests, current major feature flags are active by default.
Test legacy/off behavior by disabling the relevant flag with the `#[DisabledFeatures]` attribute instead of calling `Feature::fake()` just to activate the current major flag.

`#[DisabledFeatures]` only works in the unit suite: the feature-flag test extension processes `Shopware\Tests\Unit\` (plus namespaces registered via `FeatureFlagExtension::addTestNamespace()`).
In integration tests the flag state comes from the job configuration (the version flag in each major lane), the attribute has no effect, and the test runner rejects it — a test carrying it fails the run.
When an integration test must not run under a specific flag state, skip it at runtime with `Feature::skipTestIfActive()` / `Feature::skipTestIfInActive()`.

```php
use Shopware\Core\Test\Annotation\DisabledFeatures;

class ProductTest
{
  #[DisabledFeatures(['v6.5.0.0'])]
  public function testLegacyFeature()
  {
     // test code
  }
}
```

While two majors are in flight, pin a test to the older one by disabling the newer major.
For example, with 6.8 and 6.9 in flight, `#[DisabledFeatures(['v6.9.0.0'])]` asserts the 6.8 state, `#[DisabledFeatures(['v6.8.0.0', 'v6.9.0.0'])]` the state before either major.

In integration tests, the suite may run multiple times with different feature-flag states.
Keep using `Feature::skipTestIfActive()` or `Feature::skipTestIfInActive()` when a scenario only makes sense for one state of a flag.
This can also be used in the `setUp()` method.
That is also how an integration test pins itself to a single major; for example, `Feature::skipTestIfActive('v6.9.0.0', $this)` keeps it out of the 6.9 lane.

```php
use Shopware\Core\Framework\Feature;

class ProductTest
{
  public function testNewFeature()
  {
     Feature::skipTestIfActive('v6.5.0.0', $this);

     // test code
  }
}
```

## Using flags in the administration

Also in the JavaScript code of the administration the flags can be used in various ways.

### Using flags for modules

You can also hide complete admin modules behind a flag:
```javascript

Module.register('sw-awesome', {
    flag: 'v6.5.0.0',
    ...
});
```

### Using flags in JavaScript

To use a flag in a VueJS component you can inject the feature service and use it.

```
inject: ['feature'],
...
featureIsActive(flag) {
    return this.feature.isActive(flag);
},
```

### Using flags in templates

When you want to toggle different parts of the template you can use the flag in a VueJs condition if you injected the service in the module:
```html
<sw-field type="text" v-if="feature.isActive('v6.5.0.0')"></sw-field>
```

### Using flags in config.xml

When you want to toggle config input fields in config.xml like [basicInformation.xml](https://github.com/shopware/shopware/blob/trunk/src/Core/System/Resources/config/basicInformation.xml), you can add a `flag` element like this:

```xml
<input-field type="bool" flag="v6.5.0.0">
  <name>showTitleField</name>
  <label>Show title</label>
  <label lang="de-DE">Titel anzeigen</label>
  <flag>v6.5.0.0</flag>
</input-field>
```

## Using flags in the storefront

In the Storefront it works nearly similar to the admin.

### Using flags in storefront JavaScript

```
import Feature from 'src/helper/feature.helper';
...
data() {
   if (Feature.isActive('v6.5.0.0')) {
        console.log('v6.5.0.0 is active')
   }
 };
```

### Runtime deprecations in storefront JavaScript

Mark deprecated APIs with `@deprecated tag:v6.8.0` and name the replacement, or state that there is no replacement.
Call `window.Feature.triggerDeprecationOrThrow('v6.8.0.0', message)` where the deprecated behavior is used, before executing that behavior.
Before the removal flag is active, the helper preserves the old behavior and warns only when `window.debug` is enabled.
With the removal flag active, it throws regardless of debug mode.
Use the registered four-part flag name, even when the annotation uses the three-part release version.

If the entire method is deprecated, call `triggerDeprecationOrThrow` before its existing logic.
Include the removal version and replacement in the message:

```js
/** @deprecated tag:v6.8.0 - Use replacementMethod() instead. */
oldMethod() {
    window.Feature.triggerDeprecationOrThrow(
        'v6.8.0.0',
        'oldMethod() will be removed in v6.8.0.0. Use replacementMethod() instead.',
    );

    // Existing method logic.
}
```

If only one behavior inside a method is deprecated, put the guard inside that branch, before the deprecated behavior.
Shared setup may run before the guard; it does not have to be the first statement in the method.
Supported branches must remain usable with the removal flag enabled.
The condition below is an example; use the condition that selects your deprecated behavior:

```js
/** @deprecated tag:v6.8.0 - Legacy submission will be removed. */
submit(options) {
    // Shared setup for both paths.

    if (options.legacy) {
        window.Feature.triggerDeprecationOrThrow(
            'v6.8.0.0',
            'Legacy submission will be removed in v6.8.0.0. Use the default submission behavior instead.',
        );

        // Existing legacy submission logic.
        return;
    }

    // Supported submission logic.
}
```

Guard methods and static helpers in their own body, deprecated plugin classes in `init()`, and deprecated property writes in the setter.
Do not trigger deprecations during module evaluation: importing the module does not mean the deprecated API was used.
For removed plugin options, use `this._deprecateOption(key, majorFlag, hint)`.
A change to an option's default does not make every access to that option deprecated; select the default through the feature flag instead.
Keep supported callers on the replacement path when the major flag is active, and verify both normal and major modes in tests.

The Storefront ESLint rule `sw-core-rules/require-deprecation-guard` checks directly annotated functions, methods, getters and setters, and the own `init()` method of a class with a class-level deprecation.
It requires a matching guard somewhere in that callable's body, including conditional branches and statements after other work.
It does not prove execution order, reachability or which condition needs the guard.
A guard in a nested function or callback does not guard the enclosing callable.
Both `window.Feature` and a default import from `helper/feature.helper` are recognized.

For a parameter-only deprecation, put the annotation on its `@param` line, for example `@param {boolean} legacy @deprecated tag:v6.8.0 - The parameter is ignored.`.
A standalone `@deprecated tag:...` line marks the entire callable as deprecated.

This initial rule skips explicitly `@private` callables, fields, options, and class-level deprecations without an own `init()`.
Those skipped cases still need review to choose the appropriate runtime strategy.
For another static-only exception, use a narrow ESLint disable with an explanation rather than a dummy guard.
There is no automatic fix because the replacement message and conditional behavior require judgment.
The rule's regression tests run with the usual Storefront Jest suite (`npm run unit`).

### Using flags in storefront templates

```
{% if feature('v6.5.0.0') %}
    <span>Feature is active</span>
{% endif %}
```


## Using flags in plugins

Feature flags can also be used in plugins.
Among other things, by adding your own flags, but also the use of the major feature flag is an intended use case.

### Major feature flag

As mentioned before, we use the major feature flags (for example `v6.5.0.0`, `v6.6.0.0`) to signal breaks within the code ahead of time.
This is an incredible help in the preparation of the next major release, as otherwise all breaks would have to be made within a short period of time.

This procedure can also be applied to plugins, which also use this flag and internally query it to either prepare the plugin for the next major or to support multiple Shopware major versions with one plugin version.
Since each major feature flag remains after the corresponding release, they can be used as an alternative version switch to the php equivalent `version_compare`.

### Own plugin flags

<alert-box type="warning">This is internal only and we may break this behaviour at any time!</alert-box>

When you need to implement a feature flag for a plugin you can't edit the feature.yaml or provide an override for it,
so you have to register the new flag "on the fly".

```php
    private const FEATURE_FLAGS = [
        'paypal:v1.0.0.0'
    ];
...
    public function boot(): void
    {
        Feature::setRegisteredFeatures(
            array_merge(array_keys(Feature::getAll()), self::FEATURE_FLAGS),
            $this->container->getParameter('kernel.cache_dir') . '/shopware_features.php'
        );
...
```

Now your own feature flag can be handled like every core flag.
