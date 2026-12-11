/**
 * @sw-package framework
 *
 * Conversion tables, AST/MagicString helpers, and the scope-aware `this.*` rewriter for
 * Options API → native `<script setup>` migration.
 */

import type { NodePath } from '@babel/core';
import type * as t from '@babel/types';
import { traverseFast } from '@babel/types';
import type MagicString from 'magic-string';

export type MemberKind = 'prop' | 'data' | 'computed' | 'method' | 'inject';
export type HelperName = 't' | 'router' | 'route' | 'emit' | 'props' | 'slots' | 'attrs' | 'nextTick';
export type ReportKind = 'skip' | 'todo';

export type TodoEntry = {
    reason: string;
    code?: string;
    mode?: 'FIX' | 'VERIFY';
    explanation?: string;
    checks?: string[];
    anchored?: boolean;
};

export type Ctx = {
    source: string;
    ms: MagicString;
    paths: Map<t.Node, NodePath>;
    componentName: string;
    bindings: Map<string, MemberKind>;
    renamedBindings: Map<string, string>;
    templateIdentifiers: ReadonlySet<string>;
    templateComponentTags: ReadonlySet<string>;
    templateRefs: Set<string>;
    helpers: Set<HelperName>;
    inferredEmits: string[];
    reports: (TodoEntry & { kind: ReportKind })[];
    extensionTarget: boolean;
};

export type FnLike = {
    fnNode: t.ObjectMethod | t.FunctionExpression | t.ArrowFunctionExpression;
    params: t.Node[];
    body: t.BlockStatement | t.Expression;
    async: boolean;
    generator: boolean;
    leadingComments?: t.Comment[];
};

export const IDENTIFIER = /^[A-Za-z_$][A-Za-z0-9_$]*$/;
export const RESERVED_BINDING = /^(__swSetup|__swOverride$|__proto__$|Shopware$)/;

export function sourceKeyed<T>(entries: Record<string, T>): Record<string, T> {
    return Object.assign(Object.create(null) as Record<string, T>, entries);
}

export const OPTION_TIERS: Record<string, ReportKind> = sourceKeyed<ReportKind>({
    render: 'skip',
    renderError: 'skip',
    metaInfo: 'todo',
    provide: 'todo',
    filters: 'todo',
    compatConfig: 'todo',
    components: 'todo',
    directives: 'todo',
    validations: 'todo',
    model: 'todo',
    expose: 'todo',
    setup: 'todo',
    i18n: 'todo',
    beforeCreate: 'todo',
    beforeRouteEnter: 'todo',
    beforeRouteLeave: 'todo',
    beforeRouteUpdate: 'todo',
});

const SKIP_INSTANCE_PROPS = new Set(['$super', '$parent']);

const INSTANCE_PROPS: Record<string, { replacement: string; helper?: HelperName }> = sourceKeyed({
    $t: { replacement: 't', helper: 't' },
    $tc: { replacement: 't', helper: 't' },
    $emit: { replacement: 'emit', helper: 'emit' },
    $props: { replacement: 'props', helper: 'props' },
    $router: { replacement: 'router', helper: 'router' },
    $route: { replacement: 'route', helper: 'route' },
    $nextTick: { replacement: 'nextTick', helper: 'nextTick' },
    $slots: { replacement: 'slots', helper: 'slots' },
    $attrs: { replacement: 'attrs', helper: 'attrs' },
});

export const HELPER_SETUP_LINES: Record<HelperName, string | null> = {
    t: 'const { t } = useI18n();',
    router: 'const router = useRouter();',
    route: 'const route = useRoute();',
    slots: 'const slots = useSlots();',
    attrs: 'const attrs = useAttrs();',
    nextTick: null,
    emit: null,
    props: null,
};

export const LIFECYCLE_HOOKS: Record<string, string> = sourceKeyed<string>({
    beforeMount: 'onBeforeMount',
    mounted: 'onMounted',
    beforeUpdate: 'onBeforeUpdate',
    updated: 'onUpdated',
    beforeUnmount: 'onBeforeUnmount',
    beforeDestroy: 'onBeforeUnmount',
    unmounted: 'onUnmounted',
    destroyed: 'onUnmounted',
    activated: 'onActivated',
    deactivated: 'onDeactivated',
});

export const GENERATED_HELPER_NAMES = new Set([
    't',
    'router',
    'route',
    'emit',
    'props',
    'slots',
    'attrs',
    'nextTick',
    'useShortcut',
]);

// --- AST & MagicString helpers ---

export const snip = (ctx: Ctx, node: t.Node): string => ctx.ms.snip(node.start as number, node.end as number).toString();
export const raw = (ctx: Ctx, node: t.Node): string => ctx.source.slice(node.start as number, node.end as number);
const overwrite = (ctx: Ctx, node: t.Node, text: string): void => {
    ctx.ms.overwrite(node.start as number, node.end as number, text);
};

function pushReport(ctx: Ctx, entry: TodoEntry & { kind: ReportKind }): void {
    if (!ctx.reports.some((e) => e.reason === entry.reason && e.code === entry.code)) ctx.reports.push(entry);
}

export const report = (ctx: Ctx, kind: ReportKind, reason: string, node?: t.Node): void =>
    pushReport(ctx, { kind, reason, code: node ? raw(ctx, node) : undefined });

const reportFix = (ctx: Ctx, reason: string, explanation: string, node?: t.Node): void =>
    pushReport(ctx, { kind: 'todo', mode: 'FIX', reason, explanation, code: node ? raw(ctx, node) : undefined });

export const reportReview = (ctx: Ctx, reason: string, explanation: string, checks: string[]): void =>
    pushReport(ctx, { kind: 'todo', mode: 'VERIFY', reason, explanation, checks });

export function reportAtDeclaration(ctx: Ctx, reason: string, explanation: string): TodoEntry {
    const entry: TodoEntry & { kind: ReportKind } = { kind: 'todo', mode: 'VERIFY', reason, explanation, anchored: true };
    pushReport(ctx, entry);
    return entry;
}

export function keyName(prop: t.ObjectMethod | t.ObjectProperty): string | null {
    if (prop.computed) return null;
    if (prop.key.type === 'Identifier') return prop.key.name;
    if (prop.key.type === 'StringLiteral') return prop.key.value;
    return null;
}

export function asFunction(prop: t.ObjectMethod | t.ObjectProperty | t.SpreadElement): FnLike | null {
    if (prop.type === 'ObjectMethod' && prop.kind === 'method') {
        return {
            fnNode: prop,
            params: prop.params,
            body: prop.body,
            async: prop.async ?? false,
            generator: prop.generator ?? false,
            leadingComments: prop.leadingComments ?? undefined,
        };
    }
    if (
        prop.type === 'ObjectProperty' &&
        (prop.value.type === 'FunctionExpression' || prop.value.type === 'ArrowFunctionExpression')
    ) {
        return {
            fnNode: prop.value,
            params: prop.value.params,
            body: prop.value.body,
            async: prop.value.async ?? false,
            generator: prop.value.generator ?? false,
            leadingComments: prop.leadingComments ?? prop.value.leadingComments ?? undefined,
        };
    }
    return null;
}

const isThisMember = (node: t.Node): node is t.MemberExpression =>
    node.type === 'MemberExpression' && node.object.type === 'ThisExpression';

export const bindingName = (ctx: Ctx, member: string): string => ctx.renamedBindings.get(member) ?? member;

function memberName(node: t.MemberExpression): string | null {
    if (!node.computed && node.property.type === 'Identifier') return node.property.name;
    if (node.computed && node.property.type === 'StringLiteral') return node.property.value;
    return null;
}

export function collectThisMemberNames(node: t.Node, names: Set<string>): void {
    traverseFast(node, (d) => {
        if (isThisMember(d)) {
            const name = memberName(d);
            if (name) names.add(name);
        }
    });
}

export function collectAssignedThisMemberNames(node: t.Node, names: Set<string>): void {
    traverseFast(node, (d) => {
        const target = d.type === 'AssignmentExpression' ? d.left : d.type === 'UpdateExpression' ? d.argument : null;
        if (target && isThisMember(target)) {
            const name = memberName(target);
            if (name) names.add(name);
        }
    });
}

export function arrowText(ctx: Ctx, fn: FnLike): string {
    const comments = fn.leadingComments?.map((c) => ctx.source.slice(c.start as number, c.end as number)).join('\n');
    const prefix = comments ? `${comments}\n` : '';
    if (fn.fnNode.type === 'FunctionExpression' || fn.fnNode.type === 'ArrowFunctionExpression') {
        return `${prefix}${snip(ctx, fn.fnNode)}`;
    }
    const typeParams = fn.fnNode.typeParameters ? snip(ctx, fn.fnNode.typeParameters) : '';
    const params =
        fn.params.length > 0
            ? snip(ctx, { start: fn.params[0].start, end: fn.params[fn.params.length - 1].end } as t.Node)
            : '';
    const ret = fn.fnNode.returnType ? snip(ctx, fn.fnNode.returnType) : '';
    return `${prefix}${fn.async ? 'async ' : ''}function${fn.generator ? '*' : ''}${typeParams}(${params})${ret} ${snip(ctx, fn.body)}`;
}

const OPTIONS_WRAPPERS = new Set(['wrapComponentConfig', 'defineComponent']);

export function unwrapExpression(node: t.Node): t.Node {
    if (
        node.type === 'TSAsExpression' ||
        node.type === 'TSSatisfiesExpression' ||
        node.type === 'TSNonNullExpression' ||
        node.type === 'TypeCastExpression' ||
        node.type === 'ParenthesizedExpression'
    ) {
        return unwrapExpression(node.expression);
    }
    return node;
}

export function unwrapOptions(declaration: t.Node): t.ObjectExpression | null {
    const expr = unwrapExpression(declaration);
    if (expr.type === 'ObjectExpression') return expr;
    if (expr.type === 'CallExpression' && expr.arguments.length > 0 && expr.arguments[0].type === 'ObjectExpression') {
        const callee =
            expr.callee.type === 'Identifier'
                ? expr.callee.name
                : expr.callee.type === 'MemberExpression' &&
                    !expr.callee.computed &&
                    expr.callee.property.type === 'Identifier'
                  ? expr.callee.property.name
                  : null;
        if (OPTIONS_WRAPPERS.has(callee ?? '')) return expr.arguments[0];
    }
    return null;
}

// --- Scope-aware `this.*` rewriter ---

type Scope = NodePath['scope'];

const REBINDS_THIS = new Set([
    'FunctionExpression',
    'FunctionDeclaration',
    'ObjectMethod',
    'ClassMethod',
    'ClassPrivateMethod',
    'ClassDeclaration',
    'ClassExpression',
]);

function isPortableI18nArgument(node: t.Node): boolean {
    switch (node.type) {
        case 'ObjectExpression':
        case 'ArrayExpression':
        case 'NumericLiteral':
            return true;
        case 'UnaryExpression':
            return (node.operator === '-' || node.operator === '+') && isPortableI18nArgument(node.argument);
        case 'ConditionalExpression':
            return isPortableI18nArgument(node.consequent) && isPortableI18nArgument(node.alternate);
        case 'TSAsExpression':
        case 'TSNonNullExpression':
            return isPortableI18nArgument(node.expression);
        default:
            return false;
    }
}

function legacyI18nShape(call: t.CallExpression, name: string): { reason: string; explanation: string } | null {
    if (name === '$t' && call.arguments.length >= 2 && !isPortableI18nArgument(call.arguments[1])) {
        return {
            reason: 'this.$t(key, locale) is left as authored and does not run in setup',
            explanation:
                'Composition t() would read the locale as a default message; rewrite the call as t(key, values, { locale })',
        };
    }
    if (name === '$tc' && call.arguments.length >= 3) {
        return {
            reason: 'this.$tc(key, choice, values) is left as authored and does not run in setup',
            explanation: 'Composition t() expects options in the third argument; rewrite the call as t(key, values, choice)',
        };
    }
    return null;
}

type Pass = {
    ctx: Ctx;
    baseIsComponent: boolean;
    stopAt: NodePath | null;
    outerScope: Scope | null;
};

function thisIsComponent(pass: Pass, nodePath: NodePath): boolean {
    if (!pass.baseIsComponent) return false;
    for (let anc = nodePath.parentPath; anc && anc !== pass.stopAt; anc = anc.parentPath) {
        if (REBINDS_THIS.has(anc.node.type)) return false;
    }
    return true;
}

function isShadowed(pass: Pass, nodePath: NodePath, name: string): boolean {
    for (let scope: Scope | undefined = nodePath.scope; scope && scope !== pass.outerScope; scope = scope.parent) {
        if (scope.hasOwnBinding(name)) return true;
    }
    return false;
}

function visitPath(pass: Pass, nodePath: NodePath): boolean {
    const { ctx } = pass;
    const { node, parent } = nodePath;
    const isReceiver = parent.type === 'MemberExpression' && parent.object === node;
    if (isReceiver && (node.type === 'ThisExpression' || (isThisMember(node) && memberName(node) === '$refs'))) return false;

    const isComponent = thisIsComponent(pass, nodePath);

    if (node.type === 'CallExpression' && isComponent && isThisMember(node.callee)) {
        const callee = memberName(node.callee);
        if (callee === '$emit') {
            const event = node.arguments[0];
            if (event?.type === 'StringLiteral') {
                if (!ctx.inferredEmits.includes(event.value)) ctx.inferredEmits.push(event.value);
            } else {
                report(ctx, 'todo', 'dynamic $emit event name', node);
            }
        }
        const legacy = callee ? legacyI18nShape(node, callee) : null;
        if (legacy) reportFix(ctx, legacy.reason, legacy.explanation, node);
    }

    if (node.type === 'MemberExpression' && isThisMember(node.object) && memberName(node.object) === '$refs') {
        if (!isComponent) {
            report(ctx, 'todo', '`this.$refs` inside a nested function keeps its own `this`', node);
            return false;
        }
        const refName = memberName(node);
        if (refName && IDENTIFIER.test(refName) && !ctx.bindings.has(refName) && !isShadowed(pass, nodePath, refName)) {
            ctx.templateRefs.add(refName);
            overwrite(ctx, node, `${refName}.value`);
            return false;
        }
        report(
            ctx,
            'todo',
            refName
                ? isShadowed(pass, nodePath, refName)
                    ? `template ref '${refName}' is shadowed by a local binding`
                    : `template ref '${refName}' collides with an existing binding`
                : 'dynamic this.$refs access',
            node,
        );
        return node.computed;
    }

    if (isThisMember(node)) {
        const name = memberName(node);
        if (
            isComponent &&
            name &&
            parent.type === 'CallExpression' &&
            parent.callee === node &&
            legacyI18nShape(parent, name)
        ) {
            return false;
        }
        if (!name) {
            report(ctx, 'todo', 'dynamic `this[...]` access', node);
            return true;
        }
        if (!isComponent) {
            report(ctx, 'todo', `\`this.${name}\` inside a nested function keeps its own \`this\``);
            return false;
        }
        if (SKIP_INSTANCE_PROPS.has(name)) {
            report(ctx, 'skip', `this.${name}`);
            return false;
        }

        const instanceProp = INSTANCE_PROPS[name];
        if (instanceProp) {
            if (isShadowed(pass, nodePath, instanceProp.replacement)) {
                report(ctx, 'todo', `this.${name} is shadowed by a local binding`);
                return false;
            }
            if (instanceProp.helper) ctx.helpers.add(instanceProp.helper);
            overwrite(ctx, node, instanceProp.replacement);
            return false;
        }

        const kind = ctx.bindings.get(name);
        if (kind === undefined) {
            report(ctx, 'todo', `unmapped this.${name}`);
            return false;
        }
        const binding = bindingName(ctx, name);
        if (isShadowed(pass, nodePath, kind === 'prop' ? 'props' : binding)) {
            report(ctx, 'todo', `this.${name} is shadowed by a local binding`);
            return false;
        }
        if (kind === 'prop') {
            ctx.helpers.add('props');
            overwrite(ctx, node, `props.${name}`);
        } else if (kind === 'data' || kind === 'computed') {
            overwrite(ctx, node, `${binding}.value`);
        } else {
            overwrite(ctx, node, binding);
        }
        return false;
    }

    if (node.type === 'ThisExpression') {
        report(ctx, 'todo', isComponent ? 'bare `this` usage' : '`this` inside a nested function');
        return false;
    }

    return true;
}

function runPass(ctx: Ctx, root: NodePath, baseIsComponent: boolean, rootIsRewritten: boolean): void {
    const pass: Pass = {
        ctx,
        baseIsComponent,
        stopAt: rootIsRewritten ? root.parentPath : root,
        outerScope: root.parentPath?.scope ?? null,
    };
    if (rootIsRewritten && !visitPath(pass, root)) return;
    root.traverse({
        enter(p) {
            if (!visitPath(pass, p)) p.skip();
        },
    });
}

export function rewriteThis(ctx: Ctx, node: t.Node, thisIsComponentAtNode: boolean): void {
    const root = ctx.paths.get(node);
    if (root) runPass(ctx, root, thisIsComponentAtNode, true);
}

export function rewriteMemberFn(ctx: Ctx, fn: FnLike): void {
    const root = ctx.paths.get(fn.fnNode);
    if (root) runPass(ctx, root, fn.fnNode.type !== 'ArrowFunctionExpression', false);
}
