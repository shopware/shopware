/**
 * @sw-package discovery
 */
import { cleanupWrappers, createWrapper } from './helpers';

describe('src/app/component/media/sw-media-upload-v2 file icon format of a stored media entity', () => {
    afterEach(() => {
        cleanupWrappers();
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should take the format of a stored media entity from its mime type, not from its file extension',
        async () => {
            const wrapper = await createWrapper({
                source: {
                    fileName: 'te',
                    fileExtension: 'mov',
                    mimeType: 'application/pdf',
                },
            });

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.find('.mt-file-icon__format').text()).toBe('PDF');
            expect(preview.find('.mt-file-icon__format').classes()).toContain('mt-file-icon__format--pdf');
            expect(preview.find('.sw-media-upload-v2__warning-icon').exists()).toBe(false);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0']).each([
        [
            'a generic text mime type',
            'text/plain',
            'csv',
            'CSV',
        ],
        [
            'a generic binary mime type',
            'application/octet-stream',
            'glb',
            'GLB',
        ],
        [
            'a generic archive mime type',
            'application/zip',
            'docx',
            'DOCX',
        ],
        [
            'an unknown mime type',
            'application/x-unknown',
            'pdf',
            'PDF',
        ],
    ])(
        'should take the format of a stored media entity with %s from its file extension',
        async (_description, mimeType, fileExtension, format) => {
            const wrapper = await createWrapper({
                source: {
                    fileName: 'file',
                    fileExtension,
                    mimeType,
                },
            });

            expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon .mt-file-icon__format').text()).toBe(format);
        },
    );
});
