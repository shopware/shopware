import template from './sw-experience-studio-panel-resizer.html.twig';
import './sw-experience-studio-panel-resizer.scss';

/**
 * The handle on the edge of a panel that changes the width of the panel, with the pointer or with the arrow keys.
 * It tells screen readers the width and its limits. The parent places the handle on the edge and changes the width.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        /** Names the panel whose width the handle changes. */
        label: {
            type: String,
            required: true,
        },
        width: {
            type: Number,
            required: true,
        },
        minWidth: {
            type: Number,
            required: true,
        },
        maxWidth: {
            type: Number,
            required: true,
        },
    },

    emits: [
        'resize-start',
        'resize-keydown',
    ],
});
