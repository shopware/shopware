/**
 * @sw-package discovery
 */
import {
    changeOnServer,
    createCategory,
    createWrapper,
    createWrapperWithSelectedCategory,
    getChildIds,
    getName,
    getTreeItem,
    holdNextSearch,
    report,
    saveSelectedCategory,
    search,
    serverCategories,
    setUpServer,
} from './fixtures';

describe('src/module/sw-category/component/sw-category-tree reloading categories', () => {
    beforeEach(() => {
        setUpServer();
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

    /** @characterization */
    it('should not search the loaded subcategories of a category again when the merchant adds one', async () => {
        const wrapper = await createWrapperWithSelectedCategory();
        search.mockClear();

        await getTreeItem(wrapper, 'root').get('.sw-tree-item__sub-action').trigger('click');
        await flushPromises();

        expect(search).not.toHaveBeenCalled();
    });

    describe('when apps report category changes', () => {
        /** @characterization */
        it('should show a new subcategory under an expanded category without collapsing the tree', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            serverCategories.jeans = createCategory('jeans', 'clothing');
            changeOnServer('clothing', { childCount: 2 });

            await report('upsert', 'jeans');

            expect(getName(wrapper, 'jeans')).toBe('jeans');
            expect(getTreeItem(wrapper, 'clothing').attributes('aria-expanded')).toBe('true');
        });

        /** @characterization */
        it('should show all subcategories of a collapsed category that gets a new one, once it is expanded', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            serverCategories.boots = createCategory('boots', 'shoes');

            await report('upsert', 'boots');
            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__toggle').trigger('click');
            await flushPromises();

            expect([getName(wrapper, 'sneakers'), getName(wrapper, 'boots')]).toEqual(['sneakers', 'boots']);
        });

        /** @characterization */
        it('should move a category under its new parent in its new position', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            changeOnServer('shoes', { parentId: 'clothing' });
            changeOnServer('shirts', { afterCategoryId: 'shoes' });

            await report('upsert', 'shoes');

            expect(getChildIds(wrapper, 'root')).toEqual(['clothing', 'shoes', 'shirts']);
        });

        /** @characterization */
        it('should move the selected entry point under a parent that is not loaded, where it shows once expanded', async () => {
            changeOnServer('shirts', { navigationSalesChannels: [{ id: 'storefront', navigationCategoryId: 'shirts' }] });
            const wrapper = await createWrapperWithSelectedCategory();
            serverCategories.running = createCategory('running', 'sneakers');
            changeOnServer('sneakers', { childCount: 2 });
            changeOnServer('shirts', { parentId: 'sneakers', afterCategoryId: 'running' });

            await report('upsert', 'shirts');
            await saveSelectedCategory();
            expect(wrapper.find('[data-item-id="shirts"]').exists()).toBe(false);

            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__toggle').trigger('click');
            await flushPromises();
            await getTreeItem(wrapper, 'sneakers').get('.sw-tree-item__toggle').trigger('click');
            await flushPromises();
            expect(getChildIds(wrapper, 'shoes')).toEqual(['sneakers', 'running', 'shirts']);
        });

        /** @characterization */
        it('should show a new subcategory of an expanded category whose subcategories were all deleted', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__toggle').trigger('click');
            await flushPromises();
            delete serverCategories.sneakers;
            await report('delete', 'sneakers');
            serverCategories.boots = createCategory('boots', 'shoes');

            await report('upsert', 'boots');

            expect(getChildIds(wrapper, 'shoes')).toEqual(['boots']);
        });

        /** @characterization */
        it('should remove a deleted category', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            delete serverCategories.shoes;

            await report('delete', 'shoes');

            expect(wrapper.find('[data-item-id="shoes"]').exists()).toBe(false);
        });

        /** @characterization */
        it('should uncheck a deleted category, so that deleting the checked categories afterwards still works', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__selection input').setValue(true);
            await getTreeItem(wrapper, 'clothing').get('.sw-tree-item__selection input').setValue(true);
            delete serverCategories.shoes;

            await report('delete', 'shoes');
            expect(wrapper.emitted('category-checked-elements-count')?.at(-1)).toEqual([1]);

            Shopware.Store.get('swCategoryDetail').categoriesToDelete = null as never;
            await flushPromises();
            await wrapper.get('.sw-modal .mt-button--critical').trigger('click');
            await flushPromises();
            expect(wrapper.find('[data-item-id="clothing"]').exists()).toBe(false);
        });

        /** @characterization */
        it('should not warn about subcategories of a deleted checked category when deleting the checked categories', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__selection input').setValue(true);
            await getTreeItem(wrapper, 'shirts').get('.sw-tree-item__selection input').setValue(true);
            delete serverCategories.shoes;
            await report('delete', 'shoes');

            Shopware.Store.get('swCategoryDetail').categoriesToDelete = null as never;
            await flushPromises();

            expect(wrapper.get('.sw_tree__confirm-delete-text').text()).not.toContain('textDeleteChildrenConfirm');
        });

        /** @characterization */
        it('should uncheck a deleted category with the subcategory count it had when it was checked', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__selection input').setValue(true);
            await getTreeItem(wrapper, 'shirts').get('.sw-tree-item__selection input').setValue(true);
            delete serverCategories.sneakers;
            changeOnServer('shoes', { childCount: 0 });
            await report('delete', 'sneakers');
            delete serverCategories.shoes;
            await report('delete', 'shoes');

            Shopware.Store.get('swCategoryDetail').categoriesToDelete = null as never;
            await flushPromises();

            expect(wrapper.get('.sw_tree__confirm-delete-text').text()).not.toContain('textDeleteChildrenConfirm');
        });

        /** @characterization */
        it('should keep unchecking deleted categories after a checked category was deleted in the tree', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__selection input').setValue(true);
            await getTreeItem(wrapper, 'clothing').get('.sw-tree-item__selection input').setValue(true);
            await getTreeItem(wrapper, 'shoes').get('.sw-context-menu__group-button-delete').trigger('click');
            await wrapper.get('.sw-modal .mt-button--critical').trigger('click');
            await flushPromises();
            delete serverCategories.clothing;

            await report('delete', 'clothing');

            expect(wrapper.emitted('category-checked-elements-count')?.at(-1)).toEqual([0]);
        });

        /** @characterization */
        it('should not fail on changes reported while the tree is still loading', async () => {
            const consoleError = jest.spyOn(console, 'error');
            await createWrapper();

            await report('upsert', 'shoes');

            expect(consoleError).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('should show the new name of a renamed category', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            changeOnServer('shoes', { name: 'Footwear' });

            await report('upsert', 'shoes');

            expect(getName(wrapper, 'shoes')).toBe('Footwear');
        });

        /** @characterization */
        it('should keep expanded categories and the selected category', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__toggle').trigger('click');
            await flushPromises();

            await report('upsert', 'sneakers');

            expect(getTreeItem(wrapper, 'shoes').attributes('aria-expanded')).toBe('true');
            expect(getTreeItem(wrapper, 'shirts').classes()).toContain('is--active');
        });

        /** @characterization */
        it('should refresh once more for all changes reported while a refresh is running', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            const finishRefresh = holdNextSearch();
            await report('upsert', 'root');
            delete serverCategories.shoes;
            changeOnServer('clothing', { name: 'Apparel' });
            await report('delete', 'shoes');
            await report('upsert', 'clothing');

            search.mockClear();
            finishRefresh();
            await flushPromises();

            expect(search).toHaveBeenCalledTimes(1);
            expect(getChildIds(wrapper, 'root')).toEqual(['clothing', 'shirts']);
            expect(getName(wrapper, 'clothing')).toBe('Apparel');
        });

        /** @characterization */
        it('should reload the saved category and a saved new category together after the running refresh', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            const finishRefresh = holdNextSearch();
            await report('upsert', 'shoes');
            changeOnServer('root', { name: 'Catalogue' });
            search.mockClear();

            await saveSelectedCategory();
            await getTreeItem(wrapper, 'shoes').get('.sw-tree-item__after-action').trigger('click');
            await wrapper.get('.sw-tree-detail__edit-tree-item').setValue('Boots');
            await flushPromises();
            expect(search).not.toHaveBeenCalled();

            finishRefresh();
            await flushPromises();
            expect(search).toHaveBeenCalledTimes(1);
            expect([getName(wrapper, 'root'), getName(wrapper, 'boots')]).toEqual(['Catalogue', 'Boots']);
        });

        /** @characterization */
        it('should reload the saved category also when the reported changes fail to refresh', async () => {
            jest.spyOn(console, 'error').mockImplementation();
            const wrapper = await createWrapperWithSelectedCategory();
            const finishRefresh = holdNextSearch();
            await report('upsert', 'shoes');
            await report('upsert', 'clothing');
            changeOnServer('shirts', { name: 'Tops' });
            await saveSelectedCategory();
            search.mockRejectedValueOnce(new Error('search failed'));

            finishRefresh();
            await flushPromises();

            expect(getName(wrapper, 'shirts')).toBe('Tops');
        });

        /** @characterization */
        it('should log a failed refresh and keep refreshing', async () => {
            const consoleError = jest.spyOn(console, 'error').mockImplementation();
            const wrapper = await createWrapperWithSelectedCategory();
            const failure = new Error('search failed');
            search.mockRejectedValueOnce(failure);

            await report('upsert', 'shoes');
            changeOnServer('shoes', { name: 'Footwear' });
            await report('upsert', 'shoes');

            expect(consoleError).toHaveBeenCalledWith(expect.any(String), failure);
            expect(getName(wrapper, 'shoes')).toBe('Footwear');
        });

        /** @characterization */
        it('should drop a queued refresh and stop listening once it is unmounted', async () => {
            const wrapper = await createWrapperWithSelectedCategory();
            const finishRefresh = holdNextSearch();
            await report('upsert', 'shoes');
            await report('upsert', 'clothing');
            wrapper.unmount();
            search.mockClear();

            finishRefresh();
            await report('upsert', 'shoes');

            expect(search).not.toHaveBeenCalled();
        });
    });
});
