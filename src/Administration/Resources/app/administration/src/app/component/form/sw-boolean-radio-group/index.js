import './sw-boolean-radio-group.scss';

/**
 * @sw-package framework
 *
 * @private
 *
 * @deprecated tag:v6.9.0 - Will be removed. Use `mt-radio-group-root` instead.
 *
 * @description radio input field for boolean and named entries.
 * @status ready
 * @example-type static
 * @component-example
 * <sw-boolean-radio-group
 *      label="Bool Radio group example"
 *      labelOptionTrue="Gross"
 *      labelOptionFalse="Net"
 *      :bordered="bordered">
 * </sw-boolean-radio-group>
 */
export default {
    template: `
<sw-silence-deprecations flag="V6_9_0_0">
    <sw-radio-field
        class="sw-boolean-radio-group"
        v-bind="$attrs"
        :options="options"
        v-model:value="castedValue"
        name="sw-field--castedValue"
        :bordered="bordered">
    </sw-radio-field>
</sw-silence-deprecations>
`,

    deprecated: { version: 'v6.9.0.0', comment: 'Use "mt-radio-group-root" instead.' },

    inheritAttrs: false,

    inject: ['feature'],

    emits: ['update:value'],

    props: {
        value: {
            type: Boolean,
            required: false,
            default: true,
        },

        labelOptionTrue: {
            type: String,
            required: true,
        },

        labelOptionFalse: {
            type: String,
            required: true,
        },

        bordered: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    computed: {
        options() {
            return [
                { value: 'true', name: this.labelOptionTrue },
                { value: 'false', name: this.labelOptionFalse },
            ];
        },

        castedValue: {
            get() {
                return this.value ? this.value.toString() : 'false';
            },

            set(val) {
                this.$emit('update:value', val === 'true');
            },
        },
    },
};
