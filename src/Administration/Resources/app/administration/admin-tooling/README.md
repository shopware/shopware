# @shopware-ag/admin-tooling

Runs the upgrade codemods of the Shopware Administration on the folder of an extension.
No Shopware project is needed.

The package contains no codemods.
It fetches the upgrade tooling from [shopware/shopware](https://github.com/shopware/shopware) and runs it, so a new codemod is available without a release of this package.

It has one command, `upgrade`.
Background: [shopware/shopware-cli#1727](https://github.com/shopware/shopware-cli/issues/1727).

## Requirements

- Node.js 20.19, or 22.12 and newer, with npm
- git 2.25 or newer
- Network access to github.com and the npm registry for the first run, and whenever the tooling changed

## Usage

```bash
# Preview: prints what the codemods would change, writes nothing
npx @shopware-ag/admin-tooling upgrade ./MyPlugin --min-version 6.6.10.0 --max-version 6.7.5.0

# Apply the changes
npx @shopware-ag/admin-tooling upgrade ./MyPlugin --min-version 6.6.10.0 --max-version 6.7.5.0 --write

# Print the result as JSON, for a program such as the Shopware CLI
npx @shopware-ag/admin-tooling upgrade ./MyPlugin --max-version 6.8 --json

# List the codemods per Shopware version
npx @shopware-ag/admin-tooling upgrade --list
```

`<extension>` is the folder that holds the `composer.json` of the extension.

| Option | Meaning |
| --- | --- |
| `--min-version <version>` | Lowest Shopware version the extension supports. Leaves out the codemods whose changes need a newer one, and the report names them. |
| `--max-version <version>` | Highest Shopware version the extension supports or gets prepared for. Runs the codemods up to this version. Without it, all codemods run. |
| `--with <codemod[,…]>` | Also run opt-in codemods, for example `sfc-migration`. |
| `--write` | Write the changes. Refuses an extension that is not committed to git, so `git checkout . && git clean -f` undoes a run. |
| `--skip-git-check` | Write even when git cannot undo the changes. |
| `--list` | List the codemods per Shopware version and exit. |
| `--json` | Print the result, or the `--list`, as one JSON document instead of the report. |
| `--tooling-ref <ref>` | Branch, tag or full commit hash of shopware/shopware to take the tooling from. Default: `trunk`. |
| `--refresh-tooling` | Look for newer tooling now. Without it this happens once a day. |

Exit codes: `0` done, `1` blocked or failed, `2` wrong usage.

### Version range

Versions are Shopware versions with two to four parts, such as `6.7` or `6.7.5.0`.

The codemods are grouped by the Shopware version they prepare for: 6.6, 6.7, 6.8 and 6.9.
`--max-version` selects the newest group that is not newer than the version, and every older group runs with it.
`--max-version 6.7.5.0` runs the codemods for 6.6 and 6.7, and a version newer than every group runs all of them.
If every group is newer than `--max-version`, nothing runs and the exit code is 0.

`--min-version` leaves out every codemod whose result needs a newer version than the minimum.
Every codemod names the version its result needs, and the report lists the ones that were left out and would have changed something.

### JSON output

With `--json`, stdout carries the JSON document of the upgrade script and nothing else.
The script documents its fields in the [extension tooling README](../extension-tooling/README.md).
The package prints its own messages to stderr.
With `--json` these are only the ones that say why the script did not run, or that it ran with tooling from an earlier fetch.

Two cases end without a document on stdout:

- The tooling could not be fetched or installed.
  Exit code 1, the reason is on stderr.
- Every codemod group is newer than `--max-version`.
  Exit code 0, a note is on stderr.

### Environment variables

| Variable | Meaning |
| --- | --- |
| `SHOPWARE_ADMIN_TOOLING_REF` | The ref to take the tooling from when `--tooling-ref` is not set. |
| `SHOPWARE_ADMIN_TOOLING_REPOSITORY` | Another git URL, or a local clone of shopware/shopware, to take the tooling from. A user and password in the URL are left out of messages and of the cache files. |
| `SHOPWARE_ADMIN_TOOLING_CACHE` | Another folder for the cache. |

## How it works

1. **Resolve.**
   The package resolves the ref to a commit with `git ls-remote`.
   It asks again after a day, or with `--refresh-tooling`.
2. **Fetch.**
   It fetches the commit with a partial git clone and reads [`extension-tooling/upgrade-tooling.json`](../extension-tooling/upgrade-tooling.json) from it.
   That list names the files and folders of the upgrade tooling and the npm packages it loads.
   Only the listed paths are checked out: about 280 of the 8,300 files of the Administration.
3. **Install.**
   It installs the listed npm packages at the versions the Administration pins, with the lock file of the Administration and without install scripts.
   That is about 250 packages and 140 MB instead of the full installation of about 1 GB.
4. **Patch.**
   It applies the patches of the Administration with `patch-package`, because the Twig codemods need the patched ESLint parser.
   Patches for packages that are not installed are left out.
   The setup stops when a patch does not apply.
5. **Run.**
   It runs `npm run extension-tooling:upgrade` of the fetched Administration with `--extension=<folder>`, the same script a Shopware project runs.

Steps 2 to 4 happen once per commit, and the result is cached.
A run with a warm cache takes a few seconds.

### Cache

| Platform | Location |
| --- | --- |
| macOS | `~/Library/Caches/shopware-admin-tooling` |
| Linux | `$XDG_CACHE_HOME/shopware-admin-tooling`, or `~/.cache/shopware-admin-tooling` |
| Windows | `%LOCALAPPDATA%\shopware-admin-tooling` |

The cache holds one copy of the tooling per ref and can be deleted at any time.
A copy that no ref points to anymore is removed an hour after its last use.
A ref that no run used for a week is forgotten, and its copy with it.

When the repository cannot be reached, or the tooling of a newer commit cannot be set up, the command uses the tooling it fetched last and says so.

## What the package assumes about shopware/shopware

A released version of this package keeps running the tooling of newer commits.
What it relies on has to stay as it is, or change in a way an older version of the package still reads:

- the path of the Administration app in the repository, the path of the tooling list in it and the name of the npm script, `extension-tooling:upgrade` ([`lib/layout.js`](lib/layout.js))
- the format of the tooling list: `paths.imported`, `paths.readByPath`, `paths.excluded`, `packages.imported` and `packages.notImported` ([`lib/tooling-list.js`](lib/tooling-list.js))
- the options of the script: `--extension`, `--target`, `--min-version`, `--with`, `--write`, `--skip-git-check`, `--list` and `--json` ([`lib/upgrade.js`](lib/upgrade.js))
- the output of `--list --json`: a list `codemods` whose entries name their Shopware version as `target` ([`lib/cache.js`](lib/cache.js))
- a relative `--extension` path starts at `INIT_CWD`; the package passes a full path, so only the paths in the report depend on it

A commit of shopware/shopware without the tooling list cannot be used, which is every release before the list was added.

## Limits

- The codemods look for Administration sources in `src/**/Resources/app/administration/src` of the extension.
- `sfc-migration` cannot convert a component that an extension registers from a path in the `src/` folder of the Administration.
  Those sources are not fetched.
- Not tested on Windows.

## Development

The specs run with the Jest setup of the Administration:

```bash
npx jest --config jest.config.js --coverage=false admin-tooling/lib/
```

To run the package against the tooling of a local clone, commit the tooling change and name the clone and the commit:

```bash
SHOPWARE_ADMIN_TOOLING_REPOSITORY=/path/to/shopware \
  node bin/admin-tooling.js upgrade ../MyPlugin --tooling-ref "$(git rev-parse HEAD)"
```

To run it the way `npx` would, from a packed tarball:

```bash
npm pack
npx --package=./shopware-ag-admin-tooling-0.1.0.tgz admin-tooling upgrade ../MyPlugin
```
