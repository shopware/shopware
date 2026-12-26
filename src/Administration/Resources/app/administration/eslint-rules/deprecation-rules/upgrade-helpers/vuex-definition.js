/**
 * @sw-package framework
 *
 * Reads a Vuex module definition (`{ namespaced: true, state, mutations, actions, getters }`) for the
 * `vuex-migration` codemod: the names it declares and every part that keeps it from becoming a Pinia store that
 * behaves the same. The checks only accept what the codemod can rewrite one to one:
 *
 * - `namespaced: true`, and no other option than `state`, `mutations`, `actions` and `getters`;
 * - mutations `(state, payload)` that neither use `this` nor return a value;
 * - actions `({ commit, dispatch, state, getters }, payload)` that call `commit` and `dispatch` with the literal
 *   name of a member of the same module and read `getters.<name>`;
 * - getters `(state)` that read neither other getters nor the root state;
 * - names that are unique across state, mutations, actions and getters, because Pinia puts them on one object.
 */

const { stringValue } = require('./component-tags');
const { propertyName } = require('./member-usage');
const { withoutTypeCast } = require('./scripts');

const OPTIONS = [
    'namespaced',
    'state',
    'mutations',
    'actions',
    'getters',
];
const CONTEXT_KEYS = [
    'commit',
    'dispatch',
    'state',
    'getters',
];
const FUNCTION_TYPES = ['FunctionExpression', 'ArrowFunctionExpression'];
const NESTED_SCOPES = ['FunctionExpression', 'FunctionDeclaration', 'ArrowFunctionExpression'];
const KIND_LABEL = { mutations: 'mutation', actions: 'action', getters: 'getter' };

/** The function of an object member: `x() {}`, `x: function () {}` or `x: () => {}`, also behind a type cast. */
function memberFunction(property) {
    const value = property.type === 'Property' ? withoutTypeCast(property.value) : null;

    return FUNCTION_TYPES.includes(value?.type) ? value : null;
}

/**
 * Walks the nodes of `fn`'s own body. `visit(node, nested)` gets `nested: true` inside a nested function that has
 * its own `this` (a `function`, not an arrow).
 */
function walkBody(fn, visit) {
    const stack = [{ node: fn.body, nested: false }];

    while (stack.length > 0) {
        const { node, nested } = stack.pop();

        visit(node, nested);

        const ownsThis = node !== fn.body && (node.type === 'FunctionExpression' || node.type === 'FunctionDeclaration');

        for (const key of Object.keys(node)) {
            if (key === 'parent') {
                continue;
            }

            const children = Array.isArray(node[key]) ? node[key] : [node[key]];

            for (const child of children) {
                if (child && typeof child.type === 'string') {
                    stack.push({ node: child, nested: nested || ownsThis });
                }
            }
        }
    }
}

/** The names a nested scope of `fn` declares, as a set: parameters, variables, functions and catch parameters. */
function declaredInside(fn) {
    const names = new Set();
    const addPattern = (pattern) => {
        if (!pattern) {
            return;
        }

        switch (pattern.type) {
            case 'Identifier':
                names.add(pattern.name);
                break;
            case 'ObjectPattern':
                pattern.properties.forEach((property) =>
                    addPattern(property.type === 'RestElement' ? property.argument : property.value),
                );
                break;
            case 'ArrayPattern':
                pattern.elements.forEach(addPattern);
                break;
            case 'RestElement':
                addPattern(pattern.argument);
                break;
            case 'AssignmentPattern':
                addPattern(pattern.left);
                break;
            default:
                break;
        }
    };

    walkBody(fn, (node) => {
        if (NESTED_SCOPES.includes(node.type)) {
            node.params.forEach(addPattern);
            addPattern(node.id);
        } else if (node.type === 'VariableDeclarator') {
            addPattern(node.id);
        } else if (node.type === 'CatchClause') {
            addPattern(node.param);
        } else if (node.type === 'ClassDeclaration') {
            addPattern(node.id);
        }
    });

    return names;
}

/** Whether `node` is an identifier that reads a variable, not a property name, a type or a declaration. */
function isReference(node) {
    const parent = node.parent;

    if (node.type !== 'Identifier' || !parent) {
        return false;
    }

    switch (parent.type) {
        case 'MemberExpression':
            return parent.object === node || parent.computed;
        case 'Property':
            return (
                parent.parent?.type !== 'ObjectPattern' &&
                (parent.value === node || (parent.computed && parent.key === node))
            );
        case 'VariableDeclarator':
            return parent.init === node;
        case 'AssignmentPattern':
            return parent.right === node;
        case 'FunctionExpression':
        case 'FunctionDeclaration':
        case 'ArrowFunctionExpression':
            return parent.body === node;
        case 'MethodDefinition':
        case 'PropertyDefinition':
            return parent.value === node || (parent.computed && parent.key === node);
        default:
            return !/^TS|Pattern$|^(?:RestElement|CatchClause|LabeledStatement|BreakStatement|ContinueStatement|Import\w*Specifier|ClassDeclaration)$/.test(
                parent.type,
            );
    }
}

/**
 * How `fn` uses the variable `name` its parameter binds: `{ references, nestedReference, shadowed }`.
 * `nestedReference` is a reference inside a nested `function`, where `this` is another object.
 */
function usesOf(fn, name) {
    const references = [];
    let nestedReference = false;

    walkBody(fn, (node, nested) => {
        if (node.type === 'Identifier' && node.name === name && isReference(node)) {
            references.push(node);
            nestedReference ||= nested;
        }
    });

    return { references, nestedReference, shadowed: declaredInside(fn).has(name) };
}

/** Whether `fn` uses `this` outside its nested `function`s. */
function usesThis(fn) {
    let found = false;

    walkBody(fn, (node, nested) => {
        found ||= node.type === 'ThisExpression' && !nested;
    });

    return found;
}

/** Whether `fn` returns a value from its own body. An arrow with an expression body counts as a statement. */
function returnsValue(fn) {
    if (fn.body.type !== 'BlockStatement') {
        return false;
    }

    let found = false;

    walkBody(fn, (node, nested) => {
        found ||= node.type === 'ReturnStatement' && node.argument !== null && !nested && !insideArrow(node, fn);
    });

    return found;
}

/** Whether `node` sits inside an arrow function nested in `fn`. */
function insideArrow(node, fn) {
    for (let current = node.parent; current && current !== fn; current = current.parent) {
        if (current.type === 'ArrowFunctionExpression') {
            return true;
        }
    }

    return false;
}

/** The keys of an object literal, or `null` when one of them is computed or spread. */
function literalKeys(object) {
    const keys = [];

    for (const property of object.properties) {
        const key = property.type === 'Property' && !property.computed ? propertyName(property) : null;

        if (key === null) {
            return null;
        }

        keys.push(key);
    }

    return keys;
}

/** The object a state function returns: `() => ({…})` or a body whose last statement is `return {…}`. */
function returnedObject(fn) {
    if (fn.body.type !== 'BlockStatement') {
        const body = withoutTypeCast(fn.body);

        return body.type === 'ObjectExpression' ? body : null;
    }

    const last = fn.body.body[fn.body.body.length - 1];
    const returned = last?.type === 'ReturnStatement' && last.argument ? withoutTypeCast(last.argument) : null;

    return returned?.type === 'ObjectExpression' ? returned : null;
}

/**
 * The state of a definition: `{ kind: 'function'|'object'|'none', keys, node }`, `keys` is `null` when they cannot be
 * read.
 */
function readState(property) {
    if (!property) {
        return { kind: 'none', keys: [], node: null };
    }

    const fn = memberFunction(property);

    if (fn) {
        const object = returnedObject(fn);

        return { kind: 'function', keys: object && literalKeys(object), node: fn };
    }

    const value = withoutTypeCast(property.value);

    if (value.type === 'ObjectExpression') {
        return { kind: 'object', keys: literalKeys(value), node: value };
    }

    return { kind: 'other', keys: null, node: value };
}

/**
 * Reads a module definition. Returns `{ state, members: { mutations, actions, getters }, problems }`. Each member
 * list holds `{ name, property, fn }`, each problem `{ node, reason }`.
 */
function readDefinition(definition) {
    const problems = [];
    const problem = (node, reason) => problems.push({ node, reason });
    const options = new Map();

    for (const property of definition.properties) {
        const key = property.type === 'Property' && !property.computed ? propertyName(property) : null;

        if (key === null) {
            problem(property, 'its definition spreads or computes an option');
        } else if (!OPTIONS.includes(key)) {
            problem(property, `its definition uses ${key}`);
        } else {
            options.set(key, property);
        }
    }

    const namespaced = options.get('namespaced');

    if (!namespaced || withoutTypeCast(namespaced.value).value !== true) {
        problem(namespaced ?? definition, 'it is not namespaced: true');
    }

    const state = readState(options.get('state'));

    if (state.kind === 'other') {
        problem(state.node, 'its state is neither a function nor an object literal');
    } else if (state.keys === null) {
        problem(state.node, 'the codemod cannot read the keys of its state');
    }

    const members = {};

    for (const kind of ['mutations', 'actions', 'getters']) {
        members[kind] = [];

        const property = options.get(kind);

        if (!property) {
            continue;
        }

        const object = withoutTypeCast(property.value);

        if (object.type !== 'ObjectExpression') {
            problem(property, `its ${kind} are not written inline`);
            continue;
        }

        for (const member of object.properties) {
            const name = member.type === 'Property' && !member.computed ? propertyName(member) : null;
            const fn = name === null ? null : memberFunction(member);

            if (!fn) {
                problem(member, `one of its ${kind} is not a plain function`);
            } else {
                members[kind].push({ name, property: member, fn });
            }
        }
    }

    checkNames(state, members, problem);
    members.mutations.forEach((mutation) => checkMutation(mutation, problem));
    members.actions.forEach((action) => checkAction(action, members, problem));
    members.getters.forEach((getter) => checkGetter(getter, problem));

    return { state, members, problems };
}

/** Pinia puts state, getters and actions on one object, and mutations become actions. */
function checkNames(state, members, problem) {
    const seen = new Map((state.keys ?? []).map((key) => [key, 'state key']));

    for (const kind of ['mutations', 'actions', 'getters']) {
        for (const { name, property } of members[kind]) {
            const label = KIND_LABEL[kind];

            if (seen.has(name)) {
                problem(property, `its ${label} ${name} has the name of a ${seen.get(name)}`);
            } else {
                seen.set(name, label);
            }
        }
    }

    for (const [name, label] of seen) {
        if (name.startsWith('$')) {
            problem(state.node, `its ${label} ${name} starts with $, which Pinia reserves`);
        }
    }
}

function checkCommon({ name, fn }, label, problem) {
    if (fn.generator) {
        problem(fn, `its ${label} ${name} is a generator`);
    }

    if (label !== 'getter' && fn.params.length > 2) {
        problem(fn, `its ${label} ${name} takes more than one payload parameter`);
    }

    if (usesThis(fn)) {
        problem(fn, `its ${label} ${name} uses this`);
    }
}

/** A parameter that becomes `this`: it must be a plain name, not shadowed and not read inside a nested `function`. */
function checkThisParameter({ name, fn }, label, parameter, problem) {
    const uses = usesOf(fn, parameter);

    if (uses.shadowed) {
        problem(fn, `its ${label} ${name} declares ${parameter} again inside`);
    } else if (uses.nestedReference) {
        problem(fn, `its ${label} ${name} reads ${parameter} inside a nested function`);
    }

    return uses;
}

function checkMutation(mutation, problem) {
    const { name, fn } = mutation;
    const state = fn.params[0];

    checkCommon(mutation, 'mutation', problem);

    if (returnsValue(fn)) {
        problem(fn, `its mutation ${name} returns a value`);
    }

    if (state && state.type !== 'Identifier') {
        problem(state, `its mutation ${name} destructures the state`);
    } else if (state) {
        checkThisParameter(mutation, 'mutation', state.name, problem);
    }
}

/** `commit('x', v)` and `dispatch('y', v)` inside an action, by the members they must name. */
function checkContextCall(action, uses, kind, targets, problem) {
    const label = kind === 'commit' ? 'mutation' : 'action';

    for (const reference of uses.references) {
        const call = reference.parent;
        const target = call?.type === 'CallExpression' && call.callee === reference ? stringValue(call.arguments[0]) : null;

        if (target === null) {
            problem(reference, `its action ${action.name} uses ${kind} other than with the literal name of a ${label}`);
        } else if (call.arguments.length > 2 || call.arguments.some((argument) => argument.type === 'SpreadElement')) {
            problem(call, `its action ${action.name} passes options to ${kind}`);
        } else if (!targets.includes(target)) {
            problem(call, `its action ${action.name} calls ${kind}('${target}'), which is no ${label} of the module`);
        }
    }
}

function checkAction(action, members, problem) {
    const { name, fn } = action;
    const context = fn.params[0];

    checkCommon(action, 'action', problem);

    if (!context) {
        return;
    }

    if (context.type === 'Identifier') {
        if (usesOf(fn, context.name).references.length > 0) {
            problem(context, `its action ${name} uses its context object instead of destructuring it`);
        }

        return;
    }

    if (context.type !== 'ObjectPattern') {
        problem(context, `its action ${name} reads its context in a form the codemod does not know`);

        return;
    }

    for (const property of context.properties) {
        const key = property.type === 'Property' && !property.computed ? propertyName(property) : null;

        if (!CONTEXT_KEYS.includes(key)) {
            problem(property, `its action ${name} uses ${key ?? 'a rest element of its context'}`);
            continue;
        }

        if (property.value.type !== 'Identifier' || property.value.name !== key) {
            problem(property, `its action ${name} renames or defaults ${key}`);
            continue;
        }

        const uses = checkThisParameter(action, 'action', key, problem);

        if (key === 'commit') {
            checkContextCall(
                action,
                uses,
                'commit',
                members.mutations.map((member) => member.name),
                problem,
            );
        } else if (key === 'dispatch') {
            checkContextCall(
                action,
                uses,
                'dispatch',
                members.actions.map((member) => member.name),
                problem,
            );
        } else if (key === 'getters') {
            const getters = members.getters.map((member) => member.name);

            for (const reference of uses.references) {
                const member = reference.parent;
                const getter =
                    member?.type === 'MemberExpression' && member.object === reference ? propertyName(member) : null;

                if (!getters.includes(getter)) {
                    problem(reference, `its action ${name} reads getters other than as getters.<name> of the module`);
                }
            }
        }
    }
}

function checkGetter(getter, problem) {
    const { name, fn } = getter;

    checkCommon(getter, 'getter', problem);

    if (fn.params.length > 2) {
        problem(fn.params[2], `its getter ${name} reads the root state`);
    }

    const other = fn.params[1];

    if (other && (other.type !== 'Identifier' || usesOf(fn, other.name).references.length > 0)) {
        problem(other, `its getter ${name} reads other getters`);
    }
}

module.exports = {
    readDefinition,
    usesOf,
};
