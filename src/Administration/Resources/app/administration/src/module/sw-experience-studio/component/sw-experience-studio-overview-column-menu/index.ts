import template from './sw-experience-studio-overview-column-menu.html.twig';
import './sw-experience-studio-overview-column-menu.scss';
import type { LayoutOverviewColumn } from '../../util/layout-overview.util';
import { getColumnLabel, toggleColumn } from '../../util/layout-overview-column.util';

/**
 * The menu of the columns of the table: each offered column with a tick while the table shows it. An item ticks and
 * unticks and keeps the menu open, so the merchant can change more than one column. The name column is not in the
 * menu, because the table always shows it.
 *
 * The menu is a design of the Experience Studio that Meteor has no component for yet.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        /** The columns the menu offers. */
        columns: {
            type: Array as PropType<LayoutOverviewColumn[]>,
            required: true,
        },
        /** The selected columns, also the ones the menu does not offer at the moment. */
        modelValue: {
            type: Array as PropType<LayoutOverviewColumn[]>,
            required: true,
        },
    },

    emits: {
        'update:modelValue': (columns: LayoutOverviewColumn[]) => Array.isArray(columns),
    },

    computed: {
        options(): { key: LayoutOverviewColumn; label: string; active: boolean }[] {
            return this.columns.map((column) => ({
                key: column,
                label: getColumnLabel((key) => this.$t(key), column),
                active: this.modelValue.includes(column),
            }));
        },
    },

    methods: {
        /** Preventing the default of the menu item keeps the menu open. */
        toggle(column: LayoutOverviewColumn, event?: { preventDefault?: () => void }): void {
            event?.preventDefault?.();

            this.$emit('update:modelValue', toggleColumn(this.modelValue, column));
        },
    },
});
