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
const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: enSnippets } });
const testGlobals = global as typeof globalThis & {
    activeAclRoles: string[];
    repositoryFactoryMock: {
        responses: { addResponse(response: { method: string; url: string; status?: number; response: object }): void };
    };
};
const { responses } = testGlobals.repositoryFactoryMock;
let unmount = (): void => {};

function respondWithApps(apps: { name: string; label: string }[]): void {
    const data = apps.map(({ name, label }) => ({
        id: name,
        type: 'app',
        attributes: { name, translated: { label } },
        relationships: {},
    }));
    responses.addResponse({ method: 'POST', url: '/search/app', response: { data, meta: { total: data.length } } });
}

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
                    // Like the Options API detail pages that use it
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
    const wrapper = mount({ render: () => h(RouterView) }, { global: { plugins: [router, i18n] } });
    unmount = () => wrapper.unmount();
    await flushPromises();

    return { page, reload, router };
}

describe('src/app/composables/use-detail-page-entity-change', () => {
    beforeEach(() => {
        testGlobals.activeAclRoles = ['app:read'];
        respondWithApps([{ name: 'SwagCopilot', label: 'Copilot' }]);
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
    it('should offer a reload instead of reloading when the merchant has unsaved edits', async () => {
        const { page, reload } = await openDetailPage();
        page.hasUnsavedChanges = true;

        await publish([upsert]);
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

        growlNotifications()[0].actions?.[0].method?.();
        await flushPromises();

        expect(reload).toHaveBeenCalled();
    });

    /** @characterization */
    it.each([
        ['the user may not read apps', () => (testGlobals.activeAclRoles = [])],
        ['the sender is no app', () => respondWithApps([])],
        [
            'the label cannot be loaded',
            () => responses.addResponse({ method: 'POST', url: '/search/app', status: 500, response: {} }),
        ],
    ])('should name the app by its technical name when %s', async (_, arrange) => {
        arrange();
        const { page } = await openDetailPage();
        page.hasUnsavedChanges = true;

        await publish([upsert]);

        expect(growlNotifications().map(({ title }) => title)).toContain('Changed by SwagCopilot');
    });

    /** @characterization */
    it('should reload once more after the running reload, however many changes arrive meanwhile', async () => {
        const { reload, finish } = controlledReload();
        await openDetailPage(reload);

        await publish([upsert]);
        await publish([upsert]);
        await publish([upsert]);
        expect(reload).toHaveBeenCalledTimes(1);

        finish();
        await flushPromises();
        finish();
        await flushPromises();

        expect(reload).toHaveBeenCalledTimes(2);
    });

    /** @characterization */
    it('should tell the merchant who deleted the record and open the listing', async () => {
        const { reload, router } = await openDetailPage();

        await publish([{ ...upsert, operation: 'delete' }]);

        expect(router.currentRoute.value.name).toBe('sw.product.index');
        expect(reload).not.toHaveBeenCalled();
        expect(growlNotifications()).toEqual([
            expect.objectContaining({ title: 'Deleted by Copilot', message: 'This Product was deleted by Copilot.' }),
        ]);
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
    it('should keep refreshing the record when a leave guard keeps the page open after a deletion', async () => {
        const { page, reload } = await openDetailPage();
        page.keepsOpen = true;
        await publish([{ ...upsert, operation: 'delete' }]);

        await publish([upsert]);

        expect(reload).toHaveBeenCalled();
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
});
