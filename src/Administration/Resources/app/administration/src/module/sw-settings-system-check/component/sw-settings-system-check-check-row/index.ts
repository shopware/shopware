import { MtCollapsible, MtCollapsibleContent, MtCollapsibleTrigger } from '@shopware-ag/meteor-component-library';
import template from './sw-settings-system-check-check-row.html.twig';
import './sw-settings-system-check-check-row.scss';
import { isOutdated, STATUS_COLORS, STATUS_LABELS, type SystemCheck } from '../../types';

const DEFAULT_COMPONENT = 'sw-settings-system-check-check-default';

/**
 * One check as a collapsible row: status, name and message are always visible, the check's result view shows
 * when the row is open.
 *
 * @sw-package framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    // not registered globally, so imported like the admin menu does
    components: {
        MtCollapsible,
        MtCollapsibleContent,
        MtCollapsibleTrigger,
    },

    props: {
        check: {
            type: Object as PropType<SystemCheck>,
            required: true,
        },

        isRunning: {
            type: Boolean,
            required: false,
            default: false,
        },

        // the page keeps one check open at a time
        isOpen: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    inject: ['systemCheckRegistry'],

    emits: ['run', 'toggle'],

    computed: {
        label(): string {
            const key = `sw-settings-system-check.check.${this.check.name}`;

            return this.$te(key) ? this.$t(key) : this.check.name;
        },

        categoryName(): string {
            return this.$t(`sw-settings-system-check.category.${this.check.category}.name`);
        },

        categoryDescription(): string {
            return this.$t(`sw-settings-system-check.category.${this.check.category}.description`);
        },

        tags(): string {
            return this.check.tags.join(', ');
        },

        checkedAt(): string | null {
            return this.check.result
                ? Shopware.Utils.format.date(this.check.result.checkedAt, { month: 'short', year: undefined })
                : null;
        },

        checkedAtLabel(): string {
            const key = isOutdated(this.check)
                ? 'sw-settings-system-check.check-row.checked-at-outdated'
                : 'sw-settings-system-check.check-row.checked-at';

            return this.$t(key, { date: this.checkedAt });
        },

        // a short admin-side message for checks that only return a technical one
        message(): string {
            if (!this.check.result) {
                return '';
            }

            const key = `sw-settings-system-check.message.${this.check.name}.${this.check.result.status}`;

            return this.$te(key) ? this.$t(key) : this.check.result.message;
        },

        statusLabel(): string {
            if (this.isRunning) {
                return 'sw-settings-system-check.status.RUNNING';
            }

            return this.check.result ? STATUS_LABELS[this.check.result.status] : 'sw-settings-system-check.status.NOT_RUN';
        },

        statusColor(): string {
            return this.check.result ? STATUS_COLORS[this.check.result.status] : 'neutral';
        },

        hasDetails(): boolean {
            return Object.keys(this.check.result?.extra ?? {}).length > 0;
        },

        // a check that never ran explains what to do; one that ran shows its details, if it has any
        hasPanel(): boolean {
            return !this.check.result || this.hasDetails;
        },

        // the check's own component when one is registered, else the default view
        resultComponent(): string {
            return this.systemCheckRegistry.get(this.check.name).component ?? DEFAULT_COMPONENT;
        },
    },
});
