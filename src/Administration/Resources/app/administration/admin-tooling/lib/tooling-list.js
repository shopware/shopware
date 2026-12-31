/**
 * @sw-package framework
 *
 * Reads the list of what the upgrade tooling consists of (extension-tooling/upgrade-tooling.json in the
 * Administration) and turns it into what git and npm need: the paths to check out and the packages to install.
 */

const { ADMINISTRATION_PATH, TOOLING_LIST_PATH, UPGRADE_SCRIPT } = require('./layout');
const { ToolingSetupError } = require('./errors');

/**
 * @typedef {{
 *   paths: { imported: string[], readByPath: string[], excluded: string[] },
 *   packages: { imported: string[], notImported: string[] },
 * }} ToolingList
 */

const SECTIONS = {
    paths: ['imported', 'readByPath', 'excluded'],
    packages: ['imported', 'notImported'],
};

/**
 * @param {string} group
 * @param {string} key
 * @param {unknown} entries
 * @returns {string | null} What is wrong with the entries, null when they are fine.
 */
function invalidEntries(group, key, entries) {
    // A line break would turn one entry into two patterns of the sparse checkout.
    const isName = (entry) => typeof entry === 'string' && entry.trim() !== '' && !/[\r\n]/.test(entry);

    if (!Array.isArray(entries) || !entries.every(isName)) {
        return `"${group}.${key}" is not a list of names`;
    }

    // A path of the list selects files inside the Administration and nothing else.
    const outside =
        group === 'paths' && key !== 'excluded'
            ? entries.find((entry) => /^[/\\]|^[a-z]:/i.test(entry) || entry.split(/[/\\]/).includes('..'))
            : undefined;

    return outside === undefined ? null : `"${group}.${key}" names a path outside the Administration: ${outside}`;
}

/**
 * @param {string} json The content of the list file.
 * @returns {ToolingList}
 */
function parseToolingList(json) {
    let list;

    try {
        list = JSON.parse(json);
    } catch (error) {
        throw new ToolingSetupError(`${TOOLING_LIST_PATH} of the Administration is not valid JSON: ${error.message}`);
    }

    for (const [group, keys] of Object.entries(SECTIONS)) {
        for (const key of keys) {
            const problem = invalidEntries(group, key, list?.[group]?.[key]);

            if (problem) {
                throw new ToolingSetupError(
                    `${TOOLING_LIST_PATH} of the Administration has another format than this package reads: ` +
                        `${problem}. Update this package.`,
                );
            }
        }
    }

    return list;
}

/**
 * The paths of the list as patterns of a git sparse checkout, which have the syntax of .gitignore.
 * The exclusions come last: the last pattern that matches a file decides.
 *
 * @param {ToolingList} list
 * @returns {string[]}
 */
function sparsePatterns(list) {
    const anchored = (entry) => `/${ADMINISTRATION_PATH}/${entry}`.replace(/[*?[\]\\]/g, '\\$&');

    return [
        ...[...list.paths.readByPath, ...list.paths.imported].map(anchored),
        ...list.paths.excluded.map((pattern) => `!${pattern}`),
    ];
}

/**
 * An override may point at a direct dependency with `$name`. npm rejects the reference once that dependency is gone.
 *
 * @param {Record<string, unknown> | undefined} overrides
 * @param {Record<string, string>} dependencies
 * @returns {Record<string, unknown>}
 */
function pickOverrides(overrides, dependencies) {
    return Object.fromEntries(
        Object.entries(overrides ?? {}).filter(
            ([, value]) => typeof value !== 'string' || !value.startsWith('$') || value.slice(1) in dependencies,
        ),
    );
}

/**
 * The package.json the tooling runs with: the upgrade script, and of the dependencies of the Administration
 * only the listed ones, at the versions the Administration pins.
 *
 * @param {ToolingList} list
 * @param {{
 *   scripts?: Record<string, string>,
 *   dependencies?: Record<string, string>,
 *   devDependencies?: Record<string, string>,
 *   overrides?: Record<string, unknown>,
 * }} upstream The package.json of the Administration.
 * @returns {{
 *   name: string,
 *   private: true,
 *   scripts: Record<string, string>,
 *   dependencies: Record<string, string>,
 *   overrides: Record<string, unknown>,
 * }}
 */
function runtimeManifest(list, upstream) {
    const script = upstream.scripts?.[UPGRADE_SCRIPT];

    if (!script) {
        throw new ToolingSetupError(`The Administration has no npm script "${UPGRADE_SCRIPT}". Update this package.`);
    }

    const declared = { ...upstream.devDependencies, ...upstream.dependencies };
    const names = [...new Set([...list.packages.imported, ...list.packages.notImported])].sort();
    const unknown = names.filter((name) => !(name in declared));

    if (unknown.length > 0) {
        throw new ToolingSetupError(
            `${TOOLING_LIST_PATH} names packages the Administration does not depend on: ${unknown.join(', ')}.`,
        );
    }

    const dependencies = Object.fromEntries(names.map((name) => [name, declared[name]]));

    return {
        name: 'shopware-admin-tooling-runtime',
        private: true,
        scripts: { [UPGRADE_SCRIPT]: script },
        dependencies,
        overrides: pickOverrides(upstream.overrides, dependencies),
    };
}

module.exports = { parseToolingList, sparsePatterns, runtimeManifest };
