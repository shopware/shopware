import { DOMWrapper, mount } from '@vue/test-utils';
import ShopwareError from 'src/core/data/ShopwareError';
import EntityValidationService from 'src/app/service/entity-validation.service';
import { allowDeprecation } from 'test/_helper_/deprecations';

/**
 * @sw-package checkout
 */

const { Context } = Shopware;
const { EntityCollection } = Shopware.Data;

function createCustomerMock() {
    return {
        id: '63e27affb5804538b5b06cb4e344b130',
        addresses: new EntityCollection('/customer_address', 'customer_address', Context.api, null, [
            {
                street: 'Stehr Divide',
                zipcode: '64885-2245',
                city: 'Faheyshire',
                id: '652e9e571cc94bd898077f256dcf629f',
                country: {
                    translated: {
                        name: 'Buzbach',
                    },
                },
                hash: 'isUnique',
                getEntityName: () => 'customer_address',
            },
            {
                street: 'Denesik Bridge',
                zipcode: '05132',
                city: 'Bernierstad',
                company: 'Muster SE',
                department: 'People & Culture',
                id: '652e9e571cc94bd898077f256dcf6233',
                country: {
                    translated: {
                        name: 'Buzbach',
                    },
                },
                countryState: {
                    translated: {
                        name: 'NRW',
                    },
                },
                hash: 'isDuplicate',
                getEntityName: () => 'customer_address',
            },
        ]),
    };
}

const repositorySave = jest.fn();

function page() {
    return new DOMWrapper(document.body);
}

async function openAddressSelect(wrapper) {
    await wrapper.find('.sw-order-address-selection .sw-select__selection').trigger('click');
    await flushPromises();
}

async function openNewAddressModal(wrapper) {
    await openAddressSelect(wrapper);
    await page().get('.sw-select-result__add-new-address').trigger('click');
    await flushPromises();
}

async function openOrderAddressModal(wrapper) {
    await openAddressSelect(wrapper);
    await page().get('.sw-select-option--0 .sw-context-menu-item').trigger('click');
    await flushPromises();
}

async function markAsDefault(wrapper, name, value = true) {
    wrapper.findComponent('.sw-customer-address-form__options').vm.$emit('default-address-change', {
        name,
        id: 'newCustomerAddressId',
        value,
    });
    await flushPromises();
}

async function clickModalButton(analyticsId) {
    await page().get(`[data-analytics-id="sw-order-address-selection.${analyticsId}"]`).trigger('click');
    await flushPromises();
}

async function createWrapper(propsData, customerResponse = createCustomerMock()) {
    // The customer is shared between all address selections of an order, so it is loaded through the store.
    jest.spyOn(Shopware.Store.get('swOrderDetail'), 'loadCustomer').mockImplementation(() => {
        Shopware.Store.get('swOrderDetail').customer = customerResponse;

        return Promise.resolve(customerResponse);
    });

    return mount(await wrapTestComponent('sw-order-address-selection', { sync: true }), {
        global: {
            stubs: {
                'sw-modal': await wrapTestComponent('sw-modal'),
                'sw-select-result': {
                    props: ['item', 'index'],
                    template: `<li :class="componentClasses" class="sw-select-result" @click.stop="onClickResult">
                        <slot></slot></li>`,
                    methods: {
                        onClickResult() {
                            Shopware.Utils.EventBus.emit('item-select', this.item);
                        },
                    },
                    computed: {
                        componentClasses() {
                            return [`sw-select-option--${this.index}`];
                        },
                    },
                },
                'sw-highlight-text': await wrapTestComponent('sw-highlight-text'),
                'sw-select-base': await wrapTestComponent('sw-select-base', { sync: true }),
                'sw-single-select': await wrapTestComponent('sw-single-select', { sync: true }),
                'sw-select-result-list': await wrapTestComponent('sw-select-result-list', { sync: true }),
                'sw-popover': await wrapTestComponent('sw-popover'),
                'sw-popover-deprecated': await wrapTestComponent('sw-popover-deprecated', { sync: true }),
                'sw-block-field': await wrapTestComponent('sw-block-field', { sync: true }),
                'sw-customer-address-form': await wrapTestComponent('sw-customer-address-form'),
                'sw-address': {
                    props: ['formattingAddress'],
                    template: '<div class="sw-address">{{ formattingAddress }}</div>',
                },
                'sw-context-menu-item': await wrapTestComponent('sw-context-menu-item', { sync: true }),
                'sw-base-field': await wrapTestComponent('sw-base-field', {
                    sync: true,
                }),
                'sw-container': await wrapTestComponent('sw-container'),
                'sw-text-field': await wrapTestComponent('sw-text-field'),
                'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                'sw-entity-single-select': await wrapTestComponent('sw-entity-single-select'),
                'sw-customer-address-form-options': await wrapTestComponent('sw-customer-address-form-options'),
                'sw-loader': true,
                'sw-inheritance-switch': true,
                'sw-ai-copilot-badge': true,
                'sw-help-text': true,
                'sw-field-error': true,
                'router-link': true,
                'sw-product-variant-info': true,
                'sw-field-copyable': true,
                'sw-contextual-field': true,
                'sw-checkbox-field': true,
                'sw-custom-field-set-renderer': true,
            },
            provide: {
                repositoryFactory: {
                    create: (entityName) => ({
                        search: () => {
                            return Promise.resolve([]);
                        },
                        save: (entity) => repositorySave(entityName, entity),
                        create: () => ({
                            _isNew: true,
                            id: 'newCustomerAddressId',
                            getEntityName: () => 'customer_address',
                        }),
                    }),
                },
                customSnippetApiService: {
                    render: (address) => {
                        return Promise.resolve({
                            rendered: `${address.street}, ${address.zipcode} ${address.city}`,
                        });
                    },
                },
                shortcutService: {
                    stopEventListener: () => {},
                    startEventListener: () => {},
                },
            },
        },
        props: {
            address: {
                street: 'Denesik Bridge',
                zipcode: '05132',
                city: 'Bernierstad',
                company: 'Muster SE',
                department: 'People & Culture',
                id: '38e8895864a649a1b2ec806dad02ab87',
                country: {
                    translated: {
                        name: 'Buzbach',
                    },
                },
                countryState: {
                    translated: {
                        name: 'NRW',
                    },
                },
                hash: 'isDuplicate',
                getEntityName: () => 'order_address',
            },
            addressId: '38e8895864a649a1b2ec806dad02ab87',
            type: 'billing',
            ...propsData,
        },
    });
}

describe('src/module/sw-order/component/sw-order-address-selection', () => {
    let wrapper;

    beforeEach(async () => {
        allowDeprecation('sw-order-address-selection.customerCriteria is deprecated');
        const orderDetailStore = Shopware.Store.get('swOrderDetail');

        orderDetailStore.$reset();
        orderDetailStore.resetCustomer();
        orderDetailStore.versionContext = {};
        orderDetailStore.order = {
            addresses: [
                {
                    street: 'Denesik Bridge',
                    zipcode: '05132',
                    city: 'Bernierstad',
                    id: '38e8895864a649a1b2ec806dad02ab87',
                    country: {
                        translated: {
                            name: 'Buzbach',
                        },
                    },
                },
            ],
            billingAddressId: '38e8895864a649a1b2ec806dad02ab87',
            orderCustomer: {
                customerId: '63e27affb5804538b5b06cb4e344b130',
            },
        };

        // Modals and popovers are teleported to the body and would otherwise be found by the next test.
        document.body.innerHTML = '';

        repositorySave.mockReset();
        repositorySave.mockResolvedValue();

        wrapper = await createWrapper();
    });

    it('should be able to edit address', async () => {
        expect(wrapper.vm.currentAddress).toBeNull();

        const addressSelection = wrapper.findComponent('.sw-order-address-selection');

        await addressSelection.find('.sw-select__selection').trigger('click');
        await flushPromises();

        const selectEdit = new DOMWrapper(document.body).get('.sw-select-option--0');

        await selectEdit.get('.sw-context-menu-item').trigger('click');

        await flushPromises();

        expect(wrapper.vm.currentAddress).toMatchObject({
            street: 'Denesik Bridge',
            zipcode: '05132',
            city: 'Bernierstad',
            company: 'Muster SE',
            id: '38e8895864a649a1b2ec806dad02ab87',
            country: {
                translated: {
                    name: 'Buzbach',
                },
            },
            countryState: {
                translated: {
                    name: 'NRW',
                },
            },
            department: 'People & Culture',
            hash: 'isDuplicate',
        });
    });

    it('should be able to change the address', async () => {
        const addressSelection = wrapper.find('.sw-order-address-selection');

        expect(addressSelection.find('.sw-single-select__selection-text').text()).toBe(
            'Muster SE - People & Culture, Denesik Bridge, 05132 Bernierstad, NRW, Buzbach',
        );

        await addressSelection.find('.sw-select__selection').trigger('click');
        await flushPromises();

        const select = new DOMWrapper(document.body).get('.sw-select-option--1');

        await select.trigger('click');
        await flushPromises();

        expect(wrapper.emitted('change-address')).toBeTruthy();
        expect(wrapper.emitted('change-address')[0]).toEqual([
            {
                orderAddressId: '38e8895864a649a1b2ec806dad02ab87',
                customerAddressId: '652e9e571cc94bd898077f256dcf629f',
                type: 'billing',
                edited: false,
            },
        ]);
    });

    it('should be able to create new address', async () => {
        expect(wrapper.vm.currentAddress).toBeNull();

        const addressSelection = wrapper.find('.sw-order-address-selection');

        await addressSelection.find('.sw-select__selection').trigger('click');
        await flushPromises();

        const newAddress = new DOMWrapper(document.body).get('.sw-select-result-list__content ul:nth-of-type(1)');

        await newAddress.get('.sw-select-result__add-new-address').trigger('click');
        await flushPromises();

        expect(wrapper.vm.currentAddress._isNew).toBe(true);
        expect(wrapper.vm.currentAddress.customerId).toBe('63e27affb5804538b5b06cb4e344b130');
        expect(wrapper.find('.sw-customer-address-form')).toBeTruthy();
    });

    it('should not offer to create a new address when the customer was deleted', async () => {
        wrapper = await createWrapper({}, null);
        await flushPromises();

        const addressSelection = wrapper.find('.sw-order-address-selection');

        await addressSelection.find('.sw-select__selection').trigger('click');
        await flushPromises();

        expect(wrapper.vm.customer).toBeNull();
        expect(new DOMWrapper(document.body).find('.sw-select-result__add-new-address').exists()).toBeFalsy();
        expect(new DOMWrapper(document.body).findAll('.sw-select-result')).toHaveLength(1);
    });

    /**
     * A newly created inline address was not emitted as the order address, so saving failed.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16802
     */
    it('should select a newly created address after saving it', async () => {
        wrapper = await createWrapper({
            type: 'shipping',
        });

        await flushPromises();

        wrapper.vm.createNewCustomerAddress();
        Object.assign(wrapper.vm.currentAddress, {
            id: 'newCustomerAddressId',
            firstName: 'Ada',
            lastName: 'Lovelace',
            street: 'Example Street 1',
            zipcode: '12345',
            city: 'Example City',
            countryId: 'countryId',
        });

        wrapper.vm.isValidAddress = jest.fn(() => true);

        await wrapper.vm.onSaveAddress();

        expect(wrapper.emitted('change-address')).toEqual([
            [
                {
                    orderAddressId: '38e8895864a649a1b2ec806dad02ab87',
                    customerAddressId: 'newCustomerAddressId',
                    type: 'shipping',
                    edited: false,
                },
            ],
        ]);
    });

    /**
     * Address selections kept separate customers, so edited addresses did not sync until reload.
     * @regression
     * @see https://github.com/shopware/shopware/issues/20211
     */
    it('should read the customer from the order detail store so all address selections stay in sync', async () => {
        await flushPromises();

        expect(wrapper.vm.customer).toBe(Shopware.Store.get('swOrderDetail').customer);
        expect(Shopware.Store.get('swOrderDetail').loadCustomer).toHaveBeenCalledWith('63e27affb5804538b5b06cb4e344b130');
    });

    it('should write the customer back to the store, so inheriting modules can still replace it', async () => {
        await flushPromises();

        const replacement = createCustomerMock();
        replacement.id = 'replacedCustomerId';

        wrapper.vm.customer = replacement;

        expect(Shopware.Store.get('swOrderDetail').customer.id).toBe('replacedCustomerId');
        expect(wrapper.vm.customer).toBe(Shopware.Store.get('swOrderDetail').customer);
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the `customerCriteria` computed property.
    it.deprecated('v6.8.0.0')('should still provide the deprecated customerCriteria', async () => {
        await flushPromises();

        const { associations } = wrapper.vm.customerCriteria.parse();

        expect(Object.keys(associations)).toEqual(['addresses']);
        expect(Object.keys(associations.addresses.associations)).toEqual(['country']);
    });

    /**
     * A saved order address did not show up in the other address selections until page reload.
     * @regression
     * @see https://github.com/shopware/shopware/issues/20211
     */
    it('should reload the shared customer after saving an address, so it is selectable in the other selections', async () => {
        await flushPromises();

        wrapper.vm.createNewCustomerAddress();
        Object.assign(wrapper.vm.currentAddress, {
            id: 'newCustomerAddressId',
            firstName: 'Ada',
            lastName: 'Lovelace',
            street: 'Example Street 1',
            zipcode: '12345',
            city: 'Example City',
            countryId: 'countryId',
        });

        wrapper.vm.isValidAddress = jest.fn(() => true);

        await wrapper.vm.onSaveAddress();

        expect(Shopware.Store.get('swOrderDetail').loadCustomer).toHaveBeenCalledWith(
            '63e27affb5804538b5b06cb4e344b130',
            true,
        );
    });

    it('should not touch the default addresses of the shared customer when canceling the address modal', async () => {
        await flushPromises();
        jest.spyOn(Shopware.EntityDefinition, 'getRequiredFields').mockReturnValue({});

        const customer = Shopware.Store.get('swOrderDetail').customer;
        customer.defaultBillingAddressId = 'original-billing-address';

        await openNewAddressModal(wrapper);
        await markAsDefault(wrapper, 'billing-address');

        expect(customer.defaultBillingAddressId).toBe('original-billing-address');

        await clickModalButton('cancel');

        expect(page().find('.sw-modal').exists()).toBe(false);
        expect(customer.defaultBillingAddressId).toBe('original-billing-address');

        // The canceled selection must not leak into the next address that is saved.
        await openNewAddressModal(wrapper);
        await clickModalButton('save-address');

        expect(repositorySave).toHaveBeenCalledTimes(1);
        expect(repositorySave).toHaveBeenCalledWith('customer', customer);
        expect(customer.defaultBillingAddressId).toBe('original-billing-address');
    });

    it('should only assign the selected default addresses right before saving the customer', async () => {
        await flushPromises();
        jest.spyOn(Shopware.EntityDefinition, 'getRequiredFields').mockReturnValue({});

        const customer = Shopware.Store.get('swOrderDetail').customer;
        customer.defaultBillingAddressId = 'original-billing-address';
        customer.defaultShippingAddressId = 'original-shipping-address';

        const savedDefaultAddressIds = [];
        repositorySave.mockImplementation((entityName, savedCustomer) => {
            savedDefaultAddressIds.push([savedCustomer.defaultBillingAddressId, savedCustomer.defaultShippingAddressId]);

            return Promise.resolve();
        });

        await openNewAddressModal(wrapper);
        await markAsDefault(wrapper, 'billing-address');
        await markAsDefault(wrapper, 'shipping-address');
        await markAsDefault(wrapper, 'shipping-address', false);

        expect(customer.defaultBillingAddressId).toBe('original-billing-address');

        await clickModalButton('save-address');

        expect(savedDefaultAddressIds).toEqual([['newCustomerAddressId', 'original-shipping-address']]);
    });

    /**
     * A rejected address stayed in the shared customer, so it was selectable and blocked every later save.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23624
     */
    it('should drop an address the server rejected and keep the modal open', async () => {
        await flushPromises();
        jest.spyOn(Shopware.EntityDefinition, 'getRequiredFields').mockReturnValue({});

        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const orderDetailStore = Shopware.Store.get('swOrderDetail');

        orderDetailStore.loadCustomer.mockImplementation(() => {
            orderDetailStore.customer = createCustomerMock();

            return Promise.resolve(orderDetailStore.customer);
        });

        repositorySave.mockRejectedValue(new Error('ZIP_CODE_INVALID'));

        await openNewAddressModal(wrapper);
        await clickModalButton('save-address');

        expect(createNotification).toHaveBeenCalledWith(
            expect.objectContaining({ variant: 'error', message: 'sw-order.detail.messageSaveError' }),
        );
        expect(page().find('.sw-modal').exists()).toBe(true);
        expect(orderDetailStore.customer.addresses.has('newCustomerAddressId')).toBe(false);
        expect(wrapper.emitted('change-address')).toBeUndefined();
    });

    it('should not turn an order address into a default address of the customer', async () => {
        await flushPromises();
        jest.spyOn(Shopware.EntityDefinition, 'getRequiredFields').mockReturnValue({});

        const customer = Shopware.Store.get('swOrderDetail').customer;
        customer.defaultBillingAddressId = 'original-billing-address';

        await openOrderAddressModal(wrapper);
        await markAsDefault(wrapper, 'billing-address');
        await clickModalButton('save-address');

        expect(repositorySave).toHaveBeenCalledTimes(1);
        expect(repositorySave).toHaveBeenCalledWith('order', Shopware.Store.get('swOrderDetail').order);
        expect(customer.defaultBillingAddressId).toBe('original-billing-address');

        // Saving a customer address afterwards must not persist the default checked on the order address.
        await openNewAddressModal(wrapper);
        await clickModalButton('save-address');

        expect(repositorySave).toHaveBeenLastCalledWith('customer', customer);
        expect(customer.defaultBillingAddressId).toBe('original-billing-address');
    });

    it('should keep addresses with different hashes even when their contents match', async () => {
        await flushPromises();

        Shopware.Store.get('swOrderDetail').customer.addresses.push({
            street: 'Denesik Bridge',
            zipcode: '05132',
            city: 'Bernierstad',
            company: 'Muster SE',
            department: 'People & Culture',
            id: 'same-content-different-hash',
            hash: 'different-hash',
            country: {
                translated: {
                    name: 'Buzbach',
                },
            },
            getEntityName: () => 'customer_address',
        });
        await flushPromises();

        await openAddressSelect(wrapper);

        const matchingOptions = page()
            .findAll('.sw-select-result-list__item-list .sw-select-result')
            .filter((option) => option.text().includes('Denesik Bridge'));

        expect(matchingOptions).toHaveLength(2);
    });

    /**
     * Inline-created addresses lost their id, so saving the order address mapping failed.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16802
     */
    it('should keep id on options for addresses where id is not enumerable via spread', async () => {
        await flushPromises();

        const newAddressId = 'new-customer-address-without-enumerable-id';
        const draft = {
            street: 'Ada Street 1',
            zipcode: '12345',
            city: 'Example City',
            country: {
                translated: {
                    name: 'Buzbach',
                },
            },
            hash: 'brandNewAddress',
            getEntityName: () => 'customer_address',
        };
        // Mimic Entity proxy: id is readable but missing from Object spread / own keys
        const entityLikeAddress = new Proxy(draft, {
            get(target, property) {
                if (property === 'id') {
                    return newAddressId;
                }

                return target[property];
            },
        });

        wrapper.vm.customer.addresses.push(entityLikeAddress);

        const option = wrapper.vm.addressOptions.find((item) => item.street === 'Ada Street 1');

        expect(option).toBeDefined();
        expect(option.id).toBe(newAddressId);
        // Selecting uses option.id as customerAddressId; without the explicit assignment this is undefined
        expect({ ...draft }.id).toBeUndefined();

        wrapper.vm.onAddressChange(option.id);

        expect(wrapper.emitted('change-address').at(-1)).toEqual([
            {
                orderAddressId: '38e8895864a649a1b2ec806dad02ab87',
                customerAddressId: newAddressId,
                type: 'billing',
                edited: false,
            },
        ]);
    });

    it('should be able to get the options with props', async () => {
        const addressSelection = wrapper.find('.sw-order-address-selection');

        await addressSelection.find('.sw-select__selection').trigger('click');
        await flushPromises();

        const list = new DOMWrapper(document.body).get('.sw-select-result-list__item-list');

        expect(list.findAll('.sw-select-result')).toHaveLength(2);

        const firstSelection = list.get('.sw-select-result .sw-order-address-selection__information');
        expect(firstSelection.findAll('p').at(1).text()).toBe('Muster SE - People & Culture');
        expect(firstSelection.findAll('p').at(2).text()).toBe('Denesik Bridge');
        expect(firstSelection.findAll('p').at(3).text()).toBe('05132 Bernierstad');
        expect(firstSelection.findAll('p').at(4).text()).toBe('Buzbach');

        const secondSelection = list.findAll('.sw-select-result .sw-order-address-selection__information').at(1);
        expect(secondSelection.findAll('p').at(1).text()).toBe('Stehr Divide');
        expect(secondSelection.findAll('p').at(2).text()).toBe('64885-2245 Faheyshire');
        expect(secondSelection.findAll('p').at(3).text()).toBe('Buzbach');
    });

    /**
     * The address options listed street, zipcode and city, but dropped both additional address lines.
     * @regression
     * @see https://github.com/shopware/shopware/issues/4248
     */
    it('should show the additional address lines in the address options', async () => {
        wrapper = await createWrapper({
            address: {
                ...wrapper.props('address'),
                additionalAddressLine1: 'Building 7',
                additionalAddressLine2: 'Second floor',
            },
        });

        await flushPromises();

        await wrapper.find('.sw-select__selection').trigger('click');
        await flushPromises();

        const list = new DOMWrapper(document.body).get('.sw-select-result-list__item-list');
        const firstAddress = list.get('.sw-select-result .sw-order-address-selection__information');
        const secondAddress = list.findAll('.sw-select-result .sw-order-address-selection__information').at(1);

        expect(firstAddress.text()).toContain('Building 7');
        expect(firstAddress.text()).toContain('Second floor');
        expect(secondAddress.text()).not.toContain('Building 7');
    });

    it('should be able to get the options with not props', async () => {
        wrapper = await createWrapper({
            address: null,
            addressId: null,
        });

        await flushPromises();

        const addressSelection = wrapper.find('.sw-order-address-selection');

        await addressSelection.find('.sw-select__selection').trigger('click');
        await flushPromises();

        const list = new DOMWrapper(document.body).get('.sw-select-result-list__item-list');

        const information = list.get('.sw-select-result .sw-order-address-selection__information');

        expect(list.findAll('.sw-select-result')).toHaveLength(2);
        expect(information.findAll('p').at(1).text()).toBe('Stehr Divide');
        expect(information.findAll('p').at(2).text()).toBe('64885-2245 Faheyshire');
        expect(information.findAll('p').at(3).text()).toBe('Buzbach');
    });

    /**
     * Required-field errors of an address were never cleared, leaving a stale banner on the order page.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18694
     */
    it('should report and clear required field errors when validating an address', async () => {
        await flushPromises();

        const errorStore = Shopware.Store.get('error');
        jest.spyOn(Shopware.EntityDefinition, 'getRequiredFields').mockReturnValue({
            firstName: {},
            lastName: {},
        });

        const address = {
            id: 'new-address-id',
            firstName: '',
            lastName: 'Lovelace',
            getEntityName: () => 'customer_address',
        };

        errorStore.addApiError({
            expression: 'customer_address.new-address-id.lastName',
            error: new ShopwareError({ code: EntityValidationService.ERROR_CODE_REQUIRED }),
        });

        expect(wrapper.vm.isValidAddress(address)).toBe(false);

        expect(errorStore.getApiError(address, 'firstName')).toBeInstanceOf(ShopwareError);
        expect(errorStore.getApiError(address, 'lastName')).toBeNull();
    });

    it('should keep a server reported error when validating an address', async () => {
        await flushPromises();

        const errorStore = Shopware.Store.get('error');
        jest.spyOn(Shopware.EntityDefinition, 'getRequiredFields').mockReturnValue({
            firstName: {},
            lastName: {},
        });

        const address = {
            id: 'new-address-id',
            firstName: '',
            lastName: 'Lovelace',
            getEntityName: () => 'customer_address',
        };

        errorStore.addApiError({
            expression: 'customer_address.new-address-id.lastName',
            error: new ShopwareError({ code: 'LAST_NAME_IS_TOO_LONG' }),
        });

        expect(wrapper.vm.isValidAddress(address)).toBe(false);

        expect(errorStore.getApiError(address, 'lastName')).toBeInstanceOf(ShopwareError);
    });

    /**
     * Required-field warnings stayed on the order page after closing the address modal.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18694
     */
    it('should not leave any warnings on the order page when the address modal is closed', async () => {
        await flushPromises();

        const errorStore = Shopware.Store.get('error');

        wrapper.vm.currentAddress = {
            id: 'closed-address-id',
            getEntityName: () => 'customer_address',
        };

        await expect(wrapper.vm.onSaveAddress()).rejects.toBeUndefined();

        expect(errorStore.getErrorsForEntity('customer_address', 'closed-address-id')).not.toBeNull();

        wrapper.vm.currentAddress = null;
        await flushPromises();

        expect(errorStore.getErrorsForEntity('customer_address', 'closed-address-id')).toBeNull();
    });

    it('should keep a server reported error when the address modal is closed', async () => {
        await flushPromises();

        const errorStore = Shopware.Store.get('error');
        const address = { id: 'kept-address-id', getEntityName: () => 'customer_address' };

        errorStore.addApiError({
            expression: 'customer_address.kept-address-id.additionalAddressLine1',
            error: new ShopwareError({ code: 'ADDITIONAL_ADDR1_IS_TOO_LONG' }),
        });

        wrapper.vm.currentAddress = address;
        await flushPromises();

        wrapper.vm.currentAddress = null;
        await flushPromises();

        expect(errorStore.getApiError(address, 'additionalAddressLine1')).toBeInstanceOf(ShopwareError);
    });

    /**
     * Required-field warnings stayed on the order page after closing the address modal.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18694
     */
    it('should clear pending required field errors when the component is torn down', async () => {
        await flushPromises();

        const errorStore = Shopware.Store.get('error');
        const address = { id: 'torn-down-address-id', getEntityName: () => 'customer_address' };

        errorStore.addApiError({
            expression: 'customer_address.torn-down-address-id.firstName',
            error: new ShopwareError({ code: EntityValidationService.ERROR_CODE_REQUIRED }),
        });

        wrapper.vm.currentAddress = address;
        await flushPromises();

        wrapper.unmount();

        expect(errorStore.getApiError(address, 'firstName')).toBeNull();
    });

    it('should show a notification when trying to save an invalid address', async () => {
        await flushPromises();

        const notificationSpy = jest.spyOn(wrapper.vm, 'createNotificationError');

        wrapper.vm.currentAddress = {
            id: 'new-address-id',
            firstName: '',
            getEntityName: () => 'customer_address',
        };

        await expect(wrapper.vm.onSaveAddress()).rejects.toBeUndefined();
        expect(notificationSpy).toHaveBeenCalled();
    });

    it('renders the selected address details below the select', async () => {
        await flushPromises();

        const selectedAddress = wrapper.find('.sw-order-address-selection__selected-address');
        const selectedAddressContent = selectedAddress.find('.sw-address');

        expect(selectedAddress.exists()).toBe(true);
        expect(selectedAddressContent.text()).toBe('Denesik Bridge, 05132 Bernierstad');
    });

    it('should load the customer of the new order when the order is replaced while the selection stays mounted', async () => {
        await flushPromises();

        const orderDetailStore = Shopware.Store.get('swOrderDetail');
        orderDetailStore.order = {
            ...orderDetailStore.order,
            id: 'second-order-id',
            orderCustomer: {
                customerId: '2b8f9d5e0c4a4b1f8e7d6c5b4a392817',
            },
        };
        await flushPromises();

        expect(orderDetailStore.loadCustomer).toHaveBeenLastCalledWith('2b8f9d5e0c4a4b1f8e7d6c5b4a392817');
    });

    it('should load the new customer when the customer of the same order changes', async () => {
        await flushPromises();

        const orderDetailStore = Shopware.Store.get('swOrderDetail');
        orderDetailStore.order = {
            ...orderDetailStore.order,
            orderCustomer: {
                customerId: '2b8f9d5e0c4a4b1f8e7d6c5b4a392817',
            },
        };
        await flushPromises();

        expect(orderDetailStore.loadCustomer).toHaveBeenLastCalledWith('2b8f9d5e0c4a4b1f8e7d6c5b4a392817');
    });

    it('should load the customer again when the next order belongs to the same customer', async () => {
        await flushPromises();

        const orderDetailStore = Shopware.Store.get('swOrderDetail');
        orderDetailStore.loadCustomer.mockClear();

        // the order detail page resets the customer before it loads the next order
        orderDetailStore.resetCustomer();
        orderDetailStore.order = { ...orderDetailStore.order, id: 'second-order-id' };
        await flushPromises();

        expect(orderDetailStore.loadCustomer).toHaveBeenCalledTimes(1);
        expect(orderDetailStore.loadCustomer).toHaveBeenCalledWith('63e27affb5804538b5b06cb4e344b130');
        expect(orderDetailStore.customer).not.toBeNull();
    });

    it('should drop the address state of the previous order when the order is replaced', async () => {
        await flushPromises();

        const orderDetailStore = Shopware.Store.get('swOrderDetail');
        orderDetailStore.customer.defaultShippingAddressId = 'previous-default-address-id';

        const openNewAddressModal = async () => {
            await wrapper.find('.sw-order-address-selection .sw-select__selection').trigger('click');
            await flushPromises();
            await new DOMWrapper(document.body).get('.sw-select-result__add-new-address').trigger('click');
            await flushPromises();
        };

        await openNewAddressModal();
        wrapper.findComponent('.sw-customer-address-form__options').vm.$emit('default-address-change', {
            name: 'shipping-address',
            id: 'customer-address-id',
            value: true,
        });
        expect(orderDetailStore.customer.defaultShippingAddressId).toBe('customer-address-id');

        orderDetailStore.order = {
            ...orderDetailStore.order,
            id: 'second-order-id',
        };
        await wrapper.setProps({ address: { ...wrapper.props('address'), id: 'second-order-address-id' } });
        await flushPromises();

        expect(wrapper.findComponent('.sw-customer-address-form__options').exists()).toBe(false);

        await wrapper.find('.sw-order-address-selection .sw-select__selection').trigger('click');
        await flushPromises();
        await new DOMWrapper(document.body).get('.sw-select-option--1').trigger('click');
        await flushPromises();

        expect(wrapper.emitted('change-address').at(-1)).toEqual([
            {
                orderAddressId: 'second-order-address-id',
                customerAddressId: '652e9e571cc94bd898077f256dcf629f',
                type: 'billing',
                edited: false,
            },
        ]);

        orderDetailStore.customer.defaultShippingAddressId = 'second-order-default-address-id';
        await openNewAddressModal();
        wrapper.findComponent('.sw-customer-address-form__options').vm.$emit('default-address-change', {
            name: 'shipping-address',
            id: 'customer-address-id',
            value: false,
        });

        expect(orderDetailStore.customer.defaultShippingAddressId).toBe('second-order-default-address-id');
    });
});
