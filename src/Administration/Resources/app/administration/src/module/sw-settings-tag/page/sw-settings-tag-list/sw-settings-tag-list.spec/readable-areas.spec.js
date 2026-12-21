/**
 * @sw-package inventory
 */

import { createWrapper, allAreaReads, searchEndpoint } from './setup';

describe('module/sw-settings-tag/page/sw-settings-tag-list', () => {
    /** @characterization */
    it('should only count, sort and filter the areas the user can read', async () => {
        const wrapper = await createWrapper(
            [],
            [
                'product:read',
                'property_group_option:read',
                'property_group:read',
                'media:read',
            ],
        );
        await flushPromises();

        const aggregationNames = searchEndpoint.mock.calls[0][0].aggregations.map(({ name }) => name);
        expect(aggregationNames).toEqual(['products', 'media']);
        const columns = wrapper.findComponent('.sw-settings-tag-list__grid').props('columns');
        expect(columns.map(({ property }) => property)).toEqual(['name', 'products', 'media']);
        const filterOptions = wrapper.findComponent('.sw-settings-tag-list__filter-assignment-select').props('options');
        expect(filterOptions.map(({ value }) => value)).toEqual(['media', 'products']);

        const hint = wrapper.findComponent('.sw-settings-tag-list__unchecked-areas-hint');
        expect(hint.isVisible()).toBe(true);
        expect(hint.props('textSnippet')).toBe('sw-settings-tag.list.textUncheckedAreas');
        expect(hint.props('labels')).toEqual([
            'sw-settings-tag.detail.assignments.categories',
            'sw-settings-tag.detail.assignments.customers',
            'sw-settings-tag.detail.assignments.orders',
            'sw-settings-tag.detail.assignments.shippingMethods',
            'sw-settings-tag.detail.assignments.newsletterRecipients',
            'sw-settings-tag.detail.assignments.landingPages',
            'sw-settings-tag.detail.assignments.rules',
        ]);
    });

    /** @characterization */
    it('should not show the unchecked areas hint when every area is readable', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.find('.sw-settings-tag-list__unchecked-areas-hint').exists()).toBe(false);
    });

    /** @characterization */
    it.each([
        ['every area is readable', allAreaReads, true],
        ['one area is not readable', allAreaReads.filter((read) => read !== 'rule:read'), false],
    ])('should enable merging tags only when %s', async (_name, areaReads, expected) => {
        // Merging deletes the merged tags, which would drop their assignments in unreadable areas
        const wrapper = await createWrapper(['tag.creator', 'tag.deleter'], areaReads);
        await flushPromises();
        const link = wrapper.find('.sw-settings-tag-list__bulk-merge-link');
        expect(link.classes('is--disabled')).toBe(!expected);
        expect(link.attributes('aria-disabled')).toBe(String(!expected));
        await link.trigger('click');
        expect(wrapper.find('sw-modal-stub').exists()).toBe(expected);
    });

    /** @characterization */
    it('should hide merging tags without the privileges to create and delete tags', async () => {
        const wrapper = await createWrapper(['tag.creator'], allAreaReads);
        await flushPromises();
        expect(wrapper.find('.sw-settings-tag-list__bulk-merge-link').exists()).toBe(false);
    });

    /**
     * A sort from the URL on an unreadable area sent a field sort on the bare association, which the DAL rejects.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23126#discussion_r5003376988
     */
    it('should sort by name when the sorted area is not readable', async () => {
        await createWrapper([], ['media:read'], { sortBy: 'products', sortDirection: 'DESC' });
        await flushPromises();

        expect(searchEndpoint.mock.calls[0][0].sortings).toEqual([expect.objectContaining({ field: 'name' })]);
    });
});
