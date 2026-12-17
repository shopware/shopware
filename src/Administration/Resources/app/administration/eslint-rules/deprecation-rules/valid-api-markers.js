/**
 * @sw-package framework
 *
 * Reports `@deprecated`, `@bc-change` and `@experimental` markers that are not well-formed, near misses of their
 * tag names, and, with the option `liveVersion`, markers whose version is released already.
 * A malformed marker would otherwise stay a plain comment, and the change it announces would surface as an
 * unannounced break. See `technical-docs/11-code-quality/03-public-api-snapshot.md`.
 */

const { createJiti } = require('jiti');

// The grammar is TypeScript so the public API generator can reuse it, jiti loads it into this CommonJS plugin.
const { parseMarkers, parseTemplateMarkers } = createJiti(__filename)('./utils/api-markers.ts');

// `//`, `/*` and a `#!` shebang all open with two characters
const COMMENT_OPENER_LENGTH = 2;

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',
        docs: {
            description: 'API markers have to follow the marker grammar',
            recommended: true,
        },
        schema: [
            {
                type: 'object',
                properties: {
                    // The Shopware version that is live, like `6.7.9999999-dev`
                    liveVersion: { type: 'string' },
                },
                additionalProperties: false,
            },
        ],
    },
    create(context) {
        const sourceCode = context.sourceCode;
        const { liveVersion } = context.options[0] ?? {};

        function report(matches, textStart) {
            matches.forEach((match) => {
                const start = textStart + match.offset;

                (match.errors ?? []).forEach((message) => {
                    context.report({
                        loc: {
                            start: sourceCode.getLocFromIndex(start),
                            end: sourceCode.getLocFromIndex(start + match.length),
                        },
                        message,
                    });
                });
            });
        }

        return {
            Program() {
                sourceCode.getAllComments().forEach((comment) => {
                    report(parseMarkers(comment.value, liveVersion), comment.range[0] + COMMENT_OPENER_LENGTH);
                });

                // vue-eslint-parser keeps Twig comments as plain text, so they are only visible in the source text
                const template = sourceCode.ast.templateBody;

                if (template) {
                    report(
                        parseTemplateMarkers(sourceCode.text.slice(...template.range), liveVersion),
                        template.range[0],
                    );
                }
            },
        };
    },
};
