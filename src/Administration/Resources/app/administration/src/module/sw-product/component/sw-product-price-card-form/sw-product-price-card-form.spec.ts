/**
 * @sw-package inventory
 */
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';

const parentProduct = {
    id: 'parentId',
    price: [{ currencyId: '1', gross: 100, net: 84, linked: true }],
    purchasePrices: [{ currencyId: '1', gross: 50, net: 42, linked: true }],
};

function setAdvancedMode(enabled: boolean) {
    const store = Shopware.Store.get('swProductDetail');

    store.advancedModeSetting = {
        value: { settings: [], advancedMode: { enabled } },
    } as unknown as typeof store.advancedModeSetting;
}

async function createWrapper(product: Record<string, unknown> = {}) {
    const store = Shopware.Store.get('swProductDetail');
    store.$reset();
    store.product = { id: 'productId', taxId: 'taxId', price: null, purchasePrices: null, ...product } as never;
    store.parentProduct = structuredClone(parentProduct) as never;
    store.currencies = [{ id: '1', isSystemDefault: true }] as never;
    setAdvancedMode(true);

    return mount(await wrapTestComponent('sw-product-price-card-form', { sync: true }), {
        global: {
            mocks: {
                $t: (key: string, values?: { link?: string }) => (values?.link ? `${key} ${values.link}` : key),
                $te: () => false,
                $router: {
                    resolve: () => ({ href: '#/sw/settings/tax/index' }),
                },
            },
            stubs: {
                'sw-container': { template: '<div><slot /></div>' },
                'sw-inherit-wrapper': await wrapTestComponent('sw-inherit-wrapper', { sync: true }),
                'sw-inheritance-switch': {
                    props: ['isInherited'],
                    template: `<button
                        :class="isInherited ? 'is--inherited' : 'is--not-inherited'"
                        @click="$emit(isInherited ? 'inheritance-remove' : 'inheritance-restore')"
                    />`,
                },
                'sw-list-price-field': await wrapTestComponent('sw-list-price-field', { sync: true }),
                'sw-purchase-price-field': await wrapTestComponent('sw-purchase-price-field', { sync: true }),
                'sw-price-field': true,
                'sw-help-text': true,
                'sw-maintain-currencies-modal': {
                    name: 'sw-maintain-currencies-modal',
                    props: ['prices', 'disabled'],
                    template: '<button @click="$emit(\'modal-close\', prices)" />',
                },
                'mt-select': {
                    name: 'mt-select',
                    props: ['options'],
                    template: '<div />',
                },
            },
        },
    });
}

describe('module/sw-product/component/sw-product-price-card-form', () => {
    const product = () => Shopware.Store.get('swProductDetail').product;

    afterEach(() => {
        Shopware.Store.get('session').currentLocale = 'en-GB';
    });

    it('should show each tax rate as a localized percentage with up to three decimals', async () => {
        Shopware.Store.get('session').currentLocale = 'de-DE';
        const wrapper = await createWrapper();
        Shopware.Store.get('swProductDetail').taxes = [
            { id: 'standard', name: 'Standard rate', taxRate: 19 },
            { id: 'custom', name: 'Custom rate', taxRate: 7.12345 },
        ] as never;
        await nextTick();

        expect(wrapper.getComponent({ name: 'mt-select' }).props('options')).toEqual([
            { id: 'standard', value: 'standard', label: 'Standard rate (19 %)' },
            { id: 'custom', value: 'custom', label: 'Custom rate (7,123 %)' },
        ]);
    });

    it('should link the tax rate help text to the tax settings', async () => {
        const wrapper = await createWrapper();

        const helpText = wrapper.get('.sw-product-price-card-form__tax-rate .sw-inherit-wrapper__help-text');

        expect(helpText.attributes('text')).toContain('<a href="#/sw/settings/tax/index">');
    });

    it('should toggle the display price inheritance without changing the purchase prices', async () => {
        const purchasePrices = [{ currencyId: '1', gross: 60, net: 50, linked: true }];
        const wrapper = await createWrapper({ purchasePrices: structuredClone(purchasePrices) });
        const section = wrapper.get('.sw-product-price-card-form__display-prices');

        await section.get('.is--inherited').trigger('click');
        expect(product().price).toEqual(parentProduct.price);
        expect(product().purchasePrices).toEqual(purchasePrices);

        await section.get('.is--not-inherited').trigger('click');
        expect(product().price).toBeNull();
        expect(product().purchasePrices).toEqual(purchasePrices);
    });

    it('should toggle the purchase price inheritance without changing the display prices', async () => {
        const price = [{ currencyId: '1', gross: 120, net: 100, linked: true }];
        const wrapper = await createWrapper({ price: structuredClone(price) });
        const section = wrapper.get('.sw-product-price-card-form__purchase-prices');

        await section.get('.is--inherited').trigger('click');
        expect(product().purchasePrices).toEqual(parentProduct.purchasePrices);
        expect(product().price).toEqual(price);

        await section.get('.is--not-inherited').trigger('click');
        expect(product().purchasePrices).toBeNull();
        expect(product().price).toEqual(price);
    });

    it('should start a zero purchase price when the parent has none', async () => {
        const wrapper = await createWrapper();
        Shopware.Store.get('swProductDetail').parentProduct.purchasePrices = null;
        await nextTick();

        await wrapper.get('.sw-product-price-card-form__purchase-prices .is--inherited').trigger('click');

        expect(product().purchasePrices).toEqual([
            { currencyId: '1', gross: 0, net: 0, linked: true },
        ]);
    });

    it('should show the inherited currency prices read-only', async () => {
        const wrapper = await createWrapper();

        await wrapper.get('.sw-product-price-card-form__currency-link').trigger('click');
        const modal = wrapper.getComponent({ name: 'sw-maintain-currencies-modal' });

        expect(modal.props('prices')).toEqual(parentProduct.price);
        expect(modal.props('disabled')).toBe(true);

        await modal.trigger('click');
        expect(product().price).toBeNull();
    });

    /**
     * The advanced mode switch is gone, so a stored advanced mode setting that is off must not hide anything.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     * @deprecated tag:v6.8.0 - Test will be removed together with the `advancedModeSetting` store state.
     */
    it.deprecated('v6.8.0.0')(
        'shows the purchase prices and list prices although the stored advanced mode setting is off',
        async () => {
            const wrapper = await createWrapper();

            setAdvancedMode(false);
            await nextTick();

            expect(wrapper.find('.sw-product-price-card-form__purchase-prices').exists()).toBe(true);
            expect(wrapper.find('.sw-list-price-field__list-price sw-price-field-stub').exists()).toBe(true);
        },
    );
});
