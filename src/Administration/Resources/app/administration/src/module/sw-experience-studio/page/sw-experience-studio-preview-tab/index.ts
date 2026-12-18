import type CriteriaType from 'src/core/data/criteria.data';
import type Repository from 'src/core/data/repository.data';
import {
    VIEWPORT_PRESETS,
    VIEWPORT_WIDTHS,
    type ViewportPreset,
} from '../../component/sw-experience-studio-canvas/canvas.config';
import {
    createContentLayoutRepository,
    type ContentLayoutEntity,
    type ContentLayoutRepository,
} from '../../util/content-layout-repository.util';
import { resolveLayoutPreviewContext, type LayoutPreviewContext } from '../../util/layout-preview-context.util';
import {
    loadPreviewLanguageContext,
    resolvePreviewEntityId,
    resolvePreviewSalesChannel,
    type PreviewLanguageContext,
} from '../../util/preview-selection.util';
import { getStorefrontSalesChannelCriteria } from '../../util/sales-channel-criteria.util';
import template from './sw-experience-studio-preview-tab.html.twig';
import './sw-experience-studio-preview-tab.scss';

const { Criteria } = Shopware.Data;

/**
 * The selections of a preview tab, as they are kept in its link.
 *
 * @private
 * @sw-package discovery
 */
export type PreviewTabSelection = {
    entityId?: string;
    languageId?: string;
    viewport?: string;
    salesChannelId?: string;
};

type ContentSystemEntityTypeService = {
    getEntityTypes: () => Promise<string[]>;
};

function isViewportPreset(value: unknown): value is ViewportPreset {
    return VIEWPORT_PRESETS.includes(value as ViewportPreset);
}

/**
 * A link with a malformed layout ID is rejected as a bad request; like a deleted layout, it names no layout.
 */
function isMissingLayoutError(error: unknown): boolean {
    const status = (error as { response?: { status?: number } } | null)?.response?.status;

    return status === 400 || status === 404;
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
            const context = this.languageContext;

            if (!context) {
                return [];
            }

            return context.languageIds
                .map((value) => ({ value, label: context.languageNames[value] ?? value }))
                .sort((first, second) => first.label.localeCompare(second.label));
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
        // The route keeps this component when a link to another layout is opened in the same browser tab.
        layoutId(): void {
            this.layout = null;
            this.salesChannelId = null;
            this.languageContext = null;
            this.languageId = null;
            this.entityId = null;
            void this.loadPreview();
        },
    },

    created() {
        void this.loadPreview();
    },

    methods: {
        async loadPreview(): Promise<void> {
            const requestId = ++this.requestSequence;
            this.isLoading = true;
            this.hasLoadError = false;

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
                const entityId = await this.resolveEntityId(this.selection.entityId ?? this.previewContext?.entityId);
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
            const criteria = new Criteria(1, 1);
            criteria.addAssociation('productContentLayouts');
            criteria.addAssociation('categoryContentLayouts');
            criteria.addAssociation('landingPageContentLayouts');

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
                    this.hasLoadError = true;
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

            void this.$router.replace({ query });
        },
    },
});
