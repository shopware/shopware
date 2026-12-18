import template from './sw-experience-studio-overview-filter-menu.html.twig';
import './sw-experience-studio-overview-filter-menu.scss';

interface FilterGroup {
    key: string;
    label: string;
    icon: string;
    options: { value: string; label: string; active: boolean }[];
}

interface FilterFlag {
    key: string;
    label: string;
    icon: string;
    active: boolean;
}

/**
 * The Filter menu of the Overview: one submenu for each filter with values, then the filters that are only on or
 * off. An item ticks and unticks and keeps the menu open, so the merchant can select more than one value.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        groups: {
            type: Array as PropType<FilterGroup[]>,
            required: true,
        },
        flags: {
            type: Array as PropType<FilterFlag[]>,
            required: true,
        },
    },

    emits: [
        'toggle-value',
        'toggle-flag',
    ],
});
