import useNotification from 'src/app/composables/use-notification';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import type {
    ContentSystemLayoutLabel,
    ContentSystemLayoutLabelData,
} from 'src/core/service/api/content-system-layout-label.api.service';
import { getExperienceStudioWorkspaceStore } from '../../store/experience-studio-workspace.store';
import { changeLayoutLabel } from '../../util/layout-overview-label-change.util';
import type { LayoutLabelChangeResult, LayoutLabelRequest } from '../../util/layout-overview-label-change.util';
import template from './sw-experience-studio-overview-bulk-bar.html.twig';
import './sw-experience-studio-overview-bulk-bar.scss';

const SNIPPETS = 'sw-experience-studio.overview.bulk';

/**
 * The actions for the items that the merchant selected in the grid or the table of the Overview: add or remove a
 * label, add the items to a workspace or to a new workspace, and clear the selection.
 *
 * A label goes to each selected item that still exists, and the bar tells how many items got it and how many did not.
 * When the server changed the labels of the items, it emits `item-labels-changed` with the change.
 * After a change of the labels it emits `labels-changed`, or `items-changed` with the ids of the items that do not
 * exist any more.
 * After it added the items to a workspace, it emits `workspace-changed` with the id of the workspace.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        /** The selected items. */
        items: {
            type: Array as PropType<ContentSystemLayoutOverviewItem[]>,
            required: true,
        },
        /** All labels of the Overview. */
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: true,
        },
        workspaces: {
            type: Array as PropType<ContentSystemLayoutOverviewWorkspace[]>,
            required: true,
        },
    },

    emits: [
        'deselect',
        'item-labels-changed',
        'labels-changed',
        'items-changed',
        'workspace-changed',
    ],

    data() {
        return {
            isWorkspaceModalOpen: false,
            isAddingToWorkspace: false,
        };
    },

    computed: {
        layoutIds(): string[] {
            return this.items.map((item) => item.id);
        },
    },

    methods: {
        assign(labelId: string, layoutIds: string[]): Promise<void> {
            return this.changeLabels({ action: 'assign', labelId }, layoutIds);
        },

        create(label: ContentSystemLayoutLabelData, layoutIds: string[]): Promise<void> {
            return this.changeLabels({ action: 'create', label }, layoutIds);
        },

        unassign(labelId: string, layoutIds: string[]): Promise<void> {
            return this.changeLabels({ action: 'unassign', labelId }, layoutIds);
        },

        /**
         * Changes the labels and loads the labels again, also after a failure: a different user may have deleted the
         * label. The server answers the ids of the items that do not exist any more, so the Overview loads its list
         * again and removes them from the selection.
         */
        async changeLabels(request: LayoutLabelRequest, layoutIds: string[]): Promise<void> {
            // The name of a removed label; the server answers the name of an added one.
            const name = this.labels.find((label) => request.action !== 'create' && label.id === request.labelId)?.name;
            let missingIds: string[] = [];

            try {
                const result = await changeLayoutLabel(request, layoutIds);

                missingIds = result.missingIds;

                if (result.change.layoutIds.length > 0) {
                    this.$emit('item-labels-changed', result.change);
                }

                this.notifyChanged(request.action === 'unassign', result.label?.name ?? name ?? '', result);
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-experience-studio.overview.label.changeFailed'),
                });
            }

            if (missingIds.length > 0) {
                this.$emit('items-changed', missingIds);

                return;
            }

            this.$emit('labels-changed');
        },

        notifyChanged(isRemoved: boolean, name: string, result: LayoutLabelChangeResult): void {
            const count = result.changedCount;
            const message = this.$t(`${SNIPPETS}.${isRemoved ? 'labelRemoved' : 'labelAdded'}`, { name, count }, count);

            this.notify(message, result.missingCount, `${SNIPPETS}.${isRemoved ? 'itemsMissing' : 'labelNotAdded'}`);
        },

        /** A result with items that do not exist any more is a warning, which also tells their number. */
        notify(message: string, missingCount: number, missingSnippet: string): void {
            if (missingCount === 0) {
                useNotification().createNotificationSuccess({ message });

                return;
            }

            useNotification().createNotificationWarning({
                message: `${message} ${this.$t(missingSnippet, { count: missingCount }, missingCount)}`,
            });
        },

        /**
         * A workspace gets each item it does not have yet. When it has all of them already, the bar adds nothing
         * and says so.
         */
        async addToWorkspace(workspace: ContentSystemLayoutOverviewWorkspace): Promise<void> {
            if (this.isAddingToWorkspace) {
                return;
            }

            this.isAddingToWorkspace = true;

            try {
                const store = getExperienceStudioWorkspaceStore();
                const addedLayoutIds = await store.addLayouts(workspace.id, this.layoutIds);

                this.notifyAddedToWorkspace(workspace, addedLayoutIds);

                if (addedLayoutIds.length > 0) {
                    this.$emit('workspace-changed', workspace.id);
                }
            } catch {
                useNotification().createNotificationError({
                    message: this.$t(`${SNIPPETS}.addToWorkspaceFailed`, { workspace: workspace.name }),
                });
                // A different user may have deleted the workspace.
                this.$emit('items-changed');
            } finally {
                this.isAddingToWorkspace = false;
            }
        },

        notifyAddedToWorkspace(workspace: ContentSystemLayoutOverviewWorkspace, addedLayoutIds: string[]): void {
            const present = this.items.filter((item) => !addedLayoutIds.includes(item.id));

            if (addedLayoutIds.length > 0) {
                useNotification().createNotificationSuccess({
                    message: this.$t(
                        `${SNIPPETS}.addedToWorkspace`,
                        { workspace: workspace.name, count: addedLayoutIds.length },
                        addedLayoutIds.length,
                    ),
                });
            }

            if (present.length === 0) {
                return;
            }

            useNotification().createNotificationInfo({
                message:
                    present.length === 1
                        ? this.$t(`${SNIPPETS}.alreadyInWorkspace`, { workspace: workspace.name, name: present[0].name })
                        : this.$t(`${SNIPPETS}.alreadyInWorkspaceCount`, {
                              workspace: workspace.name,
                              count: present.length,
                          }),
            });
        },

        /** A new workspace with the selected items: the Overview then shows its list. */
        onWorkspaceCreated(workspaceId: string): void {
            this.isWorkspaceModalOpen = false;
            this.$emit('workspace-changed', workspaceId);
        },
    },
});
