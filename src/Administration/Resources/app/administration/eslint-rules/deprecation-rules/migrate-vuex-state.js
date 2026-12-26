/**
 * @sw-package framework
 *
 * Upgrade codemod `vuex-migration`, for the Vuex modules an extension registers itself. The runner passes the
 * extension's source folders as `sourceDirectories`, and `upgrade-helpers/vuex-index.js` reads them once to decide
 * every module as a whole: a module can only move to Pinia when every use of it can.
 *
 * A module that cannot move stays on Vuex, which keeps working on 6.7. Every spot of it gets a comment:
 * - where something blocks the module, the reason and that a rerun moves the module once it is fixed;
 * - every other use of the module, the first blocker and the file it sits in.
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
const { scriptSpots } = require('./upgrade-helpers/vuex-access');
const { anchorsOf } = require('./upgrade-helpers/vuex-anchor');
const { getVuexIndex } = require('./upgrade-helpers/vuex-index');

const ID = 'vuex-migration';
const TAG = todoTag(ID);
const COMMENT_LINE = /^[ \t]*(?:\/\/|\{#|<!--|\/\*|\*)/;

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

/** `swA`, `swA and swB`, `swA, swB and swC`. */
function listOf(names) {
    return names.length < 2 ? names.join('') : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}

module.exports = {
    meta: {
        type: 'problem',
        fixable: 'code',
        docs: { description: 'Explains why a Vuex module of the extension cannot move to Pinia.' },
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

        const reference = (offset, module) => {
            const line = lineAt(offset, 'script');

            if (module.blockers.length === 0) {
                return;
            }

            const [first, ...others] = module.blockers;
            const more = others.length > 0 ? ` and ${others.length} more ${others.length === 1 ? 'place' : 'places'}` : '';
            const message =
                `${module.id} stays on Vuex because ${first.reason}, see ${relative(first.file)}${more}. ` +
                `Once that is fixed, running the upgrade again moves ${module.id} to Pinia.`;

            line.references.set(module.id, message);
        };

        const plan = () => {
            const anchors = anchorsOf(sourceCode.ast, text);
            const here = (found) => found.file === file && (found.template ? hasTemplate : !isTwig);
            const offsetOf = (found) => anchors.offsetOf(found.anchor);

            if (!isTwig) {
                for (const spot of scriptSpots(sourceCode.ast, shopwareAliases(sourceCode.ast))) {
                    const module = spot.module === null ? null : index.modules.get(spot.module);

                    if (module) {
                        reference(spot.node.range[0], module);
                    }
                }

                for (const module of index.modules.values()) {
                    const offset = module.definition?.file === file ? offsetOf(module.definition) : null;

                    if (offset !== null) {
                        reference(offset, module);
                    }
                }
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

        return {
            'Program:exit'() {
                plan();
                [...lines.values()].sort((a, b) => a.lineStart - b.lineStart).forEach(report);
            },
        };
    },
};
