/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import type Repository from 'src/core/data/repository.data';
import type { CriteriaHost } from './criteria-host';
import { useCriteriaHost } from './criteria-host';
import { defineHost } from './define-host';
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
 * Creates the hosts of a list page. Hand `deletion` to `sw-entity-listing`, and pass the page's
 * criteria through `criteria.apply()`.
 *
 * @private
 */
export const useEntityListingHost = defineHost(
    'entity-listing',
    (
        hostId,
        options: { repository: DeletingRepository; context?: () => typeof Shopware.Context.api },
    ): EntityListingHost => ({
        criteria: useCriteriaHost(hostId),
        deletion: useDeletionHost(hostId, options),
    }),
);

/**
 * Creates the hosts of a detail page.
 *
 * @private
 */
export const useEntityDetailHost = defineHost(
    'entity-detail',
    (hostId, options: Partial<EntityHostOptions<keyof EntitySchema.EntityKeys>> = {}) => ({
        criteria: useCriteriaHost(hostId),
        save: useSaveHost(hostId, options),
    }),
) as <TEntityName extends keyof EntitySchema.EntityKeys>(
    id: string,
    options?: Partial<EntityHostOptions<TEntityName>>,
) => EntityDetailHost<TEntityName> & { kind: string; id: string };
