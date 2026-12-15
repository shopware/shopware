/**
 * @sw-package framework
 */
import type { Extension } from 'src/app/store/extensions.store';

/**
 * @private
 */
export type EntityChange = {
    entity: string;
    ids: string[];
    operation: 'upsert' | 'delete';
};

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
 * It does not wait for the views to refetch.
 *
 * @private
 */
export default class EntityChangeService {
    readonly #listeners = new Map<string, Set<EntityChangeListener>>();

    subscribe(entity: string, listener: EntityChangeListener): () => void {
        const listeners = this.#listeners.get(entity) ?? new Set<EntityChangeListener>();
        listeners.add(listener);
        this.#listeners.set(entity, listeners);

        return () => this.unsubscribe(entity, listener);
    }

    unsubscribe(entity: string, listener: EntityChangeListener): void {
        this.#listeners.get(entity)?.delete(listener);
    }

    publish(changes: EntityChange[], extension: Extension): void {
        this.#listeners.forEach((listeners, entity) => {
            const entityChanges = changes.filter((change) => change.entity === entity);

            if (entityChanges.length === 0) {
                return;
            }

            [...listeners].forEach((listener) => listener({ changes: entityChanges, extension }));
        });
    }
}
