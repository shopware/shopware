/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';

const mockProducts = [
    {
        id: 1,
        name: 'Product 1',
        price: [{ currencyId: 'uuid1337', gross: 444 }],
        manufacturer: { name: 'Test' },
    },
    {
        id: 2,
        name: 'Product 2',
        price: [{ currencyId: 'uuid1337', gross: 25 }],
        manufacturer: { name: 'Test' },
    },
    {
        id: 3,
        name: 'Product 3',
        price: [{ currencyId: 'uuid1337', gross: 36 }],
        manufacturer: { name: 'Test' },
    },
    {
        id: 4,
        name: 'Product 4',
        price: [{ currencyId: 'uuid1337', gross: 1258 }],
        manufacturer: { name: 'Test' },
    },
];

const mockCurrency = {
    id: 'uuid1337',
    name: 'Euro',
    isoCode: 'EUR',
    isSystemCurrency: true,
    symbol: '€',
};

const createWrapper = async () => {
    return mount(
        await wrapTestComponent('sw-product-stream-grid-preview', {
            sync: true,
        }),
        {
            global: {
                stubs: {
                    'sw-simple-search-field': await wrapTestComponent('sw-simple-search-field'),
                    'sw-field': true,
                    'sw-text-field': await wrapTestComponent('sw-text-field'),
                    'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                    'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
                    'sw-block-field': await wrapTestComponent('sw-block-field'),
                    'sw-data-grid': await wrapTestComponent('sw-data-grid'),
                    'sw-data-grid-skeleton': true,
                    'sw-pagination': true,
                    'sw-data-grid-column-boolean': true,
                    'router-link': true,
                    'sw-product-variant-info': true,
                    'sw-checkbox-field': await wrapTestComponent('sw-checkbox-field'),
                    'sw-checkbox-field-deprecated': await wrapTestComponent('sw-checkbox-field-deprecated', { sync: true }),
                    'sw-field-error': true,
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-field-copyable': true,
                    'sw-context-menu-item': true,
                    'sw-context-button': true,
                    'sw-data-grid-settings': true,
                    'sw-data-grid-inline-edit': true,
                    'sw-inheritance-switch': true,
                    'sw-ai-copilot-badge': true,
                    'sw-help-text': true,
                    'sw-provide': true,
                },
                mocks: {
                    $route: { meta: { $module: { icon: 'default' } } },
                },
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            get: () => Promise.resolve(mockCurrency),
                            search: () => Promise.resolve(mockProducts),
                            searchIds: () =>
                                Promise.resolve({
                                    total: 1,
                                    data: ['b3faca3079184aca8113494690736d76'],
                                }),
                        }),
                    },
                    validationService: {},
                    productStreamPreviewService: {
                        preview: () =>
                            Promise.resolve({
                                elements: mockProducts,
                                total: 4,
                                page: 1,
                                limit: 10,
                            }),
                    },
                },
                attachTo: document.body,
            },
            props: {
                filters: null,
            },
        },
    );
};

describe('components/entity/sw-product-stream-grid-preview.spec', () => {
    let wrapper;
    const mockFilter = [{ type: 'equals', field: 'parentId', value: null }];

    beforeEach(async () => {
        jest.restoreAllMocks();
        wrapper = await createWrapper();
    });

    it('should render empty state when no filter is set', async () => {
        expect(wrapper.find('.mt-empty-state').exists()).toBeTruthy();
    });

    it('should load products with correct criteria when filters are being set', async () => {
        const spyPreviewProduct = jest.spyOn(wrapper.vm.productStreamPreviewService, 'preview');

        await wrapper.setProps({
            filters: mockFilter,
        });

        await flushPromises();

        expect(spyPreviewProduct).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.systemCurrency).toStrictEqual(mockCurrency);
        expect(wrapper.vm.filters).toStrictEqual(mockFilter);
        // grouping is no longer injected into the criteria body; it is driven by the displayAsGroup query param
        expect(wrapper.vm.criteria.filters).toEqual(wrapper.vm.filters);
        expect(wrapper.vm.criteria.associations[0].association).toBe('manufacturer');

        // displayAsGroup defaults to true and is forwarded to the preview service, products are listed for every sales channel
        expect(spyPreviewProduct).toHaveBeenCalledWith(
            expect.anything(),
            expect.anything(),
            expect.anything(),
            expect.anything(),
            true,
            true,
        );
    });

    it('should forward displayAsGroup=false to the preview service', async () => {
        const spyPreviewProduct = jest.spyOn(wrapper.vm.productStreamPreviewService, 'preview');

        await wrapper.setProps({
            filters: mockFilter,
            displayAsGroup: false,
        });

        await flushPromises();

        expect(spyPreviewProduct).toHaveBeenCalledWith(
            expect.anything(),
            expect.anything(),
            expect.anything(),
            expect.anything(),
            false,
            true,
        );
    });

    it('should render data grid when products were loaded', async () => {
        await wrapper.setProps({
            filters: mockFilter,
        });

        await flushPromises();

        expect(wrapper.find('.sw-empty-state').exists()).toBeFalsy();
        expect(wrapper.find('.sw-data-grid').exists()).toBeTruthy();
    });

    it('should render correct default columns for data grid', async () => {
        await wrapper.setProps({
            filters: mockFilter,
        });

        await flushPromises();

        const columns = wrapper.findAll('.sw-data-grid__cell--header');
        const colName = columns.at(0);
        const colManufacturer = columns.at(1);
        const colActive = columns.at(2);
        const colPrice = columns.at(3);
        const colStock = columns.at(4);

        // Ensure overall column amount
        expect(columns).toHaveLength(5);

        // Verify each column has correct label
        expect(colName.find('.sw-data-grid__cell-content').text()).toBe('sw-product-stream.filter.values.product');
        expect(colManufacturer.find('.sw-data-grid__cell-content').text()).toBe(
            'sw-product-stream.filter.values.manufacturer',
        );
        expect(colActive.find('.sw-data-grid__cell-content').text()).toBe('sw-product-stream.filter.values.active');
        expect(colPrice.find('.sw-data-grid__cell-content').text()).toBe('sw-product-stream.filter.values.price');
        expect(colStock.find('.sw-data-grid__cell-content').text()).toBe('sw-product-stream.filter.values.stock');
    });

    it('should render correct columns when using columns prop', async () => {
        await wrapper.setProps({
            filters: mockFilter,
            columns: [
                {
                    property: 'name',
                    label: 'Name',
                },
                {
                    property: 'manufacturer',
                    label: 'Manufacturer',
                },
            ],
        });

        await flushPromises();

        const columns = wrapper.findAll('.sw-data-grid__cell--header');
        const colName = columns.at(0);
        const colManufacturer = columns.at(1);

        // Ensure overall column amount
        expect(columns).toHaveLength(2);

        // Verify each column has correct label
        expect(colName.find('.sw-data-grid__cell-content').text()).toBe('Name');
        expect(colManufacturer.find('.sw-data-grid__cell-content').text()).toBe('Manufacturer');
    });

    it('should render a data grid row for each product', async () => {
        await wrapper.setProps({
            filters: mockFilter,
        });

        await flushPromises();

        expect(wrapper.findAll('.sw-data-grid__body .sw-data-grid__row')).toHaveLength(4);
    });

    it('should send request with term when updating searchTerm', async () => {
        Shopware.Utils.debounce = jest.fn((fn) => fn);
        wrapper = await createWrapper();

        await wrapper.setProps({
            filters: mockFilter,
        });

        await flushPromises();

        const searchField = wrapper.find('.sw-product-stream-grid-preview__search-field input');
        await searchField.setValue('Desired product');

        expect(wrapper.vm.criteria.term).toBe('Desired product');

        Shopware.Utils.debounce.mockReset();
    });

    it('should emit event when selection change with correct data', async () => {
        await wrapper.setProps({
            filters: mockFilter,
            showSelection: true,
        });

        await flushPromises();

        const inputEl = wrapper.find('.sw-data-grid__row--0 .mt-field--checkbox__container input');
        await inputEl.setChecked();

        expect(wrapper.emitted('selection-change')).toBeTruthy();
        expect(wrapper.emitted('selection-change')[0]).toEqual([
            {
                1: {
                    id: 1,
                    name: 'Product 1',
                    price: [{ currencyId: 'uuid1337', gross: 444 }],
                    manufacturer: { name: 'Test' },
                },
            },
        ]);
    });
});
