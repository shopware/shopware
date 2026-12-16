import detailComponent from './index';

const { methods, computed } = detailComponent as unknown as {
    methods: Record<string, (...args: unknown[]) => unknown>;
    computed: Record<string, (...args: unknown[]) => unknown>;
};

function createEditor(frameOverrides: Record<string, unknown> = {}) {
    return {
        previewSalesChannelId: 'storefront',
        canvasFrames: [
            {
                id: 'frame-1',
                layout: { id: 'summer-sale', name: 'Summer Sale' },
                viewport: 'mobile',
                previewEntityId: 'summer-shoes',
                languageId: 'deutsch',
                ...frameOverrides,
            },
        ],
        $router: {
            resolve: jest.fn((location: { params: { layoutId: string }; query: Record<string, string> }) => ({
                href: `#/sw/experience/studio/preview/${location.params.layoutId}?${new URLSearchParams(location.query).toString()}`,
            })),
        },
    };
}

describe('Experience Studio opens a frame preview in a new tab', () => {
    let open: jest.SpyInstance;

    beforeEach(() => {
        open = jest.spyOn(window, 'open').mockImplementation(() => null);
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    it('opens the layout of the frame with its selections but without its width in a new browser tab @spec:ES-PREVIEW-TAB-026', () => {
        const editor = createEditor();

        methods.openPreviewInNewTab.call(editor, 'frame-1');

        expect(editor.$router.resolve).toHaveBeenCalledWith({
            name: 'sw.experience.studio.preview',
            params: { layoutId: 'summer-sale' },
            query: {
                entityId: 'summer-shoes',
                languageId: 'deutsch',
                salesChannelId: 'storefront',
            },
        });
        expect(open).toHaveBeenCalledTimes(1);
        expect(open).toHaveBeenCalledWith(
            '#/sw/experience/studio/preview/summer-sale?entityId=summer-shoes&languageId=deutsch&salesChannelId=storefront',
            '_blank',
            'noopener',
        );
    });

    /**
     * The tab is opened without a reference back to it, so the Experience Studio cannot change it later.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('leaves an open preview tab as it is when the frame switches to Desktop @spec:ES-PREVIEW-TAB-008', () => {
        const editor = Object.assign(createEditor(), {
            frames: [{ id: 'frame-1', viewport: 'mobile' }],
            activeFrameId: 'frame-1',
            currentViewport: 'mobile',
            activateFrame: jest.fn(),
        });
        methods.openPreviewInNewTab.call(editor, 'frame-1');

        methods.onFrameViewportChange.call(editor, 'frame-1', 'desktop');

        expect(editor.currentViewport).toBe('desktop');
        expect(open).toHaveBeenCalledTimes(1);
        expect(open.mock.calls[0]).toEqual([expect.not.stringContaining('viewport'), '_blank', 'noopener']);
        expect(editor.$router.resolve).toHaveBeenCalledTimes(1);
    });

    it('does nothing for a frame that is no longer open', () => {
        methods.openPreviewInNewTab.call(createEditor(), 'closed-frame');

        expect(open).not.toHaveBeenCalled();
    });
});

/**
 * The behaviour is agreed in specs/content/experience-studio/preview-tab.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('Experience Studio offers no preview tab for a layout that was never saved', () => {
    let open: jest.SpyInstance;

    beforeEach(() => {
        open = jest.spyOn(window, 'open').mockImplementation(() => null);
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @behavior */
    it('marks the frame of a layout as new until its first save @spec:ES-PREVIEW-TAB-028', () => {
        const winterSale = { id: 'winter-sale', layout: { id: 'winter-sale', name: 'Winter Sale' }, isNew: true };
        const editor = {
            frames: [
                {
                    id: 'frame-1',
                    layoutId: 'winter-sale',
                    viewport: 'desktop',
                    previewEntityId: null,
                    languageId: 'english',
                },
            ],
            openLayouts: [winterSale],
            activeFrameId: null,
            previewLanguageContext: null,
            previewFrameAriaLabel: () => 'Winter Sale',
        };

        expect(computed.canvasFrames.call(editor)).toEqual([expect.objectContaining({ id: 'frame-1', isNew: true })]);

        winterSale.isNew = false;

        expect(computed.canvasFrames.call(editor)).toEqual([expect.objectContaining({ id: 'frame-1', isNew: false })]);
    });

    /** @behavior */
    it('opens no preview tab from the frame of a layout that was never saved @spec:ES-PREVIEW-TAB-028', () => {
        methods.openPreviewInNewTab.call(createEditor({ isNew: true }), 'frame-1');

        expect(open).not.toHaveBeenCalled();
    });
});
