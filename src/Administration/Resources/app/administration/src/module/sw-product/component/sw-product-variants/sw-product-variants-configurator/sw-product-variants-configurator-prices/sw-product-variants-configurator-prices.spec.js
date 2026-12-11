/*
 * @sw-package inventory
 */
import { mount } from '@vue/test-utils';

const currencySearch = jest.fn(() =>
    Promise.resolve([
        {
            id: 'currencyId',
            name: 'Euro',
            symbol: '€',
        },
    ]),
);

async function createWrapper(props = {}) {
    return mount(
        await wrapTestComponent('sw-product-variants-configurator-prices', {
            sync: true,
        }),
        {
            global: {
                provide: {
                    repositoryFactory: {
                        create: (entity) => {
                            if (entity === 'currency') {
                                return { search: currencySearch };
                            }

                            return {};
                        },
                    },
                },
                stubs: {
                    'sw-simple-search-field': true,
                    'sw-data-grid': {
                        props: ['columns'],
                        template:
                            '<div class="sw-data-grid-stub"><span v-for="column in columns" class="sw-data-grid-stub__column">{{ column.label }}</span></div>',
                    },
                    'sw-loader': true,
                },
            },
            props: {
                product: {
                    taxId: 'taxId',
                    configuratorSettings: [],
                },
                selectedGroups: [],
                ...props,
            },
        },
    );
}

describe('src/module/sw-product/component/sw-product-variants/sw-product-variants-configurator/sw-product-variants-configurator-prices', () => {
    beforeEach(() => {
        currencySearch.mockClear();
    });

    /**
     * Only the first 25 currencies were loaded, silently hiding the rest.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16628
     */
    it('should load all currencies for the surcharge columns', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(currencySearch).toHaveBeenCalledTimes(1);
        expect(currencySearch.mock.calls[0][0].getLimit()).toBe(500);
        expect(wrapper.vm.currenciesList).toHaveLength(1);
    });

    /**
     * The surcharge columns had no currency name when a currency had no translation in the Admin language.
     * @regression
     * @see https://github.com/shopware/shopware/issues/1519
     */
    it('should name the surcharge columns with the translated currency name', async () => {
        currencySearch.mockImplementationOnce(() =>
            Promise.resolve([
                {
                    id: 'currencyId',
                    name: null,
                    translated: { name: 'Euro' },
                    symbol: '€',
                },
            ]),
        );

        const wrapper = await createWrapper({
            product: {
                taxId: 'taxId',
                configuratorSettings: [{ option: { groupId: 'groupId', translated: { name: 'Red' } }, price: [] }],
            },
            selectedGroups: [{ id: 'groupId', translated: { name: 'Color' } }],
        });
        await flushPromises();

        await wrapper.find('.sw-product-variants-configurator-prices__groupElement').trigger('click');
        await flushPromises();

        const columnLabels = wrapper.findAll('.sw-data-grid-stub__column').map((column) => column.text());
        expect(columnLabels).toContain('Euro');
    });
});
