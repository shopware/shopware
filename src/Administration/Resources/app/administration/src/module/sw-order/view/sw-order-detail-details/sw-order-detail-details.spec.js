/**
 * @sw-package checkout
 */

import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { deprecations } from 'test/_helper_/deprecations';

const orderMock = {
    orderCustomer: {
        email: 'test@example.com',
    },
    shippingCosts: {
        calculatedTaxes: [],
        totalPrice: 0,
    },
    currency: {
        translated: {
            isoCode: 'EUR',
        },
    },
    transactions: [
        {
            stateMachineState: {
                translated: {
                    name: '',
                },
            },
        },
    ],
    deliveries: [
        {
            stateMachineState: {
                translated: {
                    name: 'Open',
                },
            },
            shippingCosts: {
                calculatedTaxes: [],
                totalPrice: 0,
            },
            shippingOrderAddress: {
                id: 'address1',
            },
        },
    ],
    stateMachineState: {
        translated: {
            name: 'Open',
        },
    },
    price: {
        calculatedTaxes: [],
        taxStatus: 'gross',
    },
    totalRounding: {
        interval: 0.01,
        decimals: 2,
    },
    itemRounding: {
        interval: 0.01,
        decimals: 2,
    },
    lineItems: [],
    billingAddressId: 'address1',
    shippingAddressId: 'address1',
    addresses: [
        {
            id: 'address1',
        },
    ],
};

orderMock.primaryOrderDelivery = orderMock.deliveries[0];

const deliveryCardSelector = '.sw-order-details-state-card[state-label="sw-order.stateCard.headlineDeliveryState"]';

function createShipment(id, shippingOrderAddressId, trackingCodes = []) {
    return {
        id,
        shippingOrderAddress: { id: shippingOrderAddressId },
        shippingCosts: { calculatedTaxes: [], totalPrice: 4.99 },
        stateMachineState: { translated: { name: 'Open' } },
        trackingCodes,
    };
}

function setMultiShipmentOrder() {
    const primaryShipment = createShipment('primary-shipment', 'address-primary');

    Shopware.Store.get('swOrderDetail').order = {
        ...orderMock,
        primaryOrderDeliveryId: 'primary-shipment',
        primaryOrderDelivery: primaryShipment,
        deliveries: [
            createShipment('first-shipment', 'address-first', ['FIRST-1']),
            primaryShipment,
            {
                ...createShipment('discount-delivery', 'address-primary'),
                shippingCosts: { calculatedTaxes: [], totalPrice: -5 },
            },
        ],
    };
}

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

async function createWrapper(props = {}, provide = {}) {
    orderMock.transactions.last = () => ({
        stateMachineState: {
            translated: {
                name: '',
            },
        },
    });

    orderMock.addresses.get = () => ({});

    return mount(await wrapTestComponent('sw-order-detail-details', { sync: true }), {
        global: {
            stubs: {
                'sw-card-view': true,
                'sw-order-user-card': true,
                'sw-container': true,
                'sw-order-state-select': true,
                'sw-order-line-items-grid': true,
                'sw-card-section': true,
                'sw-description-list': true,
                'sw-order-saveable-field': true,
                'sw-order-state-history-card': true,
                'sw-order-delivery-metadata': true,
                'sw-order-document-card': true,
                'sw-text-field': true,
                'sw-order-details-state-card': {
                    template: `
                        <div class="sw-order-details-state-card"><slot></slot></div>
                    `,
                },
                'sw-order-address-selection': true,
                'sw-entity-single-select': true,
                'sw-datepicker': true,
                'sw-multi-tag-select': {
                    props: ['validate'],
                    template: '<div class="sw-multi-tag-select"></div>',
                },
                'sw-textarea-field': true,
                'sw-extension-component-section': true,
                'sw-custom-field-set-renderer': true,
                'sw-order-state-history-modal': true,
            },
            mocks: {
                $t: (key, value) => {
                    if (!value) {
                        return key;
                    }
                    return key + JSON.stringify(value);
                },
            },
            provide: {
                customFieldDataProviderService: { getCustomFieldSets: () => Promise.resolve([]) },
                repositoryFactory: {
                    create: () => ({
                        search: () => Promise.resolve([]),
                    }),
                },
                ...provide,
            },
        },
        props: {
            orderId: '1a2b3c',
            ...props,
        },
    });
}

describe('src/module/sw-order/view/sw-order-detail-details', () => {
    let wrapper;

    beforeAll(() => {
        setActivePinia(createPinia());
        Shopware.Store.get('swOrderDetail').order = orderMock;
    });

    afterEach(() => {
        Shopware.Store.get('swOrderDetail').order = orderMock;
        Shopware.Store.get('swOrderDetail').setOrderAddressIds(null);
        Shopware.Component.getOverrideRegistry().delete('sw-order-detail-details');
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the `isSaveSuccessful` prop.
    it.deprecated('v6.8.0.0')('should report the deprecated isSaveSuccessful prop', async () => {
        wrapper = await createWrapper({ isSaveSuccessful: true });

        expect(deprecations).toHaveTriggered(
            'The prop "isSaveSuccessful" of the component "sw-order-detail-details" is deprecated',
        );
    });

    it('should have a disabled on transaction card', async () => {
        global.activeAclRoles = [];
        wrapper = await createWrapper();
        const stateCard = wrapper.find(
            '.sw-order-details-state-card[state-label="sw-order.stateCard.headlineTransactionState"]',
        );
        const addressSelection = wrapper.find('.sw-order-detail-details__billing-address');

        expect(stateCard.attributes().disabled).toBeTruthy();
        expect(addressSelection.attributes().disabled).toBeTruthy();
    });

    it('should not have an disabled on transaction card', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();
        const stateCard = wrapper.find(
            '.sw-order-details-state-card[state-label="sw-order.stateCard.headlineTransactionState"',
        );
        const addressSelection = wrapper.find('.sw-order-detail-details__billing-address');

        expect(stateCard.attributes().disabled).toBeUndefined();
        expect(addressSelection.attributes().disabled).toBeUndefined();
    });

    it('should have a disabled on delivery card', async () => {
        global.activeAclRoles = [];
        wrapper = await createWrapper();
        const stateCard = wrapper.find(
            '.sw-order-details-state-card[state-label="sw-order.stateCard.headlineDeliveryState"',
        );
        const addressSelection = wrapper.find('.sw-order-detail-details__shipping-address');
        const trackingCodeField = wrapper.find('.sw-order-user-card__tracking-code-select');

        expect(stateCard.attributes().disabled).toBeTruthy();
        expect(addressSelection.attributes().disabled).toBeTruthy();
        expect(trackingCodeField.attributes().disabled).toBeTruthy();
    });

    it('should not have a disabled on detail card', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();

        const stateCard = wrapper.find(
            '.sw-order-details-state-card[state-label="sw-order.stateCard.headlineDeliveryState"',
        );
        const addressSelection = wrapper.find('.sw-order-detail-details__shipping-address');
        const trackingCodeField = wrapper.find('.sw-order-user-card__tracking-code-select');

        expect(stateCard.attributes().disabled).toBeUndefined();
        expect(addressSelection.attributes().disabled).toBeUndefined();
        expect(trackingCodeField.attributes().disabled).toBeUndefined();
    });

    it('should have a disabled on order card', async () => {
        global.activeAclRoles = [];
        wrapper = await createWrapper();
        const stateCard = wrapper.find('.sw-order-details-state-card[state-label="sw-order.stateCard.headlineOrderState"');
        const emailField = wrapper.findComponent('.sw-order-detail-details__email');
        const phoneNumberField = wrapper.findComponent('.sw-order-detail-details__phone-number');
        const affiliateCodeField = wrapper.findComponent('.sw-order-detail-details__affiliate-code');
        const campaignCodeField = wrapper.findComponent('.sw-order-detail-details__campaign-code');

        expect(stateCard.attributes().disabled).toBeTruthy();
        expect(emailField.props().disabled).toBeTruthy();
        expect(phoneNumberField.props().disabled).toBeTruthy();
        expect(affiliateCodeField.props().disabled).toBeTruthy();
        expect(campaignCodeField.props().disabled).toBeTruthy();
    });

    it('should not have a disabled on order card', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();

        const stateCard = wrapper.find('.sw-order-details-state-card[state-label="sw-order.stateCard.headlineOrderState"');
        const emailField = wrapper.find('.sw-order-detail-details__email');
        const phoneNumberField = wrapper.find('.sw-order-detail-details__phone-number');
        const affiliateCodeField = wrapper.find('.sw-order-detail-details__affiliate-code');
        const campaignCodeField = wrapper.find('.sw-order-detail-details__campaign-code');

        expect(stateCard.attributes().disabled).toBeUndefined();
        expect(emailField.attributes().disabled).toBeUndefined();
        expect(phoneNumberField.attributes().disabled).toBeUndefined();
        expect(affiliateCodeField.attributes().disabled).toBeUndefined();
        expect(campaignCodeField.attributes().disabled).toBeUndefined();
    });

    // @deprecated tag:v6.8.0 - The test will be removed with shipping-cost editing in the Details view.
    it.deprecated('v6.8.0.0')('should able to edit shipping cost', async () => {
        jest.useFakeTimers();
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();
        const shippingCostField = wrapper.findComponent('.sw-order-detail-details__shipping-cost');
        await shippingCostField.setValue(20);

        jest.advanceTimersByTime(1000);

        expect(wrapper.vm.delivery.shippingCosts.unitPrice).toBe(20);
        expect(wrapper.vm.delivery.shippingCosts.totalPrice).toBe(20);
        expect(wrapper.emitted('save-and-recalculate')).toBeTruthy();
    });

    // @deprecated tag:v6.8.0 - The test will be removed with shipping-cost editing in the Details view.
    /**
     * Shipping costs edited while the field kept focus were not recalculated and failed to save.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18696
     */
    it.deprecated('v6.8.0.0')('should recalculate shipping cost while the field is not out of focus yet', async () => {
        jest.useFakeTimers();
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();
        const shippingCostInput = wrapper.find('.sw-order-detail-details__shipping-cost input');

        shippingCostInput.element.value = '20';
        await shippingCostInput.trigger('input');

        jest.advanceTimersByTime(1000);

        expect(wrapper.vm.delivery.shippingCosts.unitPrice).toBe(20);
        expect(wrapper.vm.delivery.shippingCosts.totalPrice).toBe(20);
        expect(wrapper.emitted('save-and-recalculate')).toBeTruthy();
    });

    describe('core use of the deprecated shipping cost members', () => {
        // @deprecated tag:v6.8.0 - Test will be removed together with `shippingCosts` and `onShippingChargeEdited`.
        it.deprecated('v6.8.0.0')('applies overrides of the deprecated members, reporting only the overrides', async () => {
            const shippingCostsSetter = jest.fn();
            const onShippingChargeEdited = jest.fn();
            Shopware.Component.override('sw-order-detail-details', {
                computed: {
                    shippingCosts: {
                        get() {
                            return 42;
                        },
                        set: shippingCostsSetter,
                    },
                },
                methods: {
                    onShippingChargeEdited,
                },
            });
            global.activeAclRoles = ['order.editor'];
            wrapper = await createWrapper();

            const shippingCostInput = wrapper.find('.sw-order-detail-details__shipping-cost input');
            expect(shippingCostInput.element.value).toBe('42');

            shippingCostInput.element.value = '20';
            await shippingCostInput.trigger('input');
            await shippingCostInput.trigger('change');

            expect(shippingCostsSetter).toHaveBeenCalledWith(20);
            expect(onShippingChargeEdited).toHaveBeenCalledWith(20);
            expect(deprecations).toHaveTriggered('overrides the deprecated computed "shippingCosts"');
            expect(deprecations).toHaveTriggered('overrides the deprecated method "onShippingChargeEdited"');
            expect(deprecations).not.toHaveTriggered(/^sw-order-detail-details\./);
        });
    });

    describe('core use of the deprecated loading callback of sw-order-detail', () => {
        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with the `swOrderDetailOnLoadingChange` provide of `sw-order-detail`.
         */
        it.deprecated('v6.8.0.0')('reports its loading to the order page without reporting the deprecation', async () => {
            const onUpdateLoading = jest.fn(() => {
                Shopware.Feature.triggerDeprecationOrThrow(
                    'V6_8_0_0',
                    'sw-order-detail.onUpdateLoading() is deprecated. Use loading.order instead.',
                );
            });
            wrapper = await createWrapper({}, { swOrderDetailOnLoadingChange: onUpdateLoading });
            await flushPromises();

            expect(onUpdateLoading.mock.calls).toEqual([[true], [false]]);
            expect(deprecations).not.toHaveTriggered('sw-order-detail.onUpdateLoading() is deprecated');
        });
    });

    /**
     * @characterization
     */
    it.activeFeatureFlags(['v6.8.0.0'])('puts the order into loading while the custom field sets load', async () => {
        let resolveCustomFieldSets = () => {};
        const getCustomFieldSets = () =>
            new Promise((resolve) => {
                resolveCustomFieldSets = resolve;
            });
        wrapper = await createWrapper({}, { customFieldDataProviderService: { getCustomFieldSets } });

        expect(Shopware.Store.get('swOrderDetail').loading.order).toBe(true);

        resolveCustomFieldSets([]);
        await flushPromises();

        expect(Shopware.Store.get('swOrderDetail').loading.order).toBe(false);
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should render the delivery card without a shipping cost field', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();

        expect(wrapper.find('.sw-order-detail-details__shipping-cost').exists()).toBe(false);
        expect(wrapper.find(deliveryCardSelector).exists()).toBe(true);
    });

    it('should render a single delivery card for an order with one shipment', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();

        const deliveryCards = wrapper.findAll(deliveryCardSelector);

        expect(deliveryCards).toHaveLength(1);
        expect(deliveryCards[0].attributes('title')).toBe('sw-order.detailsTab.labelDeliveryCard');
        expect(deliveryCards[0].find('.sw-order-detail-details__shipping-address').attributes('address-id')).toBe(
            'address1',
        );
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should render one delivery card per shipment, the primary one first', async () => {
        global.activeAclRoles = ['order.editor'];
        setMultiShipmentOrder();
        wrapper = await createWrapper();

        const deliveryCards = wrapper.findAll(deliveryCardSelector);

        expect(deliveryCards.map((card) => card.attributes('title'))).toEqual([
            'sw-order.detailDeliveries.cardTitleItems{"count":1}',
            'sw-order.detailDeliveries.cardTitleItems{"count":2}',
        ]);
        expect(
            deliveryCards.map((card) => card.find('.sw-order-detail-details__shipping-address').attributes('address-id')),
        ).toEqual([
            'address-primary',
            'address-first',
        ]);
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should keep the shipping address selections of the shipments apart', async () => {
        global.activeAclRoles = ['order.editor'];
        setMultiShipmentOrder();
        wrapper = await createWrapper();

        const secondCard = wrapper.findAll(deliveryCardSelector)[1];
        await secondCard.findComponent('.sw-order-detail-details__shipping-address').vm.$emit('change-address', {
            orderAddressId: 'address-first',
            customerAddressId: 'customer-address-new',
            type: 'shipping',
            edited: false,
        });
        await flushPromises();

        expect(Shopware.Store.get('swOrderDetail').orderAddressIds).toEqual([
            {
                orderAddressId: 'address-first',
                customerAddressId: 'customer-address-new',
                type: 'shipping',
                edited: false,
                deliveryId: 'first-shipment',
            },
        ]);
        expect(
            wrapper
                .findAll(deliveryCardSelector)
                .map((card) => card.find('.sw-order-detail-details__shipping-address').attributes('address-id')),
        ).toEqual([
            'address-primary',
            'customer-address-new',
        ]);
    });

    it('should show a shipping address change without a delivery id on the primary delivery card', async () => {
        global.activeAclRoles = ['order.editor'];
        const primaryShipment = createShipment('primary-shipment', 'address-primary');
        Shopware.Store.get('swOrderDetail').order = {
            ...orderMock,
            primaryOrderDeliveryId: 'primary-shipment',
            primaryOrderDelivery: primaryShipment,
            deliveries: [primaryShipment],
        };
        Shopware.Store.get('swOrderDetail').setOrderAddressIds({
            orderAddressId: 'address-primary',
            customerAddressId: 'customer-address-new',
            type: 'shipping',
            edited: false,
        });
        wrapper = await createWrapper();

        expect(
            wrapper.find(`${deliveryCardSelector} .sw-order-detail-details__shipping-address`).attributes('address-id'),
        ).toBe('customer-address-new');
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should validate tracking codes against the shipment they belong to', async () => {
        global.activeAclRoles = ['order.editor'];
        setMultiShipmentOrder();
        wrapper = await createWrapper();

        const validators = wrapper
            .findAll(deliveryCardSelector)
            .map((card) => card.findComponent('.sw-order-user-card__tracking-code-select').props('validate'));

        expect(validators[0]('FIRST-1')).toBe(true);
        expect(validators[1]('FIRST-1')).toBe(false);
        expect(validators[1]('FIRST-2')).toBe(true);
    });

    it('should be able to edit internal comment', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();
        const internalCommentField = wrapper.findComponent('.sw-order-detail-details__internal-comment');
        await internalCommentField.setValue('This is a longtext');

        expect(wrapper.vm.order.internalComment).toBe('This is a longtext');
        expect(wrapper.emitted('save-and-recalculate')).toBeFalsy();
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/3280
     */
    it('should use the primary transaction of the order transactions', async () => {
        const transactions = createTransactions();
        Shopware.Store.get('swOrderDetail').order = {
            ...orderMock,
            transactions,
            primaryOrderTransactionId: 'transaction-2',
            primaryOrderTransaction: { ...transactions[2] },
        };
        wrapper = await createWrapper();

        expect(wrapper.find('sw-entity-single-select-stub[entity="payment_method"]').attributes('value')).toBe(
            'payment-method-2',
        );
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/3280
     */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should use the primary transaction of the order transactions with v6.8.0.0',
        async () => {
            const transactions = createTransactions();
            Shopware.Store.get('swOrderDetail').order = {
                ...orderMock,
                transactions,
                primaryOrderTransactionId: 'transaction-2',
                primaryOrderTransaction: { ...transactions[2] },
            };
            wrapper = await createWrapper();

            expect(wrapper.find('sw-entity-single-select-stub[entity="payment_method"]').attributes('value')).toBe(
                'payment-method-2',
            );
        },
    );
});
