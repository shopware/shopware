/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type Criteria from '@shopware-ag/meteor-admin-sdk/es/data/Criteria';

type SalesChannel = { id: string } & Record<string, string | null>;
type Category = ReturnType<typeof createCategory>;

function createCategory(id: string, parentId: string | null, childCount = 0) {
    return {
        id,
        name: id,
        parentId,
        childCount,
        afterCategoryId: null,
        path: null as string | null,
        navigationSalesChannels: [] as SalesChannel[],
        footerSalesChannels: [] as SalesChannel[],
        serviceSalesChannels: [] as SalesChannel[],
    };
}

/** What the API returns. Tests change it to simulate writes on the server. */
let serverCategories: Record<string, Category>;

function changeOnServer(id: string, changes: Partial<Category>): void {
    serverCategories[id] = { ...serverCategories[id], ...changes };
}

const search = jest.fn((criteria: Criteria) => {
    const parentFilter = criteria.filters.find((filter) => 'field' in filter && filter.field === 'parentId');
    const parentId = parentFilter && 'value' in parentFilter ? parentFilter.value : null;

    return Promise.resolve(
        Object.values(serverCategories).filter((category) => {
            return criteria.ids.length > 0 ? criteria.ids.includes(category.id) : category.parentId === parentId;
        }),
    );
});

async function createWrapper() {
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
                'sw-context-button': true,
            },
            provide: {
                syncService: {},
                validationService: {},
                repositoryFactory: {
                    create: () => ({
                        search,
                        get: (id: string) =>
                            Promise.resolve({
                                ...serverCategories[id],
                                children: Object.values(serverCategories).filter(({ parentId }) => parentId === id),
                            }),
                    }),
                },
            },
        },
    });
}

/** Opens the tree on the selected category "shirts", the way the detail page does on load. */
async function createWrapperWithSelectedCategory() {
    const wrapper = await createWrapper();
    Shopware.Store.get('swCategoryDetail').category = { ...serverCategories.shirts } as never;
    await flushPromises();

    return wrapper;
}

type Wrapper = Awaited<ReturnType<typeof createWrapper>>;

/** Saves the selected category: the detail page then puts the saved category into the store. */
async function saveSelectedCategory(changes: Partial<Category> = {}): Promise<void> {
    Shopware.Store.get('swCategoryDetail').category = { ...serverCategories.shirts, ...changes } as never;
    await flushPromises();
}

describe('src/module/sw-category/component/sw-category-tree reloading categories', () => {
    const getTreeItem = (wrapper: Wrapper, id: string) => wrapper.get(`[data-item-id="${id}"]`);

    beforeEach(() => {
        serverCategories = {
            root: createCategory('root', null, 2),
            clothing: createCategory('clothing', 'root', 1),
            shirts: { ...createCategory('shirts', 'clothing'), path: '|root|clothing|' },
            shoes: createCategory('shoes', 'root', 1),
            sneakers: createCategory('sneakers', 'shoes'),
        };
        search.mockClear();
        Shopware.Store.get('swCategoryDetail').$reset();
    });

    /** @characterization */
    it('should refresh the category whose entry point the saved category took over', async () => {
        changeOnServer('shoes', { navigationSalesChannels: [{ id: 'storefront' }] });
        const wrapper = await createWrapperWithSelectedCategory();

        await saveSelectedCategory({
            navigationSalesChannels: [{ id: 'storefront', navigationCategoryId: 'shoes' }],
            footerSalesChannels: [{ id: 'footer', footerCategoryId: null }],
            serviceSalesChannels: [{ id: 'service', serviceCategoryId: 'shirts' }],
        });
        changeOnServer('shoes', { navigationSalesChannels: [] });
        await saveSelectedCategory();

        expect(getTreeItem(wrapper, 'shoes').classes()).not.toContain('is--highlighted');
    });

    /** @characterization */
    it('should add a category whose entry point the saved category took over, even if it was not loaded', async () => {
        serverCategories.running = createCategory('running', 'sneakers');
        const wrapper = await createWrapperWithSelectedCategory();

        await saveSelectedCategory({ navigationSalesChannels: [{ id: 'storefront', navigationCategoryId: 'running' }] });
        await saveSelectedCategory();

        expect(wrapper.find('[data-item-id="running"]').exists()).toBe(true);
    });

    /** @characterization */
    it('should keep reloaded categories expanded and checked', async () => {
        const wrapper = await createWrapperWithSelectedCategory();
        await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__toggle').trigger('click');
        await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__selection input').setValue(true);
        await flushPromises();

        await saveSelectedCategory({ navigationSalesChannels: [{ id: 'storefront', navigationCategoryId: 'shoes' }] });
        await saveSelectedCategory();

        expect(getTreeItem(wrapper, 'shoes').attributes('aria-expanded')).toBe('true');
        expect(getTreeItem(wrapper, 'shoes').attributes('aria-selected')).toBe('true');
    });
});
