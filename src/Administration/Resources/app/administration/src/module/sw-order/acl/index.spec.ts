/**
 * @sw-package checkout
 */
import PrivilegesService from 'src/app/service/privileges.service';

describe('src/module/sw-order/acl', () => {
    beforeAll(() => {
        Shopware.Application.addServiceProvider('privileges', () => new PrivilegesService());

        // The ACL file is a script that registers its privileges when it runs, so there is no module to import
        jest.requireActual('./index');
    });

    /**
     * Creating test orders needs a dedicated permission,
     * which grants the privilege the backend checks for test orders and test sessions.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('should grant only the test order privilege with the test order permission', () => {
        const privileges = Shopware.Service('privileges').getPrivilegesForAdminPrivilegeKeys([
            'orders.create_test_orders',
        ]);

        expect(privileges).toEqual([
            'order:create:test',
            'orders.create_test_orders',
        ]);
    });
});
