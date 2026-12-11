import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import mappingModalComponent from './index';

function candidate(overrides: Partial<ContentSystemMappingCandidate> = {}): ContentSystemMappingCandidate {
    return {
        path: 'category.name',
        source: { type: 'root', id: 'category', path: 'name' },
        label: 'sw-experience-studio.mapping.category.name.label',
        description: 'sw-experience-studio.mapping.category.name.description',
        group: 'basic',
        valueType: 'string',
        compatibleTypes: ['string'],
        inlineMappable: true,
        canonicalToken: `{{map:${overrides.path ?? 'category.name'}}}`,
        canonicalItemToken: `{{map:item@${overrides.path ?? 'category.name'}}}`,
        contextType: 'single',
        ...overrides,
    };
}

describe('module/sw-experience-studio/component/sw-experience-studio-mapping-modal', () => {
    const computed = (
        mappingModalComponent as unknown as {
            computed: Record<string, (...args: unknown[]) => unknown>;
        }
    ).computed;
    const methods = (
        mappingModalComponent as unknown as {
            methods: Record<string, (...args: unknown[]) => unknown>;
        }
    ).methods;

    const translations: Record<string, string> = {
        'sw-experience-studio.mapping.category.name.label': 'Category name',
        'sw-experience-studio.mapping.category.name.description': 'The name of the category the page shows.',
        'sw-experience-studio.detail.elementSettings.mapping.groups.basic': 'Basic information',
        'sw-experience-studio.detail.elementSettings.mapping.groups.customFields': 'Custom Fields',
        'sw-experience-studio.detail.elementSettings.mapping.loadingCandidates': 'Loading dynamic data...',
        'sw-experience-studio.detail.elementSettings.mapping.loadError': 'Dynamic data could not be loaded.',
        'sw-experience-studio.detail.elementSettings.mapping.sources.rootEntity': 'Root entity',
        'sw-experience-studio.detail.elementSettings.mapping.sources.currentItem': 'Current item',
        'sw-experience-studio.createWizard.layoutTypes.product': 'Product',
    };

    let previousLocale: string | null;
    beforeEach(() => {
        const session = Shopware.Store.get('session');
        previousLocale = session.currentLocale;
        session.currentLocale = 'de-DE';
    });
    afterEach(() => {
        Shopware.Store.get('session').currentLocale = previousLocale;
    });

    const i18n = {
        $te: (key: string): boolean => Object.prototype.hasOwnProperty.call(translations, key),
        $t: (key: string): string => translations[key] ?? key,
    };

    it('renders a snippet label, falling back to the key when no snippet is shipped', () => {
        expect(methods.getCandidateLabel.call(i18n, candidate())).toBe('Category name');
        expect(methods.getCandidateLabel.call(i18n, candidate({ label: 'app.custom.label' }))).toBe('app.custom.label');
    });

    it('omits the description rather than showing a raw snippet key', () => {
        expect(methods.getCandidateDescription.call(i18n, candidate())).toBe('The name of the category the page shows.');
        expect(methods.getCandidateDescription.call(i18n, candidate({ description: 'app.custom.description' }))).toBe('');
    });

    it('prefers labels and descriptions supplied by dynamic candidate configuration', () => {
        const configuredCandidate = candidate({
            labelTranslations: { 'en-GB': 'Material', 'de-DE': 'Werkstoff' },
            descriptionTranslations: { 'en-GB': 'The product material', 'de-DE': 'Der Werkstoff' },
        });

        expect(methods.getCandidateLabel.call(i18n, configuredCandidate)).toBe('Werkstoff');
        expect(methods.getCandidateDescription.call(i18n, configuredCandidate)).toBe('Der Werkstoff');
    });

    it('falls back to the raw group name when the group has no snippet', () => {
        expect(methods.getGroupLabel.call(i18n, 'basic')).toBe('Basic information');
        expect(methods.getGroupLabel.call(i18n, 'customFields')).toBe('Custom Fields');
        expect(methods.getGroupLabel.call(i18n, 'custom')).toBe('custom');
    });

    it('matches the search term against both the label and the path', () => {
        const candidates = [
            candidate({ path: 'category.name' }),
            candidate({
                path: 'category.metaTitle',
                label: 'SEO heading',
                group: 'seo',
            }),
        ];

        const matchingByLabel = methods.filterCandidates.call(
            {
                ...i18n,
                searchTerm: 'category name',
                getCandidateLabel: methods.getCandidateLabel,
                getSourceLabel: methods.getSourceLabel,
            },
            candidates,
            'root',
        ) as ContentSystemMappingCandidate[];

        const matchingByPath = methods.filterCandidates.call(
            {
                ...i18n,
                searchTerm: 'metatitle',
                getCandidateLabel: methods.getCandidateLabel,
                getSourceLabel: methods.getSourceLabel,
            },
            candidates,
            'root',
        ) as ContentSystemMappingCandidate[];

        expect(matchingByLabel.map((entry) => entry.path)).toEqual(['category.name']);
        expect(matchingByPath.map((entry) => entry.path)).toEqual(['category.metaTitle']);
    });

    it('groups candidates by typed source and puts the root entity first', () => {
        const rootCandidate = candidate({ path: 'product.name', source: { type: 'root', id: 'product', path: 'name' } });
        const pluginCandidate = candidate({
            path: 'plugin:example.message',
            source: { type: 'plugin', id: 'example', path: 'message' },
        });
        const sourceGroups = methods.groupBySource.call(
            {},
            [
                pluginCandidate,
                rootCandidate,
            ],
            'root',
        ) as Array<{ key: string; candidates: ContentSystemMappingCandidate[] }>;

        expect(sourceGroups.map((group) => group.key)).toEqual([
            'root:root:product',
            'root:plugin:example',
        ]);
        expect(sourceGroups[0].candidates).toEqual([rootCandidate]);
        expect(sourceGroups[1].candidates).toEqual([pluginCandidate]);
    });

    it('keeps the catalogue order of non-root sources after the root entity', () => {
        const pluginCandidate = (id: string) =>
            candidate({ path: `plugin:${id}.message`, source: { type: 'plugin', id, path: 'message' } });
        const rootCandidate = candidate({ path: 'product.name', source: { type: 'root', id: 'product', path: 'name' } });

        const sourceGroups = methods.groupBySource.call(
            {},
            [
                rootCandidate,
                pluginCandidate('first'),
                pluginCandidate('second'),
                pluginCandidate('third'),
            ],
            'item',
        ) as Array<{ key: string }>;

        expect(sourceGroups.map((group) => group.key)).toEqual([
            'item:root:product',
            'item:plugin:first',
            'item:plugin:second',
            'item:plugin:third',
        ]);
    });

    it('offers the current item candidates in their own groups before the root candidates', () => {
        const rootCandidate = candidate();
        const itemCandidate = candidate({
            path: 'product.cover',
            source: { type: 'root', id: 'product', path: 'cover' },
        });

        const sourceGroups = computed.sourceGroups.call({
            candidates: [rootCandidate],
            itemCandidates: [itemCandidate],
            searchTerm: '',
            filterCandidates: methods.filterCandidates,
            groupBySource: methods.groupBySource,
        }) as Array<{ key: string; scope: string; candidates: ContentSystemMappingCandidate[] }>;

        expect(
            sourceGroups.map((group) => [
                group.key,
                group.scope,
            ]),
        ).toEqual([
            [
                'item:root:product',
                'item',
            ],
            [
                'root:root:category',
                'root',
            ],
        ]);
        expect(sourceGroups[0].candidates).toEqual([itemCandidate]);
    });

    it('keeps the source containing the current mapping active', () => {
        const rootGroup = {
            key: 'root:root:product',
            scope: 'root',
            type: 'root',
            id: 'product',
            candidates: [candidate()],
        };
        const pluginCandidate = candidate({
            path: 'plugin:example.message',
            source: { type: 'plugin', id: 'example', path: 'message' },
        });
        const pluginGroup = {
            key: 'root:plugin:example',
            scope: 'root',
            type: 'plugin',
            id: 'example',
            candidates: [pluginCandidate],
        };

        const active = computed.activeSourceGroup.call({
            sourceGroups: [
                rootGroup,
                pluginGroup,
            ],
            selectedSourceKey: null,
            currentPath: pluginCandidate.path,
            currentScope: 'root',
        });

        expect(active).toBe(pluginGroup);
    });

    it.each([
        'root',
        'item',
    ])('activates the %s group when the current mapping has that scope and both offer its path', (scope) => {
        const shared = candidate({ path: 'product.name', source: { type: 'root', id: 'product', path: 'name' } });
        const itemGroup = { key: 'item:root:product', scope: 'item', type: 'root', id: 'product', candidates: [shared] };
        const rootGroup = { key: 'root:root:product', scope: 'root', type: 'root', id: 'product', candidates: [shared] };

        const active = computed.activeSourceGroup.call({
            sourceGroups: [
                itemGroup,
                rootGroup,
            ],
            selectedSourceKey: null,
            currentPath: 'product.name',
            currentScope: scope,
        });

        expect(active).toBe(scope === 'item' ? itemGroup : rootGroup);
        expect(methods.isSelectedCandidate.call({ currentPath: 'product.name', currentScope: scope }, shared, 'item')).toBe(
            scope === 'item',
        );
    });

    it('labels root, current item and plugin sources for the left navigation', () => {
        expect(methods.getSourceLabel.call(i18n, 'root', 'root', 'product')).toBe('Root entity · Product');
        expect(methods.getSourceLabel.call(i18n, 'item', 'root', 'product')).toBe('Current item · Product');
        expect(methods.getSourceLabel.call(i18n, 'root', 'plugin', 'example')).toBe('plugin: example');
        expect(methods.getSourceLabel.call(i18n, 'item', 'plugin', 'example')).toBe('Current item · plugin: example');
    });

    it('counts current item candidates as available dynamic data', () => {
        expect(computed.hasCandidates.call({ candidates: [], itemCandidates: [candidate()] })).toBe(true);
        expect(computed.hasCandidates.call({ candidates: [], itemCandidates: [] })).toBe(false);
    });

    it('returns every candidate for an empty search term', () => {
        const candidates = [
            candidate({ path: 'category.name' }),
            candidate({ path: 'category.description' }),
        ];

        const matching = methods.filterCandidates.call(
            {
                ...i18n,
                searchTerm: '   ',
                getCandidateLabel: methods.getCandidateLabel,
                getSourceLabel: methods.getSourceLabel,
            },
            candidates,
            'root',
        ) as ContentSystemMappingCandidate[];

        expect(matching).toHaveLength(2);
    });

    it('matches custom fields by their configured label', () => {
        const configuredCandidate = candidate({
            path: 'product.customFields.material',
            label: 'material',
            labelTranslations: { 'en-GB': 'Material', 'de-DE': 'Werkstoff' },
            group: 'customFields',
        });

        const matching = methods.filterCandidates.call(
            {
                ...i18n,
                searchTerm: 'werkstoff',
                getCandidateLabel: methods.getCandidateLabel,
                getSourceLabel: methods.getSourceLabel,
            },
            [configuredCandidate],
            'root',
        ) as ContentSystemMappingCandidate[];

        expect(matching).toEqual([configuredCandidate]);
    });

    it('finds current item candidates by the current item source label', () => {
        const itemCandidate = candidate({ path: 'product.cover', source: { type: 'root', id: 'product', path: 'cover' } });
        const context = {
            ...i18n,
            searchTerm: 'current item',
            getCandidateLabel: methods.getCandidateLabel,
            getSourceLabel: methods.getSourceLabel,
        };

        expect(methods.filterCandidates.call(context, [itemCandidate], 'item')).toEqual([itemCandidate]);
        expect(methods.filterCandidates.call(context, [itemCandidate], 'root')).toEqual([]);
    });

    it('distinguishes an empty catalogue from an empty search result', () => {
        const noCandidates = computed.emptyStateDescription.call({
            ...i18n,
            hasCandidates: false,
        });
        const noResults = computed.emptyStateDescription.call({
            ...i18n,
            hasCandidates: true,
        });

        expect(noCandidates).toBe('sw-experience-studio.detail.elementSettings.mapping.noCandidates');
        expect(noResults).toBe('sw-experience-studio.detail.elementSettings.mapping.noSearchResults');
    });

    it('shows loading and failure states instead of the empty catalogue message', () => {
        const loading = computed.emptyStateDescription.call({
            ...i18n,
            isLoading: true,
            hasLoadError: false,
            hasCandidates: false,
        });
        const failed = computed.emptyStateDescription.call({
            ...i18n,
            isLoading: false,
            hasLoadError: true,
            hasCandidates: false,
        });

        expect(loading).toBe('Loading dynamic data...');
        expect(failed).toBe('Dynamic data could not be loaded.');
    });

    it('emits a retry request after candidate loading fails', () => {
        const $emit = jest.fn();

        methods.onRetry.call({ $emit });

        expect($emit).toHaveBeenCalledWith('retry');
    });

    it('emits the selected candidate with its scope so the caller can store its context type', () => {
        const $emit = jest.fn();
        const selected = candidate();

        methods.onSelectCandidate.call({ $emit }, selected, 'item');

        expect($emit.mock.calls).toEqual([
            [
                'select',
                selected,
                'item',
            ],
        ]);
    });
});
