/**
 * @sw-package checkout
 */
import { config, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';

const ENGLISH = 'language-en';
const GERMAN = 'language-de';

const paymentMethodNames: Record<string, string> = { [ENGLISH]: 'Invoice', [GERMAN]: 'Rechnung' };
const statusNames: Record<string, string> = { [ENGLISH]: 'Open', [GERMAN]: 'Offen' };

type RequestContext = { languageId: string; versionId?: string };

function createOrderRepository() {
    let versionCount = 0;

    return {
        createVersion: jest.fn(() => {
            versionCount += 1;

            return Promise.resolve({ ...Shopware.Context.api, versionId: `draft-${versionCount}` });
        }),
        deleteVersion: jest.fn(() => Promise.resolve()),
        deleteVersionWithKeepalive: jest.fn(() => Promise.resolve()),
        mergeVersion: jest.fn(() => Promise.resolve()),
        save: jest.fn(() => Promise.resolve()),
        get: jest.fn((id: string, context: RequestContext) =>
            Promise.resolve({
                id,
                versionId: context.versionId,
                lineItems: [{ id: 'line-item', type: 'custom' }],
                deliveries: [],
                paymentMethodName: paymentMethodNames[context.languageId],
            }),
        ),
        hasChanges: jest.fn(() => false),
    };
}

/**
 * Mounts `sw-order-detail` with the real language switch and an order view that, like the real ones,
 * shows data of the order and loads the status names on its own when it is created.
 */
async function createWrapper(orderRepository: ReturnType<typeof createOrderRepository>): Promise<VueWrapper> {
    delete config.global.mocks.$router;
    delete config.global.mocks.$route;

    const orderView = {
        data: () => ({ statusName: statusNames[Shopware.Context.api.languageId as string] }),
        computed: {
            paymentMethodName: () =>
                (Shopware.Store.get('swOrderDetail').order as unknown as { paymentMethodName: string }).paymentMethodName,
        },
        template: '<div class="order-view">{{ paymentMethodName }} {{ statusName }}</div>',
    };

    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            {
                name: 'sw.order.detail',
                path: '/sw/order/detail/:id',
                component: await wrapTestComponent('sw-order-detail', { sync: true }),
                props: (route) => ({ orderId: route.params.id }),
                meta: { $module: { routes: { detail: { children: [] } } } },
                children: [{ name: 'sw.order.detail.general', path: 'general', component: orderView }],
            },
        ],
    });

    await router.push('/sw/order/detail/order-a/general');

    const wrapper = mount(
        { template: '<router-view />' },
        {
            global: {
                // a failed save rejects to stop the language switch
                config: { errorHandler: () => {} },
                plugins: [router],
                stubs: {
                    'sw-page': {
                        template: '<div><slot name="language-switch"></slot><slot name="content"></slot></div>',
                    },
                    'sw-language-switch': await wrapTestComponent('sw-language-switch', { sync: true }),
                    'sw-entity-single-select': {
                        emits: ['update:value'],
                        template: `<button class="switch-to-german" @click="$emit('update:value', '${GERMAN}')"></button>`,
                    },
                    'sw-modal': {
                        template: '<div class="unsaved-changes"><slot></slot><slot name="modal-footer"></slot></div>',
                    },
                    'sw-card-view': { template: '<div><slot></slot></div>' },
                    'sw-order-leave-page-modal': true,
                    'sw-order-save-changes-beforehand-modal': true,
                    'sw-extension-component-section': true,
                    'sw-skeleton': true,
                },
                provide: {
                    acl: { can: () => true },
                    repositoryFactory: { create: () => orderRepository },
                    orderService: { updateOrderAddresses: () => Promise.resolve() },
                },
            },
        },
    );
    await flushPromises();

    return wrapper;
}

async function click(wrapper: VueWrapper, selector: string): Promise<void> {
    await wrapper.find(selector).trigger('click');
    await flushPromises();
}

async function editOrder(): Promise<void> {
    Shopware.Store.get('swOrderDetail').setOrderAddressIds({
        orderAddressId: 'order-address' as EntityKey<'order_address'>,
        customerAddressId: 'customer-address' as EntityKey<'customer_address'>,
        type: 'billing',
        edited: false,
    });
    await flushPromises();
}

/**
 * The open order was not reloaded when the content language changed, so the page showed mixed languages.
 * @regression
 * @see https://github.com/shopware/shopware/issues/24605
 */
describe('src/module/sw-order/page/sw-order-detail content language', () => {
    const initialLanguageId = Shopware.Context.api.languageId;
    let wrapper: VueWrapper;
    let orderRepository: ReturnType<typeof createOrderRepository>;

    beforeEach(async () => {
        Shopware.Store.get('swOrderDetail').$reset();
        Shopware.Context.api.languageId = ENGLISH as EntityKey<'language'>;

        orderRepository = createOrderRepository();
        wrapper = await createWrapper(orderRepository);
    });

    afterEach(() => {
        wrapper.unmount();
        Shopware.Context.api.languageId = initialLanguageId;
    });

    it('shows the order and the data loaded by its view in the new language', async () => {
        expect(wrapper.find('.order-view').text()).toBe('Invoice Open');

        await click(wrapper, '.switch-to-german');

        expect(wrapper.find('.unsaved-changes').exists()).toBe(false);
        expect(wrapper.find('.order-view').text()).toBe('Rechnung Offen');
        expect(orderRepository.deleteVersion).toHaveBeenCalledWith('order-a', 'draft-1');
        expect(Shopware.Store.get('swOrderDetail').versionContext).toEqual(
            expect.objectContaining({ languageId: GERMAN, versionId: 'draft-2' }),
        );
    });

    it('keeps the language and the edits until the user decides about unsaved changes', async () => {
        await editOrder();
        await click(wrapper, '.switch-to-german');

        expect(wrapper.find('.unsaved-changes').exists()).toBe(true);
        expect(wrapper.find('.order-view').text()).toBe('Invoice Open');

        await click(wrapper, '#sw-language-switch-close-button');

        expect(Shopware.Context.api.languageId).toBe(ENGLISH);
        expect(Shopware.Store.get('swOrderDetail').orderAddressIds).toHaveLength(1);
    });

    it('discards the edits when the user continues without saving', async () => {
        await editOrder();
        await click(wrapper, '.switch-to-german');
        await click(wrapper, '#sw-language-switch-revert-changes-button');

        expect(orderRepository.save).not.toHaveBeenCalled();
        expect(orderRepository.deleteVersion).toHaveBeenCalledWith('order-a', 'draft-1');
        expect(Shopware.Store.get('swOrderDetail').orderAddressIds).toEqual([]);
        expect(wrapper.find('.order-view').text()).toBe('Rechnung Offen');
    });

    it('saves the edits before it changes the language', async () => {
        await editOrder();
        await click(wrapper, '.switch-to-german');
        await click(wrapper, '#sw-language-switch-save-changes-button');

        expect(orderRepository.mergeVersion).toHaveBeenCalledWith('draft-1');
        expect(wrapper.find('.order-view').text()).toBe('Rechnung Offen');
    });

    it('keeps the language and the edits when saving them fails', async () => {
        orderRepository.save.mockRejectedValue(new Error('Order could not be saved'));

        await editOrder();
        await click(wrapper, '.switch-to-german');
        await click(wrapper, '#sw-language-switch-save-changes-button');

        expect(Shopware.Context.api.languageId).toBe(ENGLISH);
        expect(orderRepository.deleteVersion).not.toHaveBeenCalled();
        expect(Shopware.Store.get('swOrderDetail').orderAddressIds).toHaveLength(1);
        expect(wrapper.find('.order-view').text()).toBe('Invoice Open');
    });
});
