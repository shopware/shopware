/**
 * @sw-package framework
 */
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, reactive } from 'vue';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';
import useDetailPageEntityChange from './use-detail-page-entity-change';

const copilot: Extension = { name: 'SwagCopilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' };

function publish(changes: EntityChange[]): void {
    Shopware.Service('entityChangeService').publish(changes, copilot);
}

async function openDetailPage(reload = jest.fn(() => Promise.resolve())) {
    const page = reactive({ id: 'product-1', isSaving: false, hasUnsavedChanges: false });
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { name: 'sw.product.index', path: '/product/index', component: { render: () => h('div') } },
            {
                name: 'sw.product.detail',
                path: '/product/detail/:id',
                component: defineComponent({
                    created() {
                        useDetailPageEntityChange({
                            entity: 'product',
                            getId: () => page.id,
                            reload,
                            hasUnsavedChanges: () => page.hasUnsavedChanges,
                            isSaving: () => page.isSaving,
                            listingRoute: { name: 'sw.product.index' },
                        });
                    },
                    render: () => h('div'),
                }),
            },
        ],
    });

    await router.push({ name: 'sw.product.detail', params: { id: page.id } });
    const wrapper = mount({ render: () => h(RouterView) }, { global: { plugins: [router] } });
    await flushPromises();

    return { page, reload, router, wrapper };
}

describe('src/app/composables/use-detail-page-entity-change', () => {
    /** @characterization */
    it('should reload the page when its record changes', async () => {
        const { reload } = await openDetailPage();

        publish([{ entity: 'product', ids: ['product-1'], operation: 'upsert' }]);
        await flushPromises();

        expect(reload).toHaveBeenCalled();
    });

    /** @characterization */
    it('should ignore changes to other records and other entities', async () => {
        const { reload } = await openDetailPage();

        publish([
            { entity: 'product', ids: ['product-2'], operation: 'upsert' },
            { entity: 'category', ids: ['product-1'], operation: 'upsert' },
        ]);
        await flushPromises();

        expect(reload).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should ignore changes while the page has no record', async () => {
        const { page, reload } = await openDetailPage();
        page.id = '';

        publish([{ entity: 'product', ids: [''], operation: 'upsert' }]);
        await flushPromises();

        expect(reload).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should wait for a running save before it checks for unsaved edits', async () => {
        const { page, reload } = await openDetailPage();
        page.isSaving = true;
        page.hasUnsavedChanges = true;

        publish([{ entity: 'product', ids: ['product-1'], operation: 'upsert' }]);
        await flushPromises();
        expect(reload).not.toHaveBeenCalled();

        page.hasUnsavedChanges = false;
        page.isSaving = false;
        await flushPromises();

        expect(reload).toHaveBeenCalled();
    });

    /** @characterization */
    it('should stop listening when the page unmounts', async () => {
        const { reload, router } = await openDetailPage();
        await router.push({ name: 'sw.product.index' });

        publish([{ entity: 'product', ids: ['product-1'], operation: 'upsert' }]);
        await flushPromises();

        expect(reload).not.toHaveBeenCalled();
    });
});
