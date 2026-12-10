import { mount } from '@vue/test-utils';
import dictionary from 'src/module/sw-dashboard/snippet/en.json';

const hasOrderTodayMock = [{}];

async function createWrapper(privileges = [], repository = {}, stubs = {}) {
    const repositoryMock = {
        search: () => Promise.resolve([]),
        buildHeaders: () => {},
        ...repository,
    };

    Shopware.Store.get('session').setCurrentUser({});

    return mount(await wrapTestComponent('sw-dashboard-statistics', { sync: true }), {
        global: {
            stubs: {
                'sw-card-deprecated': await wrapTestComponent('sw-card-deprecated', { sync: true }),
                'sw-chart-card': await wrapTestComponent('sw-chart-card'),
                'sw-entity-listing': true,
                'sw-chart': true,
                'sw-select-field': await wrapTestComponent('sw-select-field', { sync: true }),
                'sw-select-field-deprecated': await wrapTestComponent('sw-select-field-deprecated', { sync: true }),
                'sw-block-field': await wrapTestComponent('sw-block-field'),
                'sw-base-field': await wrapTestComponent('sw-base-field'),
                'sw-skeleton': true,
                'sw-help-text': true,
                'sw-ignore-class': true,
                'sw-extension-component-section': true,
                'sw-icon': true,
                'sw-field-error': true,
                'router-link': true,
                'sw-label': true,
                'sw-context-menu-item': true,
                'sw-loader': true,
                'sw-ai-copilot-badge': true,
                'sw-context-button': true,
                'sw-inheritance-switch': true,
                'sw-time-ago': true,
                ...stubs,
            },
            mocks: {
                $t: (...args) => JSON.stringify([...args]),
                $i18n: {
                    locale: 'en-GB',
                    messages: {
                        'en-GB': dictionary,
                    },
                },
            },
            provide: {
                repositoryFactory: {
                    create: () => repositoryMock,
                },
                stateStyleDataProviderService: {},
                acl: {
                    can: (identifier) => {
                        if (!identifier) {
                            return true;
                        }

                        return privileges.includes(identifier);
                    },
                },
            },
        },
    });
}

/**
 * @sw-package after-sales
 */
describe('module/sw-dashboard/component/sw-dashboard-statistics', () => {
    let wrapper;

    beforeAll(() => {
        Shopware.Context.app.systemCurrencyISOCode = 'EUR';

        Shopware.Application.addInitializer('httpClient', () => {
            return {
                get: () =>
                    Promise.resolve({
                        data: {
                            statistic: [],
                        },
                    }),
            };
        });
        jest.useFakeTimers('modern');
    });

    afterAll(() => {
        jest.useRealTimers();
    });

    it('should sort the customer column by the company after the person name', async () => {
        const listing = {
            props: ['columns'],
            template: '<div></div>',
        };
        const wrapper = await createWrapper(['order.viewer'], {}, { 'sw-entity-listing': listing });
        await flushPromises();
        await wrapper.setData({ todayOrderData: hasOrderTodayMock });

        const columns = wrapper.findComponent(listing).props('columns');
        expect(columns.find((column) => column.property === 'orderCustomer.firstName').dataIndex).toBe(
            'orderCustomer.lastName,orderCustomer.firstName,orderCustomer.company',
        );
    });

    it('should not show the stats', async () => {
        wrapper = await createWrapper();

        const orderToday = wrapper.find('.sw-dashboard-statistics__intro-stats-today');
        const statisticsCount = wrapper.find('.sw-dashboard-statistics__statistics-count');
        const statisticsSum = wrapper.find('.sw-dashboard-statistics__statistics-sum');

        expect(orderToday.exists()).toBeFalsy();
        expect(statisticsCount.exists()).toBeFalsy();
        expect(statisticsSum.exists()).toBeFalsy();
    });

    it('should show the stats', async () => {
        wrapper = await createWrapper(['order.viewer']);
        await flushPromises();

        const orderToday = wrapper.find('.sw-dashboard-statistics__intro-stats-today');
        const statisticsCount = wrapper.find('.sw-dashboard-statistics__statistics-count');
        const statisticsSum = wrapper.find('.sw-dashboard-statistics__statistics-sum');

        expect(orderToday.exists()).toBeFalsy();
        expect(statisticsCount.exists()).toBeTruthy();
        expect(statisticsSum.exists()).toBeTruthy();
    });

    it('should show chart cards while stats are loading', async () => {
        wrapper = await createWrapper(['order.viewer']);

        const orderToday = wrapper.find('.sw-dashboard-statistics__intro-stats-today');
        const statisticsCount = wrapper.find('.sw-dashboard-statistics__statistics-count');
        const statisticsSum = wrapper.find('.sw-dashboard-statistics__statistics-sum');

        expect(orderToday.exists()).toBe(false);
        expect(statisticsCount.exists()).toBe(true);
        expect(statisticsSum.exists()).toBe(true);
    });

    it('should show the todays stats', async () => {
        const orderSearchResult = {
            search: () =>
                Promise.resolve([
                    {
                        id: '1a2b3c',
                        orderNumber: '12345',
                        amountTotal: 123.45,
                        stateMachineState: {
                            name: 'open',
                        },
                    },
                    {
                        id: '1b2a3c',
                        orderNumber: '23456',
                        amountTotal: 19.45,
                        stateMachineState: {
                            name: 'closed',
                        },
                    },
                ]),
        };

        orderSearchResult.criteris = { page: 1 };
        wrapper = await createWrapper(['order.viewer'], orderSearchResult);
        await flushPromises();

        const orderToday = wrapper.find('.sw-dashboard-statistics__intro-stats-today');

        expect(orderToday.exists()).toBeTruthy();
    });

    it('should call fetchTodayData and add stateMachineState association', async () => {
        const orderSearchResult = {
            search: jest.fn().mockResolvedValue([]),
        };

        wrapper = await createWrapper(['order.viewer'], orderSearchResult);
        await wrapper.vm.fetchTodayData();

        expect(orderSearchResult.search.mock.lastCall[0].associations[1].association).toBe('stateMachineState');
    });

    /**
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('should leave test orders out of the orders of today', async () => {
        const orderRepository = {
            search: jest.fn().mockResolvedValue([]),
        };

        wrapper = await createWrapper(['order.viewer'], orderRepository);
        await flushPromises();

        expect(orderRepository.search).toHaveBeenCalledTimes(1);
        expect(orderRepository.search.mock.calls[0][0].parse().filter).toContainEqual({
            type: 'equals',
            field: 'isTest',
            value: false,
        });
    });

    it('should not exceed decimal places of two', async () => {
        wrapper = await createWrapper(['order.viewer']);
        await flushPromises();

        await wrapper.setData({
            todayOrderData: hasOrderTodayMock,
            historyOrderDataCount: {
                buckets: [
                    {
                        key: wrapper.vm.today.toISOString(),
                        count: 1,
                        totalAmount: {
                            sum: 43383.13234554,
                        },
                    },
                ],
            },
        });

        const todaysTotalSum = wrapper
            .find('.sw-dashboard-statistics__intro-stats-today-single-stat:nth-of-type(2) span:nth-of-type(2)')
            .text();
        expect(todaysTotalSum).toBe('€43,383.13');
    });

    it('should allow the possibility to extend the date ranges', async () => {
        Shopware.Component.override('sw-dashboard-statistics', {
            computed: {
                rangesValueMap() {
                    return [
                        ...this.$super('rangesValueMap'),
                        {
                            label: '72Hours',
                            range: 72,
                            interval: 'hour',
                        },
                        {
                            label: '90Days',
                            range: 90,
                            interval: 'day',
                        },
                    ];
                },
            },
        });

        wrapper = await createWrapper(['order.viewer']);
        await flushPromises();

        const dateRanges = wrapper.getComponent({ name: 'mt-select' }).props('options');

        expect(dateRanges.at(dateRanges.length - 2)).toEqual({
            value: '72Hours',
            label: '["sw-dashboard.monthStats.dateRanges.72Hours"]',
        });
        expect(dateRanges.at(dateRanges.length - 1)).toEqual({
            value: '90Days',
            label: '["sw-dashboard.monthStats.dateRanges.90Days"]',
        });
    });
});
