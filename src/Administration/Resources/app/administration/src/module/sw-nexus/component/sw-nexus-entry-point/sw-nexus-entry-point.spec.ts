/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import type { Extension } from 'src/app/store/extensions.store';
import { getPublishedDataSets } from 'src/core/service/extension-api-data.service';

// Published data sets are updated with a debounce
const PUBLISH_DEBOUNCE_MS = 750;

function publishedContext(id: string): unknown {
    return getPublishedDataSets().find((dataSet) => dataSet.id === id)?.data;
}

const NEXUS_EXTENSION: Extension = {
    name: 'ShopwareNexusIngestionService',
    baseUrl: 'https://nexus.example.com/admin-ext/',
    permissions: {},
    type: 'app',
    active: true,
};

async function createWrapper(
    props: Record<string, unknown> = {},
    { privileges = ['sw-nexus.editor', 'product.editor'] }: { privileges?: string[] } = {},
) {
    const wrapper = mount(await wrapTestComponent('sw-nexus-entry-point', { sync: true }), {
        props: {
            entryPoint: 'low-stock-alert',
            requiredPrivilege: 'product.editor',
            ...props,
        },
        global: {
            provide: {
                acl: {
                    can: (privilege: string) => privileges.includes(privilege),
                },
            },
            stubs: {
                'sw-context-menu-item': await wrapTestComponent('sw-context-menu-item'),
            },
            directives: {
                tooltip: {},
            },
        },
    });
    await flushPromises();

    return wrapper;
}

describe('module/sw-nexus/component/sw-nexus-entry-point', () => {
    beforeEach(() => {
        jest.useFakeTimers();
        Shopware.Store.get('extensions').extensionsState = {
            [NEXUS_EXTENSION.name]: { ...NEXUS_EXTENSION },
        };
        Shopware.Store.get('modals').modals = [];
    });

    afterEach(() => {
        jest.useRealTimers();
    });

    /** @characterization */
    it('should render a button with the label of its entry point', async () => {
        const wrapper = await createWrapper(
            { entryPoint: 'order-sync', requiredPrivilege: 'order.viewer' },
            {
                privileges: ['sw-nexus.editor', 'order.viewer'],
            },
        );

        const button = wrapper.find('.sw-nexus-entry-point--order-sync');
        expect(button.exists()).toBe(true);
        expect(button.text()).toBe('sw-nexus.entryPoint.orderSync.label');
        expect(button.attributes('data-analytics-id')).toBe('sw-nexus.entry-point.order-sync');
    });

    /** @characterization */
    it('should render a context menu item for the context menu variant', async () => {
        const wrapper = await createWrapper({ variant: 'context-menu-item' });

        expect(wrapper.find('.sw-context-menu-item.sw-nexus-entry-point--low-stock-alert').exists()).toBe(true);
        expect(wrapper.find('.mt-button').exists()).toBe(false);
    });

    /** @characterization */
    it.each([
        [
            'the Nexus app is not installed',
            () => {
                Shopware.Store.get('extensions').extensionsState = {};
            },
        ],
        [
            'the Nexus app is inactive',
            () => {
                Shopware.Store.get('extensions').extensionsState[NEXUS_EXTENSION.name].active = false;
            },
        ],
        [
            'the extension is a plugin',
            () => {
                Shopware.Store.get('extensions').extensionsState[NEXUS_EXTENSION.name].type = 'plugin';
            },
        ],
    ])('should not render when %s', async (_, arrange) => {
        arrange();

        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-nexus-entry-point').exists()).toBe(false);
    });

    /** @characterization */
    it.each([
        ['the Nexus privilege', ['product.editor']],
        ['the privilege of the page', ['sw-nexus.editor']],
    ])('should not render without %s', async (_, privileges) => {
        const wrapper = await createWrapper({}, { privileges });

        expect(wrapper.find('.sw-nexus-entry-point').exists()).toBe(false);
    });

    /** @characterization */
    it('should open the wizard of its entry point in a modal of the Nexus app', async () => {
        const wrapper = await createWrapper({ entryPoint: 'pim-sync' });

        await wrapper.find('.sw-nexus-entry-point--pim-sync').trigger('click');

        expect(Shopware.Store.get('modals').modals).toEqual([
            expect.objectContaining({
                locationId: 'nexus-wizard-pim-sync',
                title: 'sw-nexus.entryPoint.pimSync.label',
                variant: 'large',
                closable: true,
                showFooter: false,
                baseUrl: NEXUS_EXTENSION.baseUrl,
            }),
        ]);
    });

    /** @characterization */
    it('should publish the context of its entry point for the wizard', async () => {
        await createWrapper(
            {
                entryPoint: 'marketing-sync',
                requiredPrivilege: 'promotion.viewer',
                source: 'promotion',
            },
            { privileges: ['sw-nexus.editor', 'promotion.viewer'] },
        );
        jest.advanceTimersByTime(PUBLISH_DEBOUNCE_MS);

        expect(publishedContext('sw-nexus-entry-point__marketingSync')).toEqual({
            entryPoint: 'marketing-sync',
            source: 'promotion',
            selectedIds: [],
        });
    });

    /** @characterization */
    it('should keep the published selection in sync with the list', async () => {
        const wrapper = await createWrapper({ selectedIds: ['product-1'] });
        jest.advanceTimersByTime(PUBLISH_DEBOUNCE_MS);

        expect(publishedContext('sw-nexus-entry-point__lowStockAlert')).toEqual(
            expect.objectContaining({ selectedIds: ['product-1'] }),
        );

        await wrapper.setProps({ selectedIds: ['product-1', 'product-2'] } as Record<string, unknown>);
        jest.advanceTimersByTime(PUBLISH_DEBOUNCE_MS);

        expect(publishedContext('sw-nexus-entry-point__lowStockAlert')).toEqual(
            expect.objectContaining({ selectedIds: ['product-1', 'product-2'] }),
        );
    });
});
