import { mount } from '@vue/test-utils';
import ShopwareError from 'src/core/data/ShopwareError';
import CustomerVatIdService from 'src/app/service/customer-vat-id.service';

/**
 * @sw-package checkout
 */

const { Context } = Shopware;
const { EntityCollection } = Shopware.Data;

async function createWrapper({
    repositoryMocks = {
        customerRepositoryMock: undefined,
        languageRepositoryMock: undefined,
    },
    contactPersonRequired = true,
    createAddressId = () => 'new-shipping-address-id',
} = {}) {
    const repositoryFactory = {
        create: (entity) => {
            if (entity === 'customer') {
                if (repositoryMocks.customerRepositoryMock) {
                    return repositoryMocks.customerRepositoryMock;
                }

                return {
                    create: () => {
                        return {
                            id: '1',
                            addresses: new EntityCollection('/customer_address', 'customer_address', Context.api, null, []),
                        };
                    },
                    save: () => Promise.resolve(),
                };
            }

            if (entity === 'language') {
                if (repositoryMocks.languageRepositoryMock) {
                    return repositoryMocks.languageRepositoryMock;
                }

                return {
                    searchIds: () =>
                        Promise.resolve({
                            total: 1,
                            data: ['1'],
                        }),
                };
            }

            if (entity === 'salutation') {
                return {
                    searchIds: () =>
                        Promise.resolve({
                            total: 1,
                            data: ['salutationId'],
                        }),
                };
            }

            if (entity === 'customer_address') {
                return {
                    create: () => {
                        return {
                            id: createAddressId(),
                        };
                    },
                };
            }

            return {
                create: () => Promise.resolve(),
            };
        },
    };

    return mount(await wrapTestComponent('sw-order-new-customer-modal', { sync: true }), {
        global: {
            stubs: {
                'sw-modal': {
                    template: '<div class="sw-modal"><slot></slot><slot name="modal-footer"></slot></div>',
                },
                'sw-tabs': await wrapTestComponent('sw-tabs'),
                'sw-tabs-deprecated': await wrapTestComponent('sw-tabs-deprecated', { sync: true }),
                'sw-tabs-item': await wrapTestComponent('sw-tabs-item'),
                'mt-tabs': {
                    name: 'mt-tabs',
                    emits: ['new-item-active'],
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
                    template: '<div class="mt-tabs"></div>',
                },
                'sw-customer-address-form': true,
                'sw-customer-base-form': true,
                'sw-extension-component-section': true,
                'router-link': true,
                'sw-loader': true,
            },
            provide: {
                repositoryFactory,
                customerVatIdService: new CustomerVatIdService(repositoryFactory),
                numberRangeService: {
                    reverse: () => Promise.resolve(),
                },
                systemConfigApiService: {
                    getValues: () => Promise.resolve({ 'core.loginRegistration.passwordMinLength': 8 }),
                },
                companyAccountNameFieldsService: {
                    isContactPersonRequired: () => Promise.resolve(contactPersonRequired),
                },
                customerValidationService: {
                    checkCustomerEmail: () => Promise.resolve(),
                },
            },
        },
    });
}

function customerRepositoryWith(save) {
    return {
        create: () => ({
            id: '1',
            addresses: new EntityCollection('/customer_address', 'customer_address', Context.api, null, []),
        }),
        save,
    };
}

async function clickSave(wrapper) {
    await wrapper.findByText('button', 'global.default.save').trigger('click');
    await flushPromises();
}

describe('src/module/sw-order/component/sw-order-new-customer-modal', () => {
    let wrapper;

    beforeEach(async () => {
        Shopware.Store.get('error').resetApiErrors();
        wrapper = await createWrapper();
    });

    it('saves a company account without a contact person once the settings release the names', async () => {
        const save = jest.fn(() => Promise.resolve());
        wrapper = await createWrapper({
            repositoryMocks: { customerRepositoryMock: customerRepositoryWith(save) },
            contactPersonRequired: false,
        });
        await flushPromises();

        await wrapper.setData({ customer: { accountType: 'business', company: 'Acme GmbH' } });
        await clickSave(wrapper);

        expect(save).toHaveBeenCalledTimes(1);

        const [savedCustomer] = save.mock.calls[0];
        expect(savedCustomer.firstName).toBe('');
        expect(savedCustomer.lastName).toBe('');
        expect(savedCustomer.addresses.first().firstName).toBe('');
        expect(savedCustomer.addresses.first().lastName).toBe('');
        expect(savedCustomer.addresses.first().company).toBe('Acme GmbH');
    });

    it('refuses a business customer without a contact person while the settings require one', async () => {
        const save = jest.fn(() => Promise.resolve());
        wrapper = await createWrapper({
            repositoryMocks: { customerRepositoryMock: customerRepositoryWith(save) },
        });
        await flushPromises();

        await wrapper.setData({
            customer: { accountType: 'business', company: 'Acme GmbH', firstName: '', lastName: ' ' },
        });
        await clickSave(wrapper);

        expect(save).not.toHaveBeenCalled();
        expect(Shopware.Store.get('error').getApiErrorFromPath('customer', '1', ['firstName'])).toBeInstanceOf(
            ShopwareError,
        );
        expect(Shopware.Store.get('error').getApiErrorFromPath('customer', '1', ['lastName'])).toBeInstanceOf(ShopwareError);
    });

    it('leaves the names alone while the settings keep the contact person', async () => {
        const save = jest.fn(() => Promise.resolve());
        wrapper = await createWrapper({
            repositoryMocks: { customerRepositoryMock: customerRepositoryWith(save) },
        });
        await flushPromises();

        await wrapper.setData({
            customer: { accountType: 'business', company: 'Acme GmbH', firstName: 'Ada', lastName: 'Lovelace' },
        });
        await clickSave(wrapper);

        expect(save).toHaveBeenCalledTimes(1);

        const [savedCustomer] = save.mock.calls[0];
        expect(savedCustomer.firstName).toBe('Ada');
        expect(savedCustomer.addresses.first().firstName).toBeUndefined();
        expect(savedCustomer.addresses.first().company).toBeUndefined();
    });

    /**
     * Required-field warnings stayed on the order page after closing the new customer modal.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18694
     */
    it('should not leave any warnings behind when the modal is closed', async () => {
        const errorStore = Shopware.Store.get('error');
        const billingAddressMock = {
            getEntityName: () => 'customer_address',
            id: wrapper.vm.billingAddress.id,
        };
        const customerMock = {
            getEntityName: () => 'customer',
            id: wrapper.vm.customer.id,
        };

        wrapper.vm.createErrorMessageForCompanyField();
        errorStore.addApiError({
            expression: `customer.${customerMock.id}.email`,
            error: new ShopwareError({ code: 'CONTENT__CUSTOMER_EMAIL_NOT_UNIQUE' }),
        });

        expect(errorStore.getApiError(billingAddressMock, 'company')).toBeInstanceOf(ShopwareError);
        expect(errorStore.getApiError(customerMock, 'email')).toBeInstanceOf(ShopwareError);

        wrapper.vm.onClose();

        expect(errorStore.getApiError(billingAddressMock, 'company')).toBeNull();
        expect(errorStore.getApiError(customerMock, 'email')).toBeNull();
        expect(wrapper.emitted('close')).toBeTruthy();
    });

    /**
     * A rejected postal code marked the address tabs although its address was no longer part of the form.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23624
     */
    describe('postal code errors of addresses that left the form', () => {
        const errorStore = Shopware.Store.get('error');

        function addZipCodeError(addressId) {
            errorStore.addApiError({
                expression: `customer_address.${addressId}.zipcode`,
                error: new ShopwareError({ code: 'ZIP_CODE_INVALID' }),
            });
        }

        /** @regression */
        it('should clear the postal code error when the modal is closed', async () => {
            await flushPromises();
            addZipCodeError('new-shipping-address-id');

            await wrapper.findByText('button', 'global.default.cancel').trigger('click');

            expect(errorStore.existsErrorInProperty('customer_address', ['zipcode'])).toBe(false);
        });

        /** @regression */
        it.activeFeatureFlags(['v6.8.0.0'])('should clear it when the shipping address is dropped', async () => {
            const addressIds = ['billing-address-id', 'shipping-address-id'];
            wrapper = await createWrapper({
                repositoryMocks: {
                    customerRepositoryMock: {
                        create: () => ({
                            id: '1',
                            isNew: () => true,
                            addresses: new EntityCollection('/customer_address', 'customer_address', Context.api, null, []),
                        }),
                    },
                },
                createAddressId: () => addressIds.shift(),
            });
            await flushPromises();
            await wrapper.setData({ activeTab: 'shippingAddress' });

            const sameBillingSwitch = wrapper.get('.mt-switch input');
            await sameBillingSwitch.setValue(false);
            addZipCodeError('shipping-address-id');
            await flushPromises();

            const tabErrors = () =>
                wrapper
                    .getComponent({ name: 'mt-tabs' })
                    .props('items')
                    .map(({ hasError }) => hasError);
            expect(tabErrors()).toEqual([false, true, true]);

            await sameBillingSwitch.setValue(true);

            expect(tabErrors()).toEqual([false, false, false]);
        });
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the legacy new-customer tabs.
    it.deprecated('v6.8.0.0')('should render the fallback tabs branch', () => {
        expect(wrapper.find('.sw-tabs').exists()).toBe(true);
        expect(wrapper.findComponent({ name: 'mt-tabs' }).exists()).toBe(false);
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should render meteor tabs', async () => {
        wrapper = await createWrapper();

        const tabs = wrapper.getComponent({ name: 'mt-tabs' });

        expect(tabs.props('positionIdentifier')).toBe('sw-order-new-customer-modal');
        expect(tabs.props('defaultItem')).toBe('details');
        expect(tabs.props('items')).toEqual([
            {
                label: 'sw-order.newCustomerModal.labelDetails',
                name: 'details',
                hasError: false,
            },
            {
                label: 'sw-order.createBase.detailsBody.labelBillingAddress',
                name: 'billingAddress',
                hasError: false,
            },
            {
                label: 'sw-order.createBase.detailsBody.labelShippingAddress',
                name: 'shippingAddress',
                hasError: false,
            },
        ]);
        expect(wrapper.findComponent({ name: 'sw-tabs' }).exists()).toBe(false);
        expect(wrapper.find('sw-customer-base-form-stub').exists()).toBe(true);
        expect(wrapper.find('sw-customer-address-form-stub').exists()).toBe(false);
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should switch meteor tab content when the active tab changes', async () => {
        wrapper = await createWrapper();

        wrapper.getComponent({ name: 'mt-tabs' }).vm.$emit('new-item-active', 'billingAddress');
        await flushPromises();

        expect(wrapper.vm.activeTab).toBe('billingAddress');
        expect(wrapper.find('sw-customer-base-form-stub').exists()).toBe(false);
        expect(wrapper.find('sw-customer-address-form-stub').exists()).toBe(true);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23624
     */
    it.activeFeatureFlags(['v6.8.0.0'])('should pass zip validation errors to both address tabs', async () => {
        wrapper = await createWrapper();

        Shopware.Store.get('error').addApiError({
            expression: 'customer.1.email',
            error: new ShopwareError({
                code: 'c1051bb4-d103-4f74-8988-acbcafc7fdc3',
                detail: 'This value should not be blank.',
                status: '400',
                template: 'This value should not be blank.',
            }),
        });

        Shopware.Store.get('error').addApiError({
            expression: 'customer_address.1.zipcode',
            error: new ShopwareError({
                code: 'ZIP_CODE_INVALID',
                detail: 'This value is not a valid ZIP code for country DE',
                status: '400',
                template: 'This value is not a valid ZIP code for country DE',
            }),
        });

        await flushPromises();

        expect(wrapper.getComponent({ name: 'mt-tabs' }).props('items')).toEqual([
            {
                label: 'sw-order.newCustomerModal.labelDetails',
                name: 'details',
                hasError: true,
            },
            {
                label: 'sw-order.createBase.detailsBody.labelBillingAddress',
                name: 'billingAddress',
                hasError: true,
            },
            {
                label: 'sw-order.createBase.detailsBody.labelShippingAddress',
                name: 'shippingAddress',
                hasError: false,
            },
        ]);

        wrapper.vm.customer.defaultShippingAddressId = 'different-shipping-address-id';
        await flushPromises();

        expect(wrapper.getComponent({ name: 'mt-tabs' }).props('items')[2]).toEqual({
            label: 'sw-order.createBase.detailsBody.labelShippingAddress',
            name: 'shippingAddress',
            hasError: true,
        });
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the legacy new-customer tabs.
    it.deprecated('v6.8.0.0')('should navigate tab correctly', async () => {
        let customerBaseForm = wrapper.find('sw-customer-base-form-stub');
        let customerAddressForm = wrapper.find('sw-customer-address-form-stub');

        expect(customerBaseForm.exists()).toBeTruthy();
        expect(customerAddressForm.exists()).toBeFalsy();

        const tabItems = wrapper.findAll('.sw-tabs-item');
        await tabItems.at(1).trigger('click');

        customerBaseForm = wrapper.find('sw-customer-base-form-stub');
        customerAddressForm = wrapper.find('sw-customer-address-form-stub');

        expect(customerBaseForm.exists()).toBeFalsy();
        expect(customerAddressForm.exists()).toBeTruthy();
    });

    it('should override context when the sales channel does not exist language compared to the API language', async () => {
        await wrapper.unmount();
        wrapper = await createWrapper({
            repositoryMocks: {
                customerRepositoryMock: {
                    create: () => ({
                        id: '1',
                        addresses: new EntityCollection('/customer_address', 'customer_address', Context.api, null, []),
                    }),
                    save: jest.fn((customer, context) => Promise.resolve(context)),
                },
            },
        });

        wrapper.vm.validateEmail = jest.fn().mockImplementation(() => Promise.resolve({ isValid: true }));

        expect(await wrapper.vm.languageId).toEqual(Shopware.Context.api.languageId);

        await wrapper.setData({
            customer: {
                id: '1',
                email: 'user@domain.com',
                accountType: 'business',
                password: 'shopware',
                salesChannelId: 'a7921464677a4ef591683d144beecd24',
                company: 'Shopware',
                firstName: 'Ada',
                lastName: 'Lovelace',
            },
        });

        expect(await wrapper.vm.languageId).toBe('1');

        const context = await wrapper.vm.onSave();

        expect(context.languageId).toBe('1');
    });

    it('should keep context when sales channel exists language compared to API language', async () => {
        await wrapper.unmount();
        wrapper = await createWrapper({
            repositoryMocks: {
                languageRepositoryMock: {
                    searchIds: () =>
                        Promise.resolve({
                            total: 1,
                            data: [Shopware.Context.api.languageId],
                        }),
                },
                customerRepositoryMock: {
                    create: () => ({
                        id: '1',
                        addresses: new EntityCollection('/customer_address', 'customer_address', Context.api, null, []),
                    }),
                    save: jest.fn((customer, context) => Promise.resolve(context)),
                },
            },
        });

        wrapper.vm.validateEmail = jest.fn().mockImplementation(() => Promise.resolve({ isValid: true }));

        expect(await wrapper.vm.languageId).toEqual(Shopware.Context.api.languageId);

        await wrapper.setData({
            customer: {
                id: '1',
                email: 'user@domain.com',
                accountType: 'business',
                password: 'shopware',
                salesChannelId: 'a7921464677a4ef591683d144beecd24',
                company: 'Shopware',
                firstName: 'Ada',
                lastName: 'Lovelace',
            },
        });

        expect(await wrapper.vm.languageId).toEqual(Shopware.Context.api.languageId);

        const context = await wrapper.vm.onSave();

        expect(context.languageId).toEqual(Shopware.Context.api.languageId);
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the legacy new-customer tabs.
    it.deprecated('v6.8.0.0')('should show error inside sw-tabs-item component', async () => {
        let swDetailsTab = wrapper.findAll('.sw-tabs-item').at(0);
        let swBillingAddressTab = wrapper.findAll('.sw-tabs-item').at(1);

        expect(swDetailsTab.find('.mt-icon').exists()).toBe(false);
        expect(swBillingAddressTab.find('.mt-icon').exists()).toBe(false);

        Shopware.Store.get('error').addApiError({
            expression: 'customer.1.email',
            error: new ShopwareError({
                code: 'c1051bb4-d103-4f74-8988-acbcafc7fdc3',
                detail: 'This value should not be blank.',
                status: '400',
                template: 'This value should not be blank.',
            }),
        });

        wrapper.vm.customerRepository.save = jest.fn(() => Promise.resolve());

        const saveButton = wrapper.findByText('button', 'global.default.save');

        await saveButton.trigger('click');

        swDetailsTab = wrapper.findAll('.sw-tabs-item').at(0);
        swBillingAddressTab = wrapper.findAll('.sw-tabs-item').at(1);

        expect(swDetailsTab.find('.mt-icon.icon--solid-exclamation-circle').exists()).toBe(true);
        expect(swBillingAddressTab.find('.mt-icon').exists()).toBe(false);
    });

    it('should get default salutation is value not specified', async () => {
        expect(wrapper.vm.customer.salutationId).toBe('salutationId');
    });

    it('should set defaultShippingAddressId to defaultBillingAddressId when newValue is true', async () => {
        await wrapper.setData({
            customer: {
                ...wrapper.vm.customer,
                defaultBillingAddressId: 'billing-address-id',
                isNew: jest.fn(() => false),
            },
        });

        wrapper.vm.isSameBilling = true;
        expect(wrapper.vm.customer.defaultShippingAddressId).toBe('billing-address-id');
    });

    it('should remove all addresses but default billing when customer is new and newValue is true', async () => {
        await wrapper.setData({
            customer: {
                ...wrapper.props().customer,
                defaultBillingAddressId: 'billing-address-id',
                shippingAddressId: 'shipping-address-id',
                addresses: new EntityCollection('/customer_address', 'customer_address', Context.api, null, [
                    { id: 'billing-address-id' },
                    { id: 'shipping-address-id' },
                ]),
                isNew: jest.fn(() => true),
            },
        });

        wrapper.vm.isSameBilling = true;

        expect(wrapper.vm.customer.addresses.has('shipping-address-id')).toBe(false);
        expect(wrapper.vm.customer.addresses.has('billing-address-id')).toBe(true);
    });

    it('should create a new shipping address when newValue is false', async () => {
        await wrapper.setData({
            customer: {
                ...wrapper.props().customer,
                defaultBillingAddressId: 'billing-address-id',
                shippingAddressId: 'shipping-address-id',
                addresses: new EntityCollection('/customer_address', 'customer_address', Context.api, null, [
                    { id: 'billing-address-id' },
                    { id: 'shipping-address-id' },
                ]),
                isNew: jest.fn(() => true),
            },
        });

        wrapper.vm.isSameBilling = true;
        wrapper.vm.isSameBilling = false;

        expect(wrapper.vm.customer.defaultShippingAddressId).toBe('new-shipping-address-id');
        expect(wrapper.vm.customer.addresses.has('new-shipping-address-id')).toBe(true);
        expect(wrapper.vm.defaultSalutationId).toBe('salutationId');
        expect(wrapper.vm.customer.addresses.get('new-shipping-address-id').salutationId).toBe('salutationId');
    });

    it('should does not change defaultShippingAddressId if newValue is the same as isSameBilling', async () => {
        await wrapper.setData({
            customer: {
                ...wrapper.vm.customer,
                defaultBillingAddressId: 'billing-address-id',
                defaultShippingAddressId: 'billing-address-id',
                isNew: jest.fn(() => false),
            },
        });

        const originalShippingAddressId = wrapper.vm.customer.defaultShippingAddressId;
        wrapper.vm.isSameBilling = true;

        expect(wrapper.vm.customer.defaultShippingAddressId).toBe(originalShippingAddressId);
    });
});
