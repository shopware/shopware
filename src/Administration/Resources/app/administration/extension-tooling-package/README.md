# @shopware-ag/admin-extension-tooling

**Prototype.**

Type-check, lint, test and upgrade a Shopware Administration extension against any Shopware version.
The package carries the tooling, a bundle carries the Shopware version.
Both are independent: a new tooling release checks an extension against Shopware 6.7.0.0,
and a new codemod reaches extensions of every Shopware version without a Shopware release.

## Usage

```bash
npx @shopware-ag/admin-extension-tooling check --extension=./SwagPayPal --shopware-version=6.7.17.0
```

```bash
npx @shopware-ag/admin-extension-tooling upgrade --extension=./SwagPayPal --shopware-version=6.7.17.0 --write
```

| Command   | What it does                                                                                                                               |
| --------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
| `setup`   | Writes the `.shopware/` bridge into the extension and scaffolds missing `tsconfig.json` and `eslint.config.mjs` files.                     |
| `check`   | Type-checks with vue-tsc and lints with ESLint, including the public API check. `--with=prettier,stylelint` adds formatting and SCSS lint. |
| `test`    | Runs the extension's Jest specs on the Administration's harness. Jest options go after `--`.                                               |
| `upgrade` | Runs the codemods for a Shopware major. Dry run unless `--write`.                                                                          |
| `bundle`  | Builds the bundle of a Shopware version from an Administration.                                                                            |
| `info`    | Shows the cache, the installed tools and the available bundles.                                                                            |

| Option                         | Meaning                                                                                                     |
| ------------------------------ | ----------------------------------------------------------------------------------------------------------- |
| `--extension=<path>`           | The extension folder. It may lie anywhere, a shop is not needed.                                            |
| `--shopware-version=<version>` | Check against the bundle of this version.                                                                   |
| `--administration=<path>`      | Check against a local Administration instead, e.g. a platform checkout or `vendor/shopware/administration`. |
| `--bundles=<dir>`              | Where bundles are looked up. Default: `$SHOPWARE_ADMIN_EXTENSION_TOOLING_BUNDLES`, else `<cache>/bundles`.  |
| `--format=json`                | Prints one JSON document on stdout. Progress and tool output go to stderr.                                  |

Every other option goes to the command unchanged, for example `check --target=6.8 --fix`,
`check --update-baseline` or `upgrade --with=sfc-migration --write`.
Without `--target`, `upgrade` prepares for the major after the bundle's version, so 6.7.17.0 gets the 6.8 codemods.

## How it works

The tooling of the Administration (`scripts/extensionTooling`, `extension-tooling/`, the ESLint rules, the codemods)
runs unchanged.
It expects to sit inside an Administration, so on first use the package puts one together in its cache:

```text
<cache>/admins/<version>-<bundle hash>-<tooling version>-<payload hash>-<tools hash>/
  src/Core/Framework/Resources/config/packages/feature.yaml   ← bundle
  src/Administration/Resources/app/administration/
    src/, test/, build/…, tsconfig.json                         ← bundle: Shopware version X
    scripts/, extension-tooling/, eslint-rules/, twigVuePlugin/ ← this package: the tooling
    _trunk/                                                      ← codebase files the tooling imports itself
    node_modules/                                                ← bundle install + tools, linked
```

- **Tools** are TypeScript, vue-tsc, ESLint and its plugins, Prettier, Stylelint, Jest and ts-node.
  They are not dependencies of the npm package: npm would hoist them into the user's tree.
  The package ships their `package.json` and a lockfile cut from the Administration's,
  installs them on first use into `<cache>/tools/` and applies the patches there.
- **Bundles** hold the Administration's `src/` without specs, the Jest harness, the generated entity schema,
  Core's `feature.yaml` and a lockfile cut down to the packages that code imports.
  The type surface and the tsconfig preset are generated from the bundle's sources,
  not read from its `extension-tooling/` folder, which versions before 6.7.14 do not have.
- In `node_modules` the bundle's packages win, so types and specs see the Vue, Pinia and Meteor of version X.
  The toolchain (Jest, TypeScript, the linters) always comes from the tools.
- The commands get a project root in `<cache>/workspaces/` and `--extension=<path>`,
  so nothing lands next to the extension except the `.shopware/` bridge and scaffolded configs.

The cache lives in `$SHOPWARE_ADMIN_EXTENSION_TOOLING_CACHE`, else in the platform's cache folder.
It must not lie below a `node_modules` folder: TypeScript and Jest treat files there as third-party code.

## Support per Shopware version

|                      | 6.7.0.0         | 6.7.17.0 | trunk |
| -------------------- | --------------- | -------- | ----- |
| `check`              | yes             | yes      | yes   |
| `check --target=6.8` | yes             | yes      | yes   |
| `upgrade`            | yes             | yes      | yes   |
| `test`               | no Jest harness | yes      | yes   |

`test` needs the Jest harness of the checked version, which is complete from 6.7.17.0 on.
Against an older version it reports `unsupported` instead of guessing.

## Bundles

Bundles are meant to be built once per Shopware release and published, for example as npm packages.
The prototype builds them locally:

```bash
git archive v6.7.17.0 src/Administration/Resources/app/administration src/Core/Framework/Resources/config/packages/feature.yaml | tar -x -C /tmp/v6.7.17.0
```

```bash
npx @shopware-ag/admin-extension-tooling bundle --administration=/tmp/v6.7.17.0 --shopware-version=6.7.17.0 --entity-schema=entity-schema.json
```

The entity schema is generated per installation and git-ignored, so a tag or the Composer package lacks it.
`--entity-schema` takes the JSON of `bin/console framework:schema:dump` of any Shopware 6 installation
and converts it with the converter of the bundled version.

## JSON output

Every document has `schemaVersion`, `command` and `exitCode`, plus `tooling` and `shopware`
with the versions that ran.
An extension has a `name` and an absolute `path`;
file paths inside it are relative to that path, all other file paths are absolute.

```json
{
    "schemaVersion": 1,
    "command": "check",
    "exitCode": 1,
    "apiTarget": "6.8",
    "fatalDiagnostics": [],
    "warnings": [],
    "extensions": [
        {
            "name": "SwagPayPal",
            "path": "/dev/SwagPayPal",
            "tools": {
                "typescript": {
                    "status": "failed",
                    "findings": 1,
                    "diagnostics": [
                        {
                            "file": "src/Resources/app/administration/src/main.ts",
                            "line": 3,
                            "column": 7,
                            "code": "TS2322",
                            "severity": "error",
                            "message": "…"
                        }
                    ]
                },
                "eslint": { "status": "passed", "findings": 0, "diagnostics": [] }
            }
        }
    ],
    "tooling": { "name": "@shopware-ag/admin-extension-tooling", "version": "0.1.0" },
    "shopware": { "version": "6.7.17.0" }
}
```

- `check`: per extension the tools `typescript`, `typescriptSpecs`, `eslint`, and with `--with` also `prettier` and `stylelint`.
  A status is `passed`, `failed`, `unmanaged` (the extension's own config skips it), `no-files`, `blocked` or `tooling-error`.
- `test`: `runs` with `config`, `exitCode`, `testCount` and `failures`.
- `upgrade`: per extension the `codemods` with `changes`, `files` and `manual` spots, and `changedFiles`.
  `upgrade --list --format=json` lists every codemod with the major it prepares for.
- `setup`: the extensions found, the files written and the warnings.

## shopware-cli integration

The CLI maps `--check-against` to a bundle, like it picks the Shopware version for PHPStan:

| `--check-against` | Bundle                                 | Extra option                                           |
| ----------------- | -------------------------------------- | ------------------------------------------------------ |
| `lowest`          | lowest version the extension supports  |                                                        |
| `highest`         | highest version the extension supports |                                                        |
| `next-major`      | highest version the extension supports | `--target=<next major>` for check, default for upgrade |

The CLI calls the package with `--extension` and `--format=json` and turns the documents into its own findings.
A fixer runs `upgrade --write` and `check --fix`.

## Building the package

```bash
node extension-tooling-package/build.js
```

It writes `var/admin-extension-tooling-package/` in the repository and packs it.
The payload is every file of the tooling the four commands reach, plus the presets.
Files of the Administration's codebase the tooling imports, such as the SFC transform of `build/vue-setup-transform`,
go to `_trunk/`, so they never mix with the `src/` and `build/` of the checked version.

## Open points of the prototype

- Bundles are not published yet, and there is no workflow that builds them per release.
- A bundle install takes about 0.5 GB per Shopware version, mostly runtime libraries only `test` needs.
  `check` would need far less with a types-only install.
- Only macOS was tested; Linux and Windows are not.
- Texts the commands print still name the `composer admin:*` scripts.
- Old cache entries are never pruned.
