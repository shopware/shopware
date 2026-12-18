/**
 * @sw-package discovery
 */
import { cleanupWrappers, createWrapper } from './helpers';

/**
 * The preview box as it renders until the major: every selected file goes through `sw-media-preview-v2`.
 */
describe('src/app/component/media/sw-media-upload-v2 single file preview before v6.8.0.0', () => {
    beforeEach(() => {
        // jsdom does not implement loading media
        jest.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => {});
    });

    afterEach(() => {
        cleanupWrappers();
        jest.restoreAllMocks();
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the block `sw_media_upload_v2_regular_preview_file`.
    /** @characterization */
    it.deprecated('v6.8.0.0')('should show a selected document through the media preview, not as a file icon', async () => {
        const wrapper = await createWrapper({
            source: {
                id: 'document-id',
                fileName: 'invoice',
                fileExtension: 'pdf',
                mimeType: 'application/pdf',
                url: 'https://example.com/media/invoice.pdf',
            },
        });

        expect(wrapper.find('.sw-media-upload-v2__preview.sw-media-preview-v2').exists()).toBe(true);
        expect(wrapper.find('.mt-file-icon').exists()).toBe(false);
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the block `sw_media_upload_v2_regular_preview_file`.
    /** @characterization */
    it.deprecated('v6.8.0.0')('should keep the play button on a selected video', async () => {
        const wrapper = await createWrapper({
            source: {
                id: 'video-id',
                fileName: 'trailer',
                fileExtension: 'mp4',
                mimeType: 'video/mp4',
                url: 'https://example.com/media/trailer.mp4',
            },
        });

        expect(wrapper.find('.sw-media-upload-v2__preview video').exists()).toBe(true);
        expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(true);
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the block `sw_media_upload_v2_regular_preview_file`.
    /** @characterization */
    it.deprecated('v6.8.0.0')('should show the image placeholder when no file is selected', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-media-upload-v2__preview.is--fallback').exists()).toBe(true);
        expect(wrapper.find('.sw-media-preview-v2').exists()).toBe(false);
    });
});
