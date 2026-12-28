/**
 * @sw-package discovery
 */
import {
    changeOnServer,
    createCategory,
    createWrapperWithSelectedCategory,
    getChildIds,
    getTreeItem,
    holdNextSearch,
    report,
    serverCategories,
    setUpServer,
    type Wrapper,
} from './fixtures';

// The tree saves the positions 400 ms after a drop. The global mock of debounce would save them right away.
Shopware.Utils.debounce = function debounce(callback: (...args: unknown[]) => void, delay: number) {
    let timeout: ReturnType<typeof setTimeout>;

    return function debounced(this: unknown, ...args: unknown[]) {
        clearTimeout(timeout);
        timeout = setTimeout(() => callback.apply(this, args), delay);
    };
} as unknown as typeof Shopware.Utils.debounce;

describe('src/module/sw-category/component/sw-category-tree saving positions after a drop', () => {
    /** Drags a category onto another one, which moves it in front, and drops it there. */
    async function dragAndDrop(wrapper: Wrapper, id: string, targetId: string): Promise<void> {
        await getTreeItem(wrapper, id).get('.sw-tree-item__element').trigger('mousedown', { buttons: 1 });
        jest.advanceTimersByTime(300);
        await getTreeItem(wrapper, targetId).get('.sw-tree-item__element').trigger('mouseenter');
        document.dispatchEvent(new MouseEvent('mouseup'));
    }

    beforeEach(() => {
        setUpServer();
        Shopware.Store.get('swCategoryDetail').$reset();
        changeOnServer('shoes', { afterCategoryId: 'clothing' });
    });

    afterEach(() => {
        jest.useRealTimers();
    });

    /** @characterization */
    it('should keep the dropped category in its new place', async () => {
        const wrapper = await createWrapperWithSelectedCategory();
        jest.useFakeTimers();
        await dragAndDrop(wrapper, 'shoes', 'clothing');

        await report('upsert', 'sneakers');
        jest.advanceTimersByTime(400);
        await flushPromises();

        expect(getChildIds(wrapper, 'root')).toEqual(['shoes', 'clothing', 'shirts']);
    });

    /** @characterization */
    it('should keep the dropped category in its new place when the merchant adds a subcategory to its parent', async () => {
        const wrapper = await createWrapperWithSelectedCategory();
        jest.useFakeTimers();
        await dragAndDrop(wrapper, 'shoes', 'clothing');

        await getTreeItem(wrapper, 'root').get('.sw-tree-item__sub-action').trigger('click');
        await flushPromises();

        expect(getChildIds(wrapper, 'root')).toEqual([
            'shoes',
            'clothing',
            'shirts',
            'boots',
        ]);
    });

    /** @characterization */
    it('should keep the subcategories of the parent while it reloads them after saving the positions', async () => {
        serverCategories.sale = { ...createCategory('sale', 'root'), afterCategoryId: 'shoes' };
        const wrapper = await createWrapperWithSelectedCategory();
        jest.useFakeTimers();
        await dragAndDrop(wrapper, 'sale', 'shoes');
        holdNextSearch();
        jest.advanceTimersByTime(400);
        await flushPromises();

        await report('upsert', 'sneakers');

        expect(getChildIds(wrapper, 'root')).toEqual([
            'clothing',
            'shirts',
            'sale',
            'shoes',
        ]);
    });
});
