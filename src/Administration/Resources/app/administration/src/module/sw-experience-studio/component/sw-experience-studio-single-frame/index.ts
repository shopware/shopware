import type { CanvasFrame, EditorLayoutRef, TooltipPosition } from '../sw-experience-studio-canvas/canvas.config';
import {
    DEFAULT_SIDEBAR_WIDTH,
    MAX_SIDEBAR_WIDTH,
    MIN_SIDEBAR_WIDTH,
    VIEWPORT_WIDTHS,
} from '../sw-experience-studio-canvas/canvas.config';
import template from './sw-experience-studio-single-frame.html.twig';
import './sw-experience-studio-single-frame.scss';

/**
 * The editor page asks its layout to open, close and fit panels and frames. The single editor shows its panels at all
 * times and has one frame that fills the stage, so nothing changes. A new request of the editor page fails here until
 * the single frame answers it.
 */
const unchangedLayout = {
    openSettingsPanel(): void {},

    closeSettingsPanel(): void {},

    closePanel(): void {},

    fitCanvasToFrame(): void {},

    fitCanvasToFrames(): void {},
} satisfies Omit<EditorLayoutRef, 'focusTranslate'>;

/**
 * The layout of the single editor: the structure on the left, one preview in the centre, and the settings on the
 * right. The structure and the settings are always visible and do not cover the preview. The tools of the preview go
 * to the `toolbarTarget`, such as the toolbar of the editor page.
 *
 * It takes the slots and the panel props of `sw-experience-studio-canvas`, so the editor page fills both with the
 * same content. It ignores what only a canvas has, such as the workspace configuration.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inheritAttrs: false,

    props: {
        frames: {
            type: Array as PropType<CanvasFrame[]>,
            required: false,
            default: () => [],
        },
        layoutName: {
            type: String,
            required: false,
            default: '',
        },
        settingsWidth: {
            type: Number,
            required: false,
            default: 320,
        },
        settingsTitle: {
            type: String,
            default: '',
        },
        settingsMaxWidth: {
            type: Number,
            required: false,
            default: 800,
        },
        settingsClosable: {
            type: Boolean,
            default: false,
        },
        isResizingSettings: {
            type: Boolean,
            required: false,
            default: false,
        },
        sidebarWidth: {
            type: Number,
            required: false,
            default: DEFAULT_SIDEBAR_WIDTH,
        },
        isResizingSidebar: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** The element that shows the tools of the preview. Without one, they stay above the preview. */
        toolbarTarget: {
            type: Object as PropType<HTMLElement | null>,
            required: false,
            default: null,
        },
    },

    emits: [
        'frame-viewport-change',
        'frame-open-preview',
        'frame-translate',
        'settings-resize-start',
        'settings-resize-keydown',
        'settings-close',
        'sidebar-resize-start',
        'sidebar-resize-keydown',
    ],

    data() {
        return {
            minSidebarWidth: MIN_SIDEBAR_WIDTH,
            maxSidebarWidth: MAX_SIDEBAR_WIDTH,
        };
    },

    computed: {
        frame(): CanvasFrame | null {
            return this.frames[0] ?? null;
        },

        frameLabel(): string {
            return this.frame ? (this.frame.ariaLabel ?? this.frame.label ?? this.frame.layout.name ?? '') : '';
        },

        /**
         * The toolbar of the editor page is at the upper edge of the window. A tooltip has no room above a tool there,
         * so it opens below.
         */
        toolbarTooltipPosition(): TooltipPosition {
            return this.toolbarTarget ? 'bottom' : 'top';
        },

        /** Mobile and tablet are as wide as such a device, desktop uses all the space between the panels. */
        previewStyle(): Record<string, string> {
            const viewport = this.frame?.viewport ?? 'desktop';

            if (viewport === 'mobile' || viewport === 'tablet-landscape') {
                return { width: `${VIEWPORT_WIDTHS[viewport]}px` };
            }

            return { width: '100%' };
        },
    },

    methods: {
        ...unchangedLayout,

        /** The settings of the element replace the translations, so the focus goes back to the button that opened them. */
        focusTranslate(): void {
            (this.$refs.frameToolbar as { focusTranslate: () => void } | undefined)?.focusTranslate();
        },

        /** The structure has no list of layouts to go back to. */
        backToLayouts(): void {},
    },
});
