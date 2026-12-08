/**
 * @sw-package framework
 */

/**
 * A Twig comment rendered no node, but at the template root an HTML comment is a (development-only) root of
 * its own. So root Twig comments move outside `<template>`, where they stay in the source without rendering.
 * The marker tells them apart from authored HTML comments, which stay where they are; nested Twig comments
 * only lose the marker.
 */

import { NodeTypes } from '@vue/compiler-dom';
import type { CommentNode } from '@vue/compiler-dom';
import MagicString from 'magic-string';
import { parseTemplate } from './template-ast';

const TWIG_COMMENT_MARKER = '__sfc_migration_twig_comment__';
const MARKED_COMMENT_START = `<!--${TWIG_COMMENT_MARKER}`;

type RootCommentsResult = {
    template: string;
    sfcComments: string[];
};

function restoreTwigComment(comment: string): string {
    return comment.replaceAll(MARKED_COMMENT_START, '<!--');
}

function moveRootTwigCommentsOutOfTemplate(template: string): RootCommentsResult {
    const root = parseTemplate(template);

    if (root === null) {
        return { template: restoreTwigComment(template), sfcComments: [] };
    }

    const comments = root.children.filter(
        (child): child is CommentNode => child.type === NodeTypes.COMMENT && child.content.startsWith(TWIG_COMMENT_MARKER),
    );
    const output = new MagicString(template);

    for (const comment of comments) {
        output.remove(comment.loc.start.offset, comment.loc.end.offset);
    }

    return {
        template: restoreTwigComment(output.toString()),
        sfcComments: comments.map((comment) =>
            restoreTwigComment(template.slice(comment.loc.start.offset, comment.loc.end.offset)),
        ),
    };
}

export { moveRootTwigCommentsOutOfTemplate, TWIG_COMMENT_MARKER, type RootCommentsResult };
