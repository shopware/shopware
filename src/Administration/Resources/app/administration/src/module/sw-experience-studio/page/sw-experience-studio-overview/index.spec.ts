import { mount } from '@vue/test-utils';
import { reactive } from 'vue';
import type { LocationQuery } from 'vue-router';
import { getExperienceStudioShellStore } from '../../store/experience-studio-shell.store';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

type RouteLocation = { name: string; query?: LocationQuery; params?: Record<string, string> };

function item(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: (overrides.name ?? 'layout').toLowerCase().replace(/\s+/g, '-'),
        name: 'Layout',
        kind: 'landing_page',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: null,
        assignedCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        ...overrides,
    };
}

const DISPLAY_MODE_KEY = 'experience-studio.overview.displayMode';

interface Setup {
    items: ContentSystemLayoutOverviewItem[];
    query?: LocationQuery;
    userConfig?: Record<string, unknown>;
    translate?: (key: string, parameters?: Record<string, unknown>) => string;
}

async function createWrapper({ items, query = {}, userConfig = {}, translate }: Setup) {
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
        back: () => {
            const previous = history.pop();

            if (previous) {
                route.name = previous.name;
                route.query = previous.query ?? {};
            }
        },
    };
    const overviewService = { getItems: jest.fn(() => Promise.resolve(items)) };
    const userConfigService = {
        search: jest.fn(() => Promise.resolve({ data: userConfig })),
        upsert: jest.fn((data: Record<string, unknown>) => {
            Object.assign(userConfig, data);

            return Promise.resolve();
        }),
    };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewService: overviewService, userConfigService }[name];
    }) as never);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview', { sync: true }), {
        attachTo: document.body,
        global: {
            mocks: { $route: route, $router: router, ...(translate ? { $t: translate } : {}) },
            provide: { acl: { can: () => true } },
            stubs: {
                'sw-experience-studio-shell': { template: '<div><slot /></div>' },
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
            },
        },
    });

    await flushPromises();

    const listedNames = () => wrapper.findAll('.sw-experience-studio-overview__item-name').map((name) => name.text());
    const views = () => wrapper.findAll('.sw-experience-studio-overview__view').map((view) => view.attributes('data-view'));
    const selectView = async (view: string) => {
        await wrapper.get(`.sw-experience-studio-overview__view[data-view="${view}"]`).trigger('click');
        await flushPromises();
    };
    const search = async (term: string) => {
        await wrapper.get('.search-stub').setValue(term);
        await flushPromises();
    };
    const itemButton = (id: string) => wrapper.get(`.sw-experience-studio-overview__item[data-item-id="${id}"]`);
    const selectItem = async (id: string) => {
        await itemButton(id).trigger('click');
        await flushPromises();
    };
    const details = () => wrapper.find('.sw-experience-studio-overview__details');
    const goBack = async () => {
        router.back();
        await flushPromises();
    };

    return {
        wrapper,
        route,
        router,
        overviewService,
        userConfigService,
        listedNames,
        views,
        selectView,
        search,
        itemButton,
        selectItem,
        details,
        goBack,
    };
}

/**
 * The behaviour is agreed in specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview', () => {
    let view: Awaited<ReturnType<typeof createWrapper>>;

    const summerSale = item({ name: 'Summer sale' });
    const inspiration = item({ name: 'Inspiration', lastEditedAt: '2026-11-20T10:00:00.000+00:00' });
    const saleCategory = item({ name: 'Sale category', kind: 'category', usage: 4, assignedCount: 4 });
    const productDetail = item({ name: 'Product Detail', kind: 'product', usage: 187, assignedCount: 7, default: true });
    const productDetailWide = item({ name: 'Product Detail Wide', kind: 'product', usage: 68, assignedCount: 68 });
    const productDetailOld = item({ name: 'Product Detail Old', kind: 'product', usage: 0, unused: true });

    afterEach(() => {
        view?.wrapper.unmount();
        jest.restoreAllMocks();
        getExperienceStudioShellStore().$reset();
    });

    /** @behavior */
    it('opens with all items and shows the number of items of each view', async () => {
        view = await createWrapper({ items: [productDetail, saleCategory, summerSale] });

        expect(view.listedNames()).toHaveLength(3);
        expect(view.views()).toEqual([
            'all',
            'product',
            'category',
            'landing_page',
        ]);
        expect(view.wrapper.get('[data-view="all"] .sw-experience-studio-overview__view-count').text()).toBe('3');
        expect(view.wrapper.get('[data-view="product"] .sw-experience-studio-overview__view-count').text()).toBe('1');
        expect(view.wrapper.get('.sw-experience-studio-overview__heading').text()).toContain('(3)');
        expect(view.wrapper.findAll('.sw-experience-studio-overview__item-kind').map((kind) => kind.text())).toEqual([
            'sw-experience-studio.overview.kind.product',
            'sw-experience-studio.overview.kind.category',
            'sw-experience-studio.overview.kind.landingPage',
        ]);
    });

    /** @behavior */
    it('clears the search and the selection for a different view @spec:ES-OVERVIEW-003', async () => {
        view = await createWrapper({ items: [summerSale, inspiration, productDetail] });

        await view.search('sale');
        await view.selectItem('summer-sale');
        expect(view.details().exists()).toBe(true);

        await view.selectView('landing_page');

        expect(view.listedNames()).toEqual(['Summer sale', 'Inspiration']);
        expect((view.wrapper.get('.search-stub').element as HTMLInputElement).value).toBe('');
        expect(view.details().exists()).toBe(false);
    });

    /** @behavior */
    it('shows the previous view with its search, sort order and selection after the back button', async () => {
        view = await createWrapper({ items: [summerSale, inspiration, productDetail] });

        await view.selectView('landing_page');
        await view.search('sale');
        await view.wrapper.get('.sort-stub').setValue('name');
        await flushPromises();
        await view.selectItem('summer-sale');
        await view.selectView('product');

        expect(view.listedNames()).toEqual(['Product Detail']);

        await view.goBack();

        expect(view.wrapper.get('[data-view="landing_page"]').attributes('aria-current')).toBe('page');
        expect((view.wrapper.get('.search-stub').element as HTMLInputElement).value).toBe('sale');
        expect(view.route.query.sort).toBe('name');
        expect(view.listedNames()).toEqual(['Summer sale']);
        expect(view.details().text()).toContain('Summer sale');
    });

    /** @behavior */
    it('shows no selection after the back button when the item is gone @spec:ES-OVERVIEW-038', async () => {
        const oldCampaign = item({ name: 'Old campaign' });
        const items = [oldCampaign, summerSale, productDetail];

        view = await createWrapper({ items });
        await view.selectView('landing_page');
        await view.selectItem('old-campaign');
        await view.selectView('product');

        // A different user deletes the page.
        view.overviewService.getItems.mockResolvedValue([summerSale, productDetail]);
        await view.goBack();

        expect(view.wrapper.get('[data-view="landing_page"]').attributes('aria-current')).toBe('page');
        expect(view.listedNames()).toEqual(['Summer sale']);
        expect(view.wrapper.find('.sw-experience-studio-overview__item[aria-pressed="true"]').exists()).toBe(false);
        expect(view.details().exists()).toBe(false);
    });

    /** @behavior */
    it('adds a history step for a view and a sort order, but not for the search and the selection', async () => {
        view = await createWrapper({ items: [summerSale, inspiration] });

        await view.selectView('landing_page');
        await view.wrapper.get('.sort-stub').setValue('name');
        await flushPromises();
        expect(view.router.push).toHaveBeenCalledTimes(2);

        await view.search('sale');
        await view.selectItem('summer-sale');
        expect(view.router.push).toHaveBeenCalledTimes(2);

        await view.goBack();
        expect(view.route.query).toEqual({ view: 'landing_page' });

        await view.goBack();
        expect(view.route.query).toEqual({});
    });

    /** @behavior */
    it('keeps the view, the search and the sort order of the route after a reload', async () => {
        view = await createWrapper({
            items: [
                summerSale,
                item({ name: 'Black Week Sale' }),
                inspiration,
                productDetail,
            ],
            query: { view: 'landing_page', search: 'sale', sort: 'name', direction: 'asc' },
        });

        expect(view.wrapper.get('[data-view="landing_page"]').attributes('aria-current')).toBe('page');
        expect((view.wrapper.get('.search-stub').element as HTMLInputElement).value).toBe('sale');
        expect(view.listedNames()).toEqual(['Black Week Sale', 'Summer sale']);
    });

    /** @behavior */
    it('shows the status and an unused template without a warning @spec:ES-OVERVIEW-004', async () => {
        view = await createWrapper({ items: [productDetail, productDetailWide, productDetailOld] });

        await view.selectView('product');

        expect(view.wrapper.findAll('.sw-experience-studio-overview__item-status').map((status) => status.text())).toEqual([
            'sw-experience-studio.overview.status.published',
            'sw-experience-studio.overview.status.published',
            'sw-experience-studio.overview.status.published',
        ]);

        const oldUsage = view.itemButton('product-detail-old').get('.sw-experience-studio-overview__item-fact');
        expect(oldUsage.text()).toBe('sw-experience-studio.overview.usage.notUsed');
        expect(view.wrapper.find('[role="alert"]').exists()).toBe(false);
        expect(view.wrapper.find('.mt-banner').exists()).toBe(false);

        await view.selectView('unused');
        expect(view.listedNames()).toEqual(['Product Detail Old']);
    });

    /** @behavior */
    it('searches the current view and offers to search all items @spec:ES-OVERVIEW-007', async () => {
        view = await createWrapper({ items: [summerSale, inspiration, saleCategory] });

        await view.selectView('landing_page');
        await view.search('sale');
        expect(view.listedNames()).toEqual(['Summer sale']);

        await view.search('category');
        expect(view.listedNames()).toEqual([]);

        await view.wrapper.get('.sw-experience-studio-overview__search-all').trigger('click');
        await flushPromises();

        expect(view.wrapper.get('[data-view="all"]').attributes('aria-current')).toBe('page');
        expect((view.wrapper.get('.search-stub').element as HTMLInputElement).value).toBe('category');
        expect(view.listedNames()).toEqual(['Sale category']);
    });

    /** @behavior */
    it('keeps the selection between grid and table, and the choice for a different view @spec:ES-OVERVIEW-008', async () => {
        view = await createWrapper({ items: [summerSale, inspiration, productDetail] });

        expect(view.wrapper.find('.sw-experience-studio-overview__grid').exists()).toBe(true);
        await view.selectItem('summer-sale');

        await view.wrapper.get('[data-display="table"]').trigger('click');
        await flushPromises();

        expect(view.wrapper.find('.sw-experience-studio-overview__table').exists()).toBe(true);
        expect(view.itemButton('summer-sale').attributes('aria-pressed')).toBe('true');
        expect(view.details().text()).toContain('Summer sale');

        await view.selectView('landing_page');

        expect(view.wrapper.find('.sw-experience-studio-overview__table').exists()).toBe(true);
        expect(view.wrapper.find('.sw-experience-studio-overview__grid').exists()).toBe(false);
    });

    /** @behavior */
    it('keeps the choice between grid and table for each user @spec:ES-OVERVIEW-044', async () => {
        const annasConfig: Record<string, unknown> = {};
        const bensConfig: Record<string, unknown> = {};

        view = await createWrapper({ items: [summerSale], userConfig: annasConfig });
        expect(view.wrapper.find('.sw-experience-studio-overview__grid').exists()).toBe(true);

        await view.wrapper.get('[data-display="table"]').trigger('click');
        await flushPromises();
        expect(annasConfig).toEqual({ [DISPLAY_MODE_KEY]: ['table'] });
        view.wrapper.unmount();

        // Anna reloads the page, and opens the Overview again on the next day.
        view = await createWrapper({ items: [summerSale], userConfig: annasConfig });
        expect(view.wrapper.find('.sw-experience-studio-overview__table').exists()).toBe(true);
        view.wrapper.unmount();

        view = await createWrapper({ items: [summerSale], userConfig: bensConfig });
        expect(view.wrapper.find('.sw-experience-studio-overview__grid').exists()).toBe(true);
    });

    /** @behavior */
    it('does not change grid or table with the back button', async () => {
        view = await createWrapper({ items: [summerSale, productDetail] });

        await view.selectView('landing_page');
        await view.wrapper.get('[data-display="table"]').trigger('click');
        await flushPromises();
        await view.goBack();

        expect(view.wrapper.find('.sw-experience-studio-overview__table').exists()).toBe(true);
    });

    /** @behavior */
    it('sorts the table by a column and reverses the order with a second click', async () => {
        view = await createWrapper({
            items: [productDetail, productDetailWide, productDetailOld],
            userConfig: { [DISPLAY_MODE_KEY]: ['table'] },
        });

        await view.wrapper.get('.sw-experience-studio-overview__column-sort[data-column="usage"]').trigger('click');
        await flushPromises();
        expect(view.listedNames()).toEqual(['Product Detail', 'Product Detail Wide', 'Product Detail Old']);

        await view.wrapper.get('.sw-experience-studio-overview__column-sort[data-column="usage"]').trigger('click');
        await flushPromises();
        expect(view.listedNames()).toEqual(['Product Detail Old', 'Product Detail Wide', 'Product Detail']);
        expect(view.wrapper.get('th[aria-sort="ascending"]').text()).toBe('sw-experience-studio.overview.sort.usage');
    });

    /** @behavior */
    it('shows the information about the selected item next to the list', async () => {
        view = await createWrapper({ items: [productDetail, productDetailWide] });

        await view.selectView('product');
        await view.selectItem('product-detail-wide');

        const detail = (name: string) => view.details().get(`[data-detail="${name}"]`);

        expect(view.details().get('h2').text()).toBe('Product Detail Wide');
        expect(detail('kind').text()).toBe('sw-experience-studio.overview.kind.product');
        expect(detail('status').text()).toBe('sw-experience-studio.overview.status.published');
        expect(detail('usage').text()).toBe('sw-experience-studio.overview.usage.product');
        expect(detail('default').text()).toBe('sw-experience-studio.overview.default.none');
        expect(detail('assigned').text()).toBe('sw-experience-studio.overview.assigned.product');
        expect(detail('lastEdit').get('time').attributes('datetime')).toBe(productDetailWide.lastEditedAt);
        expect(detail('created').get('time').attributes('datetime')).toBe(productDetailWide.createdAt);
        expect(view.listedNames()).toEqual(['Product Detail', 'Product Detail Wide']);

        await view.selectItem('product-detail');

        expect(view.details().get('h2').text()).toContain('Product Detail');
        expect(detail('default').text()).toBe('sw-experience-studio.overview.default.all');
    });

    /** @behavior */
    it('names the sales channels in which a template is the default', async () => {
        const b2b = item({
            name: 'Product Detail B2B',
            kind: 'product',
            usage: 9,
            defaultSalesChannels: [{ id: 'b2b', name: 'Madame Pinsel B2B' }],
        });
        const translate = (key: string, parameters?: Record<string, unknown>) => {
            return typeof parameters?.salesChannels === 'string' ? `${key}: ${parameters.salesChannels}` : key;
        };

        view = await createWrapper({ items: [b2b], translate });
        await view.selectItem('product-detail-b2b');

        expect(view.details().get('[data-detail="default"]').text()).toBe(
            'sw-experience-studio.overview.default.salesChannels: Madame Pinsel B2B',
        );
    });

    /** @behavior */
    it('selects the next item and opens the editor with the keyboard @spec:ES-OVERVIEW-030', async () => {
        view = await createWrapper({
            items: [summerSale, inspiration],
            userConfig: { [DISPLAY_MODE_KEY]: ['table'] },
        });

        expect(view.listedNames()).toEqual(['Summer sale', 'Inspiration']);
        await view.selectItem('summer-sale');
        expect(view.details().text()).toContain('Summer sale');

        await view.itemButton('summer-sale').trigger('keydown', { key: 'ArrowDown' });
        await flushPromises();

        expect(view.itemButton('inspiration').attributes('aria-pressed')).toBe('true');
        expect(view.details().get('h2').text()).toBe('Inspiration');
        expect(document.activeElement).toBe(view.itemButton('inspiration').element);

        await view.itemButton('inspiration').trigger('keydown', { key: 'Enter', ctrlKey: true });

        expect(view.router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.detail',
            params: { id: 'inspiration' },
        });
    });

    /** @behavior */
    it('opens the selected item in the editor and remembers the Overview for the way back', async () => {
        view = await createWrapper({ items: [summerSale, inspiration] });

        await view.selectView('landing_page');
        await view.search('sale');
        await view.selectItem('summer-sale');
        await view.wrapper.get('.sw-experience-studio-overview__edit-design').trigger('click');

        expect(view.router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.detail',
            params: { id: 'summer-sale' },
        });
        expect(getExperienceStudioShellStore().overviewQuery).toEqual({
            view: 'landing_page',
            search: 'sale',
            selected: 'summer-sale',
        });
    });

    /** @characterization */
    it('offers to load the items again when the request fails', async () => {
        view = await createWrapper({ items: [summerSale], query: { view: 'landing_page' } });
        expect(view.wrapper.find('.sw-experience-studio-overview__error').exists()).toBe(false);

        view.overviewService.getItems.mockRejectedValueOnce(new Error('failed'));
        await view.selectView('all');

        expect(view.wrapper.find('.sw-experience-studio-overview__error').exists()).toBe(true);
        expect(view.listedNames()).toEqual([]);
    });
});
