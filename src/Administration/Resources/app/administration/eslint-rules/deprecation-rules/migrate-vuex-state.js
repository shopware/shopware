/**
 * @sw-package framework
 *
 * Upgrade codemod `vuex-migration`, for the Vuex modules an extension registers itself. The runner passes the
 * extension's source folders as `sourceDirectories`, and `upgrade-helpers/vuex-index.js` reads them once to decide
 * every module as a whole: a module can only move to Pinia when every use of it can.
 *
 * A module that can move becomes a Pinia store in every file at once, see `upgrade-helpers/vuex-rewrite.js`.
 *
 * A module that cannot move stays on Vuex, which keeps working on 6.7. Every spot of it gets a comment:
 * - where something blocks the module, the reason and that a rerun moves the module once it is fixed;
 * - every other use of the module, the first blocker, the file it sits in and the code the spot becomes.
 * A rerun replaces or removes these comments, so a second run changes nothing.
 */

const path = require('path');
const { shopwareAliases } = require('./upgrade-helpers/global-calls');
const {
    todoTag,
    isTwigFile,
    wrapComment,
    lineStartIndex,
    indentationAt,
    templateLineStart,
    splitsScriptToken,
} = require('./upgrade-helpers/todo-comment');
const { componentHelperDeclarators, scriptSpots } = require('./upgrade-helpers/vuex-access');
const { anchorsOf } = require('./upgrade-helpers/vuex-anchor');
const { readDefinition, usesOf } = require('./upgrade-helpers/vuex-definition');
const { getVuexIndex } = require('./upgrade-helpers/vuex-index');
const {
    aliasEdits,
    applyEdits,
    componentHelperEdits,
    definitionEdits,
    overlaps,
    spotEdits,
} = require('./upgrade-helpers/vuex-rewrite');

const ID = 'vuex-migration';
const TAG = todoTag(ID);
const COMMENT_LINE = /^[ \t]*(?:\/\/|\{#|<!--|\/\*|\*)/;
const MAX_REPLACEMENT_LENGTH = 120;

/**
 * The comment lines with the `vuex-migration` tag directly above the line that starts at `lineStart`, as
 * `{ start, end, text }` with `end` after the line break.
 */
function ownCommentsAbove(text, lineStart) {
    const found = [];
    let start = lineStart;

    while (start > 0) {
        const previous = lineStartIndex(text, start - 1);
        const line = text.slice(previous, start - 1);

        if (!COMMENT_LINE.test(line)) {
            break;
        }

        if (line.includes(TAG)) {
            found.unshift({ start: previous, end: start, text: line.trim() });
        }

        start = previous;
    }

    return found;
}

/**
 * The code a spot of a blocked module becomes once the module moves, on one line, or `null` when it is too long to
 * read in a comment.
 */
function replacementOf(spot, module, sourceCode) {
    const edits = spotEdits(spot, module, sourceCode);

    if (edits.length === 0) {
        return null;
    }

    const start = Math.min(spot.node.range[0], ...edits.map(({ range }) => range[0]));
    const end = Math.max(spot.node.range[1], ...edits.map(({ range }) => range[1]));
    const code = applyEdits(sourceCode.text.slice(start, end), start, edits)
        .replace(/^[ \t]*\/\/[^\n]*\n/gm, '')
        .replace(/\s+/g, ' ')
        .trim();

    return code.length > MAX_REPLACEMENT_LENGTH ? null : code;
}

/** `swA`, `swA and swB`, `swA, swB and swC`. */
function listOf(names) {
    return names.length < 2 ? names.join('') : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}

module.exports = {
    meta: {
        type: 'problem',
        fixable: 'code',
        docs: { description: 'Moves the Vuex modules of the extension to Pinia, or explains why one cannot move.' },
        schema: [
            {
                type: 'object',
                properties: { sourceDirectories: { type: 'array', items: { type: 'string' } } },
                additionalProperties: false,
            },
        ],
    },
    create(context) {
        const directories = context.options[0]?.sourceDirectories ?? [];
        const index = directories.length > 0 ? getVuexIndex(directories) : null;

        if (!index || index.modules.size === 0) {
            return {};
        }

        const sourceCode = context.sourceCode;
        const text = sourceCode.text;
        const file = path.resolve(context.physicalFilename ?? context.filename);
        const isTwig = isTwigFile(context);
        const hasTemplate = isTwig || file.endsWith('.vue');
        const relative = (target) =>
            path
                .relative(context.cwd ?? process.cwd(), target)
                .split(path.sep)
                .join('/');
        const lines = new Map();
        const blocked = [...index.modules.values()].filter((module) => module.blockers.length > 0);

        /** The comments planned for the line that holds `offset`, keyed by the line start. */
        const lineAt = (offset, scope) => {
            const lineStart = scope === 'template' ? templateLineStart(sourceCode, offset) : lineStartIndex(text, offset);

            if (!lines.has(lineStart)) {
                lines.set(lineStart, { lineStart, offset, scope, explanations: new Map(), references: new Map() });
            }

            return lines.get(lineStart);
        };

        const explain = (offset, scope, ids, reason) => {
            const names = listOf(ids);
            const message =
                ids.length === 1
                    ? `${names} stays on Vuex because ${reason}. Fix this, then run the upgrade again to move ${names} to Pinia.`
                    : `The Vuex modules ${names} stay on Vuex because ${reason}. Fix this, then run the upgrade again to move them to Pinia.`;
            const line = lineAt(offset, scope);

            ids.forEach((id) => line.explanations.set(`${id}:${message}`, { id, message }));
        };

        const reference = (offset, module, replacement = null) => {
            const line = lineAt(offset, 'script');

            if (module.blockers.length === 0) {
                return;
            }

            const [first, ...others] = module.blockers;
            const more = others.length > 0 ? ` and ${others.length} more ${others.length === 1 ? 'place' : 'places'}` : '';
            const outcome = replacement ? ` and turns this into ${replacement}` : '';
            const message =
                `${module.id} stays on Vuex because ${first.reason}, see ${relative(first.file)}${more}. ` +
                `Once that is fixed, running the upgrade again moves ${module.id} to Pinia${outcome}.`;

            line.references.set(module.id, message);
        };

        /** The edits that move the modules without blockers to Pinia, as far as this file holds them. */
        const rewrites = [];

        const rewrite = () => {
            const aliases = shopwareAliases(sourceCode.ast);
            const anchors = anchorsOf(sourceCode.ast, text);
            const rewritten = new Set();

            for (const spot of scriptSpots(sourceCode.ast, aliases)) {
                const module = spot.module === null ? null : index.modules.get(spot.module);

                if (!module) {
                    continue;
                }

                if (module.blockers.length > 0) {
                    reference(spot.node.range[0], module, replacementOf(spot, module, sourceCode));
                    continue;
                }

                reference(spot.node.range[0], module);
                rewrites.push(...spotEdits(spot, module, sourceCode));
                rewritten.add(spot.kind === 'map' ? spot.node.callee : spot.root);
            }

            for (const module of index.modules.values()) {
                const node = module.definition?.file === file ? anchors.nodeOf(module.definition.anchor) : null;

                if (!node) {
                    continue;
                }

                reference(node.range[0], module);

                if (module.blockers.length === 0) {
                    rewrites.push(...definitionEdits(sourceCode, node, readDefinition(node), module.id, usesOf));
                }
            }

            rewrites.push(
                ...aliasEdits(sourceCode, aliases, rewritten),
                ...componentHelperEdits(sourceCode, componentHelperDeclarators(sourceCode.ast), rewritten),
            );
        };

        const plan = () => {
            const anchors = anchorsOf(sourceCode.ast, text);
            const here = (found) => found.file === file && (found.template ? hasTemplate : !isTwig);
            const offsetOf = (found) => anchors.offsetOf(found.anchor);

            if (!isTwig) {
                rewrite();
            }

            for (const found of index.blockersOfAll.filter(here)) {
                const offset = offsetOf(found);

                if (offset !== null) {
                    explain(
                        offset,
                        found.template ? 'template' : 'script',
                        blocked.map((module) => module.id),
                        found.reason,
                    );
                }
            }

            for (const module of blocked) {
                for (const found of module.blockers.filter(
                    (candidate) => here(candidate) && !index.blockersOfAll.includes(candidate),
                )) {
                    const offset = offsetOf(found);

                    if (offset !== null) {
                        explain(offset, found.template ? 'template' : 'script', [module.id], found.reason);
                    }
                }
            }
        };

        const report = (line) => {
            const explained = new Set([...line.explanations.values()].map(({ id }) => id));
            const wanted = [
                ...new Set([
                    ...[...line.explanations.values()].map(({ message }) => message),
                    ...[...line.references].filter(([id]) => !explained.has(id)).map(([, message]) => message),
                ]),
            ];
            const syntax = line.scope === 'script' ? 'script' : isTwig ? 'twig' : 'vue';
            const wantedLines = wanted.map((message) => wrapComment(syntax, `${TAG}: ${message}`));
            const existing = ownCommentsAbove(text, line.lineStart);
            const upToDate =
                existing.length === wantedLines.length &&
                existing.every((comment, position) => comment.text === wantedLines[position]);
            const loc = sourceCode.getLocFromIndex(line.offset);
            const message = wanted[0] ?? 'Removes a vuex-migration comment that no longer applies.';

            if (upToDate) {
                if (explained.size > 0) {
                    context.report({ loc, message });
                }

                return;
            }

            if (line.scope === 'script' && wantedLines.length > 0 && splitsScriptToken(sourceCode, line.lineStart)) {
                context.report({ loc, message });

                return;
            }

            if (wantedLines.length === 0 && rewrites.length > 0) {
                rewrites.push(...existing.map((comment) => ({ range: [comment.start, comment.end], text: '' })));

                return;
            }

            const indentation = indentationAt(text, line.lineStart);

            context.report({
                loc,
                message,
                fix: (fixer) => [
                    ...existing.map((comment) => fixer.removeRange([comment.start, comment.end])),
                    fixer.insertTextBeforeRange(
                        [line.lineStart, line.lineStart],
                        wantedLines.map((comment) => `${indentation}${comment}\n`).join(''),
                    ),
                ],
            });
        };

        /** Moves the modules of this file in one fix, so ESLint never applies half of a module's rewrite. */
        const reportRewrites = () => {
            if (rewrites.length === 0) {
                return;
            }

            const loc = sourceCode.getLocFromIndex(Math.min(...rewrites.map(({ range }) => range[0])));
            const message = 'Moves the Vuex modules of this file to Pinia stores.';

            if (overlaps(rewrites)) {
                context.report({
                    loc,
                    message: `${message} The codemod could not combine its edits, so move them by hand.`,
                });

                return;
            }

            context.report({
                loc,
                message,
                fix: (fixer) => rewrites.map(({ range, text: replacement }) => fixer.replaceTextRange(range, replacement)),
            });
        };

        return {
            'Program:exit'() {
                plan();
                [...lines.values()].sort((a, b) => a.lineStart - b.lineStart).forEach(report);
                reportRewrites();
            },
        };
    },
};
