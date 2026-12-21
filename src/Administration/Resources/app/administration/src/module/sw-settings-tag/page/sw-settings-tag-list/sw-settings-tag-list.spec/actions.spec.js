/**
 * @sw-package inventory
 */

import { createWrapper, connections, deleteEndpoint, cloneEndpoint } from './setup';

describe('module/sw-settings-tag/page/sw-settings-tag-list', () => {
    it('should be able to create a new tag', async () => {
        const wrapper = await createWrapper(['tag.creator']);
        await flushPromises();

        const addButton = wrapper.find('.sw-settings-tag-list__button-create');

        expect(addButton.attributes().disabled).toBeFalsy();

        const duplicateMenuItem = wrapper.find('.sw-settings-tag-list__duplicate-action');

        expect(duplicateMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should not be able to create a new tag', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const addButton = wrapper.find('.sw-settings-tag-list__button-create');

        expect(addButton.attributes('disabled')).toBeDefined();

        const duplicateMenuItem = wrapper.find('.sw-settings-tag-list__duplicate-action');

        expect(duplicateMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to edit a tag', async () => {
        const wrapper = await createWrapper(['tag.editor']);
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-settings-tag-list__edit-action');

        expect(editMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should not be able to edit a tag', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-settings-tag-list__edit-action');

        expect(editMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to delete a tag', async () => {
        const wrapper = await createWrapper(['tag.deleter']);
        await flushPromises();

        const deleteMenuItem = wrapper.find('.sw-settings-tag-list__delete-action');

        expect(deleteMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should not be able to delete a tag', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const deleteMenuItem = wrapper.find('.sw-settings-tag-list__delete-action');

        expect(deleteMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should return summary of total connections', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const expected = {};
        Object.entries(connections).forEach(([propertyName, count]) => {
            if (!count) {
                return;
            }

            expected[propertyName] = count;
        });
        const counts = wrapper.vm.getCounts('1');

        expect(counts).toEqual(expected);
    });

    it('should return total of single assignment', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.getPropertyCounting('products', '1')).toBe(412);
        expect(wrapper.vm.getPropertyCounting('invalid', '1')).toBe(0);
        expect(wrapper.vm.getPropertyCounting('products', 'invalid')).toBe(0);
    });

    it('should use tag api service for duplicate filter', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({
            sortBy: 'products',
        });
        await flushPromises();

        expect(wrapper.vm.total).toBe(2);

        await wrapper.setData({
            duplicateFilter: true,
        });

        wrapper.vm.onFilter();
        await flushPromises();

        expect(wrapper.vm.tagApiService.filterIds).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.total).toBe(1);
    });

    it('should return sorted many to many assignment filter options', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const options = wrapper.vm.assignmentFilterOptions;

        const expected = [
            'categories',
            'customers',
            'landingPages',
            'media',
            'newsletterRecipients',
            'orders',
            'products',
            'rules',
            'shippingMethods',
        ].map((value) => {
            return {
                value,
                label: `sw-settings-tag.list.assignments.filter.${value}`,
            };
        });

        expect(options).toEqual(expected);
    });

    it('should return count of filters', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(0).toEqual(wrapper.vm.filterCount);

        await wrapper.setData({
            emptyFilter: true,
        });

        expect(1).toEqual(wrapper.vm.filterCount);

        await wrapper.setData({
            duplicateFilter: true,
        });

        expect(2).toEqual(wrapper.vm.filterCount);
    });

    it('should open delete modal and request delete endpoint', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.showDeleteModal).toBeFalsy();

        wrapper.vm.onDelete('foo');

        expect(wrapper.vm.showDeleteModal).toBe('foo');

        wrapper.vm.onCloseDeleteModal();

        expect(wrapper.vm.showDeleteModal).toBeFalsy();

        wrapper.vm.onConfirmDelete('foo');

        expect(deleteEndpoint).toHaveBeenCalledTimes(1);
    });

    it('should open clone modal and request cl endpoint', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.showDuplicateModal).toBeFalsy();

        wrapper.vm.onDuplicate({ id: 'foo', name: 'bar' });

        expect(wrapper.vm.showDuplicateModal).toBe('foo');

        wrapper.vm.onCloseDuplicateModal();

        expect(wrapper.vm.showDuplicateModal).toBeFalsy();

        wrapper.vm.onConfirmDuplicate('foo');

        expect(cloneEndpoint).toHaveBeenCalledTimes(1);
    });

    it('should open detail modal', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.onDetail('foo', 'bar', 'baz');
        await flushPromises();

        expect(wrapper.vm.showDetailModal).toBe('foo');
        expect(wrapper.vm.detailProperty).toBe('bar');
        expect(wrapper.vm.detailEntity).toBe('baz');
    });

    it('should offer the create action in the empty state when no tag exists', async () => {
        const wrapper = await createWrapper([
            'tag.creator',
        ]);
        await flushPromises();
        await wrapper.setData({ isLoading: false, total: 0 });

        expect(wrapper.find('.mt-empty-state__headline').text()).toBe('sw-settings-tag.list.titleEmptyStateList');

        const createButton = wrapper.find('.mt-empty-state__button .mt-button');

        expect(createButton.exists()).toBe(true);
        expect(createButton.attributes('disabled')).toBeUndefined();
    });

    it('should not offer the create action when a search has no hits', async () => {
        const wrapper = await createWrapper([
            'tag.creator',
        ]);
        await flushPromises();
        await wrapper.setData({ isLoading: false, total: 0, term: 'zzzqqqnothing' });

        // a search without hits is not an empty tag list, so it offers no create action
        expect(wrapper.find('.mt-empty-state__headline').text()).toBe('sw-empty-state.messageNoResultTitle');
        expect(wrapper.find('.mt-empty-state__button').exists()).toBe(false);
    });

    it.each([
        [
            'assignmentFilter',
            { assignmentFilter: ['products'] },
        ],
        [
            'emptyFilter',
            { emptyFilter: true },
        ],
        [
            'duplicateFilter',
            { duplicateFilter: true },
        ],
    ])('should not offer the create action when %s leaves no hits', async (_name, filter) => {
        const wrapper = await createWrapper([
            'tag.creator',
        ]);
        await flushPromises();
        await wrapper.setData({ isLoading: false, total: 0, ...filter });

        // the filter dropdown narrows an existing list, so this is a no-result state too
        expect(wrapper.vm.filterCount).toBeGreaterThan(0);
        expect(wrapper.find('.mt-empty-state__headline').text()).toBe('sw-empty-state.messageNoResultTitle');
        expect(wrapper.find('.mt-empty-state__button').exists()).toBe(false);
    });
});
