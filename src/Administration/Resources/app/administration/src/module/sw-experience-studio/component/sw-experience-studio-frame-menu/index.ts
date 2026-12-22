import template from './sw-experience-studio-frame-menu.html.twig';
import './sw-experience-studio-frame-menu.scss';

/**
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        label: {
            type: String,
            required: true,
        },
        /** A layout that was never saved has no saved state that a preview tab could show. */
        canOpenPreview: {
            type: Boolean,
            required: false,
            default: true,
        },
    },

    emits: ['open-another', 'open-preview', 'translate'],

    data() {
        return {
            popoverClass: `experience-studio-frame-menu-${Shopware.Utils.createId()}-entity-results`,
        };
    },

    computed: {
        openPreviewTooltip(): string {
            return this.canOpenPreview
                ? this.$t('sw-experience-studio.detail.canvas.openPreviewInNewTab')
                : this.$t('sw-experience-studio.detail.canvas.openPreviewInNewTabUnsaved');
        },
    },
});
