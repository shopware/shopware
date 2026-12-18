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

// The baseline the first config of this process chose. The workers read one variable, so every config must agree.
let hasChosenBaseline = false;
let chosenBaselinePath;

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
 * whose update run rewrites it, for the failures that point to it. Throws when another config of the same process,
 * for example in `projects`, chose another baseline, since the workers can check against only one.
 *
 * @private
 * @param {string | undefined} baselinePath
 * @param {string | undefined} updateCommand Given with a `baselinePath`.
 * @returns {void}
 * @example
 * useExtensionDeprecationBaseline(baselinePath, 'composer admin:test-extensions -- --only=<extension>');
 */
function useExtensionDeprecationBaseline(baselinePath, updateCommand) {
    if (hasChosenBaseline && baselinePath !== chosenBaselinePath) {
        throw new Error(
            'shopwareAdminJest() built configs with different deprecation baselines in one process: ' +
                `${chosenBaselinePath ?? "the Administration's own"} and ${baselinePath ?? "the Administration's own"}. ` +
                'Their Jest workers can check against only one, so run each config on its own instead of in `projects`.',
        );
    }

    hasChosenBaseline = true;
    chosenBaselinePath = baselinePath;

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
 * extensionDeprecationUpdateCommand(); // 'composer admin:test-extensions -- --only=<extension> --target=6.8'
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
