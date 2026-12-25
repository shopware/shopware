/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import { toRaw } from 'vue';
import type Criteria from '@shopware-ag/meteor-admin-sdk/es/data/Criteria';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';

type SalesChannel = { id: string } & Record<string, string | null>;

type Category = ReturnType<typeof createCategory>;

/** @private */
export function createCategory(id: string, parentId: string | null, childCount = 0) {
    return {
        id,
        name: id,
        parentId,
        childCount,
        afterCategoryId: null as string | null,
        path: null as string | null,
        navigationSalesChannels: [] as SalesChannel[],
        footerSalesChannels: [] as SalesChannel[],
        serviceSalesChannels: [] as SalesChannel[],
        isNew: () => false,
    };
}

/**
 * What the API returns. Tests change it to simulate writes on the server.
 *
 * @private
 */
export const serverCategories: Record<string, Category> = {};

/** @private */
export function changeOnServer(id: string, changes: Partial<Category>): void {
    serverCategories[id] = { ...serverCategories[id], ...changes };
}

/** What the API returned, to tell the categories that the tree changed since. */
const fetchedCategories = new WeakMap<Category, string>();

function fetchCategory<T extends Category>(category: T): T {
    const copy = { ...category };
    fetchedCategories.set(copy, JSON.stringify(copy));

    return copy;
}

const hasChanges = (category: Category) => fetchedCategories.get(toRaw(category)) !== JSON.stringify(category);

/** @private */
export const search = jest.fn((criteria: Criteria) => {
    const parentFilter = criteria.filters.find((filter) => 'field' in filter && filter.field === 'parentId');
    const parentId = parentFilter && 'value' in parentFilter ? parentFilter.value : null;

    return Promise.resolve(
        Object.values(serverCategories)
            .filter((category) => {
                return criteria.ids.length > 0 ? criteria.ids.includes(category.id) : category.parentId === parentId;
            })
            .map(fetchCategory),
    );
});

/** @private */
export async function createWrapper() {
    return mount(await wrapTestComponent('sw-category-tree', { sync: true }), {
        attachTo: document.body,
        props: { currentLanguageId: Shopware.Context.api.systemLanguageId, categoryId: 'shirts' },
        global: {
            mocks: { $route: { params: { id: 'shirts' } } },
            stubs: {
                'sw-tree': await wrapTestComponent('sw-tree'),
                'sw-tree-item': await wrapTestComponent('sw-tree-item'),
                'sw-vnode-renderer': await wrapTestComponent('sw-vnode-renderer', { sync: true }),
                'sw-skeleton': true,
                'sw-context-button': { template: '<div><slot /></div>' },
                'sw-context-menu-item': { template: '<button><slot /></button>' },
                'sw-confirm-field': {
                    emits: ['input'],
                    template: '<input @input="$emit(\'input\', $event.target.value)" />',
                },
                'sw-modal': { template: '<div class="sw-modal"><slot /><slot name="modal-footer" /></div>' },
            },
            provide: {
                syncService: {},
                validationService: {},
                repositoryFactory: {
                    create: () => ({
                        search,
                        delete: () => Promise.resolve(),
                        // After a save, the tree creates the next category right away.
                        create: () => createCategory('boots' in serverCategories ? 'sandals' : 'boots', null),
                        save: (category: Category) => Promise.resolve(changeOnServer(category.id, category)),
                        saveAll: () => Promise.resolve(),
                        hasChanges,
                        // Sends only the categories that have changes, as the repository does.
                        sync: (categories: Category[]) =>
                            Promise.resolve(
                                categories.filter(hasChanges).forEach((category) => changeOnServer(category.id, category)),
                            ),
                        get: (id: string) =>
                            Promise.resolve(
                                fetchCategory({
                                    ...serverCategories[id],
                                    children: Object.values(serverCategories)
                                        .filter(({ parentId }) => parentId === id)
                                        .map(fetchCategory),
                                }),
                            ),
                    }),
                },
            },
        },
    });
}

/**
 * Opens the tree on the selected category "shirts", the way the detail page does on load.
 *
 * @private
 */
export async function createWrapperWithSelectedCategory() {
    const wrapper = await createWrapper();
    Shopware.Store.get('swCategoryDetail').category = { ...serverCategories.shirts } as never;
    await flushPromises();

    return wrapper;
}

/** @private */
export type Wrapper = Awaited<ReturnType<typeof createWrapper>>;

/**
 * Holds the next search until the returned function is called. It then returns what the server had when it started.
 *
 * @private
 */
export function holdNextSearch(): () => void {
    const searchOnServer = search.getMockImplementation()!;
    let finish = () => {};
    search.mockImplementationOnce((criteria) => {
        const categories = searchOnServer(criteria);
        return new Promise((resolve) => (finish = () => resolve(categories)));
    });

    return () => finish();
}

/**
 * Saves the selected category: the detail page then puts the saved category into the store.
 *
 * @private
 */
export async function saveSelectedCategory(changes: Partial<Category> = {}): Promise<void> {
    Shopware.Store.get('swCategoryDetail').category = { ...serverCategories.shirts, ...changes } as never;
    await flushPromises();
}

/**
 * Puts the categories on the server that every test starts with and forgets the searches of the test before.
 *
 * @private
 */
export function setUpServer(): void {
    Object.keys(serverCategories).forEach((id) => delete serverCategories[id]);
    Object.assign(serverCategories, {
        root: createCategory('root', null, 2),
        clothing: createCategory('clothing', 'root', 1),
        shirts: { ...createCategory('shirts', 'clothing'), path: '|root|clothing|' },
        shoes: createCategory('shoes', 'root', 1),
        sneakers: createCategory('sneakers', 'shoes'),
    });
    search.mockClear();
}

/** @private */
export const getTreeItem = (wrapper: Wrapper, id: string) => wrapper.get(`[data-item-id="${id}"]`);

/** @private */
export const getName = (wrapper: Wrapper, id: string) => getTreeItem(wrapper, id).attributes('aria-label');

/** @private */
export const getChildIds = (wrapper: Wrapper, id: string) =>
    getTreeItem(wrapper, id)
        .findAll('[data-item-id]')
        .map((item) => item.attributes('data-item-id'));

/**
 * Reports category changes, as an app does.
 *
 * @private
 */
export async function report(operation: EntityChange['operation'], ...ids: string[]): Promise<void> {
    Shopware.Service('entityChangeService').publish([{ entity: 'category', ids, operation }], {} as Extension);
    await flushPromises();
}
