/**
 * @sw-package inventory
 */

import { nextTick } from 'vue';
import { createWrapper, registerCmsPageStoreStub, setupProductDetailPage } from './setup';

describe('module/sw-product/page/sw-product-detail', () => {
    let wrapper;

    beforeAll(() => {
        registerCmsPageStoreStub();
    });

    beforeEach(async () => {
        wrapper = await setupProductDetailPage();
    });

    afterEach(() => {
        if (wrapper) {
            wrapper.unmount();
        }
    });

    it('should set purchasePrices to default value when given purchasePrices are empty', async () => {
        await flushPromises();
        wrapper.unmount();
        wrapper = await createWrapper(() =>
            Promise.resolve([
                {
                    id: '123',
                    name: 'EUR',
                },
            ]),
        );

        await flushPromises();
        await nextTick();

        expect(wrapper.vm.product.purchasePrices).toStrictEqual([
            {
                currencyId: undefined,
                gross: 0,
                net: 0,
                linked: true,
            },
        ]);
    });

    it('should validate and clear listPrices/regulationPrices on save', async () => {
        wrapper.vm.getCmsPageOverrides = jest.fn(() => {
            return null;
        });
        wrapper.vm.product.isNew = jest.fn(() => {
            return false;
        });
        wrapper.vm.product.prices = [];
        wrapper.vm.product.price = [
            {
                currencyId: undefined,
                linked: true,
                gross: 100,
                net: 84.034,
                listPrice: {
                    currencyId: undefined,
                    linked: true,
                    gross: 0,
                    net: 0,
                },
                regulationPrice: {
                    currencyId: undefined,
                    linked: true,
                    gross: 0,
                    net: 0,
                },
            },
        ];

        wrapper.vm.onSave();

        expect(wrapper.vm.product.price).toStrictEqual([
            {
                currencyId: undefined,
                gross: 100,
                net: 84.034,
                linked: true,
                listPrice: null,
                regulationPrice: null,
            },
        ]);
        await flushPromises();
    });

    /**
     * Variants with no purchase price could not be saved after breaking inheritance.
     * @regression
     * @see https://github.com/shopware/shopware/issues/11737
     */
    describe('missing purchase price', () => {
        /** @regression */
        it('should handle the purchase price if its not set', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(wrapper.vm.product.id).toBe('test');
            expect(wrapper.vm.product.purchasePrices).toEqual([{ currencyId: undefined, net: 0, linked: true, gross: 0 }]);
            expect(wrapper.vm.product._origin.purchasePrices).toEqual(wrapper.vm.product.purchasePrices);
        });

        /** @regression */
        it('should handle the purchase price if its null', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                        purchasePrices: null,
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(wrapper.vm.product.id).toBe('test');
            expect(wrapper.vm.product.purchasePrices).toEqual([{ currencyId: undefined, net: 0, linked: true, gross: 0 }]);
        });

        /** @regression */
        it('should handle the purchase price if its undefined', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                        purchasePrices: undefined,
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(wrapper.vm.product.id).toBe('test');
            expect(wrapper.vm.product.purchasePrices).toEqual([{ currencyId: undefined, net: 0, linked: true, gross: 0 }]);
        });
    });

    /**
     * A generated default purchase price triggered a false unsaved changes warning.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18959
     */
    it('should synchronize the default purchase price with the parent product origin', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            (id) => {
                if (id === 'parent-id') {
                    return Promise.resolve({
                        id: 'parent-id',
                        purchasePrices: undefined,
                    });
                }

                return Promise.resolve({
                    id: 'test',
                    parentId: 'parent-id',
                    price: [{ currencyId: undefined, net: 84, gross: 100, linked: true }],
                    purchasePrices: [{ currencyId: undefined, net: 42, gross: 50, linked: true }],
                });
            },
        );

        await wrapper.setProps({
            productId: '1234',
        });

        await wrapper.vm.loadProduct();
        await flushPromises();

        expect(wrapper.vm.parentProduct.purchasePrices).toEqual([{ currencyId: undefined, gross: 0, net: 0, linked: true }]);
        expect(wrapper.vm.parentProduct._origin.purchasePrices).toEqual(wrapper.vm.parentProduct.purchasePrices);
    });

    /**
     * Saving a variant overwrote its inherited purchase price with 0.
     * @regression
     * @see https://github.com/shopware/shopware/issues/15358
     */
    describe('inherited purchase price of variants', () => {
        /** @regression */
        it('should not overwrite purchase price for variant products with parentId when null', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                        parentId: 'parent-id',
                        price: null,
                        purchasePrices: null,
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(wrapper.vm.product.id).toBe('test');
            expect(wrapper.vm.product.purchasePrices).toBeNull();
        });

        /** @regression */
        it('should not overwrite purchase price for variant products with parentId when undefined', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                        parentId: 'parent-id',
                        price: null,
                        purchasePrices: undefined,
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(wrapper.vm.product.id).toBe('test');
            expect(wrapper.vm.product.purchasePrices).toBeNull();
        });
    });

    it('should keep existing purchase price for variant products with their own values', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () =>
                Promise.resolve({
                    id: 'test',
                    parentId: 'parent-id',
                    price: [
                        {
                            currencyId: undefined,
                            net: 10,
                            gross: 12,
                            linked: true,
                        },
                    ],
                    purchasePrices: [
                        {
                            currencyId: undefined,
                            net: 5,
                            gross: 6,
                            linked: true,
                        },
                    ],
                }),
        );

        await wrapper.setProps({
            productId: '1234',
        });

        await wrapper.vm.loadProduct();
        await flushPromises();

        expect(wrapper.vm.product.id).toBe('test');
        expect(wrapper.vm.product.purchasePrices).toEqual([{ currencyId: undefined, net: 5, linked: true, gross: 6 }]);
    });

    it('should sync purchasePrices to null when price is inherited but purchasePrices is not', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () =>
                Promise.resolve({
                    id: 'test',
                    parentId: 'parent-id',
                    price: null,
                    purchasePrices: [
                        {
                            currencyId: undefined,
                            net: 5,
                            gross: 6,
                            linked: true,
                        },
                    ],
                }),
        );

        await wrapper.setProps({
            productId: '1234',
        });

        await wrapper.vm.loadProduct();
        await flushPromises();

        expect(wrapper.vm.product.id).toBe('test');
        expect(wrapper.vm.product.purchasePrices).toBeNull();
    });

    /**
     * Variants with own prices kept inherited purchase prices, leaving them uneditable and unsavable.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14218
     */
    it('should sync purchasePrices from parent when price is not inherited but purchasePrices is', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            (id) => {
                if (id === 'parent-id') {
                    return Promise.resolve({
                        id: 'parent-id',
                        price: [{ currencyId: undefined, net: 84, gross: 100, linked: true }],
                        purchasePrices: [{ currencyId: undefined, net: 42, gross: 50, linked: true }],
                    });
                }

                return Promise.resolve({
                    id: 'variant-id',
                    parentId: 'parent-id',
                    price: [{ currencyId: undefined, net: 84, gross: 100, linked: true }],
                    purchasePrices: null,
                });
            },
        );

        await wrapper.setProps({
            productId: '1234',
        });

        await wrapper.vm.loadProduct();
        await flushPromises();

        expect(wrapper.vm.product.purchasePrices).toEqual([{ currencyId: undefined, gross: 50, net: 42, linked: true }]);
    });

    it('should ignore purchase price if its set', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () =>
                Promise.resolve({
                    id: 'test',
                    purchasePrices: [
                        {
                            currencyId: undefined,
                            net: 10,
                            gross: 19,
                            linked: false,
                        },
                    ],
                }),
        );

        await wrapper.setProps({
            productId: '1234',
        });

        await wrapper.vm.loadProduct();
        await flushPromises();

        expect(wrapper.vm.product.id).toBe('test');
        expect(wrapper.vm.product.purchasePrices).toEqual([{ currencyId: undefined, net: 10, linked: false, gross: 19 }]);
    });
});
