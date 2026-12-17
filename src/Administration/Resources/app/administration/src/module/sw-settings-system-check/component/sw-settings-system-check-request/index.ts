import template from './sw-settings-system-check-request.html.twig';
import './sw-settings-system-check-request.scss';

/**
 * The result of one HTTP request a check made, on one line: response code, URL, response time, and the error
 * underneath when there is one. Several requests are a stack of these lines.
 *
 * @sw-package framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        url: {
            type: String,
            required: false,
            default: null,
        },

        // null when no response came back
        statusCode: {
            type: Number,
            required: false,
            default: null,
        },

        durationMs: {
            type: Number,
            required: false,
            default: null,
        },

        error: {
            type: String,
            required: false,
            default: null,
        },

        // the outcome when the check knows it but not the response code
        successful: {
            type: Boolean,
            required: false,
            default: null,
        },
    },

    computed: {
        // green below 400, red from 400; without a code the known outcome
        badgeVariant(): string {
            if (this.statusCode) {
                return this.statusCode >= 400 ? 'critical' : 'positive';
            }

            if (this.successful !== null) {
                return this.successful ? 'positive' : 'critical';
            }

            return 'neutral';
        },

        badgeText(): string {
            if (this.statusCode) {
                return String(this.statusCode);
            }

            if (this.successful !== null) {
                return this.$t(
                    this.successful ? 'sw-settings-system-check.request.ok' : 'sw-settings-system-check.request.failed',
                );
            }

            return this.$t('sw-settings-system-check.request.no-response');
        },
    },
});
