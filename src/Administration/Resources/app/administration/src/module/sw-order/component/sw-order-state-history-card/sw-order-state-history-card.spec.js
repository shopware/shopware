import { mount } from '@vue/test-utils';
import { allowDeprecation } from 'test/_helper_/deprecations';

/**
 * @sw-package checkout
 */
function createTransactions() {
    const transactions = ['open', 'paid_partially', 'paid'].map((technicalName, index) => ({
        id: `transaction-${index}`,
        paymentMethodId: `payment-method-${index}`,
        stateMachineState: {
            technicalName,
            translated: {
                name: technicalName,
            },
        },
        paymentMethod: {
            translated: {
                distinguishableName: 'Payment Method',
            },
        },
    }));
    transactions.last = () => transactions[transactions.length - 1];
    transactions.getIds = () => transactions.map((transaction) => transaction.id);

    return transactions;
}

async function createWrapper(order = {}, stubs = {}) {
    const orderProp = {
        transactions: [],
        deliveries: [{}],
    };

    orderProp.transactions.last = () => ({});
    orderProp.transactions.getIds = () => [];
    orderProp.deliveries.getIds = () => [];
    Object.assign(orderProp, order);

    return mount(await wrapTestComponent('sw-order-state-history-card', { sync: true }), {
        global: {
            stubs: {
                'mt-card': {
                    template: '<div><slot></slot></div>',
                },
                'sw-container': await wrapTestComponent('sw-container'),
                'sw-order-state-history-card-entry': true,
                'sw-order-state-change-modal': await wrapTestComponent('sw-order-state-change-modal', { sync: true }),
                'sw-modal': {
                    template: '<div class="sw-modal"><slot></slot></div>',
                },
                'sw-order-state-change-modal-attach-documents': true,
                ...stubs,
            },
            provide: {
                orderService: {},
                stateMachineService: {
                    getState: () => {
                        return { data: { transactions: [] } };
                    },
                },
                orderStateMachineService: {},
                repositoryFactory: {
                    create: () => ({
                        search: () => Promise.resolve([]),
                    }),
                },
                swOrderDetailAskAndSaveEdits: () => Promise.resolve(true),
            },
        },
        props: {
            title: '',
            order: orderProp,
        },
    });
}

describe('src/module/sw-order/component/sw-order-state-history-card', () => {
    beforeEach(() => {
        allowDeprecation('The component "sw-order-state-history-card" is deprecated');
    });

    let wrapper;

    // @deprecated tag:v6.8.0 - The test will be removed with sw-order-state-history-card.
    it.deprecated('v6.8.0.0')('should have an disabled payment state', async () => {
        global.activeAclRoles = [];
        wrapper = await createWrapper();
        const paymentState = wrapper.find('.sw-order-state-history-card__payment-state');
        expect(paymentState.attributes().disabled).toBe('true');
    });

    // @deprecated tag:v6.8.0 - The test will be removed with sw-order-state-history-card.
    it.deprecated('v6.8.0.0')('should not have an disabled payment state', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();
        const paymentState = wrapper.find('.sw-order-state-history-card__payment-state');

        expect(paymentState.attributes().disabled).toBeUndefined();
    });

    // @deprecated tag:v6.8.0 - The test will be removed with sw-order-state-history-card.
    it.deprecated('v6.8.0.0')('should have an disabled delivery state', async () => {
        global.activeAclRoles = [];
        wrapper = await createWrapper();
        const deliveryState = wrapper.find('.sw-order-state-history-card__delivery-state');

        expect(deliveryState.attributes().disabled).toBe('true');
    });

    // @deprecated tag:v6.8.0 - The test will be removed with sw-order-state-history-card.
    it.deprecated('v6.8.0.0')('should not have an disabled delivery state', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper(['order.editor']);
        const deliveryState = wrapper.find('.sw-order-state-history-card__delivery-state');

        expect(deliveryState.attributes().disabled).toBeUndefined();
    });

    it('should always render order change modal with document selection', async () => {
        global.activeAclRoles = [];
        wrapper = await createWrapper();
        await wrapper.setData({ showModal: true });

        await flushPromises();

        // Document selection should be visible
        expect(wrapper.find('sw-order-state-change-modal-attach-documents-stub').exists()).toBeTruthy();
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/3280
     */
    it('should use the primary transaction instead of the first open one', async () => {
        global.activeAclRoles = [];
        const transactions = createTransactions();
        wrapper = await createWrapper(
            {
                transactions,
                primaryOrderTransactionId: 'transaction-2',
                primaryOrderTransaction: transactions[2],
            },
            {
                'sw-order-state-history-card-entry': {
                    props: ['history'],
                    template: '<div>{{ history.map((entry) => entry.state?.technicalName).join() }}</div>',
                },
            },
        );
        await flushPromises();

        expect(wrapper.find('.sw-order-state-history-card__payment-state').text()).toBe('paid');
    });
});
