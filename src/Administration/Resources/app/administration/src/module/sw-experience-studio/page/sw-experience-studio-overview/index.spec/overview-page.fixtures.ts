import { mount } from '@vue/test-utils';
import { reactive } from 'vue';
import type { Component } from 'vue';
import { routeLocationKey, routerKey } from 'vue-router';
import type { LocationQuery } from 'vue-router';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import { createGetOverview, loadSearchAtOnce, waitForTyping } from './overview-server.fixtures';
import type { OverviewServerState } from './overview-server.fixtures';

/**
 * The parts of the Overview that its specs render as they are, so a spec of the page tests what the merchant sees. A
 * spec renders more of them with the `parts` of `mountOverview`.
 */
const OVERVIEW_PARTS = [
    'sw-experience-studio-overview-header',
    'sw-experience-studio-overview-toolbar',
    'sw-experience-studio-overview-column-menu',
    'sw-experience-studio-overview-filter-pills',
    'sw-experience-studio-overview-grid',
    'sw-experience-studio-overview-card',
    'sw-experience-studio-overview-table',
    'sw-experience-studio-overview-details',
    'sw-experience-studio-overview-item-status',
    'sw-experience-studio-overview-empty-value',
    'sw-experience-studio-overview-nav',
    'sw-experience-studio-overview-nav-group',
    'sw-experience-studio-overview-assignment-row',
    'sw-experience-studio-overview-default-row',
    'sw-experience-studio-overview-confirm-delete-modal',
];

/** The names of the items of the list, in the grid and in the table. */
const ITEM_NAME_SELECTOR = '.sw-experience-studio-overview-card__name, .sw-experience-studio-overview-table__name';

const slotStub = { template: '<div><slot /></div>' };

/**
 * The stand-ins for the shell, for the Meteor components and for the children of the Overview whose output the specs
 * read. A menu shows its items at once, so a spec selects an item without opening the menu first.
 */
const STUBS: Record<string, Component | boolean> = {
    'sw-experience-studio-shell': slotStub,
    // Name the saved views and the labels that the left panel gets.
    'sw-experience-studio-overview-saved-view-list': {
        props: ['views'],
        template: '<ul><li v-for="entry in views" :key="entry.id" class="saved-view-stub">{{ entry.name }}</li></ul>',
    },
    'sw-experience-studio-overview-label-list': {
        props: ['labels'],
        template: '<ul><li v-for="label in labels" :key="label.id" class="label-stub">{{ label.name }}</li></ul>',
    },
    'mt-dropdown-menu-root': slotStub,
    'mt-dropdown-menu-trigger': slotStub,
    'mt-dropdown-menu-portal': slotStub,
    'mt-dropdown-menu-sub': slotStub,
    'mt-action-menu': slotStub,
    'mt-action-menu-group': slotStub,
    'mt-action-menu-item': {
        emits: ['select'],
        template: '<button type="button" @click="$emit(\'select\', { preventDefault() {} })"><slot /></button>',
    },
    'mt-modal-root': slotStub,
    'mt-modal': {
        props: ['title'],
        template: '<div class="modal"><h2 class="modal-title">{{ title }}</h2><slot /><slot name="footer" /></div>',
    },
    'mt-loader': true,
    'mt-icon': true,
    'mt-status-dot': true,
    'mt-text': { props: ['as'], template: '<component :is="as || \'span\'"><slot /></component>' },
    'mt-badge': { template: '<span><slot /></span>' },
    'mt-segmented-control': {
        props: ['actions'],
        template:
            '<div><button v-for="action in actions" :key="action.id" type="button" :data-display="action.id" :aria-pressed="action.isPressed" @click="action.onClick()"></button></div>',
    },
    'mt-search': {
        inheritAttrs: false,
        props: ['modelValue'],
        emits: ['update:modelValue'],
        template:
            '<input class="search-stub" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
    },
    'mt-select': {
        inheritAttrs: false,
        props: ['modelValue', 'options'],
        emits: ['update:modelValue'],
        template:
            '<select class="sort-stub" :value="modelValue" @change="$emit(\'update:modelValue\', $event.target.value)"><option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option></select>',
    },
    'mt-button': { template: '<button type="button"><slot /></button>' },
    'mt-empty-state': {
        props: ['headline', 'description'],
        template: '<div><p>{{ headline }}</p><p>{{ description }}</p><slot name="button" /></div>',
    },
};

async function renderAsTheyAre(names: string[]): Promise<Record<string, Component>> {
    const parts = await Promise.all(names.map(async (name) => [name, await wrapTestComponent(name, { sync: true })]));

    return Object.fromEntries(parts) as Record<string, Component>;
}

type RouteLocation = { name: string; query?: LocationQuery; params?: Record<string, string> };

/** A fake route and router with a history, which `back` goes through. */
function createRoute(query: LocationQuery) {
    const route = reactive<{ name: string; query: LocationQuery }>({ name: 'sw.experience.studio.index', query });
    const history: RouteLocation[] = [];
    const navigate = (location: RouteLocation, addHistoryStep: boolean) => {
        if (addHistoryStep) {
            history.push({ name: route.name, query: route.query });
        }
        route.name = location.name;
        route.query = location.query ?? {};

        return Promise.resolve();
    };
    const router = {
        push: jest.fn((location: RouteLocation) => navigate(location, true)),
        replace: jest.fn((location: RouteLocation) => navigate(location, false)),
        resolve: jest.fn((location: RouteLocation) => ({
            href: `#/${[location.name, ...Object.values(location.params ?? {})].join('/')}`,
        })),
        back: () => {
            const previous = history.pop();

            if (previous) {
                route.name = previous.name;
                route.query = previous.query ?? {};
            }
        },
    };

    return { route, router };
}

/** A request that changes items, which a spec answers when its flow sends it. */
function changeRequest() {
    return jest.fn<Promise<unknown>, never[]>(() => Promise.resolve());
}

/**
 * An item of the Overview; its id follows from its name.
 *
 * @private
 * @sw-package discovery
 */
export function overviewItem(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: (overrides.name ?? 'layout').toLowerCase().replace(/\s+/g, '-'),
        name: 'Layout',
        kind: 'landing_page',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: null,
        assignedCount: 0,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
        ...overrides,
    };
}

/**
 * The key of the user config that stores the choice between grid and table.
 *
 * @private
 * @sw-package discovery
 */
export const DISPLAY_MODE_KEY = 'experience-studio.overview.displayMode';

/**
 * A translation that shows the values of a snippet, so a spec can read the names and numbers in it.
 *
 * @private
 * @sw-package discovery
 */
export function translateWithValues(key: string, values?: Record<string, unknown>): string {
    return values ? `${key} ${JSON.stringify(values)}` : key;
}

/**
 * What the Overview of a spec lists and loads, and who uses it.
 *
 * @private
 * @sw-package discovery
 */
export interface OverviewSetup {
    items: ContentSystemLayoutOverviewItem[];
    workspaces?: ContentSystemLayoutOverviewWorkspace[];
    labels?: ContentSystemLayoutLabel[];
    savedViews?: ContentSystemLayoutOverviewSavedView[];
    query?: LocationQuery;
    userConfig?: Record<string, unknown>;
    /** The privileges of the user; a user with every privilege when not given. */
    privileges?: string[];
    translate?: (key: string, parameters?: Record<string, unknown>) => string;
    /** The requests that fail: for the saved views, the labels or the choice between grid and table. */
    failingRequests?: ('savedViews' | 'labels' | 'userConfig')[];
    /** More children of the Overview that the spec renders as they are, such as the bulk bar. */
    parts?: string[];
    /** Stand-ins for children whose props the spec reads or whose events it emits; they replace the default ones. */
    stubs?: Record<string, Component | boolean>;
    /** Whether the search waits until the merchant stops typing, as in the Administration, instead of loading at once. */
    waitForTyping?: boolean;
}

/**
 * Mounts the Overview with its parts, a fake route and router with a history, and fake services that answer from
 * the given items, and returns the actions and queries the specs use. The requests that change items succeed without
 * an answer, so a spec of such a flow answers them, see `copy`, `delete`, `assign`, `unassign` and `deleteView`.
 *
 * @private
 * @sw-package discovery
 */
export async function mountOverview({
    items,
    workspaces = [],
    labels = [],
    savedViews = [],
    query = {},
    userConfig = {},
    privileges,
    translate,
    failingRequests = [],
    parts = [],
    stubs = {},
    waitForTyping: searchWaitsForTyping = false,
}: OverviewSetup) {
    const { route, router } = createRoute(query);
    const server: OverviewServerState = { items, workspaces, labels };
    const answer = <T>(request: 'savedViews' | 'labels' | 'userConfig', value: T): Promise<T> => {
        return failingRequests.includes(request) ? Promise.reject(new Error('failed')) : Promise.resolve(value);
    };
    const overviewService = { getOverview: createGetOverview(server), copy: changeRequest(), delete: changeRequest() };
    const viewService = { getViews: jest.fn(() => answer('savedViews', savedViews)), deleteView: changeRequest() };
    const labelService = {
        getLabels: jest.fn(() => answer('labels', server.labels ?? [])),
        assign: changeRequest(),
        unassign: changeRequest(),
    };
    const userConfigService = {
        search: jest.fn(() => answer('userConfig', { data: userConfig })),
        upsert: jest.fn((data: Record<string, unknown>) => {
            Object.assign(userConfig, data);

            return Promise.resolve();
        }),
    };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return {
            contentSystemLayoutOverviewService: overviewService,
            contentSystemLayoutOverviewViewService: viewService,
            contentSystemLayoutLabelService: labelService,
            userConfigService,
        }[name];
    }) as never);

    if (searchWaitsForTyping) {
        waitForTyping();
    } else {
        loadSearchAtOnce();
    }

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview', { sync: true }), {
        attachTo: document.body,
        global: {
            mocks: { $route: route, $router: router, ...(translate ? { $t: translate } : {}) },
            provide: {
                [routeLocationKey]: route,
                [routerKey]: router,
                acl: { can: (privilege: string) => privileges?.includes(privilege) ?? true },
            },
            stubs: {
                ...STUBS,
                ...(await renderAsTheyAre([...OVERVIEW_PARTS, ...parts])),
                ...stubs,
            },
        },
    });

    await flushPromises();

    const click = async (selector: string) => {
        await wrapper.get(selector).trigger('click');
        await flushPromises();
    };
    const itemButton = (id: string) => wrapper.get(`[data-item-id="${id}"]`);

    return {
        wrapper,
        route,
        router,
        server,
        overviewService,
        viewService,
        labelService,
        userConfigService,
        click,
        itemButton,
        listedNames: () => wrapper.findAll(ITEM_NAME_SELECTOR).map((name) => name.text()),
        views: () =>
            wrapper
                .findAll('.sw-experience-studio-overview-nav__views [data-nav-item]')
                .map((view) => view.attributes('data-nav-item')),
        selectView: (view: string) => click(`.sw-experience-studio-overview-nav__views [data-nav-item="${view}"]`),
        search: async (term: string) => {
            await wrapper.get('.search-stub').setValue(term);
            await flushPromises();
        },
        selectItem: (id: string) => click(`[data-item-id="${id}"]`),
        details: () => wrapper.find('.sw-experience-studio-overview-details'),
        goBack: async () => {
            router.back();
            await flushPromises();
        },
    };
}

/**
 * Items for the specs that mount the Overview with `mountOverview`.
 *
 * @private
 * @sw-package discovery
 */
export const OVERVIEW_ITEMS = {
    summerSale: overviewItem({ name: 'Summer sale' }),
    inspiration: overviewItem({ name: 'Inspiration', lastEditedAt: '2026-11-20T10:00:00.000+00:00' }),
    saleCategory: overviewItem({ name: 'Sale category', kind: 'category', usage: 4, assignedCount: 4 }),
    productDetail: overviewItem({ name: 'Product Detail', kind: 'product', usage: 7, assignedCount: 7, default: true }),
    productDetailWide: overviewItem({ name: 'Product Detail Wide', kind: 'product', usage: 68, assignedCount: 68 }),
    productDetailOld: overviewItem({ name: 'Product Detail Old', kind: 'product', usage: 0, unused: true }),
};
