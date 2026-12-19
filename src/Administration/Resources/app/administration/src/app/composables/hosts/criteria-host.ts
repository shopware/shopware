/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import { ref } from 'vue';
import type CriteriaType from 'src/core/data/criteria.data';
import { defineHost } from './define-host';
import type { HostOwner } from './host-owner';
import { getCurrentHostOwner, reportHookError } from './host-owner';

type Criteria = CriteriaType;

interface DraftMethods<TSelf> {
    addAssociation: (path: string) => TSelf;
    getAssociation: (path: string) => AssociationDraft;
    addFilter: (filter: Parameters<Criteria['addFilter']>[0]) => TSelf;
    addIncludes: (include: Parameters<Criteria['addIncludes']>[0]) => TSelf;
    addFields: (...fields: string[]) => TSelf;
    addAggregation: (aggregation: Parameters<Criteria['addAggregation']>[0]) => TSelf;
}

declare const rootDraftBrand: unique symbol;

/**
 * The part of a criteria a plugin may change: what to load, not how the list is paged or sorted.
 * Paging, the search term, the root sorting and the total count stay with core. Its methods return
 * the draft, so a hook can end with `return draft.addAssociation(…)`.
 *
 * @private
 */
export interface CriteriaDraft extends DraftMethods<CriteriaDraft> {
    readonly [rootDraftBrand]: true;
}

/**
 * An association's criteria. Unlike the root, its sorting is the plugin's to set. It is not a
 * {@link CriteriaDraft}, so returning it from a hook instead of the root fails type checking.
 *
 * @private
 */
export interface AssociationDraft extends DraftMethods<AssociationDraft> {
    addSorting: (sorting: Parameters<Criteria['addSorting']>[0]) => AssociationDraft;
}

/**
 * Receives a draft of the criteria and returns it with the plugin's changes. Returning anything but
 * the draft it received is a bug and drops the hook's change.
 *
 * @private
 */
export type CriteriaModifyHook = (draft: CriteriaDraft) => CriteriaDraft;

/**
 * A host around a criteria core builds.
 *
 * @private
 */
export type CriteriaHost = {
    /** Changes what core loads. Runs every time core builds the criteria; must be synchronous. */
    modify: (hook: CriteriaModifyHook) => () => void;
    /** Returns `criteria` with every plugin's changes applied. Core only; reactive in a computed. */
    apply: (criteria: Criteria) => Criteria;
};

const ROOT_METHODS = new Set([
    'addAssociation',
    'getAssociation',
    'addFilter',
    'addIncludes',
    'addFields',
    'addAggregation',
]);
const ASSOCIATION_METHODS = new Set([
    ...ROOT_METHODS,
    'addSorting',
]);

/**
 * Hands out a criteria with only the draft's methods. The types already restrict plugin code; this
 * makes a JavaScript plugin fail as loudly as a TypeScript one.
 */
function createDraft(criteria: Criteria, isAssociation: boolean): CriteriaDraft {
    const allowed = isAssociation ? ASSOCIATION_METHODS : ROOT_METHODS;

    const draft: CriteriaDraft = new Proxy(criteria, {
        get(target, key, receiver) {
            // Symbols are probed by tooling such as console.log or instanceof.
            if (typeof key !== 'string') {
                return Reflect.get(target, key, receiver) as unknown;
            }

            if (!allowed.has(key)) {
                throw new Error(`[criteria host] "${key}" is not available on a criteria draft.`);
            }

            if (key === 'getAssociation') {
                return (path: string) => createDraft(target.getAssociation(path), true);
            }

            const method = Reflect.get(target, key, receiver) as (...args: unknown[]) => unknown;

            return (...args: unknown[]) => {
                method.apply(target, args);

                return draft;
            };
        },
    }) as Criteria & CriteriaDraft;

    return draft;
}

function createCriteriaHost(hostId: string): CriteriaHost {
    const hooks: { hook: CriteriaModifyHook; owner: HostOwner }[] = [];
    // Bumped on every (un)registration, so a computed that calls apply() rebuilds when an override
    // hooks in after the first render.
    const version = ref(0);

    return {
        modify(hook) {
            const entry = { hook, owner: getCurrentHostOwner() };
            hooks.push(entry);
            version.value += 1;

            return () => {
                hooks.splice(hooks.indexOf(entry), 1);
                version.value += 1;
            };
        },

        apply(criteria) {
            // eslint-disable-next-line @typescript-eslint/no-unused-expressions -- read only to track it
            version.value;

            return hooks.reduce((current, { hook, owner }) => {
                const copy = Shopware.Data.Criteria.fromCriteria(current);
                const draft = createDraft(copy, false);

                try {
                    const returned = hook(draft) as unknown;

                    if (returned instanceof Promise) {
                        throw new Error('criteria hooks run while core builds the criteria and must be synchronous.');
                    }

                    if (returned !== draft) {
                        throw new Error('modify must return the draft it received, e.g. `return draft.addAssociation(…)`.');
                    }

                    return copy;
                } catch (error) {
                    // The criteria stays as the previous hook returned it.
                    reportHookError(hostId, 'modify', owner, error);

                    return current;
                }
            }, criteria);
        },
    };
}

/**
 * Creates a criteria host. Core builds its criteria as before and passes it through `apply()`:
 *
 * ```js
 * productCriteria() {
 *     return this.criteria.apply(buildProductCriteria());
 * }
 * ```
 *
 * @private
 */
export const useCriteriaHost = defineHost('criteria', createCriteriaHost);
