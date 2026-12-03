/**
 * @sw-package checkout
 */
import PrivilegesService from 'src/app/service/privileges.service';

describe('src/module/sw-order', () => {
    beforeAll(() => {
        // The module registers its ACL privileges on import, which needs the privileges service
        Shopware.Application.addServiceProvider('privileges', () => new PrivilegesService());

        jest.requireActual('./index');
    });

    /** @characterization */
    it('registers the test order filter', async () => {
        const testOrderFilter = await Shopware.Component.build('sw-order-test-order-filter');

        expect(testOrderFilter).toHaveProperty('emits', ['filter-update', 'filter-reset']);
    });
});
