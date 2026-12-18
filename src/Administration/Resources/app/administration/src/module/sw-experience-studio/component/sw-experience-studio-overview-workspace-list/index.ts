import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-workspace-list.html.twig';
import { getExperienceStudioWorkspaceStore } from '../../store/experience-studio-workspace.store';
import type { LayoutOverviewNavItem } from '../sw-experience-studio-overview-nav-group';

type Workspace = ContentSystemLayoutOverviewWorkspace;

/**
 * The workspaces in the left panel of the Overview: one row for each workspace with its name and the number of its
 * items. A user who can change workspaces creates an empty workspace here and renames a workspace, and a user who can
 * delete workspaces deletes one after a confirmation. While no workspace exists, it shows only the headline with the
 * action that creates one, and nothing to a user who cannot create a workspace. The headline folds the list away and
 * back, and the browser remembers it for the user.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        workspaces: {
            type: Array as PropType<Workspace[]>,
            required: true,
        },
        /** The workspace whose list the Overview shows. */
        activeWorkspaceId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** Whether the user can create a workspace. */
        allowCreate: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** Whether the user can rename a workspace. */
        allowRename: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** Whether the user can delete a workspace. */
        allowDelete: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: [
        'select',
        'created',
        'renamed',
        'deleted',
    ],

    data() {
        return {
            isCreateModalOpen: false,
            renamedWorkspace: null as Workspace | null,
            workspaceToDelete: null as Workspace | null,
        };
    },

    computed: {
        items(): LayoutOverviewNavItem[] {
            return this.workspaces.map((workspace) => ({
                id: workspace.id,
                name: workspace.name,
                count: workspace.itemCount,
            }));
        },
    },

    methods: {
        findWorkspace(id: string): Workspace | null {
            return this.workspaces.find((workspace) => workspace.id === id) ?? null;
        },

        getMenuLabel(item: LayoutOverviewNavItem): string | null {
            if (!this.allowRename && !this.allowDelete) {
                return null;
            }

            return this.$t('sw-experience-studio.overview.workspace.menu', { name: item.name });
        },

        onCreated(workspaceId: string): void {
            this.isCreateModalOpen = false;
            this.$emit('created', workspaceId);
        },

        onRenamed(workspaceId: string): void {
            this.renamedWorkspace = null;
            this.$emit('renamed', workspaceId);
        },

        /** Deletes the workspace through the store of the editor, which also leaves it when the canvas shows it. */
        async deleteWorkspace(): Promise<void> {
            if (this.workspaceToDelete !== null) {
                await getExperienceStudioWorkspaceStore().remove(this.workspaceToDelete.id);
            }
        },

        onDeleted(): void {
            const workspaceId = this.workspaceToDelete?.id;

            this.workspaceToDelete = null;
            this.$emit('deleted', workspaceId);
        },
    },
});
