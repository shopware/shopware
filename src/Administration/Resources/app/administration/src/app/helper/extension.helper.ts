/**
 * @sw-package framework
 */
import type { Extension } from 'src/app/store/extensions.store';

const ENTITY_PRIVILEGES = [
    'create',
    'read',
    'update',
    'delete',
] as const;

/**
 * Whether the message origin is exactly the origin of the app's base URL. Unlike a prefix match,
 * `https://app.example` is not the origin of an app at `https://app.example.com`.
 *
 * @private
 */
export function isOriginOf(baseUrl: string, origin: string): boolean {
    try {
        return new URL(baseUrl).origin === origin;
    } catch {
        return false;
    }
}

/**
 * The only active extension whose base URL has exactly the given origin. None when several share
 * the origin: a message from it does not tell which of them sent it.
 *
 * @private
 */
export function findExtensionByOrigin(origin: string): Extension | undefined {
    const extensions = Object.values(Shopware.Store.get('extensions').extensionsState).filter((extension) => {
        return extension.active !== false && isOriginOf(extension.baseUrl, origin);
    });

    return extensions.length === 1 ? extensions[0] : undefined;
}

/**
 * Whether the extension holds any privilege on the entity: create, read, update or delete, or `*`.
 *
 * @private
 */
export function extensionHasAnyPrivilege(extension: Extension, entity: string): boolean {
    return ENTITY_PRIVILEGES.some((privilege) => {
        return extension.permissions[privilege]?.some((granted) => granted === entity || granted === '*');
    });
}
