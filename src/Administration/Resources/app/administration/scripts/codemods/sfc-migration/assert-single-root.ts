/**
 * @sw-package framework
 */

/**
 * Did the block conversion cost the component its single root? A `{% block %}` emitted no node, a `<sw-block>`
 * does, so two blocks side by side make a component multi-root: callers lose their fallthrough attributes and
 * `$el` becomes a text anchor, which breaks `v-popover`, `v-tooltip` and every caller measuring it.
 * Only the change matters: a template that already had several roots loses nothing.
 */

import { NodeTypes } from '@vue/compiler-dom';
import type { TemplateChildNode } from '@vue/compiler-dom';
import { isConvertedBlock, parseTemplate } from './template-ast';

const MULTI_ROOT =
    'the twig blocks make the component multi-root, so callers lose the attributes they pass and `$el` is no longer an element';

/** Whitespace and comments render no root: the production compiler drops comments outright. */
function isSignificant(node: TemplateChildNode): boolean {
    if (node.type === NodeTypes.COMMENT) {
        return false;
    }

    return !(node.type === NodeTypes.TEXT && node.content.trim() === '');
}

function hasContinuationDirective(node: TemplateChildNode): boolean {
    return (
        node.type === NodeTypes.ELEMENT &&
        node.props.some((prop) => prop.type === NodeTypes.DIRECTIVE && (prop.name === 'else' || prop.name === 'else-if'))
    );
}

/** How many roots a list renders; a `v-if` chain renders one branch, so its continuations do not count. */
function rootCount(children: TemplateChildNode[]): number {
    return children.filter(isSignificant).filter((child) => !hasContinuationDirective(child)).length;
}

/** The same list as the twig rendered it, with every converted block transparent again. */
function withoutBlocks(children: TemplateChildNode[]): TemplateChildNode[] {
    return children.flatMap((child) => {
        if (child.type === NodeTypes.ELEMENT && isConvertedBlock(child)) {
            return withoutBlocks(child.children);
        }

        return [child];
    });
}

/**
 * One warning when the conversion turned a single-rooted component multi-root. A warning, not a blocker: the
 * draft itself works, only its callers lose something. The twig's root count is read from `converted`, before
 * the cross-block guards were inserted, because a guard is a root the conversion added.
 */
function assertSingleRoot(converted: string, normalized: string): string[] {
    const convertedAst = parseTemplate(converted);
    const normalizedAst = parseTemplate(normalized);

    if (convertedAst === null || normalizedAst === null) {
        return [];
    }

    const before = rootCount(withoutBlocks(convertedAst.children));
    const after = rootCount(normalizedAst.children);

    return before === 1 && after > 1 ? [MULTI_ROOT] : [];
}

export { assertSingleRoot, MULTI_ROOT };
