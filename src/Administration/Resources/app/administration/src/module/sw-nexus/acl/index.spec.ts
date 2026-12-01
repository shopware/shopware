/**
 * @sw-package framework
 */
import PrivilegesService from 'src/app/service/privileges.service';

describe('module/sw-nexus/acl', () => {
    beforeAll(async () => {
        Shopware.Application.addServiceProvider('privileges', () => new PrivilegesService());

        await import('./index');
    });

    /** @characterization */
    it('should let the Nexus viewer use the Nexus app', () => {
        const privileges = Shopware.Service('privileges').getPrivilegesForAdminPrivilegeKeys(['sw-nexus.viewer']);

        expect(privileges).toEqual(expect.arrayContaining(['sw-nexus.viewer', 'app.ShopwareNexusIngestionService']));
    });

    /** @characterization */
    it('should let the Nexus editor open the Nexus wizards, including the viewer privileges', () => {
        const privileges = Shopware.Service('privileges').getPrivilegesForAdminPrivilegeKeys(['sw-nexus.editor']);

        expect(privileges).toEqual(
            expect.arrayContaining([
                'sw-nexus.editor',
                'sw-nexus.viewer',
                'app.ShopwareNexusIngestionService',
            ]),
        );
    });
});
