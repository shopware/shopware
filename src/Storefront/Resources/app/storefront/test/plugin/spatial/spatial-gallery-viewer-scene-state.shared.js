/**
 * @package innovation
 *
 * How a gallery viewer shows a scene state.
 * The gallery slider viewer and the zoom gallery slider viewer behave the same,
 * so both specs call this with their plugin class.
 */
export default function describeGalleryViewerSceneState(ViewerPlugin) {
    describe(`${ViewerPlugin.name} scene state`, () => {
        const sceneStateUrl = 'https://state.example.com/shop/scene.json';
        const sceneState = { name: 'Living room', objects: [] };
        let canvas;
        let slide;

        function createPlugin(options) {
            const initSpy = jest.spyOn(ViewerPlugin.prototype, 'init').mockResolvedValue(undefined);
            const plugin = new ViewerPlugin(canvas, options);
            initSpy.mockRestore();

            return plugin;
        }

        beforeEach(() => {
            document.body.innerHTML = `
                <div class="gallery-slider-item" id="slide">
                    <div class="gallery-slider-spatial-canvas-wrapper">
                        <canvas id="canvasEl"></canvas>
                    </div>
                </div>
            `;
            canvas = document.getElementById('canvasEl');
            slide = document.getElementById('slide');

            window.DIVEQuickViewPlugin = {
                QuickView: jest.fn().mockResolvedValue({ model: null, startAsync: jest.fn(), stop: jest.fn() }),
            };
            global.fetch = jest.fn().mockResolvedValue({ ok: true, json: () => Promise.resolve(sceneState) });
        });

        afterEach(() => {
            delete global.fetch;
        });

        test('shows the scene behind the state url', async () => {
            const plugin = createPlugin({ sceneStateUrl, sliderPosition: 0 });

            await plugin.init();

            expect(window.DIVEQuickViewPlugin.QuickView).toHaveBeenCalledWith(sceneState, { autoStart: false, canvas });
        });

        test('shows an empty canvas when the scene state cannot be loaded', async () => {
            global.fetch = jest.fn().mockRejectedValue(new TypeError('Failed to fetch'));
            const plugin = createPlugin({ sceneStateUrl, sliderPosition: 0 });

            await plugin.init();

            expect(plugin.dive).toBeUndefined();
            expect(plugin.ready).toBe(true);
            expect(slide.classList.contains('gallery-slider-canvas-disabled')).toBe(false);
        });

        test('disables the slide when the viewer cannot show the scene state', async () => {
            window.DIVEQuickViewPlugin.QuickView.mockRejectedValue(new Error('Invalid scene state'));
            const plugin = createPlugin({ sceneStateUrl, sliderPosition: 0 });

            await plugin.init();

            expect(slide.classList.contains('gallery-slider-canvas-disabled')).toBe(true);
        });
    });
}
