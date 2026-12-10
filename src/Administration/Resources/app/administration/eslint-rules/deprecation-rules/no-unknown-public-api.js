/**
 * @sw-package framework
 *
 * Warns about a use of the installed Administration that it does not have: a block an override template overrides,
 * a name passed to `$super`, and a snippet key in a namespace of the core that the extension does not define
 * itself. It hints at the override of a private component and at a private member of a public one. The names come from the public API data that
 * `admin:setup-extension-tooling` writes, see `public-api/lookup-data.js`; a name of any flag state counts. Without
 * that file the rule reports nothing.
 *
 * A name the core lacks can come from another plugin, so a component the data does not know is never judged, and
 * the findings are warnings.
 */

const { PRIVATE_PREFIX, loadLookupData, lookUp } = require('./public-api/lookup-data');
const { definesSnippetKey } = require('./public-api/plugin-snippets');
const { definePluginUses } = require('./public-api/plugin-uses');

const SNIPPET_KEY = /^[\w-]+(?:\.[\w-]+)+$/;

const namespacesByData = new WeakMap();

/** The first segments of the snippet keys of the core. */
function snippetNamespaces(data) {
    if (!namespacesByData.has(data)) {
        namespacesByData.set(data, new Set(Object.keys(data.shared.snippet).map((key) => key.split('.')[0])));
    }

    return namespacesByData.get(data);
}

/** Every component the use can mean is one of the core, and none has the name. */
function isUnknown(entries) {
    return entries.length > 0 && entries.every(({ unit, element }) => unit !== undefined && element === undefined);
}

function componentsOf(entries) {
    return entries.map(({ component }) => component).join(' or ');
}

const FINDINGS = {
    literal(use, entries, data, file) {
        const inCoreNamespace = SNIPPET_KEY.test(use.name) && snippetNamespaces(data).has(use.name.split('.')[0]);

        return inCoreNamespace && entries.length === 0 && !definesSnippetKey(file.name, use.name)
            ? [`Snippet key ${use.name} not found in the Administration.`]
            : [];
    },
    component(use, [{ isPrivate }], data, file) {
        if (!isPrivate || file.privateComponents.has(use.name)) {
            return [];
        }

        file.privateComponents.add(use.name);

        return [`${PRIVATE_PREFIX}Component ${use.name} is private.`];
    },
    block(use, entries) {
        return !use.nested && isUnknown(entries) ? [`Block ${use.name} not found in ${componentsOf(entries)}.`] : [];
    },
    member(use, entries) {
        if (use.via === 'super' && isUnknown(entries)) {
            return [`$super('${use.name}'): ${use.name} not found in ${componentsOf(entries)}.`];
        }

        return entries
            .filter(({ unit, element }) => element?.isPrivate && !unit.isPrivate)
            .map(({ subject }) => `${PRIVATE_PREFIX}${subject} is private.`);
    },
};

module.exports = {
    meta: {
        type: 'problem',
        docs: {
            description: 'Warns about uses of the Administration that the installed version does not have or keeps private.',
        },
        schema: [
            {
                type: 'object',
                properties: { dataFile: { type: 'string' } },
                additionalProperties: false,
            },
        ],
    },
    create(context) {
        const data = loadLookupData(context);

        if (data === null) {
            return {};
        }

        const file = { name: context.physicalFilename ?? context.filename, privateComponents: new Set() };

        return definePluginUses(context, (use) => {
            FINDINGS[use.kind](use, lookUp(use, data), data, file).forEach((message) =>
                context.report({ loc: use.loc, message }),
            );
        });
    },
};
