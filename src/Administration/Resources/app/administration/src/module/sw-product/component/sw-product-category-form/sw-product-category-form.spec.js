/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';
import { deprecations } from 'test/_helper_/deprecations';
import 'src/module/sw-product/page/sw-product-detail/store';
import { nextTick } from 'vue';

describe('module/sw-product/component/sw-product-category-form', () => {
    const defaultSalesChannelData = {};

    async function createWrapper(productEntityOverride, parentProductOverride) {
        const productEntity = {
            metaTitle: 'Product1',
            id: 'productId1',
            isNew: () => false,
            ...productEntityOverride,
        };

        const parentProduct = {
            id: 'productId',
            ...parentProductOverride,
        };
        const store = Shopware.Store.get('swProductDetail');
        store.$reset();
        store.product = productEntity;
        store.parentProduct = parentProduct;

        if (!Shopware.Feature.isActive('v6.8.0.0')) {
            store.creationStates = 'is-physical';
        }
        store.creationType = 'physical';

        return mount(await wrapTestComponent('sw-product-category-form', { sync: true }), {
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
                    'sw-modal': true,
                    'sw-multi-tag-select': true,

                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-field-error': await wrapTestComponent('sw-field-error'),
                    'sw-category-tree-field': true,
                    'sw-entity-tag-select': true,
                    'sw-product-visibility-select': true,
                    'sw-help-text': true,
                    'sw-inheritance-switch': true,
                    'sw-product-visibility-detail': true,
                    'sw-ai-copilot-badge': true,
                },
                provide: {
                    repositoryFactory: {
                        create: () => {
                            return {
                                search: () =>
                                    Promise.resolve([
                                        {
                                            id: '98432def39fc4624b33213a56b8c944d',
                                            name: 'Headless',
                                        },
                                    ]),
                                create: () => ({}),
                            };
                        },
                    },
                    systemConfigApiService: {
                        getConfig: () => Promise.resolve(),
                        getValues: () => Promise.resolve(defaultSalesChannelData),
                    },
                },
            },
        });
    }

    let wrapper;

    it('should show Visibility Structure item fields', async () => {
        wrapper = await createWrapper();
        await flushPromises();

        const structureFieldsClassName = [
            '.sw-product-category-form__tag-field-wrapper',
            '.sw-product-category-form__search-keyword-field',
        ];

        structureFieldsClassName.forEach((item) => {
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
        'shows Visibility Structure item fields although the stored advanced mode setting is off',
        async () => {
            wrapper = await createWrapper();
            await flushPromises();

            Shopware.Store.get('swProductDetail').advancedModeSetting = {
                value: { advancedMode: { enabled: false } },
            };
            await nextTick();

            [
                '.sw-product-category-form__tag-field-wrapper',
                '.sw-product-category-form__search-keyword-field',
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
            'sw-product-category-form.showModeSetting is deprecated. Will be removed without replacement.',
        );
    });

    describe('core use of the deprecated advanced mode members', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-category-form');
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
         */
        it.deprecated('v6.8.0.0')('hides the advanced fields when an override of `showModeSetting` says so', async () => {
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-category-form', {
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
                '.sw-product-category-form__tag-field-wrapper',
                '.sw-product-category-form__search-keyword-field',
            ].forEach((item) => {
                expect(wrapper.find(item).exists()).toBe(false);
            });
        });
    });
});
