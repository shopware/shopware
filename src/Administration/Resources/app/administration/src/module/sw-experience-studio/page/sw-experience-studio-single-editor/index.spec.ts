import { getExperienceStudioShellStore } from '../../store/experience-studio-shell.store';
import {
    createShop,
    createSingleEditor,
    german,
    english,
    emitFrom,
    follow,
    headline,
    layoutRow,
    leave,
    preview,
    selectViewport,
    type SingleEditor,
} from './index.spec/harness';

/**
 * The single editor opens one item outside of a workspace, see specs/content/experience-studio/layout-single-editor.md.
 * @behavior
 * @see specs/content/experience-studio/layout-single-editor.md
 * @seeException The decision is the agreed spec ES-SINGLE-EDITOR, which no GitHub thread holds.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-single-editor: opening an item', () => {
    let editor: SingleEditor | null = null;

    async function open(options: Parameters<typeof createSingleEditor>[0] = {}): Promise<SingleEditor> {
        editor?.wrapper.unmount();
        editor = await createSingleEditor(options);

        return editor;
    }

    function layoutName(view: SingleEditor): string {
        return view.wrapper.get('.test-structure__title').text();
    }

    beforeEach(() => {
        getExperienceStudioShellStore().$reset();
    });

    afterEach(() => {
        editor?.wrapper.unmount();
        editor = null;
        Shopware.Store.get('experienceStudioEditor').reset();
        jest.restoreAllMocks();
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-001 shows the name, the structure and the preview of one item without a workspace', async () => {
        const view = await open({
            id: 'summer-sale',
            tables: createShop({ content_workspace: [{ id: 'hero-ideas', name: 'Hero ideas' }] }),
            stubs: {
                'sw-experience-studio-element-settings': await wrapTestComponent('sw-experience-studio-element-settings', {
                    sync: true,
                }),
            },
        });

        expect(layoutName(view)).toBe('Summer sale');
        expect(view.wrapper.findAll('.test-structure__element').map((element) => element.text())).toEqual([
            'headline',
            'button',
        ]);
        expect(view.wrapper.findAllComponents({ name: 'test-preview' })).toHaveLength(1);
        expect(headline(view)).toBe('Summer sale');
        expect(view.wrapper.get('.sw-experience-studio-single-frame__settings').text()).toContain(
            'sw-experience-studio.detail.elementSettings.emptyState',
        );
        expect(view.wrapper.find('sw-experience-studio-workspace-picker-stub').exists()).toBe(false);
        expect(view.wrapper.find('sw-experience-studio-workspace-switcher-stub').exists()).toBe(false);
        expect(Shopware.Store.get('experienceStudioWorkspace' as never)).toMatchObject({ activeWorkspace: null });
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-002 opens the item of a link again, after a reload and for a different user', async () => {
        let view = await open({ id: 'summer-sale' });
        expect(layoutName(view)).toBe('Summer sale');

        // A reload, or the browser of Ben, knows nothing of the earlier visit.
        getExperienceStudioShellStore().$reset();
        view = await open({ id: 'summer-sale' });

        expect(layoutName(view)).toBe('Summer sale');
        expect(view.router.replace).not.toHaveBeenCalled();
        expect(view.wrapper.find('sw-experience-studio-workspace-picker-stub').exists()).toBe(false);
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-010 starts the preview with the viewport desktop and the first product each time', async () => {
        let view = await open({ id: 'product-detail-wide' });
        expect(preview(view).props()).toMatchObject({ viewport: 'desktop', entityType: 'product', entityId: 'brush' });

        await selectViewport(view, 'Mobile');
        await emitFrom(view, '.test-entity-select[data-entity="product"]', 'update:value', 'easel');
        expect(preview(view).props()).toMatchObject({ viewport: 'mobile', entityId: 'easel' });

        expect(
            await leave(view, { name: 'sw.experience.studio.index', fullPath: '/sw/experience/studio/index' }),
        ).toBeUndefined();
        view = await open({ id: 'product-detail-wide' });

        expect(preview(view).props()).toMatchObject({ viewport: 'desktop', entityId: 'brush' });
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-018 starts the preview with the first sales channel by name and its default language', async () => {
        let view = await open({ id: 'summer-sale' });
        expect(preview(view).props()).toMatchObject({ salesChannelId: 'channel-at', languageId: german });

        await emitFrom(
            view,
            '.test-select[data-label="sw-experience-studio.detail.toolbar.previewLanguage"]',
            'update:modelValue',
            english,
        );
        expect(preview(view).props()).toMatchObject({ languageId: english });

        await leave(view, { name: 'sw.experience.studio.index', fullPath: '/sw/experience/studio/index' });
        view = await open({ id: 'summer-sale' });

        expect(preview(view).props()).toMatchObject({ salesChannelId: 'channel-at', languageId: german });
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-022 starts the preview with the landing page that shows the page in a different sales channel', async () => {
        const view = await open({
            id: 'black-week',
            tables: createShop({
                content_layout: [layoutRow('black-week', 'Black Week', 'landing_page')],
                landing_page: [
                    { id: 'black-week-page', name: 'Black Week', salesChannels: [{ id: 'channel-de' }] },
                    { id: 'summer-sale-page', name: 'Summer sale', salesChannels: [{ id: 'channel-at' }] },
                ],
                landing_page_content_layout: [
                    { id: 'black', landingPageId: 'black-week-page', salesChannelId: null, contentLayoutId: 'black-week' },
                ],
            }),
        });

        expect(headline(view)).toBe('Black Week');
        expect(preview(view).props()).toMatchObject({
            salesChannelId: 'channel-at',
            entityType: 'landing_page',
            entityId: 'black-week-page',
        });
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-023 does not start the preview with a product that is not active, or with a folder', async () => {
        const tables = createShop({
            product: [
                { id: 'brush', name: 'Brush', active: false, visibilities: [{ salesChannelId: 'channel-at' }] },
                { id: 'easel', name: 'Easel', active: true, visibilities: [{ salesChannelId: 'channel-at' }] },
            ],
            category: [
                { id: 'home-channel-at', name: 'Madame Pinsel', path: null, active: true, type: 'page' },
                { id: 'campaigns', name: 'Campaigns', path: '|home-channel-at|', active: true, type: 'folder' },
                { id: 'easels', name: 'Easels', path: '|home-channel-at|', active: true, type: 'page' },
            ],
        });
        tables.content_layout.push(layoutRow('category-grid', 'Category Grid', 'category'));

        let view = await open({ id: 'product-detail-wide', tables });
        expect(headline(view)).toBe('Product Detail Wide');
        expect(preview(view).props()).toMatchObject({ entityType: 'product', entityId: 'easel' });

        view = await open({ id: 'category-grid', tables });
        expect(headline(view)).toBe('Category Grid');
        expect(preview(view).props()).toMatchObject({ entityType: 'category', entityId: 'easels' });
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-015 tells that the item does not exist any more and offers the way back', async () => {
        getExperienceStudioShellStore().rememberOverviewQuery({ view: 'pages' });
        const view = await open({ id: 'old-campaign' });
        const emptyState = view.wrapper.get('.sw-experience-studio-single-editor__empty-state');

        expect(emptyState.text()).toContain('sw-experience-studio.singleEditor.missingTitle');
        expect(view.wrapper.find('.test-structure').exists()).toBe(false);
        expect(view.wrapper.find('.test-preview').exists()).toBe(false);

        await emptyState.get('.sw-experience-studio-single-editor__back-to-overview').trigger('click');

        expect(view.router.push).toHaveBeenCalledWith({ name: 'sw.experience.studio.index', query: { view: 'pages' } });
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-019 opens the last item of the single editor from the main toolbar, not an item of a canvas', async () => {
        let view = await open({ id: 'summer-sale' });
        const entry = view.wrapper.get('[data-area="single"]');
        expect(entry.attributes('aria-current')).toBe('page');

        // The merchant opens the draft "Community" on a canvas.
        const canvas = await createSingleEditor({
            component: 'sw-experience-studio-detail',
            tables: createShop({
                content_layout: [...createShop().content_layout, layoutRow('community', 'Community', 'landing_page')],
            }),
            stubs: {
                'sw-experience-studio-canvas': {
                    name: 'test-canvas',
                    props: ['frames'],
                    emits: ['open-layout'],
                    template:
                        '<div class="test-canvas"><span v-for="frame in frames" :key="frame.id" class="test-canvas__frame">{{ frame.label }}</span></div>',
                },
            },
        });
        await emitFrom(canvas, '.test-canvas', 'open-layout');
        await emitFrom(canvas, '.test-layout-picker', 'select', 'community');
        expect(canvas.wrapper.findAll('.test-canvas__frame').map((frame) => frame.text())).toEqual(['Community']);
        canvas.wrapper.unmount();

        view = await open();

        expect(layoutName(view)).toBe('Summer sale');
        expect(view.router.replace).toHaveBeenCalledWith({
            name: 'sw.experience.studio.detail',
            params: { id: 'summer-sale' },
        });
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-020 asks for an item without a last item, and when the last item no longer exists', async () => {
        const tables = createShop();
        let view = await open({ tables });
        expect(view.wrapper.find('.test-layout-picker').exists()).toBe(true);
        expect(view.wrapper.find('.test-preview').exists()).toBe(false);

        await emitFrom(view, '.test-layout-picker', 'select', 'inspiration');
        expect(layoutName(view)).toBe('Inspiration');
        expect(view.wrapper.find('.test-layout-picker').exists()).toBe(false);
        view = await open({ tables });
        expect(layoutName(view)).toBe('Inspiration');

        tables.content_layout = tables.content_layout.filter((layout) => layout.id !== 'inspiration');
        view = await open({ tables });

        expect(view.wrapper.find('.test-layout-picker').exists()).toBe(true);
        expect(view.wrapper.find('.test-preview').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-single-editor__empty-state').text()).toContain(
            'sw-experience-studio.singleEditor.emptyTitle',
        );
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-024 asks for an item after a reload of the Administration', async () => {
        let view = await open({ id: 'summer-sale' });
        view = await open();
        expect(layoutName(view)).toBe('Summer sale');

        // A reload starts the Administration again, and gives each store the state of a new start.
        getExperienceStudioShellStore().$reset();
        view = await open();

        expect(view.wrapper.find('.test-layout-picker').exists()).toBe(true);
        expect(view.wrapper.find('.test-preview').exists()).toBe(false);
    });

    /** @behavior */
    it('keeps the open item for the entry of the main toolbar and for its own link, and opens the item of another', async () => {
        const view = await open({ id: 'summer-sale' });

        expect(await follow(view, null)).toBe(false);
        expect(await follow(view, 'summer-sale')).toBe(true);
        expect(layoutName(view)).toBe('Summer sale');

        expect(await follow(view, 'inspiration')).toBe(true);
        expect(layoutName(view)).toBe('Inspiration');
        expect(view.wrapper.find('.test-dialog').exists()).toBe(false);
    });

    function isLoading(view: SingleEditor): boolean {
        return view.wrapper.find('mt-loader-stub').exists();
    }

    /** Holds the answer to the next read of an item, as a slow network does. Returns what lets the answer through. */
    function holdItem(view: SingleEditor): () => void {
        const { get } = view.repositoryFactory.create('content_layout') as unknown as { get: jest.Mock };
        const read = get.getMockImplementation() as (...args: unknown[]) => Promise<unknown>;
        let release: () => void = () => {};
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        get.mockImplementationOnce(async (...args: unknown[]) => {
            await held;

            return read(...args);
        });

        return release;
    }

    /** Delays or refuses the search for the product of the preview. */
    function answerProductSearch(view: SingleEditor, answer: () => Promise<unknown>): jest.Mock {
        const { searchIds } = view.repositoryFactory.create('product') as unknown as { searchIds: jest.Mock };

        return searchIds.mockImplementation(answer);
    }

    /** @characterization */
    it('opens a template without a product when the search for the product is refused', async () => {
        const view = await open({ id: 'summer-sale' });
        const search = answerProductSearch(view, () => Promise.reject(new Error('Missing privilege')));

        await follow(view, 'product-detail-wide');

        expect(search).toHaveBeenCalled();
        expect(layoutName(view)).toBe('Product Detail Wide');
        expect(preview(view).props('entityId')).toBeNull();
    });

    /** @characterization */
    it('does not go back to an item that is still loading when the merchant leaves', async () => {
        const view = await open({ id: 'summer-sale' });
        const release = holdItem(view);
        await follow(view, 'product-detail-wide');
        expect(isLoading(view)).toBe(true);

        view.wrapper.unmount();
        view.route.params = {};
        view.router.replace.mockClear();
        release();
        await flushPromises();

        expect(view.router.replace).not.toHaveBeenCalled();
    });

    /**
     * The question about unsaved changes is answered before the item of a link loads, so a later change of the open
     * item would be lost without a question.
     * @characterization
     */
    it('does not let the merchant change the open item while the item of a link loads', async () => {
        const view = await open({ id: 'summer-sale' });
        const editingArea = () => view.wrapper.get('.sw-experience-studio-detail__workspace');
        const previewTools = () => view.wrapper.get('.sw-experience-studio-detail__frame-toolbar');
        const release = holdItem(view);
        expect(editingArea().attributes('inert')).toBeUndefined();

        await follow(view, 'product-detail-wide');

        expect(layoutName(view)).toBe('Summer sale');
        expect(editingArea().attributes('inert')).toBeDefined();
        expect(previewTools().attributes('inert')).toBeDefined();

        release();
        await flushPromises();

        expect(layoutName(view)).toBe('Product Detail Wide');
        expect(editingArea().attributes('inert')).toBeUndefined();
        expect(previewTools().attributes('inert')).toBeUndefined();
    });

    /** @characterization */
    it('asks for an item when the entry of the main toolbar replaces a link that still loads', async () => {
        const view = await open();
        const release = holdItem(view);
        await follow(view, 'product-detail-wide');
        expect(isLoading(view)).toBe(true);

        await follow(view, null);
        release();
        await flushPromises();

        expect(isLoading(view)).toBe(false);
        expect(view.wrapper.find('.test-layout-picker').exists()).toBe(true);
        expect(view.wrapper.find('.test-preview').exists()).toBe(false);
    });

    describe('the product of the preview is searched after the item is open', () => {
        let answer: (ids: { data: string[] }) => void = () => {};

        async function openTemplateWithSlowSearch(): Promise<SingleEditor> {
            const view = await open({ id: 'summer-sale' });
            answerProductSearch(
                view,
                () =>
                    new Promise((resolve) => {
                        answer = resolve;
                    }),
            );
            await follow(view, 'product-detail-wide');

            return view;
        }

        /** @characterization */
        it('shows the structure and the settings before the product is known, and starts the preview with it then', async () => {
            const view = await openTemplateWithSlowSearch();

            expect(layoutName(view)).toBe('Product Detail Wide');
            expect(isLoading(view)).toBe(false);
            expect(view.wrapper.find('.sw-experience-studio-single-frame__settings').exists()).toBe(true);
            expect(preview(view).props()).toMatchObject({ entityId: null, isEntityPending: true });

            answer({ data: ['brush'] });
            await flushPromises();

            expect(preview(view).props()).toMatchObject({ entityId: 'brush', isEntityPending: false });
        });

        /** @characterization */
        it('lets the preview tell that a product is missing when the search finds none', async () => {
            const view = await openTemplateWithSlowSearch();
            expect(preview(view).props('isEntityPending')).toBe(true);

            // The search asks several times: for products that use the template, then for any product.
            answerProductSearch(view, () => Promise.resolve({ data: [] }));
            answer({ data: [] });
            await flushPromises();

            expect(preview(view).props()).toMatchObject({ entityId: null, isEntityPending: false });
        });

        /** @characterization */
        it('keeps the product that the merchant selects before the search answers', async () => {
            const view = await openTemplateWithSlowSearch();
            await emitFrom(view, '.test-entity-select[data-entity="product"]', 'update:value', 'easel');

            answer({ data: ['brush'] });
            await flushPromises();

            expect(preview(view).props('entityId')).toBe('easel');
        });

        /** @characterization */
        it('does not give the product to the item that the merchant opens before the search answers', async () => {
            const view = await openTemplateWithSlowSearch();
            await follow(view, 'inspiration');
            expect(preview(view).props()).toMatchObject({ entityType: 'landing_page', entityId: 'summer-sale-page' });

            answer({ data: ['brush'] });
            await flushPromises();

            expect(layoutName(view)).toBe('Inspiration');
            expect(preview(view).props('entityId')).toBe('summer-sale-page');
        });
    });

    /**
     * A link can be cut off. The API refuses an ID that names no item, and no retry opens it, see rule R8.
     * @behavior
     */
    it('tells that the item does not exist when its link names no item, and offers no retry', async () => {
        const view = await open({ id: 'summer-sale' });
        const { get } = view.repositoryFactory.create('content_layout') as unknown as { get: jest.Mock };
        get.mockRejectedValueOnce(Object.assign(new Error('Bad request'), { response: { status: 400 } }));

        await follow(view, 'summer-sal');

        expect(view.wrapper.get('.sw-experience-studio-single-editor__empty-state').text()).toContain(
            'sw-experience-studio.singleEditor.missingTitle',
        );
        expect(view.wrapper.find('.test-preview').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-single-editor__retry').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-single-editor__back-to-overview').exists()).toBe(true);
    });

    /** @behavior */
    it('offers a retry and the way back when an item cannot be loaded, instead of the previous item', async () => {
        const view = await open({ id: 'summer-sale' });
        const { get } = view.repositoryFactory.create('content_layout') as unknown as { get: jest.Mock };
        get.mockClear();
        get.mockRejectedValueOnce(new Error('Network'));

        await follow(view, 'inspiration');

        expect(get).toHaveBeenCalledTimes(1);
        expect(view.wrapper.find('.test-preview').exists()).toBe(false);
        expect(view.wrapper.get('.sw-experience-studio-single-editor__empty-state').text()).toContain(
            'sw-experience-studio.singleEditor.loadErrorTitle',
        );
        expect(view.wrapper.find('.sw-experience-studio-single-editor__back-to-overview').exists()).toBe(true);

        await view.wrapper.get('.sw-experience-studio-single-editor__retry').trigger('click');
        await flushPromises();

        expect(layoutName(view)).toBe('Inspiration');
    });
});
