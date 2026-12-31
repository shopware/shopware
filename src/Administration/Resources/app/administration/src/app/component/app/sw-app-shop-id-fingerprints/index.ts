/**
 * @sw-package framework
 */

import type { FingerprintComparisonResult } from 'src/core/service/api/shop-id-change.service';
import template from './sw-app-shop-id-fingerprints.html.twig';
import './sw-app-shop-id-fingerprints.scss';

/**
 * The fingerprints that changed since the shop ID was stored, each with its old and new value.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        fingerprints: {
            type: Object as PropType<FingerprintComparisonResult>,
            required: true,
        },
    },

    methods: {
        getHumanReadableFingerprintName(identifier: string) {
            const k = `sw-app.component.sw-app-shop-id-change-modal.fingerprints.${identifier}.label`;
            const t = this.$t(k);

            if (k === t) {
                return identifier;
            }

            return t;
        },

        getFingerprintDescription(identifier: string) {
            const k = `sw-app.component.sw-app-shop-id-change-modal.fingerprints.${identifier}.description`;
            const t = this.$t(k);

            if (k === t) {
                return null;
            }

            return t;
        },
    },
});
