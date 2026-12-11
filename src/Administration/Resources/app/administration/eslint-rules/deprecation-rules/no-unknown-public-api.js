/**
 * @sw-package framework
 *
 * Warns about a use of the installed Administration that it does not have: a block an override template overrides,
 * a name passed to `$super`, and a snippet key in a namespace of the core that the extension does not define
 * itself. It hints at the override of a private component and at a private member of a public one, unless the
 * option `privateHints` is `false`. The names come from the public API data that `admin:setup-extension-tooling`
 * writes, see `public-api/lookup-data.js`; a name of any flag state counts. Without that file the rule reports
 * nothing.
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
function isMissingEverywhere({ found, missingIn, unknownIn }) {
    return found.length === 0 && unknownIn.length === 0 && missingIn.length > 0;
}

/**
 * Whether no block of the template is in the component. The runtime then keeps the template of the component as it
 * is, for an override and for an extension alike.
 */
function isTemplateWithoutEffect(use, data, file) {
    file.withoutEffect ??= use.templateBlocks.every((name) => isMissingEverywhere(lookUp({ ...use, name }, data)));

    return file.withoutEffect;
}

function blockNotFound(use, lookup, data, file) {
    const components = lookup.missingIn.join(' or ');
    const notFound = `Block ${use.name} not found in ${components}.`;

    return isTemplateWithoutEffect(use, data, file)
        ? `${notFound} None of the blocks of this template is in ${components}, so the whole template has no effect.`
        : notFound;
}

const NOT_FOUND = {
    literal(use, { found }, data, file) {
        const inCoreNamespace = SNIPPET_KEY.test(use.name) && snippetNamespaces(data).has(use.name.split('.')[0]);

        return inCoreNamespace && found.length === 0 && !definesSnippetKey(file.name, use.name)
            ? [`Snippet key ${use.name} not found in the Administration.`]
            : [];
    },
    block(use, lookup, data, file) {
        return !use.nested && isMissingEverywhere(lookup) ? [blockNotFound(use, lookup, data, file)] : [];
    },
    member(use, lookup) {
        return use.via === 'super' && isMissingEverywhere(lookup)
            ? [`$super('${use.name}'): ${use.name} not found in ${lookup.missingIn.join(' or ')}.`]
            : [];
    },
};

const PRIVATE_HINTS = {
    component(use, { found }, data, file) {
        if (!found[0]?.isPrivate || file.privateComponents.has(use.name)) {
            return [];
        }

        file.privateComponents.add(use.name);

        return [`${PRIVATE_PREFIX}${found[0].subject} is private.`];
    },
    member(use, { found }) {
        return found
            .filter(({ isPrivate, inPrivateUnit }) => isPrivate && !inPrivateUnit)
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
                properties: { dataFile: { type: 'string' }, privateHints: { type: 'boolean' } },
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
        const tables = context.options[0]?.privateHints === false ? [NOT_FOUND] : [NOT_FOUND, PRIVATE_HINTS];

        return definePluginUses(context, (use) => {
            const lookup = lookUp(use, data);

            tables
                .flatMap((table) => table[use.kind]?.(use, lookup, data, file) ?? [])
                .forEach((message) => context.report({ loc: use.loc, message }));
        });
    },
};
