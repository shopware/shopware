/**
 * @sw-package framework
 *
 * Reads the public API data that `admin:setup-extension-tooling` writes to
 * `var/admin-extension-tooling/public-api.json` of the shop. Without the file the rules that use it report nothing,
 * so an editor in a project without a setup run stays quiet.
 */

const fs = require('fs');
const path = require('path');

const DATA_FILE = path.join('var', 'admin-extension-tooling', 'public-api.json');

const parsed = new Map();

function findAbove(directory) {
    for (let current = directory; ; current = path.dirname(current)) {
        const candidate = path.join(current, DATA_FILE);

        if (fs.existsSync(candidate)) {
            return candidate;
        }

        if (path.dirname(current) === current) {
            return null;
        }
    }
}

/**
 * The data file of the shop the linted file belongs to: the rule option `dataFile`, otherwise the first one in the
 * folders above the linted file, otherwise above the working directory of ESLint.
 */
function dataFileOf(context) {
    const [{ dataFile } = {}] = context.options;

    if (dataFile !== undefined) {
        return dataFile;
    }

    const filename = context.physicalFilename ?? context.filename ?? '';

    return findAbove(path.dirname(path.resolve(filename))) ?? findAbove(path.resolve(context.cwd ?? process.cwd()));
}

/**
 * The parsed data file, read again once it changed, or `null` without one.
 */
function loadLookupData(context) {
    const file = dataFileOf(context);
    let stat;

    try {
        stat = file === null ? null : fs.statSync(file);
    } catch {
        stat = null;
    }

    if (stat === null) {
        return null;
    }

    const known = parsed.get(file);

    if (known?.mtimeMs === stat.mtimeMs) {
        return known.data;
    }

    let data;

    try {
        data = JSON.parse(fs.readFileSync(file, 'utf8'));
    } catch {
        data = null;
    }

    parsed.set(file, { mtimeMs: stat.mtimeMs, data });

    return data;
}

module.exports = {
    loadLookupData,
};
