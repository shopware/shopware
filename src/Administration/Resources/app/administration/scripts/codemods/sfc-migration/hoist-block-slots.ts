/**
 * @sw-package framework
 */

/**
 * Lifts a named-slot `<template>` out of the `<sw-block>` elements the twig conversion created, so the slot
 * addresses the component that owns it again. `<sw-block>` forwards only its default slot, so a named slot below
 * one would be dropped; the build transform asks for exactly this inversion:
 *
 *     <sw-block name="a"><template #footer>X</template></sw-block>
 *  →  <template #footer><sw-block name="a">X</sw-block></template>
 *
 * Block nesting order is kept, so every block keeps its override target. Only a chain of blocks that wrap
 * nothing but the slot is rewritten; splitting a block would need its name twice, and two blocks of one name
 * render every override for it twice.
 */

import { ElementTypes, NodeTypes } from '@vue/compiler-dom';
import type { ElementNode, TemplateChildNode } from '@vue/compiler-dom';
import { isConvertedBlock, isNamedSlotDirective, parseTemplate } from './template-ast';

const NON_HOISTABLE = 'named slot inside a twig block cannot be hoisted';

type HoistResult = { template: string; blockers: string[] };

type Site = {
    slot: ElementNode;
    chain: ElementNode[];
    reason: string | null;
};

/** The non-default slot a `<template>` addresses (`[dynamic]` for a dynamic name), or null. */
function namedSlotOf(node: ElementNode): string | null {
    const slot =
        node.tag === 'template'
            ? node.props.find((prop) => prop.type === NodeTypes.DIRECTIVE && prop.name === 'slot')
            : undefined;

    if (!slot || !isNamedSlotDirective(slot)) {
        return null;
    }

    return slot.arg?.type === NodeTypes.SIMPLE_EXPRESSION && slot.arg.isStatic ? slot.arg.content : '[dynamic]';
}

/** Vue's parser already decided whether a tag is a component, for kebab-case, PascalCase and `<component :is>`. */
function ownsNamedSlots(node: ElementNode): boolean {
    return node.tagType === ElementTypes.COMPONENT;
}

/** Children carrying content: elements plus non-whitespace text. Comments travel with the block. */
function contentChildren(node: ElementNode): TemplateChildNode[] {
    return node.children.filter(
        (child) => child.type === NodeTypes.ELEMENT || (child.type === NodeTypes.TEXT && child.content.trim().length > 0),
    );
}

/** Offset of an opening tag's `>`, quote-aware so an attribute value cannot end the tag early. */
function openingTagEnd(source: string, start: number): number {
    let quote: '"' | "'" | null = null;

    for (let index = start; index < source.length; index += 1) {
        const character = source[index];

        if (quote) {
            if (character === quote) {
                quote = null;
            }

            continue;
        }

        if (character === '"' || character === "'") {
            quote = character;
            continue;
        }

        if (character === '>') {
            return index;
        }
    }

    return -1;
}

/**
 * Why a named slot below `chain` (outermost block first) cannot be hoisted, or null when it can.
 * `owner` is the first non-block ancestor: the component the slot has to address.
 */
function unhoistableReason(
    slotName: string,
    slot: ElementNode,
    chain: ElementNode[],
    owner: ElementNode | null,
): string | null {
    if (slotName === '[dynamic]') {
        return `${NON_HOISTABLE} (dynamic slot name)`;
    }

    if (owner === null || !ownsNamedSlots(owner)) {
        return `${NON_HOISTABLE} (no component owns the slot)`;
    }

    // Every block on the path must wrap nothing but the next one down, ending at the slot.
    const wrapsOnlyThePath = chain.every((block, index) => {
        const children = contentChildren(block);

        return children.length === 1 && children[0] === (chain[index + 1] ?? slot);
    });

    return wrapsOnlyThePath ? null : `${NON_HOISTABLE} (the block wraps more than the slot)`;
}

/** Every named-slot template whose direct parent is a converted block, with the blocks it has to be hoisted through. */
function findSites(nodes: TemplateChildNode[], parent: ElementNode | null, ancestors: ElementNode[]): Site[] {
    const sites: Site[] = [];

    for (const element of nodes) {
        if (element.type !== NodeTypes.ELEMENT) {
            continue;
        }

        const slotName = namedSlotOf(element);

        if (slotName !== null && parent !== null && isConvertedBlock(parent)) {
            const ownerIndex = ancestors.findLastIndex((ancestor) => !isConvertedBlock(ancestor));
            const chain = [...ancestors.slice(ownerIndex + 1), parent];
            const owner = ownerIndex >= 0 ? ancestors[ownerIndex] : null;

            sites.push({ slot: element, chain, reason: unhoistableReason(slotName, element, chain, owner) });
        }

        sites.push(...findSites(element.children, element, parent === null ? [] : [...ancestors, parent]));
    }

    return sites;
}

/** The authored opening tag of an element. */
function openingTag(source: string, element: ElementNode): string {
    return source.slice(element.loc.start.offset, openingTagEnd(source, element.loc.start.offset) + 1);
}

/** Rebuilds the region of the outermost block with the slot template moved around the blocks. */
function hoistSite(source: string, site: Site): string {
    const { slot, chain } = site;
    const slotOpenEnd = openingTagEnd(source, slot.loc.start.offset);
    const authoredOpenTag = source.slice(slot.loc.start.offset, slotOpenEnd + 1);
    // `<template #x />` has neither content nor an end tag, so it is re-opened around the blocks. The end tag's
    // real offset is used instead of a literal `</template>`, which keeps `</template >` intact too.
    const slotOpenTag = slot.isSelfClosing ? `${authoredOpenTag.slice(0, -2).trimEnd()}>` : authoredOpenTag;
    const slotInner = slot.isSelfClosing
        ? ''
        : source.slice(slotOpenEnd + 1, source.lastIndexOf('</', slot.loc.end.offset - 1));
    // Newline-separated so prettier reformats the region instead of keeping it on one line.
    const rebuilt = [
        slotOpenTag,
        ...chain.map((block) => openingTag(source, block)),
        slotInner.trim(),
        ...chain.map(() => '</sw-block>'),
        '</template>',
    ].join('\n');

    return source.slice(0, chain[0].loc.start.offset) + rebuilt + source.slice(chain[0].loc.end.offset);
}

/** The template with every hoistable named slot lifted above its blocks, plus one blocker per shape that is not. */
function hoistBlockSlots(template: string): HoistResult {
    let current = template;

    // One rewrite per parse, because a rebuilt region invalidates every offset after it. The deepest site goes
    // first, so an inner rewrite is in place when the region around it is rebuilt.
    for (let guard = 0; guard < 200; guard += 1) {
        const ast = parseTemplate(current);

        if (ast === null) {
            return { template: current, blockers: [] };
        }

        const sites = findSites(ast.children, null, []);
        const hoistable = sites.filter((site) => site.reason === null);

        if (hoistable.length === 0) {
            const reasons = sites.map((site) => site.reason as string);

            return { template: current, blockers: [...new Set(reasons)] };
        }

        const deepest = hoistable.reduce((found, candidate) =>
            candidate.slot.loc.start.offset > found.slot.loc.start.offset ? candidate : found,
        );

        current = hoistSite(current, deepest);
    }

    return { template: current, blockers: [] };
}

export { hoistBlockSlots, NON_HOISTABLE };
