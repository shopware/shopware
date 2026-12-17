import type { DirectiveBinding } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import type {
    ContentSystemLayoutCopyResponse,
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import { getExperienceStudioWorkspaceStore } from '../../store/experience-studio-workspace.store';
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from '../../util/layout-overview-error.util';
import { joinSalesChannelNames } from '../../util/layout-overview.util';
import template from './sw-experience-studio-overview-item-menu.html.twig';
import './sw-experience-studio-overview-item-menu.scss';

const SNIPPETS = 'sw-experience-studio.overview.itemMenu';

/**
 * Marks a menu item as `aria-disabled` and keeps it in the keyboard navigation of the menu. The menu skips an item
 * with `disabled`, and a menu item replaces an `aria-disabled` that it gets as attribute.
 */
function setAriaDisabled(element: HTMLElement, binding: DirectiveBinding<boolean>): void {
    if (binding.value) {
        element.setAttribute('aria-disabled', 'true');

        return;
    }

    element.removeAttribute('aria-disabled');
}

// The menu is a layer above the page at 1300, and a tooltip of the Administration is at 1100 below it.
const MENU_TOOLTIP_Z_INDEX = 1310;

/**
 * The actions of one item in the grid, the table and the details of the Overview: add it to a workspace or to a new
 * workspace, duplicate it, and delete it. The Overview shows only the actions the merchant has the permission for.
 * Delete is the exception for a default template: the menu shows it, but the merchant cannot use it, and its tooltip
 * gives the reason.
 *
 * After an action it emits what changed: `workspace-changed` with the id of the workspace, `copied` with the id of
 * the copy, `deleted` with the id of the item, or `items-changed` when a different user deleted the item.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    directives: {
        ariaDisabled: {
            mounted: setAriaDisabled,
            updated: setAriaDisabled,
        },
    },

    props: {
        item: {
            type: Object as PropType<ContentSystemLayoutOverviewItem>,
            required: true,
        },
        workspaces: {
            type: Array as PropType<ContentSystemLayoutOverviewWorkspace[]>,
            required: true,
        },
        allowAddToWorkspace: {
            type: Boolean,
            required: false,
            default: false,
        },
        allowCopy: {
            type: Boolean,
            required: false,
            default: false,
        },
        allowDelete: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** Whether a template is the default of the kind of the item for all sales channels. */
        defaultExists: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: [
        'workspace-changed',
        'copied',
        'deleted',
        'items-changed',
    ],

    data() {
        return {
            isBusy: false,
            isWorkspaceModalOpen: false,
            isDeleteModalOpen: false,
        };
    },

    computed: {
        /** Why the merchant cannot delete the item; empty when the merchant can. */
        deleteBlockedReason(): string {
            if (this.item.default) {
                return this.$t(`${SNIPPETS}.deleteDefault`);
            }

            if (this.item.defaultSalesChannels.length > 0) {
                const salesChannels = joinSalesChannelNames(this.item.defaultSalesChannels);

                return salesChannels === null
                    ? this.$t(`${SNIPPETS}.deleteDefaultInHiddenSalesChannels`)
                    : this.$t(`${SNIPPETS}.deleteDefaultInSalesChannels`, { salesChannels });
            }

            return '';
        },

        /** The tooltip of a delete that the merchant cannot use; next to the menu, so it covers no other action. */
        deleteTooltip(): { message: string; disabled: boolean; position: 'left'; zIndex: number } {
            return {
                message: this.deleteBlockedReason,
                disabled: this.deleteBlockedReason === '',
                position: 'left',
                zIndex: MENU_TOOLTIP_Z_INDEX,
            };
        },
    },

    methods: {
        /** A blocked delete keeps the menu open and does nothing; its reason is in the item. */
        onSelectDelete(event: Event): void {
            if (this.deleteBlockedReason !== '') {
                event.preventDefault();

                return;
            }

            this.isDeleteModalOpen = true;
        },

        /** The workspace gets the item when it does not have it yet; else the menu adds nothing and says so. */
        async addToWorkspace(workspace: ContentSystemLayoutOverviewWorkspace): Promise<void> {
            if (this.isBusy) {
                return;
            }

            this.isBusy = true;
            const names = { name: this.item.name, workspace: workspace.name };

            try {
                const store = getExperienceStudioWorkspaceStore();
                const addedLayoutIds = await store.addLayouts(workspace.id, [this.item.id]);

                if (addedLayoutIds.length === 0) {
                    useNotification().createNotificationInfo({
                        message: this.$t('sw-experience-studio.overview.bulk.alreadyInWorkspace', names),
                    });

                    return;
                }

                useNotification().createNotificationSuccess({ message: this.$t(`${SNIPPETS}.addedToWorkspace`, names) });
                this.$emit('workspace-changed', workspace.id);
            } catch {
                useNotification().createNotificationError({ message: this.$t(`${SNIPPETS}.addToWorkspaceFailed`, names) });
                // A different user may have deleted the workspace.
                this.$emit('items-changed');
            } finally {
                this.isBusy = false;
            }
        },

        onWorkspaceCreated(workspaceId: string): void {
            this.isWorkspaceModalOpen = false;
            this.$emit('workspace-changed', workspaceId);
        },

        async copy(): Promise<void> {
            if (this.isBusy) {
                return;
            }

            this.isBusy = true;

            try {
                const copy = await Shopware.Service('contentSystemLayoutOverviewService').copy(this.item.id);

                useNotification().createNotificationSuccess({ message: this.getCopiedMessage(copy) });
                this.$emit('copied', copy.id);
            } catch (error) {
                const isGone = getLayoutOverviewErrorCode(error) === LAYOUT_OVERVIEW_ERROR.layoutNotFound;

                // A different user deleted the item: the Overview warns, as its other actions do, and shows the list.
                if (isGone) {
                    useNotification().createNotificationWarning({
                        message: this.$t(`${SNIPPETS}.notFound`, { name: this.item.name }),
                    });
                    this.$emit('items-changed');
                } else {
                    useNotification().createNotificationError({
                        message: this.$t(`${SNIPPETS}.copyFailed`, { name: this.item.name }),
                    });
                }
            } finally {
                this.isBusy = false;
            }
        },

        /** The copy has the published content only, and a copy of a page has no landing page. */
        getCopiedMessage(copy: ContentSystemLayoutCopyResponse): string {
            const parts = [this.$t(`${SNIPPETS}.copied`, { name: copy.name })];

            if (copy.originalHasUnpublishedChanges) {
                parts.push(this.$t(`${SNIPPETS}.copiedWithoutChanges`, { name: this.item.name }));
            }

            if (this.item.kind === 'landing_page') {
                parts.push(this.$t(`${SNIPPETS}.copiedWithoutLandingPage`));
            }

            return parts.join(' ');
        },

        onDeleted(id: string): void {
            this.isDeleteModalOpen = false;
            this.$emit('deleted', id);
        },

        onItemsChanged(): void {
            this.isDeleteModalOpen = false;
            this.$emit('items-changed');
        },
    },
});
