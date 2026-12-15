/**
 * @sw-package framework
 */
import { effectScope, onBeforeUnmount, onMounted, watch } from 'vue';
import { useRouter } from 'vue-router';
import type { RouteLocationRaw } from 'vue-router';
import type { EntityChangeNotification } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';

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

function translate(key: string, values: Record<string, string> = {}): string {
    return Shopware.Snippet.t(`global.entity-change.${key}`, values) as string;
}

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
    const scope = effectScope(true);
    let unsubscribe: (() => void) | null = null;
    let running = false;
    let queued: (() => Promise<unknown>) | null = null;

    /**
     * Runs one job at a time. A job that arrives meanwhile replaces the queued one.
     */
    async function schedule(job: () => Promise<unknown>): Promise<void> {
        if (!unsubscribe) {
            return;
        }

        queued = job;

        if (running) {
            return;
        }

        running = true;

        while (queued) {
            const next = queued;
            queued = null;

            try {
                // eslint-disable-next-line no-await-in-loop -- jobs must not run in parallel
                await next();
            } catch (error) {
                console.error('[Entity change] Could not refresh the detail page.', error);
            }
        }

        running = false;
    }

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
            entity: Shopware.Snippet.t(`global.entities.${options.entity}`, 1) as string,
        };
    }

    async function notifyChanged(extension: Extension): Promise<void> {
        const values = await notificationValues(extension);

        Shopware.Store.get('notification').createNotification({
            variant: 'info',
            title: translate('titleChanged', values),
            message: translate('messageChanged', values),
            autoClose: false,
            actions: [{ label: translate('buttonReload'), method: () => void schedule(options.reload) }],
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
        unsubscribe?.();
        unsubscribe = null;
        queued = null;
    }

    async function leaveDeletedRecord(extension: Extension): Promise<void> {
        stopListening();
        void router.push(options.listingRoute);
        const values = await notificationValues(extension);

        Shopware.Store.get('notification').createNotification({
            variant: 'info',
            title: translate('titleDeleted', values),
            message: translate('messageDeleted', values),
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

        void schedule(() => refresh(extension));
    }

    onMounted(() => {
        unsubscribe = Shopware.Service('entityChangeService').subscribe(options.entity, onEntityChange);
    });

    onBeforeUnmount(() => {
        stopListening();
        scope.stop();
    });
}
