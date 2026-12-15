/**
 * @sw-package framework
 *
 * A bundle is the part of one Shopware version the tooling checks against:
 * the Administration's `src/` without specs, its Jest harness, the generated
 * entity schema, Core's feature flag registry, and a lockfile cut down to the
 * npm packages that code imports. No tooling is in it: that ships with this
 * npm package, so a newer tooling checks against an older Shopware version.
 *
 * Bundles are meant to be built once per Shopware release and published. The
 * prototype builds them locally, from a platform checkout, a tag exported with
 * `git archive`, or the Composer package `shopware/administration`.
 */

'use strict';

const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const { cacheRoot, copyTree, log, readJson, run, shortHash, writeJson } = require('./cache');
const { isSpecFile, listFiles, packagesImportedBy, relativeClosure } = require('./imports');
const { isToolchainPackage, pruneLockfile } = require('./lockfile');

const BUNDLE_SCHEMA = 1;
const BUNDLES_ENV = 'SHOPWARE_ADMIN_EXTENSION_TOOLING_BUNDLES';

/** Root files of the Administration the harness or the type surface read. */
const ROOT_FILES = [
    'package.json',
    'tsconfig.json',
    'babel.config.js',
    'babel.config.json',
    '.babelrc',
    '.browserslistrc',
    'shopware-modules.json',
    'jest.config.js',
];

/** Parts of test/ that belong to the Administration's own CI, not to the harness (see its .gitattributes). */
const TEST_EXCLUDES = [
    'test/eslint',
    'test/webpack',
    'test/e2e',
    'test/globalTeardown.js',
];

/** The local `file:` packages of the Administration: tooling, never part of a bundle. */
const LOCAL_PACKAGE_PATTERN = /^eslint-plugin-(sw-|plugin-rules|twig-vue)/;

const GENERATED_SCHEMA_JSON = 'test/_mocks_/entity-schema.json';
const GENERATED_SCHEMA_TYPES = 'src/entity-schema-definition.d.ts';
const COMPONENT_IMPORTS = 'test/_helper_/componentWrapper/component-imports.js';

/**
 * The Administration root (the folder with `src/global.types.ts`) for a path
 * that names it, a platform checkout, or the Composer package.
 */
function resolveAdministrationRoot(input) {
    const candidates = [
        input,
        path.join(input, 'Resources', 'app', 'administration'),
        path.join(input, 'src', 'Administration', 'Resources', 'app', 'administration'),
        path.join(input, 'vendor', 'shopware', 'administration', 'Resources', 'app', 'administration'),
    ].map((candidate) => path.resolve(candidate));
    const root = candidates.find((candidate) => fs.existsSync(path.join(candidate, 'src', 'global.types.ts')));

    if (!root) {
        throw new Error(`${path.resolve(input)} is not a Shopware Administration: no src/global.types.ts found.`);
    }

    return root;
}

/** The Shopware version of a checkout that sits exactly on a release tag, else null. */
function versionFromGit(administrationRoot) {
    const result = spawnSync('git', ['describe', '--tags', '--exact-match'], { cwd: administrationRoot, encoding: 'utf8' });
    const match = result.status === 0 ? result.stdout.trim().match(/^v?(\d+\.\d+\.\d+\.\d+)$/) : null;

    return match ? match[1] : null;
}

/** Core's feature flag registry next to the Administration, in a platform checkout or a Composer install. */
function findFeatureRegistry(administrationRoot) {
    return (
        ['Core', 'core']
            .map((folder) =>
                path.resolve(administrationRoot, '../../../..', folder, 'Framework/Resources/config/packages/feature.yaml'),
            )
            .find((candidate) => fs.existsSync(candidate)) ?? null
    );
}

/**
 * The files the Jest config factory of the tooling needs from the
 * Administration, read from its own `fromAdministration('test', …)` calls.
 */
function harnessFiles(packageRoot) {
    const factory = fs.readFileSync(path.join(packageRoot, 'payload', 'extension-tooling', 'jest.mjs'), 'utf8');

    return [...factory.matchAll(/fromAdministration\(((?:\s*'[^']+'\s*,?)+)\)/g)]
        .map((match) => [...match[1].matchAll(/'([^']+)'/g)].map((part) => part[1]).join('/'))
        .filter(
            (file) =>
                file.startsWith('test/') &&
                file !== COMPONENT_IMPORTS &&
                file !== GENERATED_SCHEMA_JSON &&
                path.extname(file) !== '',
        );
}

/** `@types/<name>` for a package, as the lockfile names it. */
function typesPackageOf(name) {
    return `@types/${name.startsWith('@') ? name.slice(1).replace('/', '__') : name}`;
}

/** Converts an entity schema JSON into the types with the converter of the bundled Shopware version. */
function convertEntitySchema(administrationRoot, bundleAdmin, toolsDir, packageRoot) {
    const converter = path.join(administrationRoot, 'scripts', 'entitySchemaConverter');

    if (!fs.existsSync(path.join(converter, 'convert-schema.ts'))) {
        throw new Error(`${converter}/convert-schema.ts is missing, so the entity schema cannot be converted.`);
    }

    const workScripts = path.join(bundleAdmin, 'scripts');

    copyTree(converter, path.join(workScripts, 'entitySchemaConverter'));
    fs.copyFileSync(path.join(packageRoot, 'payload', 'scripts', 'tsconfig.json'), path.join(workScripts, 'tsconfig.json'));
    fs.symlinkSync(path.join(toolsDir, 'node_modules'), path.join(bundleAdmin, 'node_modules'), 'dir');

    try {
        run(
            process.execPath,
            [
                path.join(toolsDir, 'node_modules', 'ts-node', 'dist', 'bin.js'),
                '--transpileOnly',
                '--project',
                path.join(workScripts, 'tsconfig.json'),
                path.join(workScripts, 'entitySchemaConverter', 'convert-schema.ts'),
            ],
            { cwd: bundleAdmin, quiet: true },
        );
    } finally {
        fs.rmSync(workScripts, { recursive: true, force: true });
        fs.unlinkSync(path.join(bundleAdmin, 'node_modules'));
    }
}

function contentHash(root) {
    const hash = crypto.createHash('sha256');

    for (const file of listFiles(root).sort()) {
        hash.update(path.relative(root, file));
        hash.update(fs.readFileSync(file));
    }

    return hash.digest('hex').slice(0, 16);
}

/**
 * Builds a bundle from an Administration into `out`.
 *
 * @param {object} options
 * @param {string} options.administration Administration root, platform checkout or Composer package
 * @param {string} options.out bundle folder to (re)create
 * @param {string} [options.shopwareVersion] e.g. 6.7.17.0; read from an exact git tag when absent
 * @param {string} [options.entitySchema] entity-schema.json for an Administration without generated schema types
 * @param {string} [options.featureRegistry] Core's feature.yaml, when it is not next to the Administration
 * @param {string} options.packageRoot this npm package
 * @param {string} options.toolsDir installed tools, to convert an entity schema
 */
function buildBundle(options) {
    const administrationRoot = resolveAdministrationRoot(options.administration);
    const shopwareVersion = options.shopwareVersion ?? versionFromGit(administrationRoot) ?? 'local';
    const out = path.resolve(options.out);
    const admin = path.join(out, 'admin');
    const warnings = [];

    fs.rmSync(out, { recursive: true, force: true });
    fs.mkdirSync(admin, { recursive: true });

    // src/ as it ships, without specs and the Administration's own meta folder.
    copyTree(
        path.join(administrationRoot, 'src'),
        path.join(admin, 'src'),
        (relative, entry) =>
            relative !== 'meta' && !(entry.isFile() && isSpecFile(relative)) && relative !== '__snapshots__',
    );

    // The harness and the files it loads by relative path, e.g. build/vue-setup-transform.
    const testFiles = listFiles(
        path.join(administrationRoot, 'test'),
        (file) =>
            !isSpecFile(file) &&
            !TEST_EXCLUDES.some((excluded) => path.relative(administrationRoot, file).startsWith(excluded)),
    );
    const { files: harnessClosure } = relativeClosure(testFiles);

    for (const file of harnessClosure) {
        const relative = path.relative(administrationRoot, file);

        if (!relative.startsWith('..') && !relative.startsWith('src') && !relative.startsWith('node_modules')) {
            fs.mkdirSync(path.dirname(path.join(admin, relative)), { recursive: true });
            fs.copyFileSync(file, path.join(admin, relative));
        }
    }

    for (const file of ROOT_FILES) {
        if (fs.existsSync(path.join(administrationRoot, file))) {
            fs.copyFileSync(path.join(administrationRoot, file), path.join(admin, file));
        }
    }

    // Generated per installation and git-ignored, so a tag or Composer package lacks them.
    if (options.entitySchema) {
        fs.mkdirSync(path.dirname(path.join(admin, GENERATED_SCHEMA_JSON)), { recursive: true });
        fs.copyFileSync(path.resolve(options.entitySchema), path.join(admin, GENERATED_SCHEMA_JSON));
        convertEntitySchema(administrationRoot, admin, options.toolsDir, options.packageRoot);
    } else if (fs.existsSync(path.join(administrationRoot, GENERATED_SCHEMA_JSON))) {
        fs.mkdirSync(path.dirname(path.join(admin, GENERATED_SCHEMA_JSON)), { recursive: true });
        fs.copyFileSync(path.join(administrationRoot, GENERATED_SCHEMA_JSON), path.join(admin, GENERATED_SCHEMA_JSON));
    }

    const entitySchema =
        fs.existsSync(path.join(admin, GENERATED_SCHEMA_TYPES)) && fs.existsSync(path.join(admin, GENERATED_SCHEMA_JSON));

    if (!entitySchema) {
        warnings.push(
            'No entity schema: type checks are blocked and specs cannot run. Pass --entity-schema=<entity-schema.json>, ' +
                'e.g. from bin/console framework:schema:dump of any Shopware 6 installation.',
        );
    }

    if (fs.existsSync(path.join(administrationRoot, COMPONENT_IMPORTS))) {
        fs.mkdirSync(path.dirname(path.join(admin, COMPONENT_IMPORTS)), { recursive: true });
        fs.copyFileSync(path.join(administrationRoot, COMPONENT_IMPORTS), path.join(admin, COMPONENT_IMPORTS));
    }

    const featureRegistry = options.featureRegistry
        ? path.resolve(options.featureRegistry)
        : findFeatureRegistry(administrationRoot);

    if (featureRegistry) {
        fs.mkdirSync(path.join(out, 'core'), { recursive: true });
        fs.copyFileSync(featureRegistry, path.join(out, 'core', 'feature.yaml'));
    } else {
        warnings.push('No feature.yaml of Core found: feature flags and the public API check are not available.');
    }

    // The npm packages the bundled code imports, plus their types, in the versions it locks.
    const lock = readJson(path.join(administrationRoot, 'package-lock.json'));
    const sources = listFiles(admin, (file) => /\.(c|m)?[jt]sx?$|\.vue$/.test(file));
    const imported = [...packagesImportedBy(sources)];
    const tsconfig = fs.existsSync(path.join(admin, 'tsconfig.json'))
        ? fs.readFileSync(path.join(admin, 'tsconfig.json'), 'utf8')
        : '';
    const declaredTypes = [...tsconfig.matchAll(/"types"\s*:\s*\[([^\]]*)\]/g)].flatMap((match) =>
        [...match[1].matchAll(/"([^"]+)"/g)].map((type) => type[1]),
    );
    const wanted = [
        ...imported,
        ...imported.map(typesPackageOf),
        ...declaredTypes.flatMap((type) => [type, typesPackageOf(type)]),
    ].filter((name) => !LOCAL_PACKAGE_PATTERN.test(name) && lock.packages[`node_modules/${name}`]);
    const roots = [...new Set(wanted)].sort();
    // Jest, TypeScript and the linters come from the tooling, see isToolchainPackage.
    const pruned = pruneLockfile(
        lock,
        roots,
        `shopware-administration-bundle-${shopwareVersion}`,
        isToolchainPackage,
        readJson(path.join(administrationRoot, 'package.json')),
    );

    fs.renameSync(path.join(admin, 'package.json'), path.join(admin, 'package.original.json'));
    writeJson(path.join(admin, 'package.json'), pruned.packageJson);
    writeJson(path.join(admin, 'package-lock.json'), pruned.lock);

    const harness = harnessFiles(options.packageRoot);
    const missingHarness = harness.filter((file) => !fs.existsSync(path.join(admin, file)));
    const bundle = {
        schema: BUNDLE_SCHEMA,
        shopwareVersion,
        createdAt: new Date().toISOString(),
        source: administrationRoot,
        entitySchema,
        featureRegistry: featureRegistry !== null,
        packages: { roots: roots.filter((root) => !isToolchainPackage(root)), total: pruned.count },
        harness: { complete: missingHarness.length === 0, missing: missingHarness },
        warnings,
    };

    bundle.hash = contentHash(out);
    writeJson(path.join(out, 'bundle.json'), bundle);

    return { folder: out, bundle };
}

/** The default bundles folder: `SHOPWARE_ADMIN_EXTENSION_TOOLING_BUNDLES`, else in the cache. */
function bundlesFolder(explicit) {
    return path.resolve(explicit ?? process.env[BUNDLES_ENV] ?? path.join(cacheRoot(), 'bundles'));
}

function readBundle(folder) {
    const file = path.join(folder, 'bundle.json');

    if (!fs.existsSync(file)) {
        throw new Error(`${folder} is not a bundle: bundle.json is missing.`);
    }

    const bundle = readJson(file);

    if (bundle.schema !== BUNDLE_SCHEMA) {
        throw new Error(`The bundle in ${folder} has schema ${bundle.schema}, this tooling reads schema ${BUNDLE_SCHEMA}.`);
    }

    return { folder, bundle };
}

/** The published bundle of a Shopware version. The prototype looks it up in a local folder. */
function findBundle(shopwareVersion, explicitFolder) {
    const folder = path.join(bundlesFolder(explicitFolder), shopwareVersion);

    if (!fs.existsSync(path.join(folder, 'bundle.json'))) {
        const available = fs.existsSync(bundlesFolder(explicitFolder))
            ? fs
                  .readdirSync(bundlesFolder(explicitFolder))
                  .filter((name) => fs.existsSync(path.join(bundlesFolder(explicitFolder), name, 'bundle.json')))
            : [];

        throw new Error(
            `No bundle for Shopware ${shopwareVersion} in ${bundlesFolder(explicitFolder)}. ` +
                `Available: ${available.join(', ') || '(none)'}. Build one with the bundle command, or pass --administration=<path>.`,
        );
    }

    return readBundle(folder);
}

/**
 * The bundle of a local Administration, built into the cache. It is rebuilt on
 * every run, which costs a few seconds, so a changed checkout is never missed.
 */
function localBundle(administration, options) {
    const administrationRoot = resolveAdministrationRoot(administration);
    const folder = path.join(cacheRoot(), 'local-bundles', shortHash(administrationRoot));

    log(`Reading the Administration in ${administrationRoot} …`);

    return buildBundle({ ...options, administration: administrationRoot, out: folder });
}

module.exports = { buildBundle, bundlesFolder, findBundle, localBundle, readBundle, resolveAdministrationRoot };
