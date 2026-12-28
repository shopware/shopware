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

    describe('after the SEO URL card was shown', () => {
        beforeAll(async () => {
            await import('src/module/sw-settings-seo/component/sw-seo-url/store');
        });

        /** @characterization */
        it('should ask before switching the language when the merchant edited an SEO URL of the product', async () => {
            const { wrapper } = await openProductDetail({
                stubs: {
                    'sw-page': { template: '<div><slot name="language-switch" /></div>' },
                    'sw-language-switch': await wrapTestComponent('sw-language-switch', { sync: true }),
                },
            });
            const seoUrl = { foreignKey: 'product-id', seoPathInfo: 'my-shirt' };
            Shopware.Store.get('swSeoUrl').seoUrlCollection = [seoUrl] as unknown as EntityCollection<'seo_url'>;

            Shopware.Utils.EventBus.emit('on-change-language-clicked', 'language-id');
            await flushPromises();

            expect(wrapper.get('.sw-language-switch').text()).toContain('sw-language-switch.messageModalUnsavedChanges');
        });
    });
});
