import {
    addLayoutFrames,
    copyWorkspaceConfiguration,
    createWorkspaceConfiguration,
    keepAddedFrames,
} from './workspace-configuration.util';

describe('workspace configuration serialization', () => {
    it('preserves independent identities and preview states for frames of the same layout', () => {
        const desktop = {
            id: 'desktop-preview',
            layoutId: 'shared-layout',
            x: 0,
            y: 0,
            width: 1480,
            height: 900,
            viewport: 'desktop' as const,
            previewEntityId: 'product-a',
            languageId: 'system-language',
        };
        const mobile = {
            ...desktop,
            id: 'mobile-preview',
            x: 1000,
            width: 375,
            viewport: 'mobile' as const,
            previewEntityId: 'product-b',
            languageId: 'german-language',
        };
        const configuration = { ...createWorkspaceConfiguration(), frames: [desktop, mobile] };

        const snapshot = copyWorkspaceConfiguration(configuration);

        expect(snapshot.frames).toEqual([desktop, mobile]);
        mobile.width = 600;
        expect(snapshot.frames[1].width).toBe(375);
    });

    it('copies geometry and context while excluding layout content and editor state', () => {
        const frame = {
            id: 'preview',
            layoutId: 'layout',
            x: -40,
            y: 10,
            width: 640,
            height: 900,
            viewport: 'custom' as const,
            previewEntityId: 'product',
            layout: [{ component: 'secret' }],
            selectedElementId: 'element',
        };
        const configuration = { ...createWorkspaceConfiguration(), frames: [frame] };
        const snapshot = copyWorkspaceConfiguration(configuration);
        expect(snapshot.frames[0]).toEqual({
            id: 'preview',
            layoutId: 'layout',
            x: -40,
            y: 10,
            width: 640,
            height: 900,
            viewport: 'custom',
            previewEntityId: 'product',
        });
        frame.x = 900;
        expect(snapshot.frames[0].x).toBe(-40);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('adds a desktop frame for each new layout, starting in the centre of an empty workspace', () => {
        const { configuration, addedLayoutIds } = addLayoutFrames(createWorkspaceConfiguration(), [
            'colour-family',
            'inspiration',
        ]);

        expect(addedLayoutIds).toEqual([
            'colour-family',
            'inspiration',
        ]);
        expect(configuration.frames).toMatchObject([
            {
                layoutId: 'colour-family',
                x: 0,
                y: 0,
                width: 1480,
                height: 900,
                viewport: 'desktop',
                previewEntityId: null,
            },
            {
                layoutId: 'inspiration',
                x: 1540,
                y: 0,
                width: 1480,
                height: 900,
                viewport: 'desktop',
                previewEntityId: null,
            },
        ]);
        expect(new Set(configuration.frames.map((frame) => frame.id)).size).toBe(2);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('places new frames right of the frame furthest right and skips the layouts that the workspace shows', () => {
        const frame = {
            id: 'mobile-preview',
            layoutId: 'community',
            x: 2000,
            y: 120,
            width: 375,
            height: 700,
            viewport: 'mobile' as const,
            previewEntityId: null,
        };
        const workspace = {
            ...createWorkspaceConfiguration(),
            frames: [
                { ...frame, id: 'desktop-preview', x: 0, width: 1480 },
                frame,
            ],
        };

        const { configuration, addedLayoutIds } = addLayoutFrames(workspace, [
            'community',
            'shipping',
            'shipping',
        ]);

        expect(addedLayoutIds).toEqual(['shipping']);
        expect(configuration.frames).toHaveLength(3);
        expect(configuration.frames[2]).toMatchObject({ layoutId: 'shipping', x: 2000 + (375 + 1480) / 2 + 60, y: 120 });
        expect(workspace.frames).toHaveLength(2);
    });

    /**
     * An editor saves its whole configuration. A frame that a different request added since the editor loaded the
     * workspace, for example from the Overview, stays; a frame that the editor removed stays removed.
     * @characterization
     */
    it('keeps the frames that a different request added since the editor knew the configuration', () => {
        const known = addLayoutFrames(createWorkspaceConfiguration(), ['community', 'shipping']).configuration;
        const stored = addLayoutFrames(known, ['returns']).configuration;
        const edited = copyWorkspaceConfiguration(known);
        edited.frames = edited.frames.filter((frame) => frame.layoutId !== 'shipping');
        edited.canvas.panX = 40;

        const saved = keepAddedFrames(edited, stored, known);

        expect(saved.frames.map((frame) => frame.layoutId)).toEqual(['community', 'returns']);
        expect(saved.frames[1]).toEqual(stored.frames[2]);
        expect(saved.canvas.panX).toBe(40);
    });

    /** @characterization */
    it('adds no second frame for a layout that the editor shows already', () => {
        const known = createWorkspaceConfiguration();
        const stored = addLayoutFrames(known, ['returns']).configuration;
        const edited = addLayoutFrames(known, ['returns']).configuration;

        expect(keepAddedFrames(edited, stored, known).frames).toEqual(edited.frames);
    });
});
