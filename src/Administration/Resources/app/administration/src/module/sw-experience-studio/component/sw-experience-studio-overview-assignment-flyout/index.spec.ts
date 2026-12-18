/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type CriteriaType from 'src/core/data/criteria.data';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

function item(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: 'wide',
        name: 'Product Detail Wide',
        kind: 'product',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: 2,
        assignedCount: 2,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
        ...overrides,
    };
}

function serverError(status: number, code: string) {
    return { response: { status, data: { errors: [{ code }] } } };
}

const SNIPPETS = 'sw-experience-studio.overview.assignment';
const css = (element: string) => `.sw-experience-studio-overview-assignment-flyout__${element}`;

async function createWrapper(
    layout: ContentSystemLayoutOverviewItem,
    rows: () => Promise<Record<string, string>[]> = () => Promise.resolve([]),
    otherTemplateRows: () => Promise<Record<string, unknown>[] & { total?: number }> = () => Promise.resolve([]),
) {
    const searches: { entity: string; criteria: CriteriaType }[] = [];
    const otherTemplateSearches: { entity: string; criteria: CriteriaType; inheritance: boolean }[] = [];
    const repositoryFactory = {
        create: (entity: string) => ({
            entity,
            search: (criteria: CriteriaType, context: { inheritance?: boolean }) => {
                // Only the search for the templates of single sales channels loads the sales channels.
                if (criteria.hasAssociation('salesChannel')) {
                    otherTemplateSearches.push({ entity, criteria, inheritance: context.inheritance === true });

                    return otherTemplateRows();
                }

                searches.push({ entity, criteria });

                return rows();
            },
        }),
    };
    const overviewService = { changeAssignments: jest.fn(() => Promise.resolve()) };
    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewService: overviewService }[name];
    }) as never);
    const notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-assignment-flyout', { sync: true }), {
        props: { item: layout, anchorElement: null },
        global: {
            mocks: {
                // Shows the values of a snippet, so a test can read the names in it.
                $t: (key: string, values?: Record<string, unknown>) => (values ? `${key} ${JSON.stringify(values)}` : key),
            },
            provide: { repositoryFactory },
            stubs: {
                'mt-floating-ui': { template: '<div><slot /></div>' },
                // The ids of the selection as a text, so a test can read and change them.
                'sw-entity-multi-id-select': {
                    props: [
                        'repository',
                        'criteria',
                        'label',
                        'value',
                        'disabled',
                    ],
                    emits: [
                        'update:value',
                        'item-add',
                        'item-remove',
                    ],
                    data: () => ({ expanded: false }),
                    methods: {
                        // As in a browser: Escape closes the open result list, and the select looks closed at once.
                        collapse(this: { expanded: boolean }, event: KeyboardEvent) {
                            this.expanded = false;
                            (event.currentTarget as HTMLElement).setAttribute('aria-expanded', 'false');
                        },
                        // As the select does: one event for each entity the merchant adds or removes.
                        change(
                            this: { value: string[]; $emit: (event: string, entity: { id: string }) => void },
                            text: string,
                        ) {
                            const ids = text ? text.split(',') : [];

                            ids.filter((id) => !this.value.includes(id)).forEach((id) => this.$emit('item-add', { id }));
                            this.value.filter((id) => !ids.includes(id)).forEach((id) => this.$emit('item-remove', { id }));
                        },
                    },
                    template: `<input
                        class="entity-select sw-select__selection"
                        :aria-expanded="expanded ? 'true' : 'false'"
                        :data-entity="repository.entity"
                        :data-filters="JSON.stringify(criteria.filters)"
                        :data-limit="criteria.limit"
                        :aria-label="label"
                        :value="value.join(',')"
                        :disabled="disabled"
                        @input="change($event.target.value)"
                        @click="expanded = true"
                        @keydown.esc="collapse"
                    />`,
                },
                'mt-banner': { template: '<p><slot /></p>' },
                'mt-text': { template: '<p><slot /></p>' },
                'mt-button': {
                    props: ['disabled'],
                    template: '<button type="button" :disabled="disabled"><slot /></button>',
                },
            },
        },
    });

    await flushPromises();

    return {
        wrapper,
        searches,
        otherTemplateSearches,
        overviewService,
        notify,
        select: () => wrapper.get<HTMLInputElement>('.entity-select'),
        isSaveDisabled: () => wrapper.get(css('save')).attributes('disabled') !== undefined,
        banner: () => wrapper.find(css('banner')),
        click: async (element: string): Promise<void> => {
            await wrapper.get(css(element)).trigger('click');
            await flushPromises();
        },
    };
}

/**
 * The merchant changes the products or categories of a template in a flyout beside its details, see rules R6 and R11
 * of specs/content/experience-studio/layout-management.md.
 */
describe('src/module/sw-experience-studio/component/sw-experience-studio-overview-assignment-flyout', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('selects the products that use the template in all sales channels, and offers no save before a change', async () => {
        const view = await createWrapper(item({}), () =>
            Promise.resolve([
                { productId: 'ida-wallpaper' },
                { productId: 'easel' },
            ]),
        );

        expect(view.wrapper.get(css('title')).text()).toBe(`${SNIPPETS}.titleProducts`);
        expect(view.select().attributes('data-entity')).toBe('product');
        expect(view.select().attributes('data-filters')).toBe('[]');
        expect(view.select().element.value).toBe('ida-wallpaper,easel');
        expect(view.isSaveDisabled()).toBe(true);

        expect(view.searches).toHaveLength(1);
        expect(view.searches[0].entity).toBe('product_content_layout');
        expect(view.searches[0].criteria.filters).toEqual([
            { type: 'equals', field: 'contentLayoutId', value: 'wide' },
            { type: 'equals', field: 'salesChannelId', value: null },
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('names the products that keep a different template in a single sales channel @spec:ES-MANAGE-041', async () => {
        const otherTemplates = Object.assign(
            [
                {
                    id: 'easel-b2b',
                    product: { name: 'Easel', translated: { name: 'Easel' } },
                    contentLayout: { name: 'Product Detail Compact' },
                    salesChannel: { name: 'Madame Pinsel B2B', translated: { name: 'Madame Pinsel B2B' } },
                },
            ],
            { total: 3 },
        );
        const view = await createWrapper(
            item({}),
            () =>
                Promise.resolve([
                    { productId: 'ida-wallpaper' },
                    { productId: 'easel' },
                ]),
            () => Promise.resolve(otherTemplates),
        );

        expect(view.otherTemplateSearches).toHaveLength(1);
        expect(view.otherTemplateSearches[0].entity).toBe('product_content_layout');
        expect(view.otherTemplateSearches[0].inheritance).toBe(true);
        expect(view.otherTemplateSearches[0].criteria.filters).toEqual([
            { type: 'equalsAny', field: 'productId', value: 'ida-wallpaper|easel' },
            { type: 'not', operator: 'AND', queries: [{ type: 'equals', field: 'salesChannelId', value: null }] },
            { type: 'not', operator: 'AND', queries: [{ type: 'equals', field: 'contentLayoutId', value: 'wide' }] },
        ]);
        expect(view.wrapper.get(css('other-templates-title')).text()).toBe(`${SNIPPETS}.otherTemplatesProducts`);
        expect(view.wrapper.findAll(css('other-template')).map((entry) => entry.text())).toEqual([
            `${SNIPPETS}.otherTemplate {"name":"Easel","layout":"Product Detail Compact","salesChannel":"Madame Pinsel B2B"}`,
            `${SNIPPETS}.otherTemplatesMore {"count":2}`,
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('names no product with a different template when none has one, or when it cannot load them', async () => {
        const withoutOther = await createWrapper(item({}), () => Promise.resolve([{ productId: 'easel' }]));
        const failing = await createWrapper(
            item({}),
            () => Promise.resolve([{ productId: 'easel' }]),
            () => Promise.reject(new Error('Forbidden')),
        );
        const withoutAssignments = await createWrapper(item({}));

        expect(withoutOther.wrapper.find(css('other-templates')).exists()).toBe(false);
        expect(failing.wrapper.find(css('other-templates')).exists()).toBe(false);
        expect(failing.banner().exists()).toBe(false);
        expect(withoutAssignments.otherTemplateSearches).toHaveLength(0);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('saves the added and the removed products together and tells that it saved them', async () => {
        const view = await createWrapper(item({}), () =>
            Promise.resolve([
                { productId: 'ida-wallpaper' },
                { productId: 'easel' },
            ]),
        );

        await view.select().setValue('easel,pinsel-pro-brush');

        expect(view.isSaveDisabled()).toBe(false);

        await view.click('save');

        expect(view.overviewService.changeAssignments).toHaveBeenCalledWith('wide', {
            assign: ['pinsel-pro-brush'],
            unassign: ['ida-wallpaper'],
        });
        expect(view.notify).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'success',
                message: `${SNIPPETS}.saved {"name":"Product Detail Wide"}`,
            }),
        );
        expect(view.wrapper.emitted('saved')).toEqual([['wide']]);
    });

    /**
     * The select loads at most as many of the selected products as its criteria allows and tells only those in its
     * value, so a save from that value removed every assignment the select did not load.
     * @characterization
     */
    it('keeps the assignments that the select did not load when the merchant adds a product', async () => {
        const assigned = Array.from({ length: 30 }, (_, index) => ({ productId: `product-${index}` }));
        const view = await createWrapper(item({}), () => Promise.resolve(assigned));
        const select = view.wrapper.findComponent('.entity-select') as unknown as {
            vm: { $emit: (event: string, value: unknown) => void };
        };

        // The select tells the 25 products it loaded and the new one as its value, and the new one as added.
        select.vm.$emit('update:value', [
            ...assigned.slice(0, 25).map((row) => row.productId),
            'easel',
        ]);
        select.vm.$emit('item-add', { id: 'easel' });
        await flushPromises();
        await view.click('save');

        expect(view.overviewService.changeAssignments).toHaveBeenCalledWith('wide', {
            assign: ['easel'],
            unassign: [],
        });
    });

    /** @characterization */
    it('gives the select its standard limit, which does not change with the selection', async () => {
        const assigned = Array.from({ length: 30 }, (_, index) => ({ productId: `product-${index}` }));
        const view = await createWrapper(item({}), () => Promise.resolve(assigned));

        expect(view.select().attributes('data-limit')).toBe('25');

        await view.select().setValue([...assigned.map((row) => row.productId), 'easel'].join(','));

        expect(view.select().attributes('data-limit')).toBe('25');
    });

    /** @characterization */
    it('takes the focus when it opens, and closes on Escape', async () => {
        const view = await createWrapper(item({}));
        const panel = view.wrapper.get(css('panel'));

        expect(panel.attributes('tabindex')).toBe('-1');

        await panel.trigger('keydown', { key: 'Escape' });

        expect(view.wrapper.emitted('close')).toHaveLength(1);
    });

    /**
     * Escape in the open result list of the select closed the whole flyout, and the merchant lost the selection.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('closes only the open result list of the select on Escape, and keeps the selection', async () => {
        const view = await createWrapper(item({}));

        await view.select().setValue('easel');
        await view.select().trigger('click');

        expect(view.select().attributes('aria-expanded')).toBe('true');

        await view.select().trigger('keydown', { key: 'Escape' });

        expect(view.select().attributes('aria-expanded')).toBe('false');
        expect(view.select().element.value).toBe('easel');
        expect(view.wrapper.emitted('close')).toBeUndefined();

        await view.select().trigger('keydown', { key: 'Escape' });

        expect(view.wrapper.emitted('close')).toHaveLength(1);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers no save again once the merchant has undone the change', async () => {
        const view = await createWrapper(item({}), () => Promise.resolve([{ productId: 'easel' }]));

        await view.select().setValue('');
        expect(view.isSaveDisabled()).toBe(false);

        await view.select().setValue('easel');
        expect(view.isSaveDisabled()).toBe(true);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers the categories of a category template, but no category that is only a link', async () => {
        const view = await createWrapper(item({ id: 'listing', name: 'Category Listing', kind: 'category' }), () =>
            Promise.resolve([{ categoryId: 'paint' }]),
        );

        expect(view.wrapper.get(css('title')).text()).toBe(`${SNIPPETS}.titleCategories`);
        expect(view.select().attributes('data-entity')).toBe('category');
        expect(JSON.parse(view.select().attributes('data-filters')!)).toEqual([
            { type: 'not', operator: 'AND', queries: [{ type: 'equals', field: 'type', value: 'link' }] },
        ]);
        expect(view.select().attributes('aria-label')).toBe(`${SNIPPETS}.labelCategories`);
        expect(view.select().element.value).toBe('paint');
        expect(view.searches[0].entity).toBe('category_content_layout');

        await view.select().setValue('');
        await view.click('save');

        expect(view.overviewService.changeAssignments).toHaveBeenCalledWith('listing', {
            assign: [],
            unassign: ['paint'],
        });
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('closes on cancel and saves nothing', async () => {
        const view = await createWrapper(item({}), () => Promise.resolve([{ productId: 'easel' }]));

        await view.select().setValue('easel,ida-wallpaper');
        await view.click('cancel');

        expect(view.wrapper.emitted('close')).toHaveLength(1);
        expect(view.overviewService.changeAssignments).not.toHaveBeenCalled();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        [
            'the role of the merchant does not allow the change',
            serverError(403, 'FRAMEWORK__MISSING_PRIVILEGE_ERROR'),
            'notAllowed',
        ],
        ['the save fails', new Error('Network Error'), 'failed'],
    ])('keeps the selection open with the reason when %s', async (_case, error, snippet) => {
        const view = await createWrapper(item({}), () => Promise.resolve([{ productId: 'easel' }]));
        view.overviewService.changeAssignments.mockRejectedValueOnce(error as never);

        await view.select().setValue('easel,ida-wallpaper');
        await view.click('save');

        expect(view.banner().text()).toBe(`${SNIPPETS}.${snippet} {"name":"Product Detail Wide"}`);
        expect(view.select().element.value).toBe('easel,ida-wallpaper');
        expect(view.isSaveDisabled()).toBe(false);
        expect(view.wrapper.emitted('saved')).toBeUndefined();
        expect(view.wrapper.emitted('close')).toBeUndefined();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that a different user deleted the template, so the Overview shows the current list', async () => {
        const view = await createWrapper(item({}), () => Promise.resolve([{ productId: 'easel' }]));
        view.overviewService.changeAssignments.mockRejectedValueOnce(
            serverError(404, 'CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND') as never,
        );

        await view.select().setValue('');
        await view.click('save');

        expect(view.notify).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'warning',
                message: 'sw-experience-studio.overview.itemMenu.notFound {"name":"Product Detail Wide"}',
            }),
        );
        expect(view.wrapper.emitted('items-changed')).toHaveLength(1);
        expect(view.wrapper.emitted('saved')).toBeUndefined();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells when it cannot load the assignments and offers no save', async () => {
        const view = await createWrapper(item({}), () => Promise.reject(new Error('Network Error')));

        expect(view.banner().text()).toBe(`${SNIPPETS}.loadFailed {"name":"Product Detail Wide"}`);
        expect(view.select().attributes('disabled')).toBeDefined();
        expect(view.isSaveDisabled()).toBe(true);
    });
});
