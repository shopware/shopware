import settingsFieldsComponent from '../index';
import { findPropertyMapping } from '../../../util/element-mapping.util';

const computed = (
    settingsFieldsComponent as unknown as {
        computed: Record<string, (...args: unknown[]) => unknown>;
    }
).computed;
const methods = (
    settingsFieldsComponent as unknown as {
        methods: Record<string, (...args: unknown[]) => unknown>;
    }
).methods;

describe('data mapping', () => {
    const mappableTextField = {
        key: 'text',
        property: {
            type: 'string',
            contextTypes: ['single'],
            mappable: true,
            title: 'Text',
            adminUI: null,
        },
    };

    const staticTextField = {
        key: 'headline',
        property: {
            type: 'string',
            contextTypes: ['single'],
            mappable: false,
            title: 'Headline',
            adminUI: null,
        },
    };

    const mappableGalleryField = {
        key: 'mediaItems',
        property: {
            type: 'Shopware\\Core\\Content\\Media\\MediaCollection',
            contextTypes: ['collection'],
            mappable: true,
            title: 'Media',
            adminUI: null,
        },
    };

    const categoryNameCandidate = {
        path: 'category.name',
        source: { type: 'root', id: 'category', path: 'name' },
        label: 'sw-experience-studio.mapping.category.name.label',
        description: 'sw-experience-studio.mapping.category.name.description',
        group: 'basic',
        valueType: 'string',
        compatibleTypes: ['string'],
        inlineMappable: true,
        canonicalToken: '{{map:category.name}}',
        contextType: 'single',
    };

    const mediaCandidate = {
        path: 'category.media',
        source: { type: 'root', id: 'category', path: 'media' },
        label: 'sw-experience-studio.mapping.category.media.label',
        description: 'sw-experience-studio.mapping.category.media.description',
        group: 'media',
        valueType: 'Shopware\\Core\\Content\\Media\\MediaEntity',
        compatibleTypes: [
            'Shopware\\Core\\Content\\Media\\MediaEntity',
            'object',
        ],
        inlineMappable: false,
        canonicalToken: '{{map:category.media}}',
        contextType: 'single',
    };

    it('offers only candidates that can fill a mappable property', () => {
        const candidates = methods.getMappingCandidatesForField.call(
            {
                mappingCandidates: [
                    categoryNameCandidate,
                    mediaCandidate,
                ],
            },
            mappableTextField,
        ) as Array<{ path: string }>;

        expect(candidates.map((candidate) => candidate.path)).toEqual(['category.name']);
    });

    // Both are class types, so the class check admits the single image for the gallery; only the
    // context type tells them apart, and picking the image rendered an empty gallery.
    it('offers no single-media candidate for a collection property', () => {
        const candidates = methods.getMappingCandidatesForField.call(
            {
                mappingCandidates: [
                    { ...mediaCandidate, compatibleTypes: ['Shopware\\Core\\Content\\Media\\MediaCollection'] },
                    {
                        ...mediaCandidate,
                        path: 'product.media',
                        valueType: 'Shopware\\Core\\Content\\Media\\MediaCollection',
                        canonicalToken: '{{map:product.media}}',
                        compatibleTypes: [
                            'Shopware\\Core\\Content\\Media\\MediaCollection',
                            'object',
                        ],
                        contextType: 'collection',
                    },
                ],
            },
            mappableGalleryField,
        ) as Array<{ path: string }>;

        expect(candidates.map((candidate) => candidate.path)).toEqual(['product.media']);
    });

    it('offers nothing for a property that did not opt in', () => {
        const candidates = methods.getMappingCandidatesForField.call(
            {
                mappingCandidates: [categoryNameCandidate],
            },
            staticTextField,
        ) as unknown[];

        expect(candidates).toEqual([]);
    });

    it('routes an inlineMappable property to the inline text field, not the whole-field chip', () => {
        const inlineTextField = {
            key: 'text',
            property: {
                type: 'string',
                contextTypes: ['single'],
                mappable: false,
                inlineMappable: true,
                title: 'Text',
                adminUI: { component: 'text-editor' },
            },
        };

        expect(methods.isInlineMappableField.call({}, inlineTextField)).toBe(true);
        expect(methods.isInlineMappableField.call({}, mappableTextField)).toBe(false);
        expect(methods.isInlineMappableField.call({}, staticTextField)).toBe(false);

        // Nothing may be mapped onto it as a whole, so the map action never appears alongside the editor.
        expect(
            methods.canMapField.call(
                {
                    allowMapping: true,
                    mappingCandidates: [categoryNameCandidate],
                    itemMappingCandidates: [categoryNameCandidate],
                    mappings: {},
                    getMappingCandidatesForField: methods.getMappingCandidatesForField,
                    getItemMappingCandidatesForField: methods.getItemMappingCandidatesForField,
                    isFieldMapped: methods.isFieldMapped,
                },
                inlineTextField,
            ),
        ).toBe(false);
    });

    it('offers only stringifiable candidates for inline mapping, regardless of property', () => {
        const candidates = computed.inlineMappingCandidates.call({
            mappingCandidates: [
                categoryNameCandidate,
                mediaCandidate,
            ],
        }) as Array<{ path: string }>;

        expect(candidates.map((candidate) => candidate.path)).toEqual(['category.name']);
    });

    it('offers only the stringifiable candidates of the current item for inline item tokens', () => {
        const candidates = computed.inlineItemMappingCandidates.call({
            itemMappingCandidates: [
                categoryNameCandidate,
                mediaCandidate,
            ],
        }) as Array<{ path: string }>;

        expect(candidates.map((candidate) => candidate.path)).toEqual(['category.name']);
    });

    it('hides the map action once the property is mapped', () => {
        const context = {
            allowMapping: true,
            mappingCandidates: [categoryNameCandidate],
            mappings: { text: 'category.name' },
            getMappingCandidatesForField: methods.getMappingCandidatesForField,
            isFieldMapped: methods.isFieldMapped,
        };

        expect(methods.canMapField.call(context, mappableTextField)).toBe(false);
        expect(methods.isFieldMapped.call(context, mappableTextField)).toBe(true);
    });

    it('hides the map action when neither catalogue offers anything usable', () => {
        const context = {
            allowMapping: true,
            mappingCandidates: [mediaCandidate],
            itemMappingCandidates: [mediaCandidate],
            mappings: {},
            getMappingCandidatesForField: methods.getMappingCandidatesForField,
            getItemMappingCandidatesForField: methods.getItemMappingCandidatesForField,
            isFieldMapped: methods.isFieldMapped,
        };

        expect(methods.canMapField.call(context, mappableTextField)).toBe(false);
    });

    it('offers the map action when only the current item offers a usable candidate', () => {
        const context = {
            allowMapping: true,
            mappingCandidates: [mediaCandidate],
            itemMappingCandidates: [categoryNameCandidate],
            mappings: {},
            getMappingCandidatesForField: methods.getMappingCandidatesForField,
            getItemMappingCandidatesForField: methods.getItemMappingCandidatesForField,
            isFieldMapped: methods.isFieldMapped,
        };

        expect(methods.canMapField.call(context, mappableTextField)).toBe(true);
        expect(methods.getItemMappingCandidatesForField.call(context, mappableTextField)).toEqual([categoryNameCandidate]);
        expect(methods.getItemMappingCandidatesForField.call(context, staticTextField)).toEqual([]);
    });

    it.each([true, false])('honors whether mapping changes are allowed: %s', (allowMapping) => {
        const context = {
            allowMapping,
            mappingCandidates: [categoryNameCandidate],
            mappings: {},
            getMappingCandidatesForField: methods.getMappingCandidatesForField,
            isFieldMapped: methods.isFieldMapped,
        };
        expect(methods.canMapField.call(context, mappableTextField)).toBe(allowMapping);
    });

    it('labels a mapping with its snippet, and with the raw path when the catalogue lost it', () => {
        const context = {
            mappingCandidates: [categoryNameCandidate],
            mappings: {
                text: 'category.name',
                headline: 'product.name',
            },
            itemMappingKeys: [],
            getFieldMappingPath: methods.getFieldMappingPath,
            isItemMappedField: methods.isItemMappedField,
            $te: (key: string) => key === categoryNameCandidate.label,
            $t: () => 'Category name',
        };

        expect(methods.getFieldMappingSourceLabel.call(context, mappableTextField)).toBe('Category name');
        expect(methods.getFieldMappingSourceLabel.call(context, staticTextField)).toBe('product.name');
    });

    it('labels a custom-field mapping from its configured translations', () => {
        const customFieldCandidate = {
            ...categoryNameCandidate,
            path: 'product.customFields.material',
            label: 'material',
            labelTranslations: { custom: 'Material' },
            group: 'customFields',
        };
        const context = {
            mappingCandidates: [customFieldCandidate],
            mappings: {
                text: 'product.customFields.material',
            },
            itemMappingKeys: [],
            getFieldMappingPath: methods.getFieldMappingPath,
            isItemMappedField: methods.isItemMappedField,
            $te: () => false,
            $t: (key: string) => key,
        };

        expect(methods.getFieldMappingSourceLabel.call(context, mappableTextField)).toBe('Material');
    });

    it.each([
        { source: { type: 'root', id: 'product' }, path: 'product' },
        { source: { type: 'AcmePlugin', id: 'recommendations' }, path: 'AcmePlugin:recommendations' },
        {
            source: { type: 'AcmePlugin', id: 'recommendations', config: { region: 'eu' }, path: 'metadata.title' },
            path: 'AcmePlugin:recommendations.metadata.title',
        },
    ])('keeps the friendly label for $path and its technical name after withdrawal', ({ source, path }) => {
        const mapping = findPropertyMapping(
            {
                id: 'element-1',
                component: 'Sw:Content:Text',
                acceptsContext: { text: { type: 'single', required: false, scope: 'root', source } },
            },
            'text',
        );
        const context = {
            mappingCandidates: [{ ...categoryNameCandidate, source, path }],
            mappings: { text: mapping?.path },
            itemMappingKeys: [],
            getFieldMappingPath: methods.getFieldMappingPath,
            isItemMappedField: methods.isItemMappedField,
            $te: () => true,
            $t: () => 'Available source label',
        };

        expect(methods.getFieldMappingSourceLabel.call(context, mappableTextField)).toBe('Available source label');
        context.mappingCandidates = [];
        expect(methods.getFieldMappingSourceLabel.call(context, mappableTextField)).toBe(path);
    });

    it('labels an item mapping from the item catalogue and a root mapping from the root catalogue', () => {
        const productCover = {
            ...mediaCandidate,
            path: 'product.cover',
            source: { type: 'root', id: 'product', path: 'cover' },
            label: 'sw-experience-studio.mapping.product.cover.label',
        };
        const labels: Record<string, string> = {
            [productCover.label]: 'Cover image',
            [categoryNameCandidate.label]: 'Category name',
        };
        const $t = jest.fn((key: string, values?: { label: string }) =>
            values ? `${key}(${values.label})` : (labels[key] ?? key),
        );
        const context = {
            mappingCandidates: [categoryNameCandidate],
            itemMappingCandidates: [productCover],
            mappings: { text: 'product.cover', headline: 'category.name' },
            itemMappingKeys: ['text'],
            getFieldMappingPath: methods.getFieldMappingPath,
            getFieldMappingSourceLabel: methods.getFieldMappingSourceLabel,
            isItemMappedField: methods.isItemMappedField,
            $te: (key: string) => key in labels,
            $t,
        };

        expect(methods.getFieldMappingLabel.call(context, mappableTextField)).toBe(
            'sw-experience-studio.detail.elementSettings.mapping.itemLabel(Cover image)',
        );
        expect(methods.getFieldMappingLabel.call(context, staticTextField)).toBe('Category name');
        expect(methods.getFieldMappingScope.call(context, mappableTextField)).toBe('item');
        expect(methods.getFieldMappingScope.call(context, staticTextField)).toBe('root');
    });

    it('labels an item mapping the item catalogue no longer offers with its stored path', () => {
        const context = {
            mappingCandidates: [{ ...categoryNameCandidate, path: 'product.cover' }],
            itemMappingCandidates: [],
            mappings: { text: 'product.cover' },
            itemMappingKeys: ['text'],
            getFieldMappingPath: methods.getFieldMappingPath,
            isItemMappedField: methods.isItemMappedField,
            $te: () => true,
            $t: () => 'Root label',
        };

        expect(methods.getFieldMappingSourceLabel.call(context, mappableTextField)).toBe('product.cover');
    });

    it('offers the item catalogue in the dialog of the field being mapped', () => {
        const context = {
            mappingModalField: mappableTextField,
            itemMappingCandidates: [
                categoryNameCandidate,
                mediaCandidate,
            ],
            getItemMappingCandidatesForField: methods.getItemMappingCandidatesForField,
        };

        expect(computed.mappingModalItemCandidates.call(context)).toEqual([categoryNameCandidate]);
        expect(computed.mappingModalItemCandidates.call({ ...context, mappingModalField: null })).toEqual([]);
    });

    it('forwards a mapping candidate retry request from the modal', () => {
        const $emit = jest.fn();

        methods.onRetryMappingCandidates.call({ $emit });

        expect($emit).toHaveBeenCalledWith('retry-mapping-candidates');
    });

    it('emits the chosen source together with its context type and scope and closes the modal', () => {
        const $emit = jest.fn();
        const emitted = $emit.mock.calls;
        const context = {
            allowEdit: true,
            mappingModalFieldKey: 'text',
            mappingModalField: mappableTextField,
            $emit,
        };

        methods.onSelectMapping.call(context, categoryNameCandidate, 'item');

        expect(context.mappingModalFieldKey).toBeNull();
        expect(emitted).toEqual([
            [
                'update-mapping',
                {
                    key: 'text',
                    source: categoryNameCandidate.source,
                    contextType: 'single',
                    scope: 'item',
                },
            ],
        ]);
    });

    it('emits a null source to unmap', () => {
        const $emit = jest.fn();
        const emitted = $emit.mock.calls;

        methods.onUnmapField.call(
            {
                allowEdit: true,
                $emit,
            },
            mappableTextField,
        );

        expect(emitted).toEqual([
            [
                'update-mapping',
                {
                    key: 'text',
                    source: null,
                    contextType: null,
                },
            ],
        ]);
    });

    it('stays silent on a read-only layout', () => {
        const $emit = jest.fn();
        const emitted = $emit.mock.calls;
        const context = {
            allowEdit: false,
            mappingModalFieldKey: null as string | null,
            mappingModalField: mappableTextField,
            $emit,
        };

        methods.onOpenMappingModal.call(context, mappableTextField);
        expect(context.mappingModalFieldKey).toBeNull();
        methods.onUnmapField.call(context, mappableTextField);
        methods.onSelectMapping.call(context, categoryNameCandidate, 'root');

        expect(context.mappingModalFieldKey).toBeNull();
        expect(emitted).toEqual([]);
    });
});
