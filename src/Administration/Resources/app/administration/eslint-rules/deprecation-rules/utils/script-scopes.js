/**
 * @sw-package framework
 *
 * Tells where code of a script runs relative to a major: whether the major removes it with a branch or a marked
 * declaration, and whether it runs inside a silence of that major, so a deprecation it reports stays quiet.
 */

const { createJiti } = require('jiti');
const { majorVersionOf, removingMajors } = require('./flag-conditions');
const { isAtOrBefore } = require('./deprecation-index');
const { isFunction, deprecatedVersions, leadingMarkerVersions, functionMarkerVersions } = require('./script-markers');

// The marker grammar is TypeScript so the public API generator can reuse it, jiti loads it into this CommonJS module.
const { parseMarkers } = createJiti(__filename)('./api-markers.ts');

/** The array methods that run their callback before they return, so a silence around them covers it. */
const SYNC_CALLBACK_METHODS = new Set([
    'every',
    'filter',
    'find',
    'findIndex',
    'findLast',
    'findLastIndex',
    'flatMap',
    'forEach',
    'map',
    'reduce',
    'reduceRight',
    'some',
    'sort',
]);

/** Nodes whose doc comment can mark everything inside of them as deprecated, like a method or a constant. */
const DECLARATIONS = new Set([
    'Property',
    'MethodDefinition',
    'PropertyDefinition',
    'FunctionDeclaration',
    'ClassDeclaration',
    'VariableDeclaration',
]);

/**
 * Whether one of `majors` removes code before or with the major `version`, so a use of `version` never runs there.
 */
function isRemovedBy(majors, version) {
    return majors.some((major) => isAtOrBefore(major, version));
}

/**
 * The text of an identifier or a chain of non-computed members, like `Shopware.Utils`. `null` for anything else.
 */
function staticName(node) {
    if (node.type === 'Identifier') {
        return node.name;
    }

    if (node.type !== 'MemberExpression' || node.computed || node.property.type !== 'Identifier') {
        return null;
    }

    const object = staticName(node.object);

    return object === null ? null : `${object}.${node.property.name}`;
}

/**
 * The string a call passes first, like `'orderService'` of `Shopware.Service('orderService')`. `null` otherwise.
 */
function firstStringArgument(call) {
    const [argument] = call.arguments;

    return argument?.type === 'Literal' && typeof argument.value === 'string' ? argument.value : null;
}

/**
 * The major whose deprecations a `Feature.silence()` callback silences, `null` for any other function.
 */
function silencedMajorOf(fn) {
    const call = fn.parent;
    const isCallback = call?.type === 'CallExpression' && call.arguments[1] === fn;
    const callee = isCallback && call.callee.type === 'MemberExpression' ? staticName(call.callee) : null;
    const flag = callee?.endsWith('Feature.silence') ? firstStringArgument(call) : null;

    return flag ? majorVersionOf(flag) : null;
}

/**
 * Whether `fn` runs before the call it is passed to returns: a `Feature.silence()` callback or one of an array method.
 */
function isSyncCallback(fn) {
    const call = fn.parent;
    const isArgument = call?.type === 'CallExpression' && call.arguments.includes(fn);
    const method = isArgument && call.callee.type === 'MemberExpression' ? call.callee.property.name : null;

    return SYNC_CALLBACK_METHODS.has(method) || silencedMajorOf(fn) !== null;
}

/**
 * Whether a statement or a block ends by leaving its function, so nothing after it runs.
 */
function endsWithExit(statement) {
    if (statement?.type === 'BlockStatement') {
        return endsWithExit(statement.body.at(-1));
    }

    return statement?.type === 'ReturnStatement' || statement?.type === 'ThrowStatement';
}

/**
 * Whether `earlier` sits in a block of `fn` that leaves the function and does not hold `node`, like an `await` in
 * `if (list) { await load(); return; }` before `node`, so the path to `node` never passes `earlier`.
 */
function exitsBefore(earlier, node, fn) {
    for (let current = earlier.parent; current && current !== fn; current = current.parent) {
        const holdsNode = current.range[0] <= node.range[0] && node.range[1] <= current.range[1];

        if (holdsNode) {
            return false;
        }

        if (endsWithExit(current)) {
            return true;
        }
    }

    return false;
}

/**
 * Whether `fn` waits for an `await` before it reaches `node`, which ends the silence of its caller.
 */
function awaitsBefore(sourceCode, fn, node) {
    const pending = [fn.body];

    while (pending.length > 0) {
        const current = pending.pop();
        const awaitedBefore = current.type === 'AwaitExpression' && current.range[1] <= node.range[0];
        const loopsBefore = current.type === 'ForOfStatement' && current.await && current.range[0] < node.range[0];

        if ((awaitedBefore || loopsBefore) && !exitsBefore(current, node, fn)) {
            return true;
        }

        (sourceCode.visitorKeys[current.type] ?? [])
            .flatMap((key) => current[key])
            .filter((child) => typeof child?.type === 'string' && !isFunction(child))
            .forEach((child) => pending.push(child));
    }

    return false;
}

/**
 * The `@deprecated tag:` versions of the member that `fn` is, also for the accessor of a marked computed.
 */
function memberVersionsOf(sourceCode, fn) {
    const property = fn.parent;
    const computed = property?.type === 'Property' && property.parent?.parent;
    const isAccessor = ['get', 'set'].includes(property?.key?.name) && computed?.type === 'Property';

    return isAccessor ? leadingMarkerVersions(sourceCode, computed) : functionMarkerVersions(sourceCode, fn);
}

/**
 * The `@deprecated tag:` versions of the file header, the doc comment with `@sw-package` at the top of the file,
 * which marks the whole file.
 */
function fileMarkerVersions(sourceCode) {
    const { comments, body } = sourceCode.ast;
    const [first] = comments;
    const isTop = first !== undefined && (body.length === 0 || first.range[1] <= body[0].range[0]);
    const isHeader = isTop && first.value.includes('@sw-package');

    return isHeader ? deprecatedVersions(parseMarkers(first.value)) : [];
}

/**
 * The majors that remove `node` from a script: a branch of their flag, or a declaration around it with their
 * `@deprecated tag:` marker, which the major deletes as a whole.
 */
function scriptRemovingMajors(sourceCode, node) {
    const majors = [...removingMajors(node)];

    for (let current = node.parent; current; current = current.parent) {
        if (DECLARATIONS.has(current.type)) {
            majors.push(...leadingMarkerVersions(sourceCode, current));
        }
    }

    return majors;
}

/**
 * Whether a use of the major `version` at `node` runs silenced: synchronously inside a `Feature.silence()` callback
 * of that major, or in the body of a member marked deprecated for it, whose caller silences it. Either ends at the
 * first `await` or at a callback that runs later, like the one of a `.then()`.
 */
function isScriptSilenced(sourceCode, node, version) {
    for (let current = node.parent; current; current = current.parent) {
        if (!isFunction(current)) {
            continue;
        }

        if (silencedMajorOf(current) === version || memberVersionsOf(sourceCode, current).includes(version)) {
            return !awaitsBefore(sourceCode, current, node);
        }

        if (!isSyncCallback(current) || awaitsBefore(sourceCode, current, node)) {
            return false;
        }
    }

    return false;
}

module.exports = {
    isRemovedBy,
    staticName,
    firstStringArgument,
    fileMarkerVersions,
    scriptRemovingMajors,
    isScriptSilenced,
};
