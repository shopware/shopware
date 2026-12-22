import type CriteriaType from 'src/core/data/criteria.data';
import type Repository from 'src/core/data/repository.data';
import {
    VIEWPORT_PRESETS,
    VIEWPORT_WIDTHS,
    type ViewportPreset,
} from '../../component/sw-experience-studio-canvas/canvas.config';
import {
    createContentLayoutRepository,
    isMissingLayoutError,
    type ContentLayoutEntity,
    type ContentLayoutRepository,
} from '../../util/content-layout-repository.util';
import { findDefaultPreviewEntityId } from '../../util/default-preview-entity.util';
import {
    addLayoutPreviewAssignments,
    resolveLayoutPreviewContext,
    type LayoutPreviewContext,
} from '../../util/layout-preview-context.util';
import {
    getPreviewLanguageOptions,
    loadPreviewLanguageContext,
    resolvePreviewEntityId,
    resolvePreviewSalesChannel,
    type PreviewLanguageContext,
} from '../../util/preview-selection.util';
import type { PreviewTabSelection } from '../../util/preview-tab-link.util';
import { getStorefrontSalesChannelCriteria } from '../../util/sales-channel-criteria.util';
import template from './sw-experience-studio-preview-tab.html.twig';
import './sw-experience-studio-preview-tab.scss';

const { Criteria } = Shopware.Data;

type ContentSystemEntityTypeService = {
    getEntityTypes: () => Promise<string[]>;
};

function isViewportPreset(value: unknown): value is ViewportPreset {
    return VIEWPORT_PRESETS.includes(value as ViewportPreset);
}

function isSameSelection(first: PreviewTabSelection, second: PreviewTabSelection): boolean {
    return (
        [
            'entityId',
            'languageId',
            'viewport',
            'salesChannelId',
        ] as const
    ).every((key) => first[key] === second[key]);
}

/**
 * Shows the saved state of one layout as a shopper sees it, without the Administration around it.
 * Every selection is kept in the link, so a reload or a shared link shows the same preview.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: [
        'repositoryFactory',
        'contentSystemLayoutWriteService',
    ],

    mixins: [
        Shopware.Mixin.getByName('notification'),
    ],

    props: {
        layoutId: {
            type: String,
            required: true,
        },
        selection: {
            type: Object as PropType<PreviewTabSelection>,
            required: false,
            default: () => ({}),
        },
    },

    data() {
        return {
            isLoading: true,
            hasLoadError: false,
            layout: null as ContentLayoutEntity | null,
            availableLayoutTypes: [] as string[],
            salesChannelId: null as string | null,
            languageContext: null as PreviewLanguageContext | null,
            languageId: null as string | null,
            entityId: null as string | null,
            viewport: 'desktop' as ViewportPreset,
            // The selections that the tab took from the link or wrote to it last.
            linkSelection: {} as PreviewTabSelection,
            // Only the latest load and the latest sales channel change may write their result.
            requestSequence: 0,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.layout?.name ?? null),
        };
    },

    computed: {
        layoutRepository(): ContentLayoutRepository {
            return createContentLayoutRepository(
                this.repositoryFactory.create('content_layout'),
                this.contentSystemLayoutWriteService,
            );
        },

        salesChannelRepository(): Repository<'sales_channel'> {
            return this.repositoryFactory.create('sales_channel');
        },

        salesChannelCriteria(): CriteriaType {
            return getStorefrontSalesChannelCriteria();
        },

        previewContext(): LayoutPreviewContext | null {
            return resolveLayoutPreviewContext(this.layout, this.availableLayoutTypes);
        },

        previewEntityType(): string | null {
            return this.previewContext?.entityType ?? null;
        },

        languageOptions(): Array<{ value: string; label: string }> {
            return getPreviewLanguageOptions(this.languageContext);
        },

        viewportStyle(): Record<string, string> {
            // Desktop fills the browser tab, the smaller viewports keep the width of the device they stand for.
            if (this.viewport === 'desktop') {
                return { width: '100%' };
            }

            return { width: `${VIEWPORT_WIDTHS[this.viewport]}px` };
        },

        entityContext(): apiContext {
            return {
                ...Shopware.Context.api,
                ...(this.languageId ? { languageId: this.languageId as EntityKey<'language'> } : {}),
            };
        },
    },

    watch: {
        // The route keeps this component when another link is opened in the same browser tab.
        layoutId(): void {
            this.showLinkedPreview();
        },

        selection(selection: PreviewTabSelection): void {
            // The tab's own selections come back from the route as well; only a link from elsewhere differs from them.
            if (!isSameSelection(selection, this.linkSelection)) {
                this.showLinkedPreview();
            }
        },
    },

    created() {
        void this.loadPreview();
    },

    methods: {
        showLinkedPreview(): void {
            this.layout = null;
            this.salesChannelId = null;
            this.languageContext = null;
            this.languageId = null;
            this.entityId = null;
            void this.loadPreview();
        },

        async loadPreview(): Promise<void> {
            const requestId = ++this.requestSequence;
            this.isLoading = true;
            this.hasLoadError = false;
            this.linkSelection = { ...this.selection };

            try {
                // Without the entity types no layout can be told to need a preview entity, so their failure is a load error.
                const [layout, layoutTypes] = await Promise.all([
                    this.loadLayout(),
                    (Shopware.Service('contentSystemEntityTypeService') as ContentSystemEntityTypeService).getEntityTypes(),
                ]);
                if (requestId !== this.requestSequence) {
                    return;
                }

                this.layout = layout;
                this.availableLayoutTypes = layoutTypes;

                if (!layout) {
                    return;
                }

                this.viewport = this.resolveViewport(this.selection.viewport);
                const { salesChannelId, languageContext } = await resolvePreviewSalesChannel(
                    this.salesChannelRepository,
                    this.selection.salesChannelId ?? null,
                );
                if (requestId !== this.requestSequence) {
                    return;
                }

                this.applySalesChannel(salesChannelId, languageContext);
                const entityId = await this.resolveEntityId(this.selection.entityId ?? (await this.findStartEntityId()));
                if (requestId !== this.requestSequence) {
                    return;
                }

                this.entityId = entityId;
                this.updateLink();
            } catch {
                if (requestId !== this.requestSequence) {
                    return;
                }

                // Only a layout that does not exist is "not found"; a failed request is told as such, with a retry.
                this.hasLoadError = true;
            } finally {
                if (requestId === this.requestSequence) {
                    this.isLoading = false;
                }
            }
        },

        async loadLayout(): Promise<ContentLayoutEntity | null> {
            const criteria = addLayoutPreviewAssignments(new Criteria(1, 1));

            try {
                return await this.layoutRepository.get(this.layoutId, Shopware.Context.api, criteria);
            } catch (error) {
                if (isMissingLayoutError(error)) {
                    return null;
                }

                throw error;
            }
        },

        resolveViewport(requested: string | undefined): ViewportPreset {
            return isViewportPreset(requested) ? requested : 'desktop';
        },

        applySalesChannel(salesChannelId: string | null, context: PreviewLanguageContext | null): void {
            const requestedLanguageId = this.languageId ?? this.selection.languageId ?? null;

            this.salesChannelId = salesChannelId;
            this.languageContext = context;

            if (!context) {
                this.languageId = null;

                return;
            }

            this.languageId =
                requestedLanguageId && context.languageIds.includes(requestedLanguageId)
                    ? requestedLanguageId
                    : context.defaultLanguageId;
        },

        /** A link without an entity starts with the same one as the single editor, or else with any that uses the layout. */
        async findStartEntityId(): Promise<string | null> {
            const startEntityId = await findDefaultPreviewEntityId(
                this.repositoryFactory,
                this.previewEntityType,
                this.layoutId,
                this.salesChannelId,
            ).catch(() => {
                // A role may not allow this search. The preview then still starts with an entity that uses the layout.
                return null;
            });

            return startEntityId ?? this.previewContext?.entityId ?? null;
        },

        async resolveEntityId(requestedId: string | null | undefined): Promise<string | null> {
            const entityType = this.previewEntityType;

            if (!entityType) {
                return null;
            }

            const { entityId } = await resolvePreviewEntityId(
                this.repositoryFactory.create(entityType as keyof EntitySchema.EntityKeys),
                requestedId,
            );

            return entityId;
        },

        async onSalesChannelChange(salesChannelId: string | null): Promise<void> {
            if (!salesChannelId || salesChannelId === this.salesChannelId) {
                return;
            }

            const requestId = ++this.requestSequence;

            try {
                const context = await loadPreviewLanguageContext(this.salesChannelRepository, salesChannelId);
                if (requestId !== this.requestSequence) {
                    return;
                }

                this.applySalesChannel(salesChannelId, context);
            } catch {
                if (requestId === this.requestSequence) {
                    // The shown preview is still valid, so it stays, as in a frame of the Experience Studio.
                    this.createNotificationError({
                        message: this.$t('sw-experience-studio.detail.toolbar.previewLanguageLoadError'),
                    });
                }

                return;
            }

            this.updateLink();
        },

        onLanguageChange(languageId: string): void {
            this.languageId = languageId;
            this.updateLink();
        },

        onEntityChange(entityId: string | null): void {
            if (!entityId) {
                return;
            }

            this.entityId = entityId;
            this.updateLink();
        },

        onViewportChange(viewport: string): void {
            if (!isViewportPreset(viewport)) {
                return;
            }

            this.viewport = viewport;
            this.updateLink();
        },

        updateLink(): void {
            const query: PreviewTabSelection = {
                ...(this.entityId ? { entityId: this.entityId } : {}),
                ...(this.languageId ? { languageId: this.languageId } : {}),
                viewport: this.viewport,
                ...(this.salesChannelId ? { salesChannelId: this.salesChannelId } : {}),
            };

            this.linkSelection = query;
            void this.$router.replace({ query });
        },
    },
});
