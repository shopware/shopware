/**
 * @sw-package framework
 *
 * Shopware versions as the caller gives them ("6.7.5.0") and as the codemods are grouped ("6.7").
 * A group holds the codemods that prepare for one Shopware version, named by its first two parts.
 */

const VERSION = /^v?(\d+(?:\.\d+){1,3})(?:[-+][\w.]+)?$/;

/**
 * @typedef {{ version: string, parts: number[], target: string }} ShopwareVersion
 *   `version` has no prefix and no suffix, `target` is the codemod group it belongs to.
 */

/**
 * @param {string} input
 * @returns {ShopwareVersion | null} null when the input is not a Shopware version.
 */
function parseVersion(input) {
    const match = VERSION.exec(input.trim());

    if (!match) {
        return null;
    }

    const parts = match[1].split('.').map(Number);

    return { version: match[1], parts, target: `${parts[0]}.${parts[1]}` };
}

/**
 * Compares part by part. A missing part counts as 0, so 6.7 equals 6.7.0.0.
 *
 * @param {ShopwareVersion} left
 * @param {ShopwareVersion} right
 * @returns {number}
 */
function compareVersions(left, right) {
    for (let index = 0; index < 4; index += 1) {
        const difference = (left.parts[index] ?? 0) - (right.parts[index] ?? 0);

        if (difference !== 0) {
            return difference;
        }
    }

    return 0;
}

/**
 * @param {string} left
 * @param {string} right
 * @returns {number}
 */
function compareTargets(left, right) {
    const [leftMajor, leftMinor] = left.split('.').map(Number);
    const [rightMajor, rightMinor] = right.split('.').map(Number);

    return leftMajor - rightMajor || leftMinor - rightMinor;
}

/**
 * The newest codemod group that is not newer than the version.
 * The upgrade script only takes a group it has codemods for, so 6.9 becomes 6.8 when no codemod prepares for 6.9.
 *
 * @param {ShopwareVersion} version
 * @param {string[]} targets
 * @returns {string | null} null when every group is newer than the version.
 */
function pickTarget(version, targets) {
    const candidates = targets.filter((target) => compareTargets(target, version.target) <= 0).sort(compareTargets);

    return candidates.at(-1) ?? null;
}

module.exports = { parseVersion, compareVersions, pickTarget };
