/**
 * @sw-package discovery
 */
import { config, flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils';
import { h } from 'vue';
import { createMemoryHistory, createRouter, RouterView, type Router } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';

// The page uses the router of the test, not the $route and $router mocks of the Jest setup.
delete config.global.mocks.$route;
delete config.global.mocks.$router;

const copilot: Extension = { name: 'SwagCopilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' };
const systemConfig = { getValues: jest.fn(() => Promise.resolve({})) };
const customFields = { getCustomFieldSets: jest.fn(() => Promise.resolve([])) };
const seoUrls = { updateCanonicalUrl: jest.fn(() => Promise.resolve()) };
const upsert: EntityChange = { entity: 'category', ids: ['category-1'], operation: 'upsert' };
const testGlobals = global as typeof globalThis & {
    activeAclRoles: string[];
    repositoryFactoryMock: {
        responses: { addResponse(response: { method: string; url: string; status?: number; response: object }): void };
    };
};
const { responses } = testGlobals.repositoryFactoryMock;

function categoryOnServer(id: string, name: string): void {
    responses.addResponse({
        method: 'POST',
        url: '/search/category',
        response: {
            data: [
                {
                    id,
                    type: 'category',
                    attributes: { id, name, parentId: null, cmsPageId: null, extensions: {} },
                    relationships: Object.fromEntries(
                        ['navigationSalesChannels', 'footerSalesChannels', 'serviceSalesChannels'].map((key) => [
                            key,
                            { data: [], links: { related: `/category/${id}/${key}` } },
                        ]),
                    ),
                },
            ],
            meta: { total: 1 },
        },
    });
}

// The SEO URL component registers this store when it renders for the first time,
// and keeps it as the merchant left it when another tab replaces the component.
async function editSeoUrls(): Promise<void> {
    await jest.isolateModulesAsync(async () => {
        await import('src/module/sw-settings-seo/component/sw-seo-url/store');
    });
    const savedUrl = { id: 'seo-url-1', foreignKey: 'category-1', seoPathInfo: 'shirts' };
    const store = Shopware.Store.get('swSeoUrl');
    store.originalSeoUrls = [savedUrl] as unknown as Entity<'seo_url'>[];
    // The merchant changed the saved URL and added one for a sales channel.
    store.seoUrlCollection = [
        { ...savedUrl, seoPathInfo: 'summer-shirts' },
        { id: 'seo-url-2', foreignKey: 'category-1', seoPathInfo: 'shirts-sale' },
    ] as unknown as EntityCollection<'seo_url'>;
}

function shownCategory() {
    return Shopware.Store.get('swCategoryDetail').category;
}

function growlTitles() {
    return Object.values(Shopware.Store.get('notification').growlNotifications).map(({ title }) => title);
}

async function publish(changes: EntityChange[]): Promise<void> {
    Shopware.Service('entityChangeService').publish(changes, copilot);
    await flushPromises();
}

async function reloadThroughNotification(): Promise<void> {
    Object.values(Shopware.Store.get('notification').growlNotifications)[0].actions?.[0].method?.();
    await flushPromises();
}

// Opens the category on the routes of the category module, which all render the same page instance.
async function openCategory(): Promise<{ wrapper: VueWrapper; router: Router }> {
    const page = await wrapTestComponent('sw-category-detail', { sync: true });
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { name: 'sw.category.index', path: '/index', component: page, meta: { $module: {} } },
            {
                name: 'sw.category.detail',
                path: '/index/:id',
                component: page,
                props: ({ params }) => ({ categoryId: params.id }),
                meta: { $module: {} },
            },
        ],
    });
    await router.push({ name: 'sw.category.detail', params: { id: 'category-1' } });
    const wrapper = shallowMount(
        { render: () => h(RouterView) },
        {
            global: {
                plugins: [router],
                // Shallow mounting stubs every component but the router view and the page.
                stubs: {
                    RouterView: false,
                    [page.name as string]: false,
                    'sw-page': { template: '<div><slot name="smart-bar-actions" /><slot name="content" /></div>' },
                    'sw-button-process': { template: '<button><slot /></button>' },
                },
                provide: {
                    customFieldDataProviderService: customFields,
                    cmsService: {},
                    seoUrlService: seoUrls,
                    systemConfigApiService: systemConfig,
                },
            },
        },
    );
    await flushPromises();

    return { wrapper, router };
}

describe('src/module/sw-category/page/sw-category-detail entity changes', () => {
    beforeEach(() => {
        testGlobals.activeAclRoles = ['category.editor'];
        Shopware.Store.get('swCategoryDetail').$reset();
        Shopware.Store.unregister('swSeoUrl');
        seoUrls.updateCanonicalUrl.mockClear();
        Shopware.Store.get('notification').clearGrowlNotificationsForCurrentUser();
        categoryOnServer('category-1', 'Shirts');
    });

    /** @characterization */
    it('should reload the open category when an app changes it', async () => {
        await openCategory();
        categoryOnServer('category-1', 'Summer shirts');

        await publish([upsert]);

        expect(shownCategory()?.name).toBe('Summer shirts');
    });

    /** @characterization */
    it('should load the category when an app changes it after the page could not load it', async () => {
        responses.addResponse({ method: 'POST', url: '/search/category', status: 500, response: {} });
        await openCategory();
        categoryOnServer('category-1', 'Summer shirts');

        await publish([upsert]);

        expect(shownCategory()?.name).toBe('Summer shirts');
    });

    /** @characterization */
    it.each([
        ['edited the category', 'Shirts for summer', () => (shownCategory()!.name = 'Shirts for summer')],
        ['edited SEO URLs of the category', 'Shirts', editSeoUrls],
    ])(
        'should keep unsaved edits and offer a reload instead when the merchant %s and an app changes it',
        async (_, shownName, edit) => {
            await openCategory();
            await edit();
            categoryOnServer('category-1', 'Summer shirts');

            await publish([upsert]);

            expect({ name: shownCategory()?.name, notifications: growlTitles() }).toEqual({
                name: shownName,
                notifications: ['global.entity-change.titleChangedByAnApp'],
            });
        },
    );

    /** @characterization */
    it('should discard the unsaved SEO URL edits when the merchant reloads the category through the notification', async () => {
        const { wrapper } = await openCategory();
        await editSeoUrls();
        await publish([upsert]);
        await reloadThroughNotification();
        Shopware.Store.get('notification').clearGrowlNotificationsForCurrentUser();
        categoryOnServer('category-1', 'Summer shirts');

        await publish([upsert]);
        const nameAfterChange = shownCategory()?.name;
        responses.addResponse({ method: 'PATCH', url: '/category/category-1', status: 204, response: {} });
        await wrapper.get('.sw-category-detail__save-action').trigger('click');
        await flushPromises();

        expect({
            name: nameAfterChange,
            notifications: growlTitles(),
            savedSeoUrls: seoUrls.updateCanonicalUrl.mock.calls,
        }).toEqual({ name: 'Summer shirts', notifications: [], savedSeoUrls: [] });
    });

    /** @characterization */
    it('should close the notification about a category once the merchant opens another one', async () => {
        const { router } = await openCategory();
        shownCategory()!.name = 'Shirts for summer';
        await publish([upsert]);
        categoryOnServer('category-2', 'Hats');

        await router.push({ name: 'sw.category.detail', params: { id: 'category-2' } });
        await flushPromises();

        expect(growlTitles()).toEqual([]);
    });

    /** @characterization */
    it('should not take the edits of a running save for unsaved edits when an app changes the category', async () => {
        let finishSave = () => {};
        // The save first reads the CMS defaults: holding them keeps the save running before it stores the edits.
        systemConfig.getValues.mockImplementationOnce(() => new Promise((resolve) => (finishSave = () => resolve({}))));
        responses.addResponse({ method: 'PATCH', url: '/category/category-1', status: 204, response: {} });
        const { wrapper } = await openCategory();
        shownCategory()!.name = 'Shirts for summer';
        await wrapper.get('.sw-category-detail__save-action').trigger('click');

        await publish([upsert]);
        finishSave();
        await flushPromises();

        expect(growlTitles()).toEqual([]);
    });

    /** @characterization */
    it('should reload the category once its own save finished when an app changed it during the save', async () => {
        let finishSave = () => {};
        responses.addResponse({ method: 'PATCH', url: '/category/category-1', status: 204, response: {} });
        const { wrapper } = await openCategory();
        shownCategory()!.name = 'Shirts for summer';
        categoryOnServer('category-1', 'Shirts for summer');
        // The save ends with reloading the category and then its custom fields: holding them keeps the save running.
        customFields.getCustomFieldSets.mockImplementationOnce(
            () => new Promise((resolve) => (finishSave = () => resolve([]))),
        );
        await wrapper.get('.sw-category-detail__save-action').trigger('click');
        await flushPromises();
        categoryOnServer('category-1', 'Summer shirts');

        await publish([upsert]);
        finishSave();
        await flushPromises();

        expect(shownCategory()?.name).toBe('Summer shirts');
    });

    /** @characterization */
    it.each([
        ['without edits', () => categoryOnServer('category-2', 'Summer hats'), 'Hats'],
        ['with unsaved edits', () => (shownCategory()!.name = 'Hats for summer'), 'Hats for summer'],
    ])(
        'should leave the next category %s alone when a change of the previous one waited for its save',
        async (_, meanwhile, shownName) => {
            let finishLoad = () => {};
            const { wrapper, router } = await openCategory();
            shownCategory()!.name = 'Shirts for summer';
            // The save first reads the CMS defaults: holding them keeps the save of the first category running.
            systemConfig.getValues.mockImplementationOnce(() => new Promise(() => {}));
            await wrapper.get('.sw-category-detail__save-action').trigger('click');
            await publish([upsert]);
            // The load ends with the custom fields: holding them keeps the next category loading after it was read.
            customFields.getCustomFieldSets.mockImplementationOnce(
                () => new Promise((resolve) => (finishLoad = () => resolve([]))),
            );
            categoryOnServer('category-2', 'Hats');
            await router.push({ name: 'sw.category.detail', params: { id: 'category-2' } });
            await flushPromises();

            meanwhile();
            finishLoad();
            await flushPromises();

            expect({ name: shownCategory()?.name, notifications: growlTitles() }).toEqual({
                name: shownName,
                notifications: [],
            });
        },
    );

    /** @characterization */
    it('should tell the merchant that an app deleted the category and open the category module', async () => {
        const { router } = await openCategory();

        await publish([{ ...upsert, operation: 'delete' }]);

        expect({ route: router.currentRoute.value.name, notifications: growlTitles() }).toEqual({
            route: 'sw.category.index',
            notifications: ['global.entity-change.titleDeletedByAnApp'],
        });
    });

    /** @characterization */
    it('should open the category module without asking to discard unsaved edits when an app deleted the category', async () => {
        const { wrapper, router } = await openCategory();
        shownCategory()!.name = 'Shirts for summer';
        // The server no longer has the category.
        responses.addResponse({
            method: 'POST',
            url: '/search-ids/category',
            status: 200,
            response: { total: 0, data: [] },
        });

        await publish([{ ...upsert, operation: 'delete' }]);

        expect({
            route: router.currentRoute.value.name,
            discardModal: wrapper.find('sw-discard-changes-modal').exists(),
        }).toEqual({ route: 'sw.category.index', discardModal: false });
    });

    it('should keep unsaved edits when the category an app reported deleted still exists', async () => {
        const { router } = await openCategory();
        shownCategory()!.name = 'Shirts for summer';
        responses.addResponse({
            method: 'POST',
            url: '/search-ids/category',
            status: 200,
            response: { total: 1, data: ['category-1'] },
        });

        await publish([{ ...upsert, operation: 'delete' }]);

        expect({ route: router.currentRoute.value.name, name: shownCategory()!.name }).toEqual({
            route: 'sw.category.detail',
            name: 'Shirts for summer',
        });
    });

    /** @characterization */
    it('should keep refreshing the next category after a deletion, as the category module keeps the page open', async () => {
        const { router } = await openCategory();
        await publish([{ ...upsert, operation: 'delete' }]);
        categoryOnServer('category-2', 'Hats');
        await router.push({ name: 'sw.category.detail', params: { id: 'category-2' } });
        await flushPromises();
        categoryOnServer('category-2', 'Summer hats');

        await publish([{ ...upsert, ids: ['category-2'] }]);

        expect(shownCategory()?.name).toBe('Summer hats');
    });
});
