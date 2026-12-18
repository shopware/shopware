/**
 * @sw-package after-sales
 */

import template from './sw-order-detail-documents.html.twig';

const { Store } = Shopware;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    emits: ['save-and-reload', 'update-loading'],

    inject: {
        swOrderDetailOnSaveAndReload: {
            from: 'swOrderDetailOnSaveAndReload',
            default: null,
        },
        swOrderDetailOnLoadingChange: {
            from: 'swOrderDetailOnLoadingChange',
            default: null,
        },
    },

    computed: {
        isLoading: () => Store.get('swOrderDetail').isLoading,

        order: () => Store.get('swOrderDetail').order,

        versionContext: () => Store.get('swOrderDetail').versionContext,

        isEditing: () => Store.get('swOrderDetail').isEditing,

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        isV68Active() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail-documents.isV68Active is deprecated. Will be removed without replacement.',
            );

            return this.feature?.isActive('v6.8.0.0');
        },
    },

    methods: {
        saveAndReload() {
            if (this.swOrderDetailOnSaveAndReload) {
                this.swOrderDetailOnSaveAndReload();
            } else {
                this.$emit('save-and-reload');
            }
        },

        onUpdateLoading(loading) {
            // @deprecated tag:v6.8.0 - Will be removed, the order views keep their loading state in the `swOrderDetail` store
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                if (this.swOrderDetailOnLoadingChange) {
                    Shopware.Feature.silence('V6_8_0_0', () => {
                        this.swOrderDetailOnLoadingChange(loading);
                    });
                } else {
                    this.$emit('update-loading', loading);
                }

                return;
            }

            Store.get('swOrderDetail').setLoading(['order', loading]);
        },
    },
};
