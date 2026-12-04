/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import type Repository from 'src/core/data/repository.data';
import type { ActionHost } from './action-host';
import { createActionHost } from './action-host';
import { defineHost } from './define-host';
import type { Outcome } from './outcome';

/** @private */
export type SaveRequest<TEntityName extends keyof EntitySchema.EntityKeys> = {
    entity: EntitySchema.Entity<TEntityName>;
};

/** @private */
export type SaveResult = {
    /** `false` when there was nothing to save; the run still succeeds. */
    persisted: boolean;
};

/** @private */
export type SaveHost<TEntityName extends keyof EntitySchema.EntityKeys> = ActionHost<
    SaveRequest<TEntityName>,
    SaveResult,
    Outcome
>;

type SaveHostOptions<TEntityName extends keyof EntitySchema.EntityKeys> = {
    repository?: Repository<TEntityName>;
    context?: () => typeof Shopware.Context.api;
};

function createSaveHost<TEntityName extends keyof EntitySchema.EntityKeys>(
    hostId: string,
    { repository, context }: SaveHostOptions<TEntityName> = {},
): SaveHost<TEntityName> {
    return createActionHost<SaveRequest<TEntityName>, SaveResult, Outcome>(
        hostId,
        repository
            ? {
                  async step({ entity }) {
                      if (!repository.hasChanges(entity)) {
                          return { persisted: false };
                      }

                      await repository.save(entity, context?.() ?? Shopware.Context.api);

                      return { persisted: true };
                  },
              }
            : {},
    );
}

/**
 * Creates a save host. With a repository it brings a default step; a page whose save does more,
 * like the product detail page, passes its own step to `run()`.
 *
 * @private
 */
export const useSaveHost = defineHost('save', createSaveHost) as <TEntityName extends keyof EntitySchema.EntityKeys>(
    id: string,
    options?: SaveHostOptions<TEntityName>,
) => SaveHost<TEntityName> & { kind: string; id: string };
