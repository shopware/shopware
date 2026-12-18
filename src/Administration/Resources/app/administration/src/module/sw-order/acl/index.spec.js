/**
 * @sw-package checkout
 */

const originalShopwareService = Shopware.Service;

describe('src/module/sw-order/acl/index.js', () => {
    let privilegeMappingEntries;

    beforeAll(() => {
        const privilegesService = {
            addPrivilegeMappingEntry: (entry) => {
                privilegeMappingEntries.push(entry);

                return privilegesService;
            },
        };

        Shopware.Service = () => privilegesService;
    });

    beforeEach(async () => {
        privilegeMappingEntries = [];
        jest.resetModules();

        await import('./index');
    });

    afterAll(() => {
        Shopware.Service = originalShopwareService;
    });

    it('should let the order editor role depend on the document viewer role to create documents', () => {
        const orderEntry = privilegeMappingEntries.find((entry) => entry.key === 'order');

        expect(orderEntry.roles.editor.privileges).toContain('document:create');
        expect(orderEntry.roles.editor.dependencies).toEqual([
            'order.viewer',
            'document.viewer',
        ]);
    });
});
