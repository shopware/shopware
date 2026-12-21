/**
 * @sw-package framework
 *
 * Finds the declarations of a script that scope analysis proves unused and that go without changing what the script
 * does: imports, `const` or `let` with an initialiser that has no side effects, also the names a destructuring takes,
 * function declarations, type aliases and interfaces. Exports, declarations an `eslint-disable` comment keeps and
 * declarations in a `declare global` or `declare module` block are never unused here.
 */

const { unwrap } = require('./flag-conditions');
const { indentAt } = require('./branch-fixes');

/** The rules whose disable comment keeps an unused declaration on purpose. */
const UNUSED_RULE = /\bno-unused-vars\b/;

/** Declarations that may refer to themselves, like a recursive function or type, and are still unused then. */
const SELF_REFERRING = new Set([
    'FunctionDeclaration',
    'TSTypeAliasDeclaration',
    'TSInterfaceDeclaration',
]);

/** The TypeScript declarations of a type that go as a whole when nothing uses them. */
const LOCAL_TYPES = new Set([
    'TSTypeAliasDeclaration',
    'TSInterfaceDeclaration',
]);

/** Expressions that only compute a value from their operands, so dropping one changes nothing. */
const COMPOSED = new Set([
    'BinaryExpression',
    'LogicalExpression',
    'ConditionalExpression',
    'TemplateLiteral',
    'ArrayExpression',
    'ObjectExpression',
    'Property',
    'SpreadElement',
    'MemberExpression',
]);

/** Expressions that create a value without running code. */
const PLAIN_VALUES = new Set([
    'Literal',
    'Identifier',
    'ThisExpression',
    'ArrowFunctionExpression',
    'FunctionExpression',
    'ClassExpression',
]);

/**
 * Whether evaluating `node` has no side effect: literals, names, functions, and objects, arrays, members and
 * operators of such. Calls, `new`, assignments, `await` and `delete` count as side effects.
 */
function isPure(node) {
    const current = unwrap(node);

    if (!current || PLAIN_VALUES.has(current.type)) {
        return true;
    }

    if (current.type === 'UnaryExpression') {
        return current.operator !== 'delete' && isPure(current.argument);
    }

    if (!COMPOSED.has(current.type)) {
        return false;
    }

    return ['left', 'right', 'test', 'consequent', 'alternate', 'object', 'property', 'key', 'value', 'argument']
        .map((key) => current[key])
        .concat(current.expressions ?? [], current.elements ?? [], current.properties ?? [])
        .every((child) => child === null || child === undefined || isPure(child));
}

/**
 * Whether a block comment of the file switches off `no-unused-vars` for all of it.
 */
function disablesFileWide(sourceCode) {
    return sourceCode
        .getAllComments()
        .some((comment) => /^\s*eslint-disable\s/.test(comment.value) && UNUSED_RULE.test(comment.value));
}

/**
 * Whether `statement` stands in a `declare global { … }` or `declare module '…' { … }` block, where it declares a type
 * for other files too.
 */
function isInModuleBlock(statement) {
    for (let current = statement.parent; current; current = current.parent) {
        if (current.type === 'TSModuleBlock') {
            return true;
        }
    }

    return false;
}

/**
 * Whether a comment directly above `statement` keeps it unused on purpose, like
 * `// eslint-disable-next-line @typescript-eslint/no-unused-vars`.
 */
function isKeptOnPurpose(sourceCode, statement) {
    return sourceCode.getCommentsBefore(statement).some((comment) => UNUSED_RULE.test(comment.value));
}

/**
 * Whether `variable` is read, written or typed anywhere besides its own declaration, also from inside a function or
 * type it declares, unless that is the function or type referring to itself.
 */
function isReferenced(variable, declaration) {
    return variable.references.some((reference) => {
        const { range } = reference.identifier;
        const inOwnDeclaration = declaration.range[0] <= range[0] && range[1] <= declaration.range[1];

        return !reference.init && !(inOwnDeclaration && SELF_REFERRING.has(declaration.type));
    });
}

/**
 * The `const` or `let` declaration of `definition` when it has a single declarator with a pure initialiser, which
 * goes without changing what the script does. `null` for any other declaration.
 */
function pureDeclarationOf(definition) {
    const declaration = definition.parent;
    const isSingle =
        definition.type === 'Variable' &&
        declaration?.type === 'VariableDeclaration' &&
        declaration.kind !== 'var' &&
        declaration.declarations.length === 1;

    return isSingle && isPure(definition.node.init) ? declaration : null;
}

/**
 * The property of a destructuring like `const { Criteria, Mixin } = Shopware;` that declares `definition`, when each
 * property of it only names what it takes, so one can go alone. `null` for any other declaration.
 */
function plainPropertyOf(definition) {
    const pattern = pureDeclarationOf(definition) && definition.node.id;
    const isPlain =
        pattern?.type === 'ObjectPattern' &&
        !pattern.typeAnnotation &&
        pattern.properties.every(
            (property) => property.type === 'Property' && !property.computed && property.value.type === 'Identifier',
        );

    return isPlain ? pattern.properties.find((property) => property.value === definition.name) : null;
}

/**
 * The statement that declares `definition` when the whole statement goes with it: a function declaration, a type
 * alias or an interface, or a pure `const` or `let` of that name alone. `null` for any other declaration.
 */
function wholeStatementOf(definition) {
    if (definition.type === 'FunctionName' && definition.node.type === 'FunctionDeclaration') {
        return definition.node;
    }

    if (definition.type === 'Type' && LOCAL_TYPES.has(definition.node.type)) {
        return definition.node;
    }

    return pureDeclarationOf(definition) && definition.node.id.type === 'Identifier' ? definition.parent : null;
}

/**
 * The text of an import declaration with only its specifiers besides `unused`, like `import { a } from 'x';`.
 */
function importWithout(sourceCode, statement, unused) {
    const kept = statement.specifiers.filter((specifier) => !unused.includes(specifier));
    const named = kept.filter((specifier) => specifier.type === 'ImportSpecifier').map((s) => sourceCode.getText(s));
    const others = kept.filter((specifier) => specifier.type !== 'ImportSpecifier').map((s) => sourceCode.getText(s));
    const bindings = [...others, ...(named.length > 0 ? [`{ ${named.join(', ')} }`] : [])].join(', ');
    const keyword = statement.importKind === 'type' ? 'import type' : 'import';

    return `${keyword} ${bindings} from ${sourceCode.text.slice(statement.source.range[0], statement.range[1])}`;
}

/**
 * The text of an object pattern with only its properties besides `unused`, on one line or one per line like before.
 */
function patternWithout(sourceCode, pattern, unused) {
    const kept = pattern.properties.filter((property) => !unused.includes(property)).map((p) => sourceCode.getText(p));

    if (pattern.loc.start.line === pattern.loc.end.line) {
        return `{ ${kept.join(', ')} }`;
    }

    const indent = indentAt(sourceCode.text, pattern.properties[0].range[0]);
    const closingIndent = indentAt(sourceCode.text, pattern.range[1] - 1);

    return `{\n${kept.map((property) => `${indent}${property},`).join('\n')}\n${closingIndent}}`;
}

/**
 * The unused parts of one statement, `unusedParts` grouped by statement: whole when all its parts are unused, or
 * else the edit that leaves out the unused ones.
 */
function partsOf(statement, unusedParts, allParts, rebuild) {
    const names = unusedParts.map((part) => (part.local ?? part.value).name);

    if (unusedParts.length === allParts.length) {
        return { statement, names, edit: null };
    }

    return { statement, names, edit: rebuild() };
}

/**
 * The declarations of a script that nothing uses, one entry per statement: `{ statement, names, edit }`. `edit` is
 * `null` when the statement goes as a whole, or else the fix that only leaves out the unused names of an import or a
 * destructuring.
 */
function unusedDeclarations(sourceCode) {
    if (disablesFileWide(sourceCode)) {
        return [];
    }

    const imports = new Map();
    const patterns = new Map();
    const statements = [];

    sourceCode.scopeManager.scopes
        .flatMap((scope) => scope.variables)
        .filter((variable) => variable.defs.length === 1)
        .forEach((variable) => {
            const [definition] = variable.defs;
            const property = plainPropertyOf(definition);

            if (definition.type === 'ImportBinding') {
                if (!isReferenced(variable, definition.node)) {
                    imports.set(definition.parent, [...(imports.get(definition.parent) ?? []), definition.node]);
                }

                return;
            }

            if (property) {
                if (!isReferenced(variable, property)) {
                    patterns.set(definition.parent, [...(patterns.get(definition.parent) ?? []), property]);
                }

                return;
            }

            const statement = wholeStatementOf(definition);
            const isExported = statement?.parent.type.startsWith('Export');

            if (statement && !isExported && !isReferenced(variable, statement)) {
                statements.push({ statement, names: [variable.name], edit: null });
            }
        });

    return [
        ...[...imports].map(([statement, unused]) =>
            partsOf(statement, unused, statement.specifiers, () => ({
                range: statement.range,
                text: importWithout(sourceCode, statement, unused),
            })),
        ),
        ...[...patterns]
            .filter(([statement]) => !statement.parent.type.startsWith('Export'))
            .map(([statement, unused]) => {
                const pattern = statement.declarations[0].id;

                return partsOf(statement, unused, pattern.properties, () => ({
                    range: pattern.range,
                    text: patternWithout(sourceCode, pattern, unused),
                }));
            }),
        ...statements,
    ].filter(({ statement }) => !isKeptOnPurpose(sourceCode, statement) && !isInModuleBlock(statement));
}

module.exports = {
    isPure,
    unusedDeclarations,
};
