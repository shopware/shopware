/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import type { Cart } from '../../../order.types';
import 'src/module/sw-order/mixin/cart-notification.mixin';

type ChildEmitter = {
    vm: { $emit: (event: string, ...args: unknown[]) => void };
};

let mountedWrapper: VueWrapper | undefined;

async function createWrapper() {
    const wrapper = mount(await wrapTestComponent('sw-order-create-initial-modal', { sync: true }), {
        global: {
            stubs: {
                'sw-modal': {
                    template: '<div class="sw-modal"><slot name="default"></slot><slot name="modal-footer"></slot></div>',
                },
                'sw-tabs': {
                    template: '<div class="sw-tabs"><slot name="content" v-bind="{ active: \'options\' }"></slot></div>',
                },
                'sw-tabs-item': true,
                'sw-order-customer-grid': true,
                'sw-order-line-items-grid-sales-channel': true,
                'sw-order-create-options': {
                    name: 'SwOrderCreateOptionsStub',
                    props: ['testOrder'],
                    emits: ['test-order-toggle'],
                    template: '<div class="sw-order-create-options"></div>',
                },
            },
        },
    });

    mountedWrapper = wrapper;

    return wrapper;
}

async function previewOrder(wrapper: VueWrapper): Promise<void> {
    await wrapper.find('.sw-order-create-initial-modal__button-preview').trigger('click');
    await flushPromises();
}

async function keepsTheToggleWhenPreviewing(): Promise<void> {
    const wrapper = await createWrapper();
    const options = wrapper.findComponent({ name: 'SwOrderCreateOptionsStub' });

    (options as unknown as ChildEmitter).vm.$emit('test-order-toggle', true);
    await flushPromises();

    expect(options.props('testOrder')).toBe(true);

    await previewOrder(wrapper);

    expect(wrapper.emitted('order-preview')).toBeTruthy();
    expect(Shopware.Store.get('swOrder').testOrder).toBe(true);
}

describe('src/module/sw-order/component/sw-order-create-initial-modal test order toggle', () => {
    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- registers a test double, not a feature
        Shopware.Service().register('contextStoreService', () => {
            return {
                updateContext: () => Promise.resolve({}),
            } as unknown as ServiceContainer['contextStoreService'];
        });
    });

    beforeEach(() => {
        Shopware.Store.get('swOrder').$reset();
        Shopware.Store.get('swOrder').setCustomer({
            id: 'customer-id',
            salesChannelId: 'sales-channel-id',
        } as unknown as Entity<'customer'>);
        Shopware.Store.get('swOrder').setCart({
            token: 'is-exactly-32-chars-as-required-',
            lineItems: [],
            deliveries: [],
        } as unknown as Cart);
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
        Shopware.Store.get('swOrder').$reset();
    });

    /**
     * The create order screen's "test order" toggle reaches the order that the merchant saves after the preview.
     * @deprecated tag:v6.8.0 - Test will be removed together with the `sw-tabs` layout of the modal.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it.deprecated('v6.8.0.0')(
        'should keep the test order toggle for the order when previewing it',
        keepsTheToggleWhenPreviewing,
    );

    /**
     * The create order screen's "test order" toggle reaches the order that the merchant saves after the preview.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should keep the test order toggle for the order when previewing it in the meteor tabs',
        keepsTheToggleWhenPreviewing,
    );

    /** @characterization */
    it('should not carry the test order toggle of an earlier order into the next one', async () => {
        Shopware.Store.get('swOrder').setTestOrder(true);

        const wrapper = await createWrapper();

        expect(wrapper.findComponent({ name: 'SwOrderCreateOptionsStub' }).props('testOrder')).toBe(false);

        await previewOrder(wrapper);

        expect(Shopware.Store.get('swOrder').testOrder).toBe(false);
    });
});
