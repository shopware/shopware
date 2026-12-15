/**
 * @sw-package framework
 */
import type { Extension } from 'src/app/store/extensions.store';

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

function originOf(url: string): string | null {
    try {
        return new URL(url).origin;
    } catch {
        return null;
    }
}
