import type {
    ContentSystemLayoutLabel,
    ContentSystemLayoutLabelColor,
} from 'src/core/service/api/content-system-layout-label.api.service';
import {
    findLabelByName,
    getNextLabelColor,
    getLabelSelectionState,
    searchLabels,
} from '../../util/layout-overview-label.util';
import type { LayoutLabelledItem, LayoutLabelSelectionState } from '../../util/layout-overview-label.util';
import { LAYOUT_OVERVIEW_MAX_NAME_LENGTH } from '../../util/layout-overview.util';
import template from './sw-experience-studio-overview-label-menu.html.twig';
import './sw-experience-studio-overview-label-menu.scss';

const MENU_KEYS = [
    'Escape',
    'ArrowDown',
    'ArrowUp',
];

/**
 * The label menu of the Overview for one or more items: the merchant ticks and unticks labels, and creates a label by
 * typing a name that no label has. A label is ticked when all items have it. The menu stays open after each action.
 *
 * The component renders only the menu, so the parent puts it into the portal of a dropdown menu or of a submenu.
 * Options for the position of the menu, such as `reference`, `side-offset` and `match-trigger-width`, pass through to
 * the menu of Meteor.
 * It calls no API: it emits `assign` and `unassign` with the id of the label and the ids of the items, and `create`
 * with the name and the colour of the new label and the ids of the items that get it.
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
        /** The items whose labels the menu changes, with the ids of their labels. */
        items: {
            type: Array as PropType<LayoutLabelledItem[]>,
            required: true,
        },
        isSubMenu: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: [
        'assign',
        'unassign',
        'create',
    ],

    data() {
        return {
            term: '',
        };
    },

    computed: {
        layoutIds(): string[] {
            return this.items.map((item) => item.id);
        },

        trimmedTerm(): string {
            return this.term.trim();
        },

        shownLabels(): { label: ContentSystemLayoutLabel; state: LayoutLabelSelectionState }[] {
            return searchLabels(this.labels, this.term).map((label) => ({
                label,
                state: getLabelSelectionState(label, this.items),
            }));
        },

        exactLabel(): ContentSystemLayoutLabel | undefined {
            return findLabelByName(this.labels, this.term);
        },

        canCreate(): boolean {
            return (
                this.trimmedTerm !== '' &&
                this.trimmedTerm.length <= LAYOUT_OVERVIEW_MAX_NAME_LENGTH &&
                this.exactLabel === undefined &&
                this.layoutIds.length > 0
            );
        },

        nextColor(): ContentSystemLayoutLabelColor {
            return getNextLabelColor(this.labels);
        },
    },

    methods: {
        ariaChecked(state: LayoutLabelSelectionState): 'true' | 'false' | 'mixed' {
            if (state === 'some') {
                return 'mixed';
            }

            return state === 'all' ? 'true' : 'false';
        },

        // The default of a select closes the menu, so it is prevented.
        toggle(label: ContentSystemLayoutLabel, event?: Event): void {
            event?.preventDefault();

            if (this.layoutIds.length === 0) {
                return;
            }

            const action = getLabelSelectionState(label, this.items) === 'all' ? 'unassign' : 'assign';

            this.$emit(action, label.id, [...this.layoutIds]);
        },

        create(event?: Event): void {
            event?.preventDefault();

            if (!this.canCreate) {
                return;
            }

            this.$emit('create', { name: this.trimmedTerm, color: this.nextColor }, [...this.layoutIds]);
            this.term = '';
        },

        // The keys of the search stay with it, so the type-ahead of the menu does not take the focus away.
        // The menu gets only the keys that close it or move through its items. It would take a typed character as a
        // jump to an item, and Enter and Space as the choice of the item with the focus.
        onSearchKeydown(event: KeyboardEvent): void {
            if (MENU_KEYS.includes(event.key)) {
                return;
            }

            event.stopPropagation();

            if (event.key !== 'Enter') {
                return;
            }

            event.preventDefault();

            if (this.exactLabel) {
                this.toggle(this.exactLabel);
                this.term = '';

                return;
            }

            this.create();
        },

        // A character that the merchant types while a menu item has the focus goes to the search.
        onMenuKeydown(event: KeyboardEvent): void {
            const input = (event.currentTarget as HTMLElement | null)?.querySelector('input');
            const isCharacter = event.key.length === 1 && event.key !== ' ';

            if (!input || event.target === input || !isCharacter || event.metaKey || event.ctrlKey || event.altKey) {
                return;
            }

            event.stopPropagation();
            input.focus();
        },
    },
});
