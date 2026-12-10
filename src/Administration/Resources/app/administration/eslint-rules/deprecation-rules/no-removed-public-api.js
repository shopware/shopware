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

const { PRIVATE_PREFIX, loadLookupData, lookUp } = require('./public-api/lookup-data');
const { definePluginUses } = require('./public-api/plugin-uses');

/** `v6.8.0`, `6.8` and `v6.8` all name the major `6.8`. */
function majorOf(version) {
    return version.replace(/^v/, '').split('.').slice(0, 2).join('.');
}

/**
 * The elements a use names. A block of a template whose component is unknown counts when every core component that
 * has the name agrees that the major changes it.
 */
function namedEntries(use, data) {
    const found = lookUp(use, data).filter(({ element }) => element !== undefined);

    if (use.kind !== 'block' || use.units.length > 0) {
        return found;
    }

    return found.some(({ element }) => element.inTarget.length === 0) ? [] : found.slice(0, 1);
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
                namedEntries(use, data).flatMap((entry) =>
                    entry.element.inTarget
                        .filter((change) => appliesTo(change, use))
                        .map((change) => messageOf(entry, change, use, target)),
                ),
            );

            messages.forEach((message) => context.report({ loc: use.loc, message }));
        });
    },
};
