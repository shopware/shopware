import detailComponent from './index';
import {
    createWrapper as mountPreviewTab,
    pressedViewport,
    preview,
    previewTabData,
    registerEntityTypeService,
    resetPreviewTabData,
} from '../sw-experience-studio-preview-tab/index.spec/preview-tab.fixtures';

const MOBILE = 'sw-experience-studio.detail.toolbar.viewportMobile';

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

/**
 * The behaviour is agreed in specs/content/experience-studio/preview-tab.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('Experience Studio opens a frame preview in a new tab', () => {
    let open: jest.SpyInstance;

    beforeAll(() => {
        registerEntityTypeService();
    });

    beforeEach(() => {
        resetPreviewTabData();
        open = jest.spyOn(window, 'open').mockImplementation(() => null);
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @behavior */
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
     * The preview tab takes its viewport from its own link only, so a frame of the same layout cannot change it.
     * @behavior
     */
    it('leaves an open preview tab as it is when the frame switches to Desktop @spec:ES-PREVIEW-TAB-008', async () => {
        const previewTab = await mountPreviewTab({ viewport: 'mobile' });
        previewTabData.router.replace.mockClear();
        const editor = Object.assign(createEditor(), {
            frames: [{ id: 'frame-1', viewport: 'mobile' }],
            activeFrameId: 'frame-1',
            currentViewport: 'mobile',
            activateFrame: jest.fn(),
        });

        methods.onFrameViewportChange.call(editor, 'frame-1', 'desktop');
        await flushPromises();

        expect(editor.currentViewport).toBe('desktop');
        expect(pressedViewport(previewTab)).toEqual([MOBILE]);
        expect(preview(previewTab).viewport).toBe('mobile');
        expect(previewTabData.router.replace).not.toHaveBeenCalled();
    });

    /** @characterization */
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
