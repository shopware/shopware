/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

const categoryMock = {
    media: [],
    name: 'Computer parts',
    footerSalesChannels: [],
    navigationSalesChannels: [],
    serviceSalesChannels: [],
    productAssignmentType: 'product',
    isNew: () => false,
};

const productStreamMock = {
    name: 'Very cheap pc parts',
    apiFilter: ['foo', 'bar'],
    invalid: false,
};

async function createWrapper() {
    return mount(await wrapTestComponent('sw-category-detail-products', { sync: true }), {
        global: {
            stubs: {
                'router-link': true,
                'sw-container': true,
                'sw-text-field': true,
                'sw-single-select': true,
                'sw-many-to-many-assignment-card': {
                    template: `
                        <div>
                            <slot name="prepend-select"></slot>
                            <slot name="select"></slot>
                            <slot name="data-grid"></slot>
                        </div>`,
                },
                'sw-product-stream-grid-preview': {
                    template: '<div class="sw-product-stream-grid-preview"></div>',
                },
                'sw-entity-single-select': {
                    template: '<div class="sw-entity-single-select"></div>',
                },
                'sw-product-variant-info': true,
                'sw-empty-state': true,
            },
            mocks: {
                placeholder: () => {},
            },
            provide: {
                repositoryFactory: {
                    create: () => {
                        return {
                            get: () => Promise.resolve(productStreamMock),
                        };
                    },
                },
            },
        },
        props: {
            isLoading: false,
            manualAssignedProductsCount: 0,
        },
    });
}

describe('module/sw-category/view/sw-category-detail-products.spec', () => {
    beforeEach(async () => {
        Shopware.Store.get('swCategoryDetail').$reset();
        Shopware.Store.get('swCategoryDetail').category = categoryMock;
    });

    it('should render stream select when changing the assignment type to stream', async () => {
        const wrapper = await createWrapper();

        await wrapper
            .getComponent('.sw-category-detail-products__product-assignment-type-select')
            .vm.$emit('update:value', 'product_stream');

        // Ensure default select is replaced with stream select inside `select` slot
        expect(wrapper.find('.sw-entity-many-to-many-select').exists()).toBeFalsy();
        expect(wrapper.find('.sw-category-detail-products__product-stream-select').exists()).toBe(true);
    });

    it('should render stream preview when changing the assignment type to product stream', async () => {
        const wrapper = await createWrapper();

        await wrapper.setData({
            category: {
                productAssignmentType: 'product_stream',
            },
        });

        // Ensure that the default grid is replaced with product stream preview grid inside `data-grid` slot
        expect(wrapper.find('.sw-many-to-many-assignment-card__grid').exists()).toBeFalsy();
        expect(wrapper.find('.sw-product-stream-grid-preview').exists()).toBeTruthy();
    });

    it('should show message when assignment type is product stream and products are manually assigned', async () => {
        const wrapper = await createWrapper();

        await wrapper
            .getComponent('.sw-category-detail-products__product-assignment-type-select')
            .vm.$emit('update:value', 'product_stream');
        await wrapper.setData({
            manualAssignedProductsCount: 5,
        });

        expect(wrapper.find('[role="banner"]').text()).toBe(
            'sw-category.base.products.alertManualAssignedProductsOnAssignmentTypeStream',
        );
    });

    it('should have correct default assignment types', async () => {
        const wrapper = await createWrapper();

        const assignmentTypes = wrapper.vm.productAssignmentTypes;

        expect(assignmentTypes[0].value).toBe('product');
        expect(assignmentTypes[1].value).toBe('product_stream');
    });

    it('should try to load product stream preview when stream id is present', async () => {
        const wrapper = await createWrapper();

        await wrapper.setData({
            manualAssignedProductsCount: 5,
        });

        await wrapper
            .getComponent('.sw-category-detail-products__product-stream-select')
            .vm.$emit('update:value', 'some_product_stream_id');
        await flushPromises();

        expect(wrapper.vm.productStreamFilter).toEqual(['foo', 'bar']);
        expect(wrapper.vm.productStreamInvalid).toBe(false);
    });

    /**
     * Switching a category back to manual assignment kept the product stream linked, blocking its deletion.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14785
     */
    it('should empty the product stream id when changing the assignment type to product', async () => {
        const wrapper = await createWrapper();

        await wrapper.setData({
            category: {
                productStreamId: 'some_product_stream_id',
            },
        });

        await wrapper
            .getComponent('.sw-category-detail-products__product-assignment-type-select')
            .vm.$emit('update:value', 'product');
        await flushPromises();

        expect(wrapper.vm.category.productStreamId).toBeNull();
    });

    /**
     * Without the ids the preview can't find the sales channel the category belongs to.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18203
     */
    it('should pass the ids of the category and its parents to the stream preview', async () => {
        Shopware.Store.get('swCategoryDetail').category = {
            ...categoryMock,
            id: 'category',
            path: '|root|parent|',
            productAssignmentType: 'product_stream',
        };
        const wrapper = await createWrapper();

        expect(wrapper.get('.sw-product-stream-grid-preview').attributes('category-ids')).toBe('root,parent,category');
    });

    /**
     * Saving rebuilds the view, which reset the sales channel the merchant had chosen for the preview.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18203
     */
    it('should keep the sales channel of the stream preview when the same category is opened again', async () => {
        const store = Shopware.Store.get('swCategoryDetail');
        const openCategory = async (id) => {
            store.category = { ...categoryMock, id, productAssignmentType: 'product_stream' };
            const wrapper = await createWrapper();
            return [wrapper, wrapper.getComponent('.sw-product-stream-grid-preview')];
        };

        const [wrapper, preview] = await openCategory('category');
        await preview.vm.$emit('sales-channel-change', 'headless');
        wrapper.unmount();

        const [, samePreview] = await openCategory('category');
        expect(samePreview.attributes('sales-channel-id')).toBe('headless');

        const [, otherPreview] = await openCategory('other-category');
        expect(otherPreview.attributes('sales-channel-id')).toBeUndefined();
    });
});
