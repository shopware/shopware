/**
 * @sw-package framework
 */
import type { Extension } from 'src/app/store/extensions.store';
import { extensionHasAnyPrivilege, findExtensionByOrigin } from './extension.helper';

const APP_ORIGIN = 'https://app.example';

function registerApp(app: Partial<Extension>): void {
    Shopware.Store.get('extensions').addExtension({
        name: 'Copilot',
        baseUrl: `${APP_ORIGIN}/admin`,
        permissions: {},
        type: 'app',
        ...app,
    });
}

function appWith(permissions: Extension['permissions']): Extension {
    return { name: 'Copilot', baseUrl: APP_ORIGIN, permissions, type: 'app' };
}

describe('src/app/helper/extension.helper', () => {
    beforeEach(() => {
        Shopware.Store.get('extensions').extensionsState = {};
    });

    /** @characterization */
    it('should find the extension whose base url has exactly the origin, among extensions without a valid one', () => {
        registerApp({ name: 'PluginWithoutUrl', baseUrl: '' });
        registerApp({ name: 'Copilot' });

        expect(findExtensionByOrigin(APP_ORIGIN)?.name).toBe('Copilot');
    });

    /** @characterization */
    it.each([
        ['only shares a prefix with its base url', [{ baseUrl: `${APP_ORIGIN}.com/admin` }]],
        ['belongs to an inactive app', [{ active: false }]],
        ['several active apps share', [{}, { name: 'Other' }]],
    ])('should not find an extension by an origin that %s', (_, apps) => {
        apps.forEach((app) => registerApp(app));

        expect(findExtensionByOrigin(APP_ORIGIN)).toBeUndefined();
    });

    /** @characterization */
    it.each([
        { create: ['product'] },
        { read: ['product'] },
        { update: ['product'] },
        { delete: ['product'] },
        { read: ['*'] },
    ])('should count %j as a privilege on product', (permissions) => {
        expect(extensionHasAnyPrivilege(appWith(permissions), 'product')).toBe(true);
    });

    /** @characterization */
    it('should not count additional privileges or privileges on other entities', () => {
        expect(extensionHasAnyPrivilege(appWith({ read: ['category'], additional: ['product'] }), 'product')).toBe(false);
    });
});
