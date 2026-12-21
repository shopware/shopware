/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import 'src/module/sw-cms/mixin/sw-cms-element.mixin';

const { CMS } = Shopware.Constants;

const productMock = {
    name: 'Awesome Product',
    description: 'This product is awesome',
};

async function createWrapper(props = {}) {
    return mount(
        await wrapTestComponent('sw-cms-el-product-description-reviews', {
            sync: true,
        }),
        {
            global: {
                provide: {
                    cmsService: {
                        getCmsBlockRegistry: () => {
                            return {};
                        },
                        getCmsElementRegistry: () => {
                            return { 'product-description-reviews': {} };
                        },
                    },
                },
            },
            props: {
                element: {
                    config: {},
                    data: {},
                },
                defaultConfig: {
                    alignment: {
                        value: null,
                    },
                },
                ...props,
            },
        },
    );
}

describe('src/module/sw-cms/elements/product-description-reviews/component', () => {
    beforeAll(() => {
        Shopware.Store.register({
            id: 'cmsPage',
            state() {
                return {
                    currentPage: {
                        type: CMS.PAGE_TYPES.LANDING,
                    },
                    currentMappingEntity: null,
                    currentDemoEntity: productMock,
                };
            },
        });
    });

    beforeEach(() => {
        Shopware.Store.get('cmsPage').$reset();
    });

    it('should display placeholder when page type is not product page and no product is selected', async () => {
        const wrapper = await createWrapper();
        expect(wrapper.find('.sw-cms-el-product-description-reviews__detail').exists()).toBeTruthy();
    });

    it('should display skeleton when page type is product page and no product is selected', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('cmsPage').currentPage.type = CMS.PAGE_TYPES.PRODUCT_DETAIL;
        await flushPromises();

        expect(wrapper.find('.sw-cms-el-product-description-reviews__placeholder').exists()).toBeTruthy();
    });

    /**
     * Opening a product layout marked it as changed and triggered the unsaved changes modal.
     * @regression
     * @see https://github.com/shopware/shopware/issues/8552
     */
    it('should not change the persisted lock state on product detail pages', async () => {
        const element = {
            config: {},
            data: {},
        };
        Shopware.Store.get('cmsPage').currentPage.type = CMS.PAGE_TYPES.PRODUCT_DETAIL;

        await createWrapper({ element });

        expect(element.locked).toBeUndefined();
    });

    it('should display data when product is selected', async () => {
        const wrapper = await createWrapper();
        await wrapper.setProps({
            element: {
                data: {
                    product: {
                        name: 'Product information',
                        description: 'lorem',
                    },
                },
                config: {},
            },
        });

        expect(wrapper.find('.sw-cms-el-product-description-reviews__detail-title').text()).toBe('Product information');
    });

    it('should show current demo data if mapping entity is product', async () => {
        const wrapper = await createWrapper();

        const cmsPageState = Shopware.Store.get('cmsPage');
        cmsPageState.currentPage.type = CMS.PAGE_TYPES.PRODUCT_DETAIL;
        cmsPageState.currentMappingEntity = 'product';
        cmsPageState.currentDemoEntity = productMock;

        await flushPromises();

        expect(wrapper.find('.sw-cms-el-product-description-reviews__detail-title').text()).toBe('Awesome Product');
    });

    it('should show dummy data initially if mapping entity is not product', async () => {
        const wrapper = await createWrapper();

        await wrapper.setData({
            cmsPageState: {
                currentPage: {
                    type: CMS.PAGE_TYPES.LANDING,
                },
                currentMappingEntity: null,
                currentDemoEntity: productMock,
            },
        });

        expect(wrapper.find('.sw-cms-el-product-description-reviews__detail-title').text()).toBe('Product information');
    });

    it('should show the documents tab', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-cms-el-product-description-reviews__documents-tab').text()).toBe(
            'sw-cms.elements.productDescriptionReviews.preview.label.documents',
        );
    });
});
