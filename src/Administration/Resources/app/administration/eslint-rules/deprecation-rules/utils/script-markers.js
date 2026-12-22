/**
 * @sw-package framework
 *
 * Finds the `@deprecated tag:` markers of a script that tell what a major removes: the comments directly above a
 * branch or a statement, and the doc comment of the member or other declaration the code runs in, which the major
 * deletes as a whole.
 */

const { createJiti } = require('jiti');

// The marker grammar is TypeScript so the public API generator can reuse it, jiti loads it into this CommonJS module.
const { parseMarkers } = createJiti(__filename)('./api-markers.ts');

/** Statements and members a marker of a ternary may go above, the innermost one around the ternary. */
const MARKER_HOLDER = /Statement$|Declaration$|^Property$|^PropertyDefinition$/;

/** Nodes whose doc comment can mark everything inside of them as deprecated, like a method or a constant. */
const DECLARATIONS = new Set([
    'Property',
    'MethodDefinition',
    'PropertyDefinition',
    'FunctionDeclaration',
    'ClassDeclaration',
    'VariableDeclaration',
]);

/** The accessors of a computed written as an object, like `total: { get() {}, set(value) {} }`. */
const COMPUTED_ACCESSORS = new Set([
    'get',
    'set',
]);

/**
 * Whether `node` is a function of any form: a declaration, an expression or an arrow.
 */
function isFunction(node) {
    return ['FunctionExpression', 'ArrowFunctionExpression', 'FunctionDeclaration'].includes(node?.type);
}

/**
 * The versions of the well-formed `@deprecated tag:` markers among `matches`, like `v6.8.0`.
 * `valid-api-markers` reports the malformed ones.
 */
function deprecatedVersions(matches) {
    return matches
        .map((match) => match.marker)
        .filter((marker) => marker?.tag === 'deprecated')
        .map((marker) => marker.version);
}

/**
 * The `@deprecated tag:` versions a comment of a script announces, like `['v6.8.0']`.
 */
function commentMarkerVersions(comment) {
    return deprecatedVersions(parseMarkers(comment.value));
}

/**
 * The comments directly above a script node, or above the export of it.
 */
function leadingComments(sourceCode, node) {
    const commented = node.parent?.type.startsWith('Export') ? node.parent : node;

    return sourceCode.getCommentsBefore(commented);
}

/**
 * The `@deprecated tag:` versions of the comments directly above a script node, or above the export of it.
 */
function leadingMarkerVersions(sourceCode, node) {
    return leadingComments(sourceCode, node).flatMap(commentMarkerVersions);
}

/**
 * The function the script node runs in, `null` at the top level of the file.
 */
function enclosingFunction(node) {
    for (let current = node.parent; current; current = current.parent) {
        if (isFunction(current)) {
            return current;
        }
    }

    return null;
}

/**
 * The declaration whose doc comment describes `fn`: the member of an object or class it is the value of, the
 * function declaration itself, or the variable it initialises. `null` for a callback or another inline function.
 */
function memberOf(fn) {
    const { parent } = fn;

    if (fn.type === 'FunctionDeclaration') {
        return fn;
    }

    if (['Property', 'MethodDefinition', 'PropertyDefinition'].includes(parent.type) && parent.value === fn) {
        return parent;
    }

    return parent.type === 'VariableDeclarator' && parent.init === fn ? parent.parent : null;
}

/**
 * The `@deprecated tag:` versions of the member whose function directly holds `node`, like a method marked
 * `@deprecated tag:v6.8.0`. Empty when `node` runs in a callback or another inline function, or at the top level.
 * The major deletes such a member as a whole, so it removes `node` with it.
 */
function memberMarkerVersions(sourceCode, node) {
    const fn = enclosingFunction(node);
    const member = fn ? memberOf(fn) : null;

    return member ? leadingMarkerVersions(sourceCode, member) : [];
}

/**
 * The computed whose accessor `member` is, like `total` for the `get` of `computed: { total: { get() {} } }`, or else
 * `member` itself. The marker of such an accessor sits on its computed.
 */
function computedOf(member) {
    const accessors = member.parent;
    const computed = accessors?.parent;
    const section = computed?.parent?.parent;
    const isAccessor =
        member.type === 'Property' &&
        COMPUTED_ACCESSORS.has(member.key.name) &&
        computed?.type === 'Property' &&
        computed.value === accessors &&
        section?.type === 'Property' &&
        section.key.name === 'computed';

    return isAccessor ? computed : member;
}

/**
 * The `@deprecated tag:` versions of the member that the function `fn` is, like a method marked
 * `@deprecated tag:v6.8.0`, with a computed's `get` and `set` read as the computed. Empty for a callback.
 */
function functionMarkerVersions(sourceCode, fn) {
    const member = memberOf(fn);

    return member ? leadingMarkerVersions(sourceCode, computedOf(member)) : [];
}

/**
 * The `@deprecated tag:` versions of every declaration around `node`, innermost first, see `DECLARATIONS`, like the
 * member around a callback that holds it, the computed around its `get`, or the class around its method.
 * The major deletes such a declaration as a whole, with everything inside it, so it removes `node` with it.
 */
function enclosingDeclarationMarkerVersions(sourceCode, node) {
    const versions = [];

    for (let current = node.parent; current; current = current.parent) {
        if (DECLARATIONS.has(current.type)) {
            versions.push(...leadingMarkerVersions(sourceCode, current));
        }
    }

    return versions;
}

/**
 * The innermost statement or member around a ternary, `null` when a function comes first, like an arrow body.
 */
function holderOf(ternary) {
    for (let current = ternary.parent; current && !isFunction(current); current = current.parent) {
        if (MARKER_HOLDER.test(current.type)) {
            return current;
        }
    }

    return null;
}

/**
 * The nodes of a script the marker of a branch may go directly above: the `if` or the short-circuit statement itself.
 * A ternary may carry it itself, before its test, or on the innermost statement or member around it.
 * `condition` is the whole condition around a feature check, see `conditionOf()` of `flag-conditions.js`.
 */
function scriptMarkerAnchors(condition) {
    const { parent } = condition;

    if (parent.type !== 'ConditionalExpression') {
        return [parent];
    }

    return [
        parent,
        condition,
        holderOf(parent),
    ].filter(Boolean);
}

/**
 * The `@deprecated tag:` versions of the comments directly above the script branch of `condition` itself, see
 * `scriptMarkerAnchors()`.
 */
function branchMarkerVersions(sourceCode, condition) {
    // A ternary and its test start at the same token unless the test has parentheses, so dedupe the comments.
    const comments = new Set(scriptMarkerAnchors(condition).flatMap((anchor) => leadingComments(sourceCode, anchor)));

    return [...comments].flatMap(commentMarkerVersions);
}

module.exports = {
    isFunction,
    enclosingFunction,
    deprecatedVersions,
    commentMarkerVersions,
    leadingComments,
    leadingMarkerVersions,
    computedOf,
    functionMarkerVersions,
    memberMarkerVersions,
    enclosingDeclarationMarkerVersions,
    scriptMarkerAnchors,
    branchMarkerVersions,
};
