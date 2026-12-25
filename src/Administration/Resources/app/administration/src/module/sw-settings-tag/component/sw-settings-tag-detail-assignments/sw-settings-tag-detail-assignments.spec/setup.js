/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';

let parentComponent;

/** The tag detail modal that the last `createWrapper()` mounted, which holds the assignment changes. */
export function getParentComponent() {
    return parentComponent;
}
export const searchSpy = jest.fn();

export function getOfferedEntities(wrapper) {
    return wrapper
        .findComponent('.sw-settings-tag-detail-assignments__associations-grid')
        .props('dataSource')
        .map(({ entity }) => entity);
}

export async function createWrapper(acl = { can: () => true }) {
    searchSpy.mockClear();

    const responseMockAll = [
        {
            id: '0',
            name: 'Parent 1 with tag',
        },
        {
            id: '1',
            parentId: '0',
            name: 'Variant 1 with inherited tag',
        },
        {
            id: '2',
            parentId: '0',
            name: 'Variant 2 with own tag',
        },
        {
            id: '3',
            parentId: '0',
            name: 'Parent 2 with different tag',
        },
        {
            id: '4',
            parentId: '3',
            name: 'Variant inheriting from Parent 2',
        },
    ];
    const aggregationsInherited = {
        tags: {
            buckets: [
                { key: '0', tags: { count: 1 } },
                { key: '1', tags: { count: 1 } },
                { key: '2', tags: { count: 1 } },
            ],
        },
        parentTags: {
            buckets: [
                { key: '0', parentTags: { count: 0 } },
                { key: '1', parentTags: { count: 1 } },
                { key: '2', parentTags: { count: 1 } },
                { key: '3', parentTags: { count: 0 } },
                { key: '4', parentTags: { count: 1 } },
            ],
        },
    };
    const responseMockSelected = [
        {
            id: '0',
            name: 'Parent with tag',
        },
        {
            id: '2',
            parentId: '0',
            name: 'Variant 2 with own tag',
        },
    ];
    const aggregations = {
        tags: {
            buckets: [
                { key: '0', tags: { count: 1 } },
                { key: '1', tags: { count: 0 } },
                { key: '2', tags: { count: 1 } },
                { key: '3', tags: { count: 1 } },
                { key: '4', tags: { count: 0 } },
            ],
        },
    };

    parentComponent = mount(
        await wrapTestComponent('sw-settings-tag-detail-modal', {
            sync: true,
        }),
        {
            global: {
                renderStubDefaultSlot: true,
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            create: () => {
                                return {
                                    isNew: () => true,
                                };
                            },
                        }),
                    },
                    syncService: {},
                    acl: {
                        can: () => {
                            return true;
                        },
                    },
                },
                stubs: {
                    'sw-modal': true,
                    'sw-tabs': await wrapTestComponent('sw-tabs', {
                        sync: true,
                    }),
                    'sw-tabs-item': true,
                    'sw-text-field': true,
                    'sw-settings-tag-detail-assignments': true,
                    'sw-tabs-deprecated': true,
                    'sw-card-filter': true,
                },
            },
        },
    );

    const wrapper = mount(
        await wrapTestComponent('sw-settings-tag-detail-assignments', {
            sync: true,
        }),
        {
            props: {
                tag: {
                    id: '123',
                    isNew() {
                        return false;
                    },
                },
                toBeAdded: parentComponent.vm.assignmentsToBeAdded,
                toBeDeleted: parentComponent.vm.assignmentsToBeDeleted,
                initialCounts: {
                    products: 2,
                },
            },
            global: {
                renderStubDefaultSlot: true,
                provide: {
                    repositoryFactory: {
                        create: (entity) => ({
                            search: (criteria, context) => {
                                searchSpy(entity, criteria);
                                const response = context && context.inheritance ? responseMockAll : responseMockSelected;
                                response.aggregations =
                                    context && context.inheritance ? aggregationsInherited : aggregations;
                                response.total = response.length;

                                return Promise.resolve(response);
                            },
                            searchIds: jest.fn(() => Promise.resolve()),
                        }),
                    },
                    searchRankingService: {
                        isValidTerm: (term) => {
                            return term && term.trim().length >= 1;
                        },
                    },
                    acl,
                },
                stubs: {
                    'sw-card-section': true,
                    'sw-unchecked-areas-hint': await wrapTestComponent('sw-unchecked-areas-hint', { sync: true }),

                    'sw-container': true,
                    'sw-text-field': true,
                    'sw-settings-tag-detail-assignments': true,
                    'sw-tabs-deprecated': true,
                    'sw-card-filter': true,
                    'sw-data-grid': {
                        props: ['dataSource'],
                        template: '<div></div>',
                    },
                    'sw-checkbox-field': true,
                    'sw-inheritance-switch': true,
                    'sw-highlight-text': true,
                    'sw-product-variant-info': true,
                    'sw-media-preview-v2': true,
                    'sw-entity-listing': true,
                },
            },
        },
    );

    return wrapper;
}
