/**
 * @sw-package framework
 */

/**
 * Step 1 of the script transform: read the component options into plain descriptors (`Collected`).
 * `classifyOptions()` hands every option to its entry in OPTION_HANDLERS; an option without one gets the tier
 * from OPTION_TIERS (tables.ts) or an "unknown option" TODO. Nothing is rendered here, because rendering has to
 * read the script after the `this` rewrite pass (render-script.ts).
 */

import { traverseFast } from '@babel/types';
import type * as t from '@babel/types';
import { LIFECYCLE_HOOKS, OPTION_TIERS, sourceKeyed } from './tables';
import { type Ctx, type FnLike, type ObjectMember, IDENTIFIER, asFunction, keyName, raw, report } from './ast';
import { type ComposableDescriptor, findComposableDescriptor, PUBLISHED_COMPOSABLES } from './composables';
import type { ComposableProvidedProp } from './composables';

/** A collected `computed` / `methods` member. */
type CollectedMember =
    | { kind: 'computed'; name: string; fn: FnLike }
    | { kind: 'method'; name: string; fn: FnLike }
    | { kind: 'writable-computed'; name: string; getFn: FnLike; setFn: FnLike };

type Collected = {
    propsNode: t.ObjectExpression | t.ArrayExpression | null;
    /** Whether the `props` option is an object literal a mixin's own props can be merged into. */
    propsMergeable: boolean;
    propNames: Set<string>;
    /** The props the resolved mixins declared, in descriptor order. */
    providedProps: ComposableProvidedProp[];
    emitsNode: t.Node | null;
    inheritAttrs: string | null;
    injects: string[];
    dataEntries: { name: string; valueNode: t.Node }[];
    computeds: CollectedMember[];
    methods: CollectedMember[];
    /** Raw `watch` entries, resolved by collectWatchers() once every member is known. */
    watchEntries: { key: string; prop: t.ObjectProperty | t.ObjectMethod }[];
    /** Raw `shortcuts` entries, resolved by collectShortcuts() once every method is known. */
    shortcutEntries: { key: string; prop: t.ObjectProperty }[];
    hooks: { hook: string; fn: FnLike }[];
    /** Member functions the rewrite pass runs over with component `this`. */
    rewriteFns: FnLike[];
    /** Option values spliced into the output as they are (props, emits); `this` in them is not the component. */
    foreignNodes: t.Node[];
    createdFn: FnLike | null;
    mixins: ComposableDescriptor[];
};

type OptionHandler = (prop: t.ObjectMethod | t.ObjectProperty, ctx: Ctx, collected: Collected) => void;

function createCollected(): Collected {
    return {
        propsNode: null,
        propsMergeable: true,
        propNames: new Set(),
        providedProps: [],
        emitsNode: null,
        inheritAttrs: null,
        injects: [],
        dataEntries: [],
        computeds: [],
        methods: [],
        watchEntries: [],
        shortcutEntries: [],
        hooks: [],
        rewriteFns: [],
        foreignNodes: [],
        createdFn: null,
        mixins: [],
    };
}

/** A handler that does not recognize an option's shape reports it like an option nobody handles. */
function unknownOption(ctx: Ctx, name: string, prop: t.ObjectMethod | t.ObjectProperty): void {
    report(ctx, 'todo', `unknown option '${name}'`, prop);
}

/** The entries of an option authored as `name: { ... }`, or null (reported) for any other shape. */
function objectOptionEntries(ctx: Ctx, name: string, prop: t.ObjectMethod | t.ObjectProperty): ObjectMember[] | null {
    if (prop.type === 'ObjectProperty' && prop.value.type === 'ObjectExpression') {
        return prop.value.properties;
    }

    unknownOption(ctx, name, prop);

    return null;
}

function containsThisAccess(node: t.Node): boolean {
    let found = false;

    traverseFast(node, (descendant) => {
        found = found || descendant.type === 'ThisExpression';
    });

    return found;
}

/** The getter and setter of a writable computed `foo: { get() {}, set(value) {} }`, or null. */
function writableComputed(prop: ObjectMember): { getFn: FnLike; setFn: FnLike } | null {
    if (prop.type !== 'ObjectProperty' || prop.value.type !== 'ObjectExpression') {
        return null;
    }

    const members = prop.value.properties;
    const getter = members.find((member) => keyName(member) === 'get');
    const setter = members.find((member) => keyName(member) === 'set');
    const getFn = getter ? asFunction(getter) : null;
    const setFn = setter ? asFunction(setter) : null;

    return getFn && setFn && members.length === 2 ? { getFn, setFn } : null;
}

/** Shared collector for `computed` and `methods` entries. */
function collectFnMember(
    prop: ObjectMember,
    ctx: Ctx,
    collected: Collected,
    kind: 'computed' | 'method',
    optionLabel: string,
): void {
    const bucket = kind === 'computed' ? collected.computeds : collected.methods;

    if (prop.type === 'SpreadElement') {
        report(ctx, 'todo', `spread in ${optionLabel}`, prop);
        return;
    }

    const name = keyName(prop);

    if (!name || !IDENTIFIER.test(name)) {
        report(ctx, 'todo', `${optionLabel} entry with unsupported key`, prop);
        return;
    }

    const fn = asFunction(prop);

    if (!fn && kind === 'computed' && prop.type === 'ObjectProperty' && prop.value.type === 'ObjectExpression') {
        const accessors = writableComputed(prop);

        if (!accessors) {
            report(ctx, 'todo', `unsupported ${optionLabel} entry '${name}'`, prop);
            return;
        }

        collected.rewriteFns.push(accessors.getFn, accessors.setFn);
        ctx.bindings.set(name, 'computed');
        bucket.push({ kind: 'writable-computed', name, ...accessors });
        return;
    }

    if (!fn) {
        report(ctx, 'todo', `${optionLabel} entry '${name}' is not a plain function`, prop);
        return;
    }

    collected.rewriteFns.push(fn);
    ctx.bindings.set(name, kind);
    bucket.push({ kind, name, fn });
}

/** The object literal a `data()` option returns directly, or null for any other shape. */
function dataObject(prop: t.ObjectMethod | t.ObjectProperty): t.ObjectExpression | null {
    const body = asFunction(prop)?.body;

    if (body?.type === 'ObjectExpression') {
        return body;
    }

    const [statement] = body?.type === 'BlockStatement' && body.body.length === 1 ? body.body : [];

    return statement?.type === 'ReturnStatement' && statement.argument?.type === 'ObjectExpression'
        ? statement.argument
        : null;
}

/**
 * The registered name of a `mixins` entry: `'name'` or `<anything>.getByName('name')`. Shopware's vue adapter
 * puts a bare string through `Mixin.getByName()` itself, so both forms mean the same mixin.
 */
function registeredMixinName(element: t.Node): string | null {
    if (element.type === 'StringLiteral') {
        return element.value;
    }

    const isGetByName =
        element.type === 'CallExpression' &&
        element.callee.type === 'MemberExpression' &&
        !element.callee.computed &&
        element.callee.property.type === 'Identifier' &&
        element.callee.property.name === 'getByName';

    return isGetByName && element.arguments.length === 1 && element.arguments[0].type === 'StringLiteral'
        ? element.arguments[0].value
        : null;
}

function handleLifecycleHook(prop: t.ObjectMethod | t.ObjectProperty, ctx: Ctx, collected: Collected): void {
    const name = keyName(prop) as string;
    const fn = asFunction(prop);

    if (fn) {
        collected.hooks.push({ hook: LIFECYCLE_HOOKS[name], fn });
    } else {
        report(ctx, 'todo', `${name} is not a plain function`, prop);
    }
}

const OPTION_HANDLERS: Record<string, OptionHandler> = sourceKeyed<OptionHandler>({
    // The SFC's own <template> section replaces it.
    template: () => {},

    name: (prop, ctx) => {
        if (prop.type !== 'ObjectProperty' || prop.value.type !== 'StringLiteral') {
            report(ctx, 'skip', 'non-literal component name');
        } else if (prop.value.value !== ctx.componentName) {
            report(ctx, 'skip', `name '${prop.value.value}' does not match the directory name`);
        }
    },

    inheritAttrs: (prop, ctx, collected) => {
        if (prop.type === 'ObjectProperty' && prop.value.type === 'BooleanLiteral') {
            collected.inheritAttrs = String(prop.value.value);
        } else {
            report(ctx, 'todo', 'non-literal inheritAttrs', prop);
        }
    },

    props: (prop, ctx, collected) => {
        // Only a plain object literal can take a mixin's props; every other shape keeps its own declaration.
        collected.propsMergeable = false;

        if (prop.type !== 'ObjectProperty') {
            unknownOption(ctx, 'props', prop);
            return;
        }

        const value = prop.value;

        if (value.type !== 'ObjectExpression' && value.type !== 'ArrayExpression') {
            report(ctx, 'todo', 'unsupported props declaration', prop);
            return;
        }

        const names =
            value.type === 'ObjectExpression'
                ? value.properties.map(keyName)
                : value.elements.map((element) => (element?.type === 'StringLiteral' ? element.value : null));

        if (value.type === 'ObjectExpression') {
            collected.propsMergeable = value.properties.every((entry) => entry.type !== 'SpreadElement');
        }

        for (const name of names) {
            if (name) {
                collected.propNames.add(name);
                ctx.bindings.set(name, 'prop');
            }
        }

        collected.propsNode = value;
        collected.foreignNodes.push(value);
    },

    emits: (prop, ctx, collected) => {
        if (prop.type !== 'ObjectProperty') {
            unknownOption(ctx, 'emits', prop);
            return;
        }

        collected.emitsNode = prop.value;
        collected.foreignNodes.push(prop.value);
    },

    inject: (prop, ctx, collected) => {
        if (prop.type !== 'ObjectProperty') {
            unknownOption(ctx, 'inject', prop);
            return;
        }

        const names =
            prop.value.type === 'ArrayExpression'
                ? prop.value.elements.map((element) =>
                      element?.type === 'StringLiteral' && IDENTIFIER.test(element.value) ? element.value : null,
                  )
                : null;

        if (!names || names.includes(null)) {
            report(ctx, 'todo', 'unsupported inject declaration (only the array form is migrated)', prop);
            return;
        }

        // The Options API unwraps injected refs on read and forwards writes to `.value`; a plain binding does
        // neither, and nothing proves what the provider hands over.
        report(ctx, 'todo', 'array inject declaration requires runtime ref-unwrapping verification', prop);

        for (const injectName of names as string[]) {
            collected.injects.push(injectName);
            ctx.bindings.set(injectName, 'inject');
        }
    },

    data: (prop, ctx, collected) => {
        if ((asFunction(prop)?.params.length ?? 0) > 0) {
            report(ctx, 'todo', 'parameterized data() requires an explicit vm mapping', prop);
            return;
        }

        const returned = dataObject(prop);

        if (!returned) {
            report(ctx, 'todo', 'data() does not directly return an object literal', prop);
            return;
        }

        for (const entry of returned.properties) {
            const name = keyName(entry);

            if (
                entry.type !== 'ObjectProperty' ||
                !name ||
                !IDENTIFIER.test(name) ||
                (entry.shorthand && entry.value.type === 'Identifier' && entry.value.name === name)
            ) {
                report(ctx, 'todo', 'unsupported data() entry', entry);
                continue;
            }

            if (containsThisAccess(entry.value)) {
                report(ctx, 'todo', 'data() initializer reads component this and is not runtime-equivalent', entry);
            }

            collected.dataEntries.push({ name, valueNode: entry.value });
            ctx.bindings.set(name, 'data');
        }
    },

    computed: (prop, ctx, collected) => {
        for (const entry of objectOptionEntries(ctx, 'computed', prop) ?? []) {
            collectFnMember(entry, ctx, collected, 'computed', 'computed');
        }
    },

    methods: (prop, ctx, collected) => {
        for (const entry of objectOptionEntries(ctx, 'methods', prop) ?? []) {
            collectFnMember(entry, ctx, collected, 'method', 'methods');
        }
    },

    watch: (prop, ctx, collected) => {
        for (const entry of objectOptionEntries(ctx, 'watch', prop) ?? []) {
            const key = keyName(entry);

            if (entry.type === 'SpreadElement' || !key) {
                report(ctx, 'todo', 'unsupported watch entry', entry);
                continue;
            }

            collected.watchEntries.push({ key, prop: entry });
        }
    },

    shortcuts: (prop, ctx, collected) => {
        for (const entry of objectOptionEntries(ctx, 'shortcuts', prop) ?? []) {
            const key = keyName(entry);

            if (entry.type !== 'ObjectProperty' || !key) {
                report(ctx, 'todo', 'unsupported shortcuts entry', entry);
                continue;
            }

            collected.shortcutEntries.push({ key, prop: entry });
        }
    },

    // Only resolves the descriptors: the guards need every member the component declares (resolve-mixins.ts).
    mixins: (prop, ctx, collected) => {
        if (prop.type !== 'ObjectProperty' || prop.value.type !== 'ArrayExpression') {
            report(ctx, 'skip', 'unsupported mixins declaration');
            return;
        }

        for (const element of prop.value.elements) {
            const mixinName = element === null ? null : registeredMixinName(element);

            if (mixinName === null) {
                report(ctx, 'skip', `unsupported mixins entry${element ? ` '${raw(ctx, element)}'` : ''}`);
                continue;
            }

            const descriptor = findComposableDescriptor(mixinName);

            if (descriptor === undefined) {
                report(ctx, 'skip', `no composable registered for mixin '${mixinName}'`);
                continue;
            }

            if (ctx.extensionTarget && !PUBLISHED_COMPOSABLES.has(descriptor.import.name)) {
                report(
                    ctx,
                    'skip',
                    `${descriptor.import.name}() replaces the '${mixinName}' mixin but is not published to extensions through shopware:composables`,
                );
                continue;
            }

            if (!collected.mixins.includes(descriptor)) {
                collected.mixins.push(descriptor);
            }
        }
    },

    created: (prop, ctx, collected) => {
        collected.createdFn = asFunction(prop);

        if (!collected.createdFn) {
            report(ctx, 'todo', 'created is not a plain function', prop);
        }
    },
});

/** Classifies every top-level option into the collected state or a report. */
function classifyOptions(ctx: Ctx, options: t.ObjectExpression): Collected {
    const collected = createCollected();

    for (const prop of options.properties) {
        if (prop.type === 'SpreadElement') {
            report(ctx, 'skip', 'root option spread');
            continue;
        }

        const name = keyName(prop);

        if (!name) {
            report(ctx, 'skip', 'dynamic option key');
            continue;
        }

        const tier = OPTION_TIERS[name];
        const handler = OPTION_HANDLERS[name] ?? (LIFECYCLE_HOOKS[name] ? handleLifecycleHook : null);

        if (tier === 'skip') {
            report(ctx, 'skip', name);
        } else if (tier === 'todo') {
            report(ctx, 'todo', `convert '${name}' manually`, prop);
        } else if (handler) {
            handler(prop, ctx, collected);
        } else {
            unknownOption(ctx, name, prop);
        }
    }

    return collected;
}

export { type Collected, type CollectedMember, OPTION_HANDLERS, classifyOptions, dataObject };
