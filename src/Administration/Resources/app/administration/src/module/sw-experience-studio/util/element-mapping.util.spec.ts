import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ContentSystemElementTypeProperty } from 'src/core/service/api/content-system-element-type.api.service';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import {
    findPropertyMapping,
    getCandidatesForProperty,
    getInlineMappingCandidates,
    getInlineMappingLabel,
    getMappingCandidateTranslation,
    groupCandidates,
    isInlineMappableProperty,
    isMappableProperty,
} from './element-mapping.util';

describe('getMappingCandidateTranslation', () => {
    it('uses current locale, fallback locale, and then the first configured translation', () => {
        const translations = {
            'de-DE': 'Werkstoff',
            'en-GB': 'Material',
        };

        expect(getMappingCandidateTranslation(translations, 'de-DE', 'en-GB')).toBe('Werkstoff');
        expect(getMappingCandidateTranslation(translations, 'fr-FR', 'en-GB')).toBe('Material');
        expect(getMappingCandidateTranslation({ 'de-DE': '', 'en-GB': 'Material' }, 'de-DE', 'en-GB')).toBe('Material');
        expect(getMappingCandidateTranslation({ 'it-IT': 'Materiale' }, 'fr-FR', 'en-GB')).toBe('Materiale');
        expect(getMappingCandidateTranslation(undefined, 'de-DE', 'en-GB')).toBe('');
    });
});

describe('getInlineMappingLabel', () => {
    const exists = (key: string) => key === 'mapping.productName';
    const translate = (key: string) => (key === 'mapping.productName' ? 'Product name' : key);

    function catalogueEntry(overrides: Partial<ContentSystemMappingCandidate>): ContentSystemMappingCandidate {
        return { path: 'product.name', label: 'mapping.productName', ...overrides } as ContentSystemMappingCandidate;
    }

    /** @characterization */
    it('names a path by the label snippet of its catalogue entry', () => {
        expect(getInlineMappingLabel([catalogueEntry({})], 'product.name', exists, translate)).toBe('Product name');
    });

    /** @characterization */
    it('prefers a translation configured on the catalogue entry', () => {
        expect(
            getInlineMappingLabel(
                [catalogueEntry({ labelTranslations: { 'xx-XX': 'Werkstoff' } })],
                'product.name',
                exists,
                translate,
            ),
        ).toBe('Werkstoff');
    });

    /** @characterization */
    it.each([
        ['the catalogue does not describe the path', [catalogueEntry({ path: 'category.name' })]],
        ['the label snippet is missing', [catalogueEntry({ label: 'mapping.missing' })]],
        ['the catalogue is empty', []],
    ])('falls back to the path when %s', (_label, catalogue) => {
        expect(getInlineMappingLabel(catalogue, 'product.name', exists, translate)).toBe('product.name');
    });
});

function property(overrides: Partial<ContentSystemElementTypeProperty> = {}): ContentSystemElementTypeProperty {
    return {
        type: 'string',
        contextTypes: ['single'],
        translatable: false,
        enum: null,
        default: null,
        required: false,
        mappable: false,
        inlineMappable: false,
        defaultMapping: null,
        title: 'Text',
        description: '',
        adminUI: null,
        ...overrides,
    };
}

function candidate(overrides: Partial<ContentSystemMappingCandidate> = {}): ContentSystemMappingCandidate {
    const valueType = overrides.valueType ?? 'string';

    return {
        path: 'category.name',
        source: { type: 'root', id: 'category', path: 'name' },
        label: 'sw-experience-studio.mapping.category.name.label',
        description: 'sw-experience-studio.mapping.category.name.description',
        group: 'basic',
        valueType,
        compatibleTypes:
            overrides.compatibleTypes ??
            ([
                'string',
                'integer',
                'number',
                'boolean',
            ].includes(valueType)
                ? [valueType]
                : [
                      valueType,
                      'object',
                  ]),
        inlineMappable:
            overrides.inlineMappable ??
            [
                'string',
                'integer',
                'number',
                'boolean',
            ].includes(valueType),
        canonicalToken: `{{map:${overrides.path ?? 'category.name'}}}`,
        canonicalItemToken: `{{map:item@${overrides.path ?? 'category.name'}}}`,
        contextType: 'single',
        ...overrides,
    };
}

describe('module/sw-experience-studio/util/element-mapping.util', () => {
    describe('isMappableProperty', () => {
        it('admits only a property that opts in', () => {
            expect(isMappableProperty(property({ mappable: true }))).toBe(true);
            expect(isMappableProperty(property({ mappable: false }))).toBe(false);
        });
    });

    describe('isInlineMappableProperty', () => {
        it('admits only a property that opts in', () => {
            expect(isInlineMappableProperty(property({ inlineMappable: true }))).toBe(true);
            expect(isInlineMappableProperty(property({ inlineMappable: false }))).toBe(false);
        });
    });

    describe('getInlineMappingCandidates', () => {
        it('keeps only the candidates that have a text form', () => {
            const candidates = [
                candidate({ path: 'product.name', valueType: 'string' }),
                candidate({ path: 'product.stock', valueType: 'integer' }),
                candidate({ path: 'product.price', valueType: 'number' }),
                candidate({ path: 'product.active', valueType: 'boolean' }),
                candidate({
                    path: 'plugin:example.message',
                    source: { type: 'plugin', id: 'example', path: 'message' },
                    valueType: 'string',
                }),
                candidate({ path: 'product.cover', valueType: 'Shopware\\Core\\Content\\Media\\MediaEntity' }),
                candidate({ path: 'product.media', valueType: 'Shopware\\Core\\Content\\Media\\MediaCollection' }),
            ];

            expect(getInlineMappingCandidates(candidates).map((entry) => entry.path)).toEqual([
                'product.name',
                'product.stock',
                'product.price',
                'product.active',
                'plugin:example.message',
            ]);
        });

        it('excludes a typed source when the server marks it ineligible for inline mapping', () => {
            const pathlessCandidate = candidate({
                path: 'plugin:example',
                source: { type: 'plugin', id: 'example' },
                inlineMappable: false,
                canonicalToken: null,
            });

            expect(getInlineMappingCandidates([pathlessCandidate])).toEqual([]);
        });

        it('offers a collection-scoped candidate whose value is a string', () => {
            const candidates = [candidate({ path: 'product.tagNames', valueType: 'string', contextType: 'collection' })];

            expect(getInlineMappingCandidates(candidates).map((entry) => entry.path)).toEqual(['product.tagNames']);
        });

        it('uses the server-provided inline eligibility instead of inferring it from the candidate type', () => {
            const stringCandidate = candidate({ valueType: 'string', inlineMappable: false });
            const entityCandidate = candidate({
                valueType: 'Acme\\Entity',
                inlineMappable: true,
            });

            expect(
                getInlineMappingCandidates([
                    stringCandidate,
                    entityCandidate,
                ]),
            ).toEqual([entityCandidate]);
        });
    });

    describe('findPropertyMapping', () => {
        it('finds the root-scoped consumer that feeds the property', () => {
            const element = {
                id: 'element-id',
                component: 'Sw:Content:Text',
                acceptsContext: {
                    text: {
                        type: 'single' as const,
                        required: false,
                        scope: 'root' as const,
                        source: { type: 'root', id: 'category', path: 'name' },
                    },
                },
            } satisfies ContentElementNode;

            expect(findPropertyMapping(element, 'text')?.path).toBe('category.name');
        });

        it('finds the item-scoped consumer that feeds the property from the current item', () => {
            const consumer = {
                type: 'single' as const,
                required: false,
                scope: 'item' as const,
                source: { type: 'root', id: 'product' },
            };
            const element = {
                id: 'price-1',
                component: 'Sw:Product:PriceDisplay',
                acceptsContext: { product: consumer },
            } satisfies ContentElementNode;

            expect(findPropertyMapping(element, 'product')).toEqual({ path: 'product', consumer });
        });

        it('keeps the source type in a non-root mapped source path', () => {
            const element = {
                id: 'element-id',
                component: 'Sw:Content:Text',
                acceptsContext: {
                    text: {
                        type: 'single' as const,
                        required: false,
                        scope: 'root' as const,
                        source: { type: 'plugin', id: 'example', path: 'message' },
                    },
                },
            } satisfies ContentElementNode;

            expect(findPropertyMapping(element, 'text')?.path).toBe('plugin:example.message');
        });

        it('ignores a consumer that feeds a different property', () => {
            const element = {
                id: 'element-id',
                component: 'Sw:Content:Text',
                acceptsContext: {
                    headline: {
                        type: 'single' as const,
                        required: false,
                        scope: 'root' as const,
                        source: { type: 'root', id: 'category', path: 'name' },
                    },
                },
            } satisfies ContentElementNode;

            expect(findPropertyMapping(element, 'text')).toBeNull();
        });

        it('ignores the undotted consumer the mutation layer mirrors for resolved wiring', () => {
            const element = {
                id: 'element-id',
                component: 'Sw:Product:Listing',
                acceptsContext: {
                    listing: {
                        type: 'single' as const,
                        required: true,
                        propertyAlias: 'listing',
                        scope: 'root' as const,
                    },
                },
            } satisfies ContentElementNode;

            expect(findPropertyMapping(element, 'listing')).toBeNull();
        });

        it('ignores a parent-scoped consumer, which wires an ancestor rather than entity data', () => {
            const element = {
                id: 'element-id',
                component: 'Sw:Content:Text',
                acceptsContext: {
                    text: {
                        type: 'single' as const,
                        required: true,
                        propertyAlias: 'text',
                        scope: 'parent' as const,
                    },
                },
            } satisfies ContentElementNode;

            expect(findPropertyMapping(element, 'text')).toBeNull();
        });

        it('returns null for an element without any consumers', () => {
            expect(findPropertyMapping({ id: 'element-id', component: 'Sw:Content:Text' }, 'text')).toBeNull();
            expect(findPropertyMapping(null, 'text')).toBeNull();
        });
    });

    describe('getCandidatesForProperty', () => {
        it('keeps a primitive candidate only when the declared type matches exactly', () => {
            const candidates = [
                candidate({ path: 'category.name', valueType: 'string' }),
                candidate({ path: 'category.level', valueType: 'integer' }),
            ];

            expect(getCandidatesForProperty(candidates, property({ type: 'string' })).map((entry) => entry.path)).toEqual([
                'category.name',
            ]);
        });

        it('keeps a candidate matching any member of a union type', () => {
            const candidates = [
                candidate({ path: 'category.name', valueType: 'string' }),
                candidate({ path: 'category.level', valueType: 'integer' }),
                candidate({ path: 'category.active', valueType: 'boolean' }),
            ];

            const matching = getCandidatesForProperty(
                candidates,
                property({
                    type: [
                        'string',
                        'integer',
                    ],
                }),
            );

            expect(matching.map((entry) => entry.path)).toEqual([
                'category.name',
                'category.level',
            ]);
        });

        it('rejects a primitive candidate for a property declaring a class type', () => {
            const candidates = [
                candidate({ path: 'category.name', valueType: 'string' }),
                candidate({ path: 'category.media', valueType: 'Shopware\\Core\\Content\\Media\\MediaEntity' }),
            ];

            const matching = getCandidatesForProperty(
                candidates,
                property({ type: 'Shopware\\Core\\Content\\Media\\MediaEntity' }),
            );

            expect(matching.map((entry) => entry.path)).toEqual(['category.media']);
        });

        it('keeps only class candidates assignable to the declared property type', () => {
            const candidates = [
                candidate({
                    path: 'product.media',
                    valueType: 'Acme\\ImageEntity',
                    compatibleTypes: [
                        'Acme\\ImageEntity',
                        'Acme\\MediaEntity',
                        'object',
                    ],
                }),
                candidate({
                    path: 'product.product',
                    valueType: 'Acme\\ProductEntity',
                    compatibleTypes: [
                        'Acme\\ProductEntity',
                        'Acme\\Entity',
                        'object',
                    ],
                }),
            ];

            const matching = getCandidatesForProperty(
                candidates,
                property({
                    type: 'Acme\\MediaEntity',
                }),
            );

            expect(matching.map((entry) => entry.path)).toEqual(['product.media']);
        });

        it('uses the server-provided compatible types instead of inferring compatibility from valueType', () => {
            const entry = {
                ...candidate({ valueType: 'string' }),
                compatibleTypes: ['integer'],
            };

            expect(getCandidatesForProperty([entry], property({ type: 'integer' }))).toEqual([entry]);
            expect(getCandidatesForProperty([entry], property({ type: 'string' }))).toEqual([]);
        });

        it('rejects a primitive candidate for an unconstrained object property', () => {
            const candidates = [
                candidate({ path: 'category.name', valueType: 'string' }),
                candidate({ path: 'category.media', valueType: 'Shopware\\Core\\Content\\Media\\MediaEntity' }),
            ];

            expect(
                getCandidatesForProperty(
                    candidates,
                    property({
                        type: 'object',
                        contextTypes: [
                            'single',
                            'collection',
                        ],
                    }),
                ).map((entry) => entry.path),
            ).toEqual(['category.media']);
        });

        // The gallery's mediaItems against a category image. Both are non-primitive class types, so the
        // class check alone admits it, and picking it produced an element that silently rendered nothing.
        it('rejects a single-media candidate for a collection property', () => {
            const candidates = [
                candidate({
                    path: 'category.media',
                    valueType: 'Shopware\\Core\\Content\\Media\\MediaEntity',
                    compatibleTypes: ['Shopware\\Core\\Content\\Media\\MediaCollection'],
                    contextType: 'single',
                }),
                candidate({
                    path: 'product.media',
                    valueType: 'Shopware\\Core\\Content\\Media\\MediaCollection',
                    contextType: 'collection',
                }),
            ];

            const matching = getCandidatesForProperty(
                candidates,
                property({
                    type: 'Shopware\\Core\\Content\\Media\\MediaCollection',
                    contextTypes: ['collection'],
                }),
            );

            expect(matching.map((entry) => entry.path)).toEqual(['product.media']);
        });

        it('rejects a collection candidate for a single-reference property', () => {
            const candidates = [
                candidate({
                    path: 'product.cover',
                    valueType: 'Shopware\\Core\\Content\\Media\\MediaEntity',
                    contextType: 'single',
                }),
                candidate({
                    path: 'product.media',
                    valueType: 'Shopware\\Core\\Content\\Media\\MediaCollection',
                    compatibleTypes: ['Shopware\\Core\\Content\\Media\\MediaEntity'],
                    contextType: 'collection',
                }),
            ];

            const matching = getCandidatesForProperty(
                candidates,
                property({
                    type: 'Shopware\\Core\\Content\\Media\\MediaEntity',
                    contextTypes: ['single'],
                }),
            );

            expect(matching.map((entry) => entry.path)).toEqual(['product.cover']);
        });
    });

    describe('groupCandidates', () => {
        it('groups by catalogue group while preserving catalogue order', () => {
            const candidates = [
                candidate({ path: 'category.name', group: 'zeta' }),
                candidate({ path: 'category.metaTitle', group: 'alpha' }),
                candidate({ path: 'category.description', group: 'zeta' }),
            ];

            expect(
                groupCandidates(candidates).map((group) => ({
                    group: group.group,
                    paths: group.candidates.map((entry) => entry.path),
                })),
            ).toEqual([
                {
                    group: 'zeta',
                    paths: [
                        'category.name',
                        'category.description',
                    ],
                },
                {
                    group: 'alpha',
                    paths: ['category.metaTitle'],
                },
            ]);
        });
    });
});
