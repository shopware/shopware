/**
 * @sw-package framework
 *
 * Reports Vue 2 Options API components and rewrites them into a `setup()` function of the Composition API.
 * The fix works on the source text and is a starting point for a manual migration, not a finished one.
 */

const OPTIONS_API_MESSAGE = "Vue 2 Options API shouldn't be used anymore. Convert to Vue 3 Composition API.";
const IMPORTS_MESSAGE = 'Add all missing Vue composition API imports at the beginning of the file';

// Vue 2 hooks become the closest Vue 3 hook. The order is the order the hooks are written into setup().
const LIFECYCLE_HOOKS = {
    mounted: 'onMounted',
    updated: 'onUpdated',
    unmounted: 'onUnmounted',
    beforeMount: 'onBeforeMount',
    beforeUpdate: 'onBeforeUpdate',
    beforeUnmount: 'onBeforeUnmount',
    created: 'onBeforeMount',
    beforeCreate: 'onBeforeMount',
    beforeDestroy: 'onBeforeUnmount',
    destroyed: 'onUnmounted',
};

// One of these makes a default-exported object a component.
const COMPONENT_OPTIONS = [
    'data',
    'props',
    'computed',
    'methods',
    'watch',
    'emits',
    ...Object.keys(LIFECYCLE_HOOKS),
];

// The options that move into setup(), in the order they are read.
const CONVERTED_OPTIONS = [
    'data',
    'computed',
    'methods',
    'watch',
    ...Object.keys(LIFECYCLE_HOOKS),
    'inject',
];

// Members are written in this order, which avoids most "used before it was defined" errors once `this.` is
// gone. Data and spread computeds are not listed, so they come first.
const MEMBER_ORDER = [
    'inject',
    'computed',
    'writableComputed',
    'method',
    'lifecycle',
    'watch',
];

// Setup members that are read with `.value`.
const REF_TYPES = [
    'ref',
    'computed',
    'writableComputed',
];

/**
 * `Component.register/extend()`, `Shopware.Component.register/extend()`, `Mixin.register()` and
 * `Shopware.Mixin.register/extend()`.
 */
function isRegistration(call) {
    if (call.type !== 'CallExpression' || call.callee.type !== 'MemberExpression') {
        return false;
    }

    const { object, property } = call.callee;

    if (property.name !== 'register' && property.name !== 'extend') {
        return false;
    }

    if (object.name === 'Component' || (object.name === 'Mixin' && property.name === 'register')) {
        return true;
    }

    return (
        object.type === 'MemberExpression' &&
        object.object.name === 'Shopware' &&
        (object.property.name === 'Component' || object.property.name === 'Mixin')
    );
}

function isComponentDefinition(node) {
    if (node.parent.type === 'ExportDefaultDeclaration') {
        return node.properties.some((property) => COMPONENT_OPTIONS.includes(property.key.name));
    }

    return isRegistration(node.parent);
}

function findOption(object, name) {
    return object.properties.find((property) => property.key?.name === name);
}

/**
 * What an option contributes to setup(): one member per data property, computed, method or watcher,
 * or one member for a lifecycle hook or `inject`.
 */
function membersOf(option) {
    const { name } = option.key;
    const { value } = option;
    const members = [];

    if (name === 'data') {
        value.body.body[0].argument.properties.forEach((property) => {
            members.push(
                property.value.type === 'ObjectExpression'
                    ? { type: 'dataReactive', key: property.key?.name, value: property.value }
                    : { type: 'dataRef', key: property.key?.name, value: property.value.raw },
            );
        });
    } else if (name === 'computed') {
        value.properties.forEach((property) => {
            if (property.value?.type === 'ObjectExpression') {
                members.push({ type: 'writableComputed', key: property.key?.name, value: property.value });
            } else if (property.type === 'SpreadElement') {
                members.push({ type: 'spreadComputed', key: property.argument.callee.name, value: property.argument });
            } else if (property.value) {
                members.push({ type: 'computed', key: property.key?.name, value: property.value });
            }
        });
    } else if (name === 'methods' || name === 'watch') {
        value.properties.forEach((property) => {
            members.push({ type: name === 'methods' ? 'method' : 'watch', key: property.key?.name, value: property.value });
        });
    } else if (name === 'inject') {
        members.push({ type: 'inject', key: 'inject', value });
    } else {
        members.push({ type: 'lifecycle', key: LIFECYCLE_HOOKS[name], value });
    }

    return members;
}

// Only the first `) {` is replaced, so `name(a) { … }` becomes `(a) => { … }`.
function toArrowFunction(text) {
    return text.replace(') {', ') => {');
}

function injectedNames(value) {
    if (value.type === 'ArrayExpression') {
        return value.elements.map((element) => element.value);
    }

    if (value.type === 'ObjectExpression') {
        return value.properties.map((property) => property.key.name);
    }

    return [];
}

function methodCode(sourceCode, method) {
    let text = sourceCode.getText(method);

    if (method.async) {
        text = `async ${text}`;
    }

    if (method.type !== 'FunctionExpression') {
        return text;
    }

    if (!method.returnType) {
        if (text.startsWith('function() {')) {
            text = text.replace('function() {', '() => {');
        }

        return toArrowFunction(text);
    }

    // The return type moves behind the parameters: `(a): void => { … }`
    const returnType = sourceCode.getText(method.returnType);
    const arrow = toArrowFunction(text.replace(returnType, ''));
    const parametersEnd = arrow.indexOf(') =>') + 1;

    return arrow.slice(0, parametersEnd) + returnType + arrow.slice(parametersEnd);
}

/**
 * A watcher is a function or a `{ handler, immediate, deep }` object. Other forms are dropped.
 */
function watchCode(sourceCode, key, value) {
    if (value.type === 'FunctionExpression') {
        return `      watch(${key}, ${toArrowFunction(sourceCode.getText(value))});\n`;
    }

    if (value.type !== 'ObjectExpression') {
        return null;
    }

    const setting = (name) => value.properties.find((property) => property.key.name === name);
    const handler = setting('handler');
    const immediate = setting('immediate');
    const deep = setting('deep');
    const handlerCode = toArrowFunction(sourceCode.getText(handler.value));
    const settings = [
        immediate && ` immediate: ${immediate.value.value}`,
        deep && ` deep: ${deep.value.value}`,
    ].filter(Boolean);
    const options = settings.length > 0 ? `, {${settings.join(',')} }` : '';

    return `      watch(${key}, ${handlerCode}${options});\n`;
}

/**
 * Writes the setup() code of every member. `returned` lists what setup() returns, so `this.` can be replaced.
 */
function writeMembers(members, sourceCode, addImport) {
    let code = '';
    const returned = [];

    members.forEach(({ type, key, value }) => {
        switch (type) {
            case 'inject':
                injectedNames(value).forEach((name) => {
                    code += `      const ${name} = inject('${name}');\n`;
                    returned.push({ type, name });
                });
                addImport('inject');
                break;
            case 'dataRef':
                code += `      const ${key} = ref(${value});\n`;
                addImport('ref');
                returned.push({ type: 'ref', name: key });
                break;
            case 'dataReactive':
                code += `      const ${key} = reactive(${sourceCode.getText(value)});\n`;
                addImport('reactive');
                returned.push({ type: 'reactive', name: key });
                break;
            case 'computed':
                code += `          const ${key} = computed(() => ${sourceCode.getText(value.body)});\n`;
                addImport('computed');
                returned.push({ type, name: key });
                break;
            case 'writableComputed':
                code += `          const ${key} = computed(${sourceCode.getText(value)});\n`;
                addImport('computed');
                returned.push({ type, name: key });
                break;
            case 'spreadComputed':
                code += `\n    /** TODO: Spread computed property is not fully supported yet. Original code:\n        ${sourceCode.getText(value)}\n    */\n`;
                break;
            case 'method':
                code += `      const ${key} = ${methodCode(sourceCode, value)};\n`;
                returned.push({ type, name: key });
                break;
            case 'lifecycle':
                addImport(key);
                code += `      ${key}(${toArrowFunction(sourceCode.getText(value))});\n`;
                break;
            case 'watch': {
                const watch = watchCode(sourceCode, key, value);

                if (watch !== null) {
                    code += watch;
                    addImport('watch');
                }
                break;
            }
            default:
                break;
        }
    });

    return { code, returned };
}

/**
 * The assignment statement of a reassignment that spans several lines, looked up in the original source.
 */
function multiLineAssignment(sourceCode, reassignment) {
    const node = sourceCode.getNodeByRangeIndex(sourceCode.getText().indexOf(reassignment));

    if (node?.parent?.type === 'ExpressionStatement') {
        return node.parent;
    }

    return node?.parent?.type === 'MemberExpression' ? node.parent.parent : undefined;
}

/**
 * A reactive object cannot be reassigned, so `tax = updatedTax;` becomes `Object.assign(tax, updatedTax);`.
 */
function replaceReassignments(code, name, sourceCode) {
    if (!code.includes(`${name} =`)) {
        return code;
    }

    let result = code;
    const reassignments = code
        .match(new RegExp(`${name} = .*`, 'g'))
        .filter((line) => {
            // Skips the declaration itself, `const tax = reactive(…)`
            const index = code.indexOf(line);
            const before = code.slice(index - 6, index);

            return !before.includes('const') && !before.includes('let');
        })
        .filter((line) => !line.includes('=='));

    reassignments.forEach((line) => {
        const assigned = line.split('=')[1].trim();

        if (assigned.endsWith(';')) {
            result = result.replace(line, `Object.assign(${name}, ${assigned.slice(0, -1)});`);
            return;
        }

        const statement = multiLineAssignment(sourceCode, line);

        if (statement) {
            const rightSide = sourceCode.getText(statement.right);

            result = result.replace(rightSide.split('\n').slice(1).join('\n'), '');
            result = result.replace(line, `Object.assign(${name}, ${rightSide})`);
        }
    });

    return result;
}

function propNames(props) {
    if (props.value.type === 'ArrayExpression') {
        return props.value.elements.map((element) => element.value);
    }

    if (props.value.type === 'ObjectExpression') {
        return props.value.properties.map((property) => property.key.name);
    }

    return [];
}

/**
 * Replaces `this.<prop>` and `watch(<prop>` with `props.<prop>`. `usesProps` tells whether setup() needs
 * the `props` parameter.
 */
function replacePropReferences(code, props) {
    let result = code;
    let usesProps = false;

    propNames(props).forEach((name) => {
        if (result.includes(`this.${name}`)) {
            usesProps = true;
        }

        result = result.replace(new RegExp(`this.${name}`, 'g'), `props.${name}`);

        if (result.includes(`watch(${name}`)) {
            usesProps = true;
            result = result.replace(new RegExp(`watch\\(${name}`, 'g'), `watch(props.${name}`);
        }
    });

    return { code: result, usesProps };
}

/**
 * The text of the setup() function that replaces the converted options.
 */
function setupFunction(component, members, sourceCode, addImport) {
    const written = writeMembers(members, sourceCode, addImport);
    let { code } = written;

    written.returned
        .filter(({ type }) => type === 'reactive')
        .forEach(({ name }) => {
            code = replaceReassignments(code, name, sourceCode);
        });

    code = code.replace(/this.Object.assign/g, 'Object.assign');

    written.returned.forEach(({ type, name }) => {
        const reference = REF_TYPES.includes(type) ? `${name}.value` : name;

        code = code.replace(new RegExp(`this\\.${name}(?!\\w)`, 'g'), reference);
    });

    let usesProps = false;
    const props = findOption(component, 'props');

    if (props) {
        ({ code, usesProps } = replacePropReferences(code, props));
    }

    const returnedNames = written.returned.map(({ name }) => `\n            ${name},`).join('');

    return `setup(${usesProps ? 'props' : ''}) {\n    ${code}\n          return {${returnedNames}\n          };\n        },\n`;
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'suggestion',
        docs: {
            description: 'Convert Vue 2 Options API components to Vue 3 Composition API',
            category: 'Vue 3 Migration',
            recommended: false,
        },
        fixable: 'code',
        schema: [
            {
                enum: [
                    'disableFix',
                    'enableFix',
                ],
            },
        ],
    },
    create(context) {
        const { sourceCode } = context;
        // The vue imports every converted component of the file needs, added once at the end
        const neededImports = [];

        function addImport(name) {
            if (!neededImports.includes(name)) {
                neededImports.push(name);
            }
        }

        function* removeOption(fixer, option) {
            yield fixer.remove(option);

            const comma = sourceCode.getTokenAfter(option);

            if (comma.value === ',') {
                yield fixer.remove(comma);
            }
        }

        return {
            ObjectExpression(node) {
                if (!isComponentDefinition(node) || findOption(node, 'setup')) {
                    return;
                }

                context.report({
                    node,
                    message: OPTIONS_API_MESSAGE,
                    *fix(fixer) {
                        if (context.options.includes('disableFix')) {
                            return;
                        }

                        const members = [];

                        for (const name of CONVERTED_OPTIONS) {
                            const option = findOption(node, name);

                            if (option) {
                                members.push(...membersOf(option));
                                yield* removeOption(fixer, option);
                            }
                        }

                        members.sort((a, b) => MEMBER_ORDER.indexOf(a.type) - MEMBER_ORDER.indexOf(b.type));

                        const setup = setupFunction(node, members, sourceCode, addImport);

                        if (node.properties.length > 0) {
                            yield fixer.insertTextBefore(node.properties[0], setup);
                        }
                    },
                });
            },
            'Program:exit'() {
                if (neededImports.length === 0) {
                    return;
                }

                const firstNode = sourceCode.ast.body[0];
                const importStatement = `import { ${neededImports.join(', ')} } from 'vue';\n`;

                context.report({
                    node: firstNode,
                    message: IMPORTS_MESSAGE,
                    *fix(fixer) {
                        yield fixer.insertTextBefore(firstNode, importStatement);
                    },
                });
            },
        };
    },
};
