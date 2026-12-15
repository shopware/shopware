/**
 * @sw-package discovery
 */
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils';
import { routerKey } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';

const copilot: Extension = { name: 'SwagCopilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' };
const router = { push: jest.fn<void, [{ name: string }]>() };
const systemConfig = { getValues: jest.fn(() => Promise.resolve({})) };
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

async function openCategory(): Promise<VueWrapper> {
    const wrapper = shallowMount(await wrapTestComponent('sw-category-detail', { sync: true }), {
        props: { categoryId: 'category-1' },
        global: {
            mocks: { $router: router, $route: { params: {}, meta: { $module: {} } } },
            stubs: {
                'sw-page': { template: '<div><slot name="smart-bar-actions" /></div>' },
                'sw-button-process': { template: '<button><slot /></button>' },
            },
            provide: {
                [routerKey]: router,
                customFieldDataProviderService: { getCustomFieldSets: () => Promise.resolve([]) },
                cmsService: {},
                seoUrlService: {},
                systemConfigApiService: systemConfig,
            },
        },
    });
    await flushPromises();

    return wrapper;
}

describe('src/module/sw-category/page/sw-category-detail entity changes', () => {
    beforeEach(() => {
        testGlobals.activeAclRoles = ['category.editor'];
        router.push.mockClear();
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
    it('should keep unsaved edits and offer a reload instead when an app changes the category', async () => {
        await openCategory();
        shownCategory()!.name = 'Shirts for summer';
        categoryOnServer('category-1', 'Summer shirts');

        await publish([upsert]);

        expect({ name: shownCategory()?.name, notifications: growlTitles() }).toEqual({
            name: 'Shirts for summer',
            notifications: ['global.entity-change.titleChangedByAnApp'],
        });
    });

    /** @characterization */
    it('should not take the edits of a running save for unsaved edits when an app changes the category', async () => {
        let finishSave = () => {};
        systemConfig.getValues.mockImplementationOnce(() => new Promise((resolve) => (finishSave = () => resolve({}))));
        responses.addResponse({ method: 'PATCH', url: '/category/category-1', status: 204, response: {} });
        const wrapper = await openCategory();
        shownCategory()!.name = 'Shirts for summer';
        await wrapper.get('.sw-category-detail__save-action').trigger('click');

        await publish([upsert]);
        finishSave();
        await flushPromises();

        expect(growlTitles()).toEqual([]);
    });

    /** @characterization */
    it('should tell the merchant that an app deleted the category and open the category module', async () => {
        await openCategory();

        await publish([{ ...upsert, operation: 'delete' }]);

        expect({ route: router.push.mock.lastCall?.[0], notifications: growlTitles() }).toEqual({
            route: { name: 'sw.category.index' },
            notifications: ['global.entity-change.titleDeletedByAnApp'],
        });
    });

    /** @characterization */
    it('should keep refreshing the next category after a deletion, as the category module keeps the page open', async () => {
        const wrapper = await openCategory();
        await publish([{ ...upsert, operation: 'delete' }]);
        // The routes `sw.category.index` and `sw.category.detail` render this same page instance.
        await wrapper.setProps({ categoryId: null });
        categoryOnServer('category-2', 'Hats');
        await wrapper.setProps({ categoryId: 'category-2' });
        await flushPromises();
        categoryOnServer('category-2', 'Summer hats');

        await publish([{ ...upsert, ids: ['category-2'] }]);

        expect(shownCategory()?.name).toBe('Summer hats');
    });
});
