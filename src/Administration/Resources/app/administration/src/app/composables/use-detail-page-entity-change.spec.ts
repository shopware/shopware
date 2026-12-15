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

const { responses } = (
    global as typeof globalThis & {
        repositoryFactoryMock: {
            responses: { addResponse(response: { method: string; url: string; status?: number; response: object }): void };
        };
    }
).repositoryFactoryMock;

function respondWithApps(apps: { name: string; label: string }[]): void {
    responses.addResponse({
        method: 'POST',
        url: '/search/app',
        response: {
            data: apps.map(({ name, label }) => ({
                id: name,
                type: 'app',
                attributes: { name, label, translated: { label } },
                relationships: {},
            })),
            meta: { total: apps.length },
        },
    });
}

function growlNotifications() {
    return Object.values(Shopware.Store.get('notification').growlNotifications);
}

function publish(changes: EntityChange[]): void {
    Shopware.Service('entityChangeService').publish(changes, copilot);
}

async function openDetailPage(reload = jest.fn(() => Promise.resolve())) {
    const page = reactive({ id: 'product-1', isSaving: false, hasUnsavedChanges: false, keepsOpen: false });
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
                    beforeRouteLeave: () => !page.keepsOpen,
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
    const view = Shopware.Application.view as unknown as { i18n: unknown };
    const mockedI18n = view.i18n;

    beforeAll(() => {
        view.i18n = createI18n({ legacy: false, locale: 'en', messages: { en: enSnippets } });
    });

    afterAll(() => {
        view.i18n = mockedI18n;
    });

    beforeEach(() => {
        global.activeAclRoles = ['app:read'];
        respondWithApps([{ name: 'SwagCopilot', label: 'Copilot' }]);
        Shopware.Store.get('notification').clearGrowlNotificationsForCurrentUser();
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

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
    it('should notify instead of reloading when the merchant has unsaved edits', async () => {
        const { page, reload } = await openDetailPage();
        page.hasUnsavedChanges = true;

        publish([{ entity: 'product', ids: ['product-1'], operation: 'upsert' }]);
        await flushPromises();

        expect(reload).not.toHaveBeenCalled();
        expect(growlNotifications()).toEqual([
            expect.objectContaining({
                title: 'Changed by Copilot',
                message:
                    'Copilot changed this Product. Reload to see the changes; your unsaved edits will be discarded. ' +
                    'If you save instead, your edits overwrite these changes.',
                actions: [expect.objectContaining({ label: 'Reload' })],
            }),
        ]);
    });

    /** @characterization */
    it('should reload when the merchant chooses Reload in the notification', async () => {
        const { page, reload } = await openDetailPage();
        page.hasUnsavedChanges = true;
        publish([{ entity: 'product', ids: ['product-1'], operation: 'upsert' }]);
        await flushPromises();

        growlNotifications()[0].actions?.[0].method?.();
        await flushPromises();

        expect(reload).toHaveBeenCalled();
    });

    describe('reloading one at a time', () => {
        const upsert: EntityChange = { entity: 'product', ids: ['product-1'], operation: 'upsert' };

        function controlledReload() {
            const finishers: Array<(failure?: Error) => void> = [];
            const reload = jest.fn(
                () =>
                    new Promise<void>((resolve, reject) => {
                        finishers.push((failure) => (failure ? reject(failure) : resolve()));
                    }),
            );

            return { reload, finish: (failure?: Error) => finishers.shift()?.(failure) };
        }

        /** @characterization */
        it('should reload once more after the running reload, however many changes arrive meanwhile', async () => {
            const { reload, finish } = controlledReload();
            await openDetailPage(reload);

            publish([upsert]);
            publish([upsert]);
            publish([upsert]);
            await flushPromises();
            expect(reload).toHaveBeenCalledTimes(1);

            finish();
            await flushPromises();
            finish();
            await flushPromises();

            expect(reload).toHaveBeenCalledTimes(2);
        });

        /** @characterization */
        it('should keep reloading on changes after a reload failed', async () => {
            jest.spyOn(console, 'error').mockImplementation(() => {});
            const { reload, finish } = controlledReload();
            await openDetailPage(reload);
            publish([upsert]);
            await flushPromises();

            finish(new Error('Network error'));
            await flushPromises();
            publish([upsert]);
            await flushPromises();

            expect(reload).toHaveBeenCalledTimes(2);
        });

        /** @characterization */
        it('should queue the Reload action of a notification behind the running reload', async () => {
            const { reload, finish } = controlledReload();
            const { page } = await openDetailPage(reload);
            page.hasUnsavedChanges = true;
            publish([upsert]);
            await flushPromises();
            page.hasUnsavedChanges = false;
            publish([upsert]);
            await flushPromises();

            growlNotifications()[0].actions?.[0].method?.();
            await flushPromises();
            expect(reload).toHaveBeenCalledTimes(1);

            finish();
            await flushPromises();

            expect(reload).toHaveBeenCalledTimes(2);
        });

        /** @characterization */
        it('should drop the queued reload when the page closes', async () => {
            const { reload, finish } = controlledReload();
            const { router } = await openDetailPage(reload);
            publish([upsert]);
            publish([upsert]);
            await flushPromises();

            await router.push({ name: 'sw.product.index' });
            finish();
            await flushPromises();

            expect(reload).toHaveBeenCalledTimes(1);
        });

        /** @characterization */
        it('should drop the queued reload when the record was deleted', async () => {
            const { reload, finish } = controlledReload();
            const { page } = await openDetailPage(reload);
            page.keepsOpen = true;
            publish([upsert]);
            publish([upsert]);
            await flushPromises();

            publish([{ entity: 'product', ids: ['product-1'], operation: 'delete' }]);
            finish();
            await flushPromises();

            expect(reload).toHaveBeenCalledTimes(1);
        });

        /** @characterization */
        it('should ignore the Reload action of a notification once the page closed', async () => {
            const { page, reload, router } = await openDetailPage();
            page.hasUnsavedChanges = true;
            publish([upsert]);
            await flushPromises();

            await router.push({ name: 'sw.product.index' });
            growlNotifications()[0].actions?.[0].method?.();
            await flushPromises();

            expect(reload).not.toHaveBeenCalled();
        });
    });

    /** @characterization */
    it('should tell the merchant who deleted the record and open the listing', async () => {
        const { reload, router } = await openDetailPage();

        publish([{ entity: 'product', ids: ['product-1'], operation: 'delete' }]);
        await flushPromises();

        expect(router.currentRoute.value.name).toBe('sw.product.index');
        expect(reload).not.toHaveBeenCalled();
        expect(growlNotifications()).toEqual([
            expect.objectContaining({
                title: 'Deleted by Copilot',
                message: 'This Product was deleted by Copilot.',
            }),
        ]);
    });

    describe('naming the app', () => {
        async function notifiedTitle(): Promise<string | undefined> {
            const { page } = await openDetailPage();
            page.hasUnsavedChanges = true;
            publish([{ entity: 'product', ids: ['product-1'], operation: 'upsert' }]);
            await flushPromises();

            return growlNotifications().find(({ title }) => title?.startsWith('Changed by'))?.title;
        }

        /** @characterization */
        it('should use the technical name when the user may not read apps', async () => {
            global.activeAclRoles = [];

            expect(await notifiedTitle()).toBe('Changed by SwagCopilot');
        });

        /** @characterization */
        it('should use the technical name of a sender that is no app', async () => {
            respondWithApps([]);

            expect(await notifiedTitle()).toBe('Changed by SwagCopilot');
        });

        /** @characterization */
        it('should use the technical name when the label cannot be loaded', async () => {
            responses.addResponse({ method: 'POST', url: '/search/app', status: 500, response: {} });

            expect(await notifiedTitle()).toBe('Changed by SwagCopilot');
        });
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
