/**
 * @sw-package framework
 *
 * Converts a legacy `.html.twig` component template into a native Vue `<template>` block:
 * translates `{% block %}` and `{# comments #}`, hoists named slots out of blocks, moves root
 * Twig comments out of `<template>`, reconnects cross-block `v-if` chains, and checks single-root preservation.
 */

import { parseExpression } from '@babel/parser';
import { traverseFast } from '@babel/types';
import type * as t from '@babel/types';
import { ElementTypes, NodeTypes, isCoreComponent, parserOptions } from '@vue/compiler-dom';
import type {
    CommentNode,
    DirectiveNode,
    ElementNode,
    ExpressionNode,
    RootNode,
    TemplateChildNode,
} from '@vue/compiler-dom';
import MagicString from 'magic-string';
import { camelize, capitalize } from 'vue';
import {
    elementChildren,
    isConvertedBlock,
    normalizeCrossBlockConditionals as normalizeWithOptions,
    parseTemplate,
    type NormalizeResult,
} from '../../../src/core/factory/reconnect-cross-block-conditionals';

export type TemplateResult = {
    template: string | null;
    blockers: string[];
    warnings?: string[];
    sfcComments?: string[];
};

export type RootCommentsResult = {
    template: string;
    sfcComments: string[];
};

export const TWIG_PARENT_BLOCKER = '{% parent %} needs override output (the codemod only writes base components)';
const NON_HOISTABLE = 'named slot inside a twig block cannot be hoisted';
export const SLOT_IN_BLOCK = 'named slot inside a twig block (<sw-block> renders only its default slot)';
export const MULTI_ROOT =
    'the twig blocks make the component multi-root, so callers lose the attributes they pass and `$el` is no longer an element';
export const TWIG_COMMENT_MARKER = '__sfc_migration_twig_comment__';

const MARKED_COMMENT_START = `<!--${TWIG_COMMENT_MARKER}`;
const ESLINT_BLOCK_DISABLE =
    /[^\S\n]*<!--\s*eslint-disable(?:-next-line)?\s+sw-deprecation-rules\/no-twigjs-blocks\s*-->\n?/g;
const TWIG_COMMENT = /\{#([\s\S]*?)#\}/g;
const HTML_COMMENT_END = /--!?>/g;
const TWIG_BLOCK_START = /\{%-?\s*block\s+([\w-]+)\s*-?%\}/g;
const TWIG_BLOCK_END = /\{%-?\s*endblock\s*-?%\}/g;
const TWIG_PARENT = /\{\{\s*parent\(\)\s*\}\}|\{%-?\s*parent\s*-?%\}/g;
const QUOTED_LITERAL = /'[^']*'|"[^"]*"|`[^`]*`/g;
const ROOT_IDENTIFIER = /(?<![.\w$])[A-Za-z_$][A-Za-z0-9_$]*/g;
const SIDE_EFFECTING_EXPRESSIONS = new Set([
    'CallExpression',
    'OptionalCallExpression',
    'AssignmentExpression',
    'UpdateExpression',
    'NewExpression',
    'AwaitExpression',
    'YieldExpression',
    'TaggedTemplateExpression',
    'SequenceExpression',
]);

// --- Template identifier & component-tag scanners ---

function collectExprIds(expr: ExpressionNode, names: Set<string>): void {
    if (expr.type !== NodeTypes.SIMPLE_EXPRESSION || expr.isStatic) return;
    for (const match of expr.content.replace(QUOTED_LITERAL, '').matchAll(ROOT_IDENTIFIER)) {
        names.add(match[0]);
    }
}

export function collectTemplateIdentifiers(template: string): Set<string> {
    const names = new Set<string>();
    const visit = (node: RootNode | TemplateChildNode): void => {
        if (node.type === NodeTypes.INTERPOLATION) {
            collectExprIds(node.content, names);
            return;
        }
        if (node.type === NodeTypes.ELEMENT) {
            for (const prop of node.props) {
                if (prop.type !== NodeTypes.DIRECTIVE) continue;
                if (prop.exp) collectExprIds(prop.exp, names);
                if (prop.arg) collectExprIds(prop.arg, names);
            }
        }
        if (node.type === NodeTypes.ROOT || node.type === NodeTypes.ELEMENT) {
            for (const child of node.children) visit(child);
        }
    };
    const root = parseTemplate(template);
    if (root) visit(root);
    return names;
}

export function collectTemplateComponentTags(template: string): Set<string> {
    const names = new Set<string>();
    const visit = (node: RootNode | TemplateChildNode): void => {
        if (
            node.type === NodeTypes.ELEMENT &&
            node.tagType === ElementTypes.COMPONENT &&
            node.tag !== 'component' &&
            node.tag !== 'Component' &&
            !isCoreComponent(node.tag) &&
            !parserOptions.isBuiltInComponent?.(node.tag)
        ) {
            const camel = camelize(node.tag);
            names.add(node.tag);
            names.add(camel);
            names.add(capitalize(camel));
        }
        if (node.type === NodeTypes.ROOT || node.type === NodeTypes.ELEMENT) {
            for (const child of node.children) visit(child);
        }
    };
    const root = parseTemplate(template);
    if (root) visit(root);
    return names;
}

// --- Slot hoisting & validation ---

function namedSlotOf(node: ElementNode): string | null {
    if (node.tag !== 'template') return null;
    for (const prop of node.props) {
        if (prop.type !== NodeTypes.DIRECTIVE || prop.name !== 'slot' || !prop.arg) continue;
        if (prop.arg.type === NodeTypes.SIMPLE_EXPRESSION && prop.arg.isStatic) {
            return prop.arg.content === 'default' ? null : prop.arg.content;
        }
        return '[dynamic]';
    }
    return null;
}

function openingTagEnd(source: string, start: number): number {
    let quote: '"' | "'" | null = null;
    for (let i = start; i < source.length; i += 1) {
        const ch = source[i];
        if (quote) {
            if (ch === quote) quote = null;
            continue;
        }
        if (ch === '"' || ch === "'") quote = ch;
        else if (ch === '>') return i;
    }
    return -1;
}

export function hoistBlockSlots(template: string): { template: string; blockers: string[] } {
    type Site = { slot: ElementNode; chain: ElementNode[]; reason: string | null };
    const contentChildren = (node: ElementNode) =>
        node.children.filter(
            (c) => c.type === NodeTypes.ELEMENT || (c.type === NodeTypes.TEXT && c.content.trim().length > 0),
        );

    const findSites = (nodes: TemplateChildNode[], parent: ElementNode | null, ancestors: ElementNode[]): Site[] => {
        const sites: Site[] = [];
        for (const child of nodes) {
            if (child.type !== NodeTypes.ELEMENT) continue;
            const slotName = namedSlotOf(child);
            if (slotName !== null && parent !== null && isConvertedBlock(parent)) {
                const chain: ElementNode[] = [parent];
                let idx = ancestors.length - 1;
                while (idx >= 0 && isConvertedBlock(ancestors[idx])) {
                    chain.unshift(ancestors[idx]);
                    idx -= 1;
                }
                const owner = idx >= 0 ? ancestors[idx] : null;
                let inner: TemplateChildNode = child;
                let solePath = true;
                for (let p = chain.length - 1; p >= 0; p -= 1) {
                    const kids = contentChildren(chain[p]);
                    if (kids.length !== 1 || kids[0] !== inner) {
                        solePath = false;
                        break;
                    }
                    inner = chain[p];
                }
                const reason =
                    slotName === '[dynamic]'
                        ? `${NON_HOISTABLE} (dynamic slot name)`
                        : owner === null || owner.tagType !== ElementTypes.COMPONENT
                          ? `${NON_HOISTABLE} (no component owns the slot)`
                          : !solePath
                            ? `${NON_HOISTABLE} (the block wraps more than the slot)`
                            : null;
                sites.push({ slot: child, chain, reason });
            }
            sites.push(...findSites(child.children, child, parent === null ? [] : [...ancestors, parent]));
        }
        return sites;
    };

    let current = template;
    const blockers: string[] = [];
    for (let guard = 0; guard < 200; guard += 1) {
        const ast = parseTemplate(current);
        if (!ast) return { template: current, blockers };
        const sites = findSites(ast.children, null, []);
        const hoistable = sites.filter((s) => s.reason === null);
        if (hoistable.length === 0) {
            for (const s of sites) {
                if (s.reason && !blockers.includes(s.reason)) blockers.push(s.reason);
            }
            return { template: current, blockers };
        }
        const site = hoistable.reduce((deepest, c) =>
            c.slot.loc.start.offset > deepest.slot.loc.start.offset ? c : deepest,
        );
        const slotOpenEnd = openingTagEnd(current, site.slot.loc.start.offset);
        const authoredOpen = current.slice(site.slot.loc.start.offset, slotOpenEnd + 1);
        const slotOpenTag = site.slot.isSelfClosing ? `${authoredOpen.slice(0, -2).trimEnd()}>` : authoredOpen;
        const slotInner = site.slot.isSelfClosing
            ? ''
            : current.slice(slotOpenEnd + 1, current.lastIndexOf('</', site.slot.loc.end.offset - 1));
        const blockOpenTags = site.chain.map((b) =>
            current.slice(b.loc.start.offset, openingTagEnd(current, b.loc.start.offset) + 1),
        );
        const rebuilt = [
            slotOpenTag,
            ...blockOpenTags,
            slotInner.trim(),
            ...site.chain.map(() => '</sw-block>'),
            '</template>',
        ].join('\n');
        current = current.slice(0, site.chain[0].loc.start.offset) + rebuilt + current.slice(site.chain[0].loc.end.offset);
    }
    return { template: current, blockers };
}

export function assertBlockSlots(template: string): string[] {
    const ast = parseTemplate(template);
    if (!ast) return [];
    const hasNamedSlot = (node: ElementNode) =>
        node.props.some(
            (p): p is DirectiveNode =>
                p.type === NodeTypes.DIRECTIVE &&
                p.name === 'slot' &&
                Boolean(p.arg) &&
                !(p.arg?.type === NodeTypes.SIMPLE_EXPRESSION && p.arg.isStatic && p.arg.content === 'default'),
        );
    const swallows = (nodes: ElementNode[]): boolean =>
        nodes.some((node) => {
            const kids = elementChildren(node);
            return (isConvertedBlock(node) && kids.some(hasNamedSlot)) || swallows(kids);
        });
    const roots = ast.children.filter((c): c is ElementNode => c.type === NodeTypes.ELEMENT);
    return swallows(roots) ? [SLOT_IN_BLOCK] : [];
}

// --- Root comments, cross-block conditionals & single-root check ---

const restoreTwigComment = (comment: string): string => comment.replaceAll(MARKED_COMMENT_START, '<!--');

export function moveRootTwigCommentsOutOfTemplate(template: string): RootCommentsResult {
    const root = parseTemplate(template);
    if (!root) return { template: restoreTwigComment(template), sfcComments: [] };

    const comments = root.children.filter(
        (c): c is CommentNode => c.type === NodeTypes.COMMENT && c.content.startsWith(TWIG_COMMENT_MARKER),
    );
    const output = new MagicString(template);
    for (const comment of comments) output.remove(comment.loc.start.offset, comment.loc.end.offset);

    return {
        template: restoreTwigComment(output.toString()),
        sfcComments: comments.map((c) => restoreTwigComment(template.slice(c.loc.start.offset, c.loc.end.offset))),
    };
}

export function normalizeCrossBlockConditionals(body: string): NormalizeResult {
    return normalizeWithOptions(body, {
        isSafeCondition(expression: string): boolean {
            let parsed: t.Expression;
            try {
                parsed = parseExpression(expression, { plugins: ['typescript'] }) as t.Expression;
            } catch {
                return false;
            }
            let safe = true;
            traverseFast(parsed, (node) => {
                if (SIDE_EFFECTING_EXPRESSIONS.has(node.type)) safe = false;
            });
            return safe;
        },
    });
}

export function assertSingleRoot(converted: string, normalized: string): string[] {
    const convertedAst = parseTemplate(converted);
    const normalizedAst = parseTemplate(normalized);
    if (!convertedAst || !normalizedAst) return [];

    const rootCount = (children: TemplateChildNode[]) =>
        children
            .filter((n) => n.type !== NodeTypes.COMMENT && !(n.type === NodeTypes.TEXT && n.content.trim() === ''))
            .filter(
                (n) =>
                    !(
                        n.type === NodeTypes.ELEMENT &&
                        n.props.some((p) => p.type === NodeTypes.DIRECTIVE && (p.name === 'else' || p.name === 'else-if'))
                    ),
            ).length;

    const unwrapBlocks = (children: TemplateChildNode[]): TemplateChildNode[] =>
        children.flatMap((c) => (c.type === NodeTypes.ELEMENT && isConvertedBlock(c) ? unwrapBlocks(c.children) : [c]));

    return rootCount(unwrapBlocks(convertedAst.children)) === 1 && rootCount(normalizedAst.children) > 1 ? [MULTI_ROOT] : [];
}

// --- Pipeline entrypoint ---

export function transformTemplate(twig: string): TemplateResult {
    if (twig.match(TWIG_PARENT)) return { template: null, blockers: [TWIG_PARENT_BLOCKER] };

    const template = twig
        .replace(ESLINT_BLOCK_DISABLE, '')
        .replace(
            TWIG_COMMENT,
            (_m, body: string) =>
                `<!--${TWIG_COMMENT_MARKER}${body.replace(HTML_COMMENT_END, (t) => `-- ${t.slice(2)}`)}-->`,
        )
        .replace(TWIG_BLOCK_START, '<sw-block name="$1">')
        .replace(TWIG_BLOCK_END, '</sw-block>');

    const leftoverTwig = template.match(/\{[%#][^\n]*/);
    if (leftoverTwig) return { template: null, blockers: [`unsupported twig syntax: ${leftoverTwig[0].trim()}`] };

    const hoisted = hoistBlockSlots(template);
    if (hoisted.blockers.length > 0) return { template: null, blockers: hoisted.blockers };

    const slotBlockers = assertBlockSlots(hoisted.template);
    if (slotBlockers.length > 0) return { template: null, blockers: slotBlockers };

    const rooted = moveRootTwigCommentsOutOfTemplate(hoisted.template);
    const normalized = normalizeCrossBlockConditionals(rooted.template);
    if (normalized.template === null) return normalized;

    const warnings = assertSingleRoot(rooted.template, normalized.template);
    const todoLine = (w: string) =>
        `<!-- TODO(sfc-migration) VERIFY: ${w}. Give the twig a single top-level block to restore it. -->`;

    return {
        template: [...warnings.map(todoLine), normalized.template].join('\n'),
        blockers: normalized.blockers,
        warnings,
        sfcComments: rooted.sfcComments,
    };
}
