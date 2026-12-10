/**
 * @sw-package framework
 *
 * Warns about a use of the Administration that the next major removes or changes: an override of a component, a
 * member it declares or reads, a block it overrides, and a string that names a snippet key, a position identifier
 * or a data set. What the major does to a name comes from the public API data that
 * `admin:setup-extension-tooling` writes, see `public-api/lookup-data.js`. Without that file the rule reports
 * nothing, and so it does when the option `target` names another major than the data. `check --target` switches it
 * on through the preset.
 */

const { loadLookupData } = require('./public-api/lookup-data');
const { definePluginUses } = require('./public-api/plugin-uses');

const SHARED_KINDS = {
    snippet: 'Snippet key',
    position: 'Position identifier',
    dataset: 'Data set',
};

const PRIVATE_PREFIX = 'Private API, no compatibility promise: ';

/** `v6.8.0`, `6.8` and `v6.8` all name the major `6.8`. */
function majorOf(version) {
    return version.replace(/^v/, '').split('.').slice(0, 2).join('.');
}

function capitalized(text) {
    return `${text.charAt(0).toUpperCase()}${text.slice(1)}`;
}

function ownEntries(record, key) {
    return record !== undefined && Object.hasOwn(record, key) ? record[key] : undefined;
}

function componentOf(data, name) {
    return ownEntries(data.units, `component:${name}`);
}

/**
 * What the use names in the data, as `{ subject, isPrivate, inTarget }` per element. A block of a template whose
 * component is unknown counts when every core component that has the name agrees that the major changes it.
 */
function lookedUp(use, data) {
    if (use.kind === 'literal') {
        return Object.entries(SHARED_KINDS).flatMap(([kind, label]) => {
            const element = ownEntries(data.shared[kind], use.name);

            return element ? [{ subject: `${label} ${use.name}`, isPrivate: element.isPrivate, inTarget: element.inTarget }] : [];
        });
    }

    if (use.kind === 'component') {
        const unit = componentOf(data, use.name);

        return unit ? [{ subject: `Component ${use.name}`, isPrivate: unit.isPrivate, inTarget: unit.inTarget }] : [];
    }

    const kinds = use.kind === 'block' ? ['block'] : use.memberKinds;
    const matches = (element) => (kinds ? kinds.includes(element.kind) : element.kind !== 'block');
    const units =
        use.kind === 'block' && use.units.length === 0
            ? Object.keys(data.units)
                  .filter((id) => id.startsWith('component:'))
                  .map((id) => id.slice('component:'.length))
            : use.units;
    const found = units.flatMap((name) => {
        const unit = componentOf(data, name);

        return (ownEntries(unit?.elements, use.name) ?? []).filter(matches).map((element) => ({
            subject: `${capitalized(element.kind)} ${use.name} of ${name}`,
            isPrivate: unit.isPrivate || element.isPrivate,
            inTarget: element.existsNow ? element.inTarget : [],
        }));
    });

    if (use.units.length === 0 && found.some(({ inTarget }) => inTarget.length === 0)) {
        return [];
    }

    return use.units.length === 0 ? found.slice(0, 1) : found;
}

/** A change about one identifier, such as a scope variable of a block, only applies to a use that names it. */
function appliesTo(change, use) {
    return (
        change.mentions === undefined ||
        new RegExp(`(?<![\\w$])${change.mentions.replace(/\$/g, '\\$')}(?![\\w$])`).test(use.content ?? '')
    );
}

function messageOf(entry, change, use, target) {
    const keepsOwn =
        use.via === 'declared' && use.callsSuper === false
            ? ` The override declares its own ${use.name} and keeps working, but the core no longer calls it.`
            : '';
    const where = change.at === undefined ? target : `${target}, see the Administration at ${change.at}`;

    return `${entry.isPrivate ? PRIVATE_PREFIX : ''}${entry.subject}: ${change.text}${keepsOwn} (${where})`;
}

module.exports = {
    meta: {
        type: 'problem',
        docs: {
            description: 'Warns about uses of the Administration that the next major removes or changes.',
        },
        schema: [
            {
                type: 'object',
                properties: { dataFile: { type: 'string' }, target: { type: 'string' } },
                additionalProperties: false,
            },
        ],
    },
    create(context) {
        const data = loadLookupData(context);
        const target = data && majorOf(data.majorVersion);
        const [{ target: wanted } = {}] = context.options;

        if (target === null || (wanted !== undefined && majorOf(wanted) !== target)) {
            return {};
        }

        return definePluginUses(context, (use) => {
            const messages = new Set(
                lookedUp(use, data).flatMap((entry) =>
                    entry.inTarget
                        .filter((change) => appliesTo(change, use))
                        .map((change) => messageOf(entry, change, use, target)),
                ),
            );

            messages.forEach((message) => context.report({ loc: use.loc, message }));
        });
    },
};
