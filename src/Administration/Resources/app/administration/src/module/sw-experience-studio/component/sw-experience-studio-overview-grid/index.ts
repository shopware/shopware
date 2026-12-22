import { ref } from 'vue';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-grid.html.twig';
import './sw-experience-studio-overview-grid.scss';
import useLayoutOverviewItemCheck from '../../composables/use-layout-overview-item-check';
import useLayoutOverviewItemNavigation from '../../composables/use-layout-overview-item-navigation';

type Item = ContentSystemLayoutOverviewItem;

/**
 * The items of the Overview as cards in a grid. A click selects an item, a double click opens it in the editor, and the
 * keyboard moves through the items, see `useLayoutOverviewItemNavigation`.
 *
 * The grid has the same selection and actions as the table. With `allowCheck`, each card has a checkbox for the
 * actions on more than one item, see `useLayoutOverviewItemCheck`. While items are checked, a line over the cards has
 * the checkbox for all items of the page and the slot `bulk-actions`. With `hasActions`, each card has the slot
 * `item-actions` next to its name.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        items: {
            type: Array as PropType<Item[]>,
            required: true,
        },
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: false,
            default: () => [],
        },
        /** The selected item, whose details are open. */
        selectedId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** The checked items, also the ones of other pages. */
        checkedIds: {
            type: Array as PropType<string[]>,
            required: false,
            default: () => [],
        },
        allowCheck: {
            type: Boolean,
            required: false,
            default: false,
        },
        hasActions: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: {
        /** An item was selected; with `focusDetails`, the keyboard selected it and the focus goes to its details. */
        select: (item: Item, focusDetails: boolean) => typeof item === 'object' && typeof focusDetails === 'boolean',
        open: (item: Item) => typeof item === 'object',
        'close-details': () => true,
        check: (item: Item, checked: boolean) => typeof item === 'object' && typeof checked === 'boolean',
        /** All items of the page get checked, or unchecked when all of them are checked. */
        'check-page': (checked: boolean) => typeof checked === 'boolean',
    },

    setup(props, { emit }) {
        const root = ref<HTMLElement | null>(null);

        return {
            root,
            ...useLayoutOverviewItemNavigation({
                items: () => props.items,
                hasSelection: () => props.selectedId !== null,
                root,
                onSelect: (item, focusDetails) => emit('select', item, focusDetails),
                onOpen: (item) => emit('open', item),
                onCloseDetails: () => emit('close-details'),
            }),
            ...useLayoutOverviewItemCheck({
                items: () => props.items,
                checkedIds: () => props.checkedIds,
                allowCheck: () => props.allowCheck,
                root,
                onCheck: (item, checked) => emit('check', item, checked),
                onCheckPage: (checked) => emit('check-page', checked),
            }),
        };
    },
});
