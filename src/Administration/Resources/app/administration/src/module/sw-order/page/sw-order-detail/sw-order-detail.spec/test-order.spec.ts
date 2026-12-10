/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';

let mountedWrapper: VueWrapper | undefined;

async function createWrapper(isTest: boolean) {
    const order = {
        id: 'order-id',
        orderNumber: '10000',
        isTest,
        lineItems: [],
    };

    const wrapper = mount(await wrapTestComponent('sw-order-detail', { sync: true }), {
        props: {
            orderId: order.id,
        },
        global: {
            mocks: {
                $route: {
                    name: 'sw.order.detail.general',
                    params: { id: order.id },
                    meta: {
                        $module: {
                            routes: {
                                detail: {
                                    children: [{ name: 'sw.order.detail.general' }],
                                },
                            },
                        },
                    },
                },
                $router: {
                    push: jest.fn(),
                },
            },
            stubs: {
                'sw-page': {
                    template: `
                        <div class="sw-page">
                            <slot name="smart-bar-header"></slot>
                            <slot name="content"></slot>
                        </div>`,
                },
                'sw-card-view': {
                    template: '<div class="sw-card-view"><slot></slot></div>',
                },
                'mt-badge': {
                    template: '<span class="mt-badge"><slot></slot></span>',
                },
                'sw-tabs': true,
                'sw-tabs-item': true,
                'mt-tabs': true,
                'router-view': true,
                'sw-skeleton': true,
                'sw-language-switch': true,
                'sw-button-process': true,
                'sw-order-leave-page-modal': true,
                'sw-order-save-changes-beforehand-modal': true,
                'sw-extension-component-section': true,
            },
            provide: {
                repositoryFactory: {
                    create: () => ({
                        get: () => Promise.resolve(order),
                        hasChanges: () => false,
                        createVersion: () => Promise.resolve({ versionId: 'version-id' }),
                        deleteVersion: () => Promise.resolve(),
                        deleteVersionWithKeepalive: () => Promise.resolve(),
                    }),
                },
                orderService: {},
            },
        },
    });

    mountedWrapper = wrapper;
    await flushPromises();

    return wrapper;
}

describe('src/module/sw-order/page/sw-order-detail test order', () => {
    beforeEach(() => {
        Object.assign(global, { activeAclRoles: ['order.viewer'] });
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
        Shopware.Store.get('swOrderDetail').order = null;
        Shopware.Store.get('shopwareApps').selectedIds = [];
    });

    /**
     * The order detail tells the merchant what a test order leaves out.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('should show the test order banner for a test order', async () => {
        const wrapper = await createWrapper(true);
        const banner = wrapper.find('.sw-order-detail__test-order-alert');

        expect(banner.exists()).toBe(true);
        expect(banner.text()).toContain('sw-order.detail.textTestOrderInfo');
    });

    /**
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('should mark a test order with a badge in the header', async () => {
        const wrapper = await createWrapper(true);
        const badge = wrapper.find('.sw-order-detail__header .sw-order-detail__test-order-label');

        expect(badge.exists()).toBe(true);
        expect(badge.text()).toBe('sw-order.detail.labelTestOrder');
    });

    /**
     * The stamp lies on the cards and scrolls with them, so a test order is not mistaken for a real one, also on a screenshot.
     * Assistive technology skips it, because the badge and the banner already say so.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('should stamp a test order within the scrolling card view', async () => {
        const wrapper = await createWrapper(true);
        const stamp = wrapper.find('.sw-card-view .sw-order-detail__content .sw-order-detail__test-order-stamp');

        expect(stamp.exists()).toBe(true);
        expect(stamp.attributes('aria-hidden')).toBe('true');
        expect(stamp.text()).toBe('sw-order.detail.stampTestOrder');
    });

    /** @characterization */
    it('should show no badge, banner or stamp for a live order', async () => {
        const wrapper = await createWrapper(false);

        expect(wrapper.find('.sw-order-detail__header').exists()).toBe(true);
        expect(wrapper.find('.sw-order-detail__test-order-label').exists()).toBe(false);
        expect(wrapper.find('.sw-order-detail__test-order-alert').exists()).toBe(false);
        expect(wrapper.find('.sw-order-detail__test-order-stamp').exists()).toBe(false);
    });
});
