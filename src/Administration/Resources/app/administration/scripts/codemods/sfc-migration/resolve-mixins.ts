/**
 * @sw-package framework
 */

/**
 * Step 2 of the script transform: turn the declared mixins into composable calls, or refuse the component.
 *
 * Runs between classification and the rewrite pass: the guards need the component's complete member set, and
 * the rewrite pass needs the composable bindings registered. All guards run before anything is bound, so a
 * component failing one never gets half of its mixins converted.
 *
 * Only members the script or the template reads are bound (the template cannot be rewritten, so its names have
 * to exist as written). A descriptor nothing reads is dropped, unless it is a scaffold that drives a member of
 * its host: then its lifecycle is the point of calling it.
 */

import type * as t from '@babel/types';
import { GENERATED_HELPER_NAMES, RESERVED_BINDING, type MemberKind, type TodoEntry } from './tables';
import {
    type Ctx,
    type ObjectMember,
    bindingName,
    keyName,
    report,
    reportAtDeclaration,
    reportReview,
    thisMemberNames,
} from './ast';
import { type ComposableDescriptor, composableCallbacks, scaffoldRunsUnread } from './composables';
import { type Collected, dataObject } from './option-handlers';

const MEMBER_OPTIONS = new Set([
    'props',
    'computed',
    'methods',
    'inject',
]);

type ResolvedComposable = {
    descriptor: ComposableDescriptor;
    /** The members the component uses, in descriptor order; a renamed one carries its review TODO. */
    entries: { member: string; sourceKey: string; binding: string; renameTodo?: TodoEntry }[];
    /** `key: value` texts of the options object the composable is called with. */
    args: string[];
    /** `data()` entries routed into that options object, rendered after the rewrite pass. */
    config: { key: string; valueNode: t.Node }[];
};

/** The member names an option literal declares: object keys, or the strings of an array. */
function declaredNames(node: t.Node): string[] {
    if (node.type === 'ObjectExpression') {
        return node.properties.map(keyName).filter((name): name is string => Boolean(name));
    }

    if (node.type === 'ArrayExpression') {
        return node.elements.flatMap((element) => (element?.type === 'StringLiteral' ? [element.value] : []));
    }

    return [];
}

/** The literal that declares an option's instance members: `props`, `computed`, `methods`, `inject` or `data()`. */
function memberDeclaration(option: ObjectMember): t.Node | null {
    const name = keyName(option);

    if (name === 'data' && option.type !== 'SpreadElement') {
        return dataObject(option);
    }

    return MEMBER_OPTIONS.has(name ?? '') && option.type === 'ObjectProperty' ? option.value : null;
}

/**
 * Every name the component itself puts on the instance, read off the options AST rather than off `Collected`:
 * an entry the codemod dropped as unsupported still shadows a mixin's member at runtime.
 */
function collectOwnMemberNames(options: t.ObjectExpression): Set<string> {
    return new Set(
        options.properties.flatMap((option) => {
            const declaration = memberDeclaration(option);

            return declaration ? declaredNames(declaration) : [];
        }),
    );
}

/** The event names an `emits` array declares, or null for any other shape. */
function emitsEventNames(node: t.Node): string[] | null {
    if (node.type !== 'ArrayExpression') {
        return null;
    }

    const names = node.elements.map((element) => (element?.type === 'StringLiteral' ? element.value : null));

    return names.every((name): name is string => name !== null) ? names : null;
}

/**
 * Refuses a component that does not supply what a mixin took from its host: its events, the props it read and
 * the members it called. All three reach the composable as call arguments.
 */
function refuseUnmetDependencies(
    ctx: Ctx,
    descriptor: ComposableDescriptor,
    collected: Collected,
    ownMembers: ReadonlySet<string>,
): void {
    const events = Object.values(descriptor.emits ?? {});

    if (events.length > 0 && collected.emitsNode && emitsEventNames(collected.emitsNode) === null) {
        report(
            ctx,
            'skip',
            `emits is not a plain list of event names, so the '${descriptor.id}' mixin's events cannot be merged`,
        );
    }

    for (const prop of descriptor.propArgs ?? []) {
        if (!collected.propNames.has(prop)) {
            report(ctx, 'skip', `component does not declare the '${prop}' prop the '${descriptor.id}' mixin reads`);
        }
    }

    for (const callback of composableCallbacks(descriptor)) {
        const kind = ctx.bindings.get(callback.name);

        // Declared but dropped by classification (a decorated method, an unsupported key): it still exists at runtime.
        if (kind === undefined && ownMembers.has(callback.name)) {
            report(
                ctx,
                'skip',
                `'${callback.name}' is declared in a shape that cannot be handed to the '${descriptor.id}' composable`,
            );
        } else if (kind === undefined && !callback.optional) {
            report(
                ctx,
                'skip',
                `component does not define '${callback.name}', which the '${descriptor.id}' composable calls`,
            );
        } else if (kind !== undefined && callback.kind === 'callback' && kind !== 'method') {
            report(ctx, 'skip', `'${callback.name}' is not a method, but the '${descriptor.id}' composable calls it`);
        }
    }
}

/**
 * Refuses a component whose own members collide with a mixin: a redefined member, a write to a member the
 * composable returns as a constant, or a read of a member the composable does not provide.
 */
function refuseMemberConflicts(
    ctx: Ctx,
    descriptor: ComposableDescriptor,
    members: { own: ReadonlySet<string>; read: ReadonlySet<string>; assigned: ReadonlySet<string> },
): void {
    const internal = descriptor.internallyReferencedMembers ?? [];

    for (const member of internal.filter((name) => members.own.has(name))) {
        report(ctx, 'skip', `component redefines '${member}', which the '${descriptor.id}' composable calls internally`);
    }

    for (const [member, spec] of Object.entries(descriptor.members)) {
        // Vue's option merge would let the component's member win, but after the migration both bindings would
        // share one name.
        if (members.own.has(member) && !internal.includes(member)) {
            report(ctx, 'skip', `component redefines '${member}' from the '${descriptor.id}' mixin`);
        }

        // A destructured member is a `const`; only a ref still takes `x.value = …`.
        if (spec.kind !== 'ref' && members.assigned.has(member)) {
            report(
                ctx,
                'skip',
                `'${member}' is assigned to, but the '${descriptor.id}' composable returns it as a constant`,
            );
        }
    }

    for (const member of descriptor.unmappedMembers ?? []) {
        if (!members.own.has(member) && members.read.has(member)) {
            report(ctx, 'skip', `'${member}' is read but the '${descriptor.id}' composable does not provide it`);
        }
    }
}

/**
 * Registers the props the mixins declared, so `this.<prop>` rewrites to `props.<prop>`. A component prop of
 * the same name wins, as in Vue's option merge.
 */
function resolveProvidedProps(ctx: Ctx, collected: Collected): void {
    for (const descriptor of collected.mixins) {
        for (const provided of descriptor.providedProps ?? []) {
            if (collected.propNames.has(provided.name)) {
                continue;
            }

            if (!collected.propsMergeable) {
                report(
                    ctx,
                    'skip',
                    `props are not a plain object literal, so the '${descriptor.id}' mixin's props cannot be merged`,
                );
            }

            collected.propNames.add(provided.name);
            collected.providedProps.push(provided);
            ctx.bindings.set(provided.name, 'prop');
        }
    }
}

/**
 * Moves the `data()` entries that only configure a scaffolded mixin into its composable's options object.
 * They initialized the mixin's own state through Vue's option merge, so they were never members of their own.
 */
function routeScaffoldConfig(
    collected: Collected,
    ownMembers: Set<string>,
): Map<ComposableDescriptor, ResolvedComposable['config']> {
    const routed = new Map<ComposableDescriptor, ResolvedComposable['config']>();
    const routedNames = new Set<string>();

    for (const descriptor of collected.mixins) {
        const config: ResolvedComposable['config'] = [];

        for (const key of descriptor.scaffold?.configKeys ?? []) {
            const dataEntry = collected.dataEntries.find((entry) => entry.name === key);

            if (dataEntry) {
                config.push({ key, valueNode: dataEntry.valueNode });
                routedNames.add(key);
                ownMembers.delete(key);
            }
        }

        routed.set(descriptor, config);
    }

    collected.dataEntries = collected.dataEntries.filter((entry) => !routedNames.has(entry.name));

    return routed;
}

/** How one of the component's own members reaches a composable: state by value, methods by call. */
function instanceMemberText(ctx: Ctx, member: string, kind: MemberKind): string {
    const binding = bindingName(ctx, member);

    switch (kind) {
        case 'prop':
            ctx.helpers.add('props');
            return `() => props.${member}`;
        case 'data':
        case 'computed':
            return `() => ${binding}.value`;
        case 'method':
            return `(...args) => ${binding}(...args)`;
        default:
            return `() => ${binding}`;
    }
}

/**
 * The options object a composable is called with. Every argument defers the read: the call sits above the
 * member sections it points at, so an eager reference would hit their temporal dead zone.
 */
function composableArguments(ctx: Ctx, descriptor: ComposableDescriptor): string[] {
    const args: string[] = [];

    for (const [callbackName, event] of Object.entries(descriptor.emits ?? {})) {
        ctx.helpers.add('emit');
        args.push(`${callbackName}: (...args) => emit('${event}', ...args)`);
    }

    for (const prop of descriptor.propArgs ?? []) {
        ctx.helpers.add('props');
        args.push(`${prop}: () => props.${prop}`);
    }

    for (const callback of composableCallbacks(descriptor)) {
        const kind = ctx.bindings.get(callback.name);

        if (kind !== undefined) {
            args.push(`${callback.name}: ${instanceMemberText(ctx, callback.name, kind)}`);
        }
    }

    return args;
}

/** The member name itself, or `<member>$<n>` when another declaration already claims it. */
function freeBindingName(member: string, claimed: ReadonlySet<string>): string {
    if (!claimed.has(member) && !RESERVED_BINDING.test(member)) {
        return member;
    }

    let suffix = 1;

    while (claimed.has(`${member}$${suffix}`)) {
        suffix += 1;
    }

    return `${member}$${suffix}`;
}

/** The composable members the component reads, each bound under a name no other declaration claims. */
function bindComposableMembers(
    ctx: Ctx,
    descriptor: ComposableDescriptor,
    readMembers: ReadonlySet<string>,
    claimed: Set<string>,
): ResolvedComposable['entries'] {
    const entries: ResolvedComposable['entries'] = [];

    for (const [member, spec] of Object.entries(descriptor.members)) {
        if (!readMembers.has(member)) {
            continue;
        }

        const binding = freeBindingName(member, claimed);
        let renameTodo: TodoEntry | undefined;

        if (binding !== member && ctx.templateIdentifiers.has(member)) {
            report(ctx, 'skip', `'${member}' is read in the template and its binding name is already taken`);
            continue;
        }

        // The rename keeps the component migratable, but nobody chose the name and it costs the member its
        // place in swDefinePublic, so the draft says so where the name is introduced.
        if (binding !== member) {
            ctx.renamedBindings.set(member, binding);
            renameTodo = reportAtDeclaration(
                ctx,
                `'${member}' was renamed to '${binding}' — its name is already taken by another binding`,
                'The draft runs as emitted; a renamed member stays out of swDefinePublic, so rename it and its uses to have it public or prettier',
            );
        }

        claimed.add(binding);
        ctx.bindings.set(member, spec.kind === 'ref' ? 'data' : 'method');
        entries.push({ member, sourceKey: spec.sourceKey ?? member, binding, renameTodo });
    }

    return entries;
}

/** A scaffold can be wired up mechanically but not proven equivalent, so its draft lists what to check. */
function noteScaffoldReview(ctx: Ctx, descriptor: ComposableDescriptor, config: ResolvedComposable['config']): void {
    const routedKeys = config.map(({ key }) => key);

    reportReview(
        ctx,
        `${descriptor.import.name}() replaces the '${descriptor.id}' mixin`,
        'Nothing is missing from the draft; what the codemod cannot decide is whether it behaves the same — check:',
        [
            ...(descriptor.scaffold?.checks ?? []),
            ...(routedKeys.length > 0
                ? [`these were routed into the composable options instead of staying state: ${routedKeys.join(', ')}`]
                : []),
        ],
    );
}

function resolveMixins(
    ctx: Ctx,
    collected: Collected,
    options: t.ObjectExpression,
    preludeBindings: ReadonlySet<string>,
): ResolvedComposable[] {
    if (collected.mixins.length === 0) {
        return [];
    }

    const ownMembers = collectOwnMemberNames(options);
    // A watch key names its source as a string instead of reaching for it through `this`.
    const readMembers = new Set([
        ...ctx.templateIdentifiers,
        ...thisMemberNames(options),
        ...collected.watchEntries.map(({ key }) => key.split('.')[0]),
    ]);
    const assignedMembers = new Set(thisMemberNames(options, true));

    resolveProvidedProps(ctx, collected);

    const routedConfig = routeScaffoldConfig(collected, ownMembers);
    const active = collected.mixins.filter(
        (descriptor) =>
            scaffoldRunsUnread(descriptor) || Object.keys(descriptor.members).some((member) => readMembers.has(member)),
    );

    for (const descriptor of collected.mixins) {
        refuseMemberConflicts(ctx, descriptor, { own: ownMembers, read: readMembers, assigned: assignedMembers });
    }

    for (const descriptor of active) {
        refuseUnmetDependencies(ctx, descriptor, collected, ownMembers);
    }

    if (ctx.reports.some((entry) => entry.kind === 'skip')) {
        return [];
    }

    // A binding named after a component tag would be resolved instead of the component.
    const claimed = new Set([...preludeBindings, ...GENERATED_HELPER_NAMES, ...ctx.templateComponentTags]);

    return active.map((descriptor) => {
        const entries = bindComposableMembers(ctx, descriptor, readMembers, claimed);
        const config = routedConfig.get(descriptor) ?? [];

        if (descriptor.scaffold) {
            noteScaffoldReview(ctx, descriptor, config);
        }

        return { descriptor, entries, args: composableArguments(ctx, descriptor), config };
    });
}

export { type ResolvedComposable, collectOwnMemberNames, emitsEventNames, resolveMixins };
