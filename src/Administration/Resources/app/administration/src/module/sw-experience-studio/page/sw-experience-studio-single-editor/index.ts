import type { RouteLocationNormalized } from 'vue-router';
import type DetailPage from '../sw-experience-studio-detail';
import type { EditorLayoutRef } from '../../component/sw-experience-studio-canvas/canvas.config';
import { getExperienceStudioShellStore } from '../../store/experience-studio-shell.store';
import { isMissingLayoutError, type ContentLayoutEntity } from '../../util/content-layout-repository.util';
import { findDefaultPreviewEntityId } from '../../util/default-preview-entity.util';
import template from './sw-experience-studio-single-editor.html.twig';
import './sw-experience-studio-single-editor.scss';

type EditorPage = InstanceType<typeof DetailPage>;

/** The single editor extends the editor page, see `Shopware.Component.extend` in the module. */
function editorPage(component: unknown): EditorPage {
    return component as EditorPage;
}

/**
 * The single editor: one item, outside of a workspace. It extends the editor page and changes only what differs from
 * a canvas: where the item comes from, the layout of the structure, preview and settings, and the toolbar, which also
 * holds the tools of the preview. The editing tools, the save and the question before the merchant leaves with unsaved
 * changes are the same.
 *
 * Without an ID in its route, it opens the item that the merchant last had open in it, or asks for an item.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    data() {
        return {
            isSingleLayoutMissing: false,
            /** The item that could not be loaded, for a retry. */
            failedSingleLayoutId: null as string | null,
            singleLayoutRequestSequence: 0,
            /** The preview whose product, category or landing page is still searched. */
            startEntityFrameId: null as string | null,
            windowResizeHandler: null as (() => void) | null,
        };
    },

    computed: {
        editorRouteNames(): string[] {
            return [];
        },

        shellArea(): 'single' | 'editor' {
            return 'single';
        },

        editorLayoutComponent(): string {
            return 'sw-experience-studio-single-frame';
        },

        showEditorLayout(): boolean {
            return editorPage(this).openLayouts.length > 0;
        },

        showWorkspaceList(): boolean {
            return false;
        },

        /**
         * The single editor needs no workspace. While an item loads, the item that it replaces must not change any
         * more, because the question about unsaved changes was already answered.
         */
        isEditorInert(): boolean {
            const page = editorPage(this);

            return page.isLoading || page.isWorkspaceTransitioning || page.pendingWorkspaceAction !== null;
        },

        /** The settings are always visible. Only the translations go back to the settings of the element. */
        isSettingsPanelClosable(): boolean {
            return editorPage(this).settingsPanelMode === 'translations';
        },

        showStructureBackButton(): boolean {
            return false;
        },

        pendingPreviewEntityFrameId(): string | null {
            return this.startEntityFrameId;
        },

        showFrameToolbarInToolbar(): boolean {
            return true;
        },

        toolbarSaveLabel(): string {
            return this.$t('global.default.save');
        },

        leaveDescription(): string {
            return this.$t('sw-experience-studio.singleEditor.leaveDescription');
        },

        showSingleEditorEmptyState(): boolean {
            const page = editorPage(this);

            return !page.isLoading && page.openLayouts.length === 0;
        },

        singleEditorEmptyState(): { icon: string; headline: string; description: string } {
            if (this.failedSingleLayoutId !== null) {
                return {
                    icon: 'regular-exclamation-triangle',
                    headline: this.$t('sw-experience-studio.singleEditor.loadErrorTitle'),
                    description: this.$t('sw-experience-studio.singleEditor.loadErrorDescription'),
                };
            }

            if (this.isSingleLayoutMissing) {
                return {
                    icon: 'regular-exclamation-triangle',
                    headline: this.$t('sw-experience-studio.singleEditor.missingTitle'),
                    description: this.$t('sw-experience-studio.singleEditor.missingDescription'),
                };
            }

            return {
                icon: 'regular-layout',
                headline: this.$t('sw-experience-studio.singleEditor.emptyTitle'),
                description: this.$t('sw-experience-studio.singleEditor.emptyDescription'),
            };
        },
    },

    mounted(): void {
        this.windowResizeHandler = () => this.onWindowResize();
        window.addEventListener('resize', this.windowResizeHandler);
    },

    beforeUnmount(): void {
        if (this.windowResizeHandler) {
            window.removeEventListener('resize', this.windowResizeHandler);
        }
        // An item that still loads must not open after the merchant left.
        this.singleLayoutRequestSequence += 1;
    },

    methods: {
        createdComponent(): void {
            void this.openSingleLayout((this.$route.params.id as string | undefined) || null);
        },

        /**
         * Opens the item of the link, or else the item that the merchant last had open here. The preview starts with
         * the same options each time, see `loadStartPreviewEntity`.
         */
        async openSingleLayout(requestedLayoutId: string | null): Promise<void> {
            const page = editorPage(this);
            const shellStore = getExperienceStudioShellStore();
            const layoutId = requestedLayoutId ?? shellStore.singleEditorLayoutId;
            const requestId = ++this.singleLayoutRequestSequence;

            this.isSingleLayoutMissing = false;
            this.failedSingleLayoutId = null;
            page.isLayoutPickerOpen = false;

            if (!layoutId) {
                // This request replaces one that may still load, which then no longer ends the loading state.
                page.isLoading = false;
                page.isLayoutPickerOpen = true;

                return;
            }

            page.isLoading = true;

            try {
                // The sales channel of the preview does not depend on the item, so both load at the same time.
                const [layout, , { languageContext }] = await Promise.all([
                    this.loadSingleLayout(layoutId),
                    page.ensureLayoutTypesLoaded(),
                    page.restoreWorkspacePreviewContext(null),
                ]);

                if (requestId !== this.singleLayoutRequestSequence) {
                    return;
                }

                if (!layout) {
                    shellStore.forgetSingleEditorLayout(layoutId);
                    page.resetWorkspaceEditor();
                    // A link names the item, so the merchant learns that it is gone. The last item is only a guess.
                    this.isSingleLayoutMissing = requestedLayoutId !== null;
                    page.isLayoutPickerOpen = requestedLayoutId === null;

                    return;
                }

                const salesChannelId = languageContext?.salesChannelId ?? null;
                page.resetWorkspaceEditor();
                page.applyPreviewLanguageContext(languageContext, []);
                page.previewSalesChannelId = salesChannelId;
                const frame = page.createPreviewFrame(layout.id);
                page.openLayouts = [page.createOpenLayoutState(layout)];
                page.frames = [frame];
                page.activateFrame(frame.id);
                shellStore.rememberSingleEditorLayout(layout.id);
                // The structure and the settings do not wait for the product, category or landing page of the preview.
                this.startEntityFrameId = frame.id;
                void this.loadStartPreviewEntity(requestId, frame.id, layout, salesChannelId);

                if (this.$route.params.id !== layout.id) {
                    await this.$router.replace({ name: 'sw.experience.studio.detail', params: { id: layout.id } });
                }
            } catch {
                if (requestId === this.singleLayoutRequestSequence) {
                    // A previous item must not stay open under the link of this one.
                    page.resetWorkspaceEditor();
                    this.failedSingleLayoutId = layoutId;
                }
            } finally {
                if (requestId === this.singleLayoutRequestSequence) {
                    page.isLoading = false;
                }
            }
        },

        /**
         * The preview starts with a product, category or landing page, see `findDefaultPreviewEntityId`. The search
         * takes several requests, so the item is already open when it answers. A late answer must not replace what
         * the merchant selected in the meantime, and it must not reach an item that the merchant opened after it.
         */
        async loadStartPreviewEntity(
            requestId: number,
            frameId: string,
            layout: ContentLayoutEntity,
            salesChannelId: string | null,
        ): Promise<void> {
            const page = editorPage(this);
            const entityId = await findDefaultPreviewEntityId(
                page.repositoryFactory,
                page.resolvePreviewContext(layout)?.entityType ?? null,
                layout.id,
                salesChannelId,
            ).catch(() => {
                // The item can be edited without a product, category or landing page, so the search may fail.
                return null;
            });
            const frame = page.frames.find((item) => item.id === frameId);

            if (this.startEntityFrameId === frameId) {
                this.startEntityFrameId = null;
            }

            if (requestId !== this.singleLayoutRequestSequence || !frame || frame.previewEntityId || !entityId) {
                return;
            }

            frame.previewEntityId = entityId;

            if (page.activeFrameId === frame.id) {
                page.previewEntityId = entityId;
            }
        },

        /** A link can name an item that was deleted, or no item at all. Both answer like an item that does not exist. */
        async loadSingleLayout(layoutId: string): Promise<ContentLayoutEntity | null> {
            const page = editorPage(this);

            try {
                return await page.layoutRepository.get(layoutId, Shopware.Context.api, page.layoutLoadCriteria);
            } catch (error) {
                if (isMissingLayoutError(error)) {
                    return null;
                }

                throw error;
            }
        },

        /**
         * The entry of the main toolbar keeps the open item. A link to a different item asks first, when the open item
         * has unsaved changes.
         */
        async onEditorRouteUpdate(to: RouteLocationNormalized): Promise<boolean> {
            const page = editorPage(this);
            const layoutId = (to.params.id as string | undefined) || null;
            const openLayoutId = page.openLayouts[0]?.id ?? null;

            if (layoutId === null) {
                if (openLayoutId !== null) {
                    return false;
                }

                void this.openSingleLayout(null);

                return true;
            }

            if (layoutId === openLayoutId) {
                return true;
            }

            if (!(await page.mayLeaveEditor(to))) {
                return false;
            }

            void this.openSingleLayout(layoutId);

            return true;
        },

        onLayoutPickerSelect(layoutId: string): void {
            void this.openSingleLayout(layoutId);
        },

        /** The settings stay open. Closing the translations shows the settings of the element again. */
        onSettingsPanelClose(): void {
            const page = editorPage(this);
            page.settingsPanelMode = 'element';

            // The focused close button disappears, so the focus goes back to the button that opened the translations.
            void this.$nextTick(() => {
                (this.$refs.experienceStudioCanvas as EditorLayoutRef | undefined)?.focusTranslate?.();
            });
        },

        /** The settings are never closed here, so a smaller window limits their width again and keeps the preview visible. */
        onWindowResize(): void {
            const page = editorPage(this);
            page.setElementSettingsWidth(page.elementSettingsWidth);
        },

        retryLoad(): void {
            void this.openSingleLayout(this.failedSingleLayoutId);
        },

        getSaveSuccessMessage(): string {
            return this.$t('sw-experience-studio.singleEditor.saved', {
                name: editorPage(this).openLayouts[0]?.layout.name ?? '',
            });
        },

        backToOverview(): Promise<unknown> {
            return this.$router.push({
                name: 'sw.experience.studio.index',
                query: getExperienceStudioShellStore().overviewQuery,
            });
        },
    },
});
