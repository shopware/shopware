/**
 * @sw-package framework
 */

/**
 * The shared transform context plus the generic Babel helpers every script step uses.
 * Nothing in here decides how an option converts; that lives in option-handlers.ts and resolve-mixins.ts.
 */

import type { NodePath } from '@babel/core';
import { parse } from '@babel/parser';
import type * as t from '@babel/types';
import { traverseFast } from '@babel/types';
import type MagicString from 'magic-string';
import type { MemberKind, HelperName, ReportKind, TodoEntry } from './tables';

type Ctx = {
    source: string;
    /** The script being rewritten; `snip()` reads it back with every rewrite applied so far. */
    ms: MagicString;
    /** Every parsed node keyed to its @babel/traverse path, so the rewrite pass can ask for scope. */
    paths: Map<t.Node, NodePath>;
    componentName: string;
    bindings: Map<string, MemberKind>;
    /** Members whose setup binding is not named after the member (composable collision renames). */
    renamedBindings: Map<string, string>;
    /** Identifiers the converted template reads, so members only it uses still get a binding. */
    templateIdentifiers: ReadonlySet<string>;
    /** Camelized component tags the converted template renders; a binding of that name shadows one. */
    templateComponentTags: ReadonlySet<string>;
    templateRefs: Set<string>;
    helpers: Set<HelperName>;
    inferredEmits: string[];
    /** Written through `report()`; a single `skip` entry refuses the component outright. */
    reports: (TodoEntry & { kind: ReportKind })[];
    /** Extensions cannot import Administration source, so only published composables may replace a mixin. */
    extensionTarget: boolean;
};

/** A component member function, whatever way it was authored (`foo() {}`, `foo: function () {}`, `foo: () => {}`). */
type FnLike = {
    fnNode: t.ObjectMethod | t.FunctionExpression | t.ArrowFunctionExpression;
    params: t.Node[];
    body: t.BlockStatement | t.Expression;
    async: boolean;
    generator: boolean;
    leadingComments?: t.Comment[];
};

type ObjectMember = t.ObjectMethod | t.ObjectProperty | t.SpreadElement;

const IDENTIFIER = /^[A-Za-z_$][A-Za-z0-9_$]*$/;
const OPTIONS_WRAPPERS = new Set(['wrapComponentConfig', 'defineComponent']);
const TYPE_WRAPPERS = new Set([
    'TSAsExpression',
    'TSSatisfiesExpression',
    'TSNonNullExpression',
    'TypeCastExpression',
    'ParenthesizedExpression',
]);

function errorText(error: unknown): string {
    return error instanceof Error ? error.message : String(error);
}

function parseModule(source: string): t.File {
    return parse(source, { sourceType: 'module', plugins: ['typescript'] });
}

function findDefaultExport(ast: t.File): t.ExportDefaultDeclaration | undefined {
    return ast.program.body.find(
        (statement): statement is t.ExportDefaultDeclaration => statement.type === 'ExportDefaultDeclaration',
    );
}

/** Source text of a node WITH all rewrites applied so far. */
function snip(ctx: Ctx, node: t.Node): string {
    return ctx.ms.snip(node.start as number, node.end as number).toString();
}

/** Original, unrewritten source text of a node (quoted in TODO comments). */
function raw(ctx: Ctx, node: t.Node): string {
    return ctx.source.slice(node.start as number, node.end as number);
}

function overwrite(ctx: Ctx, node: t.Node, text: string): void {
    ctx.ms.overwrite(node.start as number, node.end as number, text);
}

/** Recorded once per reason+code pair, so a repeated shape leaves a single entry. */
function pushReport(ctx: Ctx, entry: TodoEntry & { kind: ReportKind }): void {
    if (!ctx.reports.some((existing) => existing.reason === entry.reason && existing.code === entry.code)) {
        ctx.reports.push(entry);
    }
}

/** "I could not convert this": a `skip` refuses the component, a `todo` leaves a comment quoting `node`. */
function report(ctx: Ctx, kind: ReportKind, reason: string, node?: t.Node): void {
    pushReport(ctx, { kind, reason, code: node ? raw(ctx, node) : undefined });
}

/** A TODO about code the reader has to write, because the draft does not run as it stands. */
function reportFix(ctx: Ctx, reason: string, explanation: string, node?: t.Node): void {
    pushReport(ctx, { kind: 'todo', mode: 'FIX', reason, explanation, code: node ? raw(ctx, node) : undefined });
}

/** A TODO about the draft as a whole: it runs, the checks list what the reader has to confirm. */
function reportReview(ctx: Ctx, reason: string, explanation: string, checks: string[]): void {
    pushReport(ctx, { kind: 'todo', mode: 'VERIFY', reason, explanation, checks });
}

/** A VERIFY TODO the caller renders itself, above the one declaration it is about. */
function reportAtDeclaration(ctx: Ctx, reason: string, explanation: string): TodoEntry {
    const entry = { kind: 'todo' as const, mode: 'VERIFY' as const, reason, explanation, anchored: true };

    pushReport(ctx, entry);

    return entry;
}

/** The static key of an object member, or null for computed keys and spreads. */
function keyName(prop: ObjectMember): string | null {
    if (prop.type === 'SpreadElement' || prop.computed) {
        return null;
    }

    if (prop.key.type === 'Identifier') {
        return prop.key.name;
    }

    return prop.key.type === 'StringLiteral' ? prop.key.value : null;
}

/** The function an object member holds, or null when it holds anything else. */
function asFunction(prop: ObjectMember): FnLike | null {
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

function isThisMember(node: t.Node): node is t.MemberExpression {
    return node.type === 'MemberExpression' && node.object.type === 'ThisExpression';
}

/** `x` for `.x` and `['x']`, null for any other property. */
function memberName(node: t.MemberExpression): string | null {
    if (!node.computed && node.property.type === 'Identifier') {
        return node.property.name;
    }

    return node.computed && node.property.type === 'StringLiteral' ? node.property.value : null;
}

/** The setup binding of a member: its own name unless a composable member had to be renamed. */
function bindingName(ctx: Ctx, member: string): string {
    return ctx.renamedBindings.get(member) ?? member;
}

function assignmentTarget(node: t.Node): t.Node | null {
    if (node.type === 'AssignmentExpression') {
        return node.left;
    }

    return node.type === 'UpdateExpression' ? node.argument : null;
}

/**
 * Every `this.<member>` name inside `node` (only the written ones with `assignedOnly`), whatever `this`
 * binds at each site. Callers only ask whether a member is used: one name too many costs an unused binding.
 */
function thisMemberNames(node: t.Node, assignedOnly = false): string[] {
    const names: string[] = [];

    traverseFast(node, (descendant) => {
        const target = assignedOnly ? assignmentTarget(descendant) : descendant;
        const name = target && isThisMember(target) ? memberName(target) : null;

        if (name) {
            names.push(name);
        }
    });

    return names;
}

/**
 * Renders a collected function without changing its runtime form: arrows keep concise bodies and
 * lexical `arguments`, named function expressions keep their name, async/generator flags and types stay.
 */
function arrowText(ctx: Ctx, fn: FnLike): string {
    const comments = fn.leadingComments
        ?.map((comment) => ctx.source.slice(comment.start as number, comment.end as number))
        .join('\n');
    const commentPrefix = comments ? `${comments}\n` : '';

    if (fn.fnNode.type === 'FunctionExpression' || fn.fnNode.type === 'ArrowFunctionExpression') {
        return `${commentPrefix}${snip(ctx, fn.fnNode)}`;
    }

    const typeParameters = fn.fnNode.typeParameters ? snip(ctx, fn.fnNode.typeParameters) : '';
    const params =
        fn.params.length > 0
            ? snip(ctx, { start: fn.params[0].start, end: fn.params[fn.params.length - 1].end } as t.Node)
            : '';
    const returnType = fn.fnNode.returnType ? snip(ctx, fn.fnNode.returnType) : '';
    const asyncPrefix = fn.async ? 'async ' : '';
    const generator = fn.generator ? '*' : '';

    return `${commentPrefix}${asyncPrefix}function${generator}${typeParameters}(${params})${returnType} ${snip(ctx, fn.body)}`;
}

/** Strips the type-only and grouping wrappers an expression may be authored behind. */
function unwrapExpression(node: t.Node): t.Node {
    return TYPE_WRAPPERS.has(node.type) ? unwrapExpression((node as t.TSAsExpression).expression) : node;
}

function calleeName(callee: t.Node): string | null {
    if (callee.type === 'Identifier') {
        return callee.name;
    }

    if (callee.type === 'MemberExpression' && !callee.computed && callee.property.type === 'Identifier') {
        return callee.property.name;
    }

    return null;
}

/** The component options object of a default export: `{...}`, `defineComponent({...})` or `wrapComponentConfig({...})`. */
function unwrapOptions(declaration: t.Node): t.ObjectExpression | null {
    const expression = unwrapExpression(declaration);

    if (expression.type === 'ObjectExpression') {
        return expression;
    }

    if (
        expression.type === 'CallExpression' &&
        expression.arguments[0]?.type === 'ObjectExpression' &&
        OPTIONS_WRAPPERS.has(calleeName(expression.callee) ?? '')
    ) {
        return expression.arguments[0];
    }

    return null;
}

export {
    type Ctx,
    type FnLike,
    type ObjectMember,
    IDENTIFIER,
    errorText,
    parseModule,
    findDefaultExport,
    snip,
    raw,
    overwrite,
    report,
    reportFix,
    reportReview,
    reportAtDeclaration,
    keyName,
    asFunction,
    isThisMember,
    memberName,
    bindingName,
    thisMemberNames,
    arrowText,
    unwrapExpression,
    unwrapOptions,
};
