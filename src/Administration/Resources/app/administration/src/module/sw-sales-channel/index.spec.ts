/**
 * @sw-package checkout
 */
import PrivilegesService from 'src/app/service/privileges.service';

describe('src/module/sw-sales-channel', () => {
    beforeAll(() => {
        // The module registers its ACL privileges on import, which needs the privileges service
        Shopware.Application.addServiceProvider('privileges', () => new PrivilegesService());

        jest.requireActual('./index');
    });

    /** @characterization */
    it('registers the test mode card and modal', async () => {
        const testModeCard = await Shopware.Component.build('sw-sales-channel-detail-test-mode');
        const testModeModal = await Shopware.Component.build('sw-sales-channel-test-mode-modal');

        expect(testModeCard).toHaveProperty('props.salesChannel.required', true);
        expect(testModeModal).toHaveProperty('inject', ['testSessionApiService']);
    });
});
