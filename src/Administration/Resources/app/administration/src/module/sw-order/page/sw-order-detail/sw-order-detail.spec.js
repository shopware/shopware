/* eslint-disable sw-test-rules/test-file-max-lines-warning, sw-test-rules/test-file-max-lines-error */

import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';

/**
 * @sw-package checkout
 */

async function createWrapper(
    order = {},
    { routeName = 'sw.order.detail.general', routerPush = jest.fn(), orderService = {}, orderRepository = {} } = {},
) {
    const repositoryFactoryMock = {
        search: () => Promise.resolve([]),
        hasChanges: () => false,
        deleteVersion: () => Promise.resolve([]),
        deleteVersionWithKeepalive: () => Promise.resolve(),
        createVersion: () => Promise.resolve({ versionId: 'newVersionId' }),
        get: () => Promise.resolve(order),
        save: () => Promise.resolve({}),
        ...orderRepository,
    };

    return mount(await wrapTestComponent('sw-order-detail', { sync: true }), {
        global: {
            mocks: {
                $te: (key) => key === 'global.error-codes.KNOWN_CODE',
                $route: {
                    name: routeName,
                    params: {
                        id: 'order123',
                    },
                    meta: {
                        $module: {
                            routes: {
                                detail: {
                                    children: [
                                        {
                                            name: 'sw.order.detail.general',
                                        },
                                        {
                                            name: 'sw.order.detail.details',
                                        },
                                        {
                                            name: 'sw.order.detail.document',
                                        },
                                    ],
                                },
                            },
                        },
                    },
                },
                $router: {
                    push: routerPush,
                },
            },
            stubs: {
                'sw-page': {
                    template: `
                        <div class="sw-page">
                            <slot name="smart-bar-header"></slot>
                            <slot name="language-switch"></slot>
                            <slot name="smart-bar-actions"></slot>
                            <slot name="content"></slot>
                        </div>`,
                },
                'sw-label': true,
                'sw-skeleton': true,
                'sw-button-process': await wrapTestComponent('sw-button-process'),
                'sw-card-view': {
                    template: `
                        <div class="sw-card-view">
                            <slot></slot>
                        </div>`,
                },

                'sw-loader': true,
                'router-view': true,
                'sw-tabs': {
                    name: 'sw-tabs',
                    template: '<div class="sw-tabs"><slot></slot></div>',
                    props: ['positionIdentifier'],
                },
                'sw-tabs-item': {
                    name: 'sw-tabs-item',
                    template: '<div class="sw-tabs-item"></div>',
                    props: ['route', 'title'],
                },
                'mt-tabs': {
                    name: 'mt-tabs',
                    template: '<div class="mt-tabs"></div>',
                    props: {
                        defaultItem: {
                            type: String,
                            required: false,
                            default: undefined,
                        },
                        items: {
                            type: Array,
                            required: true,
                        },
                        positionIdentifier: {
                            type: String,
                            required: true,
                        },
                    },
                },
                'sw-language-switch': true,
                'sw-order-leave-page-modal': true,
                'sw-order-save-changes-beforehand-modal': true,
                'sw-extension-component-section': true,
                'router-link': true,
            },
            provide: {
                repositoryFactory: {
                    create: () => repositoryFactoryMock,
                },
                orderService,
            },
        },
        props: {
            orderId: Shopware.Utils.createId(),
        },
    });
}

describe('src/module/sw-order/page/sw-order-detail', () => {
    let wrapper;

    beforeEach(() => {
        global.activeAclRoles = ['order.viewer', 'order.editor'];
    });

    afterEach(() => {
        if (wrapper) {
            window.removeEventListener('pagehide', wrapper.vm.onPageHide);
        }

        Shopware.Store.get('shopwareApps').selectedIds = [];
    });

    /**
     * Opening an order with view-only access created a working version.
     * @regression
     * @see https://github.com/shopware/shopware/pull/22713
     */
    it('should load the live order without writing or cleaning up a version for viewers', async () => {
        global.activeAclRoles = ['order.viewer'];
        const lineItem = {
            id: 'lineItemId',
            type: 'product',
            productId: null,
            referencedId: 'deletedProductId',
            payload: {},
        };
        const repository = {
            createVersion: jest.fn(),
            get: jest.fn().mockResolvedValue({ lineItems: [lineItem] }),
            save: jest.fn(),
            deleteVersion: jest.fn(),
            deleteVersionWithKeepalive: jest.fn(),
        };
        wrapper = await createWrapper({}, { orderRepository: repository });
        await flushPromises();

        expect(repository.get).toHaveBeenCalledWith(expect.any(String), Shopware.Context.api, expect.anything());
        expect(repository.createVersion).not.toHaveBeenCalled();
        expect(repository.save).not.toHaveBeenCalled();
        expect(lineItem.type).toBe('product');

        window.dispatchEvent(new Event('pagehide'));
        wrapper.unmount();

        expect(repository.deleteVersion).not.toHaveBeenCalled();
        expect(repository.deleteVersionWithKeepalive).not.toHaveBeenCalled();
    });

    it('should select the displayed order for app action buttons', async () => {
        wrapper = await createWrapper();
        await flushPromises();

        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual([wrapper.vm.orderId]);
    });

    it('should deselect the order for app action buttons when leaving the detail page while editing', async () => {
        wrapper = await createWrapper();
        await flushPromises();

        await wrapper.setData({ hasOrderDeepEdit: true });

        const next = jest.fn();
        wrapper.vm.$options.beforeRouteLeave.call(wrapper.vm, {}, {}, next);

        // The leave page warning takes over, so the navigation is not continued yet
        expect(next).not.toHaveBeenCalled();
        expect(wrapper.vm.isDisplayingLeavePageWarning).toBe(true);
        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual([wrapper.vm.orderId]);

        wrapper.unmount();

        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual([]);
    });

    /**
     * Reloading or leaving the order detail page left unused order versions behind.
     * @regression
     * @see https://github.com/shopware/shopware/pull/20003
     */
    it('should remove version id with a keepalive request when pagehide is triggered', async () => {
        wrapper = await createWrapper();
        wrapper.vm.orderRepository.deleteVersion = jest.fn(() => Promise.resolve());
        wrapper.vm.orderRepository.deleteVersionWithKeepalive = jest.fn(() => Promise.resolve());

        const oldVersionContext = wrapper.vm.versionContext;

        window.dispatchEvent(new Event('pagehide'));

        expect(wrapper.vm.orderRepository.deleteVersionWithKeepalive).toHaveBeenCalledWith(
            wrapper.vm.orderId,
            oldVersionContext.versionId,
        );
        expect(wrapper.vm.orderRepository.deleteVersion).not.toHaveBeenCalled();
        expect(wrapper.vm.versionContext).toBe(Shopware.Context.api);
        expect(wrapper.vm.hasNewVersionId).toBe(false);
    });

    it('should keep the version when the page is stored in the back-forward cache', async () => {
        wrapper = await createWrapper();
        wrapper.vm.orderRepository.deleteVersionWithKeepalive = jest.fn(() => Promise.resolve());

        const pageHideEvent = new Event('pagehide');
        Object.defineProperty(pageHideEvent, 'persisted', { value: true });
        window.dispatchEvent(pageHideEvent);

        expect(wrapper.vm.orderRepository.deleteVersionWithKeepalive).not.toHaveBeenCalled();
        expect(wrapper.vm.hasNewVersionId).toBe(true);
    });

    /**
     * A version discard during merge could delete the live order.
     * @regression
     * @see https://github.com/shopware/shopware/issues/20142
     */
    it('should not discard the version while it is being merged', async () => {
        const lineItem = {
            id: 'lineItemId',
            type: 'product',
            referencedId: 'productId',
            quantity: 1,
            productId: 'productId',
            payload: {},
        };

        wrapper = await createWrapper({
            versionId: 'orderVersionId',
            lineItems: [lineItem],
            deliveries: [],
        });

        await flushPromises();

        let resolveMerge;
        const merging = new Promise((resolve) => {
            resolveMerge = resolve;
        });

        wrapper.vm.orderRepository.mergeVersion = jest.fn(() => merging);
        wrapper.vm.orderRepository.deleteVersionWithKeepalive = jest.fn(() => Promise.resolve());

        const saving = wrapper.vm.onSaveEdits();
        await flushPromises();

        expect(wrapper.vm.orderRepository.mergeVersion).toHaveBeenCalledWith('orderVersionId');
        expect(wrapper.vm.hasNewVersionId).toBe(false);

        window.dispatchEvent(new Event('pagehide'));

        expect(wrapper.vm.orderRepository.deleteVersionWithKeepalive).not.toHaveBeenCalled();

        resolveMerge();
        await saving;
    });

    it('should not contain manual label', async () => {
        wrapper = await createWrapper();
        expect(wrapper.find('.sw-order-detail__manual-order-label').exists()).toBeFalsy();
    });

    it('should contain manual label', async () => {
        wrapper = await createWrapper();
        await wrapper.setData({ identifier: '1' });

        Shopware.Store.get('swOrderDetail').order = {
            orderNumber: 1,
            createdById: '2',
        };
        await nextTick();

        expect(wrapper.find('.sw-order-detail__manual-order-label').exists()).toBeTruthy();
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the `isSaveSuccessful` prop.
    it.deprecated('v6.8.0.0')('should not pass the deprecated isSaveSuccessful prop to the order views', async () => {
        wrapper = await createWrapper();
        Shopware.Store.get('swOrderDetail').order = { orderNumber: 1 };
        await flushPromises();

        expect(wrapper.findComponent({ name: 'router-view' }).attributes()).not.toHaveProperty('is-save-successful');
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the legacy sw-tabs branch.
    it.deprecated('v6.8.0.0')('should render the fallback tabs branch', async () => {
        wrapper = await createWrapper();

        const tabs = wrapper.getComponent({ name: 'sw-tabs' });

        expect(tabs.props('positionIdentifier')).toBe('sw-order-detail');
        expect(wrapper.findComponent({ name: 'mt-tabs' }).exists()).toBe(false);
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should render meteor tabs', async () => {
        wrapper = await createWrapper(
            {},
            {
                routeName: 'sw.order.detail.details',
            },
        );

        const tabs = wrapper.getComponent({ name: 'mt-tabs' });

        expect(tabs.props('positionIdentifier')).toBe('sw-order-detail');
        expect(tabs.props('defaultItem')).toBe('sw.order.detail.details');
        expect(tabs.props('items')).toEqual([
            {
                label: 'sw-order.detail.tabGeneral',
                name: 'sw.order.detail.general',
                onClick: expect.any(Function),
            },
            {
                label: 'sw-order.detail.tabDetails',
                name: 'sw.order.detail.details',
                onClick: expect.any(Function),
            },
            {
                label: 'sw-order.detail.tabDocuments',
                name: 'sw.order.detail.documents',
                onClick: expect.any(Function),
            },
        ]);
        expect(wrapper.findComponent({ name: 'sw-tabs' }).exists()).toBe(false);
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should navigate when a meteor route tab is clicked', async () => {
        const routerPush = jest.fn();
        wrapper = await createWrapper(
            {},
            {
                routerPush,
            },
        );

        const documentsTab = wrapper.vm.orderDetailTabs.find((tab) => tab.name === 'sw.order.detail.documents');

        documentsTab.onClick();

        expect(routerPush).toHaveBeenCalledWith({
            name: 'sw.order.detail.documents',
            params: { id: 'order123' },
        });
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should pass the document warning state to meteor tabs', async () => {
        wrapper = await createWrapper();

        wrapper.vm.hasOrderDeepEdit = true;
        await nextTick();

        const documentsTab = wrapper
            .getComponent({ name: 'mt-tabs' })
            .props('items')
            .find((tab) => tab.name === 'sw.order.detail.documents');

        expect(documentsTab).toEqual(
            expect.objectContaining({
                badge: 'warning',
            }),
        );
    });

    it('should created a new version when component was created', async () => {
        wrapper = await createWrapper();
        const createNewVersionIdSpy = jest.spyOn(wrapper.vm, 'createNewVersionId');

        await wrapper.vm.createdComponent();

        expect(createNewVersionIdSpy).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.hasNewVersionId).toBeTruthy();
    });

    /**
     * Address selections of a previous order leaked into the next order and saved wrong addresses.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14750
     */
    it('should reset pending address selections when creating a new version', async () => {
        wrapper = await createWrapper();

        Shopware.Store.get('swOrderDetail').setOrderAddressIds({
            orderAddressId: 'old-order-address-id',
            customerAddressId: 'customer-address-id',
            type: 'billing',
        });

        await wrapper.vm.createNewVersionId();

        expect(Shopware.Store.get('swOrderDetail').orderAddressIds).toEqual([]);
    });

    /**
     * Opening an order left an unsaved order version behind in the database.
     * @regression
     * @see https://github.com/shopware/shopware/issues/4738
     */
    it('should clean up unsaved version when component gets destroyed', async () => {
        wrapper = await createWrapper();
        await wrapper.vm.createNewVersionId();
        wrapper.vm.orderRepository.deleteVersion = jest.fn(() => Promise.resolve());
        const oldVersionId = wrapper.vm.versionContext.versionId;

        wrapper.vm.beforeDestroyComponent();

        expect(wrapper.vm.orderRepository.deleteVersion).toHaveBeenCalledWith(wrapper.vm.orderId, oldVersionId);
    });

    /**
     * Address selections of a previous order leaked into the next order and saved wrong addresses.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14750
     */
    it('should reset pending address selections when component gets destroyed', async () => {
        wrapper = await createWrapper();

        Shopware.Store.get('swOrderDetail').setOrderAddressIds({
            orderAddressId: 'old-order-address-id',
            customerAddressId: 'customer-address-id',
            type: 'billing',
        });

        wrapper.vm.beforeDestroyComponent();

        expect(Shopware.Store.get('swOrderDetail').orderAddressIds).toEqual([]);
    });

    it('should remove version context immediately when cancelling', async () => {
        wrapper = await createWrapper();
        const oldVersionId = wrapper.vm.versionContext.versionId;
        wrapper.vm.orderRepository.deleteVersion = jest.fn(() => {
            expect(wrapper.vm.versionContext.versionId).not.toBe(oldVersionId);

            return Promise.resolve();
        });

        await wrapper.vm.onCancelEditing();

        expect(wrapper.vm.orderRepository.deleteVersion).toHaveBeenCalled();
    });

    /** @characterization */
    it('should clear the errors of a refused save when cancelling', async () => {
        global.activeAclRoles = ['order.editor'];
        wrapper = await createWrapper();
        await flushPromises();

        Shopware.Store.get('error').addApiError({
            expression: 'order_line_item.line-item-id',
            error: { code: 'REFUSED' },
        });

        await wrapper.find('.sw-order-detail__smart-bar-cancel-button').trigger('click');
        await flushPromises();

        expect(Shopware.Store.get('error').api).toEqual({});
    });

    it('should reload entity data with orderCriteria', async () => {
        wrapper = await createWrapper();
        const criteria = wrapper.vm.orderCriteria;

        expect(criteria.getLimit()).toBe(25);
        [
            'currency',
            'orderCustomer',
            'language',
            'lineItems',
            'salesChannel',
            'addresses',
            'deliveries',
            'transactions',
            'documents',
            'tags',
            'billingAddress',
        ].forEach((association) => expect(criteria.hasAssociation(association)).toBe(true));
        expect(criteria.getAssociation('orderCustomer').hasAssociation('customer')).toBe(true);
    });

    it('should add associations no longer autoload in the orderCriteria', async () => {
        wrapper = await createWrapper();
        const criteria = wrapper.vm.orderCriteria;

        expect(criteria.hasAssociation('stateMachineState')).toBe(true);
        expect(criteria.getAssociation('deliveries').hasAssociation('stateMachineState')).toBe(true);
        expect(criteria.getAssociation('transactions').hasAssociation('stateMachineState')).toBe(true);
    });

    it('should load the shipping method and shipping address of every delivery', async () => {
        const get = jest.fn(() => Promise.resolve({}));
        wrapper = await createWrapper({}, { orderRepository: { get } });
        await flushPromises();

        const deliveries = get.mock.calls[0][2].getAssociation('deliveries');

        expect(deliveries.hasAssociation('shippingMethod')).toBe(true);
        expect(deliveries.getAssociation('shippingOrderAddress').hasAssociation('country')).toBe(true);
    });

    it('should sort deliveries by shipping costs with a stable tiebreaker', async () => {
        wrapper = await createWrapper();
        const criteria = wrapper.vm.orderCriteria;

        expect(criteria.getAssociation('deliveries').sortings).toEqual([
            expect.objectContaining({ field: 'shippingCosts.unitPrice', order: 'DESC' }),
            expect.objectContaining({ field: 'id', order: 'ASC' }),
        ]);
    });

    it('should convert product line items that are missing', async () => {
        const lineItemWithExistingProduct = {
            id: 'lineItemId',
            type: 'product',
            referencedId: 'productId',
            quantity: 1,
            productId: 'productId',
            payload: {},
        };
        const lineItemWithMissingProduct = {
            ...lineItemWithExistingProduct,
            productId: null,
        };
        const previouslyConvertedLineItem = {
            ...lineItemWithMissingProduct,
            referencedId: null,
            type: 'custom',
            payload: { isConvertedProductLineItem: true },
        };

        wrapper = await createWrapper({
            lineItems: [lineItemWithMissingProduct, lineItemWithExistingProduct, previouslyConvertedLineItem],
        });
        await flushPromises();

        const missingProductLineItems = wrapper.vm.missingProductLineItems;
        expect(missingProductLineItems).toHaveLength(1);
        expect(missingProductLineItems).toContainEqual(lineItemWithMissingProduct);
        expect(lineItemWithMissingProduct.referencedId).toBeNull();
        expect(lineItemWithMissingProduct.type).toBe('custom');

        const convertedProductLineItems = wrapper.vm.convertedProductLineItems;
        expect(convertedProductLineItems).toHaveLength(1);
        expect(convertedProductLineItems).toContainEqual(previouslyConvertedLineItem);
    });

    /**
     * Saving or recalculating an edited order re-evaluated promotions and dropped discounts placed with the order.
     * @regression
     * @see https://github.com/shopware/shopware/issues/5854
     */
    describe('promotions of an edited order', () => {
        /** @regression */
        it('should not apply promotions on save and recalculate', async () => {
            const lineItemWithExistingProduct = {
                id: 'lineItemId',
                type: 'product',
                referencedId: 'productId',
                quantity: 1,
                productId: 'productId',
                payload: {},
            };

            const promotionLineItem = {
                type: 'promotion',
                referencedId: null,
            };

            const deliveryDiscount = {
                id: 'deliveryId2',
                shippingCosts: { totalPrice: -4.99 },
            };

            const deliveries = [
                {
                    id: 'deliveryId',
                    shippingCosts: { totalPrice: 4.99 },
                },
                deliveryDiscount,
            ];

            wrapper = await createWrapper({
                primaryOrderDeliveryId: 'deliveryId',
                lineItems: [lineItemWithExistingProduct, promotionLineItem],
                deliveries,
            });

            wrapper.vm.orderService.recalculateOrder = jest.fn(() => Promise.resolve());
            wrapper.vm.orderService.toggleAutomaticPromotions = jest.fn(() => Promise.resolve());

            await flushPromises();

            expect(wrapper.vm.automaticPromotions).toHaveLength(1);
            expect(wrapper.vm.deliveryDiscounts).toHaveLength(1);
            expect(wrapper.vm.automaticPromotions).toContainEqual(promotionLineItem);
            expect(wrapper.vm.deliveryDiscounts).toContainEqual(deliveryDiscount);

            await wrapper.vm.onSaveAndRecalculate();
            expect(wrapper.vm.orderService.recalculateOrder).toHaveBeenCalled();
            expect(wrapper.vm.orderService.toggleAutomaticPromotions).not.toHaveBeenCalled();
        });

        /** @regression */
        it('should not apply promotions on recalculate and reload', async () => {
            const lineItemWithExistingProduct = {
                id: 'lineItemId',
                type: 'product',
                referencedId: 'productId',
                quantity: 1,
                productId: 'productId',
                payload: {},
            };

            const promotionLineItem = {
                type: 'promotion',
                referencedId: null,
            };

            const deliveryDiscount = {
                id: 'deliveryId2',
                shippingCosts: { totalPrice: -4.99 },
            };

            const deliveries = [
                {
                    id: 'deliveryId',
                    shippingCosts: { totalPrice: 4.99 },
                },
                deliveryDiscount,
            ];

            wrapper = await createWrapper({
                primaryOrderDeliveryId: 'deliveryId',
                lineItems: [lineItemWithExistingProduct, promotionLineItem],
                deliveries,
            });

            wrapper.vm.orderService.recalculateOrder = jest.fn(() => Promise.resolve());
            wrapper.vm.orderService.toggleAutomaticPromotions = jest.fn(() => Promise.resolve());

            await flushPromises();

            expect(wrapper.vm.automaticPromotions).toHaveLength(1);
            expect(wrapper.vm.deliveryDiscounts).toHaveLength(1);
            expect(wrapper.vm.automaticPromotions).toContainEqual(promotionLineItem);
            expect(wrapper.vm.deliveryDiscounts).toContainEqual(deliveryDiscount);

            await wrapper.vm.onRecalculateAndReload();

            expect(wrapper.vm.promotionsToDelete).toHaveLength(0);
            expect(wrapper.vm.deliveryDiscountsToDelete).toHaveLength(0);
            expect(wrapper.vm.orderService.recalculateOrder).toHaveBeenCalled();
            expect(wrapper.vm.orderService.toggleAutomaticPromotions).not.toHaveBeenCalled();
        });
    });

    /**
     * Editing an order kept stale promotions and lost the granted shipping discount on recalculation.
     * @regression
     * @see https://github.com/shopware/shopware/issues/4638
     */
    it('should delete promotions on save edits', async () => {
        const lineItemWithExistingProduct = {
            id: 'lineItemId',
            type: 'product',
            referencedId: 'productId',
            quantity: 1,
            productId: 'productId',
            payload: {},
        };

        const promotionLineItem = {
            id: 'promotionLineItemId',
            type: 'promotion',
            referencedId: null,
        };

        const deliveryDiscount = {
            id: 'deliveryId2',
            shippingCosts: { totalPrice: -4.99 },
        };

        const deliveries = [
            {
                id: 'deliveryId',
                shippingCosts: { totalPrice: 4.99 },
            },
            deliveryDiscount,
        ];

        wrapper = await createWrapper({
            lineItems: [lineItemWithExistingProduct, promotionLineItem],
            deliveries,
        });

        await flushPromises();

        wrapper.vm.promotionsToDelete = ['promotionLineItemId'];
        wrapper.vm.deliveryDiscountsToDelete = ['deliveryId2'];

        await wrapper.vm.onSaveEdits();

        expect(wrapper.vm.order.lineItems).toHaveLength(1);
        expect(wrapper.vm.order.deliveries).toHaveLength(1);
        expect(wrapper.vm.promotionsToDelete).toHaveLength(0);
        expect(wrapper.vm.deliveryDiscountsToDelete).toHaveLength(0);
    });

    it('should handle order address update', async () => {
        wrapper = await createWrapper({
            id: 'order123',
            primaryOrderDeliveryId: 'delivery123',
            primaryOrderDelivery: {
                id: 'delivery123',
            },
            deliveries: [
                {
                    id: 'delivery123',
                },
            ],
        });

        wrapper.vm.orderService.updateOrderAddresses = jest.fn(() => Promise.resolve());

        await flushPromises();

        const addressMappings = [
            {
                orderAddressId: 'orderAddress1',
                customerAddressId: 'customerAddress1',
                type: 'billing',
            },
            {
                orderAddressId: 'orderAddress2',
                customerAddressId: 'customerAddress2',
                type: 'shipping',
            },
        ];

        await wrapper.vm.handleOrderAddressUpdate(addressMappings);

        expect(wrapper.vm.orderService.updateOrderAddresses).toHaveBeenCalledWith(
            wrapper.vm.orderId,
            [
                {
                    customerAddressId: 'customerAddress1',
                    type: 'billing',
                },
                {
                    customerAddressId: 'customerAddress2',
                    type: 'shipping',
                    deliveryId: 'delivery123',
                },
            ],
            {},
            { 'sw-version-id': undefined },
        );
    });

    it.activeFeatureFlags(['v6.8.0.0'])(
        'should update the shipping address of the shipment the selection belongs to',
        async () => {
            global.activeAclRoles = ['order.editor'];
            const updateOrderAddresses = jest.fn(() => Promise.resolve());
            wrapper = await createWrapper(
                {
                    id: 'order123',
                    primaryOrderDeliveryId: 'primary-shipment',
                    lineItems: [
                        {
                            id: 'lineItemId',
                            type: 'product',
                            referencedId: 'productId',
                            productId: 'productId',
                            payload: {},
                        },
                    ],
                    deliveries: [
                        { id: 'primary-shipment', shippingCosts: { totalPrice: 4.99 } },
                        { id: 'second-shipment', shippingCosts: { totalPrice: 4.99 } },
                    ],
                },
                { orderService: { updateOrderAddresses } },
            );
            await flushPromises();

            Shopware.Store.get('swOrderDetail').setOrderAddressIds({
                orderAddressId: 'orderAddress2',
                customerAddressId: 'customerAddress2',
                type: 'shipping',
                edited: false,
                deliveryId: 'second-shipment',
            });
            await wrapper.find('.sw-order-detail__smart-bar-save-button').trigger('click');
            await flushPromises();

            expect(updateOrderAddresses).toHaveBeenCalledWith(
                expect.any(String),
                [
                    {
                        customerAddressId: 'customerAddress2',
                        type: 'shipping',
                        deliveryId: 'second-shipment',
                    },
                ],
                {},
                { 'sw-version-id': undefined },
            );
        },
    );

    it('should skip order address update', async () => {
        wrapper = await createWrapper();

        const addressMappings = [
            {
                orderAddressId: 'address',
                customerAddressId: 'address',
                type: 'billing',
            },
        ];

        wrapper.vm.orderService.updateOrderAddress = jest.fn(() => Promise.resolve());

        await wrapper.vm.handleOrderAddressUpdate(addressMappings);

        expect(wrapper.vm.orderService.updateOrderAddress).not.toHaveBeenCalled();
    });

    /**
     * The last line item of an order could be deleted without recalculating the total.
     * @regression
     * @see https://github.com/shopware/shopware/issues/5148
     */
    it('should notification error when order line items are empty', async () => {
        const createNotificationErrorMock = jest.fn();
        const createNewVersionIdMock = jest.fn().mockResolvedValue();

        wrapper = await createWrapper({
            lineItems: [],
        });

        wrapper.vm.createNotificationError = createNotificationErrorMock;
        wrapper.vm.createNewVersionId = createNewVersionIdMock;

        await wrapper.vm.onSaveEdits({
            lineItems: [],
        });

        expect(createNotificationErrorMock).toHaveBeenCalledWith({
            message: 'sw-order.detail.messageEmptyLineItems',
        });

        expect(createNewVersionIdMock).toHaveBeenCalled();
        expect(Shopware.Store.get('swOrderDetail').isLoading).toBe(false);
    });

    /**
     * Cart errors in the Administration were always shown in English.
     * @regression
     * @see https://github.com/shopware/shopware/issues/19736
     */
    it('should prefer the server translated message when handling cart errors', async () => {
        wrapper = await createWrapper();

        const createNotificationErrorMock = jest.fn();
        wrapper.vm.createNotificationError = createNotificationErrorMock;

        wrapper.vm.handleCartErrors({
            data: {
                errors: {
                    'promotion-not-found': {
                        level: 20,
                        message: 'Promotion with code SUMMER not found!',
                        messageKey: 'promotion-not-found',
                        translatedMessage: 'Gutscheincode "SUMMER" existiert nicht.',
                    },
                    'custom-plugin-error': {
                        level: 20,
                        message: 'Something went wrong',
                        messageKey: 'custom-plugin-error',
                        translatedMessage: 'checkout.custom-plugin-error',
                    },
                },
            },
        });

        expect(createNotificationErrorMock).toHaveBeenNthCalledWith(1, {
            message: 'Gutscheincode "SUMMER" existiert nicht.',
        });

        expect(createNotificationErrorMock).toHaveBeenNthCalledWith(2, {
            message: 'Something went wrong',
        });
    });

    it('should ask for saving confirmation before continuing', async () => {
        wrapper = await createWrapper();
        const onSaveEditsSpy = jest.fn();
        wrapper.vm.onSaveEdits = onSaveEditsSpy;

        let promise = wrapper.vm.askAndSaveEdits();

        expect(wrapper.vm.askForSaveBeforehand).toBeFalsy();
        expect(await promise).toBe(true);
        expect(onSaveEditsSpy).not.toHaveBeenCalled();

        wrapper.vm.hasOrderDeepEdit = true;
        await flushPromises();

        promise = wrapper.vm.askAndSaveEdits();
        expect(wrapper.vm.askForSaveBeforehand).toBeTruthy();

        wrapper.vm.onAskAndSaveEditsCancel();
        expect(await promise).toBe(false);
        expect(onSaveEditsSpy).not.toHaveBeenCalled();

        promise = wrapper.vm.askAndSaveEdits();
        expect(wrapper.vm.askForSaveBeforehand).toBeTruthy();

        wrapper.vm.onAskAndSaveEditsConfirm();
        Shopware.Store.get('swOrderDetail').savedSuccessful = true;
        expect(await promise).toBe(true);
        expect(onSaveEditsSpy).toHaveBeenCalled();
    });

    it('should call afterSaveFn of saveAndReload', async () => {
        wrapper = await createWrapper();

        let promiseResolved = false;
        const afterSaveFn = jest.fn(() =>
            new Promise((r) => {
                r();
            }).then(() => {
                promiseResolved = true;
            }),
        );

        await wrapper.vm.saveAndReload(afterSaveFn);

        expect(afterSaveFn).toHaveBeenCalledTimes(1);
        expect(promiseResolved).toBe(true);
    });

    it.each([
        [false, 'sw-order.detail.messageSaveError'],
        [true, 'sw-order.detail.messageRecalculationError'],
    ])(
        'should show the plain snippet for an error without a response when isRecalculation is %s',
        async (isRecalculation, message) => {
            wrapper = await createWrapper();

            const createNotificationErrorMock = jest.fn();
            wrapper.vm.createNotificationError = createNotificationErrorMock;

            wrapper.vm.onError(new Error('network down'), isRecalculation);

            expect(createNotificationErrorMock).toHaveBeenCalledWith({ message });
        },
    );

    /**
     * Order save, cancel and recalculate errors showed a generic message without the API detail.
     * @regression
     * @see https://github.com/shopware/shopware/issues/20350
     */
    it.each([
        [
            'onSaveEdits',
            'sw-order.detail.messageSaveError: save failed',
            (vm) => (vm.orderRepository.save = jest.fn(() => Promise.reject(apiError('save failed')))),
        ],
        [
            'onCancelEditing',
            'sw-order.detail.messageSaveError: delete failed',
            (vm) =>
                (vm.orderRepository.deleteVersion = jest
                    .fn()
                    .mockResolvedValue([])
                    .mockRejectedValueOnce(apiError('delete failed'))),
        ],
        [
            'onRecalculateAndReload',
            'sw-order.detail.messageRecalculationErrorrecalculate failed',
            (vm) => (vm.orderService.recalculateOrder = jest.fn(() => Promise.reject(apiError('recalculate failed')))),
        ],
        [
            'saveAndReload',
            'sw-order.detail.messageSaveError: save failed',
            (vm) => (vm.orderRepository.save = jest.fn(() => Promise.reject(apiError('save failed')))),
        ],
        [
            'onSaveAndRecalculate',
            'sw-order.detail.messageSaveError: save failed',
            (vm) => (vm.orderRepository.save = jest.fn(() => Promise.reject(apiError('save failed')))),
        ],
        [
            'onSaveAndRecalculate',
            'sw-order.detail.messageRecalculationErrorrecalculate failed',
            (vm) => (vm.orderService.recalculateOrder = jest.fn(() => Promise.reject(apiError('recalculate failed')))),
        ],
    ])(
        'should forward the real API error detail from %s to the notification "%s"',
        async (methodName, message, rejectWith) => {
            wrapper = await createWrapper({
                lineItems: [{ id: 'lineItem1' }],
            });
            await flushPromises();

            const createNotificationErrorMock = jest.fn();
            wrapper.vm.createNotificationError = createNotificationErrorMock;
            rejectWith(wrapper.vm);

            await wrapper.vm[methodName]();

            expect(createNotificationErrorMock).toHaveBeenCalledWith({ message });
        },
    );

    /** @characterization */
    it('should show the translated message of an API error code instead of its detail', async () => {
        wrapper = await createWrapper();

        const createNotificationErrorMock = jest.fn();
        wrapper.vm.createNotificationError = createNotificationErrorMock;

        wrapper.vm.onError({
            response: { data: { errors: [{ code: 'KNOWN_CODE', detail: 'English detail' }] } },
        });

        expect(createNotificationErrorMock).toHaveBeenCalledWith({
            message: 'sw-order.detail.messageSaveError: global.error-codes.KNOWN_CODE',
        });
    });
});

function apiError(detail) {
    return {
        response: {
            data: {
                errors: [{ detail }],
            },
        },
    };
}
