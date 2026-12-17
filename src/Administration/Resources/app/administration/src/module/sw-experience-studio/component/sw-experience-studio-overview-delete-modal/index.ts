import useNotification from 'src/app/composables/use-notification';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import { getWorkspaceNames } from '../../util/layout-overview-workspace.util';
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from '../../util/layout-overview-error.util';
import template from './sw-experience-studio-overview-delete-modal.html.twig';
import './sw-experience-studio-overview-delete-modal.scss';

const SNIPPETS = 'sw-experience-studio.overview.deleteModal';

/**
 * Asks the merchant to confirm the delete of an item of the Overview, and deletes it. Before the merchant confirms, it
 * tells what the delete removes: the item in all sales channels, its unpublished changes, its drafts in workspaces,
 * the assignments of a template, and the landing pages of a page. A page is deleted only together with its landing
 * pages. A landing page that also shows a different page, or has a Shopping Experiences layout, stays, and the modal
 * tells how many do.
 *
 * After the delete it emits `deleted` with the id of the item. When a different user deleted the item, made it a
 * default template or changed the landing pages of a page in the meantime, it says so and emits `items-changed`, so the
 * Overview shows the current list with the current numbers. Another failure keeps the modal open with the reason, and
 * nothing is deleted.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        item: {
            type: Object as PropType<ContentSystemLayoutOverviewItem>,
            required: true,
        },
        /** Whether a template is the default of the kind of the item for all sales channels. */
        defaultExists: {
            type: Boolean,
            required: true,
        },
    },

    emits: [
        'deleted',
        'items-changed',
        'close',
    ],

    data() {
        return {
            isDeleting: false,
            errorSnippet: null as string | null,
        };
    },

    computed: {
        isTemplate(): boolean {
            return this.item.kind === 'product' || this.item.kind === 'category';
        },

        /** The landing pages that show a page; the delete deletes them too. */
        landingPageCount(): number {
            return this.item.kind === 'landing_page' ? this.item.assignedCount : 0;
        },

        /** The landing pages that show a page and also a different page or a Shopping Experiences layout; they stay. */
        keptLandingPageCount(): number {
            return this.item.kind === 'landing_page' ? this.item.keptLandingPageCount : 0;
        },

        workspaceNames(): string {
            return getWorkspaceNames(this.item).join(', ');
        },

        /** What the assignments of a template turn into: the default of their kind, or no template. */
        assignmentsSnippet(): string {
            const kind = this.item.kind === 'category' ? 'Categories' : 'Products';

            return `${SNIPPETS}.${this.defaultExists ? 'useDefault' : 'noDefault'}${kind}`;
        },

        confirmLabel(): string {
            if (this.landingPageCount === 0) {
                return this.$t('global.default.delete');
            }

            return this.$t(`${SNIPPETS}.confirmWithLandingPages`, { count: this.landingPageCount }, this.landingPageCount);
        },
    },

    methods: {
        onModalRootChange(isOpen: boolean): void {
            if (!isOpen) {
                this.onClose();
            }
        },

        onClose(): void {
            if (!this.isDeleting) {
                this.$emit('close');
            }
        },

        async deleteItem(): Promise<void> {
            if (this.isDeleting) {
                return;
            }

            this.errorSnippet = null;
            this.isDeleting = true;

            try {
                const service = Shopware.Service('contentSystemLayoutOverviewService');

                // The server refuses the delete of a page when its landing pages are not the ones the modal names.
                await (this.item.kind === 'landing_page'
                    ? service.delete(this.item.id, this.landingPageCount)
                    : service.delete(this.item.id));

                useNotification().createNotificationSuccess({
                    message: this.$t(`${SNIPPETS}.deleted`, { name: this.item.name }),
                });
                this.$emit('deleted', this.item.id);
            } catch (error) {
                this.onDeleteFailed(getLayoutOverviewErrorCode(error));
            } finally {
                this.isDeleting = false;
            }
        },

        /**
         * A different user changed the item: the Overview shows the current list. Any other failure deleted nothing,
         * and the merchant can try again or cancel.
         */
        onDeleteFailed(code: string | null): void {
            const changeSnippets: Record<string, string> = {
                [LAYOUT_OVERVIEW_ERROR.layoutNotFound]: 'sw-experience-studio.overview.itemMenu.notFound',
                [LAYOUT_OVERVIEW_ERROR.layoutIsDefault]: `${SNIPPETS}.isDefault`,
                [LAYOUT_OVERVIEW_ERROR.layoutLandingPagesChanged]: `${SNIPPETS}.landingPagesChanged`,
            };
            const snippet = code === null ? undefined : changeSnippets[code];

            if (snippet !== undefined) {
                useNotification().createNotificationWarning({ message: this.$t(snippet, { name: this.item.name }) });
                this.$emit('items-changed');

                return;
            }

            this.errorSnippet =
                code === LAYOUT_OVERVIEW_ERROR.missingPrivilege ? `${SNIPPETS}.notAllowed` : `${SNIPPETS}.failed`;
        },
    },
});
