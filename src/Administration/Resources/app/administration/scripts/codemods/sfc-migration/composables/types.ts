/**
 * @sw-package framework
 * @private
 */

/** The shape of a mixin descriptor and the two helpers its member map is written with. */

/** `ref` appends `.value` on rewrite; `value` and `method` use the binding as written. */
type ComposableMemberKind = 'value' | 'ref' | 'method';

type ComposableMember = {
    kind: ComposableMemberKind;
    /** Property of the composable's return value, when it differs from the `this.<member>` key. */
    sourceKey?: string;
};

/** A prop the mixin declared; a composable cannot declare props, so it is merged into `defineProps`. */
type ComposableProvidedProp = {
    name: string;
    /** Source text of the prop definition, e.g. `{ type: Object, required: true }`. */
    definition: string;
};

/** A callback is invoked for its effect, a getter is read for its value. */
type ComposableCallbackKind = 'callback' | 'getter';

type ComposableCallback = {
    /** The member the mixin reached for on its host, which is also the options key. */
    name: string;
    kind: ComposableCallbackKind;
    /** The composable has a default, so a component without the member converts regardless. */
    optional?: boolean;
};

/**
 * A mixin that was an abstract controller rather than a helper: it owned the state a component worked against
 * and often a lifecycle. Its composable is wired up mechanically but cannot be proven equivalent, so its
 * output is always a draft.
 */
type ComposableScaffold = {
    /** The member the mixin called on its host; marks a scaffold that runs even when nothing reads from it. */
    iocMember?: string;
    /** `data()` keys that only configured the mixin; they move into the composable's options object. */
    configKeys?: string[];
    /** What the reviewer of the draft has to check, listed in the summary TODO. */
    checks: string[];
    /** Never `full`: the codemod cannot decide the questions above. */
    forcesPartial: true;
};

type ComposableDescriptor = {
    id: string;
    /** Matches `Mixin.getByName('x')` and the bare string form `mixins: ['x']` alike. */
    mixinNames: string[];
    import: { source: string; name: string };
    /** Keyed by the `this.<member>` access the descriptor answers. */
    members: Record<string, ComposableMember>;
    /** Members the composable calls itself, so a component override of one would no longer take effect. */
    internallyReferencedMembers?: string[];
    /** Members the mixin put on `this` that the composable does not return (reading one refuses the component). */
    unmappedMembers?: string[];
    /** The events the mixin emitted, keyed by the composable callback that emits each. */
    emits?: Record<string, string>;
    /** Props the mixin read off the instance, passed as `() => props.<name>` getters. */
    propArgs?: string[];
    /** Members the mixin expected its host to define; the component's own member is passed in. */
    callbackArgs?: ComposableCallback[];
    /** The props the mixin declared itself, merged for every declared mixin whether it is called or not. */
    providedProps?: ComposableProvidedProp[];
    /** Present for a mixin the codemod can only scaffold. */
    scaffold?: ComposableScaffold;
};

/** Members that are plain methods on both sides — the common case. */
function methodMembers(names: string[]): Record<string, ComposableMember> {
    return Object.fromEntries(names.map((name) => [name, { kind: 'method' as const }]));
}

/** Members a mixin held as reactive state or a computed, which a composable returns as a ref. */
function refMembers(names: string[]): Record<string, ComposableMember> {
    return Object.fromEntries(names.map((name) => [name, { kind: 'ref' as const }]));
}

export {
    type ComposableCallback,
    type ComposableCallbackKind,
    type ComposableDescriptor,
    type ComposableMember,
    type ComposableMemberKind,
    type ComposableProvidedProp,
    type ComposableScaffold,
    methodMembers,
    refMembers,
};
