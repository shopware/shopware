/**
 * @sw-package framework
 */

/**
 * Does a converted block swallow a named slot? `<sw-block>` renders only its default slot, while a
 * `{% block %}` was transparent, so a `<template #footer>` directly inside one is silently dropped; Vue compiles
 * that markup without complaint, so the validation gate cannot catch it.
 * A default slot on a `<sw-block>` is left to the build transform, which already rejects it.
 */

import { NodeTypes } from '@vue/compiler-dom';
import type { ElementNode } from '@vue/compiler-dom';
import { elementChildren, isConvertedBlock, isNamedSlotDirective, parseTemplate } from './template-ast';

const SLOT_IN_BLOCK = 'named slot inside a twig block (<sw-block> renders only its default slot)';

function swallowsNamedSlot(nodes: ElementNode[]): boolean {
    return nodes.some((node) => {
        const children = elementChildren(node);
        const blockHoldsNamedSlot =
            isConvertedBlock(node) && children.some((child) => child.props.some(isNamedSlotDirective));

        return blockHoldsNamedSlot || swallowsNamedSlot(children);
    });
}

/** One blocker at most, so a component with nine swallowed slots is still one entry in the report histogram. */
function assertBlockSlots(template: string): string[] {
    const ast = parseTemplate(template);

    if (ast === null) {
        return [];
    }

    const roots = ast.children.filter((child): child is ElementNode => child.type === NodeTypes.ELEMENT);

    return swallowsNamedSlot(roots) ? [SLOT_IN_BLOCK] : [];
}

export { assertBlockSlots, SLOT_IN_BLOCK };
