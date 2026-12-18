import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import template from './sw-experience-studio-overview-saved-view-list.html.twig';
import type { LayoutOverviewNavItem } from '../sw-experience-studio-overview-nav-group';

type SavedView = ContentSystemLayoutOverviewSavedView;

/**
 * The saved views in the left panel of the Overview: the own views of the user and the shared ones. Only the user who
 * created a view gets the menu to rename, share or delete it. It shows nothing while no saved view exists. The headline
 * folds the list away and back, and the browser remembers it for the user.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        views: {
            type: Array as PropType<SavedView[]>,
            required: true,
        },
        /** The saved view the Overview shows. */
        activeViewId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
    },

    emits: [
        'select',
        'saved',
        'deleted',
    ],

    data() {
        return {
            editedView: null as SavedView | null,
            viewToDelete: null as SavedView | null,
        };
    },

    computed: {
        items(): LayoutOverviewNavItem[] {
            return this.views.map((view) => ({ id: view.id, name: view.name }));
        },
    },

    methods: {
        findView(id: string): SavedView | null {
            return this.views.find((view) => view.id === id) ?? null;
        },

        /** Only the user who created a view changes it. */
        getMenuLabel(item: LayoutOverviewNavItem): string | null {
            if (this.findView(item.id)?.isOwner !== true) {
                return null;
            }

            return this.$t('sw-experience-studio.overview.savedView.menu', { name: item.name });
        },

        select(id: string): void {
            const view = this.findView(id);

            if (view !== null) {
                this.$emit('select', view);
            }
        },

        onSaved(view: SavedView): void {
            this.editedView = null;
            this.$emit('saved', view);
        },

        async deleteView(): Promise<void> {
            if (this.viewToDelete !== null) {
                await Shopware.Service('contentSystemLayoutOverviewViewService').deleteView(this.viewToDelete.id);
            }
        },

        onDeleted(): void {
            const view = this.viewToDelete;

            this.viewToDelete = null;
            this.$emit('deleted', view);
        },
    },
});
