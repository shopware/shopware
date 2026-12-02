/**
 * @sw-package checkout
 */

import { mount } from '@vue/test-utils';
import { searchRankingPoint } from 'src/app/service/search-ranking.service';
import Criteria from 'src/core/data/criteria.data';
import { deprecations } from 'test/_helper_/deprecations';

async function createWrapper(privileges = [], customers = null, stubs = {}) {
    return mount(await wrapTestComponent('sw-customer-list', { sync: true }), {
        global: {
            mocks: {
                $route: {
                    query: {
                        page: 1,
                        limit: 25,
                    },
                    meta: {
                        $module: {
                            icon: 'regular-content',
                        },
                    },
                },
            },
            provide: {
                repositoryFactory: {
                    create: (entity) => ({
                        create: () => {
                            return Promise.resolve(
                                entity === 'customer'
                                    ? {
                                          data: [
                                              {
                                                  id: '1a2b3c',
                                                  entity: 'customer',
                                                  customerId: 'd4c3b2a1',
                                                  productId: 'd4c3b2a1',
                                                  salesChannelId: 'd4c3b2a1',
                                              },
                                          ],
                                          total: 1,
                                      }
                                    : [],
                            );
                        },
                        search: () => {
                            if (entity === 'customer' && customers) {
                                return Promise.resolve(Object.assign([...customers], { total: customers.length }));
                            }

                            return Promise.resolve(
                                entity === 'customer'
                                    ? {
                                          data: [
                                              {
                                                  id: '1a2b3c',
                                                  entity: 'customer',
                                                  customerId: 'd4c3b2a1',
                                                  productId: 'd4c3b2a1',
                                                  salesChannelId: 'd4c3b2a1',
                                                  sourceEntitiy: 'customer',
                                                  createdById: '123213132',
                                              },
                                          ],
                                          total: 1,
                                      }
                                    : [],
                            );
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
                filterFactory: { create: () => [] },
                searchRankingService: {
                    getSearchFieldsByEntity: () => {
                        return Promise.resolve({
                            name: searchRankingPoint.HIGH_SEARCH_RANKING,
                        });
                    },
                    buildSearchQueriesForEntity: (searchFields, term, criteria) => {
                        return criteria;
                    },
                    isValidTerm: (term) => {
                        return term && term.trim().length >= 1;
                    },
                },
            },
            stubs: {
                'sw-page': {
                    template: `
                    <div class="sw-page">
                        <slot name="smart-bar-actions"></slot>
                        <slot name="content">CONTENT</slot>
                        <slot></slot>
                    </div>`,
                },
                'sw-search-bar': true,
                'sw-entity-listing': {
                    props: ['items', 'dataSource'],
                    template: `
                        <div>
                            <template v-for="item in (dataSource || items)">
                                <div class="sw-customer-list-test__name">
                                    <slot name="preview-firstName" v-bind="{ item, compact: false }"></slot>
                                    <slot name="column-firstName" v-bind="{ item, compact: false, isInlineEdit: false }"></slot>
                                </div>
                                <slot name="actions" v-bind="{ item }"></slot>
                            </template>
                        </div>`,
                },
                'sw-language-switch': true,
                'sw-context-menu-item': true,
                'router-link': true,
                'mt-link': {
                    template: '<a><slot></slot></a>',
                },
                'sw-avatar': true,
                'sw-text-field': true,
                'sw-label': true,
                'sw-checkbox-field': true,
                'sw-pagination': true,
                'sw-bulk-edit-modal': true,
                'sw-sidebar-item': true,
                'sw-sidebar-filter-panel': true,
                'sw-sidebar': true,
                'sw-time-ago': true,
                ...stubs,
            },
        },
    });
}

const sidebarFilter = Criteria.equals('foo', 'bar');

/**
 * Stubs that render the sidebar filter panel and the language switch as buttons,
 * which emit `criteria-changed` with `sidebarFilter` and `on-change` when clicked.
 */
const interactiveStubs = {
    'sw-page': {
        template: `
            <div class="sw-page">
                <slot name="language-switch"></slot>
                <slot name="content">CONTENT</slot>
                <slot name="sidebar"></slot>
            </div>`,
    },
    'sw-sidebar': { template: '<div><slot></slot></div>' },
    'sw-sidebar-filter-panel': {
        template: '<button class="sw-sidebar-filter-panel-test" @click="$emit(\'criteria-changed\', [filter])"></button>',
        emits: ['criteria-changed'],
        data() {
            return { filter: sidebarFilter };
        },
    },
    'sw-language-switch': {
        template: '<button class="sw-language-switch-test" @click="$emit(\'on-change\', \'language-id\')"></button>',
        emits: ['on-change'],
    },
};

Shopware.Service().register('filterService', () => {
    return {
        mergeWithStoredFilters: (storeKey, criteria) => criteria,
    };
});

describe('module/sw-customer/page/sw-customer-list', () => {
    it.each([
        [
            'a contact person',
            { firstName: 'Ada', lastName: 'Lovelace', displayName: 'Ada Lovelace' },
            'Lovelace, Ada',
        ],
        [
            'a company without a contact person',
            { firstName: '', lastName: '', displayName: 'Acme GmbH' },
            'Acme GmbH',
        ],
        [
            'a company with whitespace names',
            { firstName: ' ', lastName: '  ', displayName: 'Acme GmbH' },
            'Acme GmbH',
        ],
        [
            'a surname alone',
            { firstName: null, lastName: 'Lovelace', displayName: 'Lovelace' },
            'Lovelace',
        ],
    ])('should name %s in the list', async (_name, customer, expected) => {
        const wrapper = await createWrapper([], [{ id: '1', ...customer }]);
        await flushPromises();

        expect(wrapper.find('.sw-customer-list-test__name').text()).toBe(expected);
    });

    it('should build the avatar of a company without a contact person from the company', async () => {
        const wrapper = await createWrapper([], [{ id: '1', firstName: '', lastName: '', displayName: 'Acme GmbH' }]);
        await flushPromises();

        const avatar = wrapper.find('.sw-customer-list__avatar');
        expect(avatar.attributes('first-name')).toBe('Acme');
        expect(avatar.attributes('last-name')).toBe('GmbH');
    });

    it('should not be able to create a new customer', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const createButton = wrapper.find('.sw-customer-list__button-create');

        expect(createButton.attributes('disabled')).toBeDefined();
    });

    it('should be able to create a new customer', async () => {
        const wrapper = await createWrapper(['customer.creator']);
        await flushPromises();

        const createButton = wrapper.find('.sw-customer-list__button-create');

        expect(createButton.attributes().disabled).toBeFalsy();
    });

    it('should not be able to inline edit', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const entityListing = wrapper.find('.sw-customer-list-grid');

        expect(entityListing.exists()).toBeTruthy();
        expect(entityListing.attributes()['allow-inline-edit']).toBeFalsy();
    });

    it('should be able to inline edit', async () => {
        const wrapper = await createWrapper(['customer.editor']);
        await flushPromises();

        const entityListing = wrapper.find('.sw-customer-list-grid');
        expect(entityListing.exists()).toBeTruthy();
        expect(entityListing.attributes()['allow-inline-edit']).toBeTruthy();
    });

    it('should not be able to delete', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const deleteMenuItem = wrapper.find('.sw-customer-list__delete-action');
        expect(deleteMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to delete', async () => {
        const wrapper = await createWrapper(['customer.deleter']);
        await flushPromises();

        const deleteMenuItem = wrapper.find('.sw-customer-list__delete-action');
        expect(deleteMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should not be able to edit', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-customer-list__edit-action');
        expect(editMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to edit', async () => {
        const wrapper = await createWrapper(['customer.editor']);
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-customer-list__edit-action');
        expect(editMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should add query score to the criteria', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({
            term: 'foo',
        });
        await flushPromises();
        wrapper.vm.searchRankingService.buildSearchQueriesForEntity = jest.fn(() => {
            return new Criteria(1, 25);
        });

        wrapper.vm.searchRankingService.getSearchFieldsByEntity = jest.fn(() => {
            return { name: 500 };
        });

        await wrapper.vm.getList();

        expect(wrapper.vm.searchRankingService.buildSearchQueriesForEntity).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.searchRankingService.getSearchFieldsByEntity).toHaveBeenCalledTimes(1);

        wrapper.vm.searchRankingService.buildSearchQueriesForEntity.mockRestore();
        wrapper.vm.searchRankingService.getSearchFieldsByEntity.mockRestore();
    });

    it('should not get search ranking fields when term is null', async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        wrapper.vm.searchRankingService.buildSearchQueriesForEntity = jest.fn(() => {
            return new Criteria(1, 25);
        });

        wrapper.vm.searchRankingService.getSearchFieldsByEntity = jest.fn(() => {
            return {};
        });

        await wrapper.vm.getList();

        expect(wrapper.vm.searchRankingService.buildSearchQueriesForEntity).toHaveBeenCalledTimes(0);
        expect(wrapper.vm.searchRankingService.getSearchFieldsByEntity).toHaveBeenCalledTimes(0);

        wrapper.vm.searchRankingService.buildSearchQueriesForEntity.mockRestore();
        wrapper.vm.searchRankingService.getSearchFieldsByEntity.mockRestore();
    });

    it('should not build query score when search ranking field is null', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({
            term: 'foo',
        });

        await flushPromises();
        wrapper.vm.searchRankingService.buildSearchQueriesForEntity = jest.fn(() => {
            return new Criteria(1, 25);
        });

        wrapper.vm.searchRankingService.getSearchFieldsByEntity = jest.fn(() => {
            return {};
        });

        await wrapper.vm.getList();

        expect(wrapper.vm.searchRankingService.buildSearchQueriesForEntity).toHaveBeenCalledTimes(0);
        expect(wrapper.vm.searchRankingService.getSearchFieldsByEntity).toHaveBeenCalledTimes(1);

        wrapper.vm.searchRankingService.buildSearchQueriesForEntity.mockRestore();
        wrapper.vm.searchRankingService.getSearchFieldsByEntity.mockRestore();
    });

    it('should show empty state when there is not item after filling search term', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({
            term: 'foo',
        });
        await flushPromises();
        wrapper.vm.searchRankingService.getSearchFieldsByEntity = jest.fn(() => {
            return {};
        });
        await wrapper.vm.getList();

        expect(wrapper.vm.searchRankingService.getSearchFieldsByEntity).toHaveBeenCalledTimes(1);
        expect(wrapper.find('.mt-empty-state')).toBeTruthy();
        expect(wrapper.find('.mt-empty-state__headline').text()).toBe('sw-empty-state.messageNoResultTitle');
        expect(wrapper.find('sw-entity-listing-stub').exists()).toBeFalsy();
        expect(wrapper.vm.entitySearchable).toBe(false);

        wrapper.vm.searchRankingService.getSearchFieldsByEntity.mockRestore();
    });

    it('should show the manual customer', async () => {
        const wrapper = await createWrapper();

        const manualLabel = wrapper.find('.sw-customer-list__created-by-admin-label');
        expect(manualLabel).toBeTruthy();
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('applies the criteria of the sidebar filter panel', async () => {
        const wrapper = await createWrapper([], null, interactiveStubs);
        await flushPromises();

        await wrapper.find('.sw-sidebar-filter-panel-test').trigger('click');
        await flushPromises();

        expect(wrapper.vm.filterCriteria).toContainEqual(sidebarFilter);
    });

    /**
     * Sorting the customer listing by customer group returned an API error.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16050
     */
    it('should sort the customer group column by its name field', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const customerGroupColumn = wrapper.vm.customerColumns.find((column) => column.property === 'group');

        expect(customerGroupColumn.dataIndex).toBe('group.name');
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('reloads the customers after the language changed', async () => {
        const wrapper = await createWrapper([], null, interactiveStubs);
        await flushPromises();
        const mergeWithStoredFilters = jest.spyOn(Shopware.Service('filterService'), 'mergeWithStoredFilters');

        await wrapper.find('.sw-language-switch-test').trigger('click');
        await flushPromises();

        expect(mergeWithStoredFilters).toHaveBeenCalledTimes(1);
        mergeWithStoredFilters.mockRestore();
    });

    describe('core use of the deprecated updateCriteria() member', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-customer-list');
        });

        // @deprecated tag:v6.8.0 - Test will be removed together with `updateCriteria()`.
        /** @characterization */
        it.deprecated('v6.8.0.0')(
            'passes the criteria of the sidebar filter panel to an override of updateCriteria()',
            async () => {
                const updateCriteria = jest.fn();
                Shopware.Component.override('sw-customer-list', {
                    methods: {
                        updateCriteria(criteria) {
                            updateCriteria(criteria);
                            return this.$super('updateCriteria', criteria);
                        },
                    },
                });

                const wrapper = await createWrapper([], null, interactiveStubs);
                await flushPromises();

                await wrapper.find('.sw-sidebar-filter-panel-test').trigger('click');

                expect(updateCriteria).toHaveBeenCalledWith([sidebarFilter]);
                expect(deprecations).not.toHaveTriggered('sw-customer-list.updateCriteria() is deprecated');
            },
        );
    });

    describe('core use of the deprecated createdComponent() member', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-customer-list');
        });

        // @deprecated tag:v6.8.0 - Test will be removed together with `createdComponent()`.
        /** @characterization */
        it.deprecated('v6.8.0.0')(
            'runs an override of createdComponent() on creation and after the language changed',
            async () => {
                const createdComponent = jest.fn();
                Shopware.Component.override('sw-customer-list', {
                    methods: {
                        createdComponent() {
                            createdComponent();
                            return this.$super('createdComponent');
                        },
                    },
                });

                const wrapper = await createWrapper([], null, interactiveStubs);
                await flushPromises();

                expect(createdComponent).toHaveBeenCalledTimes(1);

                await wrapper.find('.sw-language-switch-test').trigger('click');
                await flushPromises();

                expect(createdComponent).toHaveBeenCalledTimes(2);
                expect(deprecations).not.toHaveTriggered('sw-customer-list.createdComponent() is deprecated');
            },
        );
    });
});
