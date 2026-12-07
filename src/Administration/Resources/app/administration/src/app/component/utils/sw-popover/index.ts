import template from './sw-popover.html.twig';

/**
 * @sw-package framework
 *
 * @private
 * @status ready
 * @description Wrapper component for sw-popover and mt-floating-ui. Autoswitches between the two components.
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    emits: ['close'],

    props: {
        isOpened: {
            type: Boolean,
            required: false,
            default: true,
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed, use "match-reference-width" instead.
         */
        resizeWidth: {
            type: Boolean,
            required: false,
            default: false,
            deprecated: { version: 'v6.8.0.0', comment: 'Use "match-reference-width" instead.' },
        },

        /**
         * @private
         */
        useFloatingUiOnLegacy: {
            type: Boolean,
            required: false,
            default: false,
        },

        /**
         * @private
         */
        detached: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    computed: {
        useMeteorComponent() {
            // Use new meteor component in major
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return true;
            }

            if (this.useFloatingUiOnLegacy && this.hasCompatibleLegacyConfig) {
                return true;
            }

            // @deprecated tag:v6.8.0 - Use "mt-floating-ui" instead.
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'The old usage of "sw-popover" is deprecated and will be removed in v6.8.0.0. Please use "mt-floating-ui" instead.',
                { _blame: 'author' },
            );

            return false;
        },

        /**
         * @private
         */
        hasCompatibleLegacyConfig() {
            const config = (this.$attrs.popoverConfigExtension ?? this.$attrs['popover-config-extension'] ?? {}) as Record<
                string,
                unknown
            >;
            const hasUnsupportedOptions = Object.keys(config).some((key) => key !== 'targetSelector');

            return !hasUnsupportedOptions && (!config.targetSelector || config.targetSelector === '.mt-modal');
        },

        /**
         * @private
         */
        floatingUiTeleportTarget() {
            const config = (this.$attrs.popoverConfigExtension ?? this.$attrs['popover-config-extension'] ?? {}) as Record<
                string,
                unknown
            >;

            return typeof config.targetSelector === 'string' ? config.targetSelector : 'body';
        },

        computedMatchReferenceWidth() {
            if ('matchReferenceWidth' in this.$attrs || 'match-reference-width' in this.$attrs) {
                return this.$attrs.matchReferenceWidth ?? this.$attrs['match-reference-width'];
            }

            // Fallback to deprecated prop
            return this.resizeWidth;
        },
    },

    methods: {
        getSlots() {
            return this.$slots;
        },

        /**
         * @private
         */
        onFloatingUiClose() {
            this.$emit('close');
        },
    },
});
