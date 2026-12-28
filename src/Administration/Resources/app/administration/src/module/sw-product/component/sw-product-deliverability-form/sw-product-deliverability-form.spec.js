/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';
import { deprecations } from 'test/_helper_/deprecations';
import { nextTick } from 'vue';

describe('module/sw-product/component/sw-product-deliverability-form', () => {
    async function createWrapper(productEntityOverride, parentProductOverride) {
        const productEntity = {
            metaTitle: 'Product1',
            id: 'productId1',
            ...productEntityOverride,
        };

        const parentProduct = {
            id: 'productId',
            ...parentProductOverride,
        };

        const store = Shopware.Store.get('swProductDetail');
        store.product = productEntity;
        store.parentProduct = parentProduct;

        if (!Shopware.Feature.isActive('v6.8.0.0')) {
            store.creationStates = 'is-physical';
        }
        store.creationType = 'physical';

        return mount(
            await wrapTestComponent('sw-product-deliverability-form', {
                sync: true,
            }),
            {
                global: {
                    mocks: {
                        $route: {
                            name: 'sw.product.detail.base',
                            params: {
                                id: 1,
                            },
                        },
                    },
                    stubs: {
                        'sw-container': {
                            template: '<div><slot></slot></div>',
                        },
                        'sw-inherit-wrapper': await wrapTestComponent('sw-inherit-wrapper'),
                        'sw-entity-single-select': true,
                        'sw-inheritance-switch': true,
                        'sw-help-text': true,
                    },
                },
            },
        );
    }

    let wrapper;

    it('should show Deliverability item fields', async () => {
        wrapper = await createWrapper();
        await flushPromises();

        const deliveryFieldsClassName = [
            '.product-deliverability-form__delivery-time',
            '.sw-product-deliverability__restock-field',
            '.sw-product-deliverability__shipping-free',
            '.sw-product-deliverability__min-purchase',
            '.sw-product-deliverability__purchase-step',
            '.sw-product-deliverability__max-purchase',
        ];

        deliveryFieldsClassName.forEach((item) => {
            expect(wrapper.find(item).exists()).toBe(true);
        });
    });

    /**
     * The advanced mode switch is gone, so a stored advanced mode setting that is off must not hide anything.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     * @deprecated tag:v6.8.0 - Test will be removed together with the `advancedModeSetting` store state.
     */
    it.deprecated('v6.8.0.0')(
        'shows Deliverability item fields although the stored advanced mode setting is off',
        async () => {
            wrapper = await createWrapper();
            await flushPromises();

            Shopware.Store.get('swProductDetail').advancedModeSetting = {
                value: { advancedMode: { enabled: false } },
            };
            await nextTick();

            [
                '.product-deliverability-form__delivery-time',
                '.sw-product-deliverability__restock-field',
                '.sw-product-deliverability__shipping-free',
                '.sw-product-deliverability__min-purchase',
                '.sw-product-deliverability__purchase-step',
                '.sw-product-deliverability__max-purchase',
            ].forEach((item) => {
                expect(wrapper.find(item).exists()).toBe(true);
            });
        },
    );

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
     */
    it.deprecated('v6.8.0.0')('reports `showModeSetting` as deprecated', async () => {
        wrapper = await createWrapper();
        await flushPromises();

        // eslint-disable-next-line sw-test-rules/no-vm-access -- reading the deprecated computed directly is what reports it
        expect(wrapper.vm.showModeSetting).toBe(true);
        expect(deprecations).toHaveTriggered(
            'sw-product-deliverability-form.showModeSetting is deprecated. Will be removed without replacement.',
        );
    });

    it('should pre-fill stock value', async () => {
        wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.findByLabel('sw-product.settingsForm.labelStock').element.value).toBe('0');
    });

    describe('core use of the deprecated advanced mode members', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-deliverability-form');
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
         */
        it.deprecated('v6.8.0.0')('hides the advanced fields when an override of `showModeSetting` says so', async () => {
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-deliverability-form', {
                    computed: {
                        showModeSetting() {
                            return false;
                        },
                    },
                });
            });

            wrapper = await createWrapper();
            await flushPromises();

            [
                '.product-deliverability-form__delivery-time',
                '.sw-product-deliverability__restock-field',
                '.sw-product-deliverability__shipping-free',
                '.sw-product-deliverability__min-purchase',
                '.sw-product-deliverability__purchase-step',
                '.sw-product-deliverability__max-purchase',
            ].forEach((item) => {
                expect(wrapper.find(item).exists()).toBe(false);
            });
        });
    });
});
