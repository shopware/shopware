/**
 * @sw-package framework
 * @private
 *
 * Runs native setup overrides against components that are still rendered through the Twig pipeline.
 *
 * The whole module works around one ordering constraint: only a `setup()` return value outranks
 * `data` and `computed` in Vue's instance proxy, but `setup()` runs before either of them exists.
 * So the slot is reserved in `setup()` and filled in `created()`.
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */

import { computed, customRef, getCurrentInstance, isReadonly, isRef, unref } from 'vue';
import type { ComponentInternalInstance, SetupContext } from '@vue/runtime-core';
import type { ComponentConfig } from 'src/core/factory/async-component.factory';
import { _overridesMap } from './index';
import { trackSetupHmrComponent } from './script-hmr';
import {
    createOverrideLocalState,
    exposeOverrideLocalState,
    getOverrideLocalState,
    isOverrideLocalStateKey,
    mergeOverrideState,
} from './data-scope-helper';
import type { OverrideLocalState } from './data-scope-helper';
import { isHost } from '../../composables/hosts/define-host';
import { createOverrideOwner, runAsHostOwner } from '../../composables/hosts/host-owner';

type AnyRecord = Record<string, unknown>;
type SetupResult = AnyRecord | undefined;

// Hands the object created in setup() over to created(). Keyed per instance because the config is
// shared by every instance of the component.
const bags = new WeakMap<ComponentInternalInstance, AnyRecord>();

// The read-only refs previousState hands out. They report writes instead of rejecting them, so
// isReadonly() cannot tell them apart from a writable ref.
const previousStateRefs = new WeakSet<object>();

/**
 * @private
 */
export function attachSetupOverrideShim(componentName: string, config: ComponentConfig): void {
    // A string template means the component came out of the Twig pipeline; migrated SFCs run their
    // overrides through createExtendableSetup() instead. Whether overrides exist is checked per
    // instance below: sync components are built before the override SFCs mount and register, so at
    // this point the map is still empty for them.
    if (typeof config.template !== 'string') {
        return;
    }

    const originalSetup = config.setup;

    // Vue keeps a live reference to whatever setup() returns as `setupState`, which is what later lets
    // created() write into it. The overrides cannot run here - `data` and `computed` do not exist yet,
    // so previousState would be empty. An existing setup() keeps its own return value as the starting
    // content instead of being replaced.
    config.setup = function shimSetup(props: Record<string, unknown>, context: SetupContext) {
        const originalResult = (originalSetup ? originalSetup.call(this, props, context) : undefined) as SetupResult;

        if (!_overridesMap[componentName]?.length) {
            return originalResult;
        }

        trackSetupHmrComponent(componentName);

        const bag: AnyRecord = originalResult ?? {};

        // Override-file-local bindings (`__swOverride`) are nested one level down, where Vue's setupState
        // unwrapping no longer reaches. A reactive container unwraps refs on access at any depth, and
        // lets several override files merge their namespaces instead of replacing each other - the same
        // shape createExtendableSetup() gives migrated components. Non-enumerable, so the per-override
        // previousState snapshot (`{ ...bag }`) never picks it up.
        exposeOverrideLocalState(bag, createOverrideLocalState());

        const instance = getCurrentInstance();

        if (instance) {
            bags.set(instance, bag);
        }

        return bag;
    };

    const shimMixin = {
        created(this: { $: ComponentInternalInstance }) {
            const instance = this.$;
            const bag = bags.get(instance);

            if (!bag) {
                return;
            }

            // Deliberately skips `setupState`: what an earlier override or the component's own setup()
            // put there is served from the per-override snapshot below. Mirrors Vue's own order minus
            // that first step.
            const readBaseState = (key: string): unknown => {
                const data = instance.data as AnyRecord;

                if (data && key in data) {
                    return data[key];
                }

                if (instance.props && key in instance.props) {
                    return (instance.props as AnyRecord)[key];
                }

                return (instance as unknown as { ctx: AnyRecord }).ctx[key];
            };

            // Resolves `installed` first, then the base state - the same order Vue's instance proxy uses,
            // with `installed` standing in for setupState. A proxy avoids having to enumerate data,
            // computed and methods upfront.
            //
            // Every key except functions is served as a read-only ref, plain values and refs alike. That is
            // what createDataScope() hands to overrides of migrated components (toRefs semantics), so an
            // override reads `previousState.x.value` without knowing whether the component was migrated.
            // Functions stay callable as `previousState.x()`. Writes go through the override's return
            // value; a write attempt - to `.value` or to the key itself - is reported and dropped instead
            // of reaching data, ctx or an earlier override's ref behind Vue's back. Wrapping refs as well
            // means an override returning `{ x: previousState.x }` installs the read-only wrapper, not the
            // original ref.
            const createPreviousState = (installed: AnyRecord): AnyRecord => {
                const reportWrite = (key: string): void => {
                    console.error(
                        `[${componentName}] previousState is read-only. Return "${key}" from the override instead of assigning to previousState.${key}.`,
                    );
                };

                // One wrapper per key, so `previousState.x === previousState.x` holds and passing the same
                // ref to several watch() sources does not create a new object on every access.
                const wrapperCache = new Map<string, unknown>();

                const read = (key: string): unknown => (Object.hasOwn(installed, key) ? installed[key] : readBaseState(key));

                return new Proxy({} as AnyRecord, {
                    get: (_target, key) => {
                        // Vue probes objects with `__v_isRef`, `__v_raw` & co and with symbol keys.
                        // Answering those with an accessor would make the proxy itself look like a ref.
                        if (typeof key !== 'string' || key.startsWith('__v_') || isOverrideLocalStateKey(key)) {
                            return undefined;
                        }

                        if (!wrapperCache.has(key)) {
                            const current = read(key);

                            // A host is a registry of hooks, not state: it is handed over as it is, the same
                            // as on a migrated component, so `previousState.x.deletion.modify()` works on both.
                            if (typeof current === 'function' || isHost(current)) {
                                wrapperCache.set(key, current);
                            } else {
                                const wrapper = customRef(() => ({
                                    get: () => unref(read(key)),
                                    set: () => reportWrite(key),
                                }));

                                previousStateRefs.add(wrapper);
                                wrapperCache.set(key, wrapper);
                            }
                        }

                        return wrapperCache.get(key);
                    },
                    // Without this trap the assignment would land in the empty target and vanish silently.
                    // Returning false would throw in strict mode, so the write is reported and swallowed.
                    set: (_target, key) => {
                        reportWrite(String(key));

                        return true;
                    },
                });
            };

            // Where a base write `this.x = …` ends up without an override: data for a data-backed key, the
            // computed's own setter for a computed option - typically a `currentValue` that emits
            // `update:value`. Vue defines every computed option as an accessor on ctx, with a setter that
            // already warns for getter-only ones. Only computed options are looked up there: in dev builds
            // props and setup state are exposed on ctx with no-op setters as well.
            const resolveBaseWrite = (key: string): ((newValue: unknown) => void) | undefined => {
                const data = instance.data as AnyRecord;

                if (data && key in data) {
                    return (newValue) => {
                        data[key] = newValue;
                    };
                }

                const computedOptions = (instance.proxy?.$options.computed ?? {}) as AnyRecord;
                if (!Object.hasOwn(computedOptions, key)) {
                    return undefined;
                }

                const ctx = (instance as unknown as { ctx: AnyRecord }).ctx;

                return (newValue) => {
                    ctx[key] = newValue;
                };
            };

            // The base component keeps writing `this.x = …`, and Vue sends that to setupState before data
            // and computed. For a data- or computed-backed key the write would land on the override's value:
            // a read-only ref warns and drops it, a plain value is replaced. Either way data never changes
            // and a computed setter never runs, so an override deriving from previousState.x stays stuck on
            // the old value and a v-model relying on the setter's emit breaks. Migrated components do not
            // have this problem because their script writes to its own local ref, so the write is sent back
            // to where the base would have written it. A writable ref the override returns keeps receiving
            // writes: the override owns that state, and a v-model in its template has to reach it.
            const routeBaseWrites = (key: string, value: unknown): unknown => {
                const ownsState = isRef(value) && !isReadonly(value) && !previousStateRefs.has(value);
                const baseWrite = ownsState ? undefined : resolveBaseWrite(key);

                if (!baseWrite) {
                    return value;
                }

                return computed({
                    get: () => unref(value),
                    set: baseWrite,
                });
            };

            const context = {
                attrs: instance.attrs,
                slots: instance.slots,
                emit: instance.emit,
                expose: () => {},
            } as SetupContext;

            // Vue activates the component's effect scope around lifecycle hooks, so watchers and
            // computeds the overrides create here are disposed on unmount without further handling.
            _overridesMap[componentName].forEach((override, index) => {
                // Snapshot per override: the bag already holds the component's own setup() result and
                // everything earlier overrides installed, so override N sees N-1 - but not its own
                // result, which is only written after the call. That keeps the read from looping.
                const previousState = createPreviousState({ ...bag });
                const result = runAsHostOwner(
                    createOverrideOwner(componentName, index),
                    () => override(previousState as never, instance.props as never, context) as AnyRecord,
                );

                if (result === undefined) {
                    return;
                }

                Object.keys(result).forEach((key) => {
                    if (isOverrideLocalStateKey(key)) {
                        mergeOverrideState(getOverrideLocalState(bag), result[key] as OverrideLocalState);
                        return;
                    }

                    bag[key] = routeBaseWrites(key, result[key]);
                    // Vue memoises which bucket a key resolved from on first access. Anything that read the
                    // key earlier - an immediate watcher, a preceding created hook - pinned it to `data`,
                    // and setupState would never be consulted again.
                    delete (instance as unknown as { accessCache: Record<string, unknown> }).accessCache[key];
                });
            });
        },
    };

    // Vue runs the created() hooks of `extends` before those of `mixins`, recursively. Component.build()
    // nests the base config into `extends` for Component.extend() and for every legacy
    // Component.override(), so only the innermost config's mixins run ahead of the base created() - the
    // one that usually calls methods an override replaces, like createdComponent(). setup() stays on the
    // outer config: Vue only ever reads it from there.
    let innermostConfig = config;

    while (innermostConfig.extends && typeof innermostConfig.extends !== 'string') {
        innermostConfig = innermostConfig.extends;
    }

    const existingMixins = (innermostConfig.mixins ?? []) as unknown[];

    // Placed first: Vue caches the bucket a key resolves to on first access, so any created() hook that
    // touches an overridden key before this one would pin it to `data` and the override would be lost.
    // A new array, because build() copies configs shallowly and the old one belongs to the registry.
    innermostConfig.mixins = [
        shimMixin,
        ...existingMixins,
    ] as ComponentConfig['mixins'];
}
