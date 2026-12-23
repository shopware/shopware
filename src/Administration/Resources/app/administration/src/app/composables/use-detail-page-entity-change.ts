/**
 * @sw-package framework
 */
import { effectScope, getCurrentInstance, onBeforeUnmount, watch, type EffectScope } from 'vue';
import { useI18n } from 'vue-i18n';
import type { RouteLocationRaw } from 'vue-router';
import type { EntityChangeNotification } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';
import { findAppLabel } from 'src/app/helper/extension.helper';
import { useEntityChangeListener, useLatestWinsRunner } from 'src/app/helper/refetch-on-entity-change.helper';
import useNotification from './use-notification';

/** @private */
export interface UseDetailPageEntityChangeOptions {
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
    /**
     * Runs before the listing opens after an app deleted the record, e.g. to let a leave guard skip unsaved edits.
     *
     * @private
     */
    onDeleted?: () => void;
}

/** Whether the record no longer exists. A failed check counts as not gone. */
async function isRecordGone(entity: string, id: string): Promise<boolean> {
    const criteria = new Shopware.Data.Criteria(1, 1);
    criteria.setIds([id]);

    try {
        const repository = Shopware.Service('repositoryFactory').create(entity as keyof EntitySchema.EntityKeys);
        return (await repository.searchIds(criteria)).total === 0;
    } catch {
        return false;
    }
}

/** Resolves once `isActive` changes, at once when it is inactive already. The watcher runs in `scope`. */
function untilInactive(scope: EffectScope, isActive: () => boolean): Promise<void> {
    if (!isActive()) {
        return Promise.resolve();
    }

    return new Promise((resolve) => {
        scope.run(() => {
            const stop = watch(isActive, () => {
                stop();
                resolve();
            });
        });
    });
}

/** Closes the growls with the action `method`: the store does not return the ID of a growl. */
function closeGrowlsWithAction(method: () => void): void {
    const store = Shopware.Store.get('notification');
    Object.values(store.growlNotifications)
        .filter((growl) => growl.actions?.some((action) => action.method === method))
        .forEach((growl) => store.removeGrowlNotification(growl));
}

/**
 * Keeps a detail page up to date when an app reports changes to its record through `entityChangeService`.
 * Call it in `setup()` or `created()`: it listens while the page is mounted. Its `closeChangedNotification`
 * closes the page's open notification that offers to reload.
 *
 * @private
 */
export default function useDetailPageEntityChange(options: UseDetailPageEntityChangeOptions) {
    // The instance's router, not useRouter(): plugin tests mount detail pages with a mocked $router only.
    const instance = getCurrentInstance();
    const i18n = useI18n();
    const { createNotificationInfo } = useNotification();
    const scope = effectScope(true);
    // One job at a time, the latest one queued: a change refreshes, the notification's Reload action reloads.
    const requestJob = useLatestWinsRunner((job: () => Promise<unknown>) => job());

    const saveFinished = () => untilInactive(scope, options.isSaving);

    async function notificationTexts(extension: Extension, event: 'Changed' | 'Deleted') {
        const app = await findAppLabel(extension);
        const entity = i18n.t(`global.entities.${options.entity}`, 1);
        // Lower case for mid-sentence use, keeping acronyms like SEO URL.
        const entityInSentence = entity.replace(/\b[A-Z][a-z]+\b/g, (word) => word.toLowerCase());
        // A technical name means nothing to merchants: without the label, the copy names no app.
        const key = app === null ? `${event}ByAnApp` : event;
        const values = { app, entity, entityInSentence };

        return {
            title: i18n.t(`global.entity-change.title${key}`, values),
            message: i18n.t(`global.entity-change.message${key}`, values),
        };
    }

    // One function per page, so it finds the page's notification.
    let notifiedId: string;
    const reloadAction = () => {
        // The page may show another record by now, whose edits must stay.
        if (options.getId() === notifiedId) {
            requestJob(options.reload);
        }
    };
    const closeChangedNotification = () => closeGrowlsWithAction(reloadAction);

    async function notifyChanged(extension: Extension, id: string): Promise<void> {
        closeChangedNotification();
        notifiedId = id;
        createNotificationInfo({
            ...(await notificationTexts(extension, 'Changed')),
            autoClose: false,
            actions: [{ label: i18n.t('global.entity-change.buttonReload'), method: reloadAction }],
        });
    }

    async function refresh(extension: Extension, id: string): Promise<void> {
        await saveFinished();

        // The page may show another record after the wait, which the change is not about.
        if (options.getId() !== id) {
            return;
        }

        if (options.hasUnsavedChanges()) {
            await notifyChanged(extension, id);
            return;
        }

        await options.reload();
    }

    async function onRecordDeleted(extension: Extension, id: string): Promise<void> {
        // Any app with a privilege on the entity may report a delete: unsaved edits go only once the record is gone.
        if (options.hasUnsavedChanges() && !(await isRecordGone(options.entity, id))) {
            await notifyChanged(extension, id);
            return;
        }

        // Drops the deleted record's queued reload but keeps listening: the listing may render the same page.
        requestJob(() => Promise.resolve());
        options.onDeleted?.();
        void instance?.proxy?.$router.push(options.listingRoute);

        createNotificationInfo(await notificationTexts(extension, 'Deleted'));
    }

    function onEntityChange({ changes, extension }: EntityChangeNotification): void {
        const id = options.getId();
        const ownChanges = id ? changes.filter((change) => change.ids.includes(id)) : [];

        if (!id || ownChanges.length === 0) {
            return;
        }

        if (ownChanges.some((change) => change.operation === 'delete')) {
            void onRecordDeleted(extension, id);
            return;
        }

        requestJob(() => refresh(extension, id));
    }

    useEntityChangeListener(options.entity, onEntityChange);
    onBeforeUnmount(() => scope.stop());

    return { closeChangedNotification };
}
