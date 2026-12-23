import { useId } from 'vue';
import { WORKSPACE_PAGE_SIZE } from '../../store/experience-studio-workspace.store';
import type { ExperienceStudioWorkspaceStore } from '../../store/experience-studio-workspace.store';
import type { ContentWorkspace } from '../../types/workspace.types';
import template from './sw-experience-studio-workspace-list.html.twig';
import './sw-experience-studio-workspace-list.scss';

/**
 * The workspaces in the sidebar of a canvas that has no workspace yet: one row for each workspace with its name and the
 * number of its items. A row opens its workspace. A user who can change workspaces creates and renames one here, and a
 * user who can delete workspaces deletes one.
 *
 * The list shows the rows and emits what the merchant chose; the editor page brings the dialogs.
 * The rows are a design of the Experience Studio that Meteor has no component for yet.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['acl'],

    emits: [
        'select',
        'create',
        'rename',
        'delete',
    ],

    setup() {
        return { titleId: useId() };
    },

    data() {
        return {
            pageSize: WORKSPACE_PAGE_SIZE,
            /**
             * Whether the list waits for a page that it asked for itself. Other parts of the editor reload the same
             * workspaces, for example the workspace switch each time it opens: the rows stay until those arrive.
             */
            isLoading: false,
        };
    },

    computed: {
        /** A user with the editor role creates and renames workspaces. */
        allowEdit(): boolean {
            return this.acl.can('experience_studio.editor');
        },

        allowDelete(): boolean {
            return this.acl.can('experience_studio.deleter');
        },

        workspaceStore(): ExperienceStudioWorkspaceStore {
            return Shopware.Store.get('experienceStudioWorkspace' as never) as ExperienceStudioWorkspaceStore;
        },
    },

    created(): void {
        void this.loadPage(1);
    },

    methods: {
        /** The items of a workspace are the layouts on its canvas, whatever number of previews a layout has there. */
        getItemCount(workspace: ContentWorkspace): number {
            return new Set(workspace.configuration.frames.map((frame) => frame.layoutId)).size;
        },

        async loadPage(page: number): Promise<void> {
            this.isLoading = true;
            try {
                await this.workspaceStore.load(page);
            } finally {
                this.isLoading = false;
            }
        },
    },
});
