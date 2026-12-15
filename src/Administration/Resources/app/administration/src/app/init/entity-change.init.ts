/**
 * @sw-package framework
 */
import { findExtensionByOrigin } from 'src/core/helper/extension.helper';

/**
 * Hands the entity changes that apps report through the Admin SDK to the entity change service.
 *
 * @private
 */
export default function initializeEntityChange(): void {
    Shopware.ExtensionAPI.handle('dataNotifyEntitiesChanged', ({ changes }, { _event_ }) => {
        const extension = findExtensionByOrigin(_event_.origin);

        if (!extension) {
            console.warn(`[Entity change] Ignored a message: no active app has the origin "${_event_.origin}".`);
            return;
        }

        Shopware.Service('entityChangeService').publish(changes, extension);
    });
}
