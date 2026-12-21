/**
 * @sw-package fundamentals@discovery
 */
import { mount } from '@vue/test-utils';

async function createWrapper(privileges = [], mocks = {}) {
    return mount(
        await wrapTestComponent('sw-settings-country-list', {
            sync: true,
        }),
        {
            global: {
                renderStubDefaultSlot: true,

                mocks: {
                    $route: {
                        query: {
                            page: 1,
                            limit: 25,
                        },
                    },
                    ...mocks,
                },

                provide: {
                    repositoryFactory: {
                        create: () => ({
                            search: () => {
                                return Promise.resolve([
                                    {
                                        active: true,
                                        apiAlias: null,
                                        createdAt: '2020-08-12T02:49:39.974+00:00',
                                        customFields: null,
                                        customerAddresses: [],
                                        displayStateInRegistration: false,
                                        forceStateInRegistration: false,
                                        id: '44de136acf314e7184401d36406c1e90',
                                        iso: 'AL',
                                        iso3: 'ALB',
                                        name: 'Albania',
                                        orderAddresses: [],
                                        position: 10,
                                        salesChannelDefaultAssignments: [],
                                        salesChannels: [],
                                        shippingAvailable: true,
                                        states: [],
                                        taxFree: false,
                                        taxRules: [],
                                        translated: {},
                                        translations: [],
                                        updatedAt: '2020-08-16T06:57:40.559+00:00',
                                    },
                                ]);
                            },
                        }),
                    },
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier);
                        },
                    },
                    feature: {
                        isActive: () => true,
                    },
                    searchRankingService: {
                        isValidTerm: (term) => {
                            return term && term.trim().length >= 1;
                        },
                    },
                },

                stubs: {
                    'sw-page': {
                        template: `
                    <div class="sw-page">
                        <slot name="search-bar"></slot>
                        <slot name="smart-bar-back"></slot>
                        <slot name="smart-bar-header"></slot>
                        <slot name="language-switch"></slot>
                        <slot name="smart-bar-actions"></slot>
                        <slot name="side-content"></slot>
                        <slot name="content"></slot>
                        <slot name="sidebar"></slot>
                        <slot></slot>
                    </div>
                `,
                    },
                    'sw-card-view': {
                        template: `
                    <div class="sw-card-view">
                        <slot></slot>
                    </div>
                `,
                    },
                    'mt-card': {
                        template: `
                    <div class="mt-card">
                        <slot name="grid"></slot>
                    </div>
                `,
                    },
                    'sw-entity-listing': {
                        props: ['items', 'dataSource', 'detailPageLinkText'],
                        template: `
                    <div>
                        <template v-for="item in (dataSource || items)">
                            <slot name="actions" v-bind="{ item }">
                                <sw-context-menu-item
                                    class="sw-country-list__edit-action">
                                    {{ detailPageLinkText }}
                                </sw-context-menu-item>
                            </slot>
                        </template>
                    </div>
                `,
                    },
                    'sw-language-switch': true,
                    'sw-search-bar': true,
                    'sw-context-menu-item': true,
                    'sw-checkbox-field': true,
                },
            },
        },
    );
}

describe('module/sw-settings-country/page/sw-settings-country-list', () => {
    it('should be able to view a country', async () => {
        const wrapper = await createWrapper(['country.viewer']);
        await flushPromises();

        const elementItemAction = wrapper.find('.sw-country-list__edit-action');

        expect(elementItemAction.attributes().disabled).toBeFalsy();
        expect(elementItemAction.text()).toBe('global.default.view');
    });

    it('should be able to create a new country', async () => {
        const wrapper = await createWrapper(['country.creator']);
        await flushPromises();

        const createButton = wrapper.find('.sw-settings-country-list__button-create');

        expect(createButton.attributes().disabled).toBeFalsy();
    });

    it('should not be able to create a new country', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const createButton = wrapper.find('.sw-settings-country-list__button-create');

        expect(createButton.attributes('disabled')).toBeDefined();
    });

    it('should be able to edit a country', async () => {
        const wrapper = await createWrapper(['country.editor']);
        await flushPromises();

        const elementItemAction = wrapper.find('.sw-country-list__edit-action');

        expect(elementItemAction.attributes().disabled).toBeFalsy();
        expect(elementItemAction.text()).toBe('global.default.edit');
    });

    it('should not be able to edit a country', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-country-list__edit-action');
        expect(editMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to inline edit a country', async () => {
        const wrapper = await createWrapper(['country.editor']);
        await flushPromises();

        const entityListing = wrapper.find('.sw-settings-country-list-grid');
        expect(entityListing.exists()).toBeTruthy();
        expect(entityListing.attributes()['allow-inline-edit']).toBeTruthy();
    });

    it('should not be able to inline edit a country', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const entityListing = wrapper.find('.sw-settings-country-list-grid');
        expect(entityListing.exists()).toBeTruthy();
        expect(entityListing.attributes()['allow-inline-edit']).toBeFalsy();
    });

    it('should be able to delete a country', async () => {
        const wrapper = await createWrapper(['country.deleter']);
        await flushPromises();

        const deleteMenuItem = wrapper.find('.sw-country-list__delete-action');
        expect(deleteMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should not be able to delete a country', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const deleteMenuItem = wrapper.find('.sw-country-list__delete-action');
        expect(deleteMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to delete mutilple country', async () => {
        const wrapper = await createWrapper(['country.deleter']);
        await flushPromises();

        const deleteSelection = wrapper.find('.sw-settings-country-list-grid');
        expect(deleteSelection.attributes()['show-selection']).toBeTruthy();
    });

    /**
     * Page, limit and sorting changes never reached the URL, so a reload reset them.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23475
     */
    describe('when the grid changes page or sorting', () => {
        let router;
        let grid;

        beforeEach(async () => {
            router = { push: jest.fn(), replace: jest.fn() };
            const wrapper = await createWrapper([], { $router: router });
            await flushPromises();

            grid = wrapper.findComponent('.sw-settings-country-list-grid');
        });

        /** @regression */
        it('should write the page and limit into the route', async () => {
            grid.vm.$emit('page-change', { page: 2, limit: 50 });

            expect(router.push).toHaveBeenLastCalledWith(
                expect.objectContaining({
                    query: expect.objectContaining({ page: 2, limit: 50 }),
                }),
            );
        });

        /** @regression */
        it('should write the sorting into the route', async () => {
            grid.vm.$emit('column-sort', { dataIndex: 'position', naturalSorting: false });

            expect(router.push).toHaveBeenLastCalledWith(
                expect.objectContaining({
                    query: expect.objectContaining({ sortBy: 'position', sortDirection: 'ASC' }),
                }),
            );
        });
    });
});
