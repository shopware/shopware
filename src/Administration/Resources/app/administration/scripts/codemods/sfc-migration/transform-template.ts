/**
 * @sw-package framework
 */

/**
 * Converts the twig template into Vue markup. The Administration's twig only ever uses `{% block %}`,
 * `{% parent %}` and `{# comments #}` (checked over all 994 templates), so this is a handful of text
 * replacements; any other twig is a blocker, never a guess.
 *
 * Then the markup passes run in order: hoist named slots out of blocks, refuse slots a block would swallow,
 * move root comments out of the template, reconnect `v-if` chains split by a block, and count the roots last,
 * because the guards the reconnection inserts are roots of their own.
 * The `:data` binding of `<sw-block>` belongs to the Shopware setup transform and is never written here.
 */

import { assertBlockSlots } from './assert-block-slots';
import { assertSingleRoot } from './assert-single-root';
import { hoistBlockSlots } from './hoist-block-slots';
import { moveRootTwigCommentsOutOfTemplate, TWIG_COMMENT_MARKER } from './move-root-comments';
import { normalizeCrossBlockConditionals } from './normalize-cross-block-conditionals';

type TemplateResult = {
    template: string | null;
    blockers: string[];
    /** Reasons the template still converts but the draft needs a look; they downgrade it to partial. */
    warnings?: string[];
    /** Root Twig comments preserved outside `<template>`, where they do not become rendered roots. */
    sfcComments?: string[];
};

const ESLINT_BLOCK_DISABLE =
    /[^\S\n]*<!--\s*eslint-disable(?:-next-line)?\s+sw-deprecation-rules\/no-twigjs-blocks\s*-->\n?/g;
const TWIG_COMMENT = /\{#([\s\S]*?)#\}/g;
// `-->` and `--!>` both close an HTML comment, so a twig comment containing one would spill its tail into the
// rendered markup, which Vue accepts. Splitting the dashes from the `>` is the smallest edit that prevents it.
const HTML_COMMENT_END = /--!?>/g;
const TWIG_BLOCK_START = /\{%-?\s*block\s+([\w-]+)\s*-?%\}/g;
const TWIG_BLOCK_END = /\{%-?\s*endblock\s*-?%\}/g;
const TWIG_PARENT = /\{\{\s*parent\(\)\s*\}\}|\{%-?\s*parent\s*-?%\}/g;
const TWIG_PARENT_BLOCKER = '{% parent %} needs override output (the codemod only writes base components)';

/** A twig comment body as HTML comment text that cannot terminate the comment before its end. */
function commentText(body: string): string {
    return body.replace(HTML_COMMENT_END, (terminator) => `-- ${terminator.slice(2)}`);
}

function transformTemplate(twig: string): TemplateResult {
    // `{% parent %}` only means something in an override, and the codemod writes base components only.
    // `.match()`, because `.test()` on a global regex carries `lastIndex` from one call to the next.
    if (twig.match(TWIG_PARENT)) {
        return { template: null, blockers: [TWIG_PARENT_BLOCKER] };
    }

    const template = twig
        .replace(ESLINT_BLOCK_DISABLE, '')
        .replace(TWIG_COMMENT, (_match, body: string) => `<!--${TWIG_COMMENT_MARKER}${commentText(body)}-->`)
        .replace(TWIG_BLOCK_START, '<sw-block name="$1">')
        .replace(TWIG_BLOCK_END, '</sw-block>');

    const leftoverTwig = template.match(/\{[%#][^\n]*/);

    if (leftoverTwig) {
        return { template: null, blockers: [`unsupported twig syntax: ${leftoverTwig[0].trim()}`] };
    }

    const hoisted = hoistBlockSlots(template);

    if (hoisted.blockers.length > 0) {
        return { template: null, blockers: hoisted.blockers };
    }

    const slotBlockers = assertBlockSlots(hoisted.template);

    if (slotBlockers.length > 0) {
        return { template: null, blockers: slotBlockers };
    }

    const rooted = moveRootTwigCommentsOutOfTemplate(hoisted.template);
    const normalized = normalizeCrossBlockConditionals(rooted.template);

    if (normalized.template === null) {
        return normalized;
    }

    const warnings = assertSingleRoot(rooted.template, normalized.template);

    return {
        template: [...warnings.map(templateTodo), normalized.template].join('\n'),
        blockers: normalized.blockers,
        warnings,
        sfcComments: rooted.sfcComments,
    };
}

/** A template-level note, in the same shape the script transform uses for its own TODOs. */
function templateTodo(warning: string): string {
    return `<!-- TODO(sfc-migration) VERIFY: ${warning}. Give the twig a single top-level block to restore it. -->`;
}

export { transformTemplate, TWIG_PARENT_BLOCKER, type TemplateResult };
