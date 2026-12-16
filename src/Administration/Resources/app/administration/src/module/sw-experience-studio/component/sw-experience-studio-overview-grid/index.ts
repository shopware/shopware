import { ref } from 'vue';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-grid.html.twig';
import './sw-experience-studio-overview-grid.scss';
import useLayoutOverviewItemNavigation from '../../composables/use-layout-overview-item-navigation';

type Item = ContentSystemLayoutOverviewItem;

/**
 * The items of the Overview as cards in a grid. A click selects an item, a double click opens it in the editor, and the
 * keyboard moves through the items, see `useLayoutOverviewItemNavigation`.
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
    },

    emits: {
        /** An item was selected; with `focusDetails`, the keyboard selected it and the focus goes to its details. */
        select: (item: Item, focusDetails: boolean) => typeof item === 'object' && typeof focusDetails === 'boolean',
        open: (item: Item) => typeof item === 'object',
        'close-details': () => true,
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
        };
    },
});
