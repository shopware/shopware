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
 * The active extension whose base URL has exactly the given origin. Unlike a prefix match,
 * `https://app.example` does not match an extension at `https://app.example.com`.
 *
 * @private
 */
export function findExtensionByOrigin(origin: string): Extension | undefined {
    return Object.values(Shopware.Store.get('extensions').extensionsState).find((extension) => {
        return extension.active !== false && originOf(extension.baseUrl) === origin;
    });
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

function originOf(url: string): string | null {
    try {
        return new URL(url).origin;
    } catch {
        return null;
    }
}
