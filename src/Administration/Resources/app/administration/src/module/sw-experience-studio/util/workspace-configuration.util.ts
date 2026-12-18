import type { WorkspaceConfiguration, WorkspaceFrame } from '../types/workspace.types';
import { DEFAULT_FRAME_HEIGHT, FRAME_GAP, VIEWPORT_WIDTHS } from '../component/sw-experience-studio-canvas/canvas.config';

/**
 * @private
 * @sw-package discovery
 */
export function createWorkspaceConfiguration(): WorkspaceConfiguration {
    return { frames: [], previewSalesChannelId: null, canvas: { panX: 0, panY: 0, zoom: 1 } };
}

/**
 * Copy only the persisted setup fields. Editor models and layout content never cross this boundary.
 * @private
 * @sw-package discovery
 */
export function copyWorkspaceConfiguration(configuration: WorkspaceConfiguration): WorkspaceConfiguration {
    return {
        frames: configuration.frames.map((frame) => ({
            id: frame.id,
            layoutId: frame.layoutId,
            x: frame.x,
            y: frame.y,
            width: frame.width,
            height: frame.height,
            viewport: frame.viewport,
            previewEntityId: frame.previewEntityId,
            ...(frame.languageId ? { languageId: frame.languageId } : {}),
        })),
        previewSalesChannelId: configuration.previewSalesChannelId,
        canvas: { panX: configuration.canvas.panX, panY: configuration.canvas.panY, zoom: configuration.canvas.zoom },
    };
}

/**
 * Adds a desktop frame for each layout that the workspace does not show yet. The new frames line up right of the
 * frame furthest right, as the canvas adds a frame next to an other one. A layout that the workspace shows already
 * gets no second frame.
 *
 * @private
 * @sw-package discovery
 */
export function addLayoutFrames(
    configuration: WorkspaceConfiguration,
    layoutIds: string[],
): { configuration: WorkspaceConfiguration; addedLayoutIds: string[] } {
    const copy = copyWorkspaceConfiguration(configuration);
    const shownLayoutIds = new Set(copy.frames.map((frame) => frame.layoutId));
    const addedLayoutIds = [...new Set(layoutIds)].filter((layoutId) => !shownLayoutIds.has(layoutId));
    const width = VIEWPORT_WIDTHS.desktop;
    // The position of a frame is its centre.
    const anchor = copy.frames.reduce<WorkspaceFrame | null>((rightmost, frame) => {
        return rightmost === null || frame.x + frame.width / 2 > rightmost.x + rightmost.width / 2 ? frame : rightmost;
    }, null);
    let x = anchor === null ? 0 : anchor.x + (anchor.width + width) / 2 + FRAME_GAP;

    addedLayoutIds.forEach((layoutId) => {
        copy.frames.push({
            id: Shopware.Utils.createId(),
            layoutId,
            x,
            y: anchor?.y ?? 0,
            width,
            height: DEFAULT_FRAME_HEIGHT,
            viewport: 'desktop',
            previewEntityId: null,
        });
        x += width + FRAME_GAP;
    });

    return { configuration: copy, addedLayoutIds };
}

/**
 * The configuration that an editor saves, with the frames that a different request added to the stored configuration
 * since the editor last loaded or saved it, for example the layouts that the Overview added to the workspace. The
 * editor saves its whole configuration, so without them its save would remove these frames. A frame that the editor
 * knew and removed stays removed, and a layout that the editor shows already gets no second frame.
 *
 * @private
 * @sw-package discovery
 */
export function keepAddedFrames(
    configuration: WorkspaceConfiguration,
    stored: WorkspaceConfiguration,
    known: WorkspaceConfiguration,
): WorkspaceConfiguration {
    const copy = copyWorkspaceConfiguration(configuration);
    const knownFrameIds = new Set(known.frames.map((frame) => frame.id));
    const shownLayoutIds = new Set(copy.frames.map((frame) => frame.layoutId));
    const addedFrames = stored.frames.filter((frame) => {
        return !knownFrameIds.has(frame.id) && !shownLayoutIds.has(frame.layoutId);
    });

    copy.frames.push(...copyWorkspaceConfiguration({ ...stored, frames: addedFrames }).frames);

    return copy;
}
