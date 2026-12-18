import type { ContentSystemLayoutOverviewStatus } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-item-status.html.twig';
import './sw-experience-studio-overview-item-status.scss';
import { getStatusLabel, getStatusVariant } from '../../util/layout-overview-item.util';

/**
 * The status of an item of the Overview: a dot in its colour and its name.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        status: {
            type: String as PropType<ContentSystemLayoutOverviewStatus>,
            required: true,
        },
    },

    computed: {
        label(): string {
            return getStatusLabel((key) => this.$t(key), this.status);
        },

        variant(): 'positive' | 'attention' {
            return getStatusVariant(this.status);
        },
    },
});
