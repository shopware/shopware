import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-nav.html.twig';
import './sw-experience-studio-overview-nav.scss';
import type { LayoutOverviewNavItem } from '../sw-experience-studio-overview-nav-group';

interface ViewEntry {
    view: string;
    label: string;
    icon: string;
    count: number;
}

/**
 * The left panel of the Overview: the views with the number of their items, then the saved views, the workspaces and
 * the labels.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        views: {
            type: Array as PropType<ViewEntry[]>,
            required: true,
        },
        /** The view the list shows; `null` while the list shows something else, for example a workspace. */
        activeView: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        savedViews: {
            type: Array as PropType<ContentSystemLayoutOverviewSavedView[]>,
            required: false,
            default: () => [],
        },
        activeSavedViewId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: false,
            default: () => [],
        },
        activeLabelId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** Whether the user can create, change and delete labels, and create and rename workspaces. */
        allowEdit: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** Whether the user can delete workspaces. */
        allowDeleteWorkspace: {
            type: Boolean,
            required: false,
            default: false,
        },
        workspaces: {
            type: Array as PropType<ContentSystemLayoutOverviewWorkspace[]>,
            required: false,
            default: () => [],
        },
        activeWorkspaceId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
    },

    emits: [
        'select-view',
        'select-workspace',
        'workspace-created',
        'workspace-renamed',
        'workspace-deleted',
        'select-saved-view',
        'saved-view-saved',
        'saved-view-deleted',
        'select-label',
        'labels-changed',
    ],

    computed: {
        viewItems(): LayoutOverviewNavItem[] {
            return this.views.map((entry) => ({ id: entry.view, name: entry.label, count: entry.count }));
        },
    },

    methods: {
        getViewIcon(view: string): string {
            return this.views.find((entry) => entry.view === view)?.icon ?? 'regular-layout';
        },
    },
});
