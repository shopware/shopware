/**
 * @sw-package checkout
 */
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import type { EntityChange } from 'src/app/service/entity-change.service';

type Promotion = { id: string; name: string; orderCount?: number };
type PromotionSearchResult = Promotion[] & { total: number };

const promotionSearch = jest.fn<Promise<PromotionSearchResult>, [{ page: number; limit: number }]>();
const promotionClone = jest.fn<Promise<{ id: string }>, []>();
const router = {
    replace: jest.fn<void, [{ query: object }]>(),
    push: jest.fn(),
    resolve: () => ({ fullPath: '/sw/promotion/v2/index' }),
    currentRoute: { value: { query: {} } },
};

function searchResult(...names: string[]): PromotionSearchResult {
    return Object.assign(
        names.map((name) => ({ id: `${name}-id`, name })),
        { total: 30 },
    );
}

// Returns the function that lets the held search finish with its result.
function holdNextSearch(): (result: PromotionSearchResult) => Promise<void> {
    let finish: (result: PromotionSearchResult) => void = () => {};
    promotionSearch.mockImplementationOnce(
        () =>
            new Promise((resolve) => {
                finish = resolve;
            }),
    );

    return async (result) => {
        finish(result);
        await flushPromises();
    };
}

async function createWrapper(query = {}) {
    return shallowMount(await wrapTestComponent('sw-promotion-v2-list', { sync: true }), {
        global: {
            stubs: {
                'sw-page': { template: '<div><slot name="content" /><slot name="sidebar" /></div>' },
                'sw-sidebar': { template: '<div><slot /></div>' },
                'sw-sidebar-item': { emits: ['click'], template: '<button @click="$emit(\'click\')" />' },
                'sw-entity-listing': await wrapTestComponent('sw-entity-listing', { sync: true }),
            },
            mocks: {
                $router: router,
                $route: { name: 'sw.promotion.v2.index', query: { page: 2, limit: 10, ...query }, meta: { $module: {} } },
            },
            provide: {
                repositoryFactory: {
                    create: () => ({
                        entityName: 'promotion',
                        search: promotionSearch,
                        clone: promotionClone,
                        save: () => Promise.resolve(),
                    }),
                },
                searchRankingService: { isValidTerm: () => false },
                acl: { can: () => true },
            },
        },
    });
}

describe('src/module/sw-promotion-v2/page/sw-promotion-v2-list load', () => {
    let wrapper: VueWrapper;

    // The rows the page hands to its grid, not the ones the grid reloads itself after an inline edit.
    const rowNames = () =>
        (wrapper.findComponent('.sw-data-grid') as VueWrapper<ComponentPublicInstance<{ dataSource: Promotion[] }>>)
            .props('dataSource')
            .map((promotion) => promotion.name);
    // While the grid loads, it shows a skeleton instead of its rows.
    const showsRows = () => wrapper.find('tbody.sw-data-grid__body').exists();

    async function refresh(): Promise<void> {
        await wrapper.get('[title="sw-promotion-v2.list.titleSidebarItemRefresh"]').trigger('click');
        await flushPromises();
    }

    async function publish(change: EntityChange): Promise<void> {
        Shopware.Service('entityChangeService').publish([change], {
            name: 'Copilot',
            baseUrl: 'https://app.example',
            permissions: {},
            type: 'app',
        });
        await flushPromises();
    }

    beforeEach(async () => {
        promotionSearch.mockReset();
        promotionClone.mockReset();
        router.replace.mockReset();

        promotionSearch.mockResolvedValueOnce(searchResult('summer'));
        wrapper = await createWrapper();
        await flushPromises();
    });

    const promotionChange: EntityChange = { entity: 'promotion', ids: ['summer-id'], operation: 'upsert' };

    describe('when an app reports changes', () => {
        /** @characterization */
        it('reloads the promotions once with the current search term, sorting and page', async () => {
            wrapper.unmount();
            promotionSearch.mockResolvedValue(searchResult('summer'));
            wrapper = await createWrapper({ term: 'summer', sortBy: 'name', sortDirection: 'ASC' });
            await flushPromises();
            promotionSearch.mockClear();

            await publish(promotionChange);

            expect(promotionSearch.mock.calls).toEqual([
                [
                    expect.objectContaining({
                        page: 2,
                        limit: 10,
                        term: 'summer',
                        sortings: [expect.objectContaining({ field: 'name', order: 'ASC' })] as unknown,
                    }),
                ],
            ]);
        });

        /** @characterization */
        it('goes back one page when deletions empty the current page', async () => {
            promotionSearch
                .mockResolvedValueOnce(Object.assign(searchResult(), { total: 10 }))
                .mockResolvedValueOnce(searchResult('winter'));

            await publish({ entity: 'promotion', ids: ['summer-id'], operation: 'delete' });

            expect(router.replace.mock.lastCall?.[0]).toMatchObject({ query: { page: 1, limit: 10 } });
        });

        /** @characterization */
        it('allows the bulk delete again once an app deletes the selected promotion that has orders', async () => {
            promotionSearch.mockResolvedValueOnce(
                Object.assign([{ id: 'summer-id', name: 'summer', orderCount: 3 }, ...searchResult('winter')], {
                    total: 30,
                }),
            );
            await refresh();
            const [summerCheckbox, winterCheckbox] = wrapper.findAll('.sw-data-grid__body .mt-field__checkbox input');
            await summerCheckbox.setValue(true);
            await winterCheckbox.setValue(true);
            promotionSearch.mockResolvedValueOnce(searchResult('winter'));

            await publish({ entity: 'promotion', ids: ['summer-id'], operation: 'delete' });

            expect(wrapper.find('.sw-data-grid__bulk .link-danger').exists()).toBe(true);
        });

        /** @characterization */
        it('swaps in the reloaded promotions', async () => {
            promotionSearch.mockResolvedValueOnce(searchResult('summer', 'winter'));

            await publish(promotionChange);

            expect(rowNames()).toEqual(['summer', 'winter']);
        });

        /** @characterization */
        it('keeps the grid out of the loading state while it reloads', async () => {
            promotionSearch.mockReturnValueOnce(new Promise(() => {}));

            await publish(promotionChange);

            expect(showsRows()).toBe(true);
        });

        /** @characterization */
        it('ignores changes to other entity types', async () => {
            promotionSearch.mockClear();

            await publish({ entity: 'product', ids: ['shirt-id'], operation: 'upsert' });

            expect(promotionSearch).not.toHaveBeenCalled();
        });
    });

    describe('when a reload overlaps a load the merchant started', () => {
        /** @characterization */
        it('keeps the rows of the later load when the earlier reload finishes last', async () => {
            const finishReload = holdNextSearch();
            await publish(promotionChange);
            promotionSearch.mockResolvedValueOnce(searchResult('winter'));
            await refresh();

            await finishReload(searchResult('summer'));

            expect(rowNames()).toEqual(['winter']);
        });

        /** @characterization */
        it('keeps the loading state of the later load when the earlier reload finishes first', async () => {
            const finishReload = holdNextSearch();
            await publish(promotionChange);
            holdNextSearch();
            await refresh();

            await finishReload(searchResult('summer'));

            expect(showsRows()).toBe(false);
        });

        /** @characterization */
        it('lets the earlier load write its rows when the later reload fails', async () => {
            const finishLoad = holdNextSearch();
            await refresh();
            jest.spyOn(Shopware.Utils.debug, 'error').mockImplementationOnce(() => {});
            promotionSearch.mockRejectedValueOnce(new Error('Network Error'));
            await publish(promotionChange);

            await finishLoad(searchResult('winter'));

            expect(rowNames()).toEqual(['winter']);
        });
    });

    /** @characterization */
    it('duplicates a promotion only once at a time, even when a reload finishes meanwhile', async () => {
        promotionClone.mockReturnValue(new Promise(() => {}));
        const duplicate = async () => {
            const [duplicateItem] = wrapper
                .findAll('sw-context-menu-item')
                .filter((item) => item.text() === 'global.default.duplicate');
            await duplicateItem.trigger('click');
        };
        await duplicate();
        promotionSearch.mockResolvedValueOnce(searchResult('summer', 'winter'));
        await publish(promotionChange);

        await duplicate();

        expect(promotionClone).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it('goes back one page after an inline edit when deletions emptied its page', async () => {
        await wrapper.get('.sw-data-grid__cell--name').trigger('dblclick');
        promotionSearch.mockResolvedValue(Object.assign(searchResult(), { total: 10 }));
        await publish({ entity: 'promotion', ids: ['summer-id'], operation: 'delete' });

        await wrapper.get('.sw-data-grid__inline-edit-save').trigger('click');
        await flushPromises();

        expect(router.replace.mock.lastCall?.[0]).toMatchObject({ query: { page: 1, limit: 10 } });
    });

    describe('while a row is in inline edit', () => {
        beforeEach(async () => {
            await wrapper.get('.sw-data-grid__cell--name').trigger('dblclick');
            promotionSearch.mockResolvedValueOnce(searchResult('summer', 'winter'));
            await publish(promotionChange);
        });

        /** @characterization */
        it('keeps the rows when an app reports changes', () => {
            expect(rowNames()).toEqual(['summer']);
        });

        /** @characterization */
        it('reloads the rows once the edit is saved', async () => {
            promotionSearch.mockResolvedValue(searchResult('summer', 'winter'));

            await wrapper.get('.sw-data-grid__inline-edit-save').trigger('click');
            await flushPromises();

            expect(rowNames()).toEqual(['summer', 'winter']);
        });

        /** @characterization */
        it('reloads the rows once the edit is cancelled', async () => {
            promotionSearch.mockResolvedValue(searchResult('summer', 'winter'));

            await wrapper.get('.sw-data-grid__inline-edit-cancel').trigger('click');
            await flushPromises();

            expect(rowNames()).toEqual(['summer', 'winter']);
        });

        /** @characterization */
        it('reloads for changes that apps report during the reload after the edit only once it finished', async () => {
            // The grid searches on its own after the save, then the page reloads.
            promotionSearch.mockResolvedValueOnce(searchResult('summer', 'winter'));
            const finishReload = holdNextSearch();
            await wrapper.get('.sw-data-grid__inline-edit-save').trigger('click');
            await flushPromises();
            const searches = promotionSearch.mock.calls.length;
            promotionSearch.mockResolvedValue(searchResult('summer'));

            await publish(promotionChange);
            expect(promotionSearch).toHaveBeenCalledTimes(searches);

            await finishReload(searchResult('summer', 'winter'));
            expect(promotionSearch).toHaveBeenCalledTimes(searches + 1);
        });
    });
});
