/**
 * @sw-package framework
 */

/**
 * Converts an Options API component script into a `<script setup>` body ending in `swDefinePublic({ ... })`.
 *
 * The script is parsed once, then four steps run in order:
 * 1. collect: read the options into plain descriptors (option-handlers.ts, resolve-mixins.ts),
 * 2. check: refuse binding names that would collide with each other or with the template,
 * 3. rewrite: replace every component-bound `this.*` in place (rewrite-this.ts),
 * 4. render: assemble the new script from the rewritten source (render-script.ts).
 * Rendering must come last: a slice taken before the rewrite would still carry `this.`.
 */

import { traverse } from '@babel/core';
import type * as t from '@babel/types';
import { getBindingIdentifiers } from '@babel/types';
import MagicString from 'magic-string';
import { GENERATED_HELPER_NAMES, RESERVED_BINDING, type ReportKind } from './tables';
import { type Ctx, findDefaultExport, parseModule, report, unwrapOptions } from './ast';
import { type Collected, classifyOptions } from './option-handlers';
import { collectShortcuts, collectWatchers } from './collect-watchers';
import { type ResolvedComposable, resolveMixins } from './resolve-mixins';
import { rewriteMemberFn, rewriteThis } from './rewrite-this';
import { renderScript } from './render-script';

type ScriptResult = {
    script: string | null;
    moduleScript: string | null;
    /** The blockers that refused the script when it is null, otherwise the TODOs the draft carries. */
    reasons: string[];
};

type TransformOptions = {
    templateImportRange: { start: number; end: number };
    templateIdentifiers: ReadonlySet<string>;
    templateComponentTags: ReadonlySet<string>;
    extensionTarget?: boolean;
};

function createCtx(source: string, componentName: string, options: TransformOptions): Ctx {
    return {
        source,
        ms: new MagicString(source),
        paths: new Map(),
        componentName,
        bindings: new Map(),
        renamedBindings: new Map(),
        templateIdentifiers: options.templateIdentifiers,
        templateComponentTags: options.templateComponentTags,
        templateRefs: new Set(),
        helpers: new Set(),
        inferredEmits: [],
        reports: [],
        extensionTarget: options.extensionTarget ?? false,
    };
}

function reasonsOf(ctx: Ctx, kind: ReportKind): string[] {
    return ctx.reports.filter((entry) => entry.kind === kind).map((entry) => entry.reason);
}

function hasSkip(ctx: Ctx): boolean {
    return ctx.reports.some((entry) => entry.kind === 'skip');
}

function refused(reasons: string[]): ScriptResult {
    return { script: null, moduleScript: null, reasons };
}

/**
 * Names the module body binds outside the component options. The module `<script>` shares its scope with
 * `<script setup>`, so a generated binding of the same name would clash with or take over the prelude's.
 */
function collectTopLevelBindings(body: t.Statement[], exportDefault: t.Statement): Set<string> {
    return new Set(
        body
            .filter((statement) => statement !== exportDefault)
            .flatMap((statement) => Object.keys(getBindingIdentifiers(statement))),
    );
}

/** Step 2: setup bindings must not use reserved names, collide with helpers or props, or shadow template tags. */
function checkBindingNames(ctx: Ctx, collected: Collected): void {
    const setupBindingNames = [
        ...collected.injects,
        ...collected.dataEntries.map((entry) => entry.name),
        ...collected.computeds.map((computedEntry) => computedEntry.name),
        ...collected.methods.map((method) => method.name),
    ];

    for (const name of setupBindingNames) {
        if (RESERVED_BINDING.test(name)) {
            report(ctx, 'skip', `binding '${name}' uses a reserved name`);
        }

        if (GENERATED_HELPER_NAMES.has(name)) {
            report(ctx, 'skip', `binding '${name}' collides with a generated helper`);
        }

        // The runtime strips declared prop keys from returned setup state, so the binding would render `undefined`.
        if (collected.propNames.has(name)) {
            report(ctx, 'skip', `'${name}' is declared as both a prop and a component member`);
        }
    }

    // A template resolves a component tag against setup bindings first, so a binding named after a tag replaces
    // that component. Props become setup bindings too.
    for (const name of [...setupBindingNames, ...collected.propNames]) {
        if (ctx.templateComponentTags.has(name)) {
            report(ctx, 'skip', `binding '${name}' shadows a component tag the template renders`);
        }
    }
}

/** Step 3: rewrite `this.*` in every member function, data initializer and spliced-in option value. */
function rewriteComponentThis(ctx: Ctx, ast: t.File, collected: Collected, composables: ResolvedComposable[]): void {
    // Classification collected bare nodes; the rewrite needs their paths to read Babel's scope.
    traverse(ast, {
        enter(path) {
            ctx.paths.set(path.node, path);
        },
    });

    const memberFns = [
        ...collected.rewriteFns,
        ...(collected.createdFn ? [collected.createdFn] : []),
        ...collected.hooks.map(({ fn }) => fn),
    ];

    memberFns.forEach((fn) => rewriteMemberFn(ctx, fn));

    // Data initializers and composable config are spliced in at the top level, where no function frame encloses them.
    collected.dataEntries.forEach((entry) => rewriteThis(ctx, entry.valueNode, true));
    composables.forEach(({ config }) => config.forEach((entry) => rewriteThis(ctx, entry.valueNode, true)));
    collected.foreignNodes.forEach((node) => rewriteThis(ctx, node, false));

    // Template refs are only known after the rewrite. A ref cannot be renamed: the template's `ref` attribute names it.
    for (const refName of ctx.templateRefs) {
        if (ctx.templateComponentTags.has(refName)) {
            report(ctx, 'skip', `template ref '${refName}' shadows a component tag the template renders`);
        }
    }
}

/**
 * The module code outside the component options, without the Twig import. It stays in a normal `<script>`:
 * `<script setup>` runs once per instance, which can change identity or evaluation timing of anything moved there.
 */
function modulePrelude(ctx: Ctx, exportDefault: t.Node, templateImportRange: { start: number; end: number }): string | null {
    const lineEnd = ctx.source.indexOf('\n', templateImportRange.end);

    ctx.ms.remove(templateImportRange.start, lineEnd === -1 ? templateImportRange.end : lineEnd + 1);

    const prelude = ctx.ms.clone();

    prelude.remove(exportDefault.start as number, exportDefault.end as number);

    return prelude.toString().trim() || null;
}

function transformScript(source: string, componentName: string, options: TransformOptions): ScriptResult {
    const ctx = createCtx(source, componentName, options);
    let ast: t.File;

    try {
        ast = parseModule(source);
    } catch (error) {
        return refused([`script parse error: ${(error as Error).message}`]);
    }

    const exportDefault = findDefaultExport(ast);

    if (!exportDefault) {
        return refused(['no default export']);
    }

    const componentOptions = unwrapOptions(exportDefault.declaration);

    if (!componentOptions) {
        return refused(['unsupported default export shape']);
    }

    const collected = classifyOptions(ctx, componentOptions);
    const preludeBindings = collectTopLevelBindings(ast.program.body, exportDefault);
    const composables = resolveMixins(ctx, collected, componentOptions, preludeBindings);
    const watchers = collectWatchers(ctx, collected);
    const shortcuts = collectShortcuts(ctx, collected);

    checkBindingNames(ctx, collected);

    if (hasSkip(ctx)) {
        return refused(reasonsOf(ctx, 'skip'));
    }

    rewriteComponentThis(ctx, ast, collected, composables);

    if (hasSkip(ctx)) {
        return refused(reasonsOf(ctx, 'skip'));
    }

    const moduleScript = modulePrelude(ctx, exportDefault, options.templateImportRange);

    return {
        script: renderScript(ctx, collected, watchers, shortcuts, composables),
        moduleScript,
        reasons: reasonsOf(ctx, 'todo'),
    };
}

export { createCtx, transformScript, type ScriptResult };
