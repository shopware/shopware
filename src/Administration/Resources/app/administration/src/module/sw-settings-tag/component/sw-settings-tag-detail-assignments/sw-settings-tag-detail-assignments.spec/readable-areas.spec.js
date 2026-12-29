/**
 * @sw-package inventory
 */

import { createWrapper, searchSpy, getOfferedEntities } from './setup';

describe('module/sw-settings-tag/component/sw-settings-tag-detail-assignments', () => {
    /** @characterization */
    it('should only offer the areas the user can read and name the others', async () => {
        const wrapper = await createWrapper({
            can: (privilege) => ['media:read', 'customer:read'].includes(privilege),
        });
        await flushPromises();

        expect(getOfferedEntities(wrapper)).toEqual(['media', 'customer']);
        // Products are not readable, so the tab opens the first readable area instead
        expect(searchSpy).toHaveBeenLastCalledWith('media', expect.anything());

        const hint = wrapper.findComponent('.sw-settings-tag-detail-assignments__unchecked-areas-hint');
        expect(hint.props('textSnippet')).toBe('sw-settings-tag.detail.assignments.textUncheckedAreas');
        expect(hint.props('labels')).toEqual([
            'sw-settings-tag.detail.assignments.products',
            'sw-settings-tag.detail.assignments.categories',
            'sw-settings-tag.detail.assignments.orders',
            'sw-settings-tag.detail.assignments.shippingMethods',
            'sw-settings-tag.detail.assignments.newsletterRecipients',
            'sw-settings-tag.detail.assignments.landingPages',
            'sw-settings-tag.detail.assignments.rules',
        ]);
    });

    /** @characterization */
    it('should treat products as unreadable without the variant option reads', async () => {
        // The product list loads `options.group`, which the API rejects without these reads
        const wrapper = await createWrapper({
            can: (privilege) => ['product:read', 'media:read'].includes(privilege),
        });
        await flushPromises();

        expect(getOfferedEntities(wrapper)).toEqual(['media']);
    });

    /** @characterization */
    it('should not search when the user can read no area', async () => {
        const wrapper = await createWrapper({ can: () => false });
        await flushPromises();

        expect(searchSpy).not.toHaveBeenCalled();
        expect(wrapper.find('sw-container-stub[columns="300px 1fr"]').exists()).toBe(false);
        expect(
            wrapper.findComponent('.sw-settings-tag-detail-assignments__unchecked-areas-hint').props('labels'),
        ).toHaveLength(9);
    });
});
