import type {
    ContentSystemLayoutLabel,
    ContentSystemLayoutLabelColor,
} from 'src/core/service/api/content-system-layout-label.api.service';
import template from './sw-experience-studio-overview-label-list.html.twig';
import type { LayoutOverviewNavItem } from '../sw-experience-studio-overview-nav-group';

/**
 * The labels in the left panel of the Overview: one row for each label with its colour, its name and the number of items
 * that have it. A user who can change items can create, change and delete labels here. It shows nothing while no label
 * exists. The headline folds the list away and back, and the browser remembers it for the user.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: true,
        },
        /** The label whose items the Overview shows. */
        activeLabelId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        allowEdit: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: [
        'select',
        'changed',
    ],

    data() {
        return {
            isModalOpen: false,
            modalLabel: null as ContentSystemLayoutLabel | null,
            modalMode: 'edit' as 'edit' | 'delete',
        };
    },

    computed: {
        items(): LayoutOverviewNavItem[] {
            return this.labels.map((label) => ({ id: label.id, name: label.name, count: label.itemCount }));
        },
    },

    methods: {
        getColor(id: string): ContentSystemLayoutLabelColor {
            return this.labels.find((label) => label.id === id)?.color ?? 'grey';
        },

        getMenuLabel(item: LayoutOverviewNavItem): string | null {
            return this.allowEdit ? this.$t('sw-experience-studio.overview.label.menuLabel', { name: item.name }) : null;
        },

        openModal(labelId: string | null, mode: 'edit' | 'delete' = 'edit'): void {
            this.modalLabel = this.labels.find((label) => label.id === labelId) ?? null;
            this.modalMode = mode;
            this.isModalOpen = true;
        },

        onChanged(): void {
            this.isModalOpen = false;
            this.$emit('changed');
        },
    },
});
