/**
 * @sw-package inventory
 */
import { mount } from '@vue/test-utils';
import { deprecations } from 'test/_helper_/deprecations';

type SelectOption = { label: string; value: string };

async function createWrapper(fieldName: string, fieldType: string) {
    return mount(await wrapTestComponent('sw-product-stream-value', { sync: true }), {
        props: {
            fieldName,
            condition: { type: 'equals', value: undefined },
            definition: {
                entity: '',
                getField: () => ({ type: fieldType }),
                isJsonField: () => false,
                filterProperties: () => ({}),
            },
        },
        global: {
            provide: {
                repositoryFactory: { create: () => ({ search: () => Promise.resolve() }) },
                conditionDataProviderService: { getOperatorSet: () => [], allowedJsonAccessors: {} },
                productCustomFields: {},
                productTypes: ['physical', 'digital'],
            },
            stubs: {
                'sw-single-select': {
                    props: ['options'],
                    template: '<div class="sw-single-select"></div>',
                },
                'sw-container': true,
                'sw-loader': true,
            },
        },
    });
}

function optionsOf(wrapper: Awaited<ReturnType<typeof createWrapper>>, ref: string): SelectOption[] {
    return wrapper.findComponent({ ref }).props('options') as SelectOption[];
}

describe('sw-product-stream-value product type', () => {
    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should offer the product types for the type field', async () => {
        const wrapper = await createWrapper('type', 'string');

        expect(optionsOf(wrapper, 'product-stream-type-options').map(({ value }) => value)).toEqual([
            'physical',
            'digital',
        ]);
    });

    /**
     * @deprecated tag:v6.8.0 - Test will be removed together with `productStateOptions`.
     * @characterization
     */
    it.deprecated('v6.8.0.0')('should offer the product states for the states field', async () => {
        const wrapper = await createWrapper('states', 'json_list');

        expect(optionsOf(wrapper, 'product-stream-state-options').map(({ value }) => value)).toEqual([
            'is-physical',
            'is-download',
        ]);
        expect(deprecations).not.toHaveTriggered('sw-product-stream-value.productStateOptions is deprecated');
    });

    describe('core use of the deprecated productStateOptions member', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-stream-value');
        });

        /**
         * @deprecated tag:v6.8.0 - Test will be removed together with `productStateOptions`.
         * @characterization
         */
        it.deprecated('v6.8.0.0')('offers the options of an override of productStateOptions', async () => {
            const options = [{ label: 'Custom', value: 'is-custom' }];
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-stream-value', {
                    computed: {
                        productStateOptions() {
                            return options;
                        },
                    },
                });
            });

            const wrapper = await createWrapper('states', 'json_list');

            expect(optionsOf(wrapper, 'product-stream-state-options')).toEqual(options);
            expect(deprecations).not.toHaveTriggered('sw-product-stream-value.productStateOptions is deprecated');
        });
    });
});
