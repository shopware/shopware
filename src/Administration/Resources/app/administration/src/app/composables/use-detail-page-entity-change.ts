/**
 * @sw-package framework
 */
import { effectScope, onBeforeUnmount, onMounted, watch } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import type { EntityChangeNotification } from 'src/app/service/entity-change.service';

type DetailPageEntityChangeOptions = {
    /** The DAL entity the page shows, e.g. `product`. */
    entity: string;
    /** The ID of the record the page shows, or nothing while it has no record. */
    getId: () => string | null | undefined;
    /** Refetches the record with the page's normal loader. */
    reload: () => Promise<unknown>;
    /** Whether the merchant has edits that are not saved yet. */
    hasUnsavedChanges: () => boolean;
    /** Whether a save of the record is running. Must be reactive. */
    isSaving: () => boolean;
    /** The module's listing, opened when an app deleted the record. */
    listingRoute: RouteLocationRaw;
};

/**
 * Keeps a detail page up to date when an app reports changes to its record through `entityChangeService`.
 * Call it in `setup()` or `created()`: it listens while the page is mounted.
 *
 * @private
 */
export default function useDetailPageEntityChange(options: DetailPageEntityChangeOptions): void {
    const scope = effectScope(true);
    let unsubscribe: (() => void) | null = null;

    function saveFinished(): Promise<void> {
        if (!options.isSaving()) {
            return Promise.resolve();
        }

        return new Promise((resolve) => {
            scope.run(() => {
                const stop = watch(options.isSaving, () => {
                    stop();
                    resolve();
                });
            });
        });
    }

    async function refresh(): Promise<void> {
        await saveFinished();
        await options.reload();
    }

    function onEntityChange({ changes }: EntityChangeNotification): void {
        const id = options.getId();

        if (!changes.some((change) => id && change.ids.includes(id))) {
            return;
        }

        void refresh();
    }

    onMounted(() => {
        unsubscribe = Shopware.Service('entityChangeService').subscribe(options.entity, onEntityChange);
    });

    onBeforeUnmount(() => {
        unsubscribe?.();
        scope.stop();
    });
}
