import template from './sw-settings-system-check-values.html.twig';
import './sw-settings-system-check-values.scss';

/**
 * @private
 */
export type SystemCheckValue = { key: string; label: string; value: string };

/**
 * Values as a grid of labels with their value underneath. A long value is cut off and shown in full on hover.
 *
 * @sw-package framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        items: {
            type: Array as PropType<SystemCheckValue[]>,
            required: true,
        },
    },
});
