import { mount } from '@vue/test-utils';
import ShopwareError from 'src/core/data/ShopwareError';
import Entity from 'src/core/data/entity.data';

/**
 * @sw-package checkout
 */

const responses = global.repositoryFactoryMock.responses;

responses.addResponse({
    method: 'Post',
    url: '/search/order',
    status: 200,
    response: {
        data: [
            {
                id: '1',
            },
        ],
    },
});

responses.addResponse({
    method: 'Post',
    url: '/search/language',
    status: 200,
    response: {
        data: [
            {
                id: '1',
            },
        ],
    },
});

async function createWrapper(
    searchIds = () =>
        Promise.resolve({
            total: 2,
            data: ['order-id'],
        }),
) {
    return mount(await wrapTestComponent('sw-customer-base-info', { sync: true }), {
        global: {
            stubs: {
                'sw-container': await wrapTestComponent('sw-container', {
                    sync: true,
                }),
                'sw-description-list': await wrapTestComponent('sw-description-list', { sync: true }),
                'mt-loader': true,
                'sw-entity-single-select': true,
                'sw-checkbox-field': true,
                'sw-help-text': true,
                'sw-datepicker': true,
                'sw-text-field': true,
                'sw-time-ago': await wrapTestComponent('sw-time-ago', { sync: true }),
            },
            provide: {
                repositoryFactory: {
                    create: () => ({
                        searchIds,
                        get: () => Promise.resolve(),
                    }),
                },
            },
        },
        props: {
            customer: {
                birthday: '1992-12-22T00:00:00.000+00:00',
                lastLogin: '2021-10-14T11:23:44.195+00:00',
                doubleOptInRegistration: false,
                doubleOptInConfirmDate: null,
                group: {
                    translated: {
                        name: 'Group test',
                    },
                },
                orderTotalAmount: 29.68,
            },
            customerEditMode: false,
            isLoading: false,
        },
    });
}

describe('module/sw-customer/page/sw-customer-base-info', () => {
    let wrapper;

    beforeEach(async () => {
        Shopware.Context.app.systemCurrencyISOCode = 'GBP';
        wrapper = await createWrapper();
    });

    afterEach(() => {
        Shopware.Store.get('error').resetApiErrors();
    });

    it('should display the birthday', async () => {
        expect(wrapper.find('.sw-customer-base__label-birthday').text()).toBe('22/12/1992');
    });

    it('should display the empty birthday snippet placeholder', async () => {
        await wrapper.setProps({
            customer: {
                ...wrapper.props().customer,
                birthday: null,
            },
        });
        await flushPromises();

        expect(wrapper.find('.sw-customer-base__label-birthday').text()).toBe('sw-customer.baseInfo.emptyTextBirthday');
    });

    it('should display the last login date', async () => {
        expect(wrapper.find('.sw-customer-base__label-last-login').text()).toBe('14/10/2021, 11:23');
    });

    it('should display the last login snippet placeholder', async () => {
        await wrapper.setProps({
            customer: {
                ...wrapper.props().customer,
                lastLogin: null,
            },
        });
        await flushPromises();

        expect(wrapper.find('.sw-customer-base__label-last-login').text()).toBe('sw-customer.baseInfo.emptyTextLogin');
    });

    it('should display turnover of user', async () => {
        expect(wrapper.find('.sw-customer-base__label-turnover').text()).toBe('£29.68');
    });

    it('should display the order count from the total of the id search', async () => {
        const orders = wrapper
            .findAll('.sw-description-list')
            .find((list) => list.find('dt').text() === 'sw-customer.baseInfo.labelOrders');

        expect(orders.find('dd').text()).toBe('2');
    });

    /**
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('should leave test orders out of the order count', async () => {
        const searchIds = jest.fn().mockResolvedValue({ total: 1, data: ['order-id'] });

        wrapper = await createWrapper(searchIds);

        expect(searchIds).toHaveBeenCalledTimes(1);
        expect(searchIds.mock.calls[0][0].parse().filter).toContainEqual({
            type: 'equals',
            field: 'isTest',
            value: false,
        });
    });

    it('should hide some information when displayed in edit mode', async () => {
        await wrapper.setProps({
            customer: {
                ...wrapper.props().customer,
                accountType: 'business',
                company: 'Shopware',
                vatIds: ['12345'],
                customerNumber: '123456789',
            },
            customerEditMode: true,
        });

        await flushPromises();

        const leftColumn = wrapper.findAll('.sw-customer-base-info-columns')[0];

        expect(
            leftColumn
                .findAll('.sw-description-list')
                .filter((w) =>
                    [
                        'sw-customer.baseInfo.labelCompany',
                        'sw-customer.baseInfo.labelVatId',
                        'sw-customer.baseInfo.labelConfirmed',
                    ].includes(w.find('dt').text()),
                ),
        ).toEqual([]);

        const rightColumn = wrapper.findAll('.sw-customer-base-info-columns')[1];

        expect(
            rightColumn
                .findAll('.sw-description-list')
                .filter((w) =>
                    ['sw-customer.baseInfo.labelCompany', 'sw-customer.baseInfo.labelVatId'].includes(w.find('dt').text()),
                ),
        ).toEqual([]);
    });

    it('should display customer information in no edit mode', async () => {
        await wrapper.setProps({
            customer: {
                ...wrapper.props().customer,
                accountType: 'business',
                company: 'Shopware',
                vatIds: ['12345'],
                customerNumber: '123456789',
            },
        });

        await flushPromises();

        const leftColumn = wrapper.findAll('.sw-customer-base-info-columns')[0];

        // Company
        expect(leftColumn.findAll('.sw-description-list')[0].find('dt').text()).toBe('sw-customer.baseInfo.labelCompany');
        expect(leftColumn.findAll('.sw-description-list')[0].find('dd').text()).toBe('Shopware');

        // VAT
        expect(leftColumn.findAll('.sw-description-list')[1].find('dt').text()).toBe('sw-customer.baseInfo.labelVatId');
        expect(leftColumn.findAll('.sw-description-list')[1].find('dd').text()).toBe('12345');

        // Customer group
        expect(leftColumn.findAll('.sw-description-list')[2].find('dt').text()).toBe(
            'sw-customer.baseInfo.labelCustomerGroup',
        );
        expect(leftColumn.findAll('.sw-description-list')[2].find('dd').text()).toBe('Group test');

        // Affiliate code
        expect(leftColumn.findAll('.sw-description-list')[5].find('dt').text()).toBe(
            'sw-customer.baseInfo.labelAffiliateCode',
        );
        expect(leftColumn.findAll('.sw-description-list')[5].find('dd').text()).toBe('-');

        // Campaign code
        expect(leftColumn.findAll('.sw-description-list')[6].find('dt').text()).toBe(
            'sw-customer.baseInfo.labelCampaignCode',
        );
        expect(leftColumn.findAll('.sw-description-list')[6].find('dd').text()).toBe('-');

        // Email confirmation shouldn't be displayed
        expect(leftColumn.findAll('.sw-description-list').map((w) => w.find('dt').text())).not.toContain(
            'sw-customer.baseInfo.labelConfirmed',
        );
        expect(leftColumn.findAll('.sw-description-list').map((w) => w.find('dd').text())).not.toContain(
            'sw-customer.baseInfo.contentConfirmed',
        );

        const rightColumn = wrapper.findAll('.sw-customer-base-info-columns')[1];

        // Customer number
        expect(rightColumn.findAll('.sw-description-list')[0].find('dt').text()).toBe(
            'sw-customer.baseInfo.labelCustomerNumber',
        );
        expect(rightColumn.findAll('.sw-description-list')[0].find('dd').text()).toBe('123456789');
    });

    it('should display email confirmation status in no edit mode', async () => {
        await wrapper.setProps({
            customer: {
                ...wrapper.props().customer,
                doubleOptInRegistration: true,
                doubleOptInConfirmDate: null,
            },
        });

        await flushPromises();

        const leftColumn = wrapper.findAll('.sw-customer-base-info-columns')[0];

        // Email confirmation status
        expect(leftColumn.findAll('.sw-description-list')[2].find('dt').text()).toBe('sw-customer.baseInfo.labelConfirmed');
        expect(leftColumn.findAll('.sw-description-list')[2].find('dd').text()).toBe(
            'sw-customer.baseInfo.contentConfirmed',
        );
    });

    it('should hide affiliate and campaign code value in edit mode', async () => {
        await wrapper.setProps({
            customerEditMode: true,
        });

        await flushPromises();

        const leftColumn = wrapper.findAll('.sw-customer-base-info-columns')[0];
        // Affiliate code
        expect(leftColumn.findAll('.sw-description-list')[3].find('dt').text()).toBe(
            'sw-customer.baseInfo.labelAffiliateCode',
        );
        expect(leftColumn.findAll('.sw-description-list')[3].find('dd').text()).not.toBe('-');

        // Campaign code
        expect(leftColumn.findAll('.sw-description-list')[4].find('dt').text()).toBe(
            'sw-customer.baseInfo.labelCampaignCode',
        );
        expect(leftColumn.findAll('.sw-description-list')[4].find('dd').text()).not.toBe('-');
    });

    it('should edit the customer number in edit mode', async () => {
        await wrapper.setProps({
            customer: {
                ...wrapper.props().customer,
                customerNumber: '123456789',
            },
            customerEditMode: true,
        });

        await flushPromises();

        expect(wrapper.find('.sw-customer-base__label-customer-number').exists()).toBe(false);

        const customerNumberField = wrapper.find('input[name="sw-field--customer-customerNumber"]');
        expect(customerNumberField.element.value).toBe('123456789');

        await customerNumberField.setValue('10001');

        expect(wrapper.props().customer.customerNumber).toBe('10001');
    });

    it('should show the customer number error in edit mode', async () => {
        Shopware.Store.get('error').addApiError({
            expression: 'customer.customerId.customerNumber',
            error: new ShopwareError({
                code: 'c1051bb4-d103-4f74-8988-acbcafc7fdc3',
                detail: 'This value should not be blank.',
            }),
        });

        await wrapper.setProps({
            customer: new Entity('customerId', 'customer', {
                ...wrapper.props().customer,
                customerNumber: '',
            }),
            customerEditMode: true,
        });

        await flushPromises();

        const customerNumberField = wrapper
            .find('input[name="sw-field--customer-customerNumber"]')
            .element.closest('.mt-field');
        expect(customerNumberField.querySelector('.mt-field__error').textContent.trim()).toBe(
            'This value should not be blank.',
        );
    });
});
