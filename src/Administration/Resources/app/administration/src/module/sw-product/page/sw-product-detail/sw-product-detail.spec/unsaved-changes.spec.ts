/**
 * @sw-package inventory
 */
import { openProductDetail, productChange, productDetailStore, publish, serverProduct } from './fixtures';

describe('module/sw-product/page/sw-product-detail unsaved changes', () => {
    beforeAll(() => {
        // The product is opened by the test, so only changes load it.
        Shopware.Component.override('sw-product-detail', { methods: { createdComponent() {} } });
    });

    beforeEach(() => productDetailStore().$reset());

    describe('before the SEO URL card was shown', () => {
        // The SEO URL card registers the store of its edits when it loads.
        beforeAll(() => Shopware.Store.unregister('swSeoUrl'));

        /** @characterization */
        it('should show the product as the server has it after an app changed it', async () => {
            await openProductDetail();
            serverProduct('Shirt by Copilot');

            await publish(productChange);

            expect(productDetailStore().product.name).toBe('Shirt by Copilot');
        });
    });
});
