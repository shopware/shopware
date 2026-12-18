import Feature from 'src/helper/feature.helper';

export default class AnalyticsEvent
{
    // Each extension bundle has its own AnalyticsEvent prototype. Subclasses inherit their bundle's reference.
    static _defaultSupports = AnalyticsEvent.prototype.supports;

    active = true;

    /* eslint-disable no-unused-vars */
    /**
     * @param {Object} context
     * @param {string} context.activeRoute
     * @returns {boolean}
     */
    supportsContext({ activeRoute }) {
        console.warn('[Google Analytics Plugin] Method \'supportsContext\' was not overridden by `' + this.constructor.name + '`. Default return set to false.');
        return false;
    }

    /**
     * Subclasses of Core events may still call `super.supports(controllerName, actionName, activeRoute)`,
     * so the legacy method answers with `supportsContext` of the event.
     * GoogleAnalyticsPlugin also warns about overrides that never call this method.
     *
     * @deprecated tag:v6.9.0 - Will be removed, override `supportsContext({ activeRoute })` instead.
     * @param {string} controllerName
     * @param {string} actionName
     * @param {string} activeRoute
     * @returns {boolean}
     */
    // eslint-disable-next-line sw-core-rules/require-deprecation-guard -- the removal flag v6.9.0.0 is not registered yet
    supports(controllerName, actionName, activeRoute) {
        Feature.triggerDeprecationOrThrow(
            'v6.9.0.0',
            'AnalyticsEvent.supports(controllerName, actionName, activeRoute) is deprecated. Use supportsContext({ activeRoute }) instead.',
        );

        return this.supportsContext({ activeRoute });
    }
    /* eslint-enable no-unused-vars */

    execute() {
        console.warn('[Google Analytics Plugin] Method \'execute\' was not overridden by `' + this.constructor.name + '`.');
    }

    /**
     * Ecommerce parameters are normalized here, so every event and every extension event sends
     * the format GA4 documents without repeating the conversion at each call site.
     * Most values are read from `data-*` attributes and arrive as strings, while GA4 expects
     * numbers for amounts and quantities. Empty optional values are dropped instead of being
     * sent as empty properties, and amounts summed up in the browser lose their floating point noise.
     *
     * @param {string} name
     * @param {Object} parameters
     * @param {Object} options
     * @param {boolean} options.ecommerce
     */
    pushEvent(name, parameters, { ecommerce = true } = {}) {
        const eventParameters = ecommerce ? this._normalizeEcommerceParameters(parameters) : parameters;

        if (!window.gtagIsTagManager) {
            gtag('event', name, eventParameters);
            return;
        }

        if (ecommerce) {
            window.dataLayer.push({ ecommerce: null });
            window.dataLayer.push({
                event: name,
                ecommerce: eventParameters,
            });
            return;
        }

        window.dataLayer.push({
            event: name,
            ...parameters,
        });
    }

    /**
     * @param {Object} parameters
     * @returns {Object}
     * @private
     */
    _normalizeEcommerceParameters(parameters) {
        return Object.fromEntries(
            Object.entries(parameters)
                .filter(([, value]) => value !== undefined && value !== null && value !== '')
                .map(([key, value]) => {
                    if (key === 'items') {
                        return [key, value.map(item => this._normalizeItem(item))];
                    }

                    if (['value', 'tax', 'shipping'].includes(key)) {
                        return [key, this._normalizeAmount(value)];
                    }

                    return [key, value];
                }),
        );
    }

    /**
     * @param {Object} item
     * @returns {Object}
     * @private
     */
    _normalizeItem(item) {
        return Object.fromEntries(
            Object.entries(item)
                .filter(([, value]) => value !== undefined && value !== null && value !== '')
                .map(([key, value]) => {
                    if (['price', 'discount'].includes(key)) {
                        return [key, this._normalizeAmount(value)];
                    }

                    if (['quantity', 'index'].includes(key)) {
                        return [key, this._normalizeNumber(value)];
                    }

                    return [key, value];
                }),
        );
    }

    /**
     * @param {number|string} value
     * @returns {number|string}
     * @private
     */
    _normalizeNumber(value) {
        const number = Number(value);
        return Number.isNaN(number) ? value : number;
    }

    /**
     * Amounts summed up in the browser carry floating point noise, such as `961.3899999999999`.
     * Twelve significant digits drop the noise and keep every decimal a currency rounds to,
     * such as the three decimals of KWD.
     *
     * @param {number|string} value
     * @returns {number|string}
     * @private
     */
    _normalizeAmount(value) {
        const number = this._normalizeNumber(value);
        return typeof number === 'number' ? Number(number.toPrecision(12)) : number;
    }

    disable() {
        this.active = false;
    }

    enable() {
        this.active = true;
    }
}
