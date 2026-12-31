/**
 * @sw-package discovery
 */

import { mount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import 'src/module/sw-sales-channel/service/sales-channel-favorites.service';
import { allowDeprecation } from 'test/_helper_/deprecations';

const SWITCH_SELECTOR = '.sw-sales-channel-detail-base__store-api-mcp-switch';

function getSwitch(wrapper: VueWrapper) {
    return wrapper.getComponent<ComponentPublicInstance<Record<string, unknown>>>(SWITCH_SELECTOR);
}

async function createWrapper(typeId: string, storeApiMcpEnabled = false) {
    return mount(await wrapTestComponent('sw-sales-channel-detail-base', { sync: true }), {
        global: {
            stubs: {
                'mt-card': { template: '<div class="mt-card"><slot></slot></div>' },
                'sw-container': { template: '<div class="sw-container"><slot></slot></div>' },
                'sw-entity-single-select': true,
                'sw-text-field': true,
                'mt-number-field': true,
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
                'sw-agentic-commerce-tracking-config': true,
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
            salesChannel: { typeId },
            productExport: {},
            customFieldSets: [],
            storeApiMcpEnabled,
        },
    });
}

/**
 * The Status card holds the switch of the Store API MCP endpoint for Sales Channels that are reached through the Store API.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/24080
 * @seeException The decisions are recorded in the issue body, which has no comment link.
 */
describe('src/module/sw-sales-channel/view/sw-sales-channel-detail-base/store-api-mcp-switch', () => {
    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- registers a test double, not a feature
        Shopware.Service().register('timezoneService', () => ({
            getTimezoneOptions: () => [{ label: 'UTC', value: 'UTC' }],
        }));
    });

    beforeEach(() => {
        allowDeprecation('sw-sales-channel-detail-base.dateFilter is deprecated');
        Shopware.Store.get('session').setCurrentUser({ id: '8fe88c269c214ea68badf7ebe678ab96' } as Entity<'user'>);
        Object.assign(global, { activeAclRoles: ['sales_channel.editor'] });
    });

    /** @behavior */
    it.each<[string, string]>([
        ['storefront', Shopware.Defaults.storefrontSalesChannelTypeId],
        ['headless', Shopware.Defaults.apiSalesChannelTypeId],
    ])('should show the switch with the given value for a %s sales channel', async (_name, typeId) => {
        const wrapper = await createWrapper(typeId, true);
        await flushPromises();

        const mcpSwitch = getSwitch(wrapper);

        expect(mcpSwitch.props('modelValue')).toBe(true);
        expect(mcpSwitch.props('label')).toBe('sw-sales-channel.detail.labelInputStoreApiMcpEnabled');
        expect(mcpSwitch.props('helpText')).toBe('sw-sales-channel.detail.helpTextStoreApiMcpEnabled');
        expect(mcpSwitch.props('disabled')).toBeFalsy();
    });

    /** @behavior */
    it('should not show the switch for a sales channel without Store API access', async () => {
        const wrapper = await createWrapper(Shopware.Defaults.productComparisonTypeId);
        await flushPromises();

        expect(wrapper.find(SWITCH_SELECTOR).exists()).toBe(false);
    });

    /** @behavior */
    it('should emit the new value', async () => {
        const wrapper = await createWrapper(Shopware.Defaults.storefrontSalesChannelTypeId);
        await flushPromises();

        getSwitch(wrapper).vm.$emit('update:modelValue', true);
        await flushPromises();

        expect(wrapper.emitted('update:store-api-mcp-enabled')).toEqual([[true]]);
    });

    /** @behavior */
    it('should disable the switch without the sales channel editor privilege', async () => {
        Object.assign(global, { activeAclRoles: [] });

        const wrapper = await createWrapper(Shopware.Defaults.storefrontSalesChannelTypeId);
        await flushPromises();

        expect(getSwitch(wrapper).props('disabled')).toBe(true);
    });
});
