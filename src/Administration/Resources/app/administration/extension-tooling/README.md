# Administration Extension Tooling

This folder ships the TypeScript, ESLint and Jest contract for Administration
extensions. It travels with the Administration package, so a platform checkout,
a Composer install, and a production shop all carry the identical toolchain —
matching the installed Shopware version. Only the way you invoke the commands
differs between a platform checkout and a Composer/Flex install (both are covered
below).

## What lives here

| File | Purpose |
| --- | --- |
| `tsconfig.base.json` | Strict TypeScript preset for extension code (ESNext, Bundler resolution, `noEmit`). Resolves `vue`, `@vue/*`, and `src/*` into the installed Administration. |
| `admin-types.d.ts` | The one type surface: imports the live `global.types.ts`, the generated `entity-schema-definition.d.ts`, `html-shim.d.ts`, and `shopware-virtual-modules.d.ts`. Injected into every extension program via `files`. |
| `eslint.mjs` | Parameterized flat-config factory `shopwareAdminExtension(options)`. All plugins resolve from the Administration's `node_modules`. |
| `jest.mjs` | Jest config factory `shopwareAdminJest(options)`: the Administration's test harness with every path resolved into the installed Administration. The Administration's own Jest config composes it too. |
| `legacy-twig.mjs` | Lint preset for legacy Twig component templates (Twig-Vue processor): `.html.twig`, `.vue.twig` and a name without another extension such as `index.twig`. A server-side template such as `body.xml.twig` is not linted. |
| `codemods.mjs` | Flat-config factory `shopwareAdminCodemods(rules)` used by `administration:upgrade-extensions`. Enables only the given codemod rules. |
| `upgrade-tooling.json` | Names what `administration:upgrade-extensions` consists of: the paths of the Administration it needs and the npm packages it loads, so that a run outside a Shopware installation can fetch and install only those. `scripts/extensionTooling/upgrade-tooling-list.spec.ts` follows the imports of the upgrade tooling and fails when they differ from the list. |
| `host-modules.json` | Declares the bare modules the Administration host provides to extensions at runtime. v1: `vue` only — the Vite externals plugin replaces exactly the bare `vue` import. If a module is added there, it must be added here and to `tsconfig.base.json` `paths` in the same change. |

The `shopware:*` modules (`shopware:utils`, `shopware:data`, `shopware:composables`, `shopware:mixins`,
`shopware:stores`) are not host modules. A Vite plugin generates them from the global `Shopware` object, and
`admin-types.d.ts` provides their declarations. Run `composer admin:generate-shopware-modules` after a
source contract changes. Do not add these modules to this table. See
[`shopware:*` Modules](../technical-docs/05-global-object/04-virtual-modules.md).

## How extensions use it

You normally do not reference this folder manually.

**In a Composer/Flex-installed shop** (the [official installation guide](https://developer.shopware.com/docs/guides/installation/) layout, where the Administration lives under `vendor/shopware/administration`), drive the toolchain through `bin/console`:

```bash
# One-time: install the Administration's Node dependencies (they are not part
# of the Composer package). Re-run only after a Shopware update.
( cd vendor/shopware/administration/Resources/app/administration && npm ci )

bin/console administration:setup-extension-tooling              # generate configs for all installed extensions
bin/console administration:check-extensions -- --only=MyPlugin  # type-check + lint your plugin
bin/console administration:check-extensions -- --all            # check every extension
bin/console administration:test-extensions -- --only=MyPlugin   # run your plugin's specs (see Running specs with Jest)
bin/console administration:generate-entity-schema-types         # (re)generate the entity-schema types
```

The console commands resolve the shop root automatically and forward everything
after `--` to the toolchain, so every option below works the same way. The
tooling also prints these `bin/console` forms in its own guidance when it runs in
a vendor layout, so any next step it suggests is copy-pasteable as-is.

**In a platform (monorepo) checkout**, the equivalent Composer scripts are wired up. From the project root:

```bash
composer admin:setup-extension-tooling          # generate configs for all installed extensions
composer admin:setup-extension-tooling:check    # guaranteed-safe dry-run (writes nothing; exit 1 on drift)
composer admin:check-extensions                 # pick extensions to type-check + lint (interactive picker)
composer admin:check-extensions -- --only=SwagPayPal,MyPlugin   # check specific ones, no prompt
composer admin:check-extensions -- --all                        # check every extension, no prompt
composer admin:check-extensions -- --only=MyPlugin --fix        # apply ESLint autofixes
composer admin:check-extensions -- --only=MyPlugin --update-baseline  # record current findings (see Baseline)
composer admin:check-extensions -- --all --fail-on-skipped      # CI: fail if any writable extension is not checked
composer admin:test-extensions -- --only=MyPlugin               # run your plugin's specs with the Administration's Jest
composer admin:test-extensions -- --only=MyPlugin -- --watch    # Jest options go after a second --
composer admin:setup-extension-tooling -- --help                # full option reference
```

⚠ Options always need the `--` separator — Composer silently swallows anything before it
(`composer admin:setup-extension-tooling --check` runs a plain setup, not a dry-run). For a
dry-run that **cannot** mutate files regardless of the separator, use the dedicated
`composer admin:setup-extension-tooling:check` alias — prefer it in CI.

In an interactive terminal `admin:check-extensions` opens a numbered picker (accepts
numbers, ranges, `a` for all, `w` for writable-only). Non-interactive shells (CI, piped)
check all extensions. `--verbose` additionally prints the underlying tool output for passing
and skipped extensions; `--show-commands` prints the exact vue-tsc/ESLint invocation per
extension; `--fix` forwards to ESLint (vendor-installed extensions only when named via
`--only`).

A writable extension whose own config does not compose the preset is visibly skipped (never
silently green), and by default the run still exits 0 with a prominent yellow warning so
incremental adoption stays possible. **In CI, add `--fail-on-skipped`**: it makes any skipped
or blocked writable extension exit 1, so `exit 0` cannot mean "checked nothing" (vendor
extensions keep their separate `--strict-vendor` policy). A partially unknown `--only`
selection (e.g. a renamed extension) fails the whole run and names the unknown entries rather
than silently checking only the ones that still match.

Setup discovers every installed extension with Administration sources from
`var/plugins.json` (refresh it with `bin/console bundle:dump` after installing or
activating a plugin) and generates root `tsconfig.json` / `eslint.config.mjs`
projections, so IDEs and a shop-wide `eslint .` see exactly what the check command
checks. A marker-fenced block in the project `.gitignore` covers them (skipped when
the entries already exist; opt out with `--no-gitignore`).

Every discovered extension is **bridged automatically** in the same run — custom
and vendor-installed alike, no separate command. There is no bridge-less mode:
linting and type-checking against the Administration only work through the
generated configs.

- A git-ignored, self-explaining `.shopware/` bridge lands beside each extension's
  Administration folder, holding the machine-specific paths and composing the
  preset.
- An extension without configs gets two small ones scaffolded beside the bridge:

  ```jsonc
  // tsconfig.json
  { "extends": "./.shopware/tsconfig.json", "include": ["src/**/*.ts", "src/**/*.vue"] }
  ```
  ```js
  // eslint.config.mjs
  import shopware from './.shopware/eslint.mjs';
  export default [ ...shopware, /* your own rules */ ];
  ```

  Under `custom/plugins/` commit them and edit them freely — add your own options
  and rules — as long as the `extends`/import stays. The check uses your committed
  configs, so what runs is what you see.
- Existing configs are never overwritten: setup leaves them alone, and the check
  prints a `why:` naming what is missing plus a `fix:` with the exact edit to add.
- One bridge per directory that owns a config: a multi-bundle package with one
  shared config gets a single shared bridge, independent per-root configs get one
  each. `-- --root-config=<Extension>:<dir>` forces a shared bridge for a layout
  the grouping cannot infer, and the config scaffolded there makes that choice
  self-perpetuating.
- A bridge that cannot be written (a read-only vendor directory, say) degrades to
  a warning — those sources stay covered by the root `tsconfig.json`.

## Uses of the Administration that it does not have

`administration:check-extensions` looks the uses of the Administration in your extension up in the `public-api.json` that setup writes for the installed Administration.
It also covers the Administration components of the installed Storefront, such as `sw-theme-manager-detail`, when `var/plugins.json` lists the Storefront bundle.
Two ESLint rules of the preset read it:

- `sw-deprecation-rules/no-unknown-public-api` is on by default. It warns about a block your override template overrides that the component does not have, about `$super('<name>')` for a name the component does not have, and about a snippet key in a namespace of the core, such as `sw-order.…`, that neither the core nor your extension defines.
  When none of the blocks of a template is in its component, the warning says that the whole template has no effect: the Administration then renders the template of the component as it is.
  It also hints at the override of a private component, once per file, and at each use of a private member of a public component, with the prefix `Private API, no compatibility promise:`.
  This is the check that still works after an update, when the removed names and their deprecations are gone.
- `sw-deprecation-rules/no-removed-public-api` only runs with `--target`, see [Upgrading to a new Shopware major](#upgrading-to-a-new-shopware-major).

Both report warnings, so they never fail the check and never go into the baseline.
When one of them finds something, the check shows the ESLint output of the extension, which a passing run hides otherwise, and a line such as `Installed Administration: 2 use(s) not found or private.`
Pass `publicApiSeverity: 'off'` to `shopwareAdminExtension()` to switch the check against the installed Administration off, or `'error'` to fail on it.

The hints on private components and members are shown by default.
To hide them and keep the other warnings, pass `publicApiPrivateHints: false`:

```js
export default shopwareAdminExtension({
    tsconfigRootDir: import.meta.dirname,
    publicApiPrivateHints: false,
});
```

The check lints with this config, so an extension whose only findings are such hints prints the same as one without findings.
If you configure the rule yourself, the option is `privateHints: false`.
Without a `public-api.json`, for example in an editor before the first setup run, neither rule reports anything.

What the check cannot know:

- **Names of other extensions.** It only knows the core and the Storefront. A block that another extension adds to a core component, and that your extension overrides, is reported as not found. A component that is no core component, such as one of another extension, is never checked.
- **Keys outside your snippet files.** A snippet key counts as your own when an `administration.json` or `<locale>.json` file below your `main.js` or `main.ts` defines it, the files the server loads for your extension. It also counts when a script below that folder passes the default import of a `.json` file to `Shopware.Locale.extend()` or to `Locale.extend()` of `const { Locale } = Shopware`, wherever the `.json` file lies. A key that another bundle of the same plugin or another extension defines is reported, and so is a key that a script outside that folder registers, or that reaches `Locale.extend()` another way, for example as an inline object, a JavaScript module or through `const sw = Shopware`.
- **What the Administration model does not read.** Members that a component gets from a mixin or from the component it extends are not part of it, so `$super` of such a name is reported. Uses in `<script setup>` components are not found.
- **Unresolved targets.** A file whose override target cannot be resolved, for example a registration through a function of your own, gives no block and no member use.
- **Dynamic names.** A snippet key built at runtime, such as `` `sw-order.${name}` ``, is not checked.

## Upgrading to a new Shopware major

`administration:check-extensions -- --target=6.8` also warns about every use of the Administration in your extension that the next major removes or changes:
the components you override or extend, the members your overrides declare or read, the blocks you override, and snippet keys, position identifiers and data sets.
It looks each use up in the `public-api.json` that setup writes, so it only knows what the installed Administration announces.
`--target` accepts only the next major of the installed Administration.
The findings are ESLint warnings of the rule `sw-deprecation-rules/no-removed-public-api`. They never fail the check and never go into the baseline.
Each extension gets a line such as `6.8: 2 use(s) removed or changed` or `6.8: ok`.
A use of private API carries the prefix `Private API, no compatibility promise:`.
To see the warnings in your editor all the time, pass `apiTarget: '6.8'` to `shopwareAdminExtension()` in your ESLint config.

`administration:test-extensions -- --target=6.8` runs your specs with the version flag of that major switched on, and every flag that names it as its major.

`administration:upgrade-extensions` runs the codemods that prepare your Administration code for a Shopware major.

```bash
bin/console administration:upgrade-extensions -- --only=MyPlugin                # preview, writes nothing
bin/console administration:upgrade-extensions -- --only=MyPlugin --write        # apply
bin/console administration:check-extensions -- --only=MyPlugin                  # check the result
```

In a platform checkout use `composer admin:upgrade-extensions -- …`.
With shopware-cli use `shopware-cli project console administration:upgrade-extensions -- …`.

- `--target=<major>` picks the Shopware major to prepare for.
  It defaults to the newest major the installed Administration ships codemods for.
  A run applies the codemods of that major and of every earlier one, so you can skip a major.
- `--list` prints the codemods per major.
- `--min-version=<version>` names the lowest Shopware version your extension supports, for example `6.6.10.0`.
  Every codemod knows the first Shopware version that runs the code it writes.
  For a codemod that only writes TODO comments, that is the version with the replacement the comment names.
  The run leaves out every codemod that needs a newer version, and the report lists them under "Left out, needs a newer Shopware than …".
  Raise the lowest version your extension supports to get them as well.
  Without `--min-version`, every codemod runs.
- `--with=sfc-migration` also converts Options API components into native setup SFCs.
  It writes a `.vue` draft next to each component and keeps the original files registered.
  Switch the registration to the draft once you have reviewed it.
  It only converts components whose `index.js`/`index.ts` exports the options with `export default`.
- `--write` refuses an extension that has uncommitted or untracked changes.
  Run `git checkout . && git clean -f` in the extension folder to undo a run.
  `--skip-git-check` writes anyway, and then `git clean -f` can also delete files that existed before the run.
- Without an interactive terminal, for example in CI or with `docker compose exec -T`, `--write` needs `--only`, `--all` or `--extension`.
  A dry run without either previews every writable extension.
- Vendor-installed extensions are only rewritten when you name them via `--only` or `--extension`.
- The command finds extensions through `var/plugins.json`, which lists active plugins only.
  An `--only` name that is not listed there is looked up as a folder in `custom/plugins`,
  so you can upgrade a plugin before it is installed or activated.
  `administration:check-extensions` has no such fallback, so activate the plugin and run `bin/console bundle:dump` before you check it.
- `--extension=<path>` upgrades the extension in that folder instead, wherever it lies.
  The command finds its Administration sources below the folder and does not read `var/plugins.json`.
  A relative path starts at the project root.
  Repeat the option for more extensions; it cannot be combined with `--only` or `--all`.
- Without a shop, for example for a plugin repository in CI, `--extension` needs no project root.
  Run `npm run extension-tooling:upgrade -- --extension=/path/to/MyPlugin` in the Administration folder.
  A relative path then starts at the folder npm was started in.
  With `npm --prefix <Administration folder> run extension-tooling:upgrade` that can be any folder.
- `--json` prints the result as one JSON document instead of the report, for programs such as shopware-cli.
  Each entry of `extensions` has the `name`, the absolute `path`, the reason it was `skipped` or `null`, the `codemods`, the `changedFiles`, `warnings` and `errors`.
  Each codemod has its `id`, whether it was `enabled`, its number of `changes` and `files`, and two lists of spots with `file`, `line`, `column` and `message`.
  `changedSpots` has one entry per change, at its line before the run.
  `manual` lists what is left for you after the changes, also in a dry run.
  A spot that gets a TODO comment is in both lists.
  After `--write`, the lines of `manual` are those of the written files.
  In a dry run they are those of your files as they are, and `line` and `column` are `null` when the message only comes up in the changed code.
  Each codemod also has the first Shopware version that runs its code (`since`).
  `minVersion` is the value of `--min-version` or `null`.
  `tooNew` is `true` when a codemod found something but was left out because it needs a newer version than `minVersion`.
  Its counts and spots then say what it would change.
  File paths are relative to the extension path.
  `schemaVersion` goes up when a field changes its meaning or goes away.
  `--list --json` does the same for the codemod list.
  A run that stops with exit code 1 also prints the document, with the reason in `fatalDiagnostics`.
  A usage error (exit code 2) prints only its message, on stderr.
  A JSON run never opens the picker, so `--write` needs `--only`, `--all` or `--extension`.
  Read the JSON from `bin/console` or from `npm run --silent`.
  The composer script runs `npm run` without `--silent`, and npm then prints the script name in front of the JSON.
- Spec files are not rewritten.

The report lists every spot a codemod found but could not rewrite safely.
Fix those by hand, then run `administration:check-extensions`.
The ESLint codemods run with their own config that enables only the codemod rules.
Your extension's ESLint config does not change what gets rewritten.
In Twig templates, `{{ … }}` is Twig syntax, so the `$tc` codemod only rewrites bindings like `:label="$tc(…)"` there.

## Native-setup components

Native-setup authoring works out of the box — no extra config to copy. The
generated ESLint config declares the compile-time macro globals (`swDefinePublic`,
`swDefineOverride`, `useSwPreviousState`, `useSwProps`, `useSwContext`) and turns on
the two native-setup guards (`sw-core-rules/valid-shopware-setup`,
`sw-core-rules/native-setup-filename`), and the type surface (`admin-types.d.ts`)
carries the macro declarations so they type-check. Both flow through the same
package resolution as the rest of the preset, so a dependency bump can never leave
a stale hand-copied path behind.

## Code-quality rules

The generated ESLint config reports redundant code with `no-else-return`, `no-useless-return`, `no-lonely-if` and `no-unneeded-ternary`.
TypeScript and Vue files also get `@typescript-eslint/no-unnecessary-boolean-literal-compare`, `@typescript-eslint/no-unnecessary-template-expression` and `@typescript-eslint/no-unnecessary-type-conversion`.
The Administration lints its own sources with the same rules.
All of them have an autofix, so `--fix` resolves the findings.
To turn one off, set it to `'off'` in your own `eslint.config.mjs` after the `...shopware` spread.

## Own path aliases (`tsconfig.aliases.json`)

TypeScript replaces `paths` **wholesale** across `extends`, so declaring
`"paths": { "MyPlugin/*": ["src/*"] }` in your own tsconfig would erase the
preset's `vue` / `src/*` mappings. Declare them in a committed
`tsconfig.aliases.json` next to your config instead:

```jsonc
{ "MyPlugin/*": ["src/*"] }
```

Re-run setup afterwards: the bridge becomes the single `paths` declarer and merges
your aliases with the preset's host paths, resolving targets relative to the alias
file's own directory. The same mechanism covers type-only imports of host packages
— map them to a path under the Administration's `node_modules`.

## Test files

Spec files (`**/*.spec.{ts,tsx,js}`) are type-checked by a **dedicated program** with jest
types, separate from the runtime program. The runtime config still excludes specs — its
preset sets `types: []` so the runtime globals stay runtime-only — and the check runs a
second `vue-tsc` pass over a generated spec tsconfig (`.shopware/tsconfig.specs.json`) that
composes the runtime bridge, injects `spec-types.d.ts` (jest `describe`/`it`/`expect`, … and the harness's
`it.deprecated()`, `it.activeFeatureFlags()` and `toHaveTriggered()`),
and includes only the specs. Spec findings appear on their own `TS (specs)` line.

ESLint lints specs syntactically with the jest globals available (`describe`, `it`, `expect`,
…); its **type-aware** rules stay off for specs, because the generated bridge configs are not
solution-style project references and typescript-eslint's project service has no spec program
to resolve them against. `vue-tsc` is what type-checks specs — ESLint is not.

Type-checking specs surfaces findings that were previously invisible. Record them once with
`--update-baseline` (see below) so the check fails only on new ones.

## Running specs with Jest

The bridge also carries `.shopware/jest.mjs`.
It hands your specs the harness the Administration's own specs run on:
the `shopware:*` virtual modules, the registered feature flags behind `Shopware.Feature.triggerDeprecationOrThrow()`,
`it.deprecated()` and `it.activeFeatureFlags()`, the global `Shopware` object, the Vue and Twig transforms,
and one shared copy of Vue, `@vue/test-utils`, Pinia, `vue-i18n`, `vue-router`, lodash and the Meteor component library.
When the harness changes, your specs pick it up with the next Shopware version, without an edit to your config.

Setup does not scaffold a Jest config, because not every extension has specs.
Opt in with a committed `jest.config.mjs` beside the bridge:

```js
import { shopwareAdminJestConfig } from './.shopware/jest.mjs';

export default shopwareAdminJestConfig({
    moduleNameMapper: { '^MyPlugin/(.*)$': '<rootDir>/src/$1' },
    setupFilesAfterEnv: ['<rootDir>/test/setup.js'],
});
```

`<rootDir>` is the folder that holds `.shopware/`.
A config somewhere else, for example a shared test folder of a multi-bundle plugin,
imports `shopwareAdminJest` from the bridge or from `extension-tooling/jest.mjs` and passes its own `rootDir`.

The factory accepts an explicit allowlist of Jest options, and throws on any other option with the list of accepted ones.
The options that build the harness are merged, so your config cannot drop it by accident:

| Option | Merged how |
| --- | --- |
| `setupFiles`, `setupFilesAfterEnv` | Yours run after the Administration's, so `Shopware` and the feature flags are ready. |
| `moduleNameMapper`, `transform`, `moduleDirectories` | Yours are tried first, so your alias or dependency wins over the host's. |
| `globals`, `testEnvironmentOptions` | Merged; your values win, except `globals.adminPath` and `globals['vue-jest'].tsConfig`, which stay pinned to the installed Administration. |

The other accepted options replace the default as a whole,
for example `roots`, `testMatch`, `testPathIgnorePatterns`, `testTimeout`, `maxWorkers`, `reporters` and the `coverage*` options.
`REPLACEABLE_OPTIONS` in `extension-tooling/jest.mjs` holds the full list.
The harness owns `testEnvironment` and `resolver`, so the factory rejects both.
`it.activeFeatureFlags()` depends on the environment, and the resolver strips Vite query suffixes such as `?worker` from imports.

Dependencies in `node_modules` need no configuration:
the harness converts the ES modules among them to CommonJS and hands every other file to Jest unchanged.

Run the specs with `test-extensions`, which uses the Administration's own Jest, so an extension needs no Jest installation of its own:

```bash
composer admin:test-extensions -- --only=MyPlugin                  # platform checkout
bin/console administration:test-extensions -- --only=MyPlugin      # Composer install
composer admin:test-extensions -- --only=MyPlugin -- --watch       # Jest options go after a second --
```

It runs every `jest.config.{js,ts,mjs,cjs}` it finds at the extension root, beside an Administration folder, or beside the extension's own tsconfig or ESLint config.
Without `--only` or `--all`, an interactive terminal offers a picker of the extensions that have a Jest config.
Elsewhere, and with `--all`, every such extension runs, vendor-installed ones included.
`--only` names extensions by extension or bundle name.
As in `check-extensions`, a failing vendor-installed extension does not fail the run: the report marks it with `!`.
Pass `--strict-vendor` to fail on it.
Each Jest run starts with a `▶ <extension> · <jest config>` line, and the report ends with one line per Jest config.
A run in which no spec ran exits 1, so a CI job cannot pass without running a spec.
Jest's `--watch` and `--watchAll` need exactly one Jest config, so name one extension via `--only`; otherwise the command exits 2.
When a spec filter goes to more than one Jest config, the command adds `--passWithNoTests`,
so the filter fails the run only on a failing spec, not on an extension without a matching spec.
A filter is a spec path pattern or an option such as `-t`, `--testPathPatterns`, `--onlyChanged`, `--changedSince` or `--shard`.
Put a spec path pattern first or after an option written with `=`: after an option without `=`, the command reads it as that option's value.
Other options, such as `--ci` or `--coverage`, leave it out, so an extension without specs still fails the run.
The report marks such an extension with `–`, and the run still fails when no Jest config ran a spec; pass `--passWithNoTests` yourself to allow that.
The command counts the specs with its own `--testResultsProcessor`, which replaces one set in the Jest config.
It leaves out its own when the Jest config file or the Jest options name `testResultsProcessor`; that run then does not count its specs.
A processor that comes in through a preset or an imported base config is not detected, so name it in the Jest config file itself.

Which Jest runs a config depends on the config:

- A config on the harness runs on the Administration's Jest, which the harness is built for.
  The command recognizes it by an import of `.shopware/jest.mjs` or `extension-tooling/jest.mjs`, or a call of `shopwareAdminJest`.
- Any other config runs on the Jest the extension installs between the config's folder and the extension root.
  The `▶` line and the report mark it with `(own Jest)`.
- When a `package.json` there declares Jest but it is not installed, the config does not run.
  The report marks it with `⊘` and names the `npm ci` or `npm install` that installs it;
  the run fails on it only when `--only` or the picker named its extension.
- A config with neither runs on the Administration's Jest.

An extension that installs its own Jest can keep running it directly, as long as it has the same major version as the Administration's.

The harness lives in the Administration's `test/` folder and works in a platform checkout and in a Composer install alike.
It reads two files that every installation generates itself.
Generate them before the first run and after every Shopware update:

```bash
bin/console administration:generate-entity-schema-types                 # test/_mocks_/entity-schema.json
( cd <administration> && npm run unit-setup )                            # test/_helper_/componentWrapper/component-imports.js
```

`test-extensions` generates the component import map itself when it is missing;
the entity schema and a stale import map still need the commands above.
When a file is still missing, the factory fails with the command that generates it.

### Deprecation baseline

On this Jest config, a deprecation your specs run into fails the test unless the test asserts it, as in the Administration's own run:

```js
import { deprecations } from 'test/_helper_/deprecations';

expect(deprecations).toHaveTriggered('Shopware.State is deprecated');
```

A deprecation baseline lists the ones you cannot fix yet, so they pass;
once the major flag is active, they also no longer throw while a spec file imports your modules.
Create it with a full run in update mode, once per run, and commit it:

```bash
DEPRECATION_BASELINE=update composer admin:test-extensions -- --only=MyPlugin                              # platform checkout
DEPRECATION_BASELINE=update composer admin:test-extensions -- --only=MyPlugin --target=6.8
DEPRECATION_BASELINE=update bin/console administration:test-extensions -- --only=MyPlugin                  # Composer install
DEPRECATION_BASELINE=update bin/console administration:test-extensions -- --only=MyPlugin --target=6.8
```

This writes `.shopware-admin-deprecation-baseline.json` beside your Jest config, in its `rootDir`.
It lists each deprecation message, the usage site, either a component path or a file relative to the baseline, and the runs that need it:

```json
{
    "Shopware.State is deprecated. Use Shopware.Store instead.": {
        "src/legacy-state.js": ["default", "major"],
        "sw-my-plugin-detail": ["major"]
    }
}
```

A new usage fails until you fix it, assert it, or run the update again.
A full run without filters fails on usages the baseline lists that no spec needs anymore;
fix a usage, then run the update again to drop it.
Deprecations the Administration's own baseline lists are its own debt: they pass and stay out of yours.
Run each Jest config on its own: in Jest `projects`, every project checks against the baseline of the config loaded last,
and neither the update nor the check for usages no spec needs runs.

A run split with `--shard` cannot tell such a usage from one that another shard needs, so a shard skips that check.
To check across the shards, let each passing shard write the usages it needed to `DEPRECATION_BASELINE_SHARD_DIRECTORY`,
then check each baseline against the files of all shards:

```bash
# platform checkout
DEPRECATION_BASELINE_SHARD_DIRECTORY=build/deprecation-baseline composer admin:test-extensions -- --only=MyPlugin -- --shard=1/2 --passWithNoTests
DEPRECATION_BASELINE_SHARD_DIRECTORY=build/deprecation-baseline composer admin:test-extensions -- --only=MyPlugin -- --shard=2/2 --passWithNoTests
# Composer install
DEPRECATION_BASELINE_SHARD_DIRECTORY=build/deprecation-baseline bin/console administration:test-extensions -- --only=MyPlugin -- --shard=1/2 --passWithNoTests
DEPRECATION_BASELINE_SHARD_DIRECTORY=build/deprecation-baseline bin/console administration:test-extensions -- --only=MyPlugin -- --shard=2/2 --passWithNoTests
# both, once per Jest config, with the rootDir of the config
node <administration>/test/_helper_/checkDeprecationBaselineShards.js <rootDir>/build/deprecation-baseline <rootDir>/.shopware-admin-deprecation-baseline.json
```

`--passWithNoTests` lets a shard that gets no spec file pass and write its file.
`test-extensions` runs every Jest config of the extension, and each config has its own baseline, so run the check once per baseline.
A relative `DEPRECATION_BASELINE_SHARD_DIRECTORY` is resolved against the folder of the baseline, so each config writes to a folder of its own.
An absolute folder is shared by all configs: each shard file names its baseline, and the check reads only the files of the baseline it gets.
The check has to read the files from the folder the shards wrote them to, at the same path relative to the baseline.
A file names its baseline by its path relative to that folder, so read from any other place it matches no baseline, and the check fails.
In CI, where each shard runs in its own job, collect the files there, for example as job artifacts.
With a relative folder, that is one folder per baseline.
Give the run with `--target` a folder of its own too: the check fails on a folder that holds the files of both runs.
The check also fails when the file of a shard is missing, because a failed shard writes none,
and when the baseline is missing: commit it, even when the update run leaves it empty.

The decision is in `adr/2026-12-15-administration-extension-deprecation-baseline.md`.

## From JavaScript to TypeScript

A `.js` plugin is linted immediately, but TypeScript checks nothing — `checkJs` is off, so
`.js` sources are parsed, never type-checked (the check reports this honestly as
`0 TypeScript files`, not a green pass). To get real type-checking, migrate incrementally —
one file at a time, no big-bang rewrite:

1. **Rename** a `.js` source to `.ts` (or `.vue` for a component). Nothing else needs to
   change first — the generated bridge config already includes `.ts`.
2. **Re-run** `composer admin:check-extensions -- --only=<name>`. Expect a burst of
   `TS7006 … implicitly has an 'any' type` on un-annotated parameters (the preset is
   `strict`, so `noImplicitAny` is on) — this is normal for a fresh conversion.
3. **Annotate** parameters and return types. Use the global `Shopware` object and
   `Entity<'...'>` helpers rather than importing Administration internals (the runtime-contract
   rule forbids `src/*` imports).
4. **Expect ESLint findings to rise too**: a `.ts` file also gets the type-aware
   `@typescript-eslint/no-unsafe-*` rules that a `.js` file never triggered. That is coverage,
   not regression.
5. **Baseline the rest** if a large file produces too many findings at once (see below), then
   shrink the baseline over time.

There is no bulk `.js`→`.ts` codemod: an automatic rename-and-annotate would either produce
uncompilable code or silently hide real type errors, so conversion stays a deliberate,
per-file, developer-driven step. `--fix` still applies the ESLint autofixes and Shopware
deprecation codemods on whatever files exist.

## Baseline

This baseline covers the TypeScript and ESLint findings of `check-extensions`.
Deprecations your specs run into have their own, see [Deprecation baseline](#deprecation-baseline).

A big plugin adopting the tooling can produce hundreds of findings at once, which makes an
exit-1 check useless. Record the current findings as a baseline; the check then reports them
separately and fails only on **new** findings (PHPStan-style):

```bash
composer admin:check-extensions -- --only=MyPlugin --update-baseline
```

This writes a committed `.shopware-admin-baseline.json` at the plugin root (custom/plugins
only). Paths inside are stored relative to the plugin root, so the baseline travels with the
plugin. **Commit it.** Later checks show `N new · M baselined`, and a fully baselined plugin
reads green. Matching ignores line and column (file + code/rule + message), so a finding
survives unrelated line drift. Findings that no longer occur are reported as stale and pruned
on the next `--update-baseline`. Fix findings and re-run `--update-baseline` to shrink the
baseline; it cannot be combined with `--fix` (fix first, then record).

A baselined finding is hidden, not gone. The passed line names its count and the flag that
brings it back — `(12 baselined — show with -- --verbose)`; on a failing run the report lists
`new — must fix to pass` and `baselined — suppressed` as two separate groups, so the raw tool
output below them never has to be read to tell which is which. To un-hide everything
permanently, delete the plugin's `.shopware-admin-baseline.json`.

Only a writable `custom/plugins` extension can hold a baseline; the command says so instead of
recording nothing:

- **Vendor-installed extensions** carry no baseline — their findings are already non-fatal
  unless `--strict-vendor`.
- **In-repo bundles** (`src/Storefront`, `src/Administration`, …) are writable and their
  findings *are* fatal, but they are not plugins and must not collect per-developer debt files.
  `--update-baseline` warns and the check keeps failing them — fix the findings instead.

> **Composer-managed plugins are `vendor`.** A plugin installed through Composer — including one
> developed under `custom/static-plugins/` and pulled in via a path repository — resolves through
> `vendor/`, so the toolchain classifies it as a read-only `vendor` extension: findings are
> non-fatal by default, and the baseline is not available for it. Gate such plugins in CI with
> `--strict-vendor`. For full first-party tooling (fatal findings, baseline), develop the plugin
> under `custom/plugins/`.

## Generated files — what to commit, what to ignore

Only the **committable** files belong in the plugin repository. Nothing written
under `vendor/` is ever committed: a composer update removes those files and
re-running setup restores them.

| File | Kind | Commit? | Notes |
| --- | --- | --- | --- |
| `var/admin-extension-tooling/manifest.json` | disposable host state | no | Rewritten every run; git-ignored in a shop. |
| `var/admin-extension-tooling/public-api.json` | disposable host state | no | The public API of the installed Administration for `--target`, see below. Rewritten every run. |
| Project-root `tsconfig.json` / `eslint.config.mjs` / `.vscode/` / `.zed/` | disposable host projections | no | The shop-wide IDE/CLI view; the tsconfig covers whatever no extension config governs. Marker-owned and git-ignored (the platform monorepo commits its own, so setup stands down there). |
| `<plugin>/…/.shopware/` (`tsconfig.json`, `eslint.mjs`, `jest.mjs`, `.gitignore`, `README.md`) | git-ignored bridge | **no** | Machine-specific paths into the installed Administration; self-ignoring (`*`) and self-explaining. One per directory that owns a config. |
| `<plugin>/…/tsconfig.json` + `eslint.config.mjs` (scaffolded when absent) | plugin config | **yes** under `custom/plugins/` | Small files that extend/compose the bridge. Edit freely; keep the `extends`/import. |
| `<plugin>/tsconfig.aliases.json` | plugin config | **yes** | Your path aliases; merged into the bridge. |
| `<plugin>/.shopware-admin-baseline.json` | committable plugin data | **yes** | Findings baseline; travels with the plugin. |
| `<plugin>/…/.shopware-admin-deprecation-baseline.json` | committable plugin data | **yes** | Deprecation baseline of the Jest config beside it; see "Deprecation baseline". |

Every run labels the files it lists by that lifecycle — `[commit this]`,
`[local — restored by re-running setup]`, `[project-root projection — git-ignored]`,
`[disposable — regenerated by setup]`, and one summary line counting the
`git-ignored .shopware/ bridge file(s)`. Above the list, a `project-root projection`
line names the generated root `tsconfig.json` / `eslint.config.mjs` and the source
roots each one covers, so they are stated even on a re-run that changes nothing.
With `--check` (or the `:check` alias) you see that whole split before anything is
written.

`public-api.json` lists the components, services and other units of the installed
Administration with their blocks, members, snippet keys, position identifiers and
data sets, and what the next major removes or changes of them.
Setup builds it from the Administration sources on every run, which takes a few seconds.
When the sources cannot be read, setup warns, deletes the file of an earlier run
and goes on, and only `--target` is unavailable.

## Troubleshooting

| Symptom | Cause → fix |
| --- | --- |
| A plugin is missing from the extension list | Discovery reads `var/plugins.json`, which neither `plugin:install` nor `cache:clear` refresh. Run `bin/console bundle:dump`. A freshly created plugin must be installed and active before `bundle:dump` lists it: `bin/console plugin:refresh && bin/console plugin:install --activate <Name>`. |
| `⊘ skipped — own tsconfig does not reach the Shopware type surface` | The printed `why:` names the exact cause: an own `"files"` array replaces the bridge's type-surface injection (remove it), or the `extends` chain never reaches the preset (add `"extends": "./.shopware/tsconfig.json"`). Re-run setup if the `.shopware/` bridge is missing. |
| `⊘ skipped — own config does not compose the Shopware factory` | Compose the bridge: `import shopware from './.shopware/eslint.mjs'; export default [ ...shopware ];` |
| `⊘ blocked (entity schema missing)` | Run `composer admin:generate-entity-schema-types`; TypeScript checks refuse to run against the empty-schema stub. |
| `Duplicate identifier` errors after bridging | Your plugin's own `global.types.ts` re-declares parts of the preset surface — prune the duplicates. |
| `Cannot find module 'axios'` (or another host package) | The preset drops the old `"*" → node_modules` fallback. Map the package in `tsconfig.aliases.json` (see above). |
| `'v-slot' directive must be owned by a custom element, but 'template' is not` on a Twig block override | The linter does not see the core component around a `<template #slot>` at the root of the block. Put `<!-- eslint-disable-next-line vue/valid-v-slot -->` above the `<template>`. |
| `vue/valid-v-on` or `vue/valid-v-slot` errors on a tag with a Twig comment between its attributes | The linter reads words such as `@deprecated` in the `{# … #}` comment as attributes. Move the comment in front of the tag and name the attribute in it. |
| Trailing `Script …` lines after a failing check | Composer echoes the script chain on a non-zero exit (the command flattens this to the minimum two lines). The check's own summary line above them is the verdict. |

## The type surface

The type surface is the live installed Administration types — not a curated
API file. `@deprecated` / `@internal` / `@private` JSDoc annotations mark the
API boundary in the source; ESLint rules (`@typescript-eslint/no-deprecated`,
`sw-deprecation-rules/*`) turn them into feedback. Internal plugins that
deliberately use internal APIs can lower `internalApiSeverity` or disable
individual rules in their own config. The live types are not a stability
promise; the annotations plus these rules are the communication channel.

## Work items

- A dedicated lint rule that flags usage of `@internal` / `@private` members
  from extension code does not exist yet; today only `@deprecated` usage is
  detected (via `@typescript-eslint/no-deprecated`).
