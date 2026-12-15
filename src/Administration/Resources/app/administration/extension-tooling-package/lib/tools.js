/**
 * @sw-package framework
 *
 * Installs the npm packages the tooling runs on (TypeScript, vue-tsc, ESLint
 * and its plugins, Prettier, Stylelint, Jest, ts-node, …) from the lockfile the
 * package ships, into its own cache folder, and applies the patches there.
 * The packages are not dependencies of this npm package on purpose: npm would
 * hoist them into the user's tree, where the patches cannot be applied safely
 * and other versions may already sit.
 */

'use strict';

const fs = require('fs');
const path = require('path');
const { buildOnce, cacheRoot, copyTree, log, npmCi, readJson, run } = require('./cache');

/** The tooling package's own build info: version and the hashes the cache keys use. */
function buildInfo(packageRoot) {
    return readJson(path.join(packageRoot, 'build-info.json'));
}

/**
 * The tools folder for this package version, installed on first use.
 *
 * @returns {string} folder with `node_modules/`
 */
function ensureTools(packageRoot) {
    const info = buildInfo(packageRoot);
    const folder = path.join(cacheRoot(), 'tools', `${info.version}-${info.toolsHash}`);

    return buildOnce(folder, (temporary) => {
        log(`Installing the tooling's npm packages into ${folder} (first run only) …`);

        fs.copyFileSync(path.join(packageRoot, 'tools', 'package.json'), path.join(temporary, 'package.json'));
        fs.copyFileSync(path.join(packageRoot, 'tools', 'package-lock.json'), path.join(temporary, 'package-lock.json'));
        copyTree(path.join(packageRoot, 'payload', 'patches'), path.join(temporary, 'patches'));

        npmCi(temporary);

        // The patches teach vue-eslint-parser and eslint-plugin-vue the Twig syntax of
        // Administration templates. They fit the locked versions exactly.
        run(
            process.execPath,
            [path.join(temporary, 'node_modules', 'patch-package', 'index.js'), '--patch-dir', 'patches'],
            {
                cwd: temporary,
                quiet: true,
            },
        );
    });
}

module.exports = { buildInfo, ensureTools };
