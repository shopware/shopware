import type { WorkspaceConfiguration } from '../../types/workspace.types';

/** @private @sw-package discovery */
export type Viewport = 'mobile' | 'tablet-landscape' | 'desktop' | 'custom';
/** @private @sw-package discovery */
export type ViewportPreset = Exclude<Viewport, 'custom'>;
/** The side of a tool on which its tooltip opens. @private @sw-package discovery */
export type TooltipPosition = 'top' | 'bottom';
/** @private @sw-package discovery */
export type ResizeDirection = 'w' | 'e' | 's';
/** @private @sw-package discovery */
export type GestureType = 'move' | 'resize' | 'pan';

/** @private @sw-package discovery */
export type CanvasGesture = {
    type: GestureType;
    visibleFrameIds: string[];
    direction: ResizeDirection | null;
    pointerId: number;
    startClientX: number;
    startClientY: number;
    startFrameX: number;
    startFrameY: number;
    startFrameWidth: number;
    startFrameHeight: number;
    startPanX: number;
    startPanY: number;
};

/** @private @sw-package discovery */
export type CanvasFrame = {
    id: string;
    label?: string;
    languageLabel?: string;
    ariaLabel?: string;
    layout: Entity<'content_layout'>;
    selectedElementId: string | null;
    viewport: Viewport;
    previewEntityId: string | null;
    languageId?: string;
    isActive: boolean;
    /** The layout was never saved, so it has no saved state that a preview tab could show. */
    isNew?: boolean;
};

/**
 * What the editor page asks of the component that lays out its structure, previews and settings: the canvas, or the
 * single frame of the single editor.
 *
 * @private
 * @sw-package discovery
 */
export type EditorLayoutRef = {
    openSettingsPanel: (showStructure?: boolean) => void;
    closeSettingsPanel: () => void;
    closePanel: () => void;
    fitCanvasToFrame: () => void;
    fitCanvasToFrames: () => void;
    /** Only a canvas arranges its frames and saves the arrangement to a workspace. */
    getWorkspaceConfiguration?: () => WorkspaceConfiguration;
    /** Only a canvas has a second frame that starts as a copy of another. */
    copyFrameState?: (sourceFrameId: string, frameId: string) => void;
    /** Only the single frame holds the button of the translations, which gets the focus back when they close. */
    focusTranslate?: () => void;
};

/** @private @sw-package discovery */
export const VIEWPORT_WIDTHS: Record<ViewportPreset, number> = {
    mobile: 375,
    'tablet-landscape': 768,
    desktop: 1480,
};

/** The viewports a merchant can switch a preview to, from the smallest to the largest. @private @sw-package discovery */
export const VIEWPORT_PRESETS: ViewportPreset[] = [
    'mobile',
    'tablet-landscape',
    'desktop',
];

/** @private @sw-package discovery */
export const VIEWPORT_LABELS: Record<ViewportPreset, string> = {
    mobile: 'sw-experience-studio.detail.toolbar.viewportMobile',
    'tablet-landscape': 'sw-experience-studio.detail.toolbar.viewportTablet',
    desktop: 'sw-experience-studio.detail.toolbar.viewportDesktop',
};

/** @private @sw-package discovery */
export const VIEWPORT_ICONS: Record<Viewport, string> = {
    mobile: 'regular-mobile',
    'tablet-landscape': 'regular-tablet',
    desktop: 'regular-desktop',
    custom: 'regular-expand-arrows',
};
/** @private @sw-package discovery */
export const FRAME_GAP = 60;
/** @private @sw-package discovery */
export const FRAME_FOCUS_INSET = 20;

/**
 * Includes the 40px heading, 16px gap, and 42px toolbar, rounded up.
 *
 * @private
 * @sw-package discovery
 */
export const FRAME_TOOLBAR_SPACE = 100;

/** @private @sw-package discovery */
export const DEFAULT_FRAME_HEIGHT = 900;
/** @private @sw-package discovery */
export const MIN_FRAME_WIDTH = 320;
/** @private @sw-package discovery */
export const MAX_FRAME_WIDTH = 2400;
/** @private @sw-package discovery */
export const MIN_FRAME_HEIGHT = 280;
/** @private @sw-package discovery */
export const MAX_FRAME_HEIGHT = 1800;
/** @private @sw-package discovery */
export const MIN_CANVAS_ZOOM = Number.MIN_VALUE;
/** @private @sw-package discovery */
export const MAX_CANVAS_ZOOM = 1.5;
/** @private @sw-package discovery */
export const POSITION_LIMIT = 5000;
/** @private @sw-package discovery */
export const CANVAS_ZOOM_SNAP_THRESHOLD = 0.01;
/** @private @sw-package discovery */
export const VIEWPORT_TRANSITION_DURATION = 300;
/** The settings panel is never narrower than this. @private @sw-package discovery */
export const MIN_SETTINGS_WIDTH = 320;
/** @private @sw-package discovery */
export const MIN_SIDEBAR_WIDTH = 240;
/** @private @sw-package discovery */
export const DEFAULT_SIDEBAR_WIDTH = 320;
/** @private @sw-package discovery */
export const MAX_SIDEBAR_WIDTH = 560;
