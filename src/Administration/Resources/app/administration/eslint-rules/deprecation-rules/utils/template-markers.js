/**
 * @sw-package framework
 *
 * Finds the `@deprecated tag:` markers of a template that tell what a major removes: the Twig and HTML comments
 * directly above an element, like `{# @deprecated tag:v6.8.0 - Remove `@loading-change`. #}`.
 */

const { createJiti } = require('jiti');
const { deprecatedVersions } = require('./script-markers');

// The marker grammar is TypeScript so the public API generator can reuse it, jiti loads it into this CommonJS module.
const { parseTemplateMarkers } = createJiti(__filename)('./api-markers.ts');

/** A Twig or an HTML comment of a template. It ends at the first close marker, without backtracking. */
const TEMPLATE_COMMENT = /\{#(?:[^#]|#(?!\}))*#\}|<!--(?:[^-]|-(?!->))*-->/g;

/** A name a marker quotes in backticks, like `` `:rule-filter` ``. */
const QUOTED_NAME = /`([^`]+)`/g;

/**
 * Where the Twig and HTML comments right before `offset` start, with only whitespace between them.
 * `offset` itself when no comment stands right before it.
 */
function commentRunStart(text, offset) {
    let start = offset;

    for (;;) {
        const before = text.slice(0, start).trimEnd();
        const opener = before.endsWith('#}') ? '{#' : before.endsWith('-->') ? '<!--' : null;
        const openerStart = opener ? before.lastIndexOf(opener) : -1;

        if (openerStart < 0) {
            return start;
        }

        start = openerStart;
    }
}

/**
 * The Twig and HTML comments directly above `offset` of a template, as `{ start, end, text, versions, names }`:
 * the range of each comment, its text, the versions of its well-formed `@deprecated tag:` markers and the names it
 * quotes in backticks. Use it to change or remove a marker, `templateMarkersAbove()` to read one.
 */
function templateCommentsAbove(text, offset) {
    const start = commentRunStart(text, offset);
    const run = text.slice(start, offset);

    return [...run.matchAll(TEMPLATE_COMMENT)].map(({ 0: comment, index }) => ({
        start: start + index,
        end: start + index + comment.length,
        text: comment,
        versions: deprecatedVersions(parseTemplateMarkers(comment)),
        names: [...comment.matchAll(QUOTED_NAME)].map(([, name]) => name),
    }));
}

/**
 * The well-formed `@deprecated tag:` markers of the comments directly above `offset` of a template, as
 * `{ version, names }` with the names their comment quotes in backticks. Use it for the marker above an element.
 *
 * @example
 * // {# @deprecated tag:v6.8.0 - Remove `@loading-change`. #}
 * templateMarkersAbove(text, element.range[0]); // [{ version: 'v6.8.0', names: ['@loading-change'] }]
 */
function templateMarkersAbove(text, offset) {
    return templateCommentsAbove(text, offset).flatMap(({ versions, names }) =>
        versions.map((version) => ({ version, names })),
    );
}

/**
 * The node of a template the marker of a branch goes above: the element whose attribute holds the condition, or the
 * interpolation that holds it. `condition` is the whole condition around a feature check, see `conditionOf()` of
 * `flag-conditions.js`.
 */
function templateMarkerAnchor(condition) {
    for (let current = condition.parent; current; current = current.parent) {
        if (current.type === 'VAttribute') {
            return current.parent.parent;
        }

        if (current.type === 'VExpressionContainer' && current.parent?.type === 'VElement') {
            return current;
        }
    }

    return condition;
}

module.exports = {
    TEMPLATE_COMMENT,
    templateCommentsAbove,
    templateMarkersAbove,
    templateMarkerAnchor,
};
