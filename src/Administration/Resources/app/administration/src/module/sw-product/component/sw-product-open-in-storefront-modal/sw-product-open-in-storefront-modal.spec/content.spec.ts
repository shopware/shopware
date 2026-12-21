/**
 * @sw-package inventory
 */
import createWrapper, { salesChannel } from './create-wrapper';

describe('module/sw-product/component/sw-product-open-in-storefront-modal - content', () => {
    it('shows the product name as subtitle and keeps the product number out of title and description', async () => {
        const { wrapper } = await createWrapper({ product: { productNumber: 'SW10000' } });
        const modal = wrapper.findComponent({ name: 'mt-modal' });

        expect(modal.props('title')).toBe('sw-product.openInStorefrontModal.title');
        expect(modal.props('subtitle')).toBe('Shirt');
        expect(wrapper.find('.sw-product-open-in-storefront-modal__description').text()).toBe(
            'sw-product.openInStorefrontModal.description',
        );
    });

    it('shows the variation of a variant in the subtitle', async () => {
        const { wrapper } = await createWrapper({
            product: {
                variation: [
                    { group: 'Color', option: 'Blue' },
                    { group: 'Size', option: 'L' },
                ],
            },
        });

        expect(wrapper.findComponent({ name: 'mt-modal' }).props('subtitle')).toBe('Shirt (Color: Blue | Size: L)');
    });

    it('hints at maintenance mode without hiding the product link', async () => {
        const { wrapper } = await createWrapper({ salesChannels: [salesChannel({ maintenance: true })] });

        const banner = wrapper.find('.sw-product-open-in-storefront-modal__maintenance');
        expect(banner.classes()).toContain('mt-banner--info');
        expect(banner.text()).toBe('sw-product.openInStorefrontModal.maintenanceHint');
        expect(wrapper.find('a.sw-product-open-in-storefront-modal__domain').exists()).toBe(true);
    });

    it.each([true, false])(
        'warns that the Storefront shows the saved state only when there are unsaved changes (%s)',
        async (hasUnsavedChanges) => {
            const { wrapper } = await createWrapper({ hasUnsavedChanges });

            expect(wrapper.find('.sw-product-open-in-storefront-modal__unsaved-changes').exists()).toBe(hasUnsavedChanges);
        },
    );

    it('emits modal-close when the modal root closes', async () => {
        const { wrapper } = await createWrapper();

        expect(wrapper.find('.sw-product-open-in-storefront-modal__footer .mt-modal-close').text()).toBe(
            'global.default.close',
        );

        await wrapper.find('.mt-modal-root__dismiss').trigger('click');

        expect(wrapper.emitted('modal-close')).toHaveLength(1);
    });
});
