/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';

export const connections = {
    products: 412,
    media: 112,
    categories: 16,
    customers: 1,
    orders: 33,
    shippingMethods: 0,
    newsletterRecipients: 0,
    landingPages: 3,
    rules: 0,
};
// Reads that make every assignment area of a tag readable
export const allAreaReads = [
    'product:read',
    'property_group_option:read',
    'property_group:read',
    'media:read',
    'category:read',
    'customer:read',
    'order:read',
    'order_customer:read',
    'shipping_method:read',
    'newsletter_recipient:read',
    'landing_page:read',
    'rule:read',
];
export const deleteEndpoint = jest.fn(() => Promise.resolve());
export const cloneEndpoint = jest.fn(() => Promise.resolve());
export const searchEndpoint = jest.fn();

export async function createWrapper(privileges = [], areaReads = allAreaReads, query = {}) {
    const responseMock = [
        {
            id: '1',
            name: 'ExampleTag',
        },
        {
            id: '2',
            name: 'AnotherExampleTag',
        },
    ];

    responseMock.aggregations = {};
    responseMock.total = 2;
    searchEndpoint.mockReset();
    searchEndpoint.mockResolvedValue(responseMock);

    Object.keys(connections).forEach((connection) => {
        responseMock.aggregations[connection] = {
            buckets: [
                {
                    key: '1',
                    [connection]: {
                        count: connections[connection],
                    },
                },
            ],
        };
    });

    return mount(
        await wrapTestComponent('sw-settings-tag-list', {
            sync: true,
        }),
        {
            global: {
                renderStubDefaultSlot: true,
                mocks: {
                    $route: {
                        query: {
                            page: 1,
                            limit: 25,
                            ...query,
                        },
                        meta: {
                            $module: {
                                icon: 'regular-tag',
                            },
                        },
                    },
                },
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            search: searchEndpoint,

                            delete: deleteEndpoint,

                            clone: cloneEndpoint,
                        }),
                    },
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier) || areaReads.includes(identifier);
                        },
                    },
                    searchRankingService: {
                        isValidTerm: (term) => {
                            return term && term.trim().length >= 1;
                        },
                    },
                    tagApiService: {
                        filterIds: jest.fn(() => Promise.resolve({ total: 1, ids: ['1'] })),
                    },
                },
                stubs: {
                    'sw-page': {
                        template: `
                    <div class="sw-page">
                        <slot name="search-bar"></slot>
                        <slot name="smart-bar-back"></slot>
                        <slot name="smart-bar-header"></slot>
                        <slot name="language-switch"></slot>
                        <slot name="smart-bar-actions"></slot>
                        <slot name="side-content"></slot>
                        <slot name="content"></slot>
                        <slot name="sidebar"></slot>
                        <slot></slot>
                    </div>
                `,
                    },
                    'sw-card-view': {
                        template: `
                    <div class="sw-card-view">
                        <slot></slot>
                    </div>
                `,
                    },
                    'mt-card': {
                        template: `
                    <div class="mt-card">
                        <slot name="toolbar"></slot>
                        <slot name="grid"></slot>
                    </div>
                `,
                    },
                    'sw-entity-listing': {
                        props: ['items', 'dataSource', 'columns'],
                        template: `
                    <div>
                        <slot name="bulk-additional" v-bind="{ selectionCount: 2 }"></slot>
                        <slot name="bulk-modals-additional" v-bind="{ selection: {}, ids: [] }"></slot>
                        <template v-for="item in (dataSource || items)">
                            <slot name="actions" v-bind="{ item }"></slot>
                        </template>
                    </div>
                `,
                    },
                    'sw-context-menu-item': true,
                    'sw-search-bar': true,
                    'mt-loader': true,
                    'sw-modal': true,
                    'sw-empty-state': true,
                    'sw-card-filter': true,
                    'sw-context-menu-divider': true,

                    'sw-multi-select': {
                        props: ['options'],
                        template: '<div></div>',
                    },
                    'sw-context-button': true,

                    'sw-label': true,
                    'sw-unchecked-areas-hint': await wrapTestComponent('sw-unchecked-areas-hint', { sync: true }),
                    'sw-text-field': true,
                    'sw-settings-tag-detail-modal': true,
                },
            },
        },
    );
}
