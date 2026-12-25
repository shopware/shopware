import ProductSliderPlugin from 'src/plugin/slider/product-slider.plugin';
import NativeEventEmitter from 'src/helper/emitter.helper';

/**
 * @jest-environment jsdom
 */
describe('ProductSliderPlugin tests', () => {
    function createSlider(width, { withCmsWrapper = true } = {}) {
        const slider = `
            <div class="base-slider product-slider js-slider-initialized" data-product-slider="true" data-product-slider-options="">
                <div class="product-slider-container" data-product-slider-container="true"></div>
            </div>
        `;

        // 'js-slider-initialized' skips the real tiny-slider boot
        document.body.innerHTML = withCmsWrapper
            ? `<div class="cms-element-product-slider has-vertical-alignment"><div class="cms-element-alignment">${slider}</div></div>`
            : slider;

        const element = document.querySelector('.base-slider');

        // jsdom has no layout engine, fake the resolved width on the element used as width source
        element.style.padding = '0px';
        const widthSource = document.querySelector('.cms-element-product-slider') ?? element;
        jest.spyOn(widthSource, 'clientWidth', 'get').mockReturnValue(width);

        return new ProductSliderPlugin(element);
    }

    beforeEach(() => {
        window.breakpoints = {
            lg: 992,
            md: 768,
            sm: 576,
            xl: 1200,
            xxl: 1400,
            xs: 0,
        };

        window.PluginManager = {
            getPluginInstancesFromElement: () => new Map(),
            getPlugin: () => ({ get: () => [] }),
            initializePlugins: jest.fn(),
        };

        document.$emitter = new NativeEventEmitter();
    });

    test('plugin can be instantiated', () => {
        const plugin = createSlider(1360);

        expect(typeof plugin).toBe('object');
    });

    test('_addItemLimit derives the item count from the container width', () => {
        const plugin = createSlider(1360);

        plugin._sliderSettings = { gutter: 30 };
        plugin.options.productboxMinWidth = '300px';

        plugin._addItemLimit();

        // floor(1360 / (300 + 30)) = 4
        expect(plugin._sliderSettings.items).toBe(4);
    });

    test('_addItemLimit never resolves to less than one item', () => {
        const plugin = createSlider(100);

        plugin._sliderSettings = { gutter: 30 };
        plugin.options.productboxMinWidth = '300px';

        plugin._addItemLimit();

        expect(plugin._sliderSettings.items).toBe(1);
    });

    test('_getInnerWidth measures the surrounding cms element, not the content-sized slider', () => {
        const plugin = createSlider(1360);

        // the slider element itself would report a different (content-based) width
        jest.spyOn(plugin.el, 'clientWidth', 'get').mockReturnValue(300);

        expect(plugin._getInnerWidth()).toBe(1360);
    });

    test('_getInnerWidth falls back to the slider element when no cms wrapper exists', () => {
        const plugin = createSlider(800, { withCmsWrapper: false });

        expect(plugin._getInnerWidth()).toBe(800);
    });

    describe('outside arrow overhang', () => {
        let resizeCallback;
        let observe;

        function rect(left, right) {
            return { left, right, width: right - left, top: 0, bottom: 100, height: 100 };
        }

        /**
         * Builds `column > cms element > slider` with a 400px wide viewport.
         * The slider sits in the column's content box, 20px from each column edge.
         */
        function createOutsideSlider({ sliderCls = 'has-nav-outside', columnPadding = '20px', cmsElementOverflow = 'visible', sliderRect = rect(20, 380) } = {}) {
            document.body.innerHTML = `
                <div class="col">
                    <div class="cms-element-product-slider">
                        <div class="base-slider product-slider has-nav ${sliderCls} js-slider-initialized" data-product-slider="true">
                            <div class="product-slider-container" data-product-slider-container="true"></div>
                        </div>
                    </div>
                </div>
            `;

            const column = document.querySelector('.col');
            const cmsElement = document.querySelector('.cms-element-product-slider');
            const element = document.querySelector('.base-slider');

            column.style.padding = `0 ${columnPadding}`;
            cmsElement.style.overflowX = cmsElementOverflow;
            element.style.setProperty('--product-slider-nav-overhang', '15px');

            jest.spyOn(column, 'getBoundingClientRect').mockReturnValue(rect(0, 400));
            jest.spyOn(cmsElement, 'getBoundingClientRect').mockReturnValue(sliderRect);
            jest.spyOn(element, 'getBoundingClientRect').mockReturnValue(sliderRect);
            jest.spyOn(document.documentElement, 'clientWidth', 'get').mockReturnValue(400);

            return new ProductSliderPlugin(element);
        }

        beforeEach(() => {
            resizeCallback = null;
            observe = jest.fn();

            window.ResizeObserver = jest.fn((callback) => {
                resizeCallback = callback;

                return { observe };
            });
            window.CSS = { supports: jest.fn(() => true) };
        });

        afterEach(() => {
            delete window.ResizeObserver;
            delete window.CSS;
            jest.restoreAllMocks();
        });

        test('lets the arrows overhang when the column padding leaves enough room', () => {
            const plugin = createOutsideSlider();

            expect(observe).toHaveBeenCalledWith(plugin.el);

            resizeCallback();

            expect(plugin.el.classList.contains('has-nav-overhang')).toBe(true);
        });

        test('keeps the arrows inside when the column padding is smaller than the overhang', () => {
            const plugin = createOutsideSlider({ columnPadding: '10px' });

            resizeCallback();

            expect(plugin.el.classList.contains('has-nav-overhang')).toBe(false);
        });

        test('keeps the arrows inside when a clipping ancestor leaves no room', () => {
            const plugin = createOutsideSlider({ cmsElementOverflow: 'hidden' });

            resizeCallback();

            expect(plugin.el.classList.contains('has-nav-overhang')).toBe(false);
        });

        test('removes the overhang again when the room shrinks', () => {
            const plugin = createOutsideSlider();

            resizeCallback();
            expect(plugin.el.classList.contains('has-nav-overhang')).toBe(true);

            jest.spyOn(document.documentElement, 'clientWidth', 'get').mockReturnValue(390);
            resizeCallback();

            expect(plugin.el.classList.contains('has-nav-overhang')).toBe(false);
        });

        test('keeps the arrows inside while the slider is hidden', () => {
            const plugin = createOutsideSlider({ sliderRect: rect(0, 0) });

            resizeCallback();

            expect(plugin.el.classList.contains('has-nav-overhang')).toBe(false);
        });

        test.each([
            ['inside arrows', 'has-nav-inside'],
            ['a bordered slider', 'has-nav-outside has-border'],
        ])('does not observe %s', (name, sliderCls) => {
            createOutsideSlider({ sliderCls });

            expect(window.ResizeObserver).not.toHaveBeenCalled();
        });

        test('does not observe without overflow clip support', () => {
            window.CSS.supports.mockReturnValue(false);

            createOutsideSlider();

            expect(window.CSS.supports).toHaveBeenCalledWith('overflow-x', 'clip');
            expect(window.ResizeObserver).not.toHaveBeenCalled();
        });
    });
});
