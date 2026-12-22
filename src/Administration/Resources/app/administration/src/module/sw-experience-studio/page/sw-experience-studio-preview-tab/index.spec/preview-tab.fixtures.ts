import { mount } from '@vue/test-utils';
import { defineComponent, h, type PropType } from 'vue';
import metaInfoPlugin from 'src/app/plugin/meta-info.plugin';
import type CriteriaType from 'src/core/data/criteria.data';
import type RepositoryFactory from 'src/core/data/repository-factory.data';
import type { PreviewTabSelection } from '../../../util/preview-tab-link.util';

type FakeLanguage = { id: string; name: string; active: boolean };
type FakeSalesChannel = { id: string; name: string; languageId: string; languages: FakeLanguage[] };
type FakeLayout = {
    id: string;
    name: string;
    rootSource?: string;
    layout: Array<{ id: string; component: string; heading?: string }>;
    productContentLayouts?: Array<{ productId: string }>;
    landingPageContentLayouts?: Array<{ landingPageId: string }>;
};

/**
 * The shop that the preview tab reads in a test, reset before each test.
 *
 * @sw-package discovery
 * @private
 */
export const previewTabData = {
    layouts: {} as Record<string, FakeLayout>,
    layoutReadError: null as Error | null,
    /** The criteria of every read of a layout. */
    layoutReads: [] as CriteriaType[],
    salesChannels: [] as FakeSalesChannel[],
    salesChannelReadError: null as Error | null,
    categories: [] as string[],
    products: [] as string[],
    landingPages: [] as string[],
    entityTypes: [] as string[],
    entityTypeReadError: null as Error | null,
    /** Reads of these sales channels wait for their promise, to answer requests out of order. */
    salesChannelReadGates: {} as Record<string, Promise<void>>,
    router: { replace: jest.fn() },
};

const english = { id: 'english', name: 'English', active: true };
const deutsch = { id: 'deutsch', name: 'Deutsch', active: true };
const francais = { id: 'francais', name: 'Français', active: true };

/**
 * A failed request of the API client, with the status of its response.
 *
 * @private
 */
export function requestError(status: number): Error {
    return Object.assign(new Error(`Request failed with status code ${status}`), { response: { status } });
}

/** @private */
export function resetPreviewTabData(): void {
    previewTabData.layouts = {
        'summer-sale': {
            id: 'summer-sale',
            name: 'Summer Sale',
            rootSource: 'category',
            layout: [{ id: 'heading', component: 'Sw:Content:Text', heading: 'Summer Sale' }],
        },
        'about-us': {
            id: 'about-us',
            name: 'About us',
            layout: [{ id: 'heading', component: 'Sw:Content:Text', heading: 'About us' }],
        },
    };
    previewTabData.salesChannels = [
        { id: 'storefront', name: 'Storefront', languageId: 'english', languages: [english, deutsch] },
        { id: 'storefront-ch', name: 'Storefront CH', languageId: 'deutsch', languages: [deutsch, francais] },
    ];
    previewTabData.categories = ['summer-shoes', 'winter-boots'];
    previewTabData.products = [];
    previewTabData.landingPages = [];
    previewTabData.entityTypes = ['product', 'category', 'landing_page'];
    previewTabData.layoutReadError = null;
    previewTabData.layoutReads = [];
    previewTabData.salesChannelReadError = null;
    previewTabData.entityTypeReadError = null;
    previewTabData.salesChannelReadGates = {};
    previewTabData.router = { replace: jest.fn() };
    document.title = '';
}

/** @private */
export function registerEntityTypeService(): void {
    // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- Register the local entity type service stub for this suite.
    Shopware.Service().register('contentSystemEntityTypeService', () => ({
        getEntityTypes: () =>
            previewTabData.entityTypeReadError
                ? Promise.reject(previewTabData.entityTypeReadError)
                : Promise.resolve(previewTabData.entityTypes),
    }));
}

function idFilter(criteria: CriteriaType): string | null {
    const filter = criteria.filters.find((item) => (item as { field?: string }).field === 'id') as
        | { value: string }
        | undefined;

    return filter?.value ?? null;
}

function collection<T extends { id: string }>(items: T[]) {
    return Object.assign([...items], { first: () => items[0] ?? null });
}

const repositoryFactory = {
    create: (entity: string) => {
        if (entity === 'content_layout') {
            return {
                get: (id: string, _context: unknown, criteria: CriteriaType) => {
                    const { layouts, layoutReadError } = previewTabData;
                    previewTabData.layoutReads.push(criteria);

                    return layoutReadError
                        ? Promise.reject(layoutReadError)
                        : Promise.resolve(layouts[id] ? structuredClone(layouts[id]) : null);
                },
            };
        }

        if (entity === 'sales_channel') {
            return {
                search: (criteria: CriteriaType) => {
                    const id = idFilter(criteria);
                    const channels = previewTabData.salesChannels.filter((channel) => !id || channel.id === id);

                    // Like the API, the shop answers in the order of the names when the criteria asks for it.
                    if (criteria.sortings.some((sorting) => sorting.field === 'name')) {
                        channels.sort((first, second) => first.name.localeCompare(second.name));
                    }

                    return Promise.resolve(collection(channels));
                },
                get: async (id: string) => {
                    await previewTabData.salesChannelReadGates[id];
                    const { salesChannels, salesChannelReadError } = previewTabData;

                    if (salesChannelReadError) {
                        throw salesChannelReadError;
                    }

                    return salesChannels.find((channel) => channel.id === id) ?? null;
                },
            };
        }

        const entityIds = () => {
            if (entity === 'product') {
                return previewTabData.products;
            }

            return entity === 'landing_page' ? previewTabData.landingPages : previewTabData.categories;
        };

        return {
            searchIds: (criteria: CriteriaType) =>
                Promise.resolve({ data: entityIds().filter((id) => criteria.ids.includes(id)) }),
            search: () => Promise.resolve(collection(entityIds().map((id) => ({ id })))),
        };
    },
};

/** @private */
export const previewStub = defineComponent({
    name: 'SwExperienceStudioPreview',
    props: {
        layout: { type: Object as PropType<FakeLayout | null>, default: null },
        viewport: { type: String, default: null },
        salesChannelId: { type: String, default: null },
        entityType: { type: String, default: null },
        entityId: { type: String, default: null },
        languageId: { type: String, default: null },
        interactionMode: { type: String, default: null },
    },
    setup: (props) => () => h('div', { class: 'preview-stub' }, props.layout?.layout[0]?.heading ?? ''),
});

const entitySelectStub = defineComponent({
    props: {
        entity: { type: String, default: null },
        value: { type: String, default: null },
        label: { type: String, default: null },
        criteria: { type: Object, default: null },
    },
    emits: ['update:value'],
    setup: (props) => () => h('div', { class: 'entity-select-stub', 'data-entity': props.entity }, props.label),
});

const selectStub = defineComponent({
    props: {
        modelValue: { type: String, default: null },
        options: { type: Array, default: () => [] },
        label: { type: String, default: null },
    },
    emits: ['update:model-value'],
    setup: (props) => () => h('div', { class: 'select-stub' }, props.label),
});

/** @private */
export async function createWrapper(
    selection: PreviewTabSelection = {},
    layoutId = 'summer-sale',
    shop: Pick<RepositoryFactory, 'create'> = repositoryFactory as never,
) {
    // The plugin refuses a second installation, but every mounted app installs it again.
    (metaInfoPlugin as unknown as { pluginInstalled: boolean }).pluginInstalled = false;
    const wrapper = mount(await wrapTestComponent('sw-experience-studio-preview-tab', { sync: true }), {
        props: { layoutId, selection },
        global: {
            plugins: [metaInfoPlugin],
            provide: {
                repositoryFactory: shop,
                contentSystemLayoutWriteService: { write: jest.fn(), liveRevisionIds: jest.fn().mockResolvedValue({}) },
            },
            mocks: {
                $router: previewTabData.router,
                $createTitle: (identifier: string | null) => [identifier, 'Experience Studio'].filter(Boolean).join(' | '),
            },
            stubs: {
                'sw-experience-studio-preview': previewStub,
                'sw-entity-single-select': entitySelectStub,
                'mt-select': selectStub,
                'mt-loader': true,
                'sw-experience-studio-viewport-switch': await wrapTestComponent('sw-experience-studio-viewport-switch', {
                    sync: true,
                }),
                'sw-experience-studio-icon-button': await wrapTestComponent('sw-experience-studio-icon-button', {
                    sync: true,
                }),
            },
        },
    });
    await flushPromises();

    return wrapper;
}

/** @private */
export type Wrapper = Awaited<ReturnType<typeof createWrapper>>;

/** @private */
export function preview(wrapper: Wrapper) {
    return wrapper.getComponent(previewStub).props();
}

/** @private */
export function fields(wrapper: Wrapper) {
    return [...wrapper.findAllComponents(entitySelectStub), ...wrapper.findAllComponents(selectStub)];
}

/** @private */
export function propOf(item: ReturnType<typeof fields>[number] | null, key: string): unknown {
    return item ? (item.props() as Record<string, unknown>)[key] : undefined;
}

/** @private */
export function field(wrapper: Wrapper, label: string) {
    return fields(wrapper).find((item) => propOf(item, 'label') === label) ?? null;
}

/** @private */
export const ENTITY = 'sw-experience-studio.detail.toolbar.previewEntity';
/** @private */
export const LANGUAGE = 'sw-experience-studio.detail.toolbar.previewLanguage';
/** @private */
export const VIEWPORTS = [
    'sw-experience-studio.detail.toolbar.viewportMobile',
    'sw-experience-studio.detail.toolbar.viewportTablet',
    'sw-experience-studio.detail.toolbar.viewportDesktop',
];
/** @private */
export const DESKTOP = 'sw-experience-studio.detail.toolbar.viewportDesktop';

/** @private */
export function viewportButtons(wrapper: Wrapper) {
    return wrapper.findAll('.sw-experience-studio-viewport-switch button');
}

/** @private */
export function viewportLabels(wrapper: Wrapper) {
    return viewportButtons(wrapper).map((button) => button.attributes('aria-label'));
}

/** @private */
export function viewportButton(wrapper: Wrapper, label: string) {
    const button = viewportButtons(wrapper).find((item) => item.attributes('aria-label') === label);

    if (!button) {
        throw new Error(`No viewport button "${label}"`);
    }

    return button;
}

/** @private */
export function pressedViewport(wrapper: Wrapper) {
    return viewportButtons(wrapper)
        .filter((button) => button.attributes('aria-pressed') === 'true')
        .map((button) => button.attributes('aria-label'));
}

/** @private */
export const SALES_CHANNEL = 'sw-experience-studio.detail.toolbar.previewSalesChannel';
