/**
 * @sw-package framework
 */

const { createJiti } = require('jiti');
const { featureCheckOf, majorVersionOf, conditionOf, removingMajors } = require('./utils/flag-conditions');
const { memberMarkerVersions, scriptMarkerAnchor } = require('./utils/script-markers');

// The marker grammar is TypeScript so the public API generator can reuse it, jiti loads it into this CommonJS plugin.
const { parseMarkers } = createJiti(__filename)('./utils/api-markers.ts');

const GUARD_NAME = 'triggerDeprecationOrThrow';
const GUARD_SNIPPET = `Shopware.Feature.${GUARD_NAME}('{{flag}}', '…')`;
const OPTION_SNIPPET = "deprecated: { version: '{{version}}', comment: '…' }";
const BRANCH_SNIPPET = "if (!Shopware.Feature.isActive('{{flag}}')) { … }";

/** The microtask hop after the guard of a deprecated async function, with the comment that tells a reader why. */
const HOP_LINES = [
    "// Ends the caller's `Feature.silence()` before the body, so it silences only this guard.",
    'await Promise.resolve();',
];

/** A statement in the body of a function, or in a block or a `case` inside it. It also matches the test of a `case`. */
const STATEMENT_IN_FUNCTION = ':function :matches(BlockStatement, SwitchCase) > *';

/** Nodes whose statements run one after the other, so each statement among them can carry a marker of its own. */
const STATEMENT_LISTS = new Set([
    'BlockStatement',
    'SwitchCase',
    'StaticBlock',
    'Program',
]);

const DECLARATIONS = [
    'Property',
    'MethodDefinition',
    'PropertyDefinition',
    'FunctionDeclaration',
    'ClassDeclaration',
    'VariableDeclaration',
    'ExpressionStatement',
].join(', ');

// They run the wrapped function on every use, so the guard goes into the wrapped function.
const FUNCTION_WRAPPERS = new Set(['debounce', 'throttle']);

// Core runs these for every instance, so a guard there would fire on every use instead of on the legacy one.
const UNGUARDED_SECTIONS = new Set([
    'data',
    'watch',
    'provide',
    'inject',
    'state',
    'getters',
]);

// Vue runs these for every instance, so a guard there would fire on every use instead of on the legacy one.
const LIFECYCLE_HOOKS = new Set([
    'beforeCreate',
    'created',
    'beforeMount',
    'mounted',
    'beforeUpdate',
    'updated',
    'beforeUnmount',
    'unmounted',
    'activated',
    'deactivated',
    'errorCaptured',
]);

// Only a component config has these, so `export default { … }` of a plain object is no component.
const COMPONENT_OPTIONS = new Set([
    'template',
    'render',
    'setup',
    'props',
    'data',
    'computed',
    'methods',
    'watch',
    'inject',
    'emits',
    'mixins',
    'components',
    'created',
    'mounted',
]);

function keyName(node) {
    if (node?.type === 'Identifier') {
        return node.name;
    }

    return node?.type === 'Literal' ? String(node.value) : '';
}

function stringValue(node) {
    return node?.type === 'Literal' && typeof node.value === 'string' ? node.value : null;
}

function findProperty(object, name) {
    if (object?.type !== 'ObjectExpression') {
        return undefined;
    }

    return object.properties.find((property) => property.type === 'Property' && keyName(property.key) === name);
}

function isFunction(node) {
    return ['FunctionExpression', 'ArrowFunctionExpression', 'FunctionDeclaration'].includes(node?.type);
}

function isClass(node) {
    return node?.type === 'ClassDeclaration' || node?.type === 'ClassExpression';
}

function isGuardCall(node) {
    return (
        node?.type === 'CallExpression' &&
        node.callee.type === 'MemberExpression' &&
        keyName(node.callee.property) === GUARD_NAME
    );
}

/**
 * Whether `statement` is a `triggerDeprecationOrThrow()` call on its own.
 */
function isGuardStatement(statement) {
    return statement?.type === 'ExpressionStatement' && isGuardCall(statement.expression);
}

function leadingGuard(fn) {
    const first = fn.body?.type === 'BlockStatement' ? fn.body.body[0] : null;

    return isGuardStatement(first) ? first.expression : null;
}

/**
 * Whether `statement` is a guard, or an `if` or a block that runs one first, like the guard of a deprecated argument
 * shape in `if (typeof value === 'string') { Shopware.Feature.triggerDeprecationOrThrow(…); … }`.
 */
function startsWithGuard(statement) {
    switch (statement?.type) {
        case 'ExpressionStatement':
            return isGuardStatement(statement);
        case 'BlockStatement':
            return startsWithGuard(statement.body[0]);
        case 'IfStatement':
            return startsWithGuard(statement.consequent);
        default:
            return false;
    }
}

/**
 * The name of the member or function `fn` is, like `save` for the method `async save() {}`. `''` for a function
 * without a name of its own, like the one `debounce()` wraps.
 */
function functionName(fn) {
    const { parent } = fn;
    const isMemberValue =
        ['Property', 'MethodDefinition', 'PropertyDefinition'].includes(parent.type) && parent.value === fn;

    if (isMemberValue) {
        return keyName(parent.key);
    }

    return keyName(fn.id ?? (parent.type === 'VariableDeclarator' ? parent.id : null));
}

/**
 * Whether `statement` is `await Promise.resolve();`, which ends a caller's `Feature.silence()` before the rest of an
 * async function runs.
 */
function isHop(statement) {
    const expression = statement?.type === 'ExpressionStatement' ? statement.expression : null;
    const awaited = expression?.type === 'AwaitExpression' ? expression.argument : null;
    const callee = awaited?.type === 'CallExpression' ? awaited.callee : null;

    return (
        callee?.type === 'MemberExpression' && keyName(callee.object) === 'Promise' && keyName(callee.property) === 'resolve'
    );
}

/**
 * The statement among the statements of a block or the file that holds `node`, or `node` itself when it is one.
 * `null` when a function lies in between, because such a statement only defines the code of `node`.
 */
function statementOf(node) {
    for (let current = node; current.parent; current = current.parent) {
        if (STATEMENT_LISTS.has(current.parent.type)) {
            return current;
        }

        if (isFunction(current.parent)) {
            return null;
        }
    }

    return null;
}

function unwrapTypeAssertions(node) {
    let current = node;

    while (['TSAsExpression', 'TSSatisfiesExpression', 'TSNonNullExpression'].includes(current?.type)) {
        current = current.expression;
    }

    return current;
}

/**
 * `v6.8` and `6.8.0.0` both become `v6.8.0.0`, the version the `deprecated` option takes.
 */
function normalizeVersion(value) {
    const [
        major,
        minor = '0',
        patch = '0',
        build = '0',
    ] = value.replace(/^v/i, '').split('.');

    return `v${major}.${minor}.${patch}.${build}`;
}

/**
 * `v6.8.0.0` becomes `V6_8_0_0`, the major flag `triggerDeprecationOrThrow` takes.
 */
function toFlag(value) {
    return value.toUpperCase().replace(/\./g, '_');
}

/**
 * The version of the first well-formed `@deprecated tag:vX.Y.Z - …` marker in a comment text, like `v6.8.0`, or
 * `null`. A malformed marker counts as none, `valid-api-markers` reports it.
 */
function deprecatedVersion(text) {
    return (
        parseMarkers(text)
            .map((match) => match.marker)
            .find((marker) => marker?.tag === 'deprecated')?.version ?? null
    );
}

/**
 * The deprecation the comments announce, or `null` when they announce none or only take something out of the
 * public API, which keeps it working. The grammar reads "Will be private" as `@bc-change BecomesPrivate`.
 */
function parseTag(comments) {
    const text = comments.map((comment) => comment.value).join('\n');
    const announced = deprecatedVersion(text);

    if (!announced || text.includes('@private')) {
        return null;
    }

    const version = normalizeVersion(announced);

    return { announced, version, flag: toFlag(version) };
}

// The value is what has to carry the guard.
function nameAndValue(node) {
    switch (node.type) {
        case 'Property':
        case 'MethodDefinition':
        case 'PropertyDefinition':
            return { name: keyName(node.key), value: node.value };
        case 'FunctionDeclaration':
        case 'ClassDeclaration':
            return { name: keyName(node.id), value: node };
        case 'VariableDeclaration':
            return { name: keyName(node.declarations[0]?.id), value: node.declarations[0]?.init };
        case 'ExpressionStatement': {
            const { expression } = node;

            if (expression.type !== 'AssignmentExpression') {
                return { name: '', value: null };
            }

            const name = expression.left.type === 'MemberExpression' ? keyName(expression.left.property) : '';

            return { name, value: expression.right };
        }
        default:
            return { name: '', value: node };
    }
}

/**
 * The Vue or store option a property belongs to: `methods` for `methods: { oldMethod() {} }`, and `data` for
 * `data() { return { … } }` or `state: () => ({ … })`.
 */
function sectionOf(property) {
    const object = property.parent;
    const owner = object?.type === 'ObjectExpression' ? object.parent : null;

    if (owner?.type === 'Property' && owner.value === object) {
        return keyName(owner.key);
    }

    const isReturned =
        owner?.type === 'ReturnStatement' || (owner?.type === 'ArrowFunctionExpression' && owner.body === object);

    if (!isReturned) {
        return '';
    }

    for (let current = owner; current; current = current.parent) {
        if (current.type === 'Property') {
            return keyName(current.key);
        }
    }

    return '';
}

/**
 * The functions whose first statement has to be the guard: the function itself, both accessors of a computed
 * written as `{ get, set }`, or the function a wrapper like `Utils.debounce(function () { … })` wraps.
 */
function guardedFunctions(value, section) {
    if (isFunction(value)) {
        return [value];
    }

    if (value?.type === 'CallExpression') {
        const { callee } = value;
        const calleeName = callee.type === 'MemberExpression' ? keyName(callee.property) : keyName(callee);

        return FUNCTION_WRAPPERS.has(calleeName) ? value.arguments.filter(isFunction) : [];
    }

    if (value?.type === 'ObjectExpression' && section === 'computed') {
        return ['get', 'set'].map((accessor) => findProperty(value, accessor)?.value).filter(isFunction);
    }

    return [];
}

/**
 * Whether a marked `node` holds a function or a class whose guard the declaration check requires, like
 * `const format = () => { … }` or `this.onSearch = debounce(function () { … })`.
 */
function holdsGuardedValue(node) {
    const target = unwrapTypeAssertions(nameAndValue(node).value);

    return isClass(target) || guardedFunctions(target, '').length > 0;
}

/**
 * Whether `statement` declares a member of a class, like `this.productIds = [];` in its constructor. A marker above
 * it deprecates that member, which is how the public API snapshot reads it.
 */
function assignsClassMember(statement) {
    const expression = statement.type === 'ExpressionStatement' ? statement.expression : null;
    const target = expression?.type === 'AssignmentExpression' ? expression.left : null;

    if (target?.type !== 'MemberExpression' || target.object.type !== 'ThisExpression') {
        return false;
    }

    let fn = statement.parent;

    // An arrow function keeps the `this` of the constructor around it.
    while (fn && (!isFunction(fn) || fn.type === 'ArrowFunctionExpression')) {
        fn = fn.parent;
    }

    return fn?.parent?.type === 'MethodDefinition' && fn.parent.kind === 'constructor';
}

/**
 * The guarded constructor, or else every public method when all of them are guarded, which is how a class core
 * creates on its own, like an API service, guards itself. Empty when the class is not guarded.
 */
function guardedMembers(classNode) {
    const methods = classNode.body.body.filter((member) => member.type === 'MethodDefinition');
    const constructor = methods.find((member) => member.kind === 'constructor');

    if (constructor && leadingGuard(constructor.value)) {
        return [constructor];
    }

    const publicMethods = methods.filter(
        (member) =>
            member.kind !== 'constructor' && member.key.type !== 'PrivateIdentifier' && !keyName(member.key).startsWith('_'),
    );
    const guardsEveryMethod = publicMethods.length > 0 && publicMethods.every((member) => leadingGuard(member.value));

    return guardsEveryMethod ? publicMethods : [];
}

/**
 * The config of `export default { … }`, or of `export default Component.wrapComponentConfig({ … })` and any other
 * call that gets it as first argument. `null` when the default export is no component.
 */
function componentConfigOf(node) {
    if (node.type !== 'ExportDefaultDeclaration') {
        return null;
    }

    const { declaration } = node;
    const config = declaration.type === 'CallExpression' ? declaration.arguments[0] : declaration;
    const isComponent =
        config?.type === 'ObjectExpression' &&
        config.properties.some((property) => property.type === 'Property' && COMPONENT_OPTIONS.has(keyName(property.key)));

    return isComponent ? config : null;
}

/**
 * This rule enforces the runtime side of adr/2026-08-10-administration-javascript-deprecation-guards.md.
 * What a `@deprecated tag:` marker sits on decides what it requires:
 *
 * - A function, method, computed accessor or class calls `Shopware.Feature.triggerDeprecationOrThrow('<major flag>', '…')`
 *   as its first statement, so no early return or condition can skip it.
 * - A component and a prop carry the `deprecated: { version, comment }` option the deprecation plugin reads.
 * - A file header covers the component the file exports, or every export of any other file.
 *
 * The other way round, every `triggerDeprecationOrThrow('<flag>', …)` call needs a marker on a declaration that encloses
 * it, or in the file header, and the nearest one has to announce the major of the call's flag.
 *
 * Two checks are switched on by options:
 *
 * - `statementMarkers`: a marker alone removes nothing, so a statement in a function with a marker above it needs a
 *   branch of that major's flag or a member marked for that major around it, or a guard it runs first.
 * - `asyncGuardHop`: a deprecated `async` function follows its guard with `await Promise.resolve();`, so a caller's
 *   `Feature.silence()` covers only the guard and the body still reports its own deprecated calls.
 */
/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',

        docs: {
            description:
                'Deprecated Administration functions, components and props must trigger their deprecation at runtime',
            recommended: true,
            url: 'https://github.com/shopware/shopware/blob/trunk/adr/2026-08-10-administration-javascript-deprecation-guards.md',
        },

        schema: [
            {
                type: 'object',
                properties: {
                    statementMarkers: { type: 'boolean' },
                    asyncGuardHop: { type: 'boolean' },
                },
                additionalProperties: false,
            },
        ],

        hasSuggestions: true,

        messages: {
            missingGuard: `The deprecated "{{name}}" has to call ${GUARD_SNIPPET} as its first statement.`,
            missingClassGuard:
                `The deprecated class "{{name}}" has to call ${GUARD_SNIPPET} ` +
                'as the first statement of its constructor, or of every method.',
            flagMismatch:
                'The guard of the deprecated "{{name}}" has to use the major flag "{{flag}}" ' +
                'that "@deprecated tag:{{announced}}" announces.',
            missingComponentOption:
                `The deprecated component needs a root "${OPTION_SNIPPET}" option, ` +
                'so the deprecation plugin triggers it on creation.',
            nonLiteralOption:
                `The "deprecated" option of "{{name}}" has to be written as "${OPTION_SNIPPET}" with a string version, ` +
                'so it can be compared with the marker.',
            versionMismatch:
                'The "deprecated" option of "{{name}}" has to use the version "{{version}}" that "@deprecated tag:" announces.',
            markerFlagMismatch:
                'This guard has to use the major flag "{{flag}}" that its nearest "@deprecated tag:{{announced}}" marker announces.',
            missingDeprecationMarker:
                `This ${GUARD_NAME}() call needs a "@deprecated tag:" marker on the declaration it guards, ` +
                'or on a comment right above it.',
            missingPropOption:
                `The deprecated prop "{{name}}" needs a "${OPTION_SNIPPET}" option, ` +
                'so the deprecation plugin triggers it when a parent passes it.',
            statementMarkerWithoutGuard:
                'This "@deprecated tag:{{announced}}" note removes nothing, so the statement below it still runs in the ' +
                `major. Put the statement into a branch the major removes, with the note above the branch: "${BRANCH_SNIPPET}".`,
            statementMarkerVersion:
                'The branch or member around this statement goes in {{version}}, but its note names {{announced}}. ' +
                'Write "@deprecated tag:{{version}}".',
            asyncGuardHop:
                'The deprecated async "{{name}}" needs "await Promise.resolve();" right after its guard, ' +
                "so a caller's Feature.silence() covers only the guard and the body still reports its own deprecated calls.",
            insertHop: 'Insert "await Promise.resolve();" with its comment after the guard.',
        },
    },

    create(context) {
        const { sourceCode } = context;
        const { statementMarkers = false, asyncGuardHop = false } = context.options[0] ?? {};
        const headers = sourceCode.getAllComments().filter((comment) => comment.value.includes('@sw-package'));

        function leadingComments(node) {
            const outer = node.parent?.type.startsWith('Export') ? node.parent : node;

            return sourceCode.getCommentsBefore(outer).filter((comment) => !headers.includes(comment));
        }

        function declarationOf(identifier) {
            const definition = sourceCode.getScope(identifier).set.get(identifier.name)?.defs[0];

            if (definition?.type === 'Variable') {
                return definition.parent;
            }

            return ['FunctionName', 'ClassName'].includes(definition?.type) ? definition.node : null;
        }

        function exportedDeclarations(program) {
            return program.body
                .flatMap((statement) => {
                    if (statement.type === 'ExportDefaultDeclaration') {
                        const { declaration } = statement;

                        return [declaration.type === 'Identifier' ? declarationOf(declaration) : declaration];
                    }

                    if (statement.type !== 'ExportNamedDeclaration' || statement.source) {
                        return [];
                    }

                    return statement.declaration
                        ? [statement.declaration]
                        : statement.specifiers.map((specifier) => declarationOf(specifier.local));
                })
                .filter(Boolean);
        }

        function headerDeclarations(program) {
            const component = program.body.find(componentConfigOf);

            if (component) {
                return [component];
            }

            return exportedDeclarations(program).filter(
                (declaration) => !leadingComments(declaration).some((comment) => comment.value.includes('@private')),
            );
        }

        // Guards whose flag the declaration check already compared with the marker of their declaration.
        const checkedGuards = new Set();

        /**
         * The marker of the declaration or statement closest to the node, or of the file header, as the version it
         * announces. `null` when nothing encloses a marker.
         */
        function nearestMarkerVersion(node) {
            const enclosing = [node, ...sourceCode.getAncestors(node).reverse()].filter(
                (ancestor) => ancestor.type !== 'Program',
            );
            const comments = [
                ...enclosing.flatMap((ancestor) => sourceCode.getCommentsBefore(ancestor).reverse()),
                ...headers,
            ];
            return comments.map((comment) => deprecatedVersion(comment.value)).find(Boolean) ?? null;
        }

        function checkMarkerOfGuard(call) {
            const flag = stringValue(call.arguments[0]);

            if (flag === null || checkedGuards.has(call)) {
                return;
            }

            const version = nearestMarkerVersion(call);

            if (version === null) {
                return context.report({ node: call, messageId: 'missingDeprecationMarker' });
            }

            const expected = toFlag(normalizeVersion(version));

            if (toFlag(flag) !== expected) {
                context.report({
                    node: call,
                    messageId: 'markerFlagMismatch',
                    data: { flag: expected, announced: version },
                });
            }
        }

        function report(declaration, messageId, data = {}, node = declaration.node) {
            const { name, tag } = declaration;

            context.report({
                node,
                messageId,
                data: { name, flag: tag.flag, version: tag.version, announced: tag.announced, ...data },
            });
        }

        function checkGuard(declaration, fn) {
            const guard = leadingGuard(fn);

            if (!guard) {
                return report(declaration, 'missingGuard');
            }

            checkedGuards.add(guard);

            const flag = stringValue(guard.arguments[0]);

            if (flag === null || toFlag(flag) !== declaration.tag.flag) {
                report(declaration, 'flagMismatch');
            }

            if (asyncGuardHop && fn.async) {
                checkHop(declaration, fn);
            }
        }

        /**
         * Reports a deprecated async function whose guard is not followed by the hop.
         * A function with nothing after its guard needs none.
         */
        function checkHop(declaration, fn) {
            const [guardStatement, next] = fn.body.body;

            if (!next || isHop(next)) {
                return;
            }

            const indent = sourceCode.lines[guardStatement.loc.start.line - 1].match(/^\s*/)[0];
            const hop = HOP_LINES.map((line) => `\n${indent}${line}`).join('');

            context.report({
                node: guardStatement,
                messageId: 'asyncGuardHop',
                data: { name: functionName(fn) || declaration.name },
                // A suggestion, so `--fix` never moves the body of an existing member a microtask later.
                suggest: [{ messageId: 'insertHop', fix: (fixer) => fixer.insertTextAfter(guardStatement, hop) }],
            });
        }

        // Statements that hold a check of a major flag, so a marker above them marks that branch.
        const branchStatements = new Set();

        /**
         * Notes the statement a check of a major flag branches in, like the `if` around it.
         * `deprecation-branch-shape` checks the marker of that branch.
         */
        function noteBranch(call) {
            const check = featureCheckOf(call);

            if (check?.flag && majorVersionOf(check.flag)) {
                branchStatements.add(statementOf(scriptMarkerAnchor(conditionOf(call))));
            }
        }

        /**
         * Whether a marker above `statement` marks something the statement holds rather than the statement itself:
         * a branch of a major flag, a guard, a function or class to guard, or a class member.
         */
        function marksWhatItHolds(statement) {
            return (
                branchStatements.has(statement) ||
                startsWithGuard(statement) ||
                holdsGuardedValue(statement) ||
                assignsClassMember(statement)
            );
        }

        /**
         * The comments directly above `statement` that carry a `@deprecated tag:` marker, each with the version it
         * announces.
         */
        function notesAbove(statement) {
            return sourceCode
                .getCommentsBefore(statement)
                .map((comment) => ({ comment, announced: deprecatedVersion(comment.value) }))
                .filter(({ announced }) => announced !== null);
        }

        /**
         * Reports the `@deprecated tag:` notes above a statement in a function when nothing removes the statement in
         * the major a note names: no branch of the major flag around it, no member marked for it, no guard first.
         */
        function checkStatementMarkers(statement) {
            const isCaseTest = statement.parent.type === 'SwitchCase' && statement.parent.test === statement;
            const notes = isCaseTest ? [] : notesAbove(statement);

            if (notes.length === 0 || marksWhatItHolds(statement)) {
                return;
            }

            const removing = [
                ...removingMajors(statement),
                ...memberMarkerVersions(sourceCode, statement),
            ];

            notes
                .filter(({ announced }) => !removing.includes(announced))
                .forEach(({ comment, announced }) => {
                    context.report({
                        loc: comment.loc,
                        messageId: removing.length > 0 ? 'statementMarkerVersion' : 'statementMarkerWithoutGuard',
                        data: { announced, version: removing[0], flag: toFlag(normalizeVersion(announced)) },
                    });
                });
        }

        function checkClass(declaration, classNode) {
            const members = guardedMembers(classNode);

            if (members.length === 0) {
                return report(declaration, 'missingClassGuard');
            }

            members.forEach((member) => checkGuard(declaration, member.value));
        }

        function checkOption(declaration, option, missingMessageId) {
            if (!option) {
                return report(declaration, missingMessageId);
            }

            const version = stringValue(findProperty(option, 'version')?.value);

            if (version === null) {
                return report(declaration, 'nonLiteralOption', {}, option);
            }

            if (normalizeVersion(version) !== declaration.tag.version) {
                report(declaration, 'versionMismatch', {}, option);
            }
        }

        function checkDeclaration(node, tag) {
            if (node.type.startsWith('TS')) {
                return;
            }

            const componentConfig = componentConfigOf(node);
            const { name, value } = componentConfig ? { name: 'component', value: null } : nameAndValue(node);

            if (name.startsWith('_')) {
                return;
            }

            const declaration = { node, name, tag };

            if (componentConfig) {
                return checkOption(
                    declaration,
                    findProperty(componentConfig, 'deprecated')?.value,
                    'missingComponentOption',
                );
            }

            const section = node.type === 'Property' ? sectionOf(node) : '';

            const isLifecycleHook = node.type === 'Property' && section === '' && LIFECYCLE_HOOKS.has(name);

            if (UNGUARDED_SECTIONS.has(section) || isLifecycleHook) {
                return;
            }

            if (section === 'props') {
                return checkOption(declaration, findProperty(node.value, 'deprecated')?.value, 'missingPropOption');
            }

            const target = unwrapTypeAssertions(value);

            if (isClass(target)) {
                return checkClass(declaration, target);
            }

            guardedFunctions(target, section).forEach((fn) => checkGuard(declaration, fn));
        }

        function checkAnnotated(commentTarget, declaration) {
            const tag = parseTag(leadingComments(commentTarget));

            if (tag) {
                checkDeclaration(declaration, tag);
            }
        }

        return {
            Program(program) {
                const tag = parseTag(headers);

                if (tag) {
                    headerDeclarations(program).forEach((declaration) => checkDeclaration(declaration, tag));
                }
            },

            [DECLARATIONS](node) {
                checkAnnotated(node, node);
            },

            // A function or class declaration as default export is visited as a declaration of its own.
            ExportDefaultDeclaration(node) {
                const declaration = componentConfigOf(node) ? node : node.declaration;

                if (declaration.type !== 'FunctionDeclaration' && declaration.type !== 'ClassDeclaration') {
                    checkAnnotated(node, declaration);
                }
            },

            CallExpression(call) {
                if (isGuardCall(call)) {
                    checkMarkerOfGuard(call);
                }

                if (statementMarkers) {
                    noteBranch(call);
                }
            },

            // On exit, so the branches inside the statement are noted.
            [`${STATEMENT_IN_FUNCTION}:exit`](statement) {
                if (statementMarkers) {
                    checkStatementMarkers(statement);
                }
            },
        };
    },
};
