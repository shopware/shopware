#!/usr/bin/env node
/**
 * @sw-package framework
 *
 * Builds the npm package `@shopware-ag/admin-extension-tooling` from this
 * Administration: the extension tooling (scripts, presets, ESLint rules,
 * codemods, patches) as `payload/`, the npm packages it runs on as
 * `tools/package.json` + a lockfile cut from the Administration's, and the
 * runtime in `lib/` and `bin/`. Nothing of the Administration's own code goes
 * in: the Shopware version to check comes from a bundle at runtime.
 *
 * Usage: node extension-tooling-package/build.js [--out=<dir>] [--no-pack]
 */

'use strict';

const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const { isSpecFile, listFiles, packagesImportedBy, relativeClosure, specifiersOf } = require('./lib/imports');
const { pruneLockfile } = require('./lib/lockfile');

const ADMIN_ROOT = path.resolve(__dirname, '..');
const REPOSITORY_ROOT = path.resolve(ADMIN_ROOT, '../../../../..');

/** The command entry points plus the files the tooling loads by path rather than by import. */
const ENTRIES = [
    'scripts/extensionTooling/setup.ts',
    'scripts/extensionTooling/check.ts',
    'scripts/extensionTooling/test.ts',
    'scripts/extensionTooling/upgrade.ts',
    'scripts/extensionTooling/jest-results-processor.js',
    'scripts/componentImportResolver/generate.ts',
];

/** Folders shipped whole (minus specs): presets and ESLint plugins, loaded by path or through jiti. */
const WHOLE_FOLDERS = [
    'extension-tooling',
    'eslint-rules',
    'twigVuePlugin',
    'patches',
];

/**
 * The Administration's own folders. The tooling reaches a few files in them,
 * such as the SFC transform of build/vue-setup-transform: those ship as the
 * tooling's copy below `_trunk/`, so the src/ and build/ of the checked
 * Shopware version never mix with them.
 */
const CODEBASE_FOLDERS = [
    'src',
    'build',
    'test',
    'public-api',
];

/** Codebase files the tooling reads by path, not by import. */
const CODEBASE_DATA = ['shopware-modules.json'];

/** The type surface files: generated per bundle at runtime, so their imports of src/ are not followed. */
const TYPE_SURFACE = ['extension-tooling/admin-types.d.ts', 'extension-tooling/spec-types.d.ts'];

/** Packages the tooling starts by path or loads from a preset, which no import names. */
const TOOL_PACKAGES = [
    '@types/jest',
    '@types/node',
    'eslint',
    'jest',
    'jest-environment-jsdom',
    'patch-package',
    'prettier',
    'prettier-plugin-multiline-arrays',
    'stylelint',
    'stylelint-config-standard-scss',
    'ts-node',
    'typescript',
    'vue-tsc',
];

/** The Administration's own ESLint plugins, linked into place instead of installed. */
const LOCAL_PACKAGES = {
    'eslint-plugin-plugin-rules': 'eslint-rules/plugin-rules',
    'eslint-plugin-sw-core-rules': 'eslint-rules/core-rules',
    'eslint-plugin-sw-deprecation-rules': 'eslint-rules/deprecation-rules',
    'eslint-plugin-sw-test-rules': 'eslint-rules/test-rules',
    'eslint-plugin-twig-vue': 'twigVuePlugin',
};

function parseArgs(argv) {
    const options = { out: path.join(REPOSITORY_ROOT, 'var', 'admin-extension-tooling-package'), pack: true };

    for (const arg of argv) {
        if (arg.startsWith('--out=')) {
            options.out = path.resolve(arg.slice('--out='.length));
        } else if (arg === '--no-pack') {
            options.pack = false;
        } else {
            throw new Error(`Unknown option ${arg}. Usage: build.js [--out=<dir>] [--no-pack]`);
        }
    }

    return options;
}

function copyFile(from, to) {
    fs.mkdirSync(path.dirname(to), { recursive: true });
    fs.copyFileSync(from, to);
}

function writeJson(file, data) {
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, `${JSON.stringify(data, null, 2)}\n`);
}

function hashFiles(root, files) {
    const hash = crypto.createHash('sha256');

    for (const file of [...files].sort()) {
        hash.update(path.relative(root, file));
        hash.update(fs.readFileSync(file));
    }

    return hash.digest('hex').slice(0, 16);
}

function isCodebaseFile(file) {
    return (
        CODEBASE_FOLDERS.includes(path.relative(ADMIN_ROOT, file).split(path.sep)[0]) ||
        CODEBASE_DATA.includes(path.relative(ADMIN_ROOT, file))
    );
}

/** Where a file of the Administration goes in the payload: tooling as it is, codebase files below `_trunk/`. */
function payloadPathOf(payloadRoot, file) {
    const relative = path.relative(ADMIN_ROOT, file);

    return isCodebaseFile(file) ? path.join(payloadRoot, '_trunk', relative) : path.join(payloadRoot, relative);
}

/** The payload: every file of the tooling, absolute paths in this Administration. */
function collectPayload() {
    const wholeFolderFiles = WHOLE_FOLDERS.flatMap((folder) =>
        listFiles(
            path.join(ADMIN_ROOT, folder),
            (file) => !isSpecFile(file) && !file.includes(`${path.sep}__fixtures__${path.sep}`),
        ),
    );
    const typeSurface = new Set(TYPE_SURFACE.map((file) => path.join(ADMIN_ROOT, file)));
    const { files } = relativeClosure(
        [
            ...ENTRIES.map((entry) => path.join(ADMIN_ROOT, entry)),
            ...wholeFolderFiles,
            ...CODEBASE_DATA.map((file) => path.join(ADMIN_ROOT, file)),
        ],
        (file) => typeSurface.has(file),
    );

    return [...files].filter((file) => file.startsWith(ADMIN_ROOT + path.sep) && !isSpecFile(file)).sort();
}

/**
 * Copies a payload file and points its relative imports of codebase files at
 * their `_trunk/` copies. Imports that stay on the same side are unchanged.
 */
function copyPayloadFile(payloadRoot, file) {
    const target = payloadPathOf(payloadRoot, file);

    fs.mkdirSync(path.dirname(target), { recursive: true });

    if (!/\.(c|m)?[jt]s$/.test(file) || (file.endsWith('.d.ts') && TYPE_SURFACE.includes(path.relative(ADMIN_ROOT, file)))) {
        fs.copyFileSync(file, target);

        return 0;
    }

    let content = fs.readFileSync(file, 'utf8');
    let rewrites = 0;

    for (const specifier of specifiersOf(content)) {
        if (!specifier.startsWith('.')) {
            continue;
        }

        const base = path.resolve(path.dirname(file), specifier);

        if (!base.startsWith(ADMIN_ROOT + path.sep)) {
            continue;
        }

        let rewritten = path.relative(path.dirname(target), payloadPathOf(payloadRoot, base)).split(path.sep).join('/');

        rewritten = rewritten.startsWith('.') ? rewritten : `./${rewritten}`;

        if (rewritten !== specifier) {
            content = content.split(`'${specifier}'`).join(`'${rewritten}'`).split(`"${specifier}"`).join(`"${rewritten}"`);
            rewrites += 1;
        }
    }

    fs.writeFileSync(target, content);

    return rewrites;
}

/** The ts-node config of the shipped scripts. It must not extend the Administration's tsconfig of the checked version. */
const SCRIPTS_TSCONFIG = {
    compilerOptions: {
        target: 'ES2022',
        module: 'CommonJS',
        moduleResolution: 'Node',
        esModuleInterop: true,
        resolveJsonModule: true,
        allowJs: true,
        skipLibCheck: true,
        strict: false,
        types: ['node'],
    },
    'ts-node': { transpileOnly: true },
};

/** Prettier and Stylelint presets for `check --with`, taken from the Administration's own configs. */
function writePresets(payloadRoot) {
    const prettier = fs.readFileSync(path.join(ADMIN_ROOT, '.prettierrc.js'), 'utf8');

    fs.writeFileSync(
        path.join(payloadRoot, 'extension-tooling', 'prettier.config.cjs'),
        `/* The Prettier preset of check --with=prettier: the Administration's own .prettierrc.js. */\n${prettier}`,
    );

    const stylelint = JSON.parse(fs.readFileSync(path.join(ADMIN_ROOT, '.stylelintrc'), 'utf8'));

    delete stylelint.ignoreFiles;
    writeJson(path.join(payloadRoot, 'extension-tooling', 'stylelint.config.json'), stylelint);
}

function build(options) {
    const out = options.out;
    const payloadRoot = path.join(out, 'payload');

    fs.rmSync(out, { recursive: true, force: true });
    fs.mkdirSync(out, { recursive: true });

    const payload = collectPayload();
    const rewrites = payload.reduce((count, file) => count + copyPayloadFile(payloadRoot, file), 0);

    writeJson(path.join(payloadRoot, 'scripts', 'tsconfig.json'), SCRIPTS_TSCONFIG);
    writePresets(payloadRoot);

    const lock = JSON.parse(fs.readFileSync(path.join(ADMIN_ROOT, 'package-lock.json'), 'utf8'));
    const imported = packagesImportedBy(payload, true);
    const patched = fs
        .readdirSync(path.join(ADMIN_ROOT, 'patches'))
        .map((file) => file.replace(/\+[^+]+\.patch$/, '').replace(/\+/g, '/'));
    const wanted = [...new Set([...imported, ...TOOL_PACKAGES, ...patched])].filter((name) => !(name in LOCAL_PACKAGES));
    const installable = wanted.filter((name) => lock.packages[`node_modules/${name}`]);
    const notInLock = wanted.filter((name) => !lock.packages[`node_modules/${name}`]).sort();
    const tools = pruneLockfile(
        lock,
        installable,
        '@shopware-ag/admin-extension-tooling-tools',
        () => false,
        JSON.parse(fs.readFileSync(path.join(ADMIN_ROOT, 'package.json'), 'utf8')),
    );

    writeJson(path.join(out, 'tools', 'package.json'), {
        ...tools.packageJson,
        description: 'The npm packages the Shopware Administration extension tooling runs on.',
        shopwareLocalPackages: LOCAL_PACKAGES,
    });
    writeJson(path.join(out, 'tools', 'package-lock.json'), tools.lock);

    for (const file of [
        'bin/shopware-admin-extension-tooling.js',
        ...fs
            .readdirSync(path.join(__dirname, 'lib'))
            .filter((name) => !name.endsWith('.spec.js'))
            .map((name) => `lib/${name}`),
        'README.md',
    ]) {
        copyFile(path.join(__dirname, file), path.join(out, file));
    }

    fs.chmodSync(path.join(out, 'bin', 'shopware-admin-extension-tooling.js'), 0o755);

    const manifest = JSON.parse(fs.readFileSync(path.join(__dirname, 'package.json'), 'utf8'));
    const commit = spawnSync('git', ['rev-parse', '--short=12', 'HEAD'], {
        cwd: ADMIN_ROOT,
        encoding: 'utf8',
    }).stdout.trim();
    const payloadFiles = listFiles(payloadRoot);
    const buildInfo = {
        version: manifest.version,
        commit,
        payloadHash: hashFiles(payloadRoot, payloadFiles),
        toolsHash: hashFiles(out, [
            path.join(out, 'tools', 'package-lock.json'),
            ...listFiles(path.join(payloadRoot, 'patches')),
        ]),
    };

    writeJson(path.join(out, 'package.json'), manifest);
    writeJson(path.join(out, 'build-info.json'), buildInfo);

    let tarball = null;

    if (options.pack) {
        const packed = spawnSync(
            'npm',
            [
                'pack',
                '--silent',
                '--pack-destination',
                out,
            ],
            { cwd: out, encoding: 'utf8' },
        );

        if (packed.status !== 0) {
            throw new Error(`npm pack failed:\n${packed.stderr}`);
        }

        tarball = path.join(out, packed.stdout.trim().split('\n').pop());
    }

    return {
        out,
        rewrites,
        trunkFiles: payload.filter(isCodebaseFile).length,
        payloadFiles: payloadFiles.length,
        toolPackages: tools.count,
        roots: installable.length,
        notInLock,
        tarball,
        buildInfo,
    };
}

if (require.main === module) {
    try {
        const result = build(parseArgs(process.argv.slice(2)));

        console.log(`Built ${result.out}`);
        console.log(`  payload: ${result.payloadFiles} files (hash ${result.buildInfo.payloadHash})`);
        console.log(
            `  _trunk:  ${result.trunkFiles} codebase files the tooling imports, ${result.rewrites} imports pointed at them`,
        );
        console.log(
            `  tools:   ${result.roots} packages + dependencies = ${result.toolPackages} packages (hash ${result.buildInfo.toolsHash})`,
        );

        if (result.notInLock.length > 0) {
            console.log(`  imported but not in the Administration's lockfile (left out): ${result.notInLock.join(', ')}`);
        }

        if (result.tarball) {
            console.log(`  tarball: ${result.tarball} (${(fs.statSync(result.tarball).size / 1e6).toFixed(1)} MB)`);
        }
    } catch (error) {
        console.error(error instanceof Error ? error.message : error);
        process.exitCode = 1;
    }
}

module.exports = { build };
