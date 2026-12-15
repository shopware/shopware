/**
 * @sw-package framework
 *
 * Finds the core component a script overrides or extends, so a codemod can flag generic member names
 * like `isLoading` only where they belong to the deprecated component.
 *
 * The target comes from, in this order:
 * 1. `Component.override('<name>', {...})` or `Component.extend('<new>', '<name>', {...})` in the same file,
 *    also via `Shopware.Component` or a name destructured from it;
 * 2. for `export default {...}`, the calls in a script above that register the file lazily, as in
 *    `Component.override('sw-order-list', () => import('./…'))`, see `registering-calls.js`. Each of them makes
 *    the options an override of its target; a lazy `Component.register` makes the file a component of the
 *    extension;
 * 3. the folder name, when it is a core component name (`extension/sw-order-list/index.js`), which covers a
 *    registration through a function of the extension such as `componentOverride(...)`.
 * Without any of them, the target is unknown and rules only check names that are unique in the core.
 * `findOwnComponents` lists the components the file registers itself, whose members belong to the extension.
 */

const path = require('path');
const { parse } = require('@typescript-eslint/parser');
const { contains, walk, readComponentCall } = require('./component-tags');
const { lazyOwner } = require('./registering-calls');

const CORE_COMPONENT_NAME = /^sw-[a-z0-9-]+$/;
const cache = new WeakMap();
const ownCache = new WeakMap();

/**
 * The options object of a component definition, also inside `wrapComponentConfig({...})`, `defineComponent({...})`
 * and TypeScript casts.
 */
function unwrapOptions(node) {
    if (!node) {
        return null;
    }

    if (node.type === 'ObjectExpression') {
        return node;
    }

    if (['TSAsExpression', 'TSSatisfiesExpression', 'TSTypeAssertion'].includes(node.type)) {
        return unwrapOptions(node.expression);
    }

    if (node.type === 'CallExpression' && node.arguments.length === 1) {
        return unwrapOptions(node.arguments[0]);
    }

    return null;
}

function exportDefaultOptions(ast) {
    const declaration = ast.body.find((statement) => statement.type === 'ExportDefaultDeclaration');

    return declaration ? unwrapOptions(declaration.declaration) : null;
}

/**
 * The components that the `export default` of a file overrides or extends: those of the calls that register the
 * file, otherwise the folder name when it is a core component name.
 */
function exportTargets(filename) {
    const owner = lazyOwner(filename);

    if (owner) {
        return owner.targets;
    }

    const folder = path.basename(path.dirname(filename));

    return CORE_COMPONENT_NAME.test(folder) ? [folder] : [];
}

/**
 * Every override or extension of a component in the script `ast` of `filename`, also of a script that is not linted.
 */
function overridesIn(ast, filename) {
    if (cache.has(ast)) {
        return cache.get(ast);
    }

    const overrides = [];

    walk(ast, (node) => {
        if (node.type !== 'CallExpression') {
            return;
        }

        const call = readComponentCall(node);

        if (call && call.target && (call.method === 'override' || call.method === 'extend')) {
            overrides.push({ target: call.target, options: unwrapOptions(call.options), node });
        }
    });

    if (overrides.length === 0) {
        const options = exportDefaultOptions(ast);

        (options ? exportTargets(filename) : []).forEach((target) => {
            overrides.push({ target, options, node: options });
        });
    }

    cache.set(ast, overrides);

    return overrides;
}

/**
 * Every override or extension of a component in the linted file.
 */
function findOverrides(context) {
    return overridesIn(context.sourceCode.ast, context.physicalFilename ?? context.filename ?? '');
}

/**
 * Every override or extension of a component in a script that is not linted, given as `readScripts()` reads it,
 * none when it cannot be parsed.
 */
function overridesInScript({ file, source }) {
    let ast;

    try {
        ast = parse(source, { ecmaVersion: 'latest', sourceType: 'module', range: true, loc: true, filePath: file });
    } catch {
        return [];
    }

    return overridesIn(ast, file);
}

/**
 * The options objects of the components the linted file defines itself: `Component.register('<name>', {...})`, and
 * `export default {...}` in a file that neither overrides nor extends a component and whose folder is no core
 * component name (`module/acme-blog/page/acme-blog-detail/index.js`).
 */
function findOwnComponents(context) {
    const ast = context.sourceCode.ast;

    if (ownCache.has(ast)) {
        return ownCache.get(ast);
    }

    const components = [];

    walk(ast, (node) => {
        const call = node.type === 'CallExpression' ? readComponentCall(node) : null;
        const options = call?.method === 'register' ? unwrapOptions(call.options) : null;

        if (options) {
            components.push(options);
        }
    });

    // In a core component folder, findOverrides already counts `export default` as the override.
    const exported = findOverrides(context).length === 0 ? exportDefaultOptions(ast) : null;

    if (exported) {
        components.push(exported);
    }

    ownCache.set(ast, components);

    return components;
}

/**
 * The options objects of the overrides in the linted file, each with the components it overrides: one for an
 * override in the file, all for options that several calls register.
 */
function overriddenOptions(context) {
    const byOptions = new Map();

    findOverrides(context)
        .filter(({ options }) => options)
        .forEach(({ target, options }) => byOptions.set(options, [...(byOptions.get(options) ?? []), target]));

    return [...byOptions].map(([options, targets]) => ({ options, targets }));
}

/**
 * The components whose override contains `node`.
 */
function targetsAt(context, node) {
    return findOverrides(context)
        .filter(({ options }) => options && contains(options, node))
        .map(({ target }) => target);
}

/**
 * Every component the linted file overrides or extends.
 */
function fileTargets(context) {
    return [...new Set(findOverrides(context).map(({ target }) => target))];
}

module.exports = {
    CORE_COMPONENT_NAME,
    unwrapOptions,
    findOverrides,
    overriddenOptions,
    overridesInScript,
    findOwnComponents,
    targetsAt,
    fileTargets,
};
