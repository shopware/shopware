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

/** The components a use can mean: its units, or for a block of a template without known component every one that has the block. */
function componentsOf(use, data) {
    if (use.kind !== 'block' || use.units.length > 0) {
        return use.units;
    }

    return Object.keys(data.units)
        .filter((id) => id.startsWith('component:'))
        .map((id) => id.slice('component:'.length))
        .filter((name) => elementsOf(use, componentOf(data, name)).length > 0);
}

/**
 * What a use names in the data, as entries `{ subject, component, unit, element, isPrivate }`. A string gives one
 * entry per shared kind that has it, an override one for its component with the unit as `element`, a member or
 * block one per element of each component it can mean. A component without such an element gives one entry without
 * `element`, and one the data does not know one without `unit` either. Elements of every flag state count.
 */
function lookUp(use, data) {
    if (use.kind === 'literal') {
        return Object.entries(SHARED_KINDS).flatMap(([kind, label]) => {
            const element = ownEntries(data.shared[kind], use.name);

            return element ? [{ subject: `${label} ${use.name}`, kind, element, isPrivate: element.isPrivate }] : [];
        });
    }

    if (use.kind === 'component') {
        const unit = componentOf(data, use.name);

        return [{ subject: `Component ${use.name}`, component: use.name, unit, element: unit, isPrivate: unit?.isPrivate === true }];
    }

    return componentsOf(use, data).flatMap((component) => {
        const unit = componentOf(data, component);
        const elements = elementsOf(use, unit);

        if (elements.length === 0) {
            return [{ subject: `${capitalized(use.kind)} ${use.name} of ${component}`, component, unit, isPrivate: unit?.isPrivate === true }];
        }

        return elements.map((element) => ({
            subject: `${capitalized(element.kind)} ${use.name} of ${component}`,
            component,
            unit,
            element,
            isPrivate: unit.isPrivate || element.isPrivate,
        }));
    });
}

module.exports = {
    PRIVATE_PREFIX: 'Private API, no compatibility promise: ',
    loadLookupData,
    lookUp,
};
