/**
 * @sw-package framework
 *
 * `upgrade`: runs the upgrade script of the Administration on the folder of an extension.
 * The script applies the codemods that prepare Administration code for newer Shopware versions.
 */

const fs = require('node:fs');
const path = require('node:path');
const { parseArgs } = require('node:util');
const { DEFAULT_REF, DEFAULT_REPOSITORY } = require('./layout');
const { UsageError } = require('./errors');
const { defaultCacheDirectory, ensureTooling } = require('./cache');
const { runUpgradeScript } = require('./runtime');
const { compareVersions, parseVersion, pickTarget } = require('./versions');

const UPGRADE_HELP = `Apply the codemods that prepare the Administration code of an extension for newer Shopware versions.
Dry run unless --write is set.

Usage:
  admin-tooling upgrade <extension> [options]
  admin-tooling upgrade --list

Arguments:
  <extension>              Path to the extension, the folder that holds its composer.json.

Options:
  --min-version <version>  Lowest Shopware version the extension supports, e.g. 6.6.10.0.
                           Leaves out the codemods whose changes need a newer one and names them in the report.
  --max-version <version>  Highest Shopware version the extension supports or gets prepared for, e.g. 6.8.
                           Runs the codemods up to this version. Default: all codemods.
  --with <codemod[,…]>     Also run opt-in codemods, e.g. sfc-migration.
  --write                  Write the changes. Refuses an extension that is not committed to git.
  --skip-git-check         Write even when git cannot undo the changes.
  --list                   List the codemods per Shopware version and exit.
  --json                   Print the result, or the --list, as one JSON document instead of the report.
  --tooling-ref <ref>      Branch, tag or full commit hash of shopware/shopware to take the tooling from.
                           Default: ${DEFAULT_REF}, or SHOPWARE_ADMIN_TOOLING_REF.
  --refresh-tooling        Look for newer tooling now. Without it this happens once a day.
  -h, --help               This help.

Exit codes: 0 done, 1 blocked or failed, 2 wrong usage.`;

const OPTIONS = {
    'min-version': { type: 'string' },
    'max-version': { type: 'string' },
    with: { type: 'string' },
    write: { type: 'boolean' },
    'skip-git-check': { type: 'boolean' },
    list: { type: 'boolean' },
    json: { type: 'boolean' },
    'tooling-ref': { type: 'string' },
    'refresh-tooling': { type: 'boolean' },
    help: { type: 'boolean', short: 'h' },
};

function versionOption(values, name) {
    if (values[name] === undefined) {
        return undefined;
    }

    const version = parseVersion(values[name]);

    if (!version) {
        throw new UsageError(`--${name} must be a Shopware version like 6.7 or 6.7.5.0, got "${values[name]}".`);
    }

    return version;
}

/** A folder on this machine is taken by its full path, anything else is a URL for git. */
function repositoryOption(env) {
    const repository = env.SHOPWARE_ADMIN_TOOLING_REPOSITORY;

    if (!repository) {
        return DEFAULT_REPOSITORY;
    }

    return fs.existsSync(repository) ? path.resolve(repository) : repository;
}

/**
 * @param {string[]} argv The arguments after `upgrade`.
 * @param {NodeJS.ProcessEnv} [env]
 * @returns {{
 *   help?: true,
 *   list?: true,
 *   extension?: string,
 *   minVersion?: import('./versions').ShopwareVersion,
 *   maxVersion?: import('./versions').ShopwareVersion,
 *   optIns?: string,
 *   write?: boolean,
 *   skipGitCheck?: boolean,
 *   json?: boolean,
 *   toolingRef?: string,
 *   repository?: string,
 *   refreshTooling?: boolean,
 * }}
 */
function parseUpgradeArguments(argv, env = process.env) {
    let parsed;

    try {
        parsed = parseArgs({ args: argv, options: OPTIONS, allowPositionals: true, strict: true });
    } catch (error) {
        throw new UsageError(error.message);
    }

    const { values, positionals } = parsed;

    if (values.help) {
        return { help: true };
    }

    const common = {
        json: values.json ?? false,
        toolingRef: values['tooling-ref'] ?? (env.SHOPWARE_ADMIN_TOOLING_REF || DEFAULT_REF),
        repository: repositoryOption(env),
        refreshTooling: values['refresh-tooling'] ?? false,
    };

    if (values.list) {
        return { list: true, ...common };
    }

    const minVersion = versionOption(values, 'min-version');
    const maxVersion = versionOption(values, 'max-version');

    if (minVersion && maxVersion && compareVersions(minVersion, maxVersion) > 0) {
        throw new UsageError(`--min-version ${minVersion.version} is newer than --max-version ${maxVersion.version}.`);
    }

    if (positionals.length !== 1) {
        throw new UsageError(
            positionals.length === 0
                ? 'The path to the extension is missing.'
                : `Expected one extension path, got ${positionals.length}: ${positionals.join(', ')}.`,
        );
    }

    return {
        extension: positionals[0],
        minVersion,
        maxVersion,
        optIns: values.with,
        write: values.write ?? false,
        skipGitCheck: values['skip-git-check'] ?? false,
        ...common,
    };
}

/**
 * The arguments of the upgrade script of the Administration.
 *
 * @param {ReturnType<typeof parseUpgradeArguments>} options
 * @param {{ extensionRoot: string, target?: string }} run `target` is the codemod group for --max-version.
 * @returns {string[]}
 */
function scriptArguments(options, { extensionRoot, target }) {
    return [
        `--extension=${extensionRoot}`,
        ...(target ? [`--target=${target}`] : []),
        ...(options.minVersion ? [`--min-version=${options.minVersion.version}`] : []),
        ...(options.optIns ? [`--with=${options.optIns}`] : []),
        ...(options.write ? ['--write'] : []),
        ...(options.skipGitCheck ? ['--skip-git-check'] : []),
        ...(options.json ? ['--json'] : []),
    ];
}

function note(message) {
    const dim = process.stderr.isTTY && !process.env.NO_COLOR;

    console.error(dim ? `\u001b[2m${message}\u001b[22m` : message);
}

/**
 * @param {string[]} argv The arguments after `upgrade`.
 * @param {NodeJS.ProcessEnv} [env]
 * @returns {Promise<number>} The exit code.
 */
async function runUpgrade(argv, env = process.env) {
    const options = parseUpgradeArguments(argv, env);

    if (options.help) {
        console.log(UPGRADE_HELP);

        return 0;
    }

    // With --json, stdout belongs to the upgrade script alone, and stderr only says why the script did not run,
    // or that it ran with tooling from an earlier fetch.
    const info = options.json ? () => {} : note;
    const loadTooling = () =>
        ensureTooling({
            repository: options.repository,
            ref: options.toolingRef,
            cacheDirectory: defaultCacheDirectory(env),
            refresh: options.refreshTooling,
            log: info,
            warn: note,
        });
    const runScript = (administrationRoot, args) => {
        const run = runUpgradeScript(administrationRoot, args);

        // npm could not be started.
        if (run.error) {
            throw run.error;
        }

        return run.status ?? 1;
    };

    if (options.list) {
        const tooling = await loadTooling();

        return runScript(tooling.administrationRoot, ['--list', ...(options.json ? ['--json'] : [])]);
    }

    const extensionRoot = path.resolve(options.extension);

    // Checked before anything is downloaded.
    if (!fs.statSync(extensionRoot, { throwIfNoEntry: false })?.isDirectory()) {
        throw new UsageError(`${options.extension} is not a folder.`);
    }

    const tooling = await loadTooling();
    const target = options.maxVersion ? pickTarget(options.maxVersion, tooling.targets) : undefined;

    if (target === null) {
        const nothingToDo =
            `Nothing to do: the oldest codemods prepare for Shopware ${tooling.targets[0]}, ` +
            `and --max-version is ${options.maxVersion.version}.`;

        if (options.json) {
            note(nothingToDo);
        } else {
            console.log(nothingToDo);
        }

        return 0;
    }

    return runScript(tooling.administrationRoot, scriptArguments(options, { extensionRoot, target }));
}

module.exports = { UPGRADE_HELP, parseUpgradeArguments, scriptArguments, runUpgrade };
