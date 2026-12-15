/**
 * @sw-package framework
 */
import 'src/app/mixin/listing.mixin';
import { config, flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { defineComponent } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import type { Router } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';

type Load = { silent?: boolean; page: number; term?: string; sortBy: string | null };

const productChange: EntityChange = { entity: 'product', ids: ['product-id'], operation: 'upsert' };

describe('src/app/mixin/listing.mixin refetch on entity changes', () => {
    let wrapper: VueWrapper;
    let router: Router;
    // The loads of the list page, and the totals it gets: 100 rows, unless a test sets another total.
    const search = jest.fn<Promise<number>, [Load]>();

    beforeAll(() => {
        delete config.global.mocks.$router;
        delete config.global.mocks.$route;
    });

    afterEach(() => {
        wrapper.unmount();
    });

    async function openListPage(refetchOnChangeOf?: string): Promise<void> {
        const listPage = defineComponent({
            template: '<div></div>',
            mixins: [Shopware.Mixin.getByName('listing')],
            data: () => (refetchOnChangeOf ? { refetchOnChangeOf } : {}),
            methods: {
                async getList(options?: { silent?: boolean }) {
                    this.total = await search({ ...options, page: this.page, term: this.term, sortBy: this.sortBy });
                },
            },
        });
        router = createRouter({
            history: createMemoryHistory(),
            routes: [{ name: 'sw.product.index', path: '/sw/product/index', component: listPage }],
        });
        await router.push({ name: 'sw.product.index', query: { page: '2', limit: '25', term: 'shirt', sortBy: 'name' } });
        wrapper = mount(
            { template: '<router-view />' },
            { global: { plugins: [router], provide: { searchRankingService: {} } } },
        );
        await flushPromises();
        search.mockReset().mockResolvedValue(100);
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

    /** @characterization */
    it('should refetch silently with its current criteria when an app changes the entity it lists', async () => {
        await openListPage('product');

        await publish(productChange);

        expect(search.mock.calls).toEqual([[{ silent: true, page: 2, term: 'shirt', sortBy: 'name' }]]);
    });

    /** @characterization */
    it('should not refetch when it does not name the entity it lists', async () => {
        await openListPage();

        await publish(productChange);

        expect(search).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should go back one page silently when deletions empty the current page', async () => {
        await openListPage('product');
        search.mockResolvedValue(25);

        await publish({ ...productChange, operation: 'delete' });

        expect(router.currentRoute.value.query.page).toBe('1');
        expect(search.mock.calls).toEqual([
            [expect.objectContaining({ silent: true, page: 2 })],
            [expect.objectContaining({ silent: true, page: 1 })],
        ]);
    });

    /** @characterization */
    it('should load the page a merchant opens while going back one page waits for the router', async () => {
        await openListPage('product');
        search.mockResolvedValue(25);
        router.beforeEach((to) => to.query.page !== '1' || new Promise<boolean>(() => {}));

        await publish({ ...productChange, operation: 'delete' });
        await router.push({ query: { ...router.currentRoute.value.query, page: '3' } });

        expect(search).toHaveBeenLastCalledWith({ page: 3, term: 'shirt', sortBy: 'name' });
    });
});
