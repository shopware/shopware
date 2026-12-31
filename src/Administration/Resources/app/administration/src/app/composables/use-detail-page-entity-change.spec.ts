/**
 * @sw-package framework
 */
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, reactive } from 'vue';
import { createI18n } from 'vue-i18n';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import enSnippets from 'src/app/snippet/en.json';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';
import useDetailPageEntityChange from './use-detail-page-entity-change';

const copilot: Extension = { name: 'SwagCopilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' };
const upsert: EntityChange = { entity: 'product', ids: ['product-1'], operation: 'upsert' };
const deletion: EntityChange = { ...upsert, operation: 'delete' };
const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: enSnippets } });
const testGlobals = global as typeof globalThis & { activeAclRoles: string[] };
let unmount = (): void => {};
/** The ID search of the page's entity, by which the page checks whether a deleted record is gone */
let searchIds: jest.Mock;

function growlNotifications() {
    return Object.values(Shopware.Store.get('notification').growlNotifications);
}

async function publish(changes: EntityChange[]): Promise<void> {
    Shopware.Service('entityChangeService').publish(changes, copilot);
    await flushPromises();
}

function controlledReload() {
    const finishers: Array<() => void> = [];
    const reload = jest.fn(() => new Promise<void>((resolve) => void finishers.push(resolve)));

    return { reload, finish: () => finishers.shift()?.() };
}

async function openDetailPage(reload = jest.fn(() => Promise.resolve()), onDeleted?: () => void) {
    const page = reactive({ id: 'product-1', isSaving: false, hasUnsavedChanges: false, keepsOpen: false });
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { name: 'sw.product.index', path: '/product/index', component: { render: () => h('div') } },
            {
                name: 'sw.product.detail',
                path: '/product/detail/:id',
                component: defineComponent({
                    // Like the Options API detail pages that use it
                    created() {
                        useDetailPageEntityChange({
                            entity: 'product',
                            getId: () => page.id,
                            reload,
                            hasUnsavedChanges: () => page.hasUnsavedChanges,
                            isSaving: () => page.isSaving,
                            onDeleted,
                            listingRoute: { name: 'sw.product.index' },
                        });
                    },
                    beforeRouteLeave: () => !page.keepsOpen,
                    render: () => h('div'),
                }),
            },
        ],
    });

    await router.push({ name: 'sw.product.detail', params: { id: page.id } });
    // The real router instead of the global $router mock of the test setup
    const wrapper = mount(
        { render: () => h(RouterView) },
        { global: { plugins: [router, i18n], mocks: { $router: router } } },
    );
    unmount = () => wrapper.unmount();
    await flushPromises();

    return { page, reload, router };
}

describe('src/app/composables/use-detail-page-entity-change', () => {
    beforeEach(() => {
        testGlobals.activeAclRoles = ['app:read'];
        const apps = { first: () => ({ translated: { label: 'Copilot' } }) };
        searchIds = jest.fn(() => Promise.resolve({ total: 0, data: [] }));
        jest.spyOn(Shopware.Service('repositoryFactory'), 'create').mockImplementation(
            (entity) => (entity === 'app' ? { search: () => apps } : { searchIds }) as never,
        );
        Shopware.Store.get('notification').clearGrowlNotificationsForCurrentUser();
    });

    afterEach(() => {
        unmount();
    });

    /** @characterization */
    it('should reload the page when its record changes', async () => {
        const { reload } = await openDetailPage();

        await publish([upsert]);

        expect(reload).toHaveBeenCalled();
    });

    /** @characterization */
    it('should ignore changes to other records, to other entities and while the page has no record', async () => {
        const { page, reload } = await openDetailPage();

        await publish([
            { ...upsert, ids: ['product-2'] },
            { ...upsert, entity: 'category' },
        ]);
        page.id = '';
        await publish([{ ...upsert, ids: [''] }]);

        expect(reload).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should wait for a running save before it checks for unsaved edits', async () => {
        const { page, reload } = await openDetailPage();
        page.isSaving = true;
        page.hasUnsavedChanges = true;

        await publish([upsert]);
        expect(reload).not.toHaveBeenCalled();

        page.hasUnsavedChanges = false;
        page.isSaving = false;
        await flushPromises();

        expect(reload).toHaveBeenCalled();
    });

    /** @characterization */
    it.each([
        ['without unsaved edits', false],
        ['with unsaved edits', true],
    ])(
        'should leave the next record %s alone when a change of the previous one waited for a save',
        async (_, hasUnsavedChanges) => {
            const { page, reload } = await openDetailPage();
            page.isSaving = true;
            await publish([upsert]);

            page.id = 'product-2';
            page.hasUnsavedChanges = hasUnsavedChanges;
            page.isSaving = false;
            await flushPromises();

            expect({ reloaded: reload.mock.calls.length > 0, notifications: growlNotifications() }).toEqual({
                reloaded: false,
                notifications: [],
            });
        },
    );

    /** @characterization */
    it('should offer a reload in one notification instead of reloading when the merchant has unsaved edits', async () => {
        const { page, reload } = await openDetailPage();
        page.hasUnsavedChanges = true;

        await publish([upsert]);
        await publish([upsert]);
        expect(reload).not.toHaveBeenCalled();
        expect(growlNotifications()).toEqual([
            expect.objectContaining({
                title: 'Changed by Copilot',
                message:
                    'Copilot changed this product. Reload to see the changes; your unsaved edits will be discarded. ' +
                    'If you save instead, your edits overwrite these changes.',
                actions: [expect.objectContaining({ label: 'Reload' })],
            }),
        ]);

        growlNotifications()[0].actions?.[0].method?.();
        await flushPromises();

        expect(reload).toHaveBeenCalled();
    });

    /** @characterization */
    it('should ignore the Reload action of its notification once the page shows another record', async () => {
        const { page, reload } = await openDetailPage();
        page.hasUnsavedChanges = true;
        await publish([upsert]);

        page.id = 'product-2';
        growlNotifications()[0].actions?.[0].method?.();
        await flushPromises();

        expect(reload).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should name no app when it finds no label of the app', async () => {
        testGlobals.activeAclRoles = [];
        await openDetailPage();

        await publish([{ ...upsert, operation: 'delete' }]);

        expect(growlNotifications()).toEqual([
            expect.objectContaining({ title: 'Deleted by an app', message: 'This product was deleted by an app.' }),
        ]);
    });

    /** @characterization */
    it('should tell the merchant who deleted the record and open the listing', async () => {
        const { reload, router } = await openDetailPage();

        await publish([{ ...upsert, operation: 'delete' }]);

        expect(router.currentRoute.value.name).toBe('sw.product.index');
        expect(reload).not.toHaveBeenCalled();
        expect(growlNotifications()).toEqual([
            expect.objectContaining({ title: 'Deleted by Copilot', message: 'This product was deleted by Copilot.' }),
        ]);
    });

    it('should keep unsaved edits and offer a reload when the record an app reported deleted still exists', async () => {
        const { page, reload, router } = await openDetailPage();
        page.hasUnsavedChanges = true;
        searchIds.mockResolvedValue({ total: 1, data: ['product-1'] });

        await publish([deletion]);

        expect(searchIds).toHaveBeenCalledWith(expect.objectContaining({ ids: ['product-1'] }));
        expect(router.currentRoute.value.name).toBe('sw.product.detail');
        expect(reload).not.toHaveBeenCalled();
        expect(growlNotifications()).toEqual([expect.objectContaining({ title: 'Changed by Copilot' })]);
    });

    it('should keep unsaved edits when it cannot check whether the record an app reported deleted is gone', async () => {
        const { page, router } = await openDetailPage();
        page.hasUnsavedChanges = true;
        searchIds.mockRejectedValue(new Error('Network Error'));

        await publish([deletion]);

        expect(router.currentRoute.value.name).toBe('sw.product.detail');
        expect(growlNotifications()).toEqual([expect.objectContaining({ title: 'Changed by Copilot' })]);
    });

    it('should open the listing once the record with unsaved edits is gone', async () => {
        const { page, router } = await openDetailPage();
        page.hasUnsavedChanges = true;

        await publish([deletion]);

        expect(router.currentRoute.value.name).toBe('sw.product.index');
        expect(growlNotifications()).toEqual([expect.objectContaining({ title: 'Deleted by Copilot' })]);
    });

    /** @characterization */
    it('should let the page give up its unsaved edits before it opens the listing of a deleted record', async () => {
        const onDeleted = jest.fn();
        const { page, router } = await openDetailPage(undefined, onDeleted);
        // Like a page whose leave guard keeps unsaved edits until it learns that the record is gone
        page.keepsOpen = true;
        onDeleted.mockImplementation(() => {
            page.keepsOpen = false;
        });

        await publish([{ ...upsert, operation: 'delete' }]);

        expect(router.currentRoute.value.name).toBe('sw.product.index');
    });

    /** @characterization */
    it('should drop the queued reload of a deleted record', async () => {
        const { reload, finish } = controlledReload();
        const { page } = await openDetailPage(reload);
        // A leave guard keeps the page open, so it is not the unmount that drops the reload.
        page.keepsOpen = true;
        await publish([upsert]);
        await publish([upsert]);

        await publish([{ ...upsert, operation: 'delete' }]);
        finish();
        await flushPromises();

        expect(reload).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it('should start the reload of the next record after the one that ran when the record was deleted', async () => {
        const { reload, finish } = controlledReload();
        const { page } = await openDetailPage(reload);
        page.keepsOpen = true;
        await publish([upsert]);
        await publish([{ ...upsert, operation: 'delete' }]);
        page.id = 'product-2';

        await publish([{ ...upsert, ids: ['product-2'] }]);
        expect(reload).toHaveBeenCalledTimes(1);
        finish();
        await flushPromises();

        expect(reload).toHaveBeenCalledTimes(2);
    });

    /** @characterization */
    it('should keep listening for the next record after a deletion while the page stays mounted', async () => {
        const { page, reload } = await openDetailPage();
        page.keepsOpen = true;
        await publish([{ ...upsert, operation: 'delete' }]);
        page.id = 'product-2';

        await publish([{ ...upsert, ids: ['product-2'] }]);

        expect(reload).toHaveBeenCalled();
    });

    /** @characterization */
    it('should ignore changes and the Reload action of its notification once the page closed', async () => {
        const { page, reload, router } = await openDetailPage();
        page.hasUnsavedChanges = true;
        await publish([upsert]);
        page.hasUnsavedChanges = false;

        await router.push({ name: 'sw.product.index' });
        await publish([upsert]);
        growlNotifications()[0].actions?.[0].method?.();
        await flushPromises();

        expect(reload).not.toHaveBeenCalled();
    });

    it('should mount without an installed router and open the listing through the mocked one', async () => {
        const $router = { push: jest.fn() };
        const component = defineComponent({
            created: () =>
                useDetailPageEntityChange({
                    entity: 'product',
                    getId: () => 'product-1',
                    reload: () => Promise.resolve(),
                    hasUnsavedChanges: () => false,
                    isSaving: () => false,
                    listingRoute: { name: 'sw.product.index' },
                }),
            render: () => h('div'),
        });
        const wrapper = mount(component, { global: { plugins: [i18n], mocks: { $router } } });
        unmount = () => wrapper.unmount();

        await publish([{ ...upsert, operation: 'delete' }]);

        expect($router.push).toHaveBeenCalledWith({ name: 'sw.product.index' });
    });
});
