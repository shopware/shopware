/**
 * @sw-package framework
 */
import 'src/app/mixin/listing.mixin';
import { mount, config } from '@vue/test-utils';
import { createRouter, createMemoryHistory } from 'vue-router';

async function createWrapper() {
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
            methods: {
                getList() {},
            },
        },
        {
            global: {
                plugins: [router],
                provide: {
                    searchRankingService: {
                        isValidTerm: () => true,
                    },
                },
            },
        },
    );

    await flushPromises();

    return { wrapper, router };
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
});
