/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import type { Extension } from 'src/app/store/extensions.store';

const NEXUS_EXTENSION: Extension = {
    name: 'ShopwareNexusIngestionService',
    baseUrl: 'https://nexus.example.com/admin-ext/',
    permissions: {},
    type: 'app',
    active: true,
};

async function createWrapper(
    props: Record<string, unknown> = {},
    { privileges = ['app.ShopwareNexusIngestionService', 'product.editor'] }: { privileges?: string[] } = {},
) {
    // The extensions store reads the app privilege through the ACL service
    // @ts-expect-error - global test helper
    global.activeAclRoles = privileges;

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
        Shopware.Store.get('extensions').extensionsState = {
            [NEXUS_EXTENSION.name]: { ...NEXUS_EXTENSION },
        };
        Shopware.Store.get('modals').modals = [];
    });

    /** @characterization */
    it('should render a button with the label of its entry point', async () => {
        const wrapper = await createWrapper(
            { entryPoint: 'order-sync', requiredPrivilege: 'order.viewer' },
            {
                privileges: ['app.ShopwareNexusIngestionService', 'order.viewer'],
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
    it('should render for a role that may use all apps', async () => {
        const wrapper = await createWrapper({}, { privileges: ['app.all', 'product.editor'] });

        expect(wrapper.find('.sw-nexus-entry-point').exists()).toBe(true);
    });

    /** @characterization */
    it.each([
        ['the app privilege', ['product.editor']],
        ['the privilege of the page', ['app.ShopwareNexusIngestionService']],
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
    it('should open the wizard location of the page that opened it', async () => {
        const wrapper = await createWrapper(
            {
                entryPoint: 'marketing-sync',
                requiredPrivilege: 'promotion.viewer',
                source: 'promotion',
            },
            { privileges: ['app.ShopwareNexusIngestionService', 'promotion.viewer'] },
        );

        await wrapper.find('.sw-nexus-entry-point--marketing-sync').trigger('click');

        expect(Shopware.Store.get('modals').modals).toEqual([
            expect.objectContaining({ locationId: 'nexus-wizard-marketing-sync-promotion' }),
        ]);
    });
});
