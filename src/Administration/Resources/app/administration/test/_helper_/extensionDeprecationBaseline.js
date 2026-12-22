/**
 * @sw-package framework
 * @private
 *
 * Where an extension keeps its own deprecation baseline, and how its Jest workers find it. Plain CommonJS, so
 * `extension-tooling/jest.mjs` and the workers read the same names.
 */
const { join, resolve } = require('node:path');

// The file name of an extension's deprecation baseline, beside its Jest config in the config's `rootDir`.
const EXTENSION_DEPRECATION_BASELINE_FILE = '.shopware-admin-deprecation-baseline.json';

// The workers inherit both from the process that builds the Jest config.
const PATH_VARIABLE = 'SHOPWARE_ADMIN_EXTENSION_DEPRECATION_BASELINE';
const UPDATE_COMMAND_VARIABLE = 'SHOPWARE_ADMIN_EXTENSION_DEPRECATION_UPDATE_COMMAND';

/**
 * The deprecation baseline of the extension whose specs run from `rootDir`, also before an update run creates its
 * file: until then it lists nothing. Undefined for the Administration itself, which keeps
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

    return join(resolve(rootDir), EXTENSION_DEPRECATION_BASELINE_FILE);
}

/**
 * Tells the Jest workers started afterwards which extension baseline applies, or that none does, and the command
 * whose update run rewrites it, for the failures that point to it. The config built last in the process wins, as
 * when a config imports the bridge, whose default export builds the bridge folder's config, and passes its own
 * `rootDir`.
 *
 * @private
 * @param {string | undefined} baselinePath
 * @param {string | undefined} updateCommand Given with a `baselinePath`.
 * @returns {void}
 * @example
 * useExtensionDeprecationBaseline(baselinePath, 'composer admin:test-extensions -- --only=MyPlugin'); // platform checkout
 * useExtensionDeprecationBaseline(baselinePath, 'bin/console administration:test-extensions -- --only=MyPlugin'); // Composer install
 */
function useExtensionDeprecationBaseline(baselinePath, updateCommand) {
    if (baselinePath) {
        process.env[PATH_VARIABLE] = baselinePath;
        process.env[UPDATE_COMMAND_VARIABLE] = updateCommand;
    } else {
        delete process.env[PATH_VARIABLE];
        delete process.env[UPDATE_COMMAND_VARIABLE];
    }
}

/**
 * The extension baseline of this Jest run, undefined in the Administration's own run and in the run of an
 * extension that does not use `extension-tooling/jest.mjs`.
 *
 * @private
 * @returns {string | undefined}
 * @example
 * extensionDeprecationBaselinePath(); // '/shop/custom/plugins/MyPlugin/…/.shopware-admin-deprecation-baseline.json'
 */
function extensionDeprecationBaselinePath() {
    return process.env[PATH_VARIABLE] || undefined;
}

/**
 * The command whose update run rewrites the markings of this run in the extension's baseline, undefined where
 * `extensionDeprecationBaselinePath()` is.
 *
 * @private
 * @returns {string | undefined}
 * @example
 * extensionDeprecationUpdateCommand(); // 'composer admin:test-extensions -- --only=MyPlugin --target=6.8' (platform checkout)
 * extensionDeprecationUpdateCommand(); // 'bin/console administration:test-extensions -- --only=MyPlugin --target=6.8' (Composer install)
 */
function extensionDeprecationUpdateCommand() {
    return process.env[UPDATE_COMMAND_VARIABLE] || undefined;
}

module.exports = {
    findExtensionDeprecationBaseline,
    useExtensionDeprecationBaseline,
    extensionDeprecationBaselinePath,
    extensionDeprecationUpdateCommand,
};
