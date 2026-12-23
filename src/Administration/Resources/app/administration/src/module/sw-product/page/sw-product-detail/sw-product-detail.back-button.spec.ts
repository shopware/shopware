/**
 * @sw-package inventory
 */
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import { routerKey } from 'vue-router';

const swPageStub = {
    name: 'sw-page',
    props: ['backRoute', 'backLabel'],
    template: '<div><slot name="content"></slot></div>',
};

async function createWrapper({ parentId = 'parent-id' as string | null } = {}) {
    const wrapper = shallowMount(await wrapTestComponent('sw-product-detail', { sync: true }), {
        props: { productId: 'variant-id' },
        global: {
            stubs: {
                'sw-page': swPageStub,
                'sw-card-view': { template: '<div><slot></slot></div>' },
                'router-view': true,
                'mt-tabs': true,
            },
            mocks: { $route: { name: 'sw.product.detail.base', params: { id: 'variant-id' } } },
            provide: {
                [routerKey]: { push: jest.fn() },
                repositoryFactory: { create: () => ({}) },
                mediaService: {},
                numberRangeService: {},
                seoUrlService: {},
                systemConfigApiService: {},
                customFieldDataProviderService: {},
                entityValidationService: {},
            },
        },
    });

    Object.assign(Shopware.Store.get('swProductDetail'), {
        product: { id: 'variant-id', parentId, translated: { name: 'Variant' } },
    });
    await flushPromises();

    return wrapper;
}

function backButton(wrapper: VueWrapper) {
    const page = wrapper.findComponent(swPageStub);

    return { route: page.props('backRoute') as unknown, label: page.props('backLabel') as unknown };
}

describe('module/sw-product/page/sw-product-detail back button', () => {
    let wrapper: VueWrapper;

    beforeAll(() => {
        Shopware.Component.override('sw-product-detail', {
            methods: { createdComponent() {} },
        });
    });

    beforeEach(() => {
        Shopware.Store.get('swProductDetail').$reset();
    });

    afterEach(() => {
        wrapper?.unmount();
    });

    it('leads a variant back to the variant overview of its main product', async () => {
        wrapper = await createWrapper();

        expect(backButton(wrapper)).toEqual({
            route: { name: 'sw.product.detail.variants', params: { id: 'parent-id' } },
            label: 'sw-product.general.backToMainProduct',
        });
    });

    /**
     * The advanced mode switch is gone, so a stored advanced mode setting that is off must not change the back button.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     * @deprecated tag:v6.8.0 - Test will be removed together with the `advancedModeSetting` store state.
     */
    it.deprecated('v6.8.0.0')(
        'leads a variant back to the variant overview although the stored advanced mode is off',
        async () => {
            wrapper = await createWrapper();
            Shopware.Store.get('swProductDetail').advancedModeSetting = { value: { advancedMode: { enabled: false } } };
            await flushPromises();

            expect(backButton(wrapper)).toEqual({
                route: { name: 'sw.product.detail.variants', params: { id: 'parent-id' } },
                label: 'sw-product.general.backToMainProduct',
            });
        },
    );

    it('keeps the default back button for a main product', async () => {
        wrapper = await createWrapper({ parentId: null });

        expect(backButton(wrapper)).toEqual({ route: null, label: '' });
    });

    describe('core use of the deprecated advanced mode members', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-detail');
            Shopware.Component.override('sw-product-detail', {
                methods: { createdComponent() {} },
            });
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `advanceModeEnabled`.
         */
        it.deprecated('v6.8.0.0')(
            'leads a variant back to the main product when an override of `advanceModeEnabled` says so',
            async () => {
                Shopware.Feature.silence('V6_8_0_0', () => {
                    Shopware.Component.override('sw-product-detail', {
                        computed: {
                            advanceModeEnabled() {
                                return false;
                            },
                        },
                    });
                });

                wrapper = await createWrapper();

                expect(backButton(wrapper).route).toEqual({
                    name: 'sw.product.detail.base',
                    params: { id: 'parent-id' },
                });
            },
        );
    });
});
