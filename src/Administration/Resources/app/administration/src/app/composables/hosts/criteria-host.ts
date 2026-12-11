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

/**
 * The part of a criteria a plugin may change: what to load, not how the list is paged or sorted.
 * Paging, the search term, the root sorting and the total count stay with core.
 *
 * @private
 */
export type CriteriaDraft = {
    addAssociation: (path: string) => CriteriaDraft;
    getAssociation: (path: string) => AssociationDraft;
    addFilter: (filter: Parameters<Criteria['addFilter']>[0]) => CriteriaDraft;
    addIncludes: (include: Parameters<Criteria['addIncludes']>[0]) => CriteriaDraft;
    addFields: (...fields: string[]) => CriteriaDraft;
    addAggregation: (aggregation: Parameters<Criteria['addAggregation']>[0]) => CriteriaDraft;
};

/**
 * An association's criteria. Unlike the root, its sorting is the plugin's to set.
 *
 * @private
 */
export type AssociationDraft = CriteriaDraft & {
    addSorting: (sorting: Parameters<Criteria['addSorting']>[0]) => AssociationDraft;
    getAssociation: (path: string) => AssociationDraft;
};

/**
 * A host around a criteria core builds.
 *
 * @private
 */
export type CriteriaHost = {
    /** Changes what core loads. Runs every time core builds the criteria; must be synchronous. */
    modify: (hook: (criteria: CriteriaDraft) => void) => () => void;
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
    });

    return draft;
}

function createCriteriaHost(hostId: string): CriteriaHost {
    const hooks: { hook: (criteria: CriteriaDraft) => void; owner: HostOwner }[] = [];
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

                try {
                    const returned = hook(createDraft(copy, false)) as unknown;

                    if (returned instanceof Promise) {
                        throw new Error('criteria hooks run while core builds the criteria and must be synchronous.');
                    }

                    return copy;
                } catch (error) {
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
 *     return this.productDetail.criteria.apply(buildProductCriteria());
 * }
 * ```
 *
 * @private
 */
export const useCriteriaHost = defineHost('criteria', createCriteriaHost);
