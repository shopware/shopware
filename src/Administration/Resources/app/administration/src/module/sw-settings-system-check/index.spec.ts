/**
 * @sw-package framework
 */
import './index';

jest.mock('./acl', () => ({}));

describe('src/module/sw-settings-system-check', () => {
    it('should protect the page and its settings tile with the system checks permission', () => {
        const module = Shopware.Module.getModuleRegistry().get('sw-settings-system-check');

        expect(module?.routes.get('sw.settings.system.check.index')?.meta).toEqual(
            expect.objectContaining({ privilege: 'system.system_check' }),
        );
        expect(module?.manifest.settingsItem).toEqual([expect.objectContaining({ privilege: 'system.system_check' })]);
    });
});
