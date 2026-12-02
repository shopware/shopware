/**
 * @sw-package framework
 */
import 'src/app/mixin/listing.mixin';
import { mount, config } from '@vue/test-utils';
import { createRouter, createMemoryHistory } from 'vue-router';

async function createWrapper({ defaultData = {}, methods = { getList() {} } } = {}) {
    delete config.global.mocks.$router;
    delete config.global.mocks.$route;

    const router = createRouter({
        routes: [
            {
                name: 'sw.product.index',
                path: '/sw/product/index',
                component: { template: '<div></div>' },
            },
        ],
        history: createMemoryHistory(),
    });

    await router.push({ name: 'sw.product.index' });

    const wrapper = mount(
        {
            template: `
                <div>
                    <button class="search-shirt" @click="onSearch('shirt')"></button>
                    <button class="search-empty" @click="onSearch('')"></button>
                    <span class="term">{{ term }}</span>
                </div>
            `,
            mixins: [Shopware.Mixin.getByName('listing')],
            data() {
                return { ...defaultData };
            },
            methods,
        },
        {
            global: {
                plugins: [router],
                provide: {
                    searchRankingService: {
                        isValidTerm: (term) => term && term.trim().length >= 1,
                    },
                },
            },
        },
    );

    await flushPromises();

    return { wrapper, router };
}

function trackList() {
    const listParams = [];

    return {
        listParams,
        methods: {
            getList() {
                listParams.push({ term: this.term, page: this.page });
            },
        },
    };
}

describe('src/app/mixin/listing.mixin.ts search', () => {
    it('should keep the route and the forward history on an empty search after the browser went back', async () => {
        const { wrapper, router } = await createWrapper();

        await wrapper.find('.search-shirt').trigger('click');
        await flushPromises();

        router.back();
        await flushPromises();

        const pathAfterBack = router.currentRoute.value.fullPath;

        await wrapper.find('.search-empty').trigger('click');
        await flushPromises();

        expect(router.currentRoute.value.fullPath).toBe(pathAfterBack);

        router.forward();
        await flushPromises();

        expect(router.currentRoute.value.query.term).toBe('shirt');
        expect(wrapper.find('.term').text()).toBe('shirt');
    });

    it('should clear a set term on an empty search', async () => {
        const { wrapper, router } = await createWrapper();

        await wrapper.find('.search-shirt').trigger('click');
        await flushPromises();

        await wrapper.find('.search-empty').trigger('click');
        await flushPromises();

        expect(wrapper.find('.term').text()).toBe('');
        expect(router.currentRoute.value.query.term).toBe('');
    });

    it('should reset term and page when the same route is opened again without a query', async () => {
        const { listParams, methods } = trackList();
        const { router } = await createWrapper({ methods });

        await router.push({
            name: 'sw.product.index',
            query: { page: 3, limit: 25, term: 'old search value' },
        });
        await flushPromises();

        expect(listParams.at(-1)).toEqual({ term: 'old search value', page: 3 });

        await router.push({ name: 'sw.product.index' });
        await flushPromises();

        expect(listParams.at(-1)).toEqual({ term: '', page: 1 });
        expect(router.currentRoute.value.query.term).toBe('');
        expect(router.currentRoute.value.query.page).toBe('1');
    });

    it('should leave the term untouched when the same route is opened again without a query or a term', async () => {
        const { listParams, methods } = trackList();
        const { router } = await createWrapper({ methods });

        await router.push({
            name: 'sw.product.index',
            query: { page: 3, limit: 25 },
        });
        await flushPromises();

        expect(listParams.at(-1)).toEqual({ term: undefined, page: 3 });

        await router.push({ name: 'sw.product.index' });
        await flushPromises();

        expect(listParams.at(-1)).toEqual({ term: undefined, page: 1 });
        expect(router.currentRoute.value.query.page).toBe('1');
        expect(router.currentRoute.value.fullPath).not.toContain('term=');
    });

    it('should clear the term when the browser goes back to the same route without a term', async () => {
        const { listParams, methods } = trackList();
        const { router } = await createWrapper({ methods });

        expect(router.currentRoute.value.query.term).toBeUndefined();

        await router.push({
            name: 'sw.product.index',
            query: { ...router.currentRoute.value.query, term: 'shirt' },
        });
        await flushPromises();

        expect(listParams.at(-1)).toEqual({ term: 'shirt', page: 1 });

        router.back();
        await flushPromises();

        expect(router.currentRoute.value.query.term).toBeUndefined();
        expect(listParams.at(-1)).toEqual({ term: '', page: 1 });
    });

    it('should keep the term when the browser goes back to the same route with the term', async () => {
        const { listParams, methods } = trackList();
        const { router } = await createWrapper({ methods });

        await router.push({
            name: 'sw.product.index',
            query: { ...router.currentRoute.value.query, term: 'shirt' },
        });
        await flushPromises();
        await router.push({
            name: 'sw.product.index',
            query: { ...router.currentRoute.value.query, page: 2 },
        });
        await flushPromises();

        expect(listParams.at(-1)).toEqual({ term: 'shirt', page: 2 });

        router.back();
        await flushPromises();

        expect(router.currentRoute.value.query.term).toBe('shirt');
        expect(listParams.at(-1)).toEqual({ term: 'shirt', page: 1 });
    });

    it('should keep a default term on creation and the page and term on a direct resetListing call', async () => {
        let listing;
        const { router } = await createWrapper({
            defaultData: { term: 'foo' },
            methods: {
                getList() {
                    listing = this;
                },
            },
        });

        expect(listing.term).toBe('foo');
        expect(router.currentRoute.value.query.term).toBe('foo');

        await router.push({ name: 'sw.product.index', query: { page: 3, limit: 25, term: 'shirt' } });
        await flushPromises();
        listing.resetListing();
        await flushPromises();

        expect({ term: listing.term, page: listing.page }).toEqual({ term: 'shirt', page: 3 });
        expect(router.currentRoute.value.query).toMatchObject({ term: 'shirt', page: '3' });
    });
});
