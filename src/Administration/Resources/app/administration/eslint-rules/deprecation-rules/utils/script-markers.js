/**
 * @sw-package framework
 *
 * Finds the `@deprecated tag:` markers of a script that tell what a major removes: the comments directly above a
 * branch or a statement, and the doc comment of the member the code runs in, which the major deletes as a whole.
 */

const { createJiti } = require('jiti');

// The marker grammar is TypeScript so the public API generator can reuse it, jiti loads it into this CommonJS module.
const { parseMarkers } = createJiti(__filename)('./api-markers.ts');

/** Statements and members a marker of a ternary goes above, the innermost one around the ternary. */
const MARKER_HOLDER = /Statement$|Declaration$|^Property$|^PropertyDefinition$/;

/**
 * Whether `node` is a function of any form: a declaration, an expression or an arrow.
 */
function isFunction(node) {
    return ['FunctionExpression', 'ArrowFunctionExpression', 'FunctionDeclaration'].includes(node.type);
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
 * The `@deprecated tag:` versions of the comments directly above a script node, or above the export of it.
 */
function leadingMarkerVersions(sourceCode, node) {
    const commented = node.parent?.type.startsWith('Export') ? node.parent : node;

    return sourceCode.getCommentsBefore(commented).flatMap(commentMarkerVersions);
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
 * The `@deprecated tag:` versions of the member that the function `fn` is, like a method marked
 * `@deprecated tag:v6.8.0`. Empty for a callback or another inline function.
 */
function functionMarkerVersions(sourceCode, fn) {
    const member = memberOf(fn);

    return member ? leadingMarkerVersions(sourceCode, member) : [];
}

/**
 * The `@deprecated tag:` versions of the member whose function directly holds `node`, like a method marked
 * `@deprecated tag:v6.8.0`. Empty when `node` runs in a callback or another inline function, or at the top level.
 * The major deletes such a member as a whole, so it removes `node` with it.
 */
function memberMarkerVersions(sourceCode, node) {
    const fn = enclosingFunction(node);

    return fn ? functionMarkerVersions(sourceCode, fn) : [];
}

/**
 * The node of a script the marker of a branch goes above: the `if` or the short-circuit statement itself, and for a
 * ternary the innermost statement or member around it. A ternary in an arrow body carries the marker itself.
 * `condition` is the whole condition around a feature check, see `conditionOf()` of `flag-conditions.js`.
 */
function scriptMarkerAnchor(condition) {
    const { parent } = condition;

    if (parent.type !== 'ConditionalExpression') {
        return parent;
    }

    for (let current = parent.parent; current; current = current.parent) {
        if (isFunction(current)) {
            return parent;
        }

        if (MARKER_HOLDER.test(current.type)) {
            return current;
        }
    }

    return parent;
}

module.exports = {
    isFunction,
    deprecatedVersions,
    commentMarkerVersions,
    leadingMarkerVersions,
    functionMarkerVersions,
    memberMarkerVersions,
    scriptMarkerAnchor,
};
