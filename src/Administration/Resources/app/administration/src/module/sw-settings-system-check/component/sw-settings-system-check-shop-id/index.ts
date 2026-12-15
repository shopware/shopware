import template from './sw-settings-system-check-shop-id.html.twig';
import type { FingerprintComparisonResult } from 'src/core/service/api/shop-id-change.service';
import { checkViewProps, useCheckView } from '../../use-check-view';

/**
 * The shop identity check, like `bin/console app:shop-id:check`: the changed fingerprints, the apps on hold, and the
 * shop ID change dialog to resolve it.
 *
 * @sw-package framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['shopIdChangeService', 'acl'],

    props: checkViewProps,

    setup: (props) => useCheckView(props),

    data(): { shopIdCheck: unknown; isOpening: boolean } {
        return {
            shopIdCheck: null,
            isOpening: false,
        };
    },

    computed: {
        fingerprints(): FingerprintComparisonResult | null {
            return (this.extra.fingerprints ?? null) as FingerprintComparisonResult | null;
        },

        appsOnHold(): string[] {
            return (this.extra.appsOnHold ?? []) as string[];
        },

        summary(): string | null {
            const changed = Object.values(this.fingerprints?.mismatchingFingerprints ?? {})[0];
            if (!changed) {
                return null;
            }

            const key = `sw-settings-system-check.shop-id.changed.${changed.identifier}`;
            const values = { stored: changed.storedStamp ?? '-', current: changed.expectedStamp };

            return this.$te(key) ? this.$t(key, values) : this.$t('sw-settings-system-check.shop-id.changed.other');
        },

        impact(): string {
            return this.$t('sw-settings-system-check.shop-id.apps-on-hold', { apps: this.appsOnHold.join(', ') });
        },
    },

    methods: {
        async openResolveDialog(): Promise<void> {
            this.isOpening = true;

            try {
                this.shopIdCheck = await this.shopIdChangeService.checkShopId();
            } finally {
                this.isOpening = false;
            }
        },
    },
});
