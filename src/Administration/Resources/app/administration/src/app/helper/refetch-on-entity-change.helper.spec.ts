/**
 * @sw-package framework
 */
import 'src/app/mixin/listing.mixin';
import { config, flushPromises, mount } from '@vue/test-utils';
import { defineComponent } from 'vue';
import { createRouter, createWebHashHistory } from 'vue-router';
import type { LocationQueryRaw } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';
import useListing from 'src/app/composables/use-listing';
import type { UseListingReturn } from 'src/app/composables/use-listing';

type LoadOptions = { silent?: boolean } | undefined;
type ListingState = { page: number; term?: string; sortBy: string | null };
type ListingSetup = { refetchOnChangeOf?: string; search: jest.Mock<Promise<number>, [LoadOptions, ListingState]> };

const copilot: Extension = { name: 'Copilot', baseUrl: 'https://app.example', permissions: {}, type: 'app' };
const productChange: EntityChange = { entity: 'product', ids: ['product-id'], operation: 'upsert' };
const currentQuery: LocationQueryRaw = { page: '2', limit: '25', term: 'shirt', sortBy: 'name', sortDirection: 'DESC' };

// A list page whose data source gets the load options and the listing state, and resolves with the total.
function mixinPage({ refetchOnChangeOf, search }: ListingSetup) {
    return defineComponent({
        template: '<div></div>',
        mixins: [Shopware.Mixin.getByName('listing')],
        data() {
            return refetchOnChangeOf ? { refetchOnChangeOf } : {};
        },
        methods: {
            async getList(options?: LoadOptions) {
                this.total = await search(options, { page: this.page, term: this.term, sortBy: this.sortBy });
            },
        },
    });
}

function composablePage({ refetchOnChangeOf, search }: ListingSetup) {
    return defineComponent({
        template: '<div></div>',
        setup() {
            const listing: UseListingReturn = useListing({
                refetchOnChangeOf,
                async getList(options) {
                    const { page, term, sortBy } = listing;
                    listing.total.value = await search(options, {
                        page: page.value,
                        term: term.value,
                        sortBy: sortBy.value,
                    });
                },
            });

            return {};
        },
    });
}

describe.each([
    ['listing mixin', mixinPage],
    ['useListing composable', composablePage],
])('refetch on entity change through the %s', (_, page) => {
    let unmount = (): void => {};

    beforeAll(() => {
        delete config.global.mocks.$router;
        delete config.global.mocks.$route;
    });

    afterEach(() => {
        unmount();
    });

    async function mountListing(setup: Partial<ListingSetup> = {}, query: LocationQueryRaw = currentQuery) {
        const search = setup.search ?? jest.fn<Promise<number>, [LoadOptions, ListingState]>(() => Promise.resolve(100));
        const router = createRouter({
            history: createWebHashHistory(),
            routes: [{ name: 'sw.product.index', path: '/sw/product/index', component: page({ ...setup, search }) }],
        });
        await router.push({ name: 'sw.product.index', query });

        const wrapper = mount(
            { template: '<router-view />' },
            {
                global: { plugins: [router], provide: { searchRankingService: {} } },
            },
        );
        let mounted = true;
        unmount = () => {
            if (mounted) {
                wrapper.unmount();
                mounted = false;
            }
        };
        await flushPromises();
        search.mockClear();

        return { search, router };
    }

    async function publish(changes: EntityChange[]): Promise<void> {
        Shopware.Service('entityChangeService').publish(changes, copilot);
        await flushPromises();
    }

    /** @characterization */
    it('should refetch once per message with the current criteria', async () => {
        const { search } = await mountListing({ refetchOnChangeOf: 'product' });

        await publish([productChange, { ...productChange, ids: ['other-id'] }]);

        expect(search).toHaveBeenCalledTimes(1);
        expect(search.mock.lastCall?.[1]).toEqual({ page: 2, term: 'shirt', sortBy: 'name' });
    });

    /** @characterization */
    it('should mark the refetch as silent, so the page can keep its rows', async () => {
        const { search } = await mountListing({ refetchOnChangeOf: 'product' });

        await publish([productChange]);

        expect(search.mock.lastCall?.[0]).toEqual({ silent: true });
    });

    /** @characterization */
    it('should ignore changes to other entity types', async () => {
        const { search } = await mountListing({ refetchOnChangeOf: 'product' });

        await publish([{ ...productChange, entity: 'category' }]);

        expect(search).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should not refetch a listing that does not declare its entity', async () => {
        const { search } = await mountListing();

        await publish([productChange]);

        expect(search).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should follow a running refetch with exactly one more, however many messages arrive meanwhile', async () => {
        const { search } = await mountListing({ refetchOnChangeOf: 'product' });
        const finishRefetches: Array<() => void> = [];
        search.mockImplementation(() => new Promise((resolve) => finishRefetches.push(() => resolve(100))));

        await publish([productChange]);
        await publish([productChange]);
        await publish([productChange]);
        await publish([productChange]);
        finishRefetches.shift()?.();
        await flushPromises();
        finishRefetches.shift()?.();
        await flushPromises();

        expect(search).toHaveBeenCalledTimes(2);
    });

    /** @characterization */
    it('should stop listening when it unmounts', async () => {
        const { search } = await mountListing({ refetchOnChangeOf: 'product' });

        unmount();
        await publish([productChange]);

        expect(search).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should drop a queued refetch when it unmounts', async () => {
        const { search } = await mountListing({ refetchOnChangeOf: 'product' });
        let finishRefetch = (): void => {};
        search.mockImplementation(() => new Promise((resolve) => (finishRefetch = () => resolve(100))));

        await publish([productChange]);
        await publish([productChange]);
        unmount();
        finishRefetch();
        await flushPromises();

        expect(search).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it('should log a failed refetch and keep refetching', async () => {
        const consoleError = jest.spyOn(console, 'error').mockImplementation();
        const { search } = await mountListing({ refetchOnChangeOf: 'product' });
        const failure = new Error('search failed');
        search.mockRejectedValueOnce(failure);

        await publish([productChange]);
        await publish([productChange]);

        expect(consoleError).toHaveBeenCalledWith(expect.any(String), failure);
        expect(search).toHaveBeenCalledTimes(2);
    });

    /** @characterization */
    it('should go back one page when the refetched page is empty', async () => {
        const { search } = await mountListing({ refetchOnChangeOf: 'product' });
        search.mockResolvedValue(25);

        await publish([{ ...productChange, operation: 'delete' }]);

        expect(search.mock.lastCall?.[1]).toEqual(expect.objectContaining({ page: 1 }));
    });

    /** @characterization */
    it('should stay on the first page when it is empty', async () => {
        const { search } = await mountListing({ refetchOnChangeOf: 'product' }, { ...currentQuery, page: '1' });
        search.mockResolvedValue(0);

        await publish([{ ...productChange, operation: 'delete' }]);

        expect(search).toHaveBeenCalledTimes(1);
    });
});
