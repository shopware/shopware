/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import 'src/module/sw-order/store/order.store';

let mountedWrapper: VueWrapper | undefined;

async function createWrapper(routeName = 'sw.order.create.general') {
    const wrapper = mount(await wrapTestComponent('sw-order-create', { sync: true }), {
        global: {
            mocks: {
                $route: { name: routeName },
            },
            stubs: {
                'sw-page': {
                    template: '<div class="sw-page"><slot name="smart-bar-header"></slot></div>',
                },
                'mt-badge': {
                    template: '<span class="mt-badge"><slot></slot></span>',
                },
            },
            provide: {
                repositoryFactory: {
                    create: () => ({}),
                },
            },
        },
    });

    mountedWrapper = wrapper;

    return wrapper;
}

describe('src/module/sw-order/page/sw-order-create test order', () => {
    beforeEach(() => {
        Shopware.Store.get('swOrder').$reset();
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
        Shopware.Store.get('swOrder').$reset();
    });

    /**
     * The test order flag cannot change once the order is saved, so the order shows it before saving.
     * @characterization
     */
    it('should mark a test order with a badge next to the title', async () => {
        Shopware.Store.get('swOrder').setTestOrder(true);

        const wrapper = await createWrapper();
        const badge = wrapper.find('.sw-order-create__test-order-label');

        expect(wrapper.find('h2').text()).toBe('sw-order.create.textNewOrder');
        expect(badge.exists()).toBe(true);
        expect(badge.text()).toBe('sw-order.detail.labelTestOrder');
    });

    /** @characterization */
    it('should show no badge for a live order', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('h2').text()).toBe('sw-order.create.textNewOrder');
        expect(wrapper.find('.sw-order-create__test-order-label').exists()).toBe(false);
    });

    /** @characterization */
    it('should show neither title nor badge while the initial modal is open', async () => {
        Shopware.Store.get('swOrder').setTestOrder(true);

        const wrapper = await createWrapper('sw.order.create.initial');

        expect(wrapper.find('h2').exists()).toBe(false);
        expect(wrapper.find('.sw-order-create__test-order-label').exists()).toBe(false);
    });
});
