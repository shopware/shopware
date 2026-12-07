/**
 * @sw-package discovery
 */

import { mount } from '@vue/test-utils';
import 'src/module/sw-sales-channel/service/sales-channel-favorites.service';
import { deprecations } from 'test/_helper_/deprecations';

const TRACKING_CONFIG_DEPRECATION = 'The component "sw-agentic-commerce-tracking-config" is deprecated';

async function createWrapper(salesChannel) {
    return mount(await wrapTestComponent('sw-sales-channel-detail-base', { sync: true }), {
        global: {
            stubs: {
                'sw-silence-deprecations': await wrapTestComponent('sw-silence-deprecations', { sync: true }),
                'sw-agentic-commerce-tracking-config': await wrapTestComponent('sw-agentic-commerce-tracking-config', {
                    sync: true,
                }),
                'mt-card': { template: '<div class="mt-card"><slot></slot></div>' },
                'sw-container': { template: '<div class="sw-container"><slot></slot></div>' },
                'mt-text-field': {
                    props: ['modelValue', 'disabled'],
                    template: '<input type="text" class="mt-text-field" :value="modelValue" />',
                },
                'sw-text-field': true,
                'mt-number-field': true,
                'sw-entity-single-select': true,
                'sw-single-select': true,
                'sw-sales-channel-defaults-select': true,
                'router-link': true,
                'sw-radio-field': true,
                'sw-multi-tag-ip-select': true,
                'sw-select-number-field': true,
                'sw-select-field': true,
                'sw-help-text': true,
                'sw-sales-channel-detail-hreflang': true,
                'sw-sales-channel-detail-domains': true,
                'sw-category-tree-field': true,
                'mt-select': true,
                'sw-custom-field-set-renderer': true,
                'sw-form-field-renderer': true,
                'mt-banner': true,
                'sw-sales-channel-measurement': true,
                'sw-time-ago': true,
            },
            provide: {
                salesChannelService: {},
                productExportService: {},
                knownIpsService: { getKnownIps: () => Promise.resolve() },
                systemConfigApiService: {
                    getConfig: () => Promise.resolve([]),
                    getValues: () => Promise.resolve({}),
                    saveValues: () => Promise.resolve(),
                },
                repositoryFactory: {
                    create: () => ({
                        search: () => Promise.resolve([]),
                        get: () => Promise.resolve(null),
                        delete: () => Promise.resolve(),
                    }),
                },
            },
            mocks: {
                $router: { resolve: () => ({ href: '/' }) },
            },
        },
        props: {
            salesChannel,
            productExport: {},
            customFieldSets: [],
        },
    });
}

describe('src/module/sw-sales-channel/view/sw-sales-channel-detail-base/agentic-commerce-tracking-config', () => {
    beforeAll(() => {
        Shopware.Service().register('timezoneService', () => ({
            getTimezoneOptions: () => [{ label: 'UTC', value: 'UTC' }],
        }));
    });

    beforeEach(() => {
        Shopware.Store.get('session').setCurrentUser({ id: '8fe88c269c214ea68badf7ebe678ab96' });
        global.activeAclRoles = ['sales_channel.editor'];
    });

    /**
     * Opening the page of an Agentic Commerce sales channel reported the deprecated tracking config component.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22157
     */
    // @deprecated tag:v6.8.0 - Test will be removed together with `sw-agentic-commerce-tracking-config`.
    it.deprecated('v6.8.0.0')(
        'renders the tracking config of an agentic commerce channel without reporting its deprecation',
        async () => {
            const wrapper = await createWrapper({
                typeId: Shopware.Defaults.agenticCommerceTypeId,
                configuration: {},
            });
            await flushPromises();

            expect(wrapper.find('.sw-agentic-commerce-tracking-config').exists()).toBe(true);
            expect(deprecations).not.toHaveTriggered(TRACKING_CONFIG_DEPRECATION);
        },
    );
});
