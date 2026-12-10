/**
 * @sw-package framework
 *
 * Reads the public API data that `admin:setup-extension-tooling` writes to
 * `var/admin-extension-tooling/public-api.json` of the shop, and looks the uses of `plugin-uses.js` up in it.
 * Without the file the rules that use it report nothing, so an editor in a project without a setup run stays quiet.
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

const SHARED_KINDS = {
    snippet: 'Snippet key',
    position: 'Position identifier',
    dataset: 'Data set',
};

function ownEntries(record, key) {
    return record !== undefined && Object.hasOwn(record, key) ? record[key] : undefined;
}

function componentOf(data, name) {
    return ownEntries(data.units, `component:${name}`);
}

function capitalized(text) {
    return `${text.charAt(0).toUpperCase()}${text.slice(1)}`;
}

function elementsOf(use, unit) {
    const kinds = use.kind === 'block' ? ['block'] : use.memberKinds;
    const matches = (element) => (kinds ? kinds.includes(element.kind) : element.kind !== 'block');

    return (ownEntries(unit?.elements, use.name) ?? []).filter(matches);
}

/** Every component that has the block, for a block of a template whose component is unknown. */
function componentsWithBlock(use, data) {
    return Object.keys(data.units)
        .filter((id) => id.startsWith('component:'))
        .map((id) => id.slice('component:'.length))
        .filter((name) => elementsOf(use, componentOf(data, name)).length > 0);
}

function foundEntry(subject, record, inPrivateUnit) {
    return { subject, changes: record.inTarget, isPrivate: inPrivateUnit || record.isPrivate, inPrivateUnit };
}

function sharedLookup(use, data) {
    const entries = Object.entries(SHARED_KINDS).flatMap(([kind, label]) => {
        const element = ownEntries(data.shared[kind], use.name);

        return element ? [foundEntry(`${label} ${use.name}`, element, false)] : [];
    });

    return { found: entries, missingIn: [], unknownIn: [], byName: false };
}

function componentLookup(use, data) {
    const unit = componentOf(data, use.name);

    return unit
        ? { found: [foundEntry(`Component ${use.name}`, unit, unit.isPrivate)], missingIn: [], unknownIn: [], byName: false }
        : { found: [], missingIn: [], unknownIn: [use.name], byName: false };
}

function elementLookup(use, data) {
    const byName = use.kind === 'block' && use.units.length === 0;
    const result = { found: [], missingIn: [], unknownIn: [], byName };

    (byName ? componentsWithBlock(use, data) : use.units).forEach((component) => {
        const unit = componentOf(data, component);
        const elements = elementsOf(use, unit);

        if (unit === undefined) {
            result.unknownIn.push(component);
        } else if (elements.length === 0) {
            result.missingIn.push(component);
        }

        elements.forEach((element) =>
            result.found.push(foundEntry(`${capitalized(element.kind)} ${use.name} of ${component}`, element, unit.isPrivate)),
        );
    });

    return result;
}

const LOOKUPS = { literal: sharedLookup, component: componentLookup, member: elementLookup, block: elementLookup };

/**
 * What a use names in the data, in any flag state:
 * - `found`: per element, or per unit for an override, `{ subject, changes, isPrivate, inPrivateUnit }` with what
 *   the next major does to it
 * - `missingIn`: the components of the data that lack the name
 * - `unknownIn`: the components the data does not have
 * - `byName`: whether the components come from the name of a block, because the template names none
 */
function lookUp(use, data) {
    return LOOKUPS[use.kind](use, data);
}

module.exports = {
    PRIVATE_PREFIX: 'Private API, no compatibility promise: ',
    loadLookupData,
    lookUp,
};
