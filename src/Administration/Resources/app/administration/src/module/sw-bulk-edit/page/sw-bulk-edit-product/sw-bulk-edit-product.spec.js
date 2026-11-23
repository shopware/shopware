/* eslint-disable sw-test-rules/test-file-max-lines-warning, sw-test-rules/test-file-max-lines-error */

/**
 * @sw-package inventory
 */
import { config, DOMWrapper, mount } from '@vue/test-utils';
import { createRouter, createWebHashHistory } from 'vue-router';

let bulkEditResponse = {
    data: {},
};

const bulkEditMock = jest.fn();

describe('src/module/sw-bulk-edit/page/sw-bulk-edit-product', () => {
    let routes;
    let router;

    async function createWrapper(
        productEntityOverride,
        initialRoute = {
            name: 'sw.bulk.edit.product.save',
            params: { parentId: 'null', includesDigital: '0' },
        },
        customMocks = {
            productRepositoryMock: undefined,
            templateType: 'default',
            options: [],
        },
    ) {
        const productEntity = productEntityOverride === undefined ? { metaTitle: 'test' } : productEntityOverride;

        const taxes = [
            {
                id: 'rate1',
                name: 'Rate 1',
                position: 1,
                taxRate: 19,
            },
            {
                id: 'rate2',
                name: 'Rate 2',
                position: 2,
                taxRate: 27,
            },
        ];

        const rules = [
            {
                id: '1',
                name: 'Cart >= 0',
            },
            {
                id: '2',
                name: 'Customer from USA',
            },
        ];

        // delete global $router and $routes mocks
        delete config.global.mocks.$router;
        delete config.global.mocks.$route;

        router = createRouter({
            history: createWebHashHistory(),
            routes,
        });
        router.push(initialRoute);
        await router.isReady();

        Shopware.Store.get('swProductDetail').$reset();
        Shopware.Store.get('swProductDetail').product = productEntity;
        Shopware.Store.get('swProductDetail').setTaxes(taxes);

        return mount(await wrapTestComponent('sw-bulk-edit-product', { sync: true }), {
            global: {
                plugins: [router],
                stubs: {
                    'sw-page': await wrapTestComponent('sw-page'),
                    'sw-loader': await wrapTestComponent('sw-loader'),
                    'sw-bulk-edit-custom-fields': await wrapTestComponent('sw-bulk-edit-custom-fields'),
                    'sw-bulk-edit-change-type-field-renderer': await wrapTestComponent(
                        'sw-bulk-edit-change-type-field-renderer',
                    ),
                    'sw-bulk-edit-form-field-renderer': {
                        template: `
                            <div>
                                <template v-if="templateType === 'select'">
                                    <select
                                        :value="modelValue || value"
                                        @change="onInput"
                                        class="sw-form-field-renderer"
                                    >
                                        <option
                                            v-for="option in options"
                                            class="sw-form-field-renderer__option"
                                            :key="option.value"
                                            :value="option.value"
                                        >
                                            {{ getOptionLabel(option) }}
                                        </option>
                                    </select>
                                </template>
                                <template v-else>
                                    <input
                                        :value="modelValue || value"
                                        @input="onInput"
                                        class="sw-form-field-renderer"
                                    />
                                </template>
                            </div>
                        `,
                        props: {
                            modelValue: {
                                type: [
                                    String,
                                    Number,
                                    Boolean,
                                    Object,
                                    Array,
                                ],
                                default: null,
                            },
                            value: {
                                type: [
                                    String,
                                    Number,
                                    Boolean,
                                    Object,
                                    Array,
                                ],
                                default: null,
                            },
                            templateType: {
                                type: String,
                                default: () => customMocks.templateType,
                            },
                            options: {
                                type: Array,
                                default: () => customMocks.options || [],
                            },
                            config: {
                                type: Object,
                                default: () => ({}),
                            },
                        },
                        methods: {
                            getOptionLabel(option) {
                                return this.config.labelCallback?.(option) ?? option.label;
                            },
                            onInput(event) {
                                this.$emit('update:model-value', event.target.value);
                                this.$emit('update:value', event.target.value);
                                this.$emit('update:entity-collection', event.target.value);
                            },
                        },
                    },
                    'sw-bulk-edit-change-type': await wrapTestComponent('sw-bulk-edit-change-type'),
                    'sw-form-field-renderer': await wrapTestComponent('sw-form-field-renderer'),
                    'sw-button-process': await wrapTestComponent('sw-button-process'),
                    'sw-ignore-class': true,
                    'sw-context-menu-item': true,
                    'sw-select-base': await wrapTestComponent('sw-select-base'),
                    'sw-single-select': await wrapTestComponent('sw-single-select'),
                    'sw-text-field': await wrapTestComponent('sw-text-field'),
                    'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                    'sw-textarea-field': await wrapTestComponent('sw-textarea-field'),
                    'sw-checkbox-field': await wrapTestComponent('sw-checkbox-field'),
                    'sw-checkbox-field-deprecated': await wrapTestComponent('sw-checkbox-field-deprecated', { sync: true }),
                    'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
                    'sw-block-field': await wrapTestComponent('sw-block-field'),
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-container': await wrapTestComponent('sw-container'),
                    'sw-field-error': await wrapTestComponent('sw-field-error'),
                    'sw-entity-single-select': await wrapTestComponent('sw-entity-single-select'),
                    'sw-entity-multi-select': await wrapTestComponent('sw-entity-multi-select'),
                    'sw-card-view': await wrapTestComponent('sw-card-view'),
                    'sw-select-result-list': await wrapTestComponent('sw-select-result-list'),
                    'sw-select-result': await wrapTestComponent('sw-select-result'),
                    'sw-popover': await wrapTestComponent('sw-popover'),
                    'sw-popover-deprecated': await wrapTestComponent('sw-popover-deprecated', { sync: true }),
                    'sw-highlight-text': await wrapTestComponent('sw-highlight-text'),
                    'sw-price-field': await wrapTestComponent('sw-price-field'),
                    'sw-inherit-wrapper': await wrapTestComponent('sw-inherit-wrapper'),
                    'sw-select-selection-list': await wrapTestComponent('sw-select-selection-list'),
                    'sw-bulk-edit-save-modal': await wrapTestComponent('sw-bulk-edit-save-modal'),
                    'sw-switch-field-deprecated': await wrapTestComponent('sw-switch-field-deprecated'),
                    'sw-bulk-edit-product-visibility': true,
                    'sw-product-visibility-select': true,
                    'sw-custom-field-set-renderer': true,
                    'sw-text-editor-toolbar': true,
                    'sw-app-actions': true,
                    'sw-search-bar': true,
                    'sw-datepicker': true,
                    'sw-text-editor': true,
                    'sw-language-switch': true,
                    'sw-notification-center': true,
                    'sw-help-center': true,
                    'sw-multi-tag-select': true,
                    'sw-entity-tag-select': true,
                    'sw-product-properties': true,
                    'sw-product-detail-context-prices': true,
                    'sw-category-tree-field': true,
                    'sw-bulk-edit-product-media': true,
                    'sw-tabs': await wrapTestComponent('sw-tabs'),
                    'sw-tabs-deprecated': await wrapTestComponent('sw-tabs-deprecated', { sync: true }),
                    'sw-tabs-item': {
                        template: '<div><slot></slot></div>',
                    },
                    'sw-label': true,
                    'sw-extension-component-section': true,
                    'sw-inheritance-switch': true,
                    'sw-bulk-edit-product-description': true,
                    'mt-loader': true,
                    'sw-loader-deprecated': true,
                    'sw-app-topbar-button': true,
                    'sw-app-topbar-sidebar': true,
                    'sw-error-summary': true,
                    'sw-ai-copilot-badge': true,
                    'sw-context-button': true,
                    'sw-help-center-v2': true,
                    'sw-help-text': true,
                    'sw-field-copyable': true,
                    'sw-maintain-currencies-modal': true,
                    'sw-product-variant-info': true,
                    'mt-textarea': true,
                    'sw-textarea-field-deprecated': true,
                    'mt-text-field': true,
                    'mt-tabs': true,
                    'sw-media-collapse': true,
                    ...customMocks.stubs,
                },
                provide: {
                    customFieldDataProviderService: {
                        getCustomFieldSets: () => Promise.resolve([{ id: 'field-set-id-1' }]),
                    },
                    validationService: {},
                    bulkEditApiFactory: {
                        getHandler: () => {
                            return {
                                bulkEdit: (selectedIds, ...args) => {
                                    bulkEditMock(selectedIds, ...args);

                                    if (selectedIds.length === 0) {
                                        return Promise.reject();
                                    }

                                    return Promise.resolve(bulkEditResponse);
                                },
                            };
                        },
                    },
                    repositoryFactory: {
                        create: (entity) => {
                            if (entity === 'currency') {
                                return {
                                    search: () =>
                                        Promise.resolve([
                                            {
                                                id: 'currencyId1',
                                                isSystemDefault: true,
                                            },
                                        ]),
                                    get: () => Promise.resolve({ id: '' }),
                                };
                            }

                            if (entity === 'custom_field_set') {
                                return {
                                    search: () => Promise.resolve([{ id: 'field-set-id-1' }]),
                                    get: () => Promise.resolve({ id: '' }),
                                };
                            }

                            if (entity === 'tax') {
                                return {
                                    search: () => Promise.resolve(taxes),
                                    get: () => Promise.resolve(null),
                                };
                            }

                            if (entity === 'product') {
                                if (customMocks.productRepositoryMock) {
                                    return customMocks.productRepositoryMock;
                                }

                                return {
                                    create: () => ({
                                        isNew: () => true,
                                        ...productEntity,
                                    }),
                                    get: (productId) => {
                                        if (productId === 'failingProduct') {
                                            return Promise.reject();
                                        }

                                        return Promise.resolve(productEntity);
                                    },
                                };
                            }

                            if (entity === 'rule') {
                                return {
                                    search: () => Promise.resolve(rules),
                                    get: () => Promise.resolve(null),
                                };
                            }

                            if (entity === 'product_price') {
                                return {
                                    search: () => Promise.resolve([]),
                                    get: () => Promise.resolve(null),
                                    create: () => ({
                                        id: `price-id-${Math.random().toString(36).slice(2)}`,
                                        isNew: () => true,
                                    }),
                                };
                            }

                            return {
                                search: () => Promise.resolve([{ id: 'Id' }]),
                                get: () => Promise.resolve({ id: 'Id' }),
                            };
                        },
                    },
                    orderDocumentApiService: {
                        create: () => {
                            return Promise.resolve();
                        },
                        download: () => {
                            return Promise.resolve();
                        },
                    },
                    documentV2Service: {},
                    shortcutService: {
                        startEventListener: () => {},
                        stopEventListener: () => {},
                    },
                    syncService: {},
                },
            },
            props: {
                title: 'Foo bar',
            },
            attachTo: document.body,
        });
    }

    beforeAll(async () => {
        routes = [
            {
                name: 'sw.product.detail.variants',
                path: '/:id?/variants',
            },
            {
                name: 'sw.bulk.edit.product',
                path: '/index/:parentId?/:includesDigital?',
                meta: {
                    $module: {
                        title: 'sw-bulk-edit-product.general.mainMenuTitle',
                    },
                },
                children: [
                    {
                        name: 'sw.bulk.edit.product.save',
                        path: 'save',
                        component: await wrapTestComponent('sw-bulk-edit-save-modal', { sync: true }),
                        meta: {
                            $module: {
                                title: 'sw-bulk-edit-product.general.mainMenuTitle',
                            },
                        },
                        redirect: {
                            name: 'sw.bulk.edit.product.save.confirm',
                        },
                        children: [
                            {
                                name: 'sw.bulk.edit.product.save.confirm',
                                path: 'confirm',
                                component: await wrapTestComponent('sw-bulk-edit-save-modal-confirm', { sync: true }),
                                meta: {
                                    $module: {
                                        title: 'sw-bulk-edit-product.general.mainMenuTitle',
                                    },
                                },
                            },
                            {
                                name: 'sw.bulk.edit.product.save.process',
                                path: 'process',
                                component: await wrapTestComponent('sw-bulk-edit-save-modal-process', { sync: true }),
                                meta: {
                                    $module: {
                                        title: 'sw-bulk-edit-product.general.mainMenuTitle',
                                    },
                                },
                            },
                            {
                                name: 'sw.bulk.edit.product.save.success',
                                path: 'success',
                                component: await wrapTestComponent('sw-bulk-edit-save-modal-success', { sync: true }),
                                meta: {
                                    $module: {
                                        title: 'sw-bulk-edit-product.general.mainMenuTitle',
                                    },
                                },
                            },
                            {
                                name: 'sw.bulk.edit.product.save.error',
                                path: 'error',
                                component: await wrapTestComponent('sw-bulk-edit-save-modal-error', { sync: true }),
                                meta: {
                                    $module: {
                                        title: 'sw-bulk-edit-product.general.mainMenuTitle',
                                    },
                                },
                            },
                        ],
                    },
                ],
            },
        ];

        Shopware.Application.getContainer('factory').apiService.register('calculate-price', {
            calculatePrice: () => {
                return new Promise((resolve) => {
                    resolve({
                        data: {
                            calculatedTaxes: [],
                        },
                    });
                });
            },
        });
    });

    beforeEach(async () => {
        jest.spyOn(Shopware.Service('userConfigService'), 'search').mockResolvedValue({
            data: {
                'measurement.preferenceUnits': {
                    length: 'mm',
                    weight: 'kg',
                },
            },
        });
        jest.spyOn(Shopware.Service('userConfigService'), 'upsert').mockResolvedValue();

        const mockResponses = global.repositoryFactoryMock.responses;
        mockResponses.addResponse({
            method: 'post',
            url: '/search/custom-field-set',
            status: 200,
            response: {
                data: [
                    {
                        id: Shopware.Utils.createId(),
                        attributes: {
                            id: Shopware.Utils.createId(),
                        },
                    },
                ],
            },
        });
        Shopware.Store.get('swBulkEdit').selectedIds = [Shopware.Utils.createId()];
    });

    afterEach(() => {
        Shopware.Store.get('session').currentLocale = 'en-GB';
        jest.restoreAllMocks();
    });

    it('should be handled change data', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const infoForm = wrapper.find('.sw-bulk-edit-product-base__info');
        const activeField = infoForm.find('.sw-bulk-edit-change-field-active');
        await activeField.find('.sw-bulk-edit-change-field__change input').setValue('checked');

        await flushPromises();

        await activeField.find('.sw-form-field-renderer').setValue('checked');

        expect(wrapper.vm.bulkEditProduct.active.isChanged).toBeTruthy();

        wrapper.vm.onProcessData();
        wrapper.vm.bulkEditSelected.forEach((change, index) => {
            const changeField = wrapper.vm.bulkEditSelected[index];
            expect(changeField.type).toEqual(change.type);
            expect(changeField.value).toEqual(change.value);
        });

        await flushPromises();

        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');

        await flushPromises();

        expect(wrapper.find('.sw-bulk-edit-save-modal-confirm').exists()).toBeTruthy();
        expect(wrapper.vm.$route.path).toBe('/index/null/0/save/confirm');
    });

    /**
     * Bulk-deactivating root products stored active as NULL instead of false.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16341
     */
    it('should set active to false when root products are bulk deactivated', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.bulkEditProduct.active.isChanged = true;
        wrapper.vm.onProcessData();

        expect(wrapper.vm.bulkEditSelected).toContainEqual({
            field: 'active',
            type: 'overwrite',
            value: false,
        });
    });

    it('should close confirm modal', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');

        await flushPromises();

        expect(wrapper.find('.sw-bulk-edit-save-modal-confirm').exists()).toBeTruthy();

        const footerLeft = wrapper.find('.footer-left');
        await footerLeft.find('button').trigger('click');

        await flushPromises();

        expect(wrapper.vm.$route.path).toBe('/index');
    });

    it('should open process and success modal', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');

        await flushPromises();

        expect(wrapper.find('.sw-bulk-edit-save-modal-confirm').exists()).toBeTruthy();

        const footerRight = wrapper.find('.footer-right');
        await footerRight.find('button').trigger('click');

        await flushPromises();

        expect(wrapper.vm.$router.options.history.state.back).toBe('/index/null/0/save/process');
        expect(wrapper.vm.$route.path).toBe('/index/null/0/save/success');
    });

    it('should open fail modal', async () => {
        bulkEditResponse = {
            data: null,
        };

        const wrapper = await createWrapper();

        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');

        await flushPromises();

        expect(wrapper.find('.sw-bulk-edit-save-modal-confirm').exists()).toBeTruthy();

        const footerRight = wrapper.find('.footer-right');
        await footerRight.find('button').trigger('click');

        await flushPromises();

        expect(wrapper.vm.$route.path).toBe('/index/null/0/save/error');
    });

    it('should be show empty state', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = [];
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.find('.mt-empty-state__headline').text()).toBe('sw-bulk-edit.product.messageEmptyTitle');
    });

    it('should select a tax rate', async () => {
        const productEntity = {
            taxId: null,
        };

        const wrapper = await createWrapper(
            productEntity,
            {
                name: 'sw.bulk.edit.product',
                params: { parentId: 'null' },
            },
            {
                templateType: 'select',
                options: [
                    {
                        value: 'taxRate1',
                        label: 'Rate 1',
                        name: 'Rate 1',
                        taxRate: 7,
                    },
                    {
                        value: 'taxRate2',
                        label: 'Rate 2',
                        name: 'Rate 2',
                        taxRate: 19,
                    },
                ],
            },
        );

        await flushPromises();

        const taxField = wrapper.find('.sw-bulk-edit-change-field-taxId');
        await taxField.find('.sw-bulk-edit-change-field__change input').trigger('click');

        await flushPromises();

        await taxField.find('.sw-form-field-renderer').setValue('taxRate2');

        await flushPromises();

        const taxId = Shopware.Store.get('swProductDetail').product.taxId;
        expect(taxId).toBe('taxRate2');
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should display tax rates using the current locale', async () => {
        Shopware.Store.get('session').currentLocale = 'de-DE';
        jest.spyOn(config.global.mocks, '$te').mockReturnValue(false);

        const wrapper = await createWrapper(
            {},
            {
                name: 'sw.bulk.edit.product',
                params: { parentId: 'null' },
            },
            {
                templateType: 'select',
                options: [
                    {
                        value: 'taxRate1',
                        name: 'Rate 1',
                        taxRate: 7.12345,
                    },
                    {
                        value: 'taxRate2',
                        name: 'Rate 2',
                        taxRate: 19,
                    },
                ],
            },
        );

        await flushPromises();

        const taxField = wrapper.find('.sw-bulk-edit-change-field-taxId');
        const percentageSpace = '\u00A0';
        expect(taxField.findAll('.sw-form-field-renderer__option').map((option) => option.text())).toEqual([
            `Rate 1 (7,123${percentageSpace}%)`,
            `Rate 2 (19${percentageSpace}%)`,
        ]);
    });

    it('should be correct data when the user overwrite minPurchase', async () => {
        const productEntity = {
            minPurchase: 2,
        };
        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        const minPurchaseFieldForm = wrapper.find('.sw-bulk-edit-change-field-minPurchase');
        await minPurchaseFieldForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];
        expect(changeField.field).toBe('minPurchase');
        expect(changeField.type).toBe('overwrite');
        expect(changeField.value).toBe(2);
    });

    it('should offer the GARAN fields in product bulk edit', async () => {
        const productEntity = {
            guaranteeMonths: 36,
            guaranteeConfirmed: true,
            guaranteeTermsMediaId: 'termsMediaId',
            guaranteeTermsUrl: 'https://example.com/guarantee-terms',
        };
        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        expect(wrapper.vm.labellingFormFields.map((field) => field.name)).toEqual(['releaseDate']);
        expect(wrapper.vm.guaranteeFormFields.map((field) => field.name)).toEqual([
            'guaranteeMonths',
            'guaranteeConfirmed',
            'guaranteeTermsMediaId',
            'guaranteeTermsUrl',
        ]);
        expect(wrapper.vm.guaranteeFormFields[2].config).toEqual(
            expect.objectContaining({ componentName: 'sw-media-field', fileAccept: 'application/pdf' }),
        );

        wrapper.vm.bulkEditProduct.guaranteeMonths.isChanged = true;
        wrapper.vm.bulkEditProduct.guaranteeConfirmed.isChanged = true;
        wrapper.vm.bulkEditProduct.guaranteeTermsMediaId.isChanged = true;
        wrapper.vm.bulkEditProduct.guaranteeTermsUrl.isChanged = true;
        wrapper.vm.onProcessData();

        expect(wrapper.vm.bulkEditSelected).toContainEqual({
            field: 'guaranteeTermsMediaId',
            type: 'overwrite',
            value: 'termsMediaId',
        });
        expect(wrapper.vm.bulkEditSelected).toContainEqual({
            field: 'guaranteeTermsUrl',
            type: 'overwrite',
            value: 'https://example.com/guarantee-terms',
        });

        expect(wrapper.vm.bulkEditSelected).toContainEqual({
            field: 'guaranteeMonths',
            type: 'overwrite',
            value: 36,
        });
        expect(wrapper.vm.bulkEditSelected).toContainEqual({
            field: 'guaranteeConfirmed',
            type: 'overwrite',
            value: true,
        });
    });

    it('should preserve GARAN field inheritance for variants', async () => {
        const wrapper = await createWrapper(
            undefined,
            {
                name: 'sw.bulk.edit.product',
                params: { parentId: 'productId' },
            },
            {
                productRepositoryMock: {
                    create: jest.fn(() => ({
                        isNew: () => true,
                    })),
                    get: jest.fn(() =>
                        Promise.resolve({
                            id: 'productId',
                            guaranteeMonths: 36,
                            guaranteeConfirmed: true,
                            price: [
                                {
                                    currencyId: 'currencyId1',
                                    gross: 10,
                                    net: 8.4,
                                    linked: true,
                                },
                            ],
                            purchasePrices: [
                                {
                                    currencyId: 'currencyId1',
                                    gross: 8,
                                    net: 6.72,
                                    linked: true,
                                },
                            ],
                        }),
                    ),
                },
            },
        );

        await flushPromises();

        expect(wrapper.vm.guaranteeFormFields).toEqual(
            expect.arrayContaining([
                expect.objectContaining({ name: 'guaranteeMonths', canInherit: true }),
                expect.objectContaining({ name: 'guaranteeConfirmed', canInherit: true }),
                expect.objectContaining({ name: 'guaranteeTermsMediaId', canInherit: true }),
                expect.objectContaining({ name: 'guaranteeTermsUrl', canInherit: true }),
            ]),
        );

        wrapper.vm.bulkEditProduct.guaranteeMonths.isChanged = true;
        wrapper.vm.bulkEditProduct.guaranteeConfirmed.isChanged = true;
        wrapper.vm.onProcessData();

        expect(wrapper.vm.bulkEditSelected).toContainEqual({
            field: 'guaranteeMonths',
            type: 'overwrite',
            value: null,
        });
        expect(wrapper.vm.bulkEditSelected).toContainEqual({
            field: 'guaranteeConfirmed',
            type: 'overwrite',
            value: null,
        });
    });

    it('should be null for the value and the type is overwrite data when minPurchase set to clear type', async () => {
        const productEntity = {
            minPurchase: 2,
        };
        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        const minPurchaseField = wrapper.find('.sw-bulk-edit-change-field-minPurchase');
        await minPurchaseField.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        await minPurchaseField.find('.sw-select__selection').trigger('click');
        await flushPromises();

        const clearOption = new DOMWrapper(document.body).get('.sw-select-result-list__item-list .sw-select-option--1');

        await clearOption.trigger('click');
        await flushPromises();
        expect(minPurchaseField.find('.sw-single-select__selection-text').text()).toBe('sw-bulk-edit.changeTypes.clear');

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];
        expect(changeField.field).toBe('minPurchase');
        expect(changeField.type).toBe('overwrite');
        expect(changeField.value).toBeNull();
    });

    it('should be getting the price', async () => {
        const wrapper = await createWrapper({}, { name: 'sw.bulk.edit.product', params: { parentId: 'null' } });

        await flushPromises();

        const priceFieldsForm = wrapper.find('.sw-bulk-edit-change-field-price');
        const priceGrossInput = priceFieldsForm.find('input');
        await priceGrossInput.setValue('6');
        await flushPromises();

        await priceFieldsForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];
        expect(changeField.field).toBe('price');
        expect(changeField.value[0]).toHaveProperty('currencyId');
        expect(changeField.value[0]).toHaveProperty('net');
        expect(changeField.value[0]).toHaveProperty('linked');
        expect(changeField.value[0]).toHaveProperty('gross');
        expect(changeField.value[0]).not.toHaveProperty('listPrice');
        expect(wrapper.vm.bulkEditProduct.price.value).toBeTruthy();
    });

    /**
     * Bulk editing locked prices calculated net or gross with the default tax rate.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14308
     */
    it('should add default taxId when price is changed without selecting tax change', async () => {
        const wrapper = await createWrapper({}, { name: 'sw.bulk.edit.product', params: { parentId: 'null' } });

        await flushPromises();

        const priceFieldsForm = wrapper.find('.sw-bulk-edit-change-field-price');
        const priceGrossInput = priceFieldsForm.find('input');
        await priceGrossInput.setValue('6');
        await flushPromises();

        await priceFieldsForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');

        wrapper.vm.onProcessData();

        const taxChangeField = wrapper.vm.bulkEditSelected.find((field) => field.field === 'taxId');
        expect(taxChangeField).toBeDefined();
        expect(taxChangeField.type).toBe('overwrite');
        expect(taxChangeField.value).toBe('rate1');
    });

    it('should be getting the list price when the price field is exists', async () => {
        const wrapper = await createWrapper({}, { name: 'sw.bulk.edit.product', params: { parentId: 'null' } });

        await flushPromises();

        const priceFieldsForm = wrapper.find('.sw-bulk-edit-change-field-price');
        await priceFieldsForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        const priceGrossInput = priceFieldsForm.find('input');
        await priceGrossInput.setValue('6');
        await flushPromises();

        const listPriceFieldsForm = wrapper.find('.sw-bulk-edit-change-field-listPrice');
        await listPriceFieldsForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];
        expect(changeField.field).toBe('price');
        expect(changeField.value[0]).toHaveProperty('currencyId');
        expect(changeField.value[0]).toHaveProperty('net');
        expect(changeField.value[0]).toHaveProperty('linked');
        expect(changeField.value[0]).toHaveProperty('gross');
        expect(changeField.value[0]).toHaveProperty('listPrice');
    });

    it('should be getting the listPrice when the price field is enabled', async () => {
        const wrapper = await createWrapper({}, { name: 'sw.bulk.edit.product', params: { parentId: 'null' } });

        await flushPromises();

        const priceFieldsForm = wrapper.find('.sw-bulk-edit-change-field-price');
        const priceGrossInput = priceFieldsForm.find('input');
        await priceGrossInput.setValue('6');
        await flushPromises();

        await priceFieldsForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');

        const listPriceFieldsForm = wrapper.find('.sw-bulk-edit-change-field-listPrice');
        const listPriceGrossInput = listPriceFieldsForm.find('input');
        await listPriceGrossInput.setValue('5');
        await flushPromises();

        await listPriceFieldsForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];
        expect(changeField.field).toBe('price');
        expect(changeField.value[0]).toHaveProperty('currencyId');
        expect(changeField.value[0]).toHaveProperty('net');
        expect(changeField.value[0]).toHaveProperty('linked');
        expect(changeField.value[0]).toHaveProperty('gross');
        expect(changeField.value[0]).toHaveProperty('listPrice');
    });

    /**
     * Prices could not be bulk edited without also changing the base price.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14157
     */
    describe('prices changed without the base price', () => {
        /**
         * List price could not be bulk edited without also changing the base price.
         * @regression
         */
        it('should send listPrice in request when only listPrice is changed without price', async () => {
            const wrapper = await createWrapper({}, { name: 'sw.bulk.edit.product', params: { parentId: 'null' } });

            await flushPromises();

            wrapper.vm.product.listPrice = [
                {
                    currencyId: wrapper.vm.currency.id,
                    gross: 100,
                    net: 84.03,
                    linked: true,
                },
            ];
            wrapper.vm.bulkEditProduct.listPrice.isChanged = true;

            wrapper.vm.onProcessData();

            const changeField = wrapper.vm.bulkEditSelected.find((field) => field.field === 'price');
            expect(changeField).toBeDefined();
            expect(changeField.value[0]).toHaveProperty('listPrice');
            expect(changeField.value[0].listPrice.gross).toBe(100);

            expect(changeField.value[0].gross).toBeNull();
            expect(changeField.value[0].net).toBeNull();
        });

        /**
         * Cheapest price could not be bulk edited without also changing the base price.
         * @regression
         */
        it('should send regulationPrice in request when only regulationPrice is changed without price', async () => {
            const wrapper = await createWrapper({}, { name: 'sw.bulk.edit.product', params: { parentId: 'null' } });

            await flushPromises();

            wrapper.vm.product.regulationPrice = [
                {
                    currencyId: wrapper.vm.currency.id,
                    gross: 150,
                    net: 126.05,
                    linked: true,
                },
            ];
            wrapper.vm.bulkEditProduct.regulationPrice.isChanged = true;

            wrapper.vm.onProcessData();

            const changeField = wrapper.vm.bulkEditSelected.find((field) => field.field === 'price');
            expect(changeField).toBeDefined();
            expect(changeField.value[0]).toHaveProperty('regulationPrice');
            expect(changeField.value[0].regulationPrice.gross).toBe(150);

            expect(changeField.value[0].gross).toBeNull();
            expect(changeField.value[0].net).toBeNull();
        });
    });

    it('should preserve child price inheritance when restoring inherited prices', async () => {
        const wrapper = await createWrapper(
            undefined,
            {
                name: 'sw.bulk.edit.product',
                params: { parentId: 'productId' },
            },
            {
                productRepositoryMock: {
                    create: jest.fn(() => ({
                        isNew: () => true,
                    })),
                    get: jest.fn(() => {
                        return Promise.resolve({
                            id: 'productId',
                            name: 'parentProduct',
                            tax: {
                                id: 'rate1',
                                taxRate: 19,
                            },
                            price: [
                                {
                                    currencyId: 'currencyId1',
                                    gross: 10,
                                    net: 8.4,
                                    linked: true,
                                    listPrice: {
                                        currencyId: 'currencyId1',
                                        gross: 12,
                                        net: 10.08,
                                        linked: true,
                                    },
                                    regulationPrice: {
                                        currencyId: 'currencyId1',
                                        gross: 11,
                                        net: 9.24,
                                        linked: true,
                                    },
                                },
                            ],
                            purchasePrices: [
                                {
                                    currencyId: 'currencyId1',
                                    gross: 8,
                                    net: 6.72,
                                    linked: true,
                                },
                            ],
                        });
                    }),
                },
            },
        );

        await flushPromises();

        wrapper.vm.onInheritanceRemove({ name: 'isPriceInherited' });
        wrapper.vm.bulkEditProduct.isPriceInherited.isChanged = true;
        await flushPromises();

        wrapper.vm.onInheritanceRestore({ name: 'isPriceInherited' });
        await flushPromises();

        wrapper.vm.onProcessData();

        const priceChanges = wrapper.vm.bulkEditSelected.filter((field) => field.field === 'price');
        expect(priceChanges).toHaveLength(1);
        expect(priceChanges[0].value).toBeNull();
    });

    describe('variants of a parent without purchase prices', () => {
        async function createVariantWrapper() {
            return createWrapper(
                undefined,
                {
                    name: 'sw.bulk.edit.product',
                    params: { parentId: 'productId' },
                },
                {
                    productRepositoryMock: {
                        create: jest.fn(() => ({
                            isNew: () => true,
                        })),
                        get: jest.fn(() => {
                            return Promise.resolve({
                                id: 'productId',
                                name: 'parentProduct',
                                price: [
                                    {
                                        currencyId: 'currencyId1',
                                        gross: 10,
                                        net: 8.4,
                                        linked: true,
                                    },
                                ],
                                purchasePrices: null,
                            });
                        }),
                    },
                    stubs: {
                        'sw-bulk-edit-form-field-renderer': await wrapTestComponent('sw-bulk-edit-form-field-renderer'),
                        'sw-inheritance-switch': await wrapTestComponent('sw-inheritance-switch'),
                    },
                },
            );
        }

        it('shows an empty purchase price field', async () => {
            const wrapper = await createVariantWrapper();
            await flushPromises();

            const purchasePriceField = wrapper.find('.sw-bulk-edit-change-field-purchasePrices .sw-price-field');
            expect(purchasePriceField.exists()).toBe(true);
            expect(purchasePriceField.find('.sw-price-field__gross input').element.value).toBe('');
        });

        it('keeps the empty purchase price field when the price inheritance is restored', async () => {
            const wrapper = await createVariantWrapper();
            await flushPromises();

            const inheritanceSwitch = '.sw-bulk-edit-change-field-isPriceInherited .sw-inheritance-switch .mt-icon';
            await wrapper.find(inheritanceSwitch).trigger('click');
            await wrapper.find(inheritanceSwitch).trigger('click');
            await flushPromises();

            const purchasePriceField = wrapper.find('.sw-bulk-edit-change-field-purchasePrices .sw-price-field');
            expect(
                wrapper.find('.sw-bulk-edit-change-field-isPriceInherited .sw-inheritance-switch--is-inherited').exists(),
            ).toBe(true);
            expect(purchasePriceField.find('.sw-price-field__gross input').element.value).toBe('');
        });
    });

    it('should be correct data when select categories', async () => {
        const productEntity = {
            categories: [
                {
                    id: 'category1',
                },
                {
                    id: 'category2',
                },
            ],
        };
        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        const categoriesFieldForm = wrapper.find('.sw-bulk-edit-change-field-categories');
        await categoriesFieldForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];
        expect(changeField.field).toBe('categories');
        expect(changeField.type).toBe('overwrite');
        expect(changeField.value[0].id).toBe(productEntity.categories[0].id);
        expect(changeField.value[1].id).toBe(productEntity.categories[1].id);
    });

    it('should be correct data when select visibilities', async () => {
        const productEntity = {
            visibilities: [
                {
                    productId: 'productId123',
                    salesChannelId: 'salesChannelId345',
                    visibility: 30,
                },
            ],
        };
        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        const categoriesFieldForm = wrapper.find('.sw-bulk-edit-change-field-visibilities');
        await categoriesFieldForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];
        expect(changeField.field).toBe('visibilities');
        expect(changeField.type).toBe('overwrite');
        expect(changeField.value[0].productId).toBe('productId123');
        expect(changeField.value[0].salesChannelId).toBe('salesChannelId345');
        expect(changeField.value[0].visibility).toBe(30);
    });

    it('should be correct selections data', async () => {
        const productEntity = {
            media: [
                {
                    id: 'a435755c6c4f4fb4b81ec32b4c07e06e',
                    mediaId: 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
                },
            ],
        };
        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        const categoriesFieldForm = wrapper.find('.sw-bulk-edit-change-field-media');
        await categoriesFieldForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        wrapper.vm.onProcessData();

        const changeMediaField = wrapper.vm.bulkEditSelected[0];
        expect(changeMediaField.field).toBe('media');
        expect(changeMediaField.type).toBe('overwrite');
        expect(changeMediaField.value[0].id).toBe('a435755c6c4f4fb4b81ec32b4c07e06e');
        expect(changeMediaField.value[0].mediaId).toBe('b7d2554b0ce847cd82f3ac9bd1c0dfca');
    });

    it('should be convert key to customSearchKeywords when the user changed searchKeywords', async () => {
        const wrapper = await createWrapper();

        await flushPromises();

        const minPurchaseFieldForm = wrapper.find('.sw-bulk-edit-change-field-searchKeywords');
        await minPurchaseFieldForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];
        expect(changeField.field).toBe('customSearchKeywords');
    });

    it('should be correct data when select prices', async () => {
        const productEntity = {
            prices: [
                {
                    productId: 'productId',
                    ruleId: 'ruleId',
                    ruleName: 'Cart >= 0',
                },
            ],
        };

        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        const advancedPricesFieldForm = wrapper.find('.sw-bulk-edit-product-base__advanced-prices');
        await advancedPricesFieldForm.find('.sw-bulk-edit-change-field__change input').setValue('checked');

        await flushPromises();

        wrapper.vm.onProcessData();

        const changeField = wrapper.vm.bulkEditSelected[0];

        expect(changeField.field).toBe('prices');
        expect(changeField.type).toBe('overwrite');
        expect(changeField.value[0].productId).toBe('productId');
        expect(changeField.value[0].ruleId).toBe('ruleId');
    });

    /**
     * Rules picked for removing advanced prices in bulk edit were not shown in the selection.
     * @regression
     * @see https://github.com/shopware/shopware/issues/13857
     */
    it('should sync selectedPriceRules and product prices when rules are added or removed for the remove-pricing-rule action', async () => {
        const { EntityCollection } = Shopware.Data;

        const productEntity = {
            id: 'productId',
            price: [
                {
                    currencyId: 'currencyId1',
                    gross: 10,
                    linked: true,
                    net: 8.4,
                },
            ],
            prices: new EntityCollection('/product-price', 'product_price', Shopware.Context.api),
        };

        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        expect(wrapper.vm.selectedPriceRules).toHaveLength(0);

        wrapper.vm.onRuleChange([{ id: '1', name: 'Cart >= 0' }]);

        expect(wrapper.vm.product.prices).toHaveLength(1);
        expect(wrapper.vm.product.prices[0].ruleId).toBe('1');
        expect(wrapper.vm.product.prices[0].ruleName).toBe('Cart >= 0');
        expect(wrapper.vm.selectedPriceRules).toHaveLength(1);
        expect(wrapper.vm.selectedPriceRules[0].id).toBe('1');
        expect(wrapper.vm.selectedPriceRules[0].name).toBe('Cart >= 0');

        wrapper.vm.onRuleChange([{ id: '1', name: 'Cart >= 0' }]);

        expect(wrapper.vm.product.prices).toHaveLength(1);

        wrapper.vm.onRuleChange([
            { id: '1', name: 'Cart >= 0' },
            { id: '2', name: 'Customer from USA' },
        ]);

        expect(wrapper.vm.product.prices).toHaveLength(2);
        expect([...wrapper.vm.product.prices].map((p) => p.ruleId).sort()).toEqual(['1', '2']);
        expect([...wrapper.vm.selectedPriceRules].map((r) => r.id).sort()).toEqual(['1', '2']);

        wrapper.vm.onRuleChange([{ id: '2', name: 'Customer from USA' }]);

        expect(wrapper.vm.product.prices).toHaveLength(1);
        expect(wrapper.vm.product.prices[0].ruleId).toBe('2');
        expect(wrapper.vm.selectedPriceRules).toHaveLength(1);
        expect(wrapper.vm.selectedPriceRules[0].id).toBe('2');

        wrapper.vm.onRuleChange([]);

        expect(wrapper.vm.product.prices).toHaveLength(0);
        expect(wrapper.vm.selectedPriceRules).toHaveLength(0);
    });

    it('should resolve selectedPriceRules label from the loaded rule association when the rule is outside the loaded rules', async () => {
        const { EntityCollection } = Shopware.Data;

        const productEntity = {
            id: 'productId',
            price: [
                {
                    currencyId: 'currencyId1',
                    gross: 10,
                    linked: true,
                    net: 8.4,
                },
            ],
            prices: new EntityCollection('/product-price', 'product_price', Shopware.Context.api),
        };

        const wrapper = await createWrapper(productEntity, {
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null' },
        });

        await flushPromises();

        // A server-loaded price whose rule is outside the loaded `rules` window (capped at 500).
        // It carries no `ruleName`, only the loaded `rule` association.
        wrapper.vm.product.prices.add({
            id: 'price-999',
            ruleId: '999',
            rule: { id: '999', name: 'Rule beyond 500' },
        });

        expect(wrapper.vm.selectedPriceRules).toHaveLength(1);
        expect(wrapper.vm.selectedPriceRules[0].id).toBe('999');
        expect(wrapper.vm.selectedPriceRules[0].name).toBe('Rule beyond 500');
    });

    it('should restrict fields on including digital products', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.deliverabilityFormFields.length).toBeGreaterThan(1);

        wrapper.vm.$router.push({
            name: 'sw.bulk.edit.product',
            params: { parentId: 'null', includesDigital: '1' },
        });

        await flushPromises();

        expect(wrapper.vm.deliverabilityFormFields.map((field) => field.name)).toEqual([
            'deliveryTimeId',
            'minPurchase',
            'purchaseSteps',
            'maxPurchase',
        ]);
    });

    it('should set route meta module when component created', async () => {
        const wrapper = await createWrapper();
        wrapper.vm.setRouteMetaModule = jest.fn();

        wrapper.vm.createdComponent();
        expect(wrapper.vm.setRouteMetaModule).toHaveBeenCalled();
        expect(wrapper.vm.$route.meta.$module.color).toBe('var(--sw-color-module-green-default)');
        expect(wrapper.vm.$route.meta.$module.icon).toBe('regular-products');

        wrapper.vm.setRouteMetaModule.mockRestore();
    });

    it('should provide bulk-edit specific property empty-state copy', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.propertyFormFields[0].config.emptyStateTitle).toBe(
            'sw-bulk-edit.product.property.titleEmptyState',
        );
        expect(wrapper.vm.propertyFormFields[0].config.emptyStateDescription).toBe(
            'sw-bulk-edit.product.property.descriptionEmptyState',
        );
    });

    it('should disable processing button', async () => {
        const wrapper = await createWrapper();

        await wrapper.setData({
            isLoading: false,
            bulkEditProduct: {
                taxId: {
                    isChanged: false,
                },
                price: {
                    isChanged: false,
                },
                purchasePrices: {
                    isChanged: false,
                },
                listPrice: {
                    isChanged: false,
                },
            },
        });
        expect(wrapper.find('.sw-button-process').attributes('disabled') !== undefined).toBe(true);

        await wrapper.setData({
            isLoading: false,
            bulkEditProduct: {
                taxId: {
                    isChanged: true,
                },
                price: {
                    isChanged: true,
                },
                purchasePrices: {
                    isChanged: false,
                },
                listPrice: {
                    isChanged: false,
                },
            },
        });
        expect(wrapper.find('.sw-button-process').attributes('disabled')).toBeUndefined();
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should display the purchase price at the end of the prices card', async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        const priceFields = wrapper.findAll('.sw-bulk-edit-product-base__prices .sw-bulk-edit-change-field__container');

        expect(
            priceFields.map((field) => {
                return field.classes().find((className) => className.startsWith('sw-bulk-edit-change-field-'));
            }),
        ).toEqual([
            'sw-bulk-edit-change-field-taxId',
            'sw-bulk-edit-change-field-price',
            'sw-bulk-edit-change-field-listPrice',
            'sw-bulk-edit-change-field-regulationPrice',
            'sw-bulk-edit-change-field-purchasePrices',
        ]);
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the legacy prices card order.
    it.deprecated('v6.8.0.0')('should keep the legacy prices card order and tax labels', async () => {
        const wrapper = await createWrapper(
            {},
            {
                name: 'sw.bulk.edit.product',
                params: { parentId: 'null' },
            },
            {
                templateType: 'select',
                options: [
                    {
                        value: 'taxRate1',
                        label: 'Rate 1',
                        name: 'Rate 1',
                        taxRate: 7,
                    },
                ],
            },
        );
        await flushPromises();

        const priceFields = wrapper.findAll('.sw-bulk-edit-product-base__prices .sw-bulk-edit-change-field__container');

        expect(
            priceFields.map((field) =>
                field.classes().find((className) => className.startsWith('sw-bulk-edit-change-field-')),
            ),
        ).toEqual([
            'sw-bulk-edit-change-field-taxId',
            'sw-bulk-edit-change-field-price',
            'sw-bulk-edit-change-field-purchasePrices',
            'sw-bulk-edit-change-field-listPrice',
            'sw-bulk-edit-change-field-regulationPrice',
        ]);
        expect(wrapper.find('.sw-bulk-edit-change-field-taxId .sw-form-field-renderer__option').text()).toBe('Rate 1');
    });

    it('should get parent product when component created', async () => {
        const wrapper = await createWrapper(undefined, {
            name: 'sw.bulk.edit.product.save',
            params: {},
        });
        wrapper.vm.getParentProduct = jest.fn();

        wrapper.vm.createdComponent();
        expect(wrapper.vm.getParentProduct).toHaveBeenCalled();

        wrapper.vm.getParentProduct.mockRestore();
    });

    const dataProvider = [
        [
            true,
            'price',
            {
                currencyId: 'currencyId',
                gross: '1',
                net: '2',
            },
        ],
        [
            false,
            'purchasePrices',
            {
                currencyId: 'currencyId',
                gross: '1',
                net: '2',
            },
        ],
        [
            false,
            'price',
            [
                {
                    currencyId: 'currencyId',
                    gross: '1',
                    net: '2',
                },
            ],
        ],
        [true, 'price', true],
        [true, 'price', null],
    ];

    it.each(dataProvider)('should have set price to product when value is not boolean', async (isChanged, item, value) => {
        const wrapper = await createWrapper(undefined, {
            name: 'sw.bulk.edit.product.save',
            params: {
                parentId: 'pArEnT_ID',
                // includesDigital: '0'
            },
        });

        await wrapper.setData({
            isLoading: false,
            bulkEditProduct: {
                price: {
                    isChanged: isChanged,
                    value: null,
                },
            },
        });

        wrapper.vm.onChangePrices(item, value);
        wrapper.vm.createdComponent();
        expect(wrapper.vm.bulkEditProduct.price.isChanged).toBe(isChanged);
        expect(wrapper.vm.bulkEditProduct.price.value).toBeNull();

        let expected;
        if (value && typeof value !== 'boolean') {
            expected = Array.isArray(value) ? value : [value];
        }

        expect(wrapper.vm.product[item]).toEqual(expected);
    });

    it('should not be able to get parent product', async () => {
        const wrapper = await createWrapper(null);

        await wrapper.setData({
            $route: {
                params: {
                    parentId: 'null',
                },
            },
        });
        await wrapper.vm.getParentProduct();

        expect(wrapper.vm.parentProduct).toStrictEqual({});
    });

    it('should get parent product successful', async () => {
        const wrapper = await createWrapper(undefined, undefined, {
            productRepositoryMock: {
                create: jest.fn(() => ({
                    isNew: () => true,
                })),
                get: jest.fn(() => {
                    return Promise.resolve({
                        id: 'productId',
                        name: 'productName',
                    });
                }),
            },
        });

        await wrapper.vm.$router.push({
            name: 'sw.bulk.edit.product',
            params: { parentId: 'productId' },
        });
        await wrapper.vm.getParentProduct();

        expect(wrapper.vm.parentProductFrozen).toEqual(
            JSON.stringify({
                id: 'productId',
                name: 'productName',
                stock: null,
            }),
        );
        wrapper.vm.productRepository.get.mockRestore();
    });

    it('should get parent product failed', async () => {
        const wrapper = await createWrapper(
            {},
            {
                name: 'sw.bulk.edit.product',
                params: { parentId: 'failingProduct' },
            },
        );

        await wrapper.vm.getParentProduct();

        expect(wrapper.vm.parentProduct).toStrictEqual({});
        expect(wrapper.vm.parentProductFrozen).toBeNull();
    });

    it('should get preference units', async () => {
        const wrapper = await createWrapper();
        Shopware.Service('userConfigService').search.mockResolvedValue({
            data: {
                'measurement.preferenceUnits': {
                    length: 'cm',
                    weight: 'g',
                },
            },
        });

        await wrapper.vm.loadPreferenceUnits();

        expect(wrapper.vm.lengthUnit).toBe('cm');
        expect(wrapper.vm.weightUnit).toBe('g');
    });

    it('should not get preference units', async () => {
        const wrapper = await createWrapper();
        Shopware.Service('userConfigService').search.mockResolvedValue({ data: {} });

        await wrapper.vm.loadPreferenceUnits();

        expect(wrapper.vm.lengthUnit).toBe('mm');
        expect(wrapper.vm.weightUnit).toBe('kg');
    });

    /**
     * Removing sales channels via variant bulk edit silently did nothing for inheriting variants.
     * @regression
     * @see https://github.com/shopware/shopware/issues/10655
     */
    describe('removing sales channels of variants', () => {
        /** @regression */
        it('should flag the selected sales channel as removed for a variant', async () => {
            const wrapper = await createWrapper(undefined, {
                name: 'sw.bulk.edit.product.save',
                params: { parentId: 'parent_id', includesDigital: '0' },
            });

            await flushPromises();

            wrapper.vm.parentProductFrozen = JSON.stringify({
                id: 'parent_id',
                visibilities: [
                    { id: 'vis_1', productId: 'parent_id', salesChannelId: 'scn_1', visibility: 30 },
                    { id: 'vis_2', productId: 'parent_id', salesChannelId: 'scn_2', visibility: 30 },
                    { id: 'vis_3', productId: 'parent_id', salesChannelId: 'scn_3', visibility: 20 },
                ],
            });

            // In Remove mode the selector holds the channel(s) to remove — here scn_1.
            const change = {
                field: 'visibilities',
                type: 'remove',
                mappingReferenceField: 'salesChannelId',
                value: [{ id: 'vis_1', productId: 'parent_id', salesChannelId: 'scn_1', visibility: 30 }],
            };

            wrapper.vm.transformVariantVisibilityChange(change);

            // The change is handed to the dedicated handler path: type/value stay intact, the
            // removed channels come straight from the selection and the parent set is attached
            // as the fallback base for inheriting variants.
            expect(change.type).toBe('remove');
            expect(change.removedSalesChannelIds).toEqual(['scn_1']);
            expect(change.inheritedVisibilities).toEqual([
                { salesChannelId: 'scn_1', visibility: 30 },
                { salesChannelId: 'scn_2', visibility: 30 },
                { salesChannelId: 'scn_3', visibility: 20 },
            ]);
        });

        /** @regression */
        it('should flag every selected sales channel as removed for a variant', async () => {
            const wrapper = await createWrapper(undefined, {
                name: 'sw.bulk.edit.product.save',
                params: { parentId: 'parent_id', includesDigital: '0' },
            });

            await flushPromises();

            wrapper.vm.parentProductFrozen = JSON.stringify({
                id: 'parent_id',
                visibilities: [
                    { id: 'vis_1', salesChannelId: 'scn_1', visibility: 30 },
                    { id: 'vis_2', salesChannelId: 'scn_2', visibility: 30 },
                    { id: 'vis_3', salesChannelId: 'scn_3', visibility: 20 },
                ],
            });

            // The user selected scn_1 and scn_3 to be removed.
            const change = {
                field: 'visibilities',
                type: 'remove',
                mappingReferenceField: 'salesChannelId',
                value: [
                    { id: 'vis_1', salesChannelId: 'scn_1', visibility: 30 },
                    { id: 'vis_3', salesChannelId: 'scn_3', visibility: 20 },
                ],
            };

            wrapper.vm.transformVariantVisibilityChange(change);

            expect(change.removedSalesChannelIds).toEqual(['scn_1', 'scn_3']);
            expect(change.inheritedVisibilities).toEqual([
                { salesChannelId: 'scn_1', visibility: 30 },
                { salesChannelId: 'scn_2', visibility: 30 },
                { salesChannelId: 'scn_3', visibility: 20 },
            ]);
        });

        /** @regression */
        it('should flag the removed sales channels via onProcessData', async () => {
            const wrapper = await createWrapper(undefined, {
                name: 'sw.bulk.edit.product.save',
                params: { parentId: 'parent_id', includesDigital: '0' },
            });

            await flushPromises();

            wrapper.vm.parentProductFrozen = JSON.stringify({
                id: 'parent_id',
                visibilities: [
                    { id: 'vis_1', productId: 'parent_id', salesChannelId: 'scn_1', visibility: 30 },
                    { id: 'vis_2', productId: 'parent_id', salesChannelId: 'scn_2', visibility: 30 },
                ],
            });

            wrapper.vm.bulkEditProduct.visibilities = {
                isChanged: true,
                type: 'remove',
                value: [{ id: 'vis_1', productId: 'parent_id', salesChannelId: 'scn_1', visibility: 30 }],
                isInherited: false,
            };
            wrapper.vm.product.visibilities = wrapper.vm.bulkEditProduct.visibilities.value;

            wrapper.vm.onProcessData();

            const visibilityChange = wrapper.vm.bulkEditSelected.find((entry) => entry.field === 'visibilities');
            expect(visibilityChange).toBeDefined();
            expect(visibilityChange.type).toBe('remove');
            expect(visibilityChange.mappingReferenceField).toBe('salesChannelId');
            expect(visibilityChange.removedSalesChannelIds).toEqual(['scn_1']);
            expect(visibilityChange.inheritedVisibilities).toEqual([
                { salesChannelId: 'scn_1', visibility: 30 },
                { salesChannelId: 'scn_2', visibility: 30 },
            ]);
        });
    });

    it('should NOT flag a parent bulk edit visibility remove (non-variant path)', async () => {
        // parentId 'null' marks a parent (non-variant) bulk edit, so isChild() is false.
        const wrapper = await createWrapper(undefined, {
            name: 'sw.bulk.edit.product.save',
            params: { parentId: 'null', includesDigital: '0' },
        });

        await flushPromises();

        wrapper.vm.bulkEditProduct.visibilities = {
            isChanged: true,
            type: 'remove',
            value: [{ id: 'vis_1', salesChannelId: 'scn_1', visibility: 30 }],
        };
        wrapper.vm.product.visibilities = wrapper.vm.bulkEditProduct.visibilities.value;

        wrapper.vm.onProcessData();

        // Parent bulk edit path keeps the standard REMOVE semantics — the transform only
        // applies to variant (child) edits, so no per-variant flags are attached.
        const visibilityChange = wrapper.vm.bulkEditSelected.find((entry) => entry.field === 'visibilities');
        expect(visibilityChange.type).toBe('remove');
        expect(visibilityChange.removedSalesChannelIds).toBeUndefined();
        expect(visibilityChange.inheritedVisibilities).toBeUndefined();
    });

    it('should flag nothing to remove when the variant field stays inherited', async () => {
        const wrapper = await createWrapper(undefined, {
            name: 'sw.bulk.edit.product.save',
            params: { parentId: 'parent_id', includesDigital: '0' },
        });

        await flushPromises();

        wrapper.vm.parentProductFrozen = JSON.stringify({
            id: 'parent_id',
            visibilities: [{ id: 'vis_1', salesChannelId: 'scn_1', visibility: 30 }],
        });

        // Field left inherited → value is null, nothing is selected for removal.
        const change = {
            field: 'visibilities',
            type: 'remove',
            mappingReferenceField: 'salesChannelId',
            value: null,
        };

        wrapper.vm.transformVariantVisibilityChange(change);

        // No removed channels → the handler leaves every variant untouched.
        expect(change.removedSalesChannelIds).toEqual([]);
        expect(change.addedVisibilities).toEqual([]);
        expect(change.inheritedVisibilities).toEqual([{ salesChannelId: 'scn_1', visibility: 30 }]);
    });

    /**
     * Adding a sales channel via variant bulk edit dropped the rest of the inherited visibilities.
     * @regression
     * @see https://github.com/shopware/shopware/pull/16324
     */
    describe('adding sales channels to variants', () => {
        /** @regression */
        it('should flag the selected sales channels as added for a variant', async () => {
            const wrapper = await createWrapper(undefined, {
                name: 'sw.bulk.edit.product.save',
                params: { parentId: 'parent_id', includesDigital: '0' },
            });

            await flushPromises();

            wrapper.vm.parentProductFrozen = JSON.stringify({
                id: 'parent_id',
                visibilities: [
                    { id: 'vis_1', salesChannelId: 'scn_1', visibility: 30 },
                    { id: 'vis_2', salesChannelId: 'scn_2', visibility: 30 },
                ],
            });

            // In Add mode the selector holds the channel(s) to add — here scn_3.
            const change = {
                field: 'visibilities',
                type: 'add',
                mappingReferenceField: 'salesChannelId',
                value: [{ id: 'vis_x', salesChannelId: 'scn_3', visibility: 20 }],
            };

            wrapper.vm.transformVariantVisibilityChange(change);

            expect(change.type).toBe('add');
            expect(change.removedSalesChannelIds).toEqual([]);
            expect(change.addedVisibilities).toEqual([{ salesChannelId: 'scn_3', visibility: 20 }]);
            // The inherited set is attached so the handler keeps scn_1/scn_2 when materializing.
            expect(change.inheritedVisibilities).toEqual([
                { salesChannelId: 'scn_1', visibility: 30 },
                { salesChannelId: 'scn_2', visibility: 30 },
            ]);
        });

        /** @regression */
        it('should flag added sales channels via onProcessData', async () => {
            const wrapper = await createWrapper(undefined, {
                name: 'sw.bulk.edit.product.save',
                params: { parentId: 'parent_id', includesDigital: '0' },
            });

            await flushPromises();

            wrapper.vm.parentProductFrozen = JSON.stringify({
                id: 'parent_id',
                visibilities: [
                    { id: 'vis_1', productId: 'parent_id', salesChannelId: 'scn_1', visibility: 30 },
                    { id: 'vis_2', productId: 'parent_id', salesChannelId: 'scn_2', visibility: 30 },
                ],
            });

            wrapper.vm.bulkEditProduct.visibilities = {
                isChanged: true,
                type: 'add',
                value: [{ id: 'vis_x', productId: 'parent_id', salesChannelId: 'scn_3', visibility: 20 }],
                isInherited: false,
            };
            wrapper.vm.product.visibilities = wrapper.vm.bulkEditProduct.visibilities.value;

            wrapper.vm.onProcessData();

            const visibilityChange = wrapper.vm.bulkEditSelected.find((entry) => entry.field === 'visibilities');
            expect(visibilityChange).toBeDefined();
            expect(visibilityChange.type).toBe('add');
            expect(visibilityChange.addedVisibilities).toEqual([{ salesChannelId: 'scn_3', visibility: 20 }]);
            expect(visibilityChange.inheritedVisibilities).toEqual([
                { salesChannelId: 'scn_1', visibility: 30 },
                { salesChannelId: 'scn_2', visibility: 30 },
            ]);
        });
    });

    async function submitPropertiesChange(wrapper, changeTypeOption) {
        bulkEditMock.mockClear();

        const propertiesField = wrapper.find('.sw-bulk-edit-change-field-properties');
        await propertiesField.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await flushPromises();

        await propertiesField.find('.sw-select__selection').trigger('click');
        await flushPromises();

        const changeTypeOptionElement = new DOMWrapper(document.body).get(
            `.sw-select-result-list__item-list .sw-select-option--${changeTypeOption}`,
        );
        await changeTypeOptionElement.trigger('click');
        await flushPromises();

        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');
        await flushPromises();

        await wrapper.find('.footer-right button').trigger('click');
        await flushPromises();

        expect(bulkEditMock).toHaveBeenCalledTimes(1);

        return bulkEditMock.mock.lastCall[1].find((change) => change.field === 'properties');
    }

    function createProductRepositoryMock() {
        return {
            create: () => ({ isNew: () => true }),
            get: () =>
                Promise.resolve({
                    id: 'parent_id',
                    properties: [
                        { id: 'option_parent_1' },
                        { id: 'option_parent_2' },
                    ],
                }),
        };
    }

    it.each([
        // The change type options are overwrite (0), clear (1), add (2), remove (3).
        [
            'a variant add',
            'parent_id',
            2,
            'add',
            ['option_parent_1', 'option_parent_2'],
        ],
        [
            'a variant remove',
            'parent_id',
            3,
            'remove',
            ['option_parent_1', 'option_parent_2'],
        ],
        [
            'a variant overwrite',
            'parent_id',
            0,
            'overwrite',
            undefined,
        ],
        [
            'a parent add',
            'null',
            2,
            'add',
            undefined,
        ],
    ])('should send the parent properties as inherited ids only for %s', async (_, parentId, option, type, expected) => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['variant_1'];

        const wrapper = await createWrapper(
            undefined,
            {
                name: 'sw.bulk.edit.product',
                params: { parentId, includesDigital: '0' },
            },
            { productRepositoryMock: createProductRepositoryMock() },
        );
        await flushPromises();

        const propertyChange = await submitPropertiesChange(wrapper, option);

        expect(propertyChange.type).toBe(type);
        expect(propertyChange.inheritedReferenceIds).toEqual(expected);
    });

    it.each([
        ['add', 2, { addedReferenceIds: ['option_new'], removedReferenceIds: [] }],
        ['remove', 3, { addedReferenceIds: [], removedReferenceIds: ['option_new'] }],
    ])('should send the selected properties as %s ids for variants', async (_, option, expected) => {
        const { EntityCollection } = Shopware.Data;
        Shopware.Store.get('swBulkEdit').selectedIds = ['variant_1'];

        const wrapper = await createWrapper(
            undefined,
            {
                name: 'sw.bulk.edit.product',
                params: { parentId: 'parent_id', includesDigital: '0' },
            },
            {
                productRepositoryMock: {
                    get: () =>
                        Promise.resolve({
                            id: 'parent_id',
                            properties: new EntityCollection(
                                '/property-group-option',
                                'property_group_option',
                                Shopware.Context.api,
                                null,
                                [{ id: 'option_parent_1' }],
                            ),
                        }),
                },
            },
        );
        await flushPromises();

        const propertiesField = wrapper.find('.sw-bulk-edit-change-field-properties');
        propertiesField.findComponent({ name: 'sw-inheritance-switch' }).vm.$emit('inheritance-remove');
        await flushPromises();

        // sw-product-properties writes the selected options to the product in the store.
        Shopware.Store.get('swProductDetail').product.properties.add({ id: 'option_new' });

        const propertyChange = await submitPropertiesChange(wrapper, option);

        expect([...propertyChange.addedReferenceIds]).toEqual(expected.addedReferenceIds);
        expect([...propertyChange.removedReferenceIds]).toEqual(expected.removedReferenceIds);
        expect([...propertyChange.inheritedReferenceIds]).toEqual(['option_parent_1']);
    });

    it('should save preference units', async () => {
        const wrapper = await createWrapper();

        await wrapper.setData({
            lengthUnit: 'cm',
            weightUnit: 'g',
            preferenceUnits: {
                length: 'mm',
                weight: 'kg',
            },
        });

        await wrapper.vm.savePreferenceUnits();

        expect(Shopware.Service('userConfigService').upsert).toHaveBeenCalledWith({
            'measurement.preferenceUnits': {
                length: 'cm',
                weight: 'g',
            },
        });
    });
});
