import template from './sw-settings-system-check-check-default.html.twig';
import { checkViewProps, useCheckView } from '../../use-check-view';
import type { SystemCheckValue } from '../sw-settings-system-check-values';

/**
 * The view of a check without its own view: its details as values labeled with their key.
 *
 * @sw-package framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: checkViewProps,

    setup: (props) => useCheckView(props),

    computed: {
        values(): SystemCheckValue[] {
            return Object.entries(this.extra)
                .filter(([, value]) => value !== null && value !== '')
                .map(([key, value]) => ({ key, label: key, value: this.format(value) }));
        },
    },

    methods: {
        format(value: unknown): string {
            if (Array.isArray(value) && value.every((item) => typeof item !== 'object')) {
                return value.join(', ');
            }

            return typeof value === 'string' ? value : JSON.stringify(value);
        },
    },
});
