/**
 * @sw-package discovery
 */
import type MediaService from 'src/core/service/api/media.api.service';
import useMediaDownload from './use-media-download';

describe('src/app/composables/use-media-download', () => {
    const media = { id: 'media-1', fileName: 'manual', fileExtension: 'pdf' };
    const mediaService = { prepareDownloadMedia: jest.fn(), downloadMedia: jest.fn() };
    const createObjectURL = jest.fn();
    const revokeObjectURL = jest.fn();
    let clickedLinks: HTMLAnchorElement[];

    function download(...args: Parameters<ReturnType<typeof useMediaDownload>['downloadMedia']>): Promise<void> {
        return useMediaDownload(mediaService as unknown as MediaService).downloadMedia(...args);
    }

    beforeEach(() => {
        jest.resetAllMocks();
        clickedLinks = [];
        jest.spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').mockImplementation(function click(this: HTMLAnchorElement) {
            clickedLinks.push(this);

            return true;
        });
        createObjectURL.mockReturnValue('blob:manual');
        Object.assign(URL, { createObjectURL, revokeObjectURL });
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('saves a file from the API under its file name and releases the object URL', async () => {
        const file = new Blob(['content']);
        mediaService.prepareDownloadMedia.mockResolvedValue({ type: 'blob' });
        mediaService.downloadMedia.mockResolvedValue(file);

        await download(media);

        expect(mediaService.downloadMedia).toHaveBeenCalledWith('media-1');
        expect(createObjectURL).toHaveBeenCalledWith(file);
        expect(clickedLinks).toHaveLength(1);
        expect(clickedLinks[0].href).toBe('blob:manual');
        expect(clickedLinks[0].download).toBe('manual.pdf');
        expect(revokeObjectURL).toHaveBeenCalledWith('blob:manual');
    });

    /** @characterization */
    it('opens an external file in a new tab without loading it through the API', async () => {
        mediaService.prepareDownloadMedia.mockResolvedValue({ type: 'external', url: 'https://cdn.example.test/manual' });

        await download(media);

        expect(mediaService.downloadMedia).not.toHaveBeenCalled();
        expect(clickedLinks).toHaveLength(1);
        expect(clickedLinks[0].href).toBe('https://cdn.example.test/manual');
        expect(clickedLinks[0].download).toBe('');
        expect(clickedLinks[0].target).toBe('_blank');
        expect(clickedLinks[0].rel).toBe('noopener noreferrer');
    });

    /** @characterization */
    it.each([
        'prepareDownloadMedia',
        'downloadMedia',
    ] as const)('shows an error notification when %s fails', async (step) => {
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        mediaService.prepareDownloadMedia.mockResolvedValue({ type: 'blob' });
        mediaService[step].mockRejectedValue(new Error('Download failed'));

        await download(media);

        expect(createNotification).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'error',
                message: 'global.sw-media-media-item.notification.downloadError.message',
            }),
        );
        expect(clickedLinks).toHaveLength(0);
    });
});
