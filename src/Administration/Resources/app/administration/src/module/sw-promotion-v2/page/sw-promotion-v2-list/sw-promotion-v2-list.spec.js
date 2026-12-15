/**
 * @sw-package checkout
 */
import { mount } from '@vue/test-utils';
import { searchRankingPoint } from 'src/app/service/search-ranking.service';
import Criteria from 'src/core/data/criteria.data';

async function createWrapper({ mocks = {}, stubs = {}, search = () => Promise.resolve([]) } = {}) {
    const repositoryClone = jest.fn(() => Promise.resolve({ id: 'new-promotion-id' }));

    return mount(await wrapTestComponent('sw-promotion-v2-list', { sync: true }), {
        global: {
            mocks: {
                $route: {
                    meta: {
                        $module: {
                            icon: 'regular-content',
                        },
                    },
                },
                ...mocks,
            },
            stubs: {
                'sw-page': {
                    template:
                        '<div class="sw-page"><slot name="smart-bar-actions"></slot><slot name="content"></slot></div>',
                },
                'sw-entity-listing': true,
                'sw-context-menu-item': true,
                'sw-search-bar': true,
                'sw-language-switch': true,
                'sw-sidebar-item': true,
                'sw-sidebar': true,
                ...stubs,
            },
            provide: {
                repositoryFactory: {
                    create: () => ({
                        search,
                        get: () => Promise.resolve([]),
                        create: () => {},
                        clone: repositoryClone,
                    }),
                },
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
        },
    });
}

describe('src/module/sw-promotion-v2/page/sw-promotion-v2-list', () => {
    it('should persist grid settings via a stable identifier', async () => {
        const wrapper = await createWrapper();

        const grid = wrapper.find('sw-entity-listing-stub');

        expect(grid.attributes('identifier')).toBe('sw-promotion-v2-list');
    });

    /**
     * Page, limit and sorting changes never reached the URL, so a reload or the sidebar refresh reset them.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23475
     */
    describe('when the grid changes page or sorting', () => {
        let router;
        let wrapper;

        beforeEach(async () => {
            router = { push: jest.fn(), replace: jest.fn(), resolve: jest.fn(() => ({})) };
            wrapper = await createWrapper({
                mocks: {
                    $router: router,
                    $route: {
                        name: 'sw.promotion.v2.index',
                        params: {},
                        query: { page: 1, limit: 25, sortBy: 'createdAt', sortDirection: 'DESC' },
                        meta: { $module: { icon: 'regular-content' } },
                    },
                },
                stubs: {
                    'sw-entity-listing': {
                        emits: ['page-change', 'column-sort'],
                        template: `<div>
                            <button class="page-change" @click="$emit('page-change', { page: 2, limit: 50 })" />
                            <button class="column-sort" @click="$emit('column-sort', { dataIndex: 'name', naturalSorting: false })" />
                        </div>`,
                    },
                },
            });
            await flushPromises();
            await wrapper.setData({ isLoading: false, total: 60 });
        });

        /** @regression */
        it('should write the page and limit into the route', async () => {
            await wrapper.find('.page-change').trigger('click');

            expect(router.push).toHaveBeenLastCalledWith(
                expect.objectContaining({
                    query: expect.objectContaining({ page: 2, limit: 50 }),
                }),
            );
        });

        /** @regression */
        it('should write the sorting into the route', async () => {
            await wrapper.find('.column-sort').trigger('click');

            expect(router.push).toHaveBeenLastCalledWith(
                expect.objectContaining({
                    query: expect.objectContaining({ sortBy: 'name', sortDirection: 'ASC' }),
                }),
            );
        });
    });

    /** @characterization */
    it('should end the loading state when reloading the promotions fails', async () => {
        const promotions = Object.assign([{ id: 'promotion-id' }], { total: 1 });
        const search = jest.fn().mockResolvedValueOnce(promotions).mockRejectedValueOnce(new Error('Network Error'));
        const wrapper = await createWrapper({
            search,
            mocks: {
                $route: { query: { page: 1, limit: 25 }, meta: { $module: { icon: 'regular-content' } } },
            },
        });
        await flushPromises();

        // eslint-disable-next-line sw-test-rules/no-vm-access -- the failing load rejects, a UI trigger would leave that unhandled
        await expect(wrapper.vm.getList()).rejects.toThrow('Network Error');

        expect(wrapper.find('sw-entity-listing-stub').attributes('is-loading')).toBe('false');
    });

    describe('when an app reports changes', () => {
        const copilot = { name: 'Copilot', baseUrl: 'https://app.example', permissions: {}, type: 'app' };
        const promotions = (...names) =>
            Object.assign(
                names.map((name) => ({ id: name, name })),
                { total: 30 },
            );
        let search;
        let wrapper;

        async function publish(entity) {
            Shopware.Service('entityChangeService').publish([{ entity, ids: ['summer'], operation: 'upsert' }], copilot);
            await flushPromises();
        }

        beforeEach(async () => {
            search = jest.fn().mockResolvedValueOnce(promotions('summer'));
            wrapper = await createWrapper({
                search,
                mocks: { $route: { query: { page: 2, limit: 10 }, meta: { $module: { icon: 'regular-content' } } } },
                stubs: {
                    'sw-entity-listing': {
                        props: ['dataSource', 'isLoading'],
                        template:
                            '<div class="grid" :data-loading="isLoading"><p v-for="row in dataSource">{{ row.name }}</p></div>',
                    },
                },
            });
            await flushPromises();
        });

        /** @characterization */
        it('reloads the promotions once with the current page and limit', async () => {
            search.mockClear().mockResolvedValueOnce(promotions('summer'));

            await publish('promotion');

            expect(search.mock.calls).toEqual([[expect.objectContaining({ page: 2, limit: 10 })]]);
        });

        /** @characterization */
        it('swaps in the reloaded promotions', async () => {
            search.mockResolvedValueOnce(promotions('summer', 'winter'));

            await publish('promotion');

            expect(wrapper.findAll('.grid p').map((row) => row.text())).toEqual(['summer', 'winter']);
        });

        /** @characterization */
        it('keeps the grid out of the loading state while it reloads', async () => {
            search.mockReturnValueOnce(new Promise(() => {}));

            await publish('promotion');

            expect(wrapper.get('.grid').attributes('data-loading')).toBe('false');
        });

        /** @characterization */
        it('ignores changes to other entity types', async () => {
            search.mockClear();

            await publish('product');

            expect(search).not.toHaveBeenCalled();
        });
    });

    /** @characterization */
    it.activeFeatureFlags(['ENABLE_OPENSEARCH_FOR_ADMIN_API'])(
        'should search promotions by the term when the Admin search uses Elasticsearch',
        async () => {
            Shopware.Context.app.adminEsEnable = true;
            const search = jest.fn(() => Promise.resolve([]));

            await createWrapper({
                search,
                mocks: { $route: { query: { term: 'summer' }, meta: { $module: { icon: 'regular-content' } } } },
            });
            await flushPromises();
            Shopware.Context.app.adminEsEnable = false;

            expect(search).toHaveBeenCalledWith(expect.objectContaining({ term: 'summer' }));
        },
    );

    it('should disable create button when privilege not available', async () => {
        global.activeAclRoles = [];

        const wrapper = await createWrapper();
        const smartBarButton = wrapper.find('.sw-promotion-v2-list__smart-bar-button-add');

        expect(smartBarButton.exists()).toBeTruthy();
        expect(smartBarButton.attributes('disabled')).toBeDefined();
    });

    it('should enable create button when privilege available', async () => {
        global.activeAclRoles = ['promotion.creator'];

        const wrapper = await createWrapper();
        const smartBarButton = wrapper.find('.sw-promotion-v2-list__smart-bar-button-add');

        expect(smartBarButton.exists()).toBeTruthy();
        expect(smartBarButton.attributes().disabled).toBeFalsy();
    });

    it('should disable editing of entries when privilege not set', async () => {
        global.activeAclRoles = [];

        const wrapper = await createWrapper();

        await wrapper.setData({
            isLoading: false,
            total: 2,
        });

        const element = wrapper.find('sw-entity-listing-stub');

        expect(element.exists()).toBeTruthy();
        expect(element.attributes()['allow-edit']).toBeUndefined();
        expect(element.attributes()['allow-view']).toBeUndefined();
        expect(element.attributes()['show-selection']).toBeUndefined();
        expect(element.attributes()['allow-inline-edit']).toBeUndefined();
    });

    it('should enable editing of entries when privilege is set', async () => {
        global.activeAclRoles = ['promotion.viewer', 'promotion.editor'];

        const wrapper = await createWrapper();

        await wrapper.setData({
            isLoading: false,
            total: 2,
        });

        const element = wrapper.find('sw-entity-listing-stub');

        expect(element.exists()).toBeTruthy();
        expect(element.attributes()['allow-edit']).toBeTruthy();
        expect(element.attributes()['allow-view']).toBeTruthy();
        expect(element.attributes()['show-selection']).toBeUndefined();
        expect(element.attributes()['allow-inline-edit']).toBeTruthy();
    });

    it('should enable deletion of entries when privilege is set', async () => {
        global.activeAclRoles = ['promotion.viewer', 'promotion.editor', 'promotion.deleter'];

        const wrapper = await createWrapper();

        await wrapper.setData({
            isLoading: false,
            total: 2,
        });

        const element = wrapper.find('sw-entity-listing-stub');

        expect(element.exists()).toBeTruthy();
        expect(element.attributes()['allow-edit']).toBeTruthy();
        expect(element.attributes()['allow-view']).toBeTruthy();
        expect(element.attributes()['show-selection']).toBeTruthy();
        expect(element.attributes()['allow-inline-edit']).toBeTruthy();
    });

    it('should add query score to the criteria', async () => {
        global.activeAclRoles = [];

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
        global.activeAclRoles = [];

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
        global.activeAclRoles = [];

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
        global.activeAclRoles = [];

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
        expect(wrapper.find('.mt-empty-state__description').text()).toBe('sw-empty-state.messageNoResultSubline');
        expect(wrapper.find('sw-entity-listing-stub').exists()).toBeFalsy();
        expect(wrapper.vm.entitySearchable).toBe(false);

        wrapper.vm.searchRankingService.getSearchFieldsByEntity.mockRestore();
    });

    it('should duplicate promotion and navigate to the new promotion detail page', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const referencePromotion = {
            id: 'reference-promotion-id',
            name: 'Reference Promotion',
        };

        await wrapper.vm.onDuplicatePromotion(referencePromotion);

        expect(wrapper.vm.promotionRepository.clone).toHaveBeenCalledWith(
            'reference-promotion-id',
            {
                overwrites: {
                    name: 'Reference Promotion global.default.copy',
                    code: null,
                    useCodes: false,
                    useIndividualCodes: false,
                    individualCodePattern: '',
                    individualCodes: null,
                    active: false,
                },
            },
            Shopware.Context.api,
        );

        expect(wrapper.vm.$router.push).toHaveBeenCalledWith({
            name: 'sw.promotion.v2.detail',
            params: { id: 'new-promotion-id' },
        });
    });

    it('should return correct tooltip for delete button', async () => {
        const wrapper = await createWrapper();

        const promotionWithOrders = { orderCount: 1 };
        const promotionWithoutOrders = { orderCount: 0 };

        const tooltipWithOrders = wrapper.vm.deleteDisabledTooltip(promotionWithOrders);
        expect(tooltipWithOrders).toEqual({
            showDelay: 300,
            message: 'sw-promotion-v2.list.deleteDisabledToolTip',
            disabled: false,
        });

        const tooltipWithoutOrders = wrapper.vm.deleteDisabledTooltip(promotionWithoutOrders);
        expect(tooltipWithoutOrders).toEqual({
            showDelay: 300,
            message: 'sw-promotion-v2.list.deleteDisabledToolTip',
            disabled: true,
        });
    });

    /**
     * Promotions used in orders could still be deleted via bulk delete.
     * @regression
     * @see https://github.com/shopware/shopware/pull/12108
     */
    it('should disable bulk delete with undeletable promotions', async () => {
        const wrapper = await createWrapper();

        const promotionWithOrders = { orderCount: 1 };
        const promotionWithoutOrders = { orderCount: 0 };

        wrapper.vm.updateSelection({ 0: promotionWithoutOrders });
        await flushPromises();
        expect(wrapper.find('sw-entity-listing-stub').attributes()['allow-delete']).toBe('true');

        wrapper.vm.updateSelection({ 0: promotionWithoutOrders, 1: promotionWithOrders });
        await flushPromises();
        expect(wrapper.find('sw-entity-listing-stub').attributes()['allow-delete']).toBe('false');
    });
});
