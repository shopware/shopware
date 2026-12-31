/**
 * @sw-package inventory
 */
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import { routerKey } from 'vue-router';
import { deprecations } from 'test/_helper_/deprecations';

const openInStorefrontModalStub = {
    name: 'sw-product-open-in-storefront-modal',
    props: ['hasUnsavedChanges'],
    template: '<div class="sw-product-open-in-storefront-modal-stub"></div>',
};

function visibility(salesChannelId: string, typeId: string = Shopware.Defaults.storefrontSalesChannelTypeId) {
    return { salesChannel: { id: salesChannelId, typeId } };
}

async function createWrapper({
    productId = 'product-a' as string | null,
    hasChanges = false,
    visibilities = [visibility('sales-channel-id')] as ReturnType<typeof visibility>[],
    draftVisibilities = null as ReturnType<typeof visibility>[] | null,
    parentVisibilities = [] as ReturnType<typeof visibility>[],
} = {}) {
    const component = await wrapTestComponent('sw-product-detail', { sync: true });
    const product = {
        id: productId,
        visibilities: draftVisibilities ?? visibilities,
        getOrigin: () => ({ id: productId, visibilities }),
    };
    const repository = { hasChanges: jest.fn().mockReturnValue(hasChanges) };

    const wrapper = shallowMount(component, {
        props: { productId },
        global: {
            stubs: {
                'sw-page': {
                    template: '<div><slot name="smart-bar-actions"></slot><slot name="content"></slot></div>',
                },
                'sw-card-view': { template: '<div><slot></slot></div>' },
                'router-view': true,
                'mt-tabs': true,
                'mt-dropdown-menu-root': { template: '<div><slot /></div>' },
                'mt-dropdown-menu-trigger': { template: '<div><slot /></div>' },
                'mt-dropdown-menu-portal': { template: '<div><slot /></div>' },
                'mt-action-menu': { template: '<div><slot /></div>' },
                'mt-action-menu-item': {
                    emits: ['select'],
                    template: '<button @click="$emit(\'select\')"><slot /></button>',
                },
                'sw-product-open-in-storefront-modal': openInStorefrontModalStub,
            },
            mocks: { $route: { name: 'sw.product.detail.base', params: { id: productId } } },
            provide: {
                [routerKey]: { push: jest.fn() },
                repositoryFactory: { create: () => repository },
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
        product,
        parentProduct: {
            id: 'parent',
            visibilities: [],
            getOrigin: () => ({ id: 'parent', visibilities: parentVisibilities }),
        },
    });
    await flushPromises();

    return wrapper;
}

async function openModal(wrapper: VueWrapper) {
    await wrapper.find('.sw-product-detail__open-in-storefront').trigger('click');
    await flushPromises();

    return wrapper.findComponent(openInStorefrontModalStub);
}

describe('module/sw-product/page/sw-product-detail open in Storefront', () => {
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

    it('opens the modal with the unsaved changes of the product', async () => {
        wrapper = await createWrapper({ hasChanges: true });

        const modal = await openModal(wrapper);

        expect(modal.exists()).toBe(true);
        expect(modal.props('hasUnsavedChanges')).toBe(true);
    });

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with `visibleStorefrontSalesChannels`.
     */
    it.deprecated('v6.8.0.0').each([
        [
            'the Storefront sales channels the product is assigned to',
            {
                visibilities: [visibility('storefront'), visibility('headless', 'headless-type-id')],
            },
            ['storefront'],
        ],
        [
            'the Storefront sales channels of the parent when a variant inherits them',
            { visibilities: [], parentVisibilities: [visibility('parent-storefront')] },
            ['parent-storefront'],
        ],
        [
            'the saved Storefront sales channels, not unsaved visibility changes',
            { visibilities: [visibility('saved')], draftVisibilities: [visibility('unsaved')] },
            ['saved'],
        ],
    ])('reports `visibleStorefrontSalesChannels` as deprecated and returns %s', async (_, options, expected) => {
        wrapper = await createWrapper(options);

        // eslint-disable-next-line sw-test-rules/no-vm-access -- reading the deprecated computed directly is what reports it
        const { visibleStorefrontSalesChannels } = wrapper.vm as unknown as {
            visibleStorefrontSalesChannels: { id: string }[];
        };

        expect(visibleStorefrontSalesChannels.map(({ id }) => id)).toEqual(expected);
        expect(deprecations).toHaveTriggered(
            'sw-product-detail.visibleStorefrontSalesChannels is deprecated. Will be removed without replacement.',
        );
    });

    it('closes the modal when another product is opened', async () => {
        wrapper = await createWrapper();
        expect((await openModal(wrapper)).exists()).toBe(true);

        await wrapper.setProps({ productId: 'product-b' });

        expect(wrapper.findComponent(openInStorefrontModalStub).exists()).toBe(false);
    });

    it('shows no context menu for a product that is not saved yet', async () => {
        wrapper = await createWrapper({ productId: null });

        expect(wrapper.find('.sw-product-detail__context-button').exists()).toBe(false);
        expect(wrapper.find('.sw-product-detail__open-in-storefront').exists()).toBe(false);
    });
});
