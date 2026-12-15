/**
 * @sw-package discovery
 */
import { flushPromises, shallowMount } from '@vue/test-utils';
import { routerKey } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';

const copilot: Extension = { name: 'SwagCopilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' };
const router = { push: jest.fn() };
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
            data: [{ id, type: 'category', attributes: { id, name, parentId: null, cmsPageId: null, extensions: {} }, relationships: {} }],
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

async function openCategory(categoryId = 'category-1') {
    const wrapper = shallowMount(await wrapTestComponent('sw-category-detail', { sync: true }), {
        props: { categoryId },
        global: {
            mocks: { $router: router, $route: { params: {}, meta: { $module: {} } } },
            provide: {
                [routerKey]: router,
                customFieldDataProviderService: { getCustomFieldSets: () => Promise.resolve([]) },
                cmsService: {},
                seoUrlService: {},
                systemConfigApiService: {},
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

    /** @behavior */
    it('should reload the open category when an app changes it', async () => {
        await openCategory();
        categoryOnServer('category-1', 'Summer shirts');

        await publish([upsert]);

        expect(shownCategory()?.name).toBe('Summer shirts');
    });

    /** @behavior */
    it('should keep unsaved edits and offer a reload instead when an app changes the category', async () => {
        await openCategory();
        shownCategory()!.name = 'Shirts for summer';
        categoryOnServer('category-1', 'Summer shirts');

        await publish([upsert]);

        expect({ name: shownCategory()?.name, notifications: growlTitles() }).toEqual({
            name: 'Shirts for summer',
            notifications: ['global.entity-change.titleChanged'],
        });
    });
});
