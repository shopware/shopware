/**
 * @sw-package fundamentals@discovery
 */

import { mount, flushPromises, type VueWrapper } from '@vue/test-utils';
import type CriteriaType from 'src/core/data/criteria.data';

const multiSnippetDragAndDropStub = {
    name: 'SwMultiSnippetDragAndDropStub',
    props: ['getLabelProperty'],
    template: '<div class="sw-multi-snippet-drag-and-drop"></div>',
};

const newSnippetModalStub = {
    name: 'SwSettingsCountryNewSnippetModalStub',
    props: ['selections', 'getLabelProperty'],
    template: '<div class="sw-settings-country-new-snippet-modal"></div>',
};

type CustomFieldFixture = {
    name: string;
    type: string;
    config: { customFieldType?: string; label?: Record<string, string> } | null;
};

async function createWrapper({
    customFields = [] as CustomFieldFixture[],
    customFieldSearch = undefined as ((criteria: CriteriaType) => Promise<unknown>) | undefined,
} = {}) {
    const customFieldRepository = {
        search: jest.fn(customFieldSearch ?? (() => Promise.resolve(customFields))),
    };

    const wrapper = mount(
        await wrapTestComponent('sw-settings-country-address-handling', {
            sync: true,
        }),
        {
            props: {
                country: {
                    isNew: () => false,
                    addressFormat: [['address/first_name']],
                },
                isLoading: false,
            },
            global: {
                renderStubDefaultSlot: true,
                directives: {
                    tooltip: {},
                    droppable: {},
                    draggable: {},
                },
                provide: {
                    acl: { can: () => true },
                    repositoryFactory: {
                        create: (entity: string) => {
                            if (entity === 'custom_field') {
                                return customFieldRepository;
                            }

                            return { search: () => Promise.resolve([]) };
                        },
                    },
                    customSnippetApiService: {
                        snippets: () => Promise.resolve({ data: ['address/first_name'] }),
                        render: () => Promise.resolve({ rendered: '' }),
                    },
                },
                stubs: {
                    'mt-card': { template: '<div class="mt-card"><slot></slot></div>' },
                    'sw-container': true,
                    'sw-multi-snippet-drag-and-drop': multiSnippetDragAndDropStub,
                    'sw-settings-country-preview-template': true,
                    'sw-settings-country-new-snippet-modal': newSnippetModalStub,
                    'sw-entity-single-select': true,
                    'sw-context-button': true,
                    'sw-context-menu-item': true,
                    'mt-switch': true,
                    'mt-text-field': true,
                    'sw-help-text': true,
                    'sw-loader': true,
                },
            },
        },
    );

    await flushPromises();

    return { wrapper, customFieldRepository };
}

// findComponent loses the type of the stub, so only the parts in use are stated.
type SnippetRow = {
    vm: { $emit: (event: string, position: number) => void };
};

async function openSnippetModal(wrapper: VueWrapper) {
    const snippetRow = wrapper.findComponent(multiSnippetDragAndDropStub) as unknown as SnippetRow;
    snippetRow.vm.$emit('open-snippet-modal', 0);
    await flushPromises();

    return wrapper.findComponent(newSnippetModalStub);
}

describe('src/module/sw-settings-country/component/sw-settings-country-address-handling/custom-field-snippets', () => {
    /** @characterization */
    it('should offer only active text and number fields from address custom field sets', async () => {
        const { wrapper, customFieldRepository } = await createWrapper({
            customFields: [
                { name: 'floor', type: 'int', config: { customFieldType: 'number', label: { 'en-GB': 'Floor' } } },
                { name: 'delivery_note', type: 'text', config: null },
                { name: 'unit', type: 'int', config: null },
                { name: 'distance', type: 'float', config: null },
                { name: 'photo', type: 'text', config: { customFieldType: 'media' } },
                { name: 'colour', type: 'text', config: { customFieldType: 'colorpicker' } },
                { name: 'contact', type: 'select', config: { customFieldType: 'entity' } },
                { name: 'options', type: 'select', config: null },
                { name: 'flag', type: 'bool', config: null },
                { name: 'cost', type: 'price', config: null },
            ],
        });

        const modal = await openSnippetModal(wrapper);

        expect(modal.props('selections')).toEqual([
            { id: 'address/first_name', name: 'sw-custom-snippet.address.firstName' },
            { id: 'custom_fields/floor', name: 'Floor' },
            { id: 'custom_fields/delivery_note', name: 'delivery_note' },
            { id: 'custom_fields/unit', name: 'unit' },
            { id: 'custom_fields/distance', name: 'distance' },
        ]);

        const [criteria] = customFieldRepository.search.mock.calls[0];
        expect(criteria.filters).toEqual([
            {
                type: 'equalsAny',
                field: 'customFieldSet.relations.entityName',
                value: 'customer_address|order_address',
            },
            { type: 'equals', field: 'active', value: true },
        ]);
    });

    /** @characterization */
    it('should label custom field snippets by the custom field label', async () => {
        const { wrapper } = await createWrapper({
            customFields: [
                { name: 'floor', type: 'int', config: { customFieldType: 'number', label: { 'en-GB': 'Floor' } } },
            ],
        });

        const getLabelProperty = wrapper.findComponent(multiSnippetDragAndDropStub).props('getLabelProperty') as (
            value: string,
        ) => string;

        expect(getLabelProperty('custom_fields/floor')).toBe('Floor');
        expect(getLabelProperty('custom_fields/removed_field')).toBe('removed_field');
    });

    /** @characterization */
    it('should keep the core snippets when the custom fields cannot be loaded', async () => {
        const { wrapper } = await createWrapper({
            customFieldSearch: () => Promise.reject(new Error('forbidden')),
        });

        const modal = await openSnippetModal(wrapper);

        expect(modal.props('selections')).toEqual([
            { id: 'address/first_name', name: 'sw-custom-snippet.address.firstName' },
        ]);
    });
});
