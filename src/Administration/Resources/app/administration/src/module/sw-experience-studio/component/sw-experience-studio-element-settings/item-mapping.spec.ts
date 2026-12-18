import { mount } from '@vue/test-utils';
import type { Component } from 'vue';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import elementSettingsComponent from './index';

const computed = (elementSettingsComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> })
    .computed;

const MEDIA_ENTITY = 'Shopware\\Core\\Content\\Media\\MediaEntity';

function mediaCandidate(path: string, label: string): ContentSystemMappingCandidate {
    const [
        id,
        member,
    ] = path.split('.');

    return {
        path,
        source: { type: 'root', id, path: member },
        label,
        description: '',
        group: 'media',
        valueType: MEDIA_ENTITY,
        compatibleTypes: [MEDIA_ENTITY],
        inlineMappable: false,
        canonicalToken: `{{map:${path}}}`,
        canonicalItemToken: `{{map:item@${path}}}`,
        contextType: 'single',
    };
}

const productCover = mediaCandidate('product.cover', 'Cover image');
const categoryMedia = mediaCandidate('category.media', 'Category image');

const imageType = {
    name: 'Sw:Media:Image',
    properties: {
        media: {
            title: 'Media',
            type: MEDIA_ENTITY,
            contextTypes: ['single'],
            mappable: true,
            adminUI: { component: 'media-field' },
        },
    },
};

function cardImage(acceptsContext: ContentElementNode['acceptsContext'] = {}): ContentElementNode {
    return { id: 'card-image', component: 'Sw:Media:Image', acceptsContext };
}

async function mountSettings(selectedElement: ContentElementNode, itemMappingCandidates?: ContentSystemMappingCandidate[]) {
    return mount(elementSettingsComponent as Component, {
        props: {
            allowEdit: true,
            selectedElementId: selectedElement.id,
            selectedElement,
            selectedElementType: imageType,
            mappingCandidates: [categoryMedia],
            ...(itemMappingCandidates === undefined ? {} : { itemMappingCandidates }),
        },
        global: {
            provide: { repositoryFactory: {} },
            stubs: {
                'sw-collapse': { template: '<div><slot name="content" /></div>' },
                'sw-modal': { template: '<div class="sw-modal"><slot /></div>' },
                'mt-tabs': true,
                'sw-experience-studio-media-field': true,
                'sw-experience-studio-settings-fields': await wrapTestComponent('sw-experience-studio-settings-fields', {
                    sync: true,
                }),
                'sw-experience-studio-mapping-modal': await wrapTestComponent('sw-experience-studio-mapping-modal', {
                    sync: true,
                }),
            },
            mocks: {
                $te: (key: string) =>
                    [
                        'Cover image',
                        'Category image',
                    ].includes(key),
                $t: (key: string, values?: { label?: string }) => (values?.label ? `Current item: ${values.label}` : key),
            },
        },
    });
}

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

    it('maps an unmapped property to a candidate of the current item with the item scope', async () => {
        const wrapper = await mountSettings(cardImage(), [productCover]);

        await wrapper.get('.sw-experience-studio-settings-fields__mapping-trigger').trigger('click');
        const sources = wrapper.findAll('.sw-experience-studio-mapping-modal__source');
        expect(sources.map((source) => source.classes().includes('is--selected'))).toEqual([
            true,
            false,
        ]);
        await wrapper.get('.sw-experience-studio-mapping-modal__candidate').trigger('click');

        expect(wrapper.emitted('update-mapping')).toEqual([
            [
                {
                    elementId: 'card-image',
                    propertyKey: 'media',
                    source: productCover.source,
                    contextType: 'single',
                    scope: 'item',
                },
            ],
        ]);
        wrapper.unmount();
    });

    it('labels an item chip from the catalogue, re-maps it to the root entity, and unmaps it', async () => {
        const wrapper = await mountSettings(
            cardImage({
                media: { type: 'single', required: false, scope: 'item', source: productCover.source },
            }),
            [productCover],
        );

        expect(wrapper.get('.sw-experience-studio-settings-fields__mapping-name').text()).toBe('Current item: Cover image');
        const chip = wrapper.get('.sw-experience-studio-settings-fields__mapping-value');
        expect(chip.attributes('disabled')).toBeUndefined();

        await chip.trigger('click');
        const candidate = wrapper.get('.sw-experience-studio-mapping-modal__candidate');
        expect(candidate.classes()).toContain('is--selected');

        await wrapper.findAll('.sw-experience-studio-mapping-modal__source')[1].trigger('click');
        await wrapper.get('.sw-experience-studio-mapping-modal__candidate').trigger('click');
        await wrapper.get('.sw-experience-studio-settings-fields__mapping-remove').trigger('click');

        expect(wrapper.emitted('update-mapping')).toEqual([
            [
                {
                    elementId: 'card-image',
                    propertyKey: 'media',
                    source: categoryMedia.source,
                    contextType: 'single',
                    scope: 'root',
                },
            ],
            [
                {
                    elementId: 'card-image',
                    propertyKey: 'media',
                    source: null,
                    contextType: null,
                },
            ],
        ]);
        wrapper.unmount();
    });

    it('offers only the root candidates outside a repeated slot and maps with the root scope', async () => {
        const wrapper = await mountSettings({ id: 'page-image', component: 'Sw:Media:Image' });

        await wrapper.get('.sw-experience-studio-settings-fields__mapping-trigger').trigger('click');
        expect(wrapper.findAll('.sw-experience-studio-mapping-modal__source')).toHaveLength(1);
        await wrapper.get('.sw-experience-studio-mapping-modal__candidate').trigger('click');

        expect(wrapper.emitted('update-mapping')).toEqual([
            [
                {
                    elementId: 'page-image',
                    propertyKey: 'media',
                    source: categoryMedia.source,
                    contextType: 'single',
                    scope: 'root',
                },
            ],
        ]);
        wrapper.unmount();
    });
});
