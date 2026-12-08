/**
 * @sw-package framework
 */

/**
 * Shared helpers for reading a converted template: the parser, the `<sw-block>` predicate and the scans for
 * the names the markup reads. The parser and the block predicate come from the runtime module
 * `src/core/factory/reconnect-cross-block-conditionals.ts`, which repairs the same `v-if` chains at runtime.
 */

import { ElementTypes, NodeTypes, isCoreComponent, parserOptions } from '@vue/compiler-dom';
import type { DirectiveNode, ElementNode, ExpressionNode, RootNode, TemplateChildNode } from '@vue/compiler-dom';
import { camelize, capitalize } from 'vue';
import {
    elementChildren,
    isConvertedBlock,
    parseTemplate,
} from '../../../src/core/factory/reconnect-cross-block-conditionals';

type TemplateNode = RootNode | TemplateChildNode;

const QUOTED_LITERAL = /'[^']*'|"[^"]*"|`[^`]*`/g;
// Not preceded by a dot (`entity.name` yields `entity` only) or a word character (no identifier tails).
const ROOT_IDENTIFIER = /(?<![.\w$])[A-Za-z_$][A-Za-z0-9_$]*/g;

/** Calls `visit` for `node` and every node below it. */
function walk(node: TemplateNode, visit: (node: TemplateNode) => void): void {
    visit(node);

    if (node.type === NodeTypes.ROOT || node.type === NodeTypes.ELEMENT) {
        node.children.forEach((child) => walk(child, visit));
    }
}

/** A slot directive addressing anything but the default slot (`#footer`, `v-slot:footer`, `#[dynamic]`). */
function isNamedSlotDirective(prop: ElementNode['props'][number]): prop is DirectiveNode {
    return (
        prop.type === NodeTypes.DIRECTIVE &&
        prop.name === 'slot' &&
        Boolean(prop.arg) &&
        !(prop.arg?.type === NodeTypes.SIMPLE_EXPRESSION && prop.arg.isStatic && prop.arg.content === 'default')
    );
}

function expressionIdentifiers(expression: ExpressionNode | undefined): string[] {
    if (expression?.type !== NodeTypes.SIMPLE_EXPRESSION || expression.isStatic) {
        return [];
    }

    return [...expression.content.replace(QUOTED_LITERAL, '').matchAll(ROOT_IDENTIFIER)].map((match) => match[0]);
}

/**
 * Every name a converted template could resolve against a setup binding: the roots of all interpolation and
 * directive expressions. An over-approximation on purpose (keywords, `v-for` locals): a name too many costs an
 * unused binding, a name too few would emit a template reading an undefined name.
 */
function collectTemplateIdentifiers(template: string): Set<string> {
    const names = new Set<string>();
    const root = parseTemplate(template);
    const add = (expression: ExpressionNode | undefined): void => {
        expressionIdentifiers(expression).forEach((name) => names.add(name));
    };

    if (root === null) {
        return names;
    }

    walk(root, (node) => {
        if (node.type === NodeTypes.INTERPOLATION) {
            add(node.content);
        }

        if (node.type === NodeTypes.ELEMENT) {
            for (const prop of node.props) {
                if (prop.type === NodeTypes.DIRECTIVE) {
                    add(prop.exp);
                    add(prop.arg);
                }
            }
        }
    });

    return names;
}

/** `<component>` and Vue's built-ins are resolved before setup bindings are ever looked at. */
function resolvesBeforeSetupBindings(tag: string): boolean {
    return (
        tag === 'component' ||
        tag === 'Component' ||
        Boolean(isCoreComponent(tag)) ||
        Boolean(parserOptions.isBuiltInComponent?.(tag))
    );
}

/**
 * Every name a setup binding could shadow a rendered component tag with. A `<script setup>` template resolves
 * a tag through `resolveSetupReference()`, which tries the tag as written, camelized and capitalized, and
 * prefers a matching binding over the registered component (so `routerLink` takes over `<router-link>`).
 * The generated `<sw-block>` tags count like any other.
 */
function collectTemplateComponentTags(template: string): Set<string> {
    const names = new Set<string>();
    const root = parseTemplate(template);

    if (root === null) {
        return names;
    }

    walk(root, (node) => {
        if (
            node.type === NodeTypes.ELEMENT &&
            node.tagType === ElementTypes.COMPONENT &&
            !resolvesBeforeSetupBindings(node.tag)
        ) {
            const camelName = camelize(node.tag);

            names.add(node.tag);
            names.add(camelName);
            names.add(capitalize(camelName));
        }
    });

    return names;
}

export {
    parseTemplate,
    isConvertedBlock,
    isNamedSlotDirective,
    elementChildren,
    collectTemplateIdentifiers,
    collectTemplateComponentTags,
};
