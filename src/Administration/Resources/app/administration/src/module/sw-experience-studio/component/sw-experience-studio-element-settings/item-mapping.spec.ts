import { mount } from '@vue/test-utils';
import type { Component } from 'vue';
import elementSettingsComponent from './index';

const computed = (elementSettingsComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> })
    .computed;

describe('element settings for an element inside a repeated slot', () => {
    it('reports only the mapped properties that read the current item', () => {
        const itemMappingKeys = computed.elementItemMappingKeys.call({
            selectedElement: {
                id: 'price-1',
                acceptsContext: {
                    product: {
                        type: 'single',
                        required: false,
                        scope: 'item',
                        source: { type: 'root', id: 'product' },
                    },
                    headline: {
                        type: 'single',
                        required: false,
                        scope: 'root',
                        source: { type: 'root', id: 'category', path: 'name' },
                    },
                },
            },
            elementMappings: { product: 'product', headline: 'category.name' },
        });

        expect(itemMappingKeys).toEqual(['product']);
    });

    it('shows a property mapped from the current item as an item chip', async () => {
        const wrapper = mount(elementSettingsComponent as Component, {
            props: {
                allowEdit: true,
                selectedElementId: 'price-1',
                selectedElement: {
                    id: 'price-1',
                    component: 'Sw:Product:PriceDisplay',
                    acceptsContext: {
                        product: {
                            type: 'single',
                            required: false,
                            scope: 'item',
                            source: { type: 'root', id: 'product' },
                        },
                    },
                },
                selectedElementType: {
                    name: 'Sw:Product:PriceDisplay',
                    properties: {
                        product: {
                            title: 'Product',
                            type: 'Shopware\\Core\\Content\\Product\\SalesChannel\\SalesChannelProductEntity',
                            contextTypes: ['single'],
                            mappable: true,
                            adminUI: { component: 'entity-single-select', entity: 'product' },
                        },
                    },
                },
            },
            global: {
                provide: { repositoryFactory: {} },
                stubs: {
                    'sw-collapse': { template: '<div><slot name="content" /></div>' },
                    'mt-tabs': true,
                    'sw-experience-studio-settings-fields': await wrapTestComponent('sw-experience-studio-settings-fields', {
                        sync: true,
                    }),
                },
                mocks: {
                    $t: (key: string, values?: { label?: string }) =>
                        values?.label ? `Current item: ${values.label}` : key,
                },
            },
        });

        expect(wrapper.get('.sw-experience-studio-settings-fields__mapping-name').text()).toBe('Current item: product');
        expect(wrapper.get('.sw-experience-studio-settings-fields__mapping-value').attributes('disabled')).toBeDefined();

        await wrapper.get('.sw-experience-studio-settings-fields__mapping-remove').trigger('click');

        expect(wrapper.emitted('update-mapping')).toEqual([
            [
                {
                    elementId: 'price-1',
                    propertyKey: 'product',
                    source: null,
                    contextType: null,
                },
            ],
        ]);
        wrapper.unmount();
    });
});
