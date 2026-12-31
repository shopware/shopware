/**
 * @sw-package framework
 *
 * Reads how an extension uses Vuex, for the `vuex-migration` codemod. A spot is one use of `Shopware.State` (also
 * through `const { State } = Shopware` or `const State = Shopware.State`), `this.$store`,
 * `Shopware.Application.getContainer('factory').state` or a `mapVuex*` helper call. Every spot names the module it
 * reaches, or `module: null` when the code does not name it with a literal.
 *
 * Kinds: `get`, `getter`, `commit`, `dispatch`, `register`, `unregister`, `map`, and `unsupported` with the reason
 * the codemod cannot rewrite it. A spot that starts at the store also has its `root`: `Shopware.State`, the alias or
 * `this.$store`. A `map` spot has its `helper` and the `entries` it maps. The index and the rule both read spots with this file, so they always agree.
 */

const { stringValue } = require('./component-tags');
const { propertyName } = require('./member-usage');
const { memberPath, isFactoryContainer } = require('./global-calls');
const { withoutTypeCast } = require('./scripts');

const MAP_HELPERS = [
    'mapVuexState',
    'mapVuexGetters',
    'mapVuexMutations',
    'mapVuexActions',
];
const TEMPLATE_STORE = /(?<![\w$.])\$store\b/g;

const isObjectOf = (parent, node) => parent?.type === 'MemberExpression' && parent.object === node;
const isCalleeOf = (parent, node) => parent?.type === 'CallExpression' && parent.callee === node;

/** `swFlowDelay/setShowWarningModal` → `{ module: 'swFlowDelay', name: 'setShowWarningModal' }`, else `null`. */
function splitPath(path) {
    const index = typeof path === 'string' ? path.lastIndexOf('/') : -1;

    return index > 0 && index < path.length - 1 ? { module: path.slice(0, index), name: path.slice(index + 1) } : null;
}

/** Whether `node` is the name a declaration binds, not a reference. */
function isBindingName(node) {
    const parent = node.parent;

    switch (parent?.type) {
        case 'VariableDeclarator':
            return parent.id === node;
        case 'Property':
            return parent.parent?.type === 'ObjectPattern' || (parent.key === node && !parent.computed && !parent.shorthand);
        case 'MemberExpression':
            return parent.property === node && !parent.computed;
        case 'ImportSpecifier':
        case 'ImportDefaultSpecifier':
        case 'ImportNamespaceSpecifier':
        case 'FunctionDeclaration':
        case 'FunctionExpression':
        case 'ArrowFunctionExpression':
        case 'MethodDefinition':
        case 'PropertyDefinition':
        case 'TSPropertySignature':
        case 'TSQualifiedName':
        case 'TSTypeReference':
        case 'ClassDeclaration':
            return true;
        default:
            return false;
    }
}

/**
 * Whether `node` reaches the Vuex store itself: `Shopware.State`, an alias of it, `this.$store` or the `state` of
 * the factory container.
 */
function isVuexRoot(node, aliases) {
    if (node.type === 'Identifier') {
        return aliases.get(node.name) === 'Shopware.State' && !isBindingName(node);
    }

    if (node.type !== 'MemberExpression') {
        return false;
    }

    const path = memberPath(node, aliases);

    if (path === 'Shopware.State' || path === 'this.$store') {
        return true;
    }

    return propertyName(node) === 'state' && isFactoryContainer(node.object);
}

/** Whether `node` only binds an alias: the `Shopware.State` of `const State = Shopware.State`. */
function isAliasDeclaration(node) {
    return node.parent?.type === 'VariableDeclarator' && node.parent.init === node && node.parent.id.type === 'Identifier';
}

const unsupported = (node, module, reason) => ({ kind: 'unsupported', module, node, reason });

/** A `commit` or `dispatch` call: `State.commit('m/x', payload)`. */
function readCall(kind, call) {
    const path = splitPath(stringValue(call.arguments[0]));

    if (!path) {
        return unsupported(
            call,
            null,
            `${kind}() does not name its module and ${kind === 'commit' ? 'mutation' : 'action'} with a literal`,
        );
    }

    if (call.arguments.length > 2) {
        return unsupported(call, path.module, `${kind}() passes options`);
    }

    if (call.arguments.some((argument) => argument.type === 'SpreadElement')) {
        return unsupported(call, path.module, `${kind}() spreads its arguments`);
    }

    return { kind, module: path.module, name: path.name, node: call };
}

/** A `registerModule` or `unregisterModule` call. */
function readRegistration(kind, call) {
    const module = stringValue(call.arguments[0]);

    if (module === null) {
        return unsupported(
            call,
            null,
            `${kind === 'register' ? 'registerModule' : 'unregisterModule'}() does not name its module with a literal`,
        );
    }

    if (kind === 'unregister') {
        return { kind, module, node: call };
    }

    if (call.arguments.length !== 2) {
        return unsupported(call, module, 'registerModule() passes options such as preserveState');
    }

    if (call.parent?.type !== 'ExpressionStatement') {
        return unsupported(call, module, 'the result of registerModule() is used');
    }

    return { kind, module, node: call, definition: call.arguments[1] };
}

/** `State.get('m').key`, also as `$store.state.m.key`. */
function readGet(module, node) {
    const member = node.parent;

    if (!isObjectOf(member, node)) {
        return unsupported(node, module, 'code reads the whole module state instead of one property');
    }

    if (member.optional || member.computed) {
        return unsupported(
            node,
            module,
            member.optional
                ? 'code reads the module with optional chaining'
                : 'code reads a computed property of the module state',
        );
    }

    return { kind: 'get', module, node, member };
}

/**
 * The spot that starts at a Vuex root, see the kinds above.
 */
function classifyRoot(root) {
    const access = root.parent;

    if (!isObjectOf(access, root) || access.optional) {
        return unsupported(root, null, 'the Vuex store is passed on or destructured, so the codemod cannot follow it');
    }

    const key = propertyName(access);
    const call = isCalleeOf(access.parent, access) ? access.parent : null;

    switch (key) {
        case 'get': {
            const module = call ? stringValue(call.arguments[0]) : null;

            return module === null
                ? unsupported(access, null, 'get() does not name its module with a literal')
                : readGet(module, call);
        }
        case 'state': {
            const module = isObjectOf(access.parent, access) && !access.parent.computed ? propertyName(access.parent) : null;

            return module === null
                ? unsupported(access, null, 'code reads the Vuex state without naming the module')
                : readGet(module, access.parent);
        }
        case 'getters': {
            const path = isObjectOf(access.parent, access) ? splitPath(propertyName(access.parent)) : null;

            if (!path) {
                return unsupported(
                    access,
                    null,
                    'code reads the Vuex getters without naming the module and getter with a literal',
                );
            }

            return access.parent.optional
                ? unsupported(access.parent, path.module, 'code reads a getter with optional chaining')
                : { kind: 'getter', module: path.module, name: path.name, node: access.parent };
        }
        case 'commit':
        case 'dispatch':
            return call ? readCall(key, call) : unsupported(access, null, `${key} is passed on instead of called`);
        case 'registerModule':
            return call
                ? readRegistration('register', call)
                : unsupported(access, null, 'registerModule is passed on instead of called');
        case 'unregisterModule':
            return call
                ? readRegistration('unregister', call)
                : unsupported(access, null, 'unregisterModule is passed on instead of called');
        case 'hasModule':
            return unsupported(
                call ?? access,
                call ? stringValue(call.arguments[0]) : null,
                'hasModule() has no Pinia counterpart',
            );
        default:
            return unsupported(
                access,
                null,
                `${key ? `${key}()` : 'this access'} reaches the whole Vuex store, so the codemod cannot tell which modules it touches`,
            );
    }
}

/** The name of a `mapVuex*` helper that `call` calls, or `null`. */
function mapHelperName(call) {
    const callee = call.callee;
    const name = callee.type === 'Identifier' ? callee.name : propertyName(callee);

    return MAP_HELPERS.includes(name) ? name : null;
}

/**
 * The declarators `const { … } = Shopware.Component.getComponentHelper()` of an AST, where the `mapVuex*` helpers come
 * from.
 */
function componentHelperDeclarators(ast) {
    const found = [];

    walkWithParents(ast, (node) => {
        const init = node.type === 'VariableDeclarator' ? withoutTypeCast(node.init) : null;
        const callee = init?.type === 'CallExpression' ? init.callee : null;
        const name = callee?.type === 'Identifier' ? callee.name : callee && propertyName(callee);

        if (node.id?.type === 'ObjectPattern' && name === 'getComponentHelper') {
            found.push(node);
        }
    });

    return found;
}

/** The local names the declarators bind to the properties of the component helper. */
function componentHelperNames(declarators) {
    return new Set(
        declarators.flatMap((declarator) =>
            declarator.id.properties
                .filter((property) => property.type === 'Property' && property.value.type === 'Identifier')
                .map((property) => property.value.name),
        ),
    );
}

/**
 * The entries a `mapVuex*` call maps, as `{ target, fn }`: `target` is the member of the module, or `null` for a
 * function `fn`. `null` when the codemod cannot read them.
 */
function mapEntries(argument, helper) {
    if (argument?.type === 'ArrayExpression') {
        const targets = argument.elements.map((element) => stringValue(element));

        return targets.includes(null) ? null : targets.map((target) => ({ target, fn: null }));
    }

    if (argument?.type !== 'ObjectExpression') {
        return null;
    }

    const entries = argument.properties.map((property) => {
        const value = property.type === 'Property' && !property.computed ? withoutTypeCast(property.value) : null;
        const target = value ? stringValue(value) : null;

        if (target !== null) {
            return { target, fn: null };
        }

        const isFunction = ['FunctionExpression', 'ArrowFunctionExpression'].includes(value?.type);

        return isFunction && helper === 'mapVuexState' ? { target: null, fn: value } : null;
    });

    return entries.includes(null) ? null : entries;
}

/** A `mapVuexState('m', …)` call. `helperNames` are the names the component helper binds in the file. */
function classifyMapHelper(call, helper, helperNames) {
    const module = stringValue(call.arguments[0]);

    if (module === null) {
        return unsupported(call, null, `${helper}() does not name its module with a literal`);
    }

    if (call.callee.type === 'Identifier' && !helperNames.has(helper)) {
        return unsupported(call, module, `${helper}() does not come from Shopware.Component.getComponentHelper()`);
    }

    const entries = call.arguments.length === 2 ? mapEntries(call.arguments[1], helper) : null;

    if (!entries) {
        return unsupported(call, module, `${helper}() maps something other than a list or an object of names`);
    }

    return { kind: 'map', helper, module, node: call, entries };
}

/**
 * Visits every node of an AST below `root` and sets its `parent`, which a parser alone does not do.
 */
function walkWithParents(root, visit) {
    const stack = [root];

    while (stack.length > 0) {
        const node = stack.pop();

        visit(node);

        for (const key of Object.keys(node)) {
            if (key === 'parent' || key === 'tokens' || key === 'comments' || key === 'templateBody') {
                continue;
            }

            const children = Array.isArray(node[key]) ? node[key] : [node[key]];

            for (let index = children.length - 1; index >= 0; index -= 1) {
                const child = children[index];

                if (child && typeof child.type === 'string') {
                    child.parent = node;
                    stack.push(child);
                }
            }
        }
    }
}

/**
 * Every Vuex spot of a script AST. `aliases` comes from `shopwareAliases()`.
 */
function scriptSpots(ast, aliases) {
    const spots = [];
    const helperNames = componentHelperNames(componentHelperDeclarators(ast));

    walkWithParents(ast, (node) => {
        if (node.type === 'CallExpression') {
            const helper = mapHelperName(node);

            if (helper) {
                spots.push(classifyMapHelper(node, helper, helperNames));
            }

            return;
        }

        if (
            (node.type === 'Identifier' || node.type === 'MemberExpression') &&
            isVuexRoot(node, aliases) &&
            !isAliasDeclaration(node)
        ) {
            spots.push({ ...classifyRoot(node), root: node });
        }
    });

    return spots;
}

/** The template part of a file, with its `<script>` blocks blanked out so offsets stay those of the file. */
function templateText(text) {
    return text.replace(/<script\b[\s\S]*?<\/script\b[^>]*>/gi, (script) => script.replace(/[^\n]/g, ' '));
}

/**
 * The `$store` uses in template text, as `{ index, length, module }`. `module` is the module that
 * `$store.state.<m>`, `$store.getters['<m>/…']`, `$store.commit('<m>/…')` or `$store.dispatch('<m>/…')` names, otherwise
 * `null`.
 */
function templateStoreUses(text) {
    return [...text.matchAll(TEMPLATE_STORE)].map((match) => {
        const rest = text.slice(match.index);
        const [, stateModule] = /^\$store\s*\.\s*state\s*\.\s*([\w$]+)/.exec(rest) ?? [];
        const [, pathModule] =
            /^\$store\s*\.\s*(?:getters\s*\[|(?:commit|dispatch)\s*\()\s*['"`]([\w$-]+)\//.exec(rest) ?? [];

        return { index: match.index, length: '$store'.length, module: stateModule ?? pathModule ?? null };
    });
}

module.exports = {
    componentHelperDeclarators,
    scriptSpots,
    templateText,
    templateStoreUses,
    walkWithParents,
};
