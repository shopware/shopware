import type { PropType } from 'vue';
import template from './sw-sales-channel-detail-test-mode.html.twig';

/**
 * Opens the Storefront of a sales channel in a test session, whose orders are test orders.
 *
 * @sw-package checkout
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['acl'],

    props: {
        salesChannel: {
            type: Object as PropType<Entity<'sales_channel'>>,
            required: true,
        },
    },

    data(): {
        showTestModeModal: boolean;
    } {
        return {
            showTestModeModal: false,
        };
    },

    computed: {
        canOpenTestMode(): boolean {
            return this.acl.can('orders.create_test_orders');
        },
    },

    methods: {
        onOpenTestModeModal(): void {
            this.showTestModeModal = true;
        },

        onCloseTestModeModal(): void {
            this.showTestModeModal = false;
        },
    },
});
