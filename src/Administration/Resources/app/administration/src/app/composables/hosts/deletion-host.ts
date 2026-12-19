/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import type { ActionHost } from './action-host';
import { createActionHost } from './action-host';
import { defineHost } from './define-host';
import type { HostOutcome } from './outcome';

/** @private */
export type DeletionRequest = { ids: string[] };

/** @private */
export type DeletionResult = { deleted: string[] };

/** @private */
export type DeletionOutcome = HostOutcome<{
    /** Keeps the listing's selection, e.g. to let the user retry the records that stayed. */
    keepSelection?: boolean;
}>;

/** @private */
export type DeletionHost = ActionHost<DeletionRequest, DeletionResult, DeletionOutcome>;

/**
 * The part of a repository the deletion host needs. Method syntax keeps it assignable from a
 * repository of any entity.
 *
 * @private
 */
export type DeletingRepository = {
    delete(id: string, context?: typeof Shopware.Context.api): Promise<unknown>;
    syncDeleted(ids: string[], context?: typeof Shopware.Context.api): Promise<unknown>;
};

type DeletionHostOptions = {
    repository: DeletingRepository;
    context?: () => typeof Shopware.Context.api;
};

function createDeletionHost(hostId: string, { repository, context }: DeletionHostOptions): DeletionHost {
    return createActionHost<DeletionRequest, DeletionResult, DeletionOutcome>(hostId, {
        async step({ ids }) {
            const apiContext = context?.() ?? Shopware.Context.api;

            if (ids.length === 1) {
                await repository.delete(ids[0], apiContext);
            } else if (ids.length > 1) {
                await repository.syncDeleted(ids, apiContext);
            }

            return { deleted: [...ids] };
        },
    });
}

/**
 * Creates a deletion host. Single and bulk deletion share it; an empty request sends nothing and
 * still counts as a success, so work a plugin queued for the run happens anyway.
 *
 * @private
 */
export const useDeletionHost = defineHost('deletion', createDeletionHost);
