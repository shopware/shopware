/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';
import { createWrapper, getParentComponent } from './setup';

describe('module/sw-settings-tag/component/sw-settings-tag-detail-assignments', () => {
    it('should fetch all and assigned entities', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.vm.getList();

        await flushPromises();

        expect(wrapper.vm.entities).not.toBeNull();
        expect(Object.keys(wrapper.vm.preSelected)).toEqual(['0', '2']);

        await wrapper.setProps({
            toBeAdded: { orders: [] },
            toBeDeleted: { orders: [] },
        });
        await wrapper.vm.onAssignmentChange({
            entity: 'order',
            assignment: 'orders',
        });

        await wrapper.vm.onTermChange('');
        await wrapper.vm.onPageChange({
            page: 1,
            limit: 25,
        });

        expect(wrapper.vm.entities).not.toBeNull();
        expect(Object.keys(wrapper.vm.preSelected)).toEqual(['0', '2']);
    });

    it('should handle adding and removing of assignments including inheritance', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.vm.getList();

        await flushPromises();

        [
            { id: '0', parentId: null, expected: false },
            { id: '1', parentId: '0', expected: true },
            { id: '2', parentId: '0', expected: true },
            { id: '3', parentId: null, expected: false },
            { id: '4', parentId: null, expected: true },
        ].forEach(({ id, parentId, expected }) => {
            expect(wrapper.vm.parentHasTags(id, parentId)).toEqual(expected);
        });

        [
            { id: '0', parentId: null, expected: false },
            { id: '1', parentId: '0', expected: true },
            { id: '2', parentId: '0', expected: false },
            { id: '3', parentId: null, expected: false },
            { id: '4', parentId: '3', expected: true },
        ].forEach(({ id, parentId, expected }) => {
            expect(wrapper.vm.isInherited(id, parentId)).toEqual(expected);
        });

        [
            { id: '0', parentId: null, expected: false },
            { id: '1', parentId: '0', expected: true },
            { id: '2', parentId: '0', expected: true },
            { id: '3', parentId: null, expected: false },
            { id: '4', parentId: '3', expected: false },
        ].forEach(({ id, parentId, expected }) => {
            expect(wrapper.vm.hasInheritedTag(id, parentId)).toEqual(expected);
        });

        expect(wrapper.vm.getCount('products')).toBe(2);

        // remove the assignment of the parent, parent shouldn't have tags anymore
        wrapper.vm.onSelectionChange([], { id: '0' }, false);
        expect(wrapper.vm.getCount('products')).toBe(1);

        expect(wrapper.emitted('remove-assignment')).toHaveLength(1);
        expect(wrapper.emitted('remove-assignment')[0]).toEqual(['products', '0', { id: '0' }]);

        await getParentComponent().vm.removeAssignment('products', '0', { id: '0' });
        await flushPromises();

        [
            { id: '1', parentId: '0', expected: false },
            { id: '2', parentId: '0', expected: false },
        ].forEach(({ id, parentId, expected }) => {
            expect(wrapper.vm.parentHasTags(id, parentId)).toEqual(expected);
        });

        // re-add the assignment of the parent
        wrapper.vm.onSelectionChange([], { id: '0' }, true);
        expect(wrapper.vm.getCount('products')).toBe(2);
        // remove direct assignment of variant 2, should become inherited
        wrapper.vm.onSelectionChange([], { id: '2' }, false);

        expect(wrapper.emitted('remove-assignment')).toHaveLength(2);
        expect(wrapper.emitted('remove-assignment')[1]).toEqual(['products', '2', { id: '2' }]);

        await getParentComponent().vm.removeAssignment('products', '2', { id: '2' });
        await flushPromises();

        expect(wrapper.emitted('add-assignment')).toHaveLength(1);
        expect(wrapper.emitted('add-assignment')[0]).toEqual(['products', '0', { id: '0' }]);

        await getParentComponent().vm.addAssignment('products', '0', { id: '0' });
        await flushPromises();

        [
            { id: '1', parentId: '0', expected: true },
            { id: '2', parentId: '0', expected: true },
        ].forEach(({ id, parentId, expected }) => {
            expect(wrapper.vm.isInherited(id, parentId)).toEqual(expected);
        });
    });

    it('should search for inheritance of newly added and removed entities if selected only are shown', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.vm.getList();

        await flushPromises();

        wrapper.vm.onSelectionChange([], { id: '0' }, false);
        wrapper.vm.onSelectionChange([], { id: '3' }, true);

        await getParentComponent().vm.removeAssignment('products', '0', { id: '0' });
        await getParentComponent().vm.addAssignment('products', '3', { id: '3' });

        await wrapper.setData({
            showSelected: true,
        });

        await flushPromises();

        expect(wrapper.vm.entityRepository.searchIds).toHaveBeenCalledTimes(2);
    });

    it('should return assignment associations', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const associations = wrapper.vm.assignmentAssociations;
        const properties = {
            products: 'product',
            media: 'media',
            categories: 'category',
            customers: 'customer',
            orders: 'order',
            shippingMethods: 'shipping_method',
            newsletterRecipients: 'newsletter_recipient',
            landingPages: 'landing_page',
            rules: 'rule',
        };
        const expected = Object.entries(properties).map(([assignment, entity]) => {
            return {
                name: `sw-settings-tag.detail.assignments.${assignment}`,
                entity,
                assignment,
            };
        });

        expect(associations).toEqual(expected);
    });

    it('should return association columns', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const columns = wrapper.vm.assignmentAssociationsColumns;

        expect(columns[0].property).toBe('name');
    });

    it('should return entity columns', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const columns = wrapper.vm.entitiesColumns;

        expect(columns[0].property).toBe('name');
    });

    it('should return selected assignments', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        let selectedAssignments = wrapper.vm.selectedAssignments;

        expect(selectedAssignments['0'].id).toBe('0');
        expect(selectedAssignments['2'].id).toBe('2');

        await wrapper.setProps({
            toBeAdded: { products: [{ id: '3' }] },
            toBeDeleted: { products: [{ id: '2' }] },
        });

        selectedAssignments = wrapper.vm.selectedAssignments;

        expect(selectedAssignments['0'].id).toBe('0');
        expect(selectedAssignments['3'].id).toBe('3');
        expect(selectedAssignments.hasOwnProperty('2')).toBeFalsy();
    });

    /**
     * Only the first 25 variants inheriting a newly added or removed tag were taken into account
     * when the list was limited to selected entities.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24005
     */
    describe('variants inheriting a changed tag', () => {
        const variantIds = Array.from({ length: 30 }, (_, index) => `variant-${index}`);

        async function getListedIdFilters(toBeAdded, toBeDeleted) {
            const listCriteria = [];

            mount(
                await wrapTestComponent('sw-settings-tag-detail-assignments', {
                    sync: true,
                }),
                {
                    props: {
                        tag: { id: '123', isNew: () => false },
                        toBeAdded: { products: toBeAdded },
                        toBeDeleted: { products: toBeDeleted },
                        property: 'products',
                        entity: 'product',
                    },
                    global: {
                        provide: {
                            repositoryFactory: {
                                create: () => ({
                                    searchIds: (criteria) => {
                                        const data = variantIds.slice(0, criteria.limit ?? undefined);

                                        return Promise.resolve({ data, total: data.length });
                                    },
                                    search: (criteria) => {
                                        listCriteria.push(criteria);

                                        return Promise.resolve(Object.assign([], { total: 0, aggregations: {} }));
                                    },
                                }),
                            },
                            searchRankingService: {
                                isValidTerm: () => false,
                            },
                        },
                        stubs: {
                            'sw-card-section': true,
                            'sw-container': true,
                            'sw-card-filter': true,
                            'sw-data-grid': true,
                            'sw-entity-listing': true,
                        },
                    },
                },
            );
            await flushPromises();

            const findIdFilters = (filter, negated = false) => {
                if (filter.type === 'equalsAny' && filter.field === 'id') {
                    return [{ negated, ids: filter.value.split('|') }];
                }

                return (filter.queries ?? []).flatMap((query) => findIdFilters(query, negated || filter.type === 'not'));
            };

            return listCriteria.at(-1).filters.flatMap((filter) => findIdFilters(filter));
        }

        /** @regression */
        it('should list every variant inheriting a newly added tag', async () => {
            const idFilters = await getListedIdFilters({ parent: { id: 'parent' } }, {});

            expect(idFilters).toContainEqual({ negated: false, ids: variantIds });
        });

        /** @regression */
        it('should hide every variant inheriting a removed tag', async () => {
            const idFilters = await getListedIdFilters({}, { parent: { id: 'parent' } });

            expect(idFilters).toContainEqual({ negated: true, ids: variantIds });
        });
    });

    it('should increase and decrease counts on non existent properties', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.countIncrease('foo');

        expect(wrapper.vm.counts.foo).toBe(1);

        wrapper.vm.countDecrease('bar');

        expect(wrapper.vm.counts.bar).toBe(0);
    });
});
