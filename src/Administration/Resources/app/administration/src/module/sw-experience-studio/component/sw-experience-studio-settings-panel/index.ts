import { MIN_SETTINGS_WIDTH } from '../sw-experience-studio-canvas/canvas.config';
import template from './sw-experience-studio-settings-panel.html.twig';
import './sw-experience-studio-settings-panel.scss';

/**
 * The panel with the settings of the selected element, or with the translations: a title, a close button, an optional
 * toolbar, the content, and the handle that changes the width of the panel. The canvas shows the panel over its
 * stage, the single editor next to its preview. The parent places the panel and sets its width.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        /** Without a title, the panel is named "Settings". */
        title: {
            type: String,
            required: false,
            default: '',
        },
        width: {
            type: Number,
            required: true,
        },
        minWidth: {
            type: Number,
            required: false,
            default: MIN_SETTINGS_WIDTH,
        },
        maxWidth: {
            type: Number,
            required: true,
        },
        closable: {
            type: Boolean,
            required: false,
            default: true,
        },
        isResizing: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: [
        'resize-start',
        'resize-keydown',
        'close',
    ],

    computed: {
        heading(): string {
            return this.title || this.$t('sw-experience-studio.detail.canvas.settings');
        },
    },
});
