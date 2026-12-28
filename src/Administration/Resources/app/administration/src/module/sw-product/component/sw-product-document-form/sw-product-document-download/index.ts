/**
 * @sw-package inventory
 */
import type { PropType } from 'vue';
import useMediaDownload from 'src/app/composables/use-media-download';
import template from './sw-product-document-download.html.twig';

/** @private */
export default Shopware.Component.wrapComponentConfig({
    template,
    inject: ['acl', 'mediaService'],
    props: {
        media: {
            type: Object as PropType<Entity<'media'>>,
            default: null,
        },
    },
    methods: {
        async downloadDocument(): Promise<void> {
            const media = this.media;
            if (!this.acl.can('media.viewer') || !media) {
                return;
            }

            await useMediaDownload(this.mediaService).downloadMedia(media);
        },
    },
});
