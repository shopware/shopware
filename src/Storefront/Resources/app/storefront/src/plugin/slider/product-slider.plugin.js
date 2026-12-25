import deepmerge from 'deepmerge';
import BaseSliderPlugin from  'src/plugin/slider/base-slider.plugin';

export default class ProductSliderPlugin extends BaseSliderPlugin {

    /**
     * default slider options
     *
     * @type {*}
     */
    static options = deepmerge(BaseSliderPlugin.options, {
        containerSelector: '[data-product-slider-container=true]',
        controlsSelector: '[data-product-slider-controls=true]',
        productboxMinWidth: '300px',
        navOutsideCls: 'has-nav-outside',
        navOverhangCls: 'has-nav-overhang',
    });

    init() {
        super.init();

        this._registerNavOverhangObserver();
    }

    /**
     * Outside arrows may reach beyond the slider (see `--product-slider-nav-overhang`),
     * but only where the surrounding layout leaves that much free room. The room depends on
     * the CMS section and block settings, so it is measured whenever the slider resizes.
     * The overhang styles need `overflow: clip` to keep the neighbouring slides hidden.
     *
     * @private
     */
    _registerNavOverhangObserver() {
        if (
            typeof ResizeObserver === 'undefined' ||
            !window.CSS?.supports('overflow-x', 'clip') ||
            !this.el.classList.contains(this.options.navOutsideCls) ||
            this.el.classList.contains('has-border')
        ) {
            return;
        }

        this._navOverhangObserver = new ResizeObserver(() => this._updateNavOverhang());
        this._navOverhangObserver.observe(this.el);
    }

    /**
     * @private
     */
    _updateNavOverhang() {
        const overhang = parseFloat(getComputedStyle(this.el).getPropertyValue('--product-slider-nav-overhang'));
        const rect = this.el.getBoundingClientRect();

        const fits = overhang > 0
            && rect.width > 0
            && this._getNavRoom(rect, 'left') >= overhang
            && this._getNavRoom(rect, 'right') >= overhang;

        this.el.classList.toggle(this.options.navOverhangCls, fits);
    }

    /**
     * Returns the free room beside the slider on one side.
     * Only the padding of the nearest ancestor that reaches beyond the slider counts as free,
     * because anything farther out may hold other content. Clipping ancestors and the viewport limit it further.
     *
     * @param {DOMRect} rect
     * @param {'left'|'right'} side
     * @returns {number}
     * @private
     */
    _getNavRoom(rect, side) {
        const isLeft = side === 'left';
        let room = isLeft ? rect.left : document.documentElement.clientWidth - rect.right;
        let hasOwner = false;

        for (let ancestor = this.el.parentElement; ancestor && ancestor !== document.body; ancestor = ancestor.parentElement) {
            const ancestorRect = ancestor.getBoundingClientRect();
            const style = getComputedStyle(ancestor);
            const distance = isLeft ? rect.left - ancestorRect.left : ancestorRect.right - rect.right;

            if (!hasOwner && distance > 0.5) {
                hasOwner = true;
                room = Math.min(room, parseFloat(isLeft ? style.paddingLeft : style.paddingRight) || 0);
            }

            if (style.overflowX !== 'visible') {
                room = Math.min(room, distance);
            }
        }

        return hasOwner ? room : 0;
    }

    /**
     * returns the slider settings for the current viewport
     *
     * @param viewport
     * @private
     */
    _getSettings(viewport) {
        super._getSettings(viewport);

        this._addItemLimit();
    }

    /**
     * extends the slider settings with the slider item limit depending on the product-box and the container width
     *
     * @private
     */
    _addItemLimit() {
        const containerWidth = this._getInnerWidth();
        const gutter = this._sliderSettings.gutter;
        const itemWidth = parseInt(this.options.productboxMinWidth.replace('px', ''), 0);

        const itemLimit = Math.floor(containerWidth / (itemWidth + gutter));

        this._sliderSettings.items = Math.max(1, itemLimit);
    }

    /**
     * returns the inner width of the container without padding
     *
     * @returns {number}
     * @private
     */
    _getInnerWidth() {
        const computedStyle = getComputedStyle(this.el);

        if (!computedStyle) return;

        /**
         * The slider element sits in a content-sized flex item, so its width depends on the
         * product-box content (e.g. the minimal layout without a description) and is not settled
         * during initialization. Measure the surrounding full-width CMS element instead.
         */
        const widthSource = this.el.closest('.cms-element-product-slider') ?? this.el;

        // width with padding
        let width = widthSource.clientWidth;

        width -= parseFloat(computedStyle.paddingLeft) + parseFloat(computedStyle.paddingRight);

        return width;
    }
}
