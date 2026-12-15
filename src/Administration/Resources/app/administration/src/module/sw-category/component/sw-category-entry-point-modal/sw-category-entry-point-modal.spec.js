/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

const { Context } = Shopware;
const { EntityCollection } = Shopware.Data;
const { CMS } = Shopware.Constants;

async function createWrapper(salesChannels = null) {
    const salesChannelCollection = new EntityCollection(
        '/sales_channel',
        'sales_channel',
        Context.api,
        null,
        salesChannels ?? [
            {
                id: '',
                name: '',
                homeEnabled: false,
                homeName: '',
                homeMetaTitle: '',
                homeMetaDescription: '',
                homeKeywords: '',
                homeCmsPageId: '',
                homeCmsPage: null,
                translated: {
                    name: '',
                },
            },
        ],
    );

    return mount(
        await wrapTestComponent('sw-category-entry-point-modal', {
            sync: true,
        }),
        {
            global: {
                stubs: {
                    'sw-modal': {
                        template: `
                        <div class="sw-modal">
                          <slot name="modal-header"></slot>
                          <slot></slot>
                          <slot name="modal-footer"></slot>
                        </div>
                    `,
                    },
                    'sw-single-select': {
                        props: ['value', 'options'],
                        template: '<div :data-value="value">{{ options.map((option) => option.label).join() }}</div>',
                    },
                    'sw-textarea-field': true,
                    'mt-textarea': true,
                    'sw-cms-list-item': true,

                    'sw-cms-layout-modal': true,
                    'sw-discard-changes-modal': true,
                },
                provide: {
                    cmsPageTypeService: {
                        getTypes: () => {
                            return [
                                {
                                    name: CMS.PAGE_TYPES.SHOP,
                                    title: CMS.PAGE_TYPES.SHOP,
                                },
                                {
                                    name: CMS.PAGE_TYPES.LANDING,
                                    title: CMS.PAGE_TYPES.LANDING,
                                },
                                {
                                    name: CMS.PAGE_TYPES.LISTING,
                                    title: CMS.PAGE_TYPES.LISTING,
                                },
                                {
                                    name: CMS.PAGE_TYPES.PRODUCT_DETAIL,
                                    title: CMS.PAGE_TYPES.PRODUCT_DETAIL,
                                },
                            ];
                        },
                    },
                },
            },
            props: {
                salesChannelCollection,
            },
        },
    );
}

describe('src/module/sw-category/component/sw-category-entry-point-modal', () => {
    beforeEach(() => {
        global.activeAclRoles = [];
    });

    it('should have enabled fields', async () => {
        global.activeAclRoles = ['category.editor'];

        const wrapper = await createWrapper();

        expect(
            wrapper.find('.sw-category-entry-point-modal__show-in-main-navigation').attributes().disabled,
        ).toBeUndefined();
        expect(wrapper.find('.sw-category-entry-point-modal__layout-item').attributes().disabled).toBeUndefined();
        expect(wrapper.find('.sw-category-entry-point-modal__meta-title').attributes().disabled).toBeUndefined();
        expect(wrapper.find('.sw-category-entry-point-modal__meta-description').attributes().disabled).toBeUndefined();
        expect(wrapper.find('.sw-category-entry-point-modal__seo-keywords').attributes().disabled).toBeUndefined();
    });

    it('should have disabled fields', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.findComponent('.sw-category-entry-point-modal__name-in-main-navigation').props().disabled).toBe(true);
        expect(wrapper.find('.sw-category-entry-point-modal__layout-item').attributes().disabled).toBe('true');
        expect(wrapper.findComponent('.sw-category-entry-point-modal__meta-title').props().disabled).toBe(true);
        expect(wrapper.find('.sw-category-entry-point-modal__meta-description').attributes().disabled).toBe('true');
        expect(wrapper.findComponent('.sw-category-entry-point-modal__seo-keywords').props().disabled).toBe(true);
    });

    it('should not offer or preselect export sales channels', async () => {
        const wrapper = await createWrapper([
            { id: 'feed', name: 'Feed', typeId: Shopware.Defaults.productComparisonTypeId, translated: { name: 'Feed' } },
            {
                id: 'agentic',
                name: 'Agentic',
                typeId: Shopware.Defaults.agenticCommerceTypeId,
                translated: { name: 'Agentic' },
            },
            {
                id: 'shop',
                name: 'Shop',
                typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
                translated: { name: 'Shop' },
            },
        ]);

        const selection = wrapper.find('.sw-category-entry-point-modal__sales-channel-selection');
        expect(selection.text()).toBe('Shop');
        expect(selection.attributes('data-value')).toBe('shop');
    });

    it('should select nothing when only export sales channels use the category', async () => {
        const wrapper = await createWrapper([
            { id: 'feed', name: 'Feed', typeId: Shopware.Defaults.productComparisonTypeId, translated: { name: 'Feed' } },
            {
                id: 'agentic',
                name: 'Agentic',
                typeId: Shopware.Defaults.agenticCommerceTypeId,
                translated: { name: 'Agentic' },
            },
        ]);

        const selection = wrapper.find('.sw-category-entry-point-modal__sales-channel-selection');
        expect(selection.text()).toBe('');
        expect(selection.attributes('data-value')).toBe('');
        expect(wrapper.find('.sw-category-entry-point-modal__layout-headline').exists()).toBe(false);
    });

    it('should have sales channel options which contain no changes', async () => {
        global.activeAclRoles = ['category.editor'];

        const wrapper = await createWrapper();

        expect(wrapper.vm.salesChannelOptions).toHaveLength(1);
        expect(wrapper.vm.hasNotAppliedChanges()).toBe(false);
    });

    it('should be able to apply its local changes', async () => {
        global.activeAclRoles = ['category.editor'];

        const wrapper = await createWrapper();

        // change the 'homeName' of the currently selected sales channel (the first one)
        wrapper.vm.selectedSalesChannel.homeName = 'newName';
        // original should still be untouched
        expect(wrapper.vm.salesChannelCollection[0].homeName).toBe('');

        // expect to be able to apply this change back to the original
        expect(wrapper.vm.hasNotAppliedChanges()).toBe(true);
        wrapper.vm.applyChanges();
        expect(wrapper.vm.salesChannelCollection[0].homeName).toBe('newName');
    });
});
