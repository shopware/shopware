/**
 * @sw-package framework
 */
import type { EntityChange } from 'src/app/service/entity-change.service';
import { extensionHasAnyPrivilege, findExtensionByOrigin } from 'src/app/helper/extension.helper';

/**
 * Hands the entity changes that apps report through the Admin SDK to the entity change service.
 * Apps can only make the Administration refetch entities they hold a privilege on.
 *
 * @private
 */
export default function initializeEntityChange(): void {
    Shopware.ExtensionAPI.handle('dataNotifyEntitiesChanged', ({ changes }, { _event_ }) => {
        const extension = findExtensionByOrigin(_event_.origin);

        if (!extension) {
            console.warn(`[Entity change] Ignored a message: no single active app has the origin "${_event_.origin}".`);
            return;
        }

        if (!Array.isArray(changes)) {
            console.warn(`[Entity change] Ignored a malformed message from "${extension.name}".`, changes);
            return;
        }

        const acceptedChanges = (changes as unknown[]).filter((change): change is EntityChange => {
            if (!isEntityChange(change)) {
                console.warn(`[Entity change] Dropped an invalid change from "${extension.name}".`, change);
                return false;
            }

            if (!extensionHasAnyPrivilege(extension, change.entity)) {
                console.warn(
                    `[Entity change] Dropped a change from "${extension.name}": no privilege on "${change.entity}".`,
                    change,
                );
                return false;
            }

            return true;
        });

        Shopware.Service('entityChangeService').publish(acceptedChanges, extension);
    });
}

function isEntityChange(change: unknown): change is EntityChange {
    const { entity, ids, operation } = (change ?? {}) as Record<string, unknown>;

    return (
        typeof entity === 'string' &&
        Shopware.EntityDefinition.has(entity) &&
        Array.isArray(ids) &&
        ids.every((id) => typeof id === 'string') &&
        (operation === 'upsert' || operation === 'delete')
    );
}
