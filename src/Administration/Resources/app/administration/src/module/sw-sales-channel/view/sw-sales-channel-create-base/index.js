/**
 * @sw-package discovery
 */

import readDeprecatedComputed from '../../helper/read-deprecated-computed';
import template from './sw-sales-channel-create-base.html.twig';

const utils = Shopware.Utils;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    computed: {
        // A theme can only be assigned to a saved sales channel.
        activationNeedsTheme() {
            return !this.isProductExportChannel && !this.isHeadlessSalesChannel;
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.onGenerateKeys();
            if (this.isProductExportChannel) {
                this.onGenerateProductExportKey(false);
            }

            // @deprecated tag:v6.8.0 - Will be removed, Agentic Commerce moves to the SwagAgenticCommerce extension
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                if (readDeprecatedComputed(this, 'isAgenticCommerce')) {
                    Shopware.Feature.silence('V6_8_0_0', () => this.prefillAgenticCommerceDefaults());
                }
            }
        },

        /** @deprecated tag:v6.8.0 - Will be removed */
        prefillAgenticCommerceDefaults() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-sales-channel-create-base.prefillAgenticCommerceDefaults() is deprecated. Will be removed.',
            );

            this.productExport.fileName = `agentic-commerce-${utils.createId()}.jsonl`;
        },
    },
};
