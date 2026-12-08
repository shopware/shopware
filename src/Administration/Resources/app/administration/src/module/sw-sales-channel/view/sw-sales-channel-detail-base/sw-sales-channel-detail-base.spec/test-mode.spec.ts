/**
 * @sw-package checkout
 */
import { mount } from '@vue/test-utils';
import 'src/module/sw-sales-channel/service/sales-channel-favorites.service';

const STOREFRONT_TYPE_ID = '8a243080f92e4c719546314b577cf82b';
const HEADLESS_TYPE_ID = 'f183ee5650cf4bdb8a774337575067a6';
const PRODUCT_COMPARISON_TYPE_ID = 'ed535e5722134ac1aa6524f73e26881b';

async function createWrapper(salesChannel: Record<string, unknown>) {
    return mount(await wrapTestComponent('sw-sales-channel-detail-base', { sync: true }), {
        global: {
            stubs: {
                'mt-card': { template: '<div class="mt-card"><slot></slot></div>' },
                'sw-container': { template: '<div class="sw-container"><slot></slot></div>' },
                'sw-entity-single-select': true,
                'sw-sales-channel-defaults-select': true,
                'router-link': true,
                'sw-multi-tag-ip-select': true,
                'sw-sales-channel-detail-hreflang': true,
                'sw-sales-channel-detail-domains': true,
                'sw-sales-channel-detail-test-mode': {
                    name: 'sw-sales-channel-detail-test-mode',
                    props: ['salesChannel'],
                    template: '<div class="sw-sales-channel-detail-test-mode"></div>',
                },
                'sw-agentic-commerce-tracking-config': true,
                'sw-category-tree-field': true,
                'mt-select': true,
                'sw-custom-field-set-renderer': true,
                'mt-banner': true,
                'sw-sales-channel-measurement': true,
            },
            provide: {
                salesChannelService: {},
                productExportService: {},
                knownIpsService: { getKnownIps: () => Promise.resolve() },
                repositoryFactory: {
                    create: () => ({
                        search: () => Promise.resolve([]),
                        get: () => Promise.resolve(null),
                    }),
                },
            },
        },
        props: {
            salesChannel,
            productExport: {},
            customFieldSets: [],
        },
    });
}

describe('src/module/sw-sales-channel/view/sw-sales-channel-detail-base/test-mode', () => {
    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- registers a test double, not a feature
        Shopware.Service().register('timezoneService', () => ({
            getTimezoneOptions: () => [{ label: 'UTC', value: 'UTC' }],
        }));
    });

    beforeEach(() => {
        Shopware.Store.get('session').setCurrentUser({ id: '8fe88c269c214ea68badf7ebe678ab96' } as Entity<'user'>);
    });

    /**
     * Sales channels get a button that opens the Storefront in test mode.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('shows the test mode card for a saved Storefront sales channel', async () => {
        const salesChannel = { id: 'sales-channel-id', typeId: STOREFRONT_TYPE_ID, _isNew: false };
        const wrapper = await createWrapper(salesChannel);
        await flushPromises();

        const card = wrapper.findComponent({ name: 'sw-sales-channel-detail-test-mode' });
        expect(card.exists()).toBe(true);
        expect(card.props('salesChannel')).toEqual(salesChannel);
    });

    /** @characterization */
    it('hides the test mode card while the Storefront sales channel is not saved', async () => {
        const wrapper = await createWrapper({ typeId: STOREFRONT_TYPE_ID, _isNew: true });
        await flushPromises();

        expect(wrapper.find('.sw-sales-channel-detail-test-mode').exists()).toBe(false);
    });

    /** @characterization */
    it.each([
        ['headless', HEADLESS_TYPE_ID],
        ['product comparison', PRODUCT_COMPARISON_TYPE_ID],
    ])('hides the test mode card for a %s sales channel', async (_, typeId) => {
        const wrapper = await createWrapper({ id: 'sales-channel-id', typeId, _isNew: false });
        await flushPromises();

        expect(wrapper.find('.sw-sales-channel-detail-test-mode').exists()).toBe(false);
    });
});
