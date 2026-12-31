/* eslint-disable sw-test-rules/test-file-max-lines-warning */

/**
 * @sw-package inventory
 */
import { flushPromises, mount } from '@vue/test-utils';
import { deprecations } from 'test/_helper_/deprecations';
import { nextTick } from 'vue';
import { MtTextField } from '@shopware-ag/meteor-component-library';

const packagingItemClassName = [
    '.sw-product-packaging-form__purchase-unit-field',
    '.sw-select-product__select_unit',
    '.sw-product-packaging-form__pack-unit-field',
    '.sw-product-packaging-form__pack-unit-plural-field',
    '.sw-product-packaging-form__reference-unit-field',
];

function createEntityCollection(entities = []) {
    return new Shopware.Data.EntityCollection('collection', 'collection', {}, null, entities);
}

function createProductRepositoryOptions(productRepositoryGet) {
    return {
        repositoryFactoryCreate: (entity) => {
            if (entity !== 'product') {
                return null;
            }

            return {
                get: productRepositoryGet,
                search: jest.fn(),
            };
        },
    };
}

function createTranslatedCustomField({ name, type, customFieldType, inputType, label }) {
    return {
        name,
        type,
        config: {
            componentName: 'sw-field',
            customFieldType,
            type: inputType,
            label: {
                'en-GB': label,
                'de-DE': label,
            },
        },
    };
}

function createTranslatedTextField(name = 'custom_test_text', label = 'Text example') {
    return createTranslatedCustomField({
        name,
        type: 'text',
        customFieldType: 'text',
        inputType: 'text',
        label,
    });
}

function createTranslatedCheckboxField(name = 'custom_test_checkbox', label = 'Checkbox example') {
    return createTranslatedCustomField({
        name,
        type: 'bool',
        customFieldType: 'checkbox',
        inputType: 'checkbox',
        label,
    });
}

function createCustomFieldSets(customFields) {
    return createEntityCollection([
        {
            id: 'set-1',
            name: 'product_specs',
            position: 1,
            config: {
                label: {
                    'en-GB': 'Specifications',
                    'de-DE': 'Spezifikationen',
                },
            },
            customFields,
        },
    ]);
}

function createProductEntity({ id = 'product-id', customFields = null, translatedCustomFields = {} } = {}) {
    return {
        id,
        isNew: () => false,
        getEntityName: () => 'product',
        customFields,
        translated: {
            customFields: translatedCustomFields,
        },
        customFieldSetSelectionActive: null,
        customFieldSets: createEntityCollection(),
    };
}

async function withTranslatedLanguageContext(
    { languageId = 'de-DE', systemLanguageId = 'en-GB', parentId = 'en-GB' } = {},
    callback,
) {
    const previousLanguageId = Shopware.Context.api.languageId;
    const previousSystemLanguageId = Shopware.Context.api.systemLanguageId;
    const previousLanguage = Shopware.Store.get('context').api.language;

    Shopware.Context.api.languageId = languageId;
    Shopware.Context.api.systemLanguageId = systemLanguageId;
    Shopware.Store.get('context').api.language = {
        id: languageId,
        parentId,
    };

    try {
        await callback();
    } finally {
        Shopware.Store.get('context').api.language = previousLanguage;
        Shopware.Context.api.languageId = previousLanguageId;
        Shopware.Context.api.systemLanguageId = previousSystemLanguageId;
    }
}

function setupCustomFieldSpecificationState({ product, parentProduct = {}, customFieldSets }) {
    const store = Shopware.Store.get('swProductDetail');

    store.product = product;
    store.parentProduct = parentProduct;
    store.customFieldSets = customFieldSets;
}

async function createWrapper(privileges = [], options = {}) {
    const { renderRealCustomFieldRenderer = false, repositoryFactoryCreate } = options;

    const stubs = {
        'mt-card': {
            template: '<div class="mt-card"><slot></slot></div>',
        },
        'sw-product-measurement-form': await wrapTestComponent('sw-product-measurement-form', { sync: true }),
        'sw-product-packaging-form': await wrapTestComponent('sw-product-packaging-form', { sync: true }),
        'sw-product-properties': true,
        'sw-product-feature-set-form': true,
        'sw-custom-field-set-renderer': renderRealCustomFieldRenderer
            ? await wrapTestComponent('sw-custom-field-set-renderer', { sync: true })
            : true,
        'sw-container': await wrapTestComponent('sw-container'),
        'sw-inherit-wrapper': await wrapTestComponent('sw-inherit-wrapper', { sync: true }),
        'sw-text-field': true,
        'sw-text-editor': true,
        'sw-entity-single-select': true,
        'sw-skeleton': true,
        'sw-help-text': true,
        'sw-inheritance-switch': true,
        'mt-unit-field': true,
        'i18n-t': {
            template: '<div class="i18n-stub"><slot></slot></div>',
        },
        'sw-internal-link': true,
    };

    if (renderRealCustomFieldRenderer) {
        Object.assign(stubs, {
            'sw-label': await wrapTestComponent('sw-label'),
            'sw-tabs': await wrapTestComponent('sw-tabs'),
            'sw-tabs-deprecated': await wrapTestComponent('sw-tabs-deprecated', { sync: true }),
            'sw-tabs-item': await wrapTestComponent('sw-tabs-item'),
            'sw-form-field-renderer': await wrapTestComponent('sw-form-field-renderer', { sync: true }),
            'sw-text-field': await wrapTestComponent('sw-text-field'),
            'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
            'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
            'sw-number-field': await wrapTestComponent('sw-number-field'),
            'sw-number-field-deprecated': await wrapTestComponent('sw-number-field-deprecated', { sync: true }),
            'sw-checkbox-field': await wrapTestComponent('sw-checkbox-field'),
            'sw-checkbox-field-deprecated': await wrapTestComponent('sw-checkbox-field-deprecated', { sync: true }),
            'sw-entity-multi-select': true,
            'sw-block-field': await wrapTestComponent('sw-block-field', { sync: true }),
            'sw-base-field': await wrapTestComponent('sw-base-field', { sync: true }),
            'sw-field-error': await wrapTestComponent('sw-field-error'),
            'sw-single-select': await wrapTestComponent('sw-single-select'),
            'sw-multi-select': await wrapTestComponent('sw-multi-select'),
            'sw-select-base': await wrapTestComponent('sw-select-base'),
            'sw-select-result-list': await wrapTestComponent('sw-select-result-list'),
            'sw-select-result': await wrapTestComponent('sw-select-result'),
            'sw-select-selection-list': await wrapTestComponent('sw-select-selection-list'),
            'sw-popover': await wrapTestComponent('sw-popover'),
            'sw-popover-deprecated': await wrapTestComponent('sw-popover-deprecated', { sync: true }),
            'sw-highlight-text': await wrapTestComponent('sw-highlight-text'),
            'sw-media-field': await wrapTestComponent('sw-media-field'),
            'sw-media-media-item': await wrapTestComponent('sw-media-media-item'),
            'sw-media-base-item': await wrapTestComponent('sw-media-base-item'),
            'sw-media-preview-v2': await wrapTestComponent('sw-media-preview-v2'),
            'sw-colorpicker-deprecated': await wrapTestComponent('sw-text-field-deprecated'),
            'sw-upload-listener': true,
            'sw-simple-search-field': true,
            'sw-loader': true,
            'mt-datepicker': MtTextField,
            'sw-text-editor': {
                props: ['value'],
                template: '<input type="text" :value="value" @change="$emit(\'update:value\', $event.target.value)"/>',
            },
            'sw-skeleton': await wrapTestComponent('sw-skeleton'),
            'sw-skeleton-bar': await wrapTestComponent('sw-skeleton-bar'),
            'sw-switch-field-deprecated': await wrapTestComponent('sw-switch-field-deprecated'),
            'sw-button-process': true,
            'sw-media-collapse': true,
            'mt-tabs': true,
            'sw-extension-component-section': true,
            'router-link': true,
            'sw-field-copyable': true,
            'sw-ai-copilot-badge': true,
            'mt-skeleton-bar': true,
            'sw-skeleton-bar-deprecated': true,
            'mt-floating-ui': true,
            'sw-color-badge': true,
            'sw-media-upload-v2': true,
            'sw-pagination': true,
            'sw-context-menu-item': true,
            'sw-media-modal-replace': true,
            'sw-media-modal-delete': true,
            'sw-media-modal-move': true,
            'sw-media-modal-v2': true,
            'sw-context-button': true,
            'sw-product-variant-info': true,
            'sw-app-action-button': true,
            'sw-time-ago': true,
        });
    }

    return mount(
        await wrapTestComponent('sw-product-detail-specifications', {
            sync: true,
        }),
        {
            global: {
                provide: {
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier);
                        },
                    },
                    repositoryFactory: {
                        create: (entity) => {
                            const overriddenRepository = repositoryFactoryCreate?.(entity);

                            if (overriddenRepository) {
                                return overriddenRepository;
                            }

                            return {
                                get: jest.fn(() => Promise.resolve({})),
                                search: jest.fn(() => Promise.resolve([])),
                            };
                        },
                    },
                    validationService: {},
                    mediaService: {},
                    systemConfigApiService: {
                        getValues: () => Promise.resolve({}),
                    },
                },
                stubs,
            },
        },
    );
}

describe('src/module/sw-product/view/sw-product-detail-specifications', () => {
    beforeEach(async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.$reset();
        store.product = {
            isNew: () => false,
        };
        if (!Shopware.Feature.isActive('v6.8.0.0')) {
            store.creationStates = 'is-physical';
        }
        store.creationType = 'physical';
        Shopware.Store.get('swProductDetail').customFieldSets = [];
    });

    it('should show item fields in Selling Packaging card', async () => {
        const wrapper = await createWrapper();

        // expect the some item fields in Packaging is not hidden by css display none
        packagingItemClassName.forEach((item) => {
            const inheritedField = wrapper.find('.sw-inherit-wrapper');

            if (!inheritedField.find(item).exists()) {
                return;
            }

            expect(inheritedField.attributes().style).toBeFalsy();
        });
    });

    it('should show Properties card', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('sw-product-properties-stub').attributes().style).toBeFalsy();
    });

    it('should show Essential Characteristics card', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-product-detail-specification__essential-characteristics').attributes().style).toBeFalsy();
    });

    it('should show Custom Fields card when custom fields set length is greater than 0', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').customFieldSets = [
            {
                customFields: [1, 2],
            },
        ];
        await nextTick();

        expect(wrapper.find('.sw-product-detail-specification__custom-fields').attributes().style).toBeFalsy();
    });

    /**
     * The advanced mode switch is gone, so stored advanced mode settings must not hide anything.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     * @deprecated tag:v6.8.0 - Test will be removed together with the `advancedModeSetting` and `modeSettings` store state.
     */
    it.deprecated('v6.8.0.0')('shows all cards although the stored advanced mode settings hide them', async () => {
        const wrapper = await createWrapper();

        const store = Shopware.Store.get('swProductDetail');
        store.customFieldSets = [{ customFields: [1, 2] }];
        store.advancedModeSetting = { value: { advancedMode: { enabled: false } } };
        store.modeSettings = [];
        await nextTick();

        expect(wrapper.find('.sw-product-detail-specification__measurement').exists()).toBe(true);
        expect(wrapper.find('.sw-product-detail-specification__selling-packaging').exists()).toBe(true);
        [
            'sw-product-properties-stub',
            '.sw-product-detail-specification__essential-characteristics',
            '.sw-product-detail-specification__custom-fields',
        ].forEach((selector) => {
            expect(wrapper.get(selector).attributes().style).toBeFalsy();
        });
    });

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
     */
    it.deprecated('v6.8.0.0')('reports `showModeSetting` as deprecated', async () => {
        const wrapper = await createWrapper();

        // eslint-disable-next-line sw-test-rules/no-vm-access -- reading the deprecated computed directly is what reports it
        expect(wrapper.vm.showModeSetting).toBe(true);

        expect(deprecations).toHaveTriggered(
            'sw-product-detail-specifications.showModeSetting is deprecated. Will be removed without replacement.',
        );
    });

    /**
     * @characterization
     * @deprecated tag:v6.9.0 - Test will be removed together with `showProductCard()`.
     */
    it.deprecated('v6.9.0.0')('reports `showProductCard()` as deprecated', async () => {
        const wrapper = await createWrapper();

        // eslint-disable-next-line sw-test-rules/no-vm-access -- calling the deprecated method directly is what reports it
        expect(wrapper.vm.showProductCard('measurement')).toBe(true);

        expect(deprecations).toHaveTriggered(
            'sw-product-detail-specifications.showProductCard() is deprecated. Will be removed without replacement.',
        );
    });

    describe('core use of the deprecated advanced mode members', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-detail-specifications');
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
         */
        it.deprecated('v6.8.0.0')('hides the packaging fields that an override of `showModeSetting` hides', async () => {
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-detail-specifications', {
                    computed: {
                        showModeSetting() {
                            return false;
                        },
                    },
                });
            });

            const wrapper = await createWrapper();
            await flushPromises();

            expect(wrapper.get('.sw-product-packaging-form .sw-inherit-wrapper').attributes().style).toBe('display: none;');
        });

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed together with `showProductCard()`.
         */
        it.deprecated('v6.9.0.0')('hides the cards that an override of `showProductCard()` hides', async () => {
            Shopware.Feature.silence('V6_9_0_0', () => {
                Shopware.Component.override('sw-product-detail-specifications', {
                    methods: {
                        showProductCard(key) {
                            return !['measurement', 'properties', 'custom_fields'].includes(key);
                        },
                    },
                });
            });

            const wrapper = await createWrapper();
            Shopware.Store.get('swProductDetail').customFieldSets = [{ customFields: [1, 2] }];
            await flushPromises();

            expect(wrapper.find('.sw-product-detail-specification__measurement').exists()).toBe(false);
            expect(wrapper.find('.sw-product-detail-specification__selling-packaging').exists()).toBe(true);
            expect(wrapper.get('sw-product-properties-stub').attributes().style).toBe('display: none;');
            expect(wrapper.get('.sw-product-detail-specification__custom-fields').attributes().style).toBe('display: none;');
            expect(
                wrapper.get('.sw-product-detail-specification__essential-characteristics').attributes().style,
            ).toBeFalsy();
        });
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     */
    it.activeFeatureFlags(['v6.9.0.0'])('shows every card of a physical product', async () => {
        const wrapper = await createWrapper();
        Shopware.Store.get('swProductDetail').customFieldSets = [{ customFields: [1, 2] }];
        await flushPromises();

        expect(wrapper.find('.sw-product-detail-specification__measurement').exists()).toBe(true);
        expect(wrapper.find('.sw-product-detail-specification__selling-packaging').exists()).toBe(true);
        [
            'sw-product-properties-stub',
            '.sw-product-detail-specification__essential-characteristics',
            '.sw-product-detail-specification__custom-fields',
        ].forEach((selector) => {
            expect(wrapper.get(selector).attributes().style).toBeFalsy();
        });
    });

    it('should not show Custom Fields card when custom fields length is smaller than 1', async () => {
        const wrapper = await createWrapper();

        await flushPromises();

        const customFieldsLength = wrapper.vm.customFieldSets.length;
        expect(customFieldsLength).toBe(0);

        const cardElement = wrapper.find('.sw-product-detail-specification__custom-fields');
        const cardStyles = cardElement.attributes('style');

        expect(cardStyles).toBe('display: none;');
    });

    /** @characterization */
    it('should show Selling Packaging card for a physical product', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            isNew: () => false,
            type: 'physical',
        };

        await flushPromises();

        expect(wrapper.find('.sw-product-detail-specification__selling-packaging').exists()).toBe(true);
    });

    /** @characterization */
    it('should not show Selling Packaging and Measurement cards for a digital product', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            isNew: () => false,
            type: 'digital',
        };

        await flushPromises();

        expect(wrapper.find('.sw-product-detail-specification__selling-packaging').exists()).toBe(false);
        expect(wrapper.find('.sw-product-detail-specification__measurement').exists()).toBe(false);
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with `productStates`.
    it.deprecated('v6.8.0.0')(
        'should not show Selling Packaging card when product states includes is-download',
        async () => {
            const wrapper = await createWrapper();

            Shopware.Store.get('swProductDetail').product = {
                isNew: () => false,
                states: ['is-download'],
            };

            await flushPromises();

            const cardElement = wrapper.find('.sw-product-detail-specification__selling-packaging');

            expect(cardElement.exists()).toBeFalsy();
        },
    );

    // @deprecated tag:v6.8.0 - Test will be removed together with `productStates`.
    it.deprecated('v6.8.0.0')('should not show Measurement card when product states includes is-download', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            isNew: () => false,
            states: ['is-download'],
        };

        await flushPromises();

        const cardElement = wrapper.find('.sw-product-detail-specification__measurement');

        expect(cardElement.exists()).toBeFalsy();
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the Measurement card of a physical product', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            isNew: () => false,
            type: 'physical',
        };

        await flushPromises();

        expect(wrapper.find('.sw-product-detail-specification__measurement').exists()).toBe(true);
    });

    describe('core use of the deprecated productStates member', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-detail-specifications');
        });

        /**
         * @deprecated tag:v6.8.0 - Test will be removed together with `productStates`.
         * @characterization
         */
        it.deprecated('v6.8.0.0')('hides the Measurement card from an override of productStates', async () => {
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-detail-specifications', {
                    computed: {
                        productStates() {
                            return ['is-download'];
                        },
                    },
                });
            });

            const wrapper = await createWrapper();
            await flushPromises();

            expect(wrapper.find('.sw-product-detail-specification__measurement').exists()).toBe(false);
            expect(deprecations).not.toHaveTriggered('sw-product-detail-specifications.productStates is deprecated');
        });
    });

    /**
     * Custom field inheritance controls were wrong in root languages.
     * @regression
     * @see https://github.com/shopware/shopware/pull/15905
     */
    describe('custom field inheritance in root languages', () => {
        /**
         * A checkbox custom field showed an inheritance icon in the root language.
         * @regression
         */
        it('should hide custom field inheritance controls for a root language on the specifications page', async () => {
            const productRepositoryGet = jest.fn();

            await withTranslatedLanguageContext(
                {
                    languageId: 'en-GB',
                    systemLanguageId: 'en-GB',
                    parentId: null,
                },
                async () => {
                    setupCustomFieldSpecificationState({
                        product: createProductEntity({
                            customFields: {
                                custom_test_text: 'English value',
                                custom_test_checkbox: true,
                            },
                            translatedCustomFields: {
                                custom_test_text: 'English value',
                                custom_test_checkbox: true,
                            },
                        }),
                        parentProduct: {},
                        customFieldSets: createCustomFieldSets([
                            createTranslatedTextField(),
                            createTranslatedCheckboxField(),
                        ]),
                    });

                    const wrapper = await createWrapper([], {
                        renderRealCustomFieldRenderer: true,
                        ...createProductRepositoryOptions(productRepositoryGet),
                    });

                    await flushPromises();

                    expect(
                        wrapper.find('.sw-form-field-renderer-field__custom_test_text .mt-inheritance-switch').exists(),
                    ).toBe(false);
                    expect(
                        wrapper.find('.sw-form-field-renderer-field__custom_test_checkbox .mt-inheritance-switch').exists(),
                    ).toBe(false);
                    expect(productRepositoryGet).not.toHaveBeenCalled();
                },
            );
        });

        /**
         * Translated custom fields showed no inheritance UI in a non-system root language.
         * @regression
         */
        it('should show inherited custom field controls for a non-system root language on the specifications page', async () => {
            const productRepositoryGet = jest.fn(() =>
                Promise.resolve({
                    customFields: {
                        custom_test_text: 'English value',
                        custom_test_checkbox: true,
                    },
                }),
            );

            await withTranslatedLanguageContext(
                {
                    languageId: 'de-DE',
                    systemLanguageId: 'en-GB',
                    parentId: null,
                },
                async () => {
                    setupCustomFieldSpecificationState({
                        product: createProductEntity({
                            customFields: {
                                custom_test_text: null,
                                custom_test_checkbox: null,
                            },
                            translatedCustomFields: {},
                        }),
                        parentProduct: {},
                        customFieldSets: createCustomFieldSets([
                            createTranslatedTextField(),
                            createTranslatedCheckboxField(),
                        ]),
                    });

                    const wrapper = await createWrapper([], {
                        renderRealCustomFieldRenderer: true,
                        ...createProductRepositoryOptions(productRepositoryGet),
                    });

                    await flushPromises();

                    const textInheritanceSwitch = wrapper.find(
                        '.sw-form-field-renderer-field__custom_test_text .mt-inheritance-switch',
                    );
                    const checkboxInheritanceSwitch = wrapper.find(
                        '.sw-form-field-renderer-field__custom_test_checkbox .mt-inheritance-switch',
                    );
                    const textField = wrapper.find('.sw-form-field-renderer-field__custom_test_text input[type="text"]');
                    const checkboxField = wrapper.find(
                        '.sw-form-field-renderer-field__custom_test_checkbox input[type="checkbox"]',
                    );

                    expect(textInheritanceSwitch.exists()).toBe(true);
                    expect(checkboxInheritanceSwitch.exists()).toBe(true);
                    expect(textInheritanceSwitch.attributes('aria-label')).toBe('Unlink inheritance');
                    expect(checkboxInheritanceSwitch.attributes('aria-label')).toBe('Unlink inheritance');
                    expect(textField.element.value).toBe('English value');
                    expect(textField.attributes('disabled')).toBeDefined();
                    expect(checkboxField.element.checked).toBe(true);
                    expect(checkboxField.attributes('disabled')).toBeDefined();
                    expect(productRepositoryGet).toHaveBeenCalledTimes(1);
                },
            );
        });
    });
});
