/**
 * @sw-package framework
 */
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, reactive } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import { useListingRefetch } from './refetch-on-entity-change.helper';

const productChange: EntityChange = { entity: 'product', ids: ['product-id'], operation: 'upsert' };

describe('src/app/helper/refetch-on-entity-change.helper', () => {
    // The pages the list page loads, and the totals it gets: 100 rows, unless a test sets another total.
    const search = jest.fn<Promise<number>, [{ silent: true }, number]>();
    let unmount = (): void => {};

    beforeEach(() => {
        search.mockReset().mockResolvedValue(100);
    });

    afterEach(() => {
        unmount();
    });

    // A list page on page 2 of 25 rows each.
    async function openListPage({ page = 2, disableRouteParams = false } = {}) {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/list', component: { render: () => null } }],
        });
        await router.push({ path: '/list', query: { page: String(page), limit: '25', term: 'shirt' } });
        const listing = reactive({
            page,
            limit: 25,
            total: 100,
            disableRouteParams,
            refetchWritesRoute: false,
            get maxPage(): number {
                return Math.ceil(this.total / this.limit);
            },
            async getList(options: { silent: true }) {
                this.total = await search(options, this.page);
            },
        });
        const wrapper = mount(
            defineComponent({
                setup() {
                    useListingRefetch('product', listing, router);

                    return () => h('div');
                },
            }),
        );
        unmount = () => wrapper.unmount();
        await flushPromises();

        return { router, unmount };
    }

    async function publish(changes: EntityChange[]): Promise<void> {
        Shopware.Service('entityChangeService').publish(changes, {
            name: 'Copilot',
            baseUrl: 'https://app.example',
            permissions: {},
            type: 'app',
        });
        await flushPromises();
    }

    function holdSearches(): () => void {
        const finishers: Array<() => void> = [];
        search.mockImplementation(() => new Promise((resolve) => finishers.push(() => resolve(100))));

        return () => finishers.shift()?.();
    }

    /** @characterization */
    it('should refetch the current page silently once per message about its entity', async () => {
        await openListPage();

        await publish([productChange, { ...productChange, ids: ['other-id'] }]);
        await publish([{ ...productChange, entity: 'category' }]);

        expect(search.mock.calls).toEqual([[{ silent: true }, 2]]);
    });

    /** @characterization */
    it('should follow a running refetch with exactly one more, however many messages arrive meanwhile', async () => {
        await openListPage();
        const finishSearch = holdSearches();

        await publish([productChange]);
        await publish([productChange]);
        await publish([productChange]);
        finishSearch();
        await flushPromises();
        finishSearch();
        await flushPromises();

        expect(search).toHaveBeenCalledTimes(2);
    });

    /** @characterization */
    it('should log a failed refetch and keep refetching', async () => {
        const consoleError = jest.spyOn(console, 'error').mockImplementation();
        await openListPage();
        const failure = new Error('search failed');
        search.mockRejectedValueOnce(failure);

        await publish([productChange]);
        await publish([productChange]);

        expect(consoleError).toHaveBeenCalledWith(expect.any(String), failure);
        expect(search).toHaveBeenCalledTimes(2);
    });

    /** @characterization */
    it('should stop listening and drop a queued refetch when the page unmounts', async () => {
        const page = await openListPage();
        const finishSearch = holdSearches();

        await publish([productChange]);
        await publish([productChange]);
        page.unmount();
        finishSearch();
        await publish([productChange]);

        expect(search).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it('should go back one page silently and write it into the route when deletions empty the current page', async () => {
        const { router } = await openListPage();
        search.mockResolvedValueOnce(25);

        await publish([{ ...productChange, operation: 'delete' }]);

        expect(search.mock.calls).toEqual([
            [{ silent: true }, 2],
            [{ silent: true }, 1],
        ]);
        expect(router.currentRoute.value.query).toEqual({ page: '1', limit: '25', term: 'shirt' });
    });

    /** @characterization */
    it('should run a refetch that arrives while going back one page after it', async () => {
        await openListPage();
        search.mockResolvedValueOnce(25);
        const finishSearch = holdSearches();

        await publish([{ ...productChange, operation: 'delete' }]);
        await publish([productChange]);
        expect(search.mock.lastCall).toEqual([{ silent: true }, 1]);

        finishSearch();
        await flushPromises();

        expect(search).toHaveBeenCalledTimes(3);
    });

    /** @characterization */
    it('should go back one page without touching the route when the listing keeps its state out of the route', async () => {
        const { router } = await openListPage({ disableRouteParams: true });
        search.mockResolvedValueOnce(25);

        await publish([{ ...productChange, operation: 'delete' }]);

        expect(search.mock.lastCall).toEqual([{ silent: true }, 1]);
        expect(router.currentRoute.value.query.page).toBe('2');
    });

    /** @characterization */
    it('should stay on the first page when it comes back empty', async () => {
        await openListPage({ page: 1 });
        search.mockResolvedValueOnce(0);

        await publish([{ ...productChange, operation: 'delete' }]);

        expect(search).toHaveBeenCalledTimes(1);
    });
});
