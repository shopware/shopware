/**
 * @sw-package framework
 */

/**
 * Step 4 of the script transform: assemble the `<script setup>` body from the collected descriptors.
 * Every `snip()` here reads text the `this` rewrite pass already changed, so this must run last.
 *
 * The section order follows the temporal dead zone: eager consumers (data initializers, watchers, the inlined
 * created() body) come after everything they may reference.
 */

import { HELPER_SETUP_LINES, type TodoEntry } from './tables';
import { type Ctx, arrowText, snip } from './ast';
import type { Collected, CollectedMember } from './option-handlers';
import type { CollectedShortcut, CollectedWatcher } from './collect-watchers';
import { type ResolvedComposable, emitsEventNames } from './resolve-mixins';
import { PUBLISHED_COMPOSABLES } from './composables';

/** The setup helpers in the order their declarations are emitted. */
const HELPER_ORDER = [
    't',
    'router',
    'route',
    'slots',
    'attrs',
] as const;

function todoBlock(entry: TodoEntry): string {
    const lines = [
        `// TODO(sfc-migration)${entry.mode ? ` ${entry.mode}` : ''}: ${entry.reason}`,
        ...(entry.explanation ? [`// ${entry.explanation}`] : []),
    ];

    if (entry.checks) {
        return [...lines, ...entry.checks.map((check) => `// - ${check}`)].join('\n');
    }

    if (!entry.code) {
        return lines.join('\n');
    }

    const codeLines = entry.code.split('\n').map((line) => `// ${line}`);

    return [...lines.slice(0, -1), `${lines[lines.length - 1]} — original code:`, ...codeLines].join('\n');
}

function eventList(events: string[]): string {
    return `[${events.map((event) => `'${event}'`).join(', ')}]`;
}

/**
 * The `defineEmits` argument. A mixin's events are merged into the component's own list, because its
 * composable emits them through the callbacks the codemod hands it. Otherwise the `emits` option is spliced
 * verbatim, which keeps the object form and its validators.
 */
function emitsArgument(ctx: Ctx, collected: Collected, mixinEvents: string[], usesEmit: boolean): string | null {
    if (mixinEvents.length > 0) {
        // resolveMixins refuses an `emits` option that is not a plain list, so this always parses.
        const declared = collected.emitsNode ? (emitsEventNames(collected.emitsNode) as string[]) : ctx.inferredEmits;

        return eventList([...new Set([...declared, ...mixinEvents])]);
    }

    if (collected.emitsNode) {
        return snip(ctx, collected.emitsNode);
    }

    return ctx.inferredEmits.length > 0 || usesEmit ? eventList(ctx.inferredEmits) : null;
}

/** The `defineProps` argument; a compiler macro, so the mixins' props are merged into the component's literal. */
function propsArgument(ctx: Ctx, collected: Collected, usesProps: boolean): string | null {
    const provided = collected.providedProps.map(({ name, definition }) => `${name}: ${definition},`);
    const ownText = collected.propsNode ? snip(ctx, collected.propsNode) : null;

    if (provided.length === 0) {
        return ownText ?? (usesProps ? '{}' : null);
    }

    const ownEntries = ownText ? ownText.trim().slice(1, -1).trim() : '';
    const separator = ownEntries === '' || ownEntries.endsWith(',') ? '' : ',';

    return `{\n${ownEntries}${separator}\n${provided.join('\n')}\n}`;
}

/** Composables come from `shopware:composables`; only an unpublished one falls back to its Administration file. */
function composableImports(composables: ResolvedComposable[]): string[] {
    const imports = composables.map(({ descriptor }) => descriptor.import);
    const published = imports.filter(({ name }) => PUBLISHED_COMPOSABLES.has(name)).map(({ name }) => name);
    const unpublished = imports.filter(({ name }) => !PUBLISHED_COMPOSABLES.has(name));

    return [
        ...(published.length > 0 ? [`import { ${published.join(', ')} } from 'shopware:composables';`] : []),
        ...unpublished.map(({ name, source }) => `import ${name} from '${source}';`),
    ];
}

function importBlock(
    ctx: Ctx,
    collected: Collected,
    hasWatchers: boolean,
    hasShortcuts: boolean,
    composables: ResolvedComposable[],
): string {
    const vueImports = [
        ...(collected.dataEntries.length > 0 || ctx.templateRefs.size > 0 ? ['ref'] : []),
        ...(collected.computeds.length > 0 ? ['computed'] : []),
        ...(hasWatchers ? ['watch'] : []),
        ...(collected.injects.length > 0 ? ['inject'] : []),
        ...(ctx.helpers.has('nextTick') ? ['nextTick'] : []),
        ...(ctx.helpers.has('slots') ? ['useSlots'] : []),
        ...(ctx.helpers.has('attrs') ? ['useAttrs'] : []),
        ...new Set(collected.hooks.map((hook) => hook.hook)),
    ];
    const routerImports = [
        ...(ctx.helpers.has('router') ? ['useRouter'] : []),
        ...(ctx.helpers.has('route') ? ['useRoute'] : []),
    ];

    return [
        vueImports.length > 0 ? `import { ${vueImports.join(', ')} } from 'vue';` : null,
        ctx.helpers.has('t') ? "import { useI18n } from 'vue-i18n';" : null,
        routerImports.length > 0 ? `import { ${routerImports.join(', ')} } from 'vue-router';` : null,
        hasShortcuts ? "import useShortcut from 'src/app/composables/use-shortcut';" : null,
        ...composableImports(composables),
    ]
        .filter(Boolean)
        .join('\n');
}

/** `const { a, b: b$1 } = useX({ ... });`, with the review TODOs of renamed members above it. */
function composableCall(ctx: Ctx, { descriptor, entries, args, config }: ResolvedComposable): string {
    const callArgs = [...args, ...config.map((entry) => `${entry.key}: ${snip(ctx, entry.valueNode)}`)];
    const call = `${descriptor.import.name}(${callArgs.length > 0 ? `{ ${callArgs.join(', ')} }` : ''});`;
    const destructured = entries
        .map((entry) => (entry.binding === entry.sourceKey ? entry.sourceKey : `${entry.sourceKey}: ${entry.binding}`))
        .join(', ');
    // A scaffold runs the lifecycle, so its call stands on its own when nothing is read from it.
    const declaration = entries.length > 0 ? `const { ${destructured} } = ${call}` : call;

    return [...entries.flatMap((entry) => (entry.renameTodo ? [todoBlock(entry.renameTodo)] : [])), declaration].join('\n');
}

/** `defineProps()` / `defineEmits()`, bound to a name only when the script uses it. */
function macroCall(macro: string, binding: string, argument: string | null, used: boolean): string | null {
    if (argument === null) {
        return null;
    }

    return used ? `const ${binding} = ${macro}(${argument});` : `${macro}(${argument});`;
}

/** The names `swDefinePublic()` exposes to overrides, in declaration-section order. */
function publicNames(ctx: Ctx, collected: Collected, composables: ResolvedComposable[]): string[] {
    return [
        ...collected.injects,
        // A renamed mixin member stays private: swDefinePublic only takes shorthand bindings, so it would
        // publish the generated name instead of the one the mixin had.
        ...composables.flatMap(({ entries }) =>
            entries.filter((entry) => entry.binding === entry.member).map((entry) => entry.binding),
        ),
        ...collected.dataEntries.map((entry) => entry.name),
        ...ctx.templateRefs,
        ...collected.computeds.map((computedEntry) => computedEntry.name),
        ...collected.methods.map((method) => method.name),
    ];
}

function renderMember(ctx: Ctx, member: CollectedMember): string {
    if (member.kind === 'writable-computed') {
        return (
            `const ${member.name} = computed({\n` +
            `get: () => ${snip(ctx, member.getFn.body)},\n` +
            `set: ${arrowText(ctx, member.setFn)},\n` +
            `});`
        );
    }

    if (member.kind === 'computed') {
        return `const ${member.name} = computed(${arrowText(ctx, member.fn)});`;
    }

    return `const ${member.name} = ${arrowText(ctx, member.fn)};`;
}

function renderWatcher(ctx: Ctx, watcher: CollectedWatcher): string {
    const handler = typeof watcher.handler === 'string' ? watcher.handler : arrowText(ctx, watcher.handler);

    return `watch(${watcher.source}, ${handler}${watcher.options});`;
}

function renderShortcut(ctx: Ctx, shortcut: CollectedShortcut): string {
    const key = JSON.stringify(shortcut.key);

    if (shortcut.active === null) {
        return `useShortcut(${key}, ${shortcut.handler});`;
    }

    const activeText = typeof shortcut.active === 'string' ? shortcut.active : arrowText(ctx, shortcut.active);

    return `useShortcut(${key}, ${shortcut.handler}, { active: ${activeText} });`;
}

function renderScript(
    ctx: Ctx,
    collected: Collected,
    watchers: CollectedWatcher[],
    shortcuts: CollectedShortcut[],
    composables: ResolvedComposable[],
): string {
    const usesEmit = ctx.helpers.has('emit');
    const usesProps = ctx.helpers.has('props');
    const mixinEvents = [...new Set(composables.flatMap(({ descriptor }) => Object.values(descriptor.emits ?? {})))];
    const emitsText = emitsArgument(ctx, collected, mixinEvents, usesEmit);
    const propsText = propsArgument(ctx, collected, usesProps);
    const exposed = publicNames(ctx, collected, composables);

    // A review TODO is about the whole draft, so it leads the file; an anchored one sits above its declaration.
    const fileTodos = ctx.reports.filter((entry) => entry.kind === 'todo' && !entry.anchored);
    const reviewTodos = fileTodos.filter((entry) => entry.checks !== undefined);
    const siteTodos = fileTodos.filter((entry) => entry.checks === undefined);

    // One-line declarations are grouped into blocks so the output reads hand-written.
    const sections: (string | null)[] = [
        ...reviewTodos.map(todoBlock),
        importBlock(ctx, collected, watchers.length > 0, shortcuts.length > 0, composables),
        HELPER_ORDER.filter((helper) => ctx.helpers.has(helper))
            .map((helper) => HELPER_SETUP_LINES[helper])
            .join('\n'),
        collected.injects.map((injectName) => `const ${injectName} = inject('${injectName}');`).join('\n'),
        collected.inheritAttrs !== null ? `defineOptions({ inheritAttrs: ${collected.inheritAttrs} });` : null,
        macroCall('defineProps', 'props', propsText, usesProps),
        macroCall('defineEmits', 'emit', emitsText, usesEmit),
        // After the macros a composable call can be handed, before the members that read what it returns.
        composables.map((composable) => composableCall(ctx, composable)).join('\n'),
        ...collected.methods.map((method) => renderMember(ctx, method)),
        ...collected.computeds.map((computedEntry) => renderMember(ctx, computedEntry)),
        collected.dataEntries.map((entry) => `const ${entry.name} = ref(${snip(ctx, entry.valueNode)});`).join('\n'),
        [...ctx.templateRefs].map((refName) => `const ${refName} = ref(null);`).join('\n'),
        ...watchers.map((watcher) => renderWatcher(ctx, watcher)),
        ...shortcuts.map((shortcut) => renderShortcut(ctx, shortcut)),
        ...collected.hooks.map(({ hook, fn }) => `${hook}(${arrowText(ctx, fn)});`),
        collected.createdFn ? `void (${arrowText(ctx, collected.createdFn)})();` : null,
        ...siteTodos.map(todoBlock),
        exposed.length > 0
            ? `swDefinePublic({\n${exposed.map((name) => `${name},`).join('\n')}\n});`
            : 'swDefinePublic({});',
    ];

    return sections.filter((section): section is string => Boolean(section)).join('\n\n');
}

export { renderScript };
