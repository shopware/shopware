import type { PropType } from 'vue';
import type { TestSession } from '../../service/test-session.api.service';
import template from './sw-sales-channel-detail-test-mode.html.twig';
import './sw-sales-channel-detail-test-mode.scss';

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
        testSession: TestSession | null;
    } {
        return {
            showTestModeModal: false,
            // Kept for the next opening of the modal, which reuses it until it expires
            testSession: null,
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
