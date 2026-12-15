/**
 * @sw-package framework
 *
 * Cuts an npm lockfile (v3) down to the packages a set of root packages needs,
 * so a few hundred packages install in exactly the versions the Administration
 * locks, instead of its whole tree of about 2,000 packages.
 */

'use strict';

/** The lockfile key of `name` as seen from the package installed at `location`, or null when none resolves. */
function resolveFrom(packages, location, name) {
    let current = location;

    for (;;) {
        const candidate = current === '' ? `node_modules/${name}` : `${current}/node_modules/${name}`;

        if (packages[candidate] && !packages[candidate].link) {
            return candidate;
        }

        if (current === '') {
            return null;
        }

        const parent = current.lastIndexOf('/node_modules/');

        current = parent === -1 ? '' : current.slice(0, parent);
    }
}

/**
 * Every lockfile key the roots need, following dependencies, optional
 * dependencies (npm skips the ones for other platforms) and peer dependencies
 * the lockfile has. Linked `file:` packages are left out: the tooling links its
 * own copies of them.
 *
 * @returns {{ keys: Set<string>, missing: string[] }}
 */
function closure(lock, rootNames, isSkipped = () => false) {
    const packages = lock.packages;
    const keys = new Set();
    const missing = [];
    const queue = [];

    for (const name of rootNames) {
        const key = resolveFrom(packages, '', name);

        if (key === null) {
            missing.push(name);
        } else {
            queue.push(key);
        }
    }

    while (queue.length > 0) {
        const key = queue.pop();

        if (keys.has(key)) {
            continue;
        }

        keys.add(key);

        const entry = packages[key];
        // A skipped package may still be a peer: the install that provides it (the tooling's) is the peer.
        const peers = Object.keys(entry.peerDependencies ?? {}).filter((name) => !isSkipped(name));
        const edges = [...new Set([...peers, ...Object.keys({ ...entry.optionalDependencies, ...entry.dependencies })])];

        for (const name of edges) {
            const resolved = resolveFrom(packages, key, name);

            if (resolved !== null) {
                queue.push(resolved);
            }
        }
    }

    return { keys, missing };
}

/** The package name of a lockfile key, e.g. `@vue/shared` for `node_modules/vue/node_modules/@vue/shared`. */
function nameOfKey(key) {
    const index = key.lastIndexOf('node_modules/');

    return key.slice(index + 'node_modules/'.length);
}

/**
 * The overrides of the source package.json with every `$name` reference
 * replaced by the version that package.json declares: the cut-down package.json
 * may not list `name` itself, and npm refuses a reference to a package it does
 * not depend on. Without the overrides, `npm ci` rejects a lockfile that npm
 * resolved with them.
 */
function resolvedOverrides(sourcePackageJson) {
    const declared = { ...sourcePackageJson.devDependencies, ...sourcePackageJson.dependencies };
    const resolve = (value) => {
        if (typeof value === 'string') {
            return value.startsWith('$') ? (declared[value.slice(1)] ?? value) : value;
        }

        return Object.fromEntries(Object.entries(value).map(([key, nested]) => [key, resolve(nested)]));
    };

    return sourcePackageJson.overrides ? resolve(sourcePackageJson.overrides) : undefined;
}

/**
 * A package.json and a lockfile that install exactly the roots and what they
 * need, in the versions of `lock`. The roots become plain dependencies, pinned
 * to their locked versions, so `npm ci` accepts the pair.
 *
 * @param {object} lock parsed package-lock.json, lockfileVersion 3
 * @param {string[]} rootNames packages to install
 * @param {string} name name for the generated package.json
 * @param {(name: string) => boolean} [isSkipped] packages not installed as roots or peers, because another install provides them;
 *     a package that needs one as a plain dependency still gets it
 * @param {object} [sourcePackageJson] the package.json `lock` belongs to, for its overrides
 * @returns {{ packageJson: object, lock: object, missing: string[], count: number }}
 */
function pruneLockfile(lock, rootNames, name, isSkipped = () => false, sourcePackageJson = {}) {
    if (lock.lockfileVersion !== 3 && lock.lockfileVersion !== 2) {
        throw new Error(`Unsupported lockfile version ${lock.lockfileVersion}, expected 2 or 3.`);
    }

    const roots = [...new Set(rootNames)].filter((rootName) => !isSkipped(rootName)).sort();
    const { keys, missing } = closure(lock, roots, isSkipped);
    const dependencies = {};

    for (const rootName of roots) {
        const entry = lock.packages[`node_modules/${rootName}`];

        if (entry && !entry.link) {
            dependencies[rootName] = entry.version;
        }
    }

    const packages = {
        '': { name, version: '0.0.0', dependencies },
    };

    for (const key of [...keys].sort()) {
        // The root no longer tells dev from production: everything it lists is
        // a dependency. A package only an optional edge reaches stays optional,
        // so npm skips it on other platforms instead of failing.
        const { dev, devOptional, optional, ...entry } = lock.packages[key];

        packages[key] = optional || devOptional ? { ...entry, optional: true } : entry;
    }

    const overrides = resolvedOverrides(sourcePackageJson);

    return {
        packageJson: { name, version: '0.0.0', private: true, dependencies, ...(overrides ? { overrides } : {}) },
        lock: { name, version: '0.0.0', lockfileVersion: 3, requires: true, packages },
        missing,
        count: keys.size,
    };
}

/**
 * The test runner and the static analysis tools. They always come from the
 * tooling's own install, also where the code of a Shopware version imports
 * them, e.g. the Jest harness importing `jest` or `babel-jest`.
 */
function isToolchainPackage(name) {
    return /^(jest|jest-.+|@jest\/.+|babel-jest|@types\/jest|typescript|vue-tsc|@vue\/language-.+|eslint|eslint-.+|@eslint\/.+|typescript-eslint|@typescript-eslint\/.+|vue-eslint-parser|prettier|prettier-.+|stylelint|stylelint-.+|ts-node|patch-package)$/.test(
        name,
    );
}

module.exports = { isToolchainPackage, pruneLockfile, nameOfKey, resolveFrom };
