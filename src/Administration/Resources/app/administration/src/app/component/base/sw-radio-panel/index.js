/**
 * @sw-package framework
 */

import template from './sw-radio-panel.html.twig';
import './sw-radio-panel.scss';

const utils = Shopware.Utils;

/**
 * @private
 *
 * @deprecated tag:v6.9.0 - Will be removed. Use `mt-radio-group-card-item` instead.
 *
 * @description Radio panel that can be used for radio input with bigger content.
 * It is possible to define custom content via slots.
 * @status ready
 * @example-type static
 * @component-example
 * <sw-radio-panel
 *     value="selectionValueIfSelected"
 *     title="Example title"
 *     description="Example description"
 *     icon="regular-exclamation-triangle"
 * ></sw-radio-panel>
 */
export default {
    template,

    deprecated: { version: 'v6.9.0.0', comment: 'Use "mt-radio-group-card-item" instead.' },

    inject: ['feature'],

    emits: ['update:modelValue'],

    props: {
        value: {
            type: String,
        },
        modelValue: {
            type: String,
        },
        title: {
            type: String,
            default: '',
        },
        description: {
            type: String,
            default: '',
        },
        icon: {
            type: String,
            default: '',
        },
        id: {
            type: String,
            default() {
                return `sw-radio-panel--${utils.createId()}`;
            },
        },
        name: {
            type: String,
            default: null,
        },
        required: {
            type: Boolean,
            default: false,
        },
        disabled: {
            type: Boolean,
            default: false,
        },
        truncate: {
            type: Boolean,
            default: false,
        },
    },

    computed: {
        checked() {
            return this.modelValue === this.value;
        },
    },

    methods: {
        toggle() {
            this.$emit('update:modelValue', this.value);
        },
    },
};
