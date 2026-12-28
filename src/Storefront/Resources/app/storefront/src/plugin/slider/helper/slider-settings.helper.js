import deepmerge from 'deepmerge';

export default class SliderSettingsHelper {

    /**
     * Resolves the slider settings for the current viewport and motion preference.
     *
     * @param {Object} options
     * @param {String} viewport
     */
    static getViewportSettings(options, viewport) {
        const baseSettings = Object.assign({}, options);
        const responsiveSettings = options.responsive;
        delete baseSettings.responsive;

        const viewportWidth = window.breakpoints[viewport.toLowerCase()];
        const selectedViewportSettings = responsiveSettings[viewportWidth];
        const settings = selectedViewportSettings ? deepmerge(baseSettings, selectedViewportSettings) : baseSettings;

        if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
            // Autoplay sliders mute the live region only to avoid announcing the rotation.
            // Others keep their value, e.g. the gallery thumbnails leave announcements to the main slider.
            if (settings.autoplay) {
                settings.ariaLive = true;
            }

            settings.speed = 0;
            settings.autoplay = false;
        }

        return settings;
    }

    /**
     * Converts the responsive slider options keys from a viewport string into a viewport px value
     *
     * @param {Object} options
     */
    static prepareBreakpointPxValues(options) {
        Object.entries(options.responsive).forEach(([viewport, viewportOptions]) => {
            const viewportWidth = window.breakpoints[viewport.toLowerCase()];
            options.responsive[viewportWidth] = viewportOptions;
            delete options.responsive[viewport];
        });

        return options;
    }
}
