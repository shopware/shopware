/**
 * @sw-package framework
 *
 * The rewrites of the `vuex-migration` codemod, as edits `{ range, text }` on the linted file. Each edit touches
 * only the part of the code that changes, so the edits of one file never overlap and code inside a rewritten call
 * keeps its own edits:
 *
 * - `State.get('m').key` → `Shopware.Store.get('m').key`, `State.getters['m/g']` → `Shopware.Store.get('m').g`;
 * - `State.commit('m/x', v)` and `State.dispatch('m/x', v)` → `Shopware.Store.get('m').x(v)`;
 * - `State.registerModule('m', def)` → `Shopware.Store.register({ id: 'm', ...def })`, preceded by
 *   `Shopware.Store.unregister('m')` where it may run more than once and nothing unregisters the module: Vuex
 *   replaced a module on every registration, Pinia returns the store it already has;
 * - `State.unregisterModule('m')` → `Shopware.Store.unregister('m')`;
 * - `mapVuexState('m', keys)` → `mapState(() => Shopware.Store.get('m'), keys)`, see `mapEdits()`;
 * - the definition becomes the options of a Pinia store, see `definitionEdits()`.
 */

const { stringValue } = require('./component-tags');
const { lineStartIndex, indentationAt } = require('./todo-comment');
const { propertyName } = require('./member-usage');
const { withoutTypeCast } = require('./scripts');

const INDENT = '    ';
const PINIA_HELPERS = {
    mapVuexState: 'mapState',
    mapVuexGetters: 'mapState',
    mapVuexMutations: 'mapActions',
    mapVuexActions: 'mapActions',
};
const FUNCTION_TYPES = ['FunctionExpression', 'FunctionDeclaration', 'ArrowFunctionExpression'];

const edit = (range, text) => ({ range, text });

/** `'acmeFlow'` in the quotes the code used for the module id. */
function quoted(id, literal) {
    const quote = literal?.type === 'Literal' && typeof literal.raw === 'string' ? literal.raw[0] : "'";

    return `${quote}${id}${quote}`;
}

/** Whether `node` sits inside a function, where a registration may run more than once. */
function insideFunction(node) {
    for (let current = node.parent; current; current = current.parent) {
        if (FUNCTION_TYPES.includes(current.type)) {
            return true;
        }
    }

    return false;
}

/** Applies `edits` to the part of `text` that starts at `offset`. */
function applyEdits(text, offset, edits) {
    let result = text;

    [...edits]
        .sort((a, b) => b.range[0] - a.range[0])
        .forEach(({ range, text: replacement }) => {
            result = result.slice(0, range[0] - offset) + replacement + result.slice(range[1] - offset);
        });

    return result;
}

/** `Shopware.Store.get('m').name(` for the call `call`, so its arguments after the first keep their own edits. */
function callEdits(call, prefix) {
    const payload = call.arguments[1];

    return payload ? [edit([call.range[0], payload.range[0]], `${prefix}(`)] : [edit(call.range, `${prefix}()`)];
}

/**
 * The edits that move one spot of a module to Pinia. `module.unregistered` says whether any code unregisters the
 * module.
 */
function spotEdits(spot, module, sourceCode) {
    const id = quoted(spot.module, spot.node.arguments?.[0]);
    const store = `Shopware.Store.get(${id})`;

    switch (spot.kind) {
        case 'get':
            return [edit(spot.node.range, store)];
        case 'getter':
            return [edit(spot.node.range, `${store}.${spot.name}`)];
        case 'commit':
        case 'dispatch':
            return callEdits(spot.node, `${store}.${spot.name}`);
        case 'unregister':
            return [edit(spot.node.range, `Shopware.Store.unregister(${id})`)];
        case 'register':
            return registerEdits(spot, module, sourceCode, id);
        case 'map':
            return mapEdits(spot, sourceCode, id);
        default:
            return [];
    }
}

function registerEdits(spot, module, sourceCode, id) {
    const call = spot.node;
    const definition = withoutTypeCast(spot.definition);
    const edits = [];

    if (!module.unregistered && insideFunction(call)) {
        const statement = call.parent;
        const lineStart = lineStartIndex(sourceCode.text, call.range[0]);
        const indentation = indentationAt(sourceCode.text, lineStart);
        const ownLine =
            ['BlockStatement', 'Program', 'SwitchCase'].includes(statement.parent?.type) &&
            lineStart + indentation.length === call.range[0];

        edits.push(
            ownLine
                ? edit(
                      [lineStart, lineStart],
                      `${indentation}// Vuex started this module fresh on every registration.\n${indentation}Shopware.Store.unregister(${id});\n`,
                  )
                : edit([call.range[0], call.range[0]], `Shopware.Store.unregister(${id}), `),
        );
    }

    if (definition.type === 'ObjectExpression') {
        const multiline = definition.loc.start.line !== definition.loc.end.line;
        const indentation = `${indentationAt(sourceCode.text, lineStartIndex(sourceCode.text, definition.range[0]))}${INDENT}`;

        edits.push(edit([call.range[0], spot.definition.range[0]], 'Shopware.Store.register('));
        edits.push(
            edit(
                [definition.range[0] + 1, definition.range[0] + 1],
                multiline ? `\n${indentation}id: ${id},` : ` id: ${id},`,
            ),
        );

        return edits;
    }

    edits.push(edit([call.range[0], spot.definition.range[0]], `Shopware.Store.register({ id: ${id}, ...`));
    edits.push(edit([spot.definition.range[1], call.range[1]], ' })'));

    return edits;
}

/**
 * `mapVuexState('m', keys)` and `mapVuexGetters('m', keys)` → `mapState(() => Shopware.Store.get('m'), keys)`,
 * `mapVuexMutations` and `mapVuexActions` → `mapActions`. Type arguments go, the Pinia helpers infer them.
 */
function mapEdits(spot, sourceCode, id) {
    const call = spot.node;
    const callee = call.callee;
    const helper = PINIA_HELPERS[spot.helper];
    const name = callee.type === 'Identifier' ? helper : `${sourceCode.getText(callee.object)}.${helper}`;

    return [edit([call.range[0], call.arguments[1].range[0]], `${name}(() => Shopware.Store.get(${id}), `)];
}

/**
 * The edits on `const { … } = Shopware.Component.getComponentHelper()`: it gains the Pinia helpers that `rewritten`,
 * the callees of the rewritten `mapVuex*` calls, now name, and loses each `mapVuex*` helper nothing else uses.
 */
function componentHelperEdits(sourceCode, declarators, rewritten) {
    if (rewritten.size === 0) {
        return [];
    }

    const bound = new Set(
        declarators.flatMap((declarator) => declarator.id.properties.map((property) => property.value?.name)),
    );

    return declarators.flatMap((declarator) => {
        const pattern = declarator.id;
        const reads = (property) =>
            sourceCode
                .getDeclaredVariables(declarator)
                .find((variable) => variable.name === property.value.name)
                ?.references.filter((reference) => !reference.init) ?? [];
        const helpers = pattern.properties.filter(
            (property) =>
                property.type === 'Property' &&
                property.value.type === 'Identifier' &&
                PINIA_HELPERS[propertyName(property)] !== undefined,
        );
        const removed = helpers.filter((property) => {
            const references = reads(property);

            return references.length > 0 && references.every((reference) => rewritten.has(reference.identifier));
        });
        const added = [
            ...new Set(
                helpers
                    .filter((property) => reads(property).some((reference) => rewritten.has(reference.identifier)))
                    .map((property) => PINIA_HELPERS[propertyName(property)]),
            ),
        ].filter((name) => !bound.has(name));

        if (removed.length === 0 && added.length === 0) {
            return [];
        }

        added.forEach((name) => bound.add(name));

        const kept = pattern.properties
            .filter((property) => !removed.includes(property))
            .map((property) => sourceCode.getText(property));
        const items = [...kept, ...added];
        const multiline = pattern.loc.start.line !== pattern.loc.end.line;
        const indentation = indentationAt(sourceCode.text, lineStartIndex(sourceCode.text, pattern.range[0]));
        const text = multiline
            ? `{\n${items.map((item) => `${indentation}${INDENT}${item},`).join('\n')}\n${indentation}}`
            : `{ ${items.join(', ')} }`;
        const end = pattern.typeAnnotation ? pattern.typeAnnotation.range[0] : pattern.range[1];

        return [edit([pattern.range[0], end], text)];
    });
}

/**
 * The edit that removes a property, a list item or a statement, with its comma, and its line when it has one of its
 * own. A blank line that would then open a block or follow another blank line goes too.
 */
function removeProperty(sourceCode, property) {
    const text = sourceCode.text;
    const after = sourceCode.getTokenAfter(property);
    const end = after?.value === ',' ? after.range[1] : property.range[1];
    const lineStart = lineStartIndex(text, property.range[0]);
    const ownLine = text.slice(lineStart, property.range[0]).trim() === '' && /^[ \t]*(?:\n|$)/.test(text.slice(end));

    if (!ownLine) {
        if (after?.value === ',') {
            const next = sourceCode.getTokenAfter(after, { includeComments: true });

            return edit([property.range[0], next ? next.range[0] : end], '');
        }

        const before = sourceCode.getTokenBefore(property);

        return before?.value === ',' ? edit([before.range[0], property.range[1]], '') : edit(property.range, '');
    }

    const lineEnd = text.indexOf('\n', end);
    let removeStart = lineStart;
    let removeEnd = lineEnd === -1 ? text.length : lineEnd + 1;
    const above = text.slice(0, lineStart);
    const blankAbove = /\n[ \t]*\n$/.test(above);

    if ((above.trim() === '' || above.trimEnd().endsWith('{') || blankAbove) && /^[ \t]*\n/.test(text.slice(removeEnd))) {
        removeEnd = text.indexOf('\n', removeEnd) + 1;
    } else if (blankAbove && /^[ \t]*[}\]]/.test(text.slice(removeEnd))) {
        removeStart = lineStartIndex(text, lineStart - 1);
    }

    return edit([removeStart, removeEnd], '');
}

/**
 * The edits that remove the aliases `const { State } = Shopware` and `const State = Shopware.State` once every use
 * of them is rewritten. `rewritten` holds the roots of the rewritten spots.
 */
function aliasEdits(sourceCode, aliases, rewritten) {
    const edits = [];
    const unused = (declarator, name) => {
        const variable = sourceCode.getDeclaredVariables(declarator).find((candidate) => candidate.name === name);
        const reads = variable?.references.filter((reference) => !reference.init) ?? [];

        return reads.length > 0 && reads.every((reference) => rewritten.has(reference.identifier));
    };

    for (const declaration of sourceCode.ast.body.flatMap(declarationsIn)) {
        if (declaration.declarations.length !== 1) {
            continue;
        }

        const [declarator] = declaration.declarations;

        if (declarator.id.type === 'Identifier') {
            if (aliases.get(declarator.id.name) === 'Shopware.State' && unused(declarator, declarator.id.name)) {
                edits.push(removeProperty(sourceCode, declaration));
            }

            continue;
        }

        if (
            declarator.id.type !== 'ObjectPattern' ||
            declarator.init?.type !== 'Identifier' ||
            declarator.init.name !== 'Shopware'
        ) {
            continue;
        }

        const property = declarator.id.properties.find(
            (candidate) =>
                candidate.type === 'Property' &&
                propertyName(candidate) === 'State' &&
                candidate.value.type === 'Identifier',
        );

        if (property && unused(declarator, property.value.name)) {
            edits.push(removeProperty(sourceCode, declarator.id.properties.length === 1 ? declaration : property));
        }
    }

    return edits;
}

/** The variable declarations inside `node`, at any depth. */
function declarationsIn(node) {
    const found = [];
    const stack = [node];

    while (stack.length > 0) {
        const current = stack.pop();

        if (current.type === 'VariableDeclaration') {
            found.push(current);
        }

        for (const [key, value] of Object.entries(current)) {
            if (key === 'parent') {
                continue;
            }

            for (const child of Array.isArray(value) ? value : [value]) {
                if (child && typeof child.type === 'string') {
                    stack.push(child);
                }
            }
        }
    }

    return found;
}

/**
 * The edits that turn an object member `key: (first, payload) => …` or `key(first, payload) {…}` into the method
 * `key(payload) {…}`, `async` for an action.
 */
function methodEdits(sourceCode, { property, fn }, makeAsync) {
    const edits = [];
    const key = property.key;
    const indentation = indentationAt(sourceCode.text, lineStartIndex(sourceCode.text, property.range[0]));

    if (makeAsync && !fn.async) {
        edits.push(edit([property.range[0], property.range[0]], 'async '));

        if (fn.returnType) {
            edits.push(edit(fn.returnType.range, ''));
        }
    }

    if (!property.method) {
        const firstToken = sourceCode.getFirstToken(fn, { skip: fn.async ? 1 : 0 });
        const opening =
            fn.type === 'FunctionExpression'
                ? sourceCode.getTokenAfter(firstToken, { filter: (token) => token.value === '(' })
                : firstToken;
        const keyEnd = property.computed ? sourceCode.getTokenAfter(key).range[1] : key.range[1];
        const asyncPrefix = fn.async ? 'async ' : '';

        if (fn.async) {
            edits.push(edit([property.range[0], property.range[0]], asyncPrefix));
        }

        if (opening.value === '(') {
            edits.push(edit([keyEnd, opening.range[0]], ''));
        } else {
            // `key: state => …`: the parameter has no parentheses.
            edits.push(edit([keyEnd, opening.range[0]], '('));
            edits.push(edit([opening.range[1], opening.range[1]], ')'));
        }

        if (fn.type === 'ArrowFunctionExpression') {
            const arrow = sourceCode.getTokenBefore(fn.body, { filter: (token) => token.value === '=>' });
            const beforeArrow = sourceCode.getTokenBefore(arrow);

            if (fn.body.type === 'BlockStatement') {
                edits.push(edit([beforeArrow.range[1], arrow.range[1]], ''));
            } else {
                const bodyStart = sourceCode.getTokenAfter(arrow).range[0];

                // An action passes its value on to the promise of `dispatch()`, `commit()` drops it.
                const keyword = makeAsync ? 'return ' : '';

                edits.push(edit([beforeArrow.range[1], bodyStart], ` {\n${indentation}${INDENT}${keyword}`));
                edits.push(edit([fn.range[1], fn.range[1]], `;\n${indentation}}`));
            }
        }
    }

    const [first, second] = fn.params;

    if (first) {
        edits.push(edit([first.range[0], second ? second.range[0] : first.range[1]], ''));
    }

    return edits;
}

/** `state.key` → `this.key`, any other use of `state` → `this.$state`. */
function stateEdits(references) {
    return references.map((reference) => {
        const parent = reference.parent;

        if (parent.type === 'MemberExpression' && parent.object === reference && !parent.computed) {
            return edit(reference.range, 'this');
        }

        if (parent.type === 'Property' && parent.shorthand) {
            return edit(parent.range, `${reference.name}: this.$state`);
        }

        return edit(reference.range, 'this.$state');
    });
}

/** `commit('x', v)` → `this.x(v)`, `dispatch('y', v)` → `this.y(v)`, `getters.g` → `this.g` inside an action. */
function contextEdits(kind, references) {
    return references.flatMap((reference) => {
        if (kind === 'getters') {
            return [edit(reference.range, 'this')];
        }

        const call = reference.parent;

        return callEdits(call, `this.${stringValue(call.arguments[0])}`);
    });
}

/** The name the module state gets when it moves out of the definition, unique in the file. */
function stateConstantName(id, text) {
    const identifier = id.replace(/[^\w$]/g, '_');
    const base = identifier.endsWith('State') ? identifier : `${identifier}State`;
    let name = base;

    for (let counter = 2; new RegExp(`(?<![\\w$])${name.replace(/\$/g, '\\$')}(?![\\w$])`).test(text); counter += 1) {
        name = `${base}${counter}`;
    }

    return name;
}

/**
 * The edits that turn a Vuex module definition into the options of a Pinia store. `read` comes from
 * `readDefinition()`, `usesOf(fn, name)` finds the references of a parameter.
 *
 * - `namespaced` goes, mutations become actions of the same name and actions become `async`, so every caller still
 *   gets the promise `dispatch()` returned;
 * - `state.key` becomes `this.key` and `commit('x')` becomes `this.x()`;
 * - an object `state` becomes a function. At the top level of a file it returns the same object every time, as
 *   Vuex used the same object for every registration; inside a function it builds a new object on every call, as
 *   the function built a new object for every registration too.
 */
function definitionEdits(sourceCode, definition, read, moduleId, usesOf) {
    const edits = [];
    const property = (name) =>
        definition.properties.find(
            (candidate) => candidate.type === 'Property' && !candidate.computed && propertyName(candidate) === name,
        );

    const namespaced = property('namespaced');

    if (namespaced) {
        edits.push(removeProperty(sourceCode, namespaced));
    }

    if (read.state.kind === 'object') {
        edits.push(...objectStateEdits(sourceCode, definition, read.state.node, moduleId));
    }

    for (const mutation of read.members.mutations) {
        const state = mutation.fn.params[0];

        edits.push(...methodEdits(sourceCode, mutation, false));

        if (state) {
            edits.push(...stateEdits(usesOf(mutation.fn, state.name).references));
        }
    }

    for (const action of read.members.actions) {
        const context = action.fn.params[0];

        edits.push(...methodEdits(sourceCode, action, true));

        for (const entry of context?.type === 'ObjectPattern' ? context.properties : []) {
            const name = propertyName(entry);
            const { references } = usesOf(action.fn, name);

            edits.push(...(name === 'state' ? stateEdits(references) : contextEdits(name, references)));
        }
    }

    const merged = actionsPropertyEdits(sourceCode, property('mutations'), property('actions'), read, edits);

    return [...edits.filter((candidate) => !merged.moved(candidate)), ...merged.edits];
}

/** The `state: {…}` of a definition as a function, see `definitionEdits()`. */
function objectStateEdits(sourceCode, definition, object, moduleId) {
    if (insideFunction(definition)) {
        return [edit([object.range[0], object.range[0]], '() => ('), edit([object.range[1], object.range[1]], ')')];
    }

    const text = sourceCode.text;
    const name = stateConstantName(moduleId, text);
    let statement = definition;

    while (statement.parent && statement.parent.type !== 'Program') {
        statement = statement.parent;
    }

    const propertyIndentation = indentationAt(text, lineStartIndex(text, object.range[0]));
    const body = text.slice(object.range[0], object.range[1]).replace(new RegExp(`\n${propertyIndentation}`, 'g'), '\n');
    const statementStart = lineStartIndex(text, statement.range[0]);

    return [
        edit(
            [statementStart, statementStart],
            `// Vuex used this object as the state of every registration, so its values outlived unregistering.\nconst ${name} = ${body};\n\n`,
        ),
        edit(object.range, `() => ${name}`),
    ];
}

/**
 * `mutations` becomes `actions`. When the definition has non-empty actions too, they move into it, with the edits
 * made inside them: `moved(edit)` says which edits are part of the moved text now.
 */
function actionsPropertyEdits(sourceCode, mutations, actions, read, edits) {
    const result = (list, moved = () => false) => ({ edits: list, moved });

    if (!mutations) {
        return result([]);
    }

    if (read.members.mutations.length === 0) {
        return result([removeProperty(sourceCode, mutations)]);
    }

    const rename = edit(mutations.key.range, 'actions');

    if (!actions) {
        return result([rename]);
    }

    if (read.members.actions.length === 0) {
        return result([rename, removeProperty(sourceCode, actions)]);
    }

    const mutationsObject = withoutTypeCast(mutations.value);
    const actionsObject = withoutTypeCast(actions.value);
    const innerStart = sourceCode.getFirstToken(actionsObject).range[1];
    const innerEnd = sourceCode.getLastToken(actionsObject).range[0];
    const moved = (candidate) => candidate.range[0] >= innerStart && candidate.range[1] <= innerEnd;
    const members = applyEdits(sourceCode.text.slice(innerStart, innerEnd), innerStart, edits.filter(moved)).replace(
        /^\n+|\s+$/g,
        '',
    );
    const lastMember = mutationsObject.properties[mutationsObject.properties.length - 1];
    const comma = sourceCode.getTokenAfter(lastMember);
    const append =
        comma.value === ','
            ? edit([comma.range[1], comma.range[1]], `\n\n${members}`)
            : edit([lastMember.range[1], lastMember.range[1]], `,\n\n${members}`);

    return result([rename, append, removeProperty(sourceCode, actions)], moved);
}

/** Whether two edits of one file overlap, which ESLint refuses in one fix. */
function overlaps(edits) {
    const sorted = [...edits].sort((a, b) => a.range[0] - b.range[0] || a.range[1] - b.range[1]);

    return sorted.some((current, index) => index > 0 && current.range[0] < sorted[index - 1].range[1]);
}

module.exports = {
    aliasEdits,
    componentHelperEdits,
    applyEdits,
    spotEdits,
    definitionEdits,
    overlaps,
};
