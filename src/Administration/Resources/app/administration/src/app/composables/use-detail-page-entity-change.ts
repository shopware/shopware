/**
 * @sw-package framework
 */
import { effectScope, onBeforeUnmount, onMounted, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import type { RouteLocationRaw } from 'vue-router';
import type { EntityChangeNotification } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';
import { createRefetchQueue } from 'src/app/helper/refetch-on-entity-change.helper';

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
 * The label of the app in the user's language. Falls back to the technical name, which is also used for plugins.
 */
async function appLabel(extension: Extension): Promise<string> {
    if (!Shopware.Service('acl').can('app:read')) {
        return extension.name;
    }

    const criteria = new Shopware.Data.Criteria(1, 1);
    criteria.addFilter(Shopware.Data.Criteria.equals('name', extension.name));

    try {
        const apps = await Shopware.Service('repositoryFactory').create('app').search(criteria);

        return apps.first()?.translated?.label ?? extension.name;
    } catch {
        return extension.name;
    }
}

/**
 * Keeps a detail page up to date when an app reports changes to its record through `entityChangeService`.
 * Call it in `setup()` or `created()`: it listens while the page is mounted.
 *
 * @private
 */
export default function useDetailPageEntityChange(options: DetailPageEntityChangeOptions): void {
    const router = useRouter();
    const i18n = useI18n();
    const scope = effectScope(true);
    const runJob = (job: () => Promise<unknown>) => job();
    // One job at a time, the latest one queued: a change refreshes, the notification's Reload action reloads.
    let queue = createRefetchQueue(runJob);
    // Set on mount, before any change can arrive.
    let unsubscribe: () => void;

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

    async function notificationValues(extension: Extension): Promise<Record<string, string>> {
        return {
            app: await appLabel(extension),
            entity: i18n.t(`global.entities.${options.entity}`, 1),
        };
    }

    async function notifyChanged(extension: Extension): Promise<void> {
        const values = await notificationValues(extension);

        Shopware.Store.get('notification').createNotification({
            variant: 'info',
            title: i18n.t('global.entity-change.titleChanged', values),
            message: i18n.t('global.entity-change.messageChanged', values),
            autoClose: false,
            actions: [{ label: i18n.t('global.entity-change.buttonReload'), method: () => queue.request(options.reload) }],
        });
    }

    async function refresh(extension: Extension): Promise<void> {
        await saveFinished();

        if (options.hasUnsavedChanges()) {
            await notifyChanged(extension);
            return;
        }

        await options.reload();
    }

    function stopListening(): void {
        queue.stop();
        unsubscribe();
    }

    async function leaveDeletedRecord(extension: Extension): Promise<void> {
        // Drops the deleted record's queued reload but keeps listening: the listing may render the same page.
        queue.stop();
        queue = createRefetchQueue(runJob);
        void router.push(options.listingRoute);
        const values = await notificationValues(extension);

        Shopware.Store.get('notification').createNotification({
            variant: 'info',
            title: i18n.t('global.entity-change.titleDeleted', values),
            message: i18n.t('global.entity-change.messageDeleted', values),
        });
    }

    function onEntityChange({ changes, extension }: EntityChangeNotification): void {
        const id = options.getId();
        const ownChanges = id ? changes.filter((change) => change.ids.includes(id)) : [];

        if (ownChanges.length === 0) {
            return;
        }

        if (ownChanges.some((change) => change.operation === 'delete')) {
            void leaveDeletedRecord(extension);
            return;
        }

        queue.request(() => refresh(extension));
    }

    onMounted(() => {
        unsubscribe = Shopware.Service('entityChangeService').subscribe(options.entity, onEntityChange);
    });

    onBeforeUnmount(() => {
        stopListening();
        scope.stop();
    });
}
