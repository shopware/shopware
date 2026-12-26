import { mount } from '@vue/test-utils';
import OrderApiService from 'src/core/service/api/order.api.service';
import { deprecations } from 'test/_helper_/deprecations';

/**
 * @sw-package checkout
 */
const orderFixture = {
    id: '2720b2fa-2ddc-479b-8c93-864fc8978f77',
    versionId: '305d71dc-7e9d-4ce2-a563-ecf91edd9cb3',
    currency: {
        isoCode: 'EUR',
        symbol: '€',
    },
    lineItems: [
        {
            id: 'a4b4b1cf-95a7-4050-981b-0a1f301f5727',
            type: 'promotion',
            referencedId: '50669d0c-b1d2-470a-bb80-ac5ffa06ef10',
            promotionId: '50669d0c-b1d2-470a-bb80-ac5ffa06ef10',
            payload: {
                code: 'Redeem3456',
            },
        },
        {
            id: '11111111-1111-1111-1111-111111111111',
            type: 'test',
            referencedId: '50669d0c-b1d2-470a-bb80-ac5ffa06ef10',
            promotionId: '50669d0c-b1d2-470a-bb80-ac5ffa06ef10',
            payload: {
                code: 'Fake-line-item',
            },
        },
        {
            id: '6066b693-97ce-4b91-a3e2-e015f0ddfb79',
            type: 'promotion',
            referencedId: 'f13ed3d3-158b-4fdf-bd54-d6fa8b880b83',
            promotionId: 'f13ed3d3-158b-4fdf-bd54-d6fa8b880b83',
            payload: {
                code: 'Redeem23',
            },
        },
        {
            id: '05b5decd-072f-437e-84a3-8be5fb5e5fa7',
            type: 'promotion',
            referencedId: null,
            promotionId: null,
            payload: {
                code: null,
            },
        },
    ],
};

const manualPromotions = orderFixture.lineItems.filter((item) => item.type === 'promotion' && item.referencedId !== null);
const automaticPromotions = orderFixture.lineItems.filter((item) => item.type === 'promotion' && item.referencedId === null);

const successResponseForNotification = {
    data: {
        errors: [
            {
                message: 'success',
            },
        ],
    },
};

const createStateMapper = (customOrder = {}) => {
    Shopware.Store.get('swOrderDetail').$reset();
    Shopware.Store.get('swOrderDetail').order = { ...orderFixture, ...customOrder };
};

/**
 * The real order API service, so the deprecated toggle still runs its guard, answering every request with a success.
 */
function createOrderApiService() {
    const httpClient = { post: () => Promise.resolve(successResponseForNotification) };

    return new OrderApiService(httpClient, { getToken: () => 'token' });
}

/**
 * Whether the order in the store still has a promotion without a code.
 */
function storeHasAutomaticPromotions() {
    return Shopware.Store.get('swOrderDetail').order.lineItems.some(
        (item) => item.type === 'promotion' && item.referencedId === null,
    );
}

/**
 * Lets the deprecated toggle run without a real changeset generator, which needs an entity instead of the fixture.
 * Silenced, as the test setup is not an extension whose override of the deprecated computed should report.
 */
function overrideHasOrderUnsavedChanges(hasOrderUnsavedChanges) {
    Shopware.Feature.silence('V6_8_0_0', () => {
        Shopware.Component.override('sw-order-promotion-field', {
            computed: {
                hasOrderUnsavedChanges() {
                    return hasOrderUnsavedChanges;
                },
            },
        });
    });
}

async function createWrapper(privileges = [], provide = {}) {
    const notificationMixin = {
        methods: {
            createNotificationError() {},
            createNotificationWarning() {},
            createNotificationSuccess() {},
        },
    };

    return mount(await wrapTestComponent('sw-order-promotion-field', { sync: true }), {
        props: {
            isLoading: false,
        },
        global: {
            stubs: {
                'sw-order-promotion-tag-field': true,
                'sw-modal': {
                    emits: ['modal-close'],
                    template: `<div class="sw-modal__content"><slot /></div>`,
                },
            },
            provide: {
                repositoryFactory: {
                    create: () => ({
                        delete: (promotionId) => {
                            createStateMapper({
                                lineItems: orderFixture.lineItems.filter((item) => promotionId !== item.id),
                            });

                            return Promise.resolve(successResponseForNotification);
                        },
                    }),
                },
                orderService: Object.assign(createOrderApiService(), {
                    addPromotionToOrder: (orderId, orderVersionId, code) => {
                        createStateMapper({
                            lineItems: [
                                ...orderFixture.lineItems,
                                {
                                    id: `this-is-id-${code}`,
                                    type: 'promotion',
                                    referencedId: `this-is-reference-id-${code}`,
                                    payload: {
                                        code: code,
                                    },
                                },
                            ],
                        });

                        return Promise.resolve(successResponseForNotification);
                    },
                    applyAutomaticPromotions: () => {
                        createStateMapper({
                            lineItems: [
                                ...orderFixture.lineItems,
                                {
                                    id: 'auto-applied-promotion',
                                    type: 'promotion',
                                    referencedId: null,
                                    payload: { code: '' },
                                },
                            ],
                        });

                        return Promise.resolve(successResponseForNotification);
                    },
                }),
                acl: {
                    can: (identifier) => {
                        if (!identifier) {
                            return true;
                        }

                        return privileges.includes(identifier);
                    },
                },
                ...provide,
            },
        },
        mixins: [notificationMixin],
    });
}

describe('src/module/sw-order/component/sw-order-promotion-field', () => {
    afterEach(() => {
        Shopware.Component.getOverrideRegistry().delete('sw-order-promotion-field');
    });

    it('should filter manual Promotions', async () => {
        createStateMapper();

        const wrapper = await createWrapper();

        expect(wrapper.vm.manualPromotions).toStrictEqual(manualPromotions);
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with `automaticPromotions` and `hasAutomaticPromotions`.
    it.deprecated('v6.8.0.0')('should filter automatic Promotions', async () => {
        createStateMapper();
        const wrapper = await createWrapper();

        expect(wrapper.vm.automaticPromotions).toStrictEqual(automaticPromotions);
        expect(wrapper.vm.hasAutomaticPromotions).toBeTruthy();
        expect(deprecations).toHaveTriggered('sw-order-promotion-field.automaticPromotions is deprecated.');
        expect(deprecations).toHaveTriggered('sw-order-promotion-field.hasAutomaticPromotions is deprecated.');
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with `toggleAutomaticPromotions`.
    it.deprecated('v6.8.0.0')('should disable automatic promotion on toggle with saved changes', async () => {
        overrideHasOrderUnsavedChanges(false);
        createStateMapper();

        const wrapper = await createWrapper();
        wrapper.vm.disabledAutoPromotions = true;

        await flushPromises();

        expect(storeHasAutomaticPromotions()).toBe(false);
        expect(wrapper.vm.disabledAutoPromotions).toBeTruthy();
        expect(wrapper.emitted('error')).toBeUndefined();
        expect(wrapper.emitted('reload-entity-data')).toBeTruthy();
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with `toggleAutomaticPromotions`.
    it.deprecated('v6.8.0.0')('should skip disable automatic promotion on toggle with unsaved changes', async () => {
        overrideHasOrderUnsavedChanges(true);
        createStateMapper();

        const wrapper = await createWrapper();
        wrapper.vm.disabledAutoPromotions = true;

        expect(storeHasAutomaticPromotions()).toBe(true);
        expect(wrapper.vm.disabledAutoPromotions).toBeTruthy();

        await flushPromises();

        expect(wrapper.vm.disabledAutoPromotions).toBeFalsy();
        expect(storeHasAutomaticPromotions()).toBe(true);

        await flushPromises();

        expect(wrapper.emitted('reload-entity-data')).toBeFalsy();
        expect(wrapper.emitted('error')).toBeUndefined();
    });

    it('should save versioned order before adding promotion code', async () => {
        createStateMapper();

        const wrapper = await createWrapper();
        wrapper.vm.swOrderDetailOnSaveAndReload = jest.fn((afterSaveFn) => afterSaveFn());
        const setLoading = jest.spyOn(Shopware.Store.get('swOrderDetail'), 'setLoading');

        await wrapper.vm.onSubmitCode('Redeem675');
        await flushPromises();

        expect(setLoading).toHaveBeenNthCalledWith(1, ['recalculation', true]);
        expect(wrapper.vm.swOrderDetailOnSaveAndReload).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.promotionCodeTags).toEqual([{ code: 'Redeem3456' }, { code: 'Redeem23' }, { code: 'Redeem675' }]);
        expect(wrapper.emitted('reload-entity-data')).toBeTruthy();
        expect(wrapper.emitted('error')).toBeUndefined();
    });

    it('should save versioned order before applying automatic promotion code', async () => {
        createStateMapper();

        const wrapper = await createWrapper();
        wrapper.vm.swOrderDetailOnSaveAndReload = jest.fn((afterSaveFn) => afterSaveFn());

        await wrapper.vm.applyAutomaticPromotions();
        await flushPromises();

        const autoPromotions = wrapper.vm.order.lineItems
            .filter((item) => item.type === 'promotion' && item.referencedId === null)
            .map((item) => item.id);

        expect(wrapper.vm.swOrderDetailOnSaveAndReload).toHaveBeenCalledTimes(1);
        expect(autoPromotions).toEqual(['05b5decd-072f-437e-84a3-8be5fb5e5fa7', 'auto-applied-promotion']);
        expect(wrapper.emitted('error')).toBeUndefined();
        expect(wrapper.emitted('reload-entity-data')).toBeTruthy();
    });

    /** @characterization */
    it('should report rejected automatic promotions as a recalculation error', async () => {
        createStateMapper();

        const error = new Error('promotions rejected');
        const onError = jest.fn();
        const wrapper = await createWrapper(['order.editor'], {
            orderService: { applyAutomaticPromotions: () => Promise.reject(error) },
            swOrderDetailOnSaveAndReload: (afterSaveFn) => afterSaveFn(),
            swOrderDetailOnError: onError,
        });

        await wrapper.find('.sw-order-promotion-field__apply_auto_promotions__button').trigger('click');
        await flushPromises();

        expect(onError).toHaveBeenCalledWith(error, true);
    });

    it('should save versioned order before removing promotion code', async () => {
        createStateMapper();

        const wrapper = await createWrapper();
        wrapper.vm.swOrderDetailOnSaveAndRecalculate = jest.fn();

        expect(wrapper.vm.order.lineItems).toHaveLength(4);
        wrapper.vm.onRemoveExistingCode({ code: 'Redeem3456' });
        await flushPromises();

        expect(wrapper.vm.swOrderDetailOnSaveAndRecalculate).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.promotionCodeTags).toEqual([{ code: 'Redeem23' }]);
        expect(wrapper.emitted('error')).toBeUndefined();

        expect(wrapper.vm.order.lineItems).toHaveLength(3);
        expect(wrapper.vm.order.lineItems.map((item) => item.id).sort()).toEqual(
            [
                '11111111-1111-1111-1111-111111111111',
                '6066b693-97ce-4b91-a3e2-e015f0ddfb79',
                '05b5decd-072f-437e-84a3-8be5fb5e5fa7',
            ].sort(),
        );
    });

    /**
     * The code stayed on the order, because its line items lose their `promotionId` when the promotion is deleted.
     * @regression
     * @see https://github.com/shopware/shopware/issues/11946
     */
    it('should remove the code of a deleted promotion', async () => {
        const lineItems = orderFixture.lineItems.map((item) => ({ ...item, promotionId: null }));
        createStateMapper({ lineItems });
        const saveAndRecalculate = jest.fn();
        const wrapper = await createWrapper(['order.editor'], { swOrderDetailOnSaveAndRecalculate: saveAndRecalculate });

        const tagField = wrapper.findComponent('sw-order-promotion-tag-field-stub');
        tagField.vm.$emit('on-remove-code', lineItems[0].payload);
        await flushPromises();

        expect(Shopware.Store.get('swOrderDetail').order.lineItems).toEqual(lineItems.slice(1));
        expect(saveAndRecalculate).toHaveBeenCalledTimes(1);
    });

    it('should disable the fields with missing roles', async () => {
        createStateMapper();

        const wrapper = await createWrapper();

        expect(wrapper.find('sw-order-promotion-tag-field-stub').attributes('disabled')).toBe(String(true));
        expect(wrapper.findComponent('.mt-button').props('disabled')).toBe(true);
    });

    it('should enable the fields with roles', async () => {
        createStateMapper();

        const wrapper = await createWrapper(['order.editor']);

        expect(wrapper.find('sw-order-promotion-tag-field-stub').attributes('disabled')).toBeUndefined();
        expect(wrapper.findComponent('.mt-button').props('disabled')).toBeUndefined();
    });

    it('should open modal on errors', async () => {
        createStateMapper();

        const wrapper = await createWrapper(['order.editor']);

        expect(wrapper.find('.sw-modal__content').exists()).toBe(false);

        wrapper.vm.promotionUpdates = [
            {
                messageKey: 'promotion-discount-deleted',
                parameters: { name: 'Disabled Auto promo' },
            },
            {
                messageKey: 'promotion-discount-added',
                parameters: { name: 'New Auto promo' },
            },
        ];

        await flushPromises();

        expect(wrapper.vm.promotionsRemoved).toEqual([wrapper.vm.promotionUpdates[0]]);
        expect(wrapper.vm.promotionsAdded).toEqual([wrapper.vm.promotionUpdates[1]]);

        const modal = wrapper.get('.sw-modal__content');
        expect(modal.text()).toContain('updatesModal.description');
        expect(modal.text()).toContain('updatesModal.promotionAddedTitle');
        expect(modal.text()).toContain('updatesModal.promotionRemovedTitle');
        expect(modal.text()).toContain('Disabled Auto promo');
        expect(modal.text()).toContain('New Auto promo');

        wrapper.vm.dismissPromotionUpdates();
        await flushPromises();

        expect(wrapper.find('.sw-modal__content').exists()).toBe(false);
    });

    /**
     * Cart errors in the Administration were always shown in English.
     * @regression
     * @see https://github.com/shopware/shopware/issues/19736
     */
    it('should prefer the server translated message for promotion cart errors', async () => {
        const wrapper = await createWrapper();

        const createNotificationErrorMock = jest.fn();
        wrapper.vm.createNotificationError = createNotificationErrorMock;

        wrapper.vm.handlePromotionResponse({
            data: {
                errors: [
                    {
                        level: 20,
                        message: 'Promotion with code SUMMER not found!',
                        messageKey: 'promotion-not-found',
                        translatedMessage: 'Gutscheincode "SUMMER" existiert nicht.',
                    },
                    {
                        level: 20,
                        message: 'Something went wrong',
                        messageKey: 'custom-plugin-error',
                        translatedMessage: 'checkout.custom-plugin-error',
                    },
                ],
            },
        });

        expect(createNotificationErrorMock).toHaveBeenNthCalledWith(1, {
            message: 'Gutscheincode "SUMMER" existiert nicht.',
        });

        expect(createNotificationErrorMock).toHaveBeenNthCalledWith(2, {
            message: 'Something went wrong',
        });
    });

    describe('core use of the deprecated automatic promotion members', () => {
        // @deprecated tag:v6.8.0 - Test will be removed together with the automatic promotion members.
        it.deprecated('v6.8.0.0')('applies overrides of the deprecated members, reporting only the overrides', async () => {
            const toggleOverride = jest.fn(() => Promise.resolve());
            const emitLoadingChangeOverride = jest.fn();
            Shopware.Component.override('sw-order-promotion-field', {
                computed: {
                    automaticPromotions() {
                        return [];
                    },
                },
                methods: {
                    toggleAutomaticPromotions: toggleOverride,
                    emitLoadingChange: emitLoadingChangeOverride,
                },
            });
            createStateMapper();

            const wrapper = await createWrapper();
            await flushPromises();

            // The overridden `automaticPromotions` is empty, so `createdComponent()` disables the automatic promotions.
            // eslint-disable-next-line sw-test-rules/no-vm-access -- the data field is not rendered
            expect(wrapper.vm.disabledAutoPromotions).toBe(true);

            // eslint-disable-next-line sw-test-rules/no-vm-access -- the data field is not rendered
            wrapper.vm.disabledAutoPromotions = false;
            await flushPromises();
            expect(toggleOverride).toHaveBeenCalledWith(false);

            // eslint-disable-next-line sw-test-rules/no-vm-access -- the tag field that submits a code is stubbed
            await wrapper.vm.onSubmitCode('Redeem675');
            expect(emitLoadingChangeOverride).toHaveBeenCalledWith(true);

            ['computed "automaticPromotions"', 'method "toggleAutomaticPromotions"', 'method "emitLoadingChange"'].forEach(
                (member) => expect(deprecations).toHaveTriggered(`overrides the deprecated ${member}`),
            );
            expect(deprecations).not.toHaveTriggered(/^sw-order-promotion-field\./);
        });

        // @deprecated tag:v6.8.0 - Test will be removed together with the automatic promotion members.
        it.deprecated('v6.8.0.0')('syncs the toggle state with the automatic promotions without reporting', async () => {
            createStateMapper();

            const wrapper = await createWrapper();
            await flushPromises();
            // eslint-disable-next-line sw-test-rules/no-vm-access -- the data field is not rendered
            expect(wrapper.vm.disabledAutoPromotions).toBe(false);

            createStateMapper({ lineItems: manualPromotions });
            await flushPromises();

            // eslint-disable-next-line sw-test-rules/no-vm-access -- the data field is not rendered
            expect(wrapper.vm.disabledAutoPromotions).toBe(true);
        });

        // @deprecated tag:v6.8.0 - Test will be removed together with `toggleAutomaticPromotions`.
        it.deprecated('v6.8.0.0')('silences only the guard of the toggle, not its body', async () => {
            overrideHasOrderUnsavedChanges(false);
            createStateMapper();

            const wrapper = await createWrapper();
            // An extension's deprecated call from inside the toggle still reports.
            // eslint-disable-next-line sw-test-rules/no-vm-access -- the injection has no rendered counterpart
            wrapper.vm.swOrderDetailOnSaveAndReload = () => {
                // eslint-disable-next-line sw-test-rules/no-vm-access -- extensions reach the deprecated member on the instance
                wrapper.vm.handleUnsavedOrderChangesResponse();
            };

            // eslint-disable-next-line sw-test-rules/no-vm-access -- the data field is not rendered
            wrapper.vm.disabledAutoPromotions = true;
            await flushPromises();

            expect(deprecations).toHaveTriggered(
                'sw-order-promotion-field.handleUnsavedOrderChangesResponse() is deprecated.',
            );
        });
    });

    it.activeFeatureFlags(['v6.8.0.0'])('changes automatic promotions only through the apply button', async () => {
        createStateMapper({ lineItems: manualPromotions });

        const wrapper = await createWrapper(['order.editor']);
        // eslint-disable-next-line sw-test-rules/no-vm-access -- the injected service is not reachable otherwise
        const httpPost = jest.spyOn(wrapper.vm.orderService.httpClient, 'post');
        await flushPromises();

        createStateMapper();
        await flushPromises();

        expect(httpPost).not.toHaveBeenCalled();
        expect(deprecations).not.toHaveTriggered('sw-order-promotion-field.');
    });
});
