/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import 'src/app/component/form/sw-purchase-price-field';

const dollarPrice = {
    currencyId: 'a435755c6c4f4fb4b81ec32b4c07e06e',
    net: 250,
    gross: 123,
    linked: false,
};
const euroPrice = {
    currencyId: 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
    net: 152.33644859813083,
    gross: 163,
    linked: true,
};

const taxRate = {
    name: '7%',
    taxRate: 7,
    id: 'd9eac12a83984df59a618a5be1342009',
};

const currency = {
    id: 'a435755c6c4f4fb4b81ec32b4c07e06e',
    name: 'US-Dollar',
    isoCode: 'USD',
    decimalPrecision: 2,
    factor: 1.17085,
    shortName: 'USD',
    symbol: '$',
};

const defaultPrice = {
    currencyId: 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
    gross: 163,
    net: 152.33644859813083,
    linked: true,
};

const setup = async (propOverride) => {
    const props = {
        price: [structuredClone(dollarPrice), structuredClone(euroPrice)],
        taxRate,
        currency,
        defaultPrice,
        enableInheritance: false,
        ...propOverride,
    };

    return mount(await wrapTestComponent('sw-purchase-price-field', { sync: true }), {
        global: {
            stubs: {
                'sw-price-field': {
                    props: {
                        value: Array,
                        allowEmpty: Boolean,
                    },
                    template: '<div class="sw-price-field-stub" />',
                },
                'sw-field': true,
            },
        },
        props,
    });
};

describe('components/form/sw-purchase-price-field', () => {
    const changed = { ...dollarPrice, gross: 60, net: 50 };
    const cleared = { ...dollarPrice, gross: null, net: null };

    it('should pass the price of the selected currency and allow it to be empty', async () => {
        const priceField = (await setup()).findComponent('.sw-purchase-price-field');

        expect(priceField.props('value')).toEqual([dollarPrice]);
        expect(priceField.props('allowEmpty')).toBe(true);
    });

    it.each([
        { name: 'update a price', price: [dollarPrice, euroPrice], change: changed, expected: [changed, euroPrice] },
        { name: 'add a price', price: [euroPrice], change: changed, expected: [euroPrice, changed] },
        { name: 'remove a cleared price', price: [dollarPrice, euroPrice], change: cleared, expected: [euroPrice] },
        { name: 'emit null without prices', price: [dollarPrice], change: cleared, expected: null },
    ])('should $name', async ({ price, change, expected }) => {
        const passedPrice = structuredClone(price);
        const wrapper = await setup({ price: passedPrice });

        wrapper.findComponent('.sw-purchase-price-field').vm.$emit('change', change);

        expect(wrapper.emitted('update:value')[0]).toEqual([expected]);
        expect(passedPrice).toEqual(price);
    });
});
