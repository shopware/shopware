/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

const { CMS } = Shopware.Constants;

const categoryId = 'some-category-id';
const cmsPageId = 'some-cms-page-id';

async function createWrapper(
    category = {
        id: categoryId,
        cmsPageId,
    },
) {
    return mount(await wrapTestComponent('sw-category-layout-card', { sync: true }), {
        global: {
            stubs: {
                'router-link': true,
                'sw-loader': true,
                'sw-cms-list-item': {
                    template: '<div class="sw-cms-list-item"></div>',
                    props: ['disabled'],
                },
                'mt-card': {
                    template: '<div class="mt-card"><slot></slot></div>',
                },
                'sw-cms-layout-modal': true,
                'sw-context-button': {
                    template: `
                        <div class="sw-context-button">
                            <slot></slot>
                        </div>`,
                },
                'sw-context-menu-item': true,
                'sw-cms-reset-inheritance': true,
            },
            mocks: {
                $route: {
                    params: {},
                },
            },
            provide: {
                cmsPageTypeService: {
                    getType(type) {
                        return {
                            title: type,
                        };
                    },
                },
            },
        },
        props: {
            category,
        },
    });
}

describe('src/module/sw-category/component/sw-category-layout-card', () => {
    beforeEach(() => {
        global.activeAclRoles = [];
    });

    it('should have an enabled cms list item', async () => {
        global.activeAclRoles = ['category.editor'];

        const wrapper = await createWrapper();

        const cmsListItem = wrapper.getComponent('.sw-cms-list-item');

        expect(cmsListItem.props('disabled')).toBe(false);
    });

    it('should have an disabled cms list item', async () => {
        const wrapper = await createWrapper();

        const cmsListItem = wrapper.getComponent('.sw-cms-list-item');

        expect(cmsListItem.props('disabled')).toBe(true);
    });

    it('should have an enabled button for changing the layout', async () => {
        global.activeAclRoles = ['category.editor'];

        const wrapper = await createWrapper();

        const changeLayoutButton = wrapper.find('.sw-category-detail-layout__change-layout-action');

        expect(changeLayoutButton.attributes('disabled')).toBeUndefined();
    });

    it('should have an disabled button for changing the layout', async () => {
        const wrapper = await createWrapper();

        const changeLayoutButton = wrapper.find('.sw-category-detail-layout__change-layout-action');

        expect(changeLayoutButton.attributes('disabled') === undefined).toBe(false);
    });

    it('should have an enabled button for open the page builder', async () => {
        global.activeAclRoles = ['category.editor'];

        const wrapper = await createWrapper();

        const pageBuilderButton = wrapper.find('.sw-category-detail-layout__open-in-pagebuilder');

        expect(pageBuilderButton.attributes('disabled')).toBe('false');
    });

    it('should have an disabled button for open the page builder', async () => {
        const wrapper = await createWrapper();

        const pageBuilderButton = wrapper.find('.sw-category-detail-layout__open-in-pagebuilder');

        expect(pageBuilderButton.attributes('disabled') !== undefined).toBe(true);
    });

    it('should have an enabled button for resetting the layout', async () => {
        global.activeAclRoles = ['category.editor'];

        const wrapper = await createWrapper();

        await wrapper.setProps({
            cmsPage: {
                type: CMS.PAGE_TYPES.LANDING,
            },
        });
        await flushPromises();

        const resetLayoutButton = wrapper.find('.sw-category-detail-layout__layout-reset');

        expect(resetLayoutButton.attributes('disabled')).toBe('false');
    });

    it('should have an disabled button for resetting the layout', async () => {
        const wrapper = await createWrapper();

        await wrapper.setProps({
            cmsPage: {
                type: CMS.PAGE_TYPES.LANDING,
            },
        });
        await flushPromises();

        const resetLayoutButton = wrapper.find('.sw-category-detail-layout__layout-reset');

        expect(resetLayoutButton.attributes('disabled') !== undefined).toBe(true);
    });

    it('should pass the category id and type to the sw.cms.create route', async () => {
        global.activeAclRoles = ['category.editor'];
        const wrapper = await createWrapper();

        await wrapper.find('.sw-category-detail-layout__open-in-pagebuilder').trigger('click');

        const routerPush = wrapper.vm.$router.push;

        expect(routerPush).toHaveBeenCalledTimes(1);
        expect(routerPush).toHaveBeenLastCalledWith({
            name: 'sw.cms.create',
            params: {
                id: categoryId,
                type: 'category',
            },
        });
    });

    it('should pass the category id to the sw.cms.create route', async () => {
        global.activeAclRoles = ['category.editor'];
        const wrapper = await createWrapper();

        await wrapper.setProps({
            cmsPage: {
                id: cmsPageId,
                type: CMS.PAGE_TYPES.LANDING,
            },
        });

        await wrapper.find('.sw-category-detail-layout__open-in-pagebuilder').trigger('click');

        const routerPush = wrapper.vm.$router.push;

        expect(routerPush).toHaveBeenCalledTimes(1);
        expect(routerPush).toHaveBeenLastCalledWith({
            name: 'sw.cms.detail',
            params: { id: cmsPageId },
        });
    });

    /**
     * Changing the layout kept stale slot config overrides in other languages.
     * @regression
     * @see https://github.com/shopware/shopware/issues/15984
     */
    it('should reset translated slotConfig overrides when changing the layout', async () => {
        const translatedSlotConfig = {
            staleSlotId: {
                content: {
                    value: 'stale override',
                },
            },
        };

        const category = {
            id: categoryId,
            cmsPageId,
            slotConfig: {
                currentSlotId: {
                    content: {
                        value: 'current override',
                    },
                },
            },
            translations: [
                {
                    languageId: 'some-other-language-id',
                    slotConfig: translatedSlotConfig,
                },
            ],
        };

        const wrapper = await createWrapper(category);

        wrapper.vm.onLayoutSelect('new-layout-id');

        expect(category.cmsPageId).toBe('new-layout-id');
        expect(category.slotConfig).toBeNull();
        expect(category.translations[0].slotConfig).toBeNull();
    });
});
