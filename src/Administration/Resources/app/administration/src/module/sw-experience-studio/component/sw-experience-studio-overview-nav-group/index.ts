import { useId } from 'vue';
import template from './sw-experience-studio-overview-nav-group.html.twig';
import './sw-experience-studio-overview-nav-group.scss';
import { isLayoutOverviewNavGroupFolded, rememberLayoutOverviewNavGroupFolded } from '../../util/layout-overview-nav.util';
import type { LayoutOverviewNavGroup } from '../../util/layout-overview-nav.util';

/**
 * One row of a group of the left panel.
 *
 * @private
 * @sw-package discovery
 */
export interface LayoutOverviewNavItem {
    id: string;
    name: string;
    /** The number of items it lists, which the row shows at its end. */
    count?: number;
}

/**
 * A group of the left panel of the Overview: the views, the saved views, the workspaces or the labels. Each row selects
 * its list and can have a menu with actions. A group with a headline folds its rows away and back, and the browser
 * remembers it for the user; the headline can have a button that creates a row.
 *
 * The group shows the rows and emits what the merchant chose; the lists of the panel bring the actions and dialogs.
 * The rows are a design of the Experience Studio that Meteor has no component for yet.
 *
 * Slots, each with the `item` of the row: `icon` before the name, `meta` after it instead of the number, and `actions`
 * with the items of its menu. The default slot is for the dialogs of the list.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        items: {
            type: Array as PropType<LayoutOverviewNavItem[]>,
            required: true,
        },
        /** The row whose list the Overview shows. */
        activeId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** The headline; a group without one cannot be folded. */
        title: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** The group whose folding the browser remembers; it needs a headline. */
        group: {
            type: String as PropType<LayoutOverviewNavGroup | null>,
            required: false,
            default: null,
        },
        /** The name of the button in the headline that creates a row; without it, the headline has none. */
        createLabel: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** The name of the menu of a row, or `null` for a row without a menu. */
        menuLabel: {
            type: Function as PropType<(item: LayoutOverviewNavItem) => string | null>,
            required: false,
            default: () => null,
        },
    },

    emits: {
        select: (id: string) => typeof id === 'string',
        create: () => true,
    },

    setup() {
        return { titleId: useId() };
    },

    data() {
        return {
            isExpanded: this.group === null || !isLayoutOverviewNavGroupFolded(this.group),
        };
    },

    computed: {
        /** Without rows there is nothing to fold, and the headline is no button. */
        isFoldable(): boolean {
            return this.title !== null && this.items.length > 0;
        },

        showsItems(): boolean {
            return this.items.length > 0 && (this.isExpanded || this.title === null);
        },
    },

    methods: {
        toggleExpanded(): void {
            this.isExpanded = !this.isExpanded;

            if (this.group !== null) {
                rememberLayoutOverviewNavGroupFolded(this.group, !this.isExpanded);
            }
        },
    },
});
