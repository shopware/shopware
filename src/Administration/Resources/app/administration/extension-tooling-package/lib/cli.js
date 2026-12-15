/**
 * @sw-package framework
 *
 * Command line of `shopware-admin-extension-tooling`. It brings the tools and
 * the Shopware version to check against into place, then runs the setup,
 * check, test or upgrade command of the Administration extension tooling for
 * one extension folder. Options it does not know go to the command unchanged.
 */

'use strict';

const fs = require('fs');
const path = require('path');
const { spawn } = require('child_process');
const { buildBundle, bundlesFolder, findBundle, localBundle, missingHarnessFiles } = require('./bundle');
const { cacheRoot, log, readJson, shortHash } = require('./cache');
const { ensureComposedAdministration } = require('./compose');
const { QUALITY_STEPS, renderQualitySteps, runQualitySteps } = require('./quality');
const { buildInfo, ensureTools } = require('./tools');

const PACKAGE_ROOT = path.resolve(__dirname, '..');
const COMMANDS = [
    'setup',
    'check',
    'test',
    'upgrade',
];

/** Options this package reads; every other option goes to the command. */
const OWN_OPTIONS = [
    'extension',
    'shopware-version',
    'administration',
    'bundles',
    'entity-schema',
    'feature-registry',
    'format',
    'out',
];

const USAGE = `shopware-admin-extension-tooling — type-check, lint, test and upgrade Administration extensions
against any Shopware version.

Usage:
  shopware-admin-extension-tooling <command> --extension=<path> (--shopware-version=<version> | --administration=<path>) [options]

Commands:
  setup     Generate the TypeScript and ESLint configs (.shopware/ bridge) in the extension.
  check     Type-check (vue-tsc) and lint (ESLint) the extension. --with=prettier,stylelint adds formatting and SCSS lint.
  test      Run the extension's Jest specs on the Administration's harness. Jest options go after "--".
  upgrade   Run the codemods for a Shopware major. Dry run unless --write.
  bundle    Build the bundle of a Shopware version from an Administration (see below).
  info      Show the cache, the installed tools and the available bundles.

Options:
  --extension=<path>          The extension folder (plugin, app or bundle package). Required.
  --shopware-version=<v>      Check against the bundle of this Shopware version, e.g. 6.7.17.0.
  --administration=<path>     Check against a local Administration instead: a platform checkout,
                              its Resources/app/administration folder or vendor/shopware/administration.
  --bundles=<dir>             Where bundles are looked up (default: $SHOPWARE_ADMIN_EXTENSION_TOOLING_BUNDLES
                              or <cache>/bundles).
  --format=<text|json>        json prints one JSON document on stdout; progress and tool output go to stderr.
  -h, --help                  This help.

  Every other option goes to the command, e.g. check --target=6.8 --fix, upgrade --write --with=sfc-migration.
  upgrade picks the major after the bundle's version as --target unless you pass one.

Bundle:
  shopware-admin-extension-tooling bundle --administration=<path> [--shopware-version=<v>] [--out=<dir>]
      [--entity-schema=<entity-schema.json>] [--feature-registry=<feature.yaml>]

  Without --out the bundle goes to <bundles>/<version>. An Administration without generated entity schema
  types (a tag or the Composer package) needs --entity-schema, e.g. from bin/console framework:schema:dump.`;

class UsageError extends Error {}

/** Splits the arguments into this package's options, the command's options and Jest arguments after `--`. */
function parseArguments(argv) {
    const separator = argv.indexOf('--');
    const own = {};
    const forwarded = [];
    const toolArgs = separator === -1 ? argv : argv.slice(0, separator);
    const passThrough = separator === -1 ? null : argv.slice(separator + 1);

    for (let index = 0; index < toolArgs.length; index += 1) {
        const arg = toolArgs[index];
        const match = arg.match(/^--([a-z-]+)(?:=(.*))?$/);

        if (match && OWN_OPTIONS.includes(match[1])) {
            const value = match[2] ?? toolArgs[index + 1];

            if (value === undefined || (match[2] === undefined && value.startsWith('--'))) {
                throw new UsageError(`--${match[1]} needs a value.`);
            }

            own[match[1]] = value;
            index += match[2] === undefined ? 1 : 0;
        } else {
            forwarded.push(arg);
        }
    }

    return { own, forwarded, passThrough };
}

function takeForwarded(forwarded, name) {
    const index = forwarded.findIndex((arg) => arg === `--${name}` || arg.startsWith(`--${name}=`));

    if (index === -1) {
        return undefined;
    }

    const [arg] = forwarded.splice(index, 1);

    return arg.includes('=') ? arg.slice(arg.indexOf('=') + 1) : forwarded.splice(index, 1)[0];
}

function outputFormat(own) {
    const format = own.format ?? 'text';

    if (format !== 'text' && format !== 'json') {
        throw new UsageError(`--format must be text or json, got "${format}".`);
    }

    return format;
}

/** The project root the commands get: a folder in the cache per extension, so nothing lands next to it. */
function ensureWorkspace(extensionRoot) {
    const folder = path.join(cacheRoot(), 'workspaces', shortHash(fs.realpathSync(extensionRoot)));

    fs.mkdirSync(folder, { recursive: true });
    fs.writeFileSync(
        path.join(folder, 'README.txt'),
        `Project root the Shopware Administration extension tooling uses for\n${extensionRoot}\nIt can be deleted at any time.\n`,
    );

    return folder;
}

/** The majors the shipped codemods prepare for, read from the registry. */
function codemodTargets(admin) {
    const registry = fs.readFileSync(path.join(admin, 'scripts', 'extensionTooling', 'upgrade-codemods.ts'), 'utf8');

    return [...new Set([...registry.matchAll(/target:\s*'(\d+\.\d+)'/g)].map((match) => match[1]))];
}

/**
 * The major after a Shopware version, like Rector picks its rule set from the
 * version an extension supports: 6.7.17.0 → 6.8.
 */
function nextMajor(shopwareVersion) {
    const match = shopwareVersion.match(/^(\d+)\.(\d+)\./);

    return match ? `${match[1]}.${Number(match[2]) + 1}` : null;
}

function resolveBundle(own, toolsDir) {
    if (own['shopware-version'] && own.administration) {
        throw new UsageError('Pass either --shopware-version or --administration, not both.');
    }

    if (own.administration) {
        return localBundle(own.administration, {
            packageRoot: PACKAGE_ROOT,
            toolsDir,
            entitySchema: own['entity-schema'],
            featureRegistry: own['feature-registry'],
        });
    }

    if (own['shopware-version']) {
        return findBundle(own['shopware-version'], own.bundles);
    }

    throw new UsageError(
        'Pass the Shopware version to check against: --shopware-version=<version> or --administration=<path>.',
    );
}

/** Runs one command of the tooling in the composed Administration and resolves with its exit code and stdout. */
function runTooling({ command, admin, toolsDir, args, capture }) {
    const child = spawn(
        process.execPath,
        [
            path.join(toolsDir, 'node_modules', 'ts-node', 'dist', 'bin.js'),
            '--transpileOnly',
            '--project',
            path.join(admin, 'scripts', 'tsconfig.json'),
            path.join(admin, 'scripts', 'extensionTooling', `${command}.ts`),
            ...args,
        ],
        {
            cwd: admin,
            env: {
                ...process.env,
                TS_NODE_TRANSPILE_ONLY: 'true',
                TS_NODE_PROJECT: path.join(admin, 'scripts', 'tsconfig.json'),
            },
            stdio: ['inherit', capture ? 'pipe' : 'inherit', 'inherit'],
        },
    );
    let stdout = '';

    if (capture) {
        child.stdout.setEncoding('utf8');
        child.stdout.on('data', (chunk) => {
            stdout += chunk;
        });
    }

    return new Promise((resolve, reject) => {
        child.on('error', reject);
        child.on('close', (code) => resolve({ exitCode: code ?? 1, stdout }));
    });
}

function toolingJson(bundle, bundleFolder, composed) {
    const info = buildInfo(PACKAGE_ROOT);
    const missing = missingHarnessFiles(PACKAGE_ROOT, bundleFolder);

    return {
        tooling: { name: '@shopware-ag/admin-extension-tooling', version: info.version, commit: info.commit },
        shopware: {
            version: bundle.shopwareVersion,
            bundle: bundle.hash,
            administration: composed?.admin ?? null,
            entitySchema: bundle.entitySchema,
            harness: { complete: missing.length === 0, missing },
        },
    };
}

/** The document of a run that could not start, so a wrapper still gets JSON. */
function failureDocument(command, message, extra = {}) {
    return { schemaVersion: 1, command, exitCode: 1, fatalDiagnostics: [message], ...extra };
}

async function runCommand(command, argv) {
    const { own, forwarded, passThrough } = parseArguments(argv);
    const format = outputFormat(own);
    const listOnly = command === 'upgrade' && forwarded.includes('--list');
    const quality = command === 'check' ? (takeForwarded(forwarded, 'with') ?? '').split(',').filter(Boolean) : [];
    const unknownSteps = quality.filter((step) => !QUALITY_STEPS.includes(step));

    if (unknownSteps.length > 0) {
        throw new UsageError(`check --with knows ${QUALITY_STEPS.join(', ')}, not ${unknownSteps.join(', ')}.`);
    }

    if (!own.extension && !listOnly) {
        throw new UsageError('--extension=<path> is required: the folder of the extension to work on.');
    }

    const extension = own.extension ? path.resolve(own.extension) : null;

    if (extension && !fs.existsSync(extension)) {
        throw new UsageError(`The extension folder ${extension} does not exist.`);
    }

    const toolsDir = ensureTools(PACKAGE_ROOT);
    const { folder: bundleFolder, bundle } = resolveBundle(own, toolsDir);

    for (const warning of bundle.warnings ?? []) {
        log(`⚠ Shopware ${bundle.shopwareVersion}: ${warning}`);
    }

    const missingHarness = missingHarnessFiles(PACKAGE_ROOT, bundleFolder);

    if (command === 'test' && missingHarness.length > 0) {
        const message =
            `Shopware ${bundle.shopwareVersion} has no complete Jest harness for extension specs ` +
            `(missing ${missingHarness.join(', ')}), so test is not supported against it. ` +
            'Run the specs against Shopware 6.7.17.0 or newer.';

        if (format === 'json') {
            console.log(
                JSON.stringify(
                    {
                        ...failureDocument('test', message, { unsupported: true }),
                        ...toolingJson(bundle, bundleFolder, null),
                    },
                    null,
                    2,
                ),
            );
        } else {
            console.error(message);
        }

        return 1;
    }

    const composed = ensureComposedAdministration({ packageRoot: PACKAGE_ROOT, toolsDir, bundleFolder, bundle });
    const args = [
        ...(extension ? [`--project-root=${ensureWorkspace(extension)}`, `--extension=${extension}`] : ['--project-root=.']),
        `--administration-root=${composed.admin}`,
        ...(format === 'json' ? ['--format=json'] : []),
        ...forwarded,
    ];

    if (command === 'upgrade' && !listOnly && !forwarded.some((arg) => arg.startsWith('--target'))) {
        const target = nextMajor(bundle.shopwareVersion);

        if (target && codemodTargets(composed.admin).includes(target)) {
            args.push(`--target=${target}`);
        }
    }

    if (passThrough) {
        args.push('--', ...passThrough);
    }

    const result = await runTooling({ command, admin: composed.admin, toolsDir, args, capture: format === 'json' });
    let exitCode = result.exitCode;

    if (format === 'text') {
        if (quality.length > 0) {
            const steps = runQualitySteps(quality, { extensionRoot: extension, admin: composed.admin });

            console.log(`\n${renderQualitySteps(steps)}`);
            exitCode = Math.max(
                exitCode,
                Object.values(steps).some((step) => step.status === 'failed' || step.status === 'tooling-error') ? 1 : 0,
            );
        }

        return exitCode;
    }

    let document;

    try {
        document = JSON.parse(result.stdout);
    } catch {
        process.stderr.write(result.stdout);
        document = failureDocument(
            command,
            `The ${command} command did not print a JSON document (exit code ${result.exitCode}).`,
        );
        exitCode = Math.max(exitCode, 1);
    }

    if (quality.length > 0) {
        const steps = runQualitySteps(quality, { extensionRoot: extension, admin: composed.admin });

        for (const entry of document.extensions ?? []) {
            entry.tools = { ...entry.tools, ...steps };
        }

        exitCode = Math.max(
            exitCode,
            Object.values(steps).some((step) => step.status === 'failed' || step.status === 'tooling-error') ? 1 : 0,
        );
    }

    console.log(JSON.stringify({ ...document, exitCode, ...toolingJson(bundle, bundleFolder, composed) }, null, 2));

    return exitCode;
}

function runBundleCommand(argv) {
    const { own, forwarded } = parseArguments(argv);

    if (forwarded.length > 0) {
        throw new UsageError(`bundle does not know ${forwarded.join(' ')}.`);
    }

    if (!own.administration) {
        throw new UsageError('bundle needs --administration=<path>.');
    }

    const toolsDir = own['entity-schema'] ? ensureTools(PACKAGE_ROOT) : null;
    const started = Date.now();
    const result = buildBundle({
        administration: own.administration,
        out: own.out,
        bundlesRoot: bundlesFolder(own.bundles),
        shopwareVersion: own['shopware-version'],
        entitySchema: own['entity-schema'],
        featureRegistry: own['feature-registry'],
        packageRoot: PACKAGE_ROOT,
        toolsDir,
    });
    const { bundle } = result;
    const missingHarness = missingHarnessFiles(PACKAGE_ROOT, result.folder);

    if (outputFormat(own) === 'json') {
        console.log(
            JSON.stringify(
                { schemaVersion: 1, command: 'bundle', exitCode: 0, folder: result.folder, bundle, missingHarness },
                null,
                2,
            ),
        );

        return 0;
    }

    console.log(
        `Bundle of Shopware ${bundle.shopwareVersion} in ${result.folder} (${((Date.now() - started) / 1000).toFixed(1)} s)`,
    );
    console.log(`  npm packages: ${bundle.packages.roots.length} imported, ${bundle.packages.total} with dependencies`);
    console.log(`  entity schema: ${bundle.entitySchema ? 'yes' : 'no'}`);
    console.log(
        `  Jest harness: ${missingHarness.length === 0 ? 'complete' : `incomplete, missing ${missingHarness.length} file(s)`}`,
    );

    for (const warning of bundle.warnings) {
        console.log(`  ⚠ ${warning}`);
    }

    return 0;
}

function runInfoCommand(argv) {
    const { own } = parseArguments(argv);
    const info = buildInfo(PACKAGE_ROOT);
    const listFolder = (folder) =>
        fs.existsSync(folder) ? fs.readdirSync(folder).filter((name) => !name.includes('.tmp-')) : [];
    const root = bundlesFolder(own.bundles);
    const bundles = listFolder(root).filter((name) => fs.existsSync(path.join(root, name, 'bundle.json')));
    const document = {
        tooling: info,
        cache: cacheRoot(),
        tools: listFolder(path.join(cacheRoot(), 'tools')),
        bundlesFolder: root,
        bundles: bundles.map((name) => {
            const bundle = readJson(path.join(root, name, 'bundle.json'));

            return {
                name,
                shopwareVersion: bundle.shopwareVersion,
                entitySchema: bundle.entitySchema,
                harnessComplete: missingHarnessFiles(PACKAGE_ROOT, path.join(root, name)).length === 0,
            };
        }),
        administrations: listFolder(path.join(cacheRoot(), 'admins')),
    };

    if (outputFormat(own) === 'json') {
        console.log(JSON.stringify(document, null, 2));

        return 0;
    }

    console.log(`Tooling ${info.version} (${info.commit}), cache ${document.cache}`);
    console.log(`  tools installed: ${document.tools.join(', ') || '(none)'}`);
    console.log(`  bundles in ${root}:`);

    for (const bundle of document.bundles) {
        console.log(
            `    ${bundle.name}: entity schema ${bundle.entitySchema ? 'yes' : 'no'}, ` +
                `Jest harness ${bundle.harnessComplete ? 'complete' : 'incomplete'}`,
        );
    }

    console.log(`  prepared Administrations: ${document.administrations.length}`);

    return 0;
}

/** Whether the arguments ask for JSON, in either form parseArguments accepts. */
function wantsJson(argv) {
    return argv.some((arg, index) => arg === '--format=json' || (arg === '--format' && argv[index + 1] === 'json'));
}

async function main(argv) {
    const [command, ...rest] = argv;

    try {
        if (command === undefined || command === '--help' || command === '-h' || command === 'help') {
            console.log(USAGE);

            return 0;
        }

        if (command === '--version') {
            console.log(buildInfo(PACKAGE_ROOT).version);

            return 0;
        }

        if (rest.includes('--help') || rest.includes('-h')) {
            console.log(USAGE);

            return 0;
        }

        if (COMMANDS.includes(command)) {
            return await runCommand(command, rest);
        }

        if (command === 'bundle') {
            return runBundleCommand(rest);
        }

        if (command === 'info') {
            return runInfoCommand(rest);
        }

        throw new UsageError(`Unknown command ${command}.`);
    } catch (error) {
        const usage = error instanceof UsageError;
        const message = error instanceof Error ? error.message : String(error);

        console.error(usage ? `${message}\n\nRun shopware-admin-extension-tooling --help for the usage.` : message);

        if (COMMANDS.includes(command) && wantsJson(rest)) {
            console.log(JSON.stringify({ ...failureDocument(command, message), exitCode: usage ? 2 : 1 }, null, 2));
        }

        return usage ? 2 : 1;
    }
}

module.exports = { main, nextMajor, parseArguments };
