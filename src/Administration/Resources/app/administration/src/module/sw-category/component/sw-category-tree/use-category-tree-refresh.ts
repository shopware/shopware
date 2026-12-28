/**
 * @sw-package discovery
 */
import { watch } from 'vue';
import type { EntityChange } from 'src/app/service/entity-change.service';
import { useEntityChangeListener, useLatestWinsRunner } from 'src/app/helper/refetch-on-entity-change.helper';

type SavedCategory = {
    id: string;
    navigationSalesChannels: Array<{ navigationCategoryId: string | null }>;
    footerSalesChannels: Array<{ footerCategoryId: string | null }>;
    serviceSalesChannels: Array<{ serviceCategoryId: string | null }>;
};

type Ids = Array<string | null>;

type CategoryTree = {
    readonly category: SavedCategory | null;
    applyCategoryChanges(changes: EntityChange[]): Promise<void>;
    reloadCategories(ids: Ids, formerEntryPointIds: Ids): Promise<void>;
};

/**
 * Refreshes the category tree in place after the selected category is saved and when apps report category changes.
 * One refresh runs at a time; what is requested meanwhile is applied together in one more refresh.
 * Call it in `created()`. Returns the function that requests a reload of other saved categories in that order;
 * it resolves once they are reloaded.
 *
 * @private
 */
export default function useCategoryTreeRefresh(tree: CategoryTree): (ids: Ids) => Promise<void> {
    const reportedChanges: EntityChange[] = [];
    const reloads: Array<{ ids: Ids; formerEntryPointIds: Ids; done: () => void }> = [];

    const requestRefresh = useLatestWinsRunner(async () => {
        const changes = reportedChanges.splice(0);
        const requested = reloads.splice(0);

        try {
            if (changes.length > 0) {
                await tree.applyCategoryChanges(changes);
            }
        } finally {
            // The saved categories are reloaded also when the reported changes fail to apply.
            if (requested.length > 0) {
                await tree
                    .reloadCategories(
                        requested.flatMap(({ ids }) => ids),
                        requested.flatMap(({ formerEntryPointIds }) => formerEntryPointIds),
                    )
                    .finally(() => requested.forEach(({ done }) => done()));
            }
        }
    });

    function requestReload(ids: Ids, formerEntryPointIds: Ids = []): Promise<void> {
        return new Promise((done) => {
            reloads.push({ ids, formerEntryPointIds, done });
            requestRefresh();
        });
    }

    useEntityChangeListener('category', ({ changes }) => {
        reportedChanges.push(...changes);
        requestRefresh();
    });

    // Reload after save: the saved category and the categories whose entry points it took over.
    watch(
        () => tree.category,
        (category, previous) => {
            if (!previous || category?.id !== previous.id) {
                return;
            }

            void requestReload(
                [previous.id],
                [
                    ...previous.navigationSalesChannels.map((salesChannel) => salesChannel.navigationCategoryId),
                    ...previous.footerSalesChannels.map((salesChannel) => salesChannel.footerCategoryId),
                    ...previous.serviceSalesChannels.map((salesChannel) => salesChannel.serviceCategoryId),
                ],
            );
        },
    );

    return requestReload;
}
