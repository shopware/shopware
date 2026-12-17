import template from './sw-experience-studio-overview-filter-pills.html.twig';
import './sw-experience-studio-overview-filter-pills.scss';

/**
 * One value of a filter as the pills show it.
 *
 * @private
 * @sw-package discovery
 */
export interface LayoutOverviewFilterPill {
    key: string;
    label: string;
}

/**
 * The filters that are set, each value as one pill with a button that removes it, so the merchant sees the filters
 * without opening the Filter menu and removes each value separately.
 *
 * Each pill is a badge of Meteor with a remove button of its own, because the badge has no remove action.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        pills: {
            type: Array as PropType<LayoutOverviewFilterPill[]>,
            required: true,
        },
    },

    emits: {
        remove: (key: string) => typeof key === 'string',
    },
});
