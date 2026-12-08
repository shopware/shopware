/**
 * @sw-package framework
 */

/**
 * Resolves the `watch` and `shortcuts` entries the option handlers collected. Both name their members as
 * strings, so they can only be resolved once classification has seen every member; they run before the
 * rewrite pass, because the handler functions they find are rewritten like any member function.
 */

import type * as t from '@babel/types';
import { type Ctx, type FnLike, IDENTIFIER, asFunction, bindingName, keyName, raw, report } from './ast';
import type { Collected } from './option-handlers';

type CollectedWatcher = { source: string; handler: FnLike | string; options: string };

type CollectedShortcut = { key: string; handler: string; active: FnLike | string | null };

type ParsedWatchEntry = { handlerFn: FnLike | null; handlerName: string | null; options: string[]; supported: boolean };

type ParsedShortcutEntry = { handlerName: string | null; active: FnLike | string | null; supported: boolean };

/** `base.a["b-c"]` for the segments `['a', 'b-c']`. */
function memberAccess(base: string, segments: string[]): string {
    return segments.reduce(
        (value, segment) => (IDENTIFIER.test(segment) ? `${value}.${segment}` : `${value}[${JSON.stringify(segment)}]`),
        base,
    );
}

/** The `watch()` source for a watch key that names a route, prop, data or computed member. */
function watchSource(ctx: Ctx, key: string): string | null {
    const [head, ...rest] = key.split('.');
    const kind = ctx.bindings.get(head);

    if (head === '$route') {
        ctx.helpers.add('route');
        return `() => ${memberAccess('route', rest)}`;
    }

    if (kind === 'prop') {
        ctx.helpers.add('props');
        return `() => ${memberAccess('props', [head, ...rest])}`;
    }

    if (kind === 'data' || kind === 'computed') {
        return rest.length > 0 ? `() => ${memberAccess(`${head}.value`, rest)}` : head;
    }

    return null;
}

/** The handler of a watch entry: a function, a method name, or `{ handler, deep, immediate, flush }`. */
function parseWatchEntry(ctx: Ctx, prop: t.ObjectProperty | t.ObjectMethod): ParsedWatchEntry {
    const parsed: ParsedWatchEntry = { handlerFn: asFunction(prop), handlerName: null, options: [], supported: true };

    if (parsed.handlerFn || prop.type !== 'ObjectProperty') {
        return parsed;
    }

    if (prop.value.type === 'StringLiteral') {
        parsed.handlerName = prop.value.value;
        return parsed;
    }

    if (prop.value.type !== 'ObjectExpression') {
        return parsed;
    }

    for (const entry of prop.value.properties) {
        const name = keyName(entry);

        if (name === 'handler') {
            parsed.handlerFn = asFunction(entry);

            if (!parsed.handlerFn && entry.type === 'ObjectProperty' && entry.value.type === 'StringLiteral') {
                parsed.handlerName = entry.value.value;
            }
        } else if (
            (name === 'deep' || name === 'immediate' || name === 'flush') &&
            entry.type === 'ObjectProperty' &&
            (entry.value.type === 'BooleanLiteral' || entry.value.type === 'StringLiteral')
        ) {
            parsed.options.push(`${name}: ${raw(ctx, entry.value)}`);
        } else {
            parsed.supported = false;
        }
    }

    return parsed;
}

/**
 * Resolves the `watch` entries. Runs after classification, because a source needs the complete binding map,
 * and before the rewrite pass, because it adds handlers to it.
 */
function collectWatchers(ctx: Ctx, collected: Collected): CollectedWatcher[] {
    const watchers: CollectedWatcher[] = [];

    for (const { key, prop } of collected.watchEntries) {
        if (key === '$route') {
            report(ctx, 'todo', `watch source '${key}' has exact $route semantics that need runtime verification`, prop);
            continue;
        }

        const source = watchSource(ctx, key);

        if (!source) {
            report(ctx, 'todo', `watch source '${key}' is not a known prop, data or computed`, prop);
            continue;
        }

        const { handlerFn, handlerName, options, supported } = parseWatchEntry(ctx, prop);

        if (handlerFn) {
            collected.rewriteFns.push(handlerFn);
        }

        const handler = handlerFn ?? (handlerName && ctx.bindings.get(handlerName) === 'method' ? handlerName : null);

        if (!supported || !handler) {
            report(ctx, 'todo', `unsupported watch entry '${key}'`, prop);
            continue;
        }

        watchers.push({ source, handler, options: options.length > 0 ? `, { ${options.join(', ')} }` : '' });
    }

    return watchers;
}

/** The method name and `active` option of a shortcut: `'method'` or `{ method: 'method', active }`. */
function parseShortcutEntry(ctx: Ctx, collected: Collected, prop: t.ObjectProperty): ParsedShortcutEntry {
    if (prop.value.type === 'StringLiteral') {
        return { handlerName: prop.value.value, active: null, supported: true };
    }

    const parsed: ParsedShortcutEntry = {
        handlerName: null,
        active: null,
        supported: prop.value.type === 'ObjectExpression',
    };

    if (prop.value.type !== 'ObjectExpression') {
        return parsed;
    }

    for (const entry of prop.value.properties) {
        const name = keyName(entry);
        const activeFn = name === 'active' ? asFunction(entry) : null;

        if (name === 'method' && entry.type === 'ObjectProperty') {
            parsed.handlerName = entry.value.type === 'StringLiteral' ? entry.value.value : null;
        } else if (activeFn) {
            parsed.active = activeFn;
            collected.rewriteFns.push(activeFn);
        } else if (name === 'active' && entry.type === 'ObjectProperty' && entry.value.type === 'BooleanLiteral') {
            parsed.active = raw(ctx, entry.value);
        } else {
            parsed.supported = false;
        }
    }

    return parsed;
}

/**
 * Resolves each `shortcuts` entry's handler name against the binding map, like a string `watch` handler.
 * Only a method the component declares can be called by that name from setup.
 */
function collectShortcuts(ctx: Ctx, collected: Collected): CollectedShortcut[] {
    const shortcuts: CollectedShortcut[] = [];

    for (const { key, prop } of collected.shortcutEntries) {
        const { handlerName, active, supported } = parseShortcutEntry(ctx, collected, prop);

        if (!supported || handlerName === null || ctx.bindings.get(handlerName) !== 'method') {
            report(ctx, 'todo', `unsupported shortcuts entry '${key}'`, prop);
            continue;
        }

        shortcuts.push({ key, handler: bindingName(ctx, handlerName), active });
    }

    return shortcuts;
}

export { type CollectedShortcut, type CollectedWatcher, collectShortcuts, collectWatchers };
