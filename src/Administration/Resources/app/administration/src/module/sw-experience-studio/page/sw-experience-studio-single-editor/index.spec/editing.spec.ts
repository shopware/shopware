import { tooltipWithPosition } from '../../../component/sw-experience-studio-icon-button/index.spec/tooltip-with-position';
import { getExperienceStudioShellStore } from '../../../store/experience-studio-shell.store';
import {
    button,
    changeHeadline,
    createSingleEditor,
    emitFrom,
    english,
    follow,
    headline,
    leave,
    openReview,
    preview,
    selectViewport,
    type SingleEditor,
} from './harness';

const overview = { name: 'sw.experience.studio.index', fullPath: '/sw/experience/studio/index?view=pages' };

/**
 * The merchant changes one item in the single editor in the same ways as in a workspace, see
 * specs/content/experience-studio/layout-single-editor.md.
 * @behavior
 * @see specs/content/experience-studio/layout-single-editor.md
 * @seeException The decision is the agreed spec ES-SINGLE-EDITOR, which no GitHub thread holds.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-single-editor: editing an item', () => {
    let editor: SingleEditor | null = null;

    async function open(options: Parameters<typeof createSingleEditor>[0] = {}): Promise<SingleEditor> {
        editor?.wrapper.unmount();
        editor = await createSingleEditor({ id: 'summer-sale', ...options });

        return editor;
    }

    function changeCount(view: SingleEditor): string | null {
        const count = view.wrapper.find('.sw-experience-studio-toolbar__change-count');

        return count.exists() ? count.text() : null;
    }

    function settingsField(view: SingleEditor) {
        return view.wrapper.find<HTMLInputElement>(
            '.sw-experience-studio-single-frame__settings .test-element-settings__text',
        );
    }

    beforeEach(() => {
        getExperienceStudioShellStore().$reset();
    });

    afterEach(() => {
        editor?.wrapper.unmount();
        editor = null;
        Shopware.Store.get('experienceStudioEditor').reset();
        document.body.innerHTML = '';
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('shows the selected element in the structure, the preview and the settings', async () => {
        const view = await open();

        await preview(view).get('[data-element-id="headline"]').trigger('click');
        expect(view.wrapper.get('.test-structure [data-element-id="headline"]').attributes('aria-current')).toBe('true');
        expect(settingsField(view).attributes('aria-label')).toBe('headline');

        await view.wrapper.get('.test-structure [data-element-id="button"]').trigger('click');
        expect(preview(view).attributes('data-marked')).toBe('button');
        expect(settingsField(view).attributes('aria-label')).toBe('button');
    });

    /** @characterization */
    it('shows the tools of the one preview in the middle of the toolbar, not above the preview', async () => {
        const view = await open();
        const tools = view.wrapper.get('.sw-experience-studio-toolbar__center [role="toolbar"]');

        expect(tools.find('[aria-label="sw-experience-studio.detail.toolbar.undo"]').exists()).toBe(true);
        expect(tools.find('[aria-label="sw-experience-studio.detail.canvas.viewportToolbar"]').exists()).toBe(true);
        expect(tools.find('.sw-experience-studio-frame-menu .test-entity-select').exists()).toBe(true);
        expect(view.wrapper.find('.sw-experience-studio-single-frame__stage [role="toolbar"]').exists()).toBe(false);
    });

    /** @characterization */
    it('opens the tooltips of the tools of the preview below them, because the toolbar has no room above', async () => {
        const view = await open({ directives: { tooltip: tooltipWithPosition } });
        const tools = view.wrapper.get('.sw-experience-studio-toolbar__center [role="toolbar"]');
        const position = (label: string) => tools.get(`[aria-label="${label}"]`).attributes('tooltip-mock-position');

        expect(position('sw-experience-studio.detail.toolbar.undo')).toBe('bottom');
        expect(position('sw-experience-studio.detail.toolbar.redo')).toBe('bottom');
        expect(position('sw-experience-studio.detail.toolbar.viewportMobile')).toBe('bottom');
        expect(position('sw-experience-studio.detail.translationSettings.openAction')).toBe('bottom');
        expect(position('sw-experience-studio.detail.canvas.openPreviewInNewTab')).toBe('bottom');
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-005 shows a change in the preview at once, and undoes and redoes it', async () => {
        const view = await open();

        await changeHeadline(view, 'Late summer');
        expect(headline(view)).toBe('Late summer');
        expect(view.write).not.toHaveBeenCalled();
        expect(view.wrapper.find('.test-structure').exists()).toBe(true);
        expect(settingsField(view).exists()).toBe(true);

        await view.wrapper.get('[aria-label="sw-experience-studio.detail.toolbar.undo"]').trigger('click');
        await flushPromises();
        expect(headline(view)).toBe('Summer sale');

        await view.wrapper.get('[aria-label="sw-experience-studio.detail.toolbar.redo"]').trigger('click');
        await flushPromises();
        expect(headline(view)).toBe('Late summer');
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-008 selects the viewport and the product of the one preview', async () => {
        const view = await open({ id: 'product-detail-wide' });
        const structure = () => view.wrapper.findAll('.test-structure__element').map((element) => element.text());
        const elements = structure();

        await selectViewport(view, 'Mobile');
        expect(preview(view).props('viewport')).toBe('mobile');
        expect(view.wrapper.get<HTMLElement>('.sw-experience-studio-single-frame__preview').element.style.width).toBe(
            '375px',
        );

        await emitFrom(view, '.test-entity-select[data-entity="product"]', 'update:value', 'easel');

        expect(preview(view).props()).toMatchObject({ entityType: 'product', entityId: 'easel', viewport: 'mobile' });
        expect(structure()).toEqual(elements);
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-009 offers three viewports and no move, free size, zoom or second preview', async () => {
        const view = await open();
        const viewports = view.wrapper.get('[aria-label="sw-experience-studio.detail.canvas.viewportToolbar"]');

        expect(viewports.findAll('button').map((item) => item.attributes('aria-label'))).toEqual([
            'sw-experience-studio.detail.toolbar.viewportMobile',
            'sw-experience-studio.detail.toolbar.viewportTablet',
            'sw-experience-studio.detail.toolbar.viewportDesktop',
        ]);
        expect(view.wrapper.findAllComponents({ name: 'test-preview' })).toHaveLength(1);
        expect(view.wrapper.find('sw-experience-studio-canvas-stub').exists()).toBe(false);
        expect(view.wrapper.find('[class*="move-handle"]').exists()).toBe(false);
        expect(view.wrapper.find('[class*="resize-handle"]').exists()).toBe(false);
        expect(view.wrapper.find('[aria-label="sw-experience-studio.detail.canvas.zoomToolbar"]').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-frame-menu__open-another').exists()).toBe(false);
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-011 tells of unsaved changes, discards them and saves the item', async () => {
        const view = await open();

        await changeHeadline(view, 'Late summer');
        expect(changeCount(view)).toBe('1');
        let review = await openReview(view);
        expect(review.find('.sw-experience-studio-toolbar__changed-layout-name').text()).toBe('Summer sale');

        await button(review as never, 'global.default.discard').trigger('click');
        await flushPromises();
        expect(headline(view)).toBe('Summer sale');
        expect(changeCount(view)).toBeNull();

        await changeHeadline(view, 'Last chance');
        review = await openReview(view);
        await button(review as never, 'global.default.save').trigger('click');
        await flushPromises();

        expect(view.notifications.success).toHaveBeenCalledWith({
            message: 'sw-experience-studio.singleEditor.saved {"name":"Summer sale"}',
        });
        expect(view.write).toHaveBeenCalledTimes(1);
        expect(changeCount(view)).toBeNull();
        expect(headline(view)).toBe('Last chance');
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-012 asks to save, discard or stay before the merchant loses changes', async () => {
        let view = await open();
        await changeHeadline(view, 'Late summer');

        expect(await leave(view, overview)).toBe(false);
        const dialog = () => view.wrapper.find('.test-dialog');
        expect(dialog().text()).toContain('global.default.save');
        expect(dialog().text()).toContain('global.default.discard');

        await button(dialog() as never, 'global.default.cancel').trigger('click');
        await flushPromises();
        expect(dialog().exists()).toBe(false);
        expect(headline(view)).toBe('Late summer');

        expect(await leave(view, overview)).toBe(false);
        await button(dialog() as never, 'global.default.discard').trigger('click');
        await flushPromises();
        expect(view.router.push).toHaveBeenCalledWith(overview.fullPath);

        view = await open();
        expect(headline(view)).toBe('Summer sale');
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-014 lets a viewer see the item and select the viewport, but not change or save it', async () => {
        const view = await open({
            role: 'viewer',
            stubs: {
                // The structure itself decides what a role may do, so the test needs the real one.
                'sw-experience-studio-sidebar-tree': await wrapTestComponent('sw-experience-studio-sidebar-tree', {
                    sync: true,
                }),
                'sw-experience-studio-sidebar-tree-node': {
                    props: ['element', 'allowDragAndDrop'],
                    template: '<div class="test-tree-node" :data-movable="String(allowDragAndDrop)">{{ element.id }}</div>',
                },
            },
        });

        await preview(view).get('[data-element-id="headline"]').trigger('click');

        const structure = view.wrapper.get('.sw-experience-studio-single-frame__sidebar');
        expect(structure.findAll('.test-tree-node').map((node) => node.text())).toEqual(['headline', 'button']);
        expect(headline(view)).toBe('Summer sale');
        expect(settingsField(view).attributes('aria-label')).toBe('headline');

        await selectViewport(view, 'Mobile');
        expect(preview(view).props('viewport')).toBe('mobile');

        expect(settingsField(view).attributes('disabled')).toBeDefined();
        expect(structure.get('.sw-experience-studio-sidebar-tree__add-button').attributes('disabled')).toBeDefined();
        expect(structure.findAll('.test-tree-node').map((node) => node.attributes('data-movable'))).toEqual([
            'false',
            'false',
        ]);
        expect(
            view.wrapper.get('[aria-label="sw-experience-studio.detail.toolbar.undo"]').attributes('disabled'),
        ).toBeDefined();
        expect(view.wrapper.get('.sw-experience-studio-toolbar__review-trigger').attributes('disabled')).toBeDefined();
    });

    /** @characterization */
    it('opens the translations without selecting a preview first, and goes back to the settings of the element', async () => {
        const view = await open();

        await view.wrapper.get('.sw-experience-studio-frame-menu__translate').trigger('click');
        await flushPromises();
        expect(view.wrapper.find('.sw-experience-studio-single-frame__settings .test-translations').exists()).toBe(true);
        expect(view.wrapper.find('.sw-experience-studio-detail__translation-language').exists()).toBe(true);

        await view.wrapper.get('.sw-experience-studio-settings-panel__close').trigger('click');

        expect(view.wrapper.find('.test-translations').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-single-frame__settings .test-element-settings').exists()).toBe(true);
        expect(view.wrapper.find('.sw-experience-studio-settings-panel__close').exists()).toBe(false);
        expect(document.activeElement).toBe(view.wrapper.get('.sw-experience-studio-frame-menu__translate').element);
    });

    /** @behavior */
    it.each([
        ['saves', 'global.default.save', 1],
        ['discards', 'global.default.discard', 0],
    ])('opens the item of a link after the merchant %s the changes of the open item', async (_answer, label, writes) => {
        const view = await open();
        view.router.push.mockImplementation((async () => {
            await follow(view, 'inspiration');
        }) as never);
        await changeHeadline(view, 'Late summer');

        expect(await follow(view, 'inspiration')).toBe(false);
        const dialog = view.wrapper.get('.test-dialog');
        expect(dialog.text()).toContain('sw-experience-studio.singleEditor.leaveDescription');
        expect(headline(view)).toBe('Late summer');

        await button(dialog as never, label).trigger('click');
        await flushPromises();
        // The router answers only after the item of the link was requested.
        await flushPromises();

        expect(view.write).toHaveBeenCalledTimes(writes);
        expect(headline(view)).toBe('Inspiration');
        expect(view.wrapper.find('.test-dialog').exists()).toBe(false);
    });

    /** @behavior */
    it('@spec:ES-SINGLE-EDITOR-021 opens the preview in a new browser tab with the preview options at desktop', async () => {
        const view = await open();
        const openTab = jest.spyOn(window, 'open').mockImplementation(() => null);
        await emitFrom(
            view,
            '[data-label="sw-experience-studio.detail.toolbar.previewLanguage"]',
            'update:modelValue',
            english,
        );
        await selectViewport(view, 'Mobile');

        await view.wrapper.get('.sw-experience-studio-frame-menu__open-preview').trigger('click');

        expect(view.router.resolve).toHaveBeenCalledWith({
            name: 'sw.experience.studio.preview',
            params: { layoutId: 'summer-sale' },
            query: { entityId: 'summer-sale-page', languageId: english, salesChannelId: 'channel-at' },
        });
        expect(openTab).toHaveBeenCalledWith('/preview', '_blank', 'noopener');
        expect(preview(view).props('viewport')).toBe('mobile');
        expect(headline(view)).toBe('Summer sale');
    });

    /** @characterization */
    it('limits the settings again when the window gets smaller', async () => {
        const view = await open();
        const workspace = jest.spyOn(
            view.wrapper.get('.sw-experience-studio-detail__workspace').element,
            'getBoundingClientRect',
        );
        const settings = view.wrapper.get<HTMLElement>('.sw-experience-studio-single-frame__settings');
        const width = () => Number.parseInt(settings.element.style.flexBasis, 10);
        workspace.mockReturnValue({ width: 1600 } as DOMRect);
        for (let step = 0; step < 10; step += 1) {
            await view.wrapper.get('.sw-experience-studio-settings-panel__resizer').trigger('keydown', { key: 'ArrowLeft' });
        }
        const wide = width();

        workspace.mockReturnValue({ width: 900 } as DOMRect);
        window.dispatchEvent(new Event('resize'));
        await flushPromises();

        expect(width()).toBeLessThan(wide);
    });

    /** @characterization */
    it('changes the widths of the structure and the settings as on the canvas', async () => {
        const view = await open();
        jest.spyOn(
            view.wrapper.get('.sw-experience-studio-detail__workspace').element,
            'getBoundingClientRect',
        ).mockReturnValue({
            width: 1600,
        } as DOMRect);
        const width = (selector: string) =>
            Number.parseInt(view.wrapper.get<HTMLElement>(selector).element.style.flexBasis, 10);
        const structure = width('.sw-experience-studio-single-frame__sidebar');
        const settings = width('.sw-experience-studio-single-frame__settings');

        await view.wrapper
            .get('.sw-experience-studio-single-frame__sidebar-resizer')
            .trigger('keydown', { key: 'ArrowRight' });
        await view.wrapper.get('.sw-experience-studio-settings-panel__resizer').trigger('keydown', { key: 'ArrowLeft' });

        expect(width('.sw-experience-studio-single-frame__sidebar')).toBeGreaterThan(structure);
        expect(width('.sw-experience-studio-single-frame__settings')).toBeGreaterThan(settings);
    });
});
