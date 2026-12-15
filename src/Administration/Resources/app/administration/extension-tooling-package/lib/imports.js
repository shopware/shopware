/**
 * @sw-package framework
 *
 * Finds what source files import, without a parser: the package build follows
 * relative imports to collect the tooling it ships, and both the package build
 * and the bundle build turn bare imports into the npm packages to install.
 */

'use strict';

const fs = require('fs');
const path = require('path');
const { builtinModules } = require('module');

const SPECIFIER_PATTERNS = [
    // import x from 'y', export { x } from 'y', import type { X } from 'y'
    /\b(?:import|export)\s[^'"`;]*?\sfrom\s*['"]([^'"]+)['"]/g,
    // import 'y'
    /\bimport\s*['"]([^'"]+)['"]/g,
    // require('y'), require.resolve('y'), import('y'), jest.mock('y'), import.meta.glob is not a module
    /\b(?:require(?:\.resolve)?|import|jest\.(?:mock|requireActual))\s*\(\s*['"]([^'"]+)['"]/g,
    // /// <reference types="y" />
    /<reference\s+types=["']([^"']+)["']/g,
];

const SOURCE_EXTENSIONS = [
    '.ts',
    '.js',
    '.mjs',
    '.cjs',
    '.d.ts',
    '.vue',
    '.tsx',
    '.jsx',
];
const BUILTINS = new Set(builtinModules.flatMap((name) => [name, `node:${name}`]));

/** Type-only imports, which ts-node drops: they never load the package at runtime. */
const TYPE_ONLY_PATTERN = /\b(?:import|export)\s+type\s[^'"`;]*?\sfrom\s*['"]([^'"]+)['"]/g;

/** Every module specifier in `content`; with `runtimeOnly`, without the type-only imports. */
function specifiersOf(content, runtimeOnly = false) {
    const specifiers = new Set();

    for (const pattern of SPECIFIER_PATTERNS) {
        for (const match of content.matchAll(pattern)) {
            specifiers.add(match[1]);
        }
    }

    if (runtimeOnly) {
        const typeOnly = new Set([...content.matchAll(TYPE_ONLY_PATTERN)].map((match) => match[1]));
        const stripped = content.replace(TYPE_ONLY_PATTERN, '');

        for (const specifier of typeOnly) {
            if (
                ![...SPECIFIER_PATTERNS].some((pattern) =>
                    [...stripped.matchAll(pattern)].some((match) => match[1] === specifier),
                )
            ) {
                specifiers.delete(specifier);
            }
        }
    }

    return specifiers;
}

/**
 * The npm package a bare specifier names, or null for relative paths, Node
 * built-ins, virtual modules (`shopware:utils`, `virtual:…`) and the
 * Administration's own `src/…` alias.
 *
 * @example
 * packageOf('@vue/test-utils/dist/vue-test-utils.cjs.js'); // → '@vue/test-utils'
 * packageOf('src/core/shopware'); // → null
 */
function packageOf(specifier) {
    if (
        specifier.startsWith('.') ||
        specifier.startsWith('/') ||
        BUILTINS.has(specifier) ||
        BUILTINS.has(specifier.split('/')[0]) ||
        /^[a-z]+:/.test(specifier) ||
        specifier.startsWith('src/') ||
        specifier === 'src' ||
        specifier.startsWith('~') ||
        specifier.startsWith('@/') ||
        specifier.includes('${')
    ) {
        return null;
    }

    const parts = specifier.split('/');
    const name = specifier.startsWith('@') ? parts.slice(0, 2).join('/') : parts[0];

    return /^(@[a-z0-9][\w.-]*\/)?[a-z0-9][\w.-]*$/i.test(name) ? name : null;
}

/** Files below `directory` that `accept` lets through, skipping node_modules. */
function listFiles(directory, accept = () => true) {
    if (!fs.existsSync(directory)) {
        return [];
    }

    const files = [];

    for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
        const file = path.join(directory, entry.name);

        if (entry.isDirectory()) {
            if (entry.name !== 'node_modules' && entry.name !== '.git') {
                files.push(...listFiles(file, accept));
            }
        } else if (entry.isFile() && accept(file)) {
            files.push(file);
        }
    }

    return files;
}

function isSourceFile(file) {
    return SOURCE_EXTENSIONS.some((extension) => file.endsWith(extension));
}

function isSpecFile(file) {
    return /\.spec\.[cm]?[jt]sx?$/.test(file) || file.split(path.sep).some((part) => part.endsWith('.spec'));
}

/** The npm packages the given files import; with `runtimeOnly`, only those loaded at runtime. */
function packagesImportedBy(files, runtimeOnly = false) {
    const packages = new Set();

    for (const file of files) {
        if (file.endsWith('.d.ts') && runtimeOnly) {
            continue;
        }

        for (const specifier of specifiersOf(fs.readFileSync(file, 'utf8'), runtimeOnly)) {
            const name = packageOf(specifier);

            if (name !== null) {
                packages.add(name);
            }
        }
    }

    return packages;
}

/**
 * Every file a relative import from `fromFile` may load. A folder import can
 * mean index.js for Node and index.ts for ts-node or jiti, so all are taken.
 */
function resolveRelative(fromFile, specifier) {
    const base = path.resolve(path.dirname(fromFile), specifier);
    const candidates = [
        base,
        ...SOURCE_EXTENSIONS.map((extension) => `${base}${extension}`),
        ...[
            '.ts',
            '.js',
            '.mjs',
            '.cjs',
        ].map((extension) => path.join(base, `index${extension}`)),
        // `import x from './y.js'` in TypeScript sources means y.ts.
        base.replace(/\.js$/, '.ts'),
    ];

    return [...new Set(candidates)].filter((candidate) => fs.existsSync(candidate) && fs.statSync(candidate).isFile());
}

/**
 * Every source file the entries reach through relative imports, the entries
 * included, plus the npm packages those files import. The imports of a file
 * `isLeaf` accepts are not followed.
 */
function relativeClosure(entries, isLeaf = () => false) {
    const files = new Set();
    const queue = [...entries];

    while (queue.length > 0) {
        const file = queue.pop();

        if (files.has(file)) {
            continue;
        }

        files.add(file);

        if (!isSourceFile(file) || isLeaf(file)) {
            continue;
        }

        for (const specifier of specifiersOf(fs.readFileSync(file, 'utf8'))) {
            if (!specifier.startsWith('.')) {
                continue;
            }

            queue.push(...resolveRelative(file, specifier.replace(/\?.*$/, '')));
        }
    }

    return { files, packages: packagesImportedBy([...files].filter(isSourceFile)) };
}

module.exports = {
    resolveRelative,
    isSourceFile,
    isSpecFile,
    listFiles,
    packageOf,
    packagesImportedBy,
    relativeClosure,
    specifiersOf,
};
