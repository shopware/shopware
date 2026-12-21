import { mount } from '@vue/test-utils';
import type { Component } from 'vue';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import component from '../index';
import { translationProperty, translationType } from './fixtures';
import { getLayoutTranslationFields } from '../../../util/layout-translation.util';

function textCandidate(path: string, label: string): ContentSystemMappingCandidate {
    const [
        id,
        member,
    ] = path.split('.');

    return {
        path,
        source: { type: 'root', id, path: member },
        label,
        description: '',
        group: 'basic',
        valueType: 'string',
        compatibleTypes: ['string'],
        inlineMappable: true,
        canonicalToken: `{{map:${path}}}`,
        canonicalItemToken: `{{map:item@${path}}}`,
        contextType: 'single',
    };
}

const inlineTextFieldStub = {
    props: [
        'candidates',
        'itemCandidates',
    ],
    template: '<div />',
};

const productName = textCandidate('product.name', 'Product name');
const categoryName = textCandidate('category.name', 'Category name');

const type = translationType({
    text: translationProperty({ title: 'Text', inlineMappable: true }),
    headline: translationProperty({ title: 'Headline', mappable: true }),
});

function element(id: string, headlineScope: 'root' | 'item', headlinePath: string): ContentElementNode {
    const [
        source,
        path,
    ] = headlinePath.split('.');

    return {
        id,
        component: type.name,
        properties: { text: { german: 'Hallo' } },
        acceptsContext: {
            headline: { type: 'single', required: false, scope: headlineScope, source: { type: 'root', id: source, path } },
        },
    };
}

async function createWrapper() {
    const elements = [
        element('card-text', 'item', 'product.name'),
        element('page-text', 'root', 'category.name'),
    ];

    return mount(component as Component, {
        props: {
            fields: getLayoutTranslationFields(elements, () => type),
            languageId: 'german',
            languageName: 'German',
            allowEdit: true,
            mappingCandidates: [categoryName],
            itemMappingCandidates: { 'card-text': [productName] },
        },
        global: {
            provide: { repositoryFactory: {} },
            stubs: {
                'sw-experience-studio-settings-fields': await wrapTestComponent('sw-experience-studio-settings-fields', {
                    sync: true,
                }),
                'sw-experience-studio-inline-text-field': inlineTextFieldStub,
                'sw-collapse': { template: '<div><slot name="content" /></div>' },
            },
            mocks: {
                $te: (key: string) =>
                    [
                        'Product name',
                        'Category name',
                    ].includes(key),
                $t: (key: string, values?: { label?: string }) => (values?.label ? `Current item: ${values.label}` : key),
            },
        },
    });
}

describe('layout translation settings for elements inside a repeated slot', () => {
    it('offers the inline text field of an element inside a repeated slot the current item candidates', async () => {
        const wrapper = await createWrapper();

        const inlineFields = wrapper.findAllComponents(inlineTextFieldStub);
        expect(inlineFields.map((field) => field.props('itemCandidates') as ContentSystemMappingCandidate[])).toEqual([
            [productName],
            [],
        ]);
        expect(inlineFields.map((field) => field.props('candidates') as ContentSystemMappingCandidate[])).toEqual([
            [categoryName],
            [categoryName],
        ]);
        wrapper.unmount();
    });

    it('labels an item-mapped field from the item catalogue as the current item and a root-mapped one from the root catalogue', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.findAll('.sw-experience-studio-settings-fields__mapping-name').map((name) => name.text())).toEqual([
            'Current item: Product name',
            'Category name',
        ]);
        wrapper.unmount();
    });
});
