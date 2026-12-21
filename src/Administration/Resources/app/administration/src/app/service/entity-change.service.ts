/**
 * @sw-package framework
 */
import type { EntityChange } from '@shopware-ag/meteor-admin-sdk/es/data';
import type { Extension } from 'src/app/store/extensions.store';

/**
 * @private
 */
export type { EntityChange };

/**
 * The IDs that the changes report as deleted.
 *
 * @private
 */
export function deletedIds(changes: EntityChange[]): string[] {
    return changes.filter(({ operation }) => operation === 'delete').flatMap(({ ids }) => ids);
}

/**
 * The changes to one entity that one app reported in one message.
 *
 * @private
 */
export type EntityChangeNotification = {
    changes: EntityChange[];
    extension: Extension;
};

/**
 * @private
 */
export type EntityChangeListener = (notification: EntityChangeNotification) => void;

/**
 * Hands the entity changes that apps report to the views that show these entities.
 * It does not wait for the views to refetch, and a view that throws does not keep the others from refetching.
 *
 * @private
 */
export default class EntityChangeService {
    readonly #listeners = new Map<string, Set<EntityChangeListener>>();

    /** Returns the function that unsubscribes the listener again. */
    subscribe(entity: string, listener: EntityChangeListener): () => void {
        const listeners = this.#listeners.get(entity) ?? new Set<EntityChangeListener>();
        listeners.add(listener);
        this.#listeners.set(entity, listeners);

        return () => listeners.delete(listener);
    }

    publish(changes: EntityChange[], extension: Extension): void {
        this.#listeners.forEach((listeners, entity) => {
            const entityChanges = changes.filter((change) => change.entity === entity);

            if (entityChanges.length === 0) {
                return;
            }

            [...listeners].forEach((listener) => {
                try {
                    listener({ changes: entityChanges, extension });
                } catch (error) {
                    console.error(`[Entity change] A subscriber to "${entity}" failed.`, error);
                }
            });
        });
    }
}
