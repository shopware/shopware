/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import type Repository from 'src/core/data/repository.data';
import type { CriteriaHost } from './criteria-host';
import { useCriteriaHost } from './criteria-host';
import type { DeletingRepository, DeletionHost } from './deletion-host';
import { useDeletionHost } from './deletion-host';
import type { SaveHost } from './save-host';
import { useSaveHost } from './save-host';

/**
 * A list page: what it loads and how it deletes.
 *
 * @private
 */
export type EntityListingHost = {
    criteria: CriteriaHost;
    deletion: DeletionHost;
};

/**
 * A detail page: what it loads and how it saves.
 *
 * @private
 */
export type EntityDetailHost<TEntityName extends keyof EntitySchema.EntityKeys> = {
    criteria: CriteriaHost;
    save: SaveHost<TEntityName>;
};

type EntityHostOptions<TEntityName extends keyof EntitySchema.EntityKeys> = {
    repository: Repository<TEntityName>;
    context?: () => typeof Shopware.Context.api;
};

/**
 * Creates the hosts of a list page. Return them from the page's `setup()` as they are, so an
 * override reads `criteria` and `deletion` directly. Hand `deletion` to `sw-entity-listing`, and pass
 * the page's criteria through `criteria.apply()`.
 *
 * @example
 * setup() {
 *     return useEntityListingHost('sw-product-list', { repository });
 * }
 *
 * @private
 */
export function useEntityListingHost(
    pageName: string,
    options: { repository: DeletingRepository; context?: () => typeof Shopware.Context.api },
): EntityListingHost {
    return {
        criteria: useCriteriaHost(pageName),
        deletion: useDeletionHost(pageName, options),
    };
}

/**
 * Creates the hosts of a detail page. Return them from the page's `setup()` as they are, so an
 * override reads `criteria` and `save` directly.
 *
 * @private
 */
export function useEntityDetailHost<TEntityName extends keyof EntitySchema.EntityKeys>(
    pageName: string,
    options: Partial<EntityHostOptions<TEntityName>> = {},
): EntityDetailHost<TEntityName> {
    return {
        criteria: useCriteriaHost(pageName),
        save: useSaveHost(pageName, options),
    };
}
