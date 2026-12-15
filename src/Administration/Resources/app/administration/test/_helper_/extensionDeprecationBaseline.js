/**
 * @sw-package framework
 * @private
 *
 * Where an extension keeps its own deprecation baseline, and how its Jest workers find it. Plain CommonJS, so
 * `extension-tooling/jest.mjs` and the workers read the same names.
 */
const { existsSync } = require('node:fs');
const { join, resolve } = require('node:path');
const { isBaselineUpdateRun } = require('./isBaselineUpdateRun');

// The file name of an extension's deprecation baseline, beside its Jest config in the config's `rootDir`.
const EXTENSION_DEPRECATION_BASELINE_FILE = '.shopware-admin-deprecation-baseline.json';

// The workers inherit it from the process that builds the Jest config.
const PATH_VARIABLE = 'SHOPWARE_ADMIN_EXTENSION_DEPRECATION_BASELINE';

/**
 * The deprecation baseline of the extension whose specs run from `rootDir`: its file when it exists, or where an
 * update run creates it. Undefined for an extension without one, and for the Administration itself, which keeps
 * `src/core/deprecation-baseline.json`.
 *
 * @private
 * @param {string} rootDir
 * @param {string} administrationRoot
 * @returns {string | undefined}
 * @example
 * findExtensionDeprecationBaseline('/shop/custom/plugins/MyPlugin/src/Resources/app/administration', adminRoot);
 * // '/shop/custom/plugins/MyPlugin/src/Resources/app/administration/.shopware-admin-deprecation-baseline.json'
 */
function findExtensionDeprecationBaseline(rootDir, administrationRoot) {
    if (resolve(rootDir) === resolve(administrationRoot)) {
        return undefined;
    }

    const baselinePath = join(resolve(rootDir), EXTENSION_DEPRECATION_BASELINE_FILE);

    return existsSync(baselinePath) || isBaselineUpdateRun() ? baselinePath : undefined;
}

/**
 * Tells the Jest workers started afterwards which extension baseline applies, or that none does.
 *
 * @private
 * @param {string | undefined} baselinePath
 * @returns {void}
 * @example
 * useExtensionDeprecationBaseline(findExtensionDeprecationBaseline(rootDir, administrationRoot));
 */
function useExtensionDeprecationBaseline(baselinePath) {
    if (baselinePath) {
        process.env[PATH_VARIABLE] = baselinePath;
    } else {
        delete process.env[PATH_VARIABLE];
    }
}

/**
 * The extension baseline of this Jest run, undefined in the Administration's own run and in the run of an
 * extension without one.
 *
 * @private
 * @returns {string | undefined}
 * @example
 * extensionDeprecationBaselinePath(); // '/shop/custom/plugins/MyPlugin/…/.shopware-admin-deprecation-baseline.json'
 */
function extensionDeprecationBaselinePath() {
    return process.env[PATH_VARIABLE] || undefined;
}

module.exports = {
    findExtensionDeprecationBaseline,
    useExtensionDeprecationBaseline,
    extensionDeprecationBaselinePath,
};
