/**
 * @sw-package discovery
 */
import type MediaService from 'src/core/service/api/media.api.service';
import useNotification from './use-notification';

type DownloadableMedia = {
    id: string;
    fileName?: string | null;
    fileExtension?: string | null;
};

type TriggerDownload = (url: string, fileName?: string | null) => void;

function triggerDownload(url: string, fileName?: string | null): void {
    const link = document.createElement('a');
    link.href = url;

    if (fileName) {
        link.download = fileName;
    } else {
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
    }

    link.dispatchEvent(new MouseEvent('click'));
    link.remove();
}

/**
 * Downloads a media file through the API, or opens its URL when the file is stored externally.
 * Checking the `media.viewer` privilege is up to the component.
 *
 * @private
 */
export default function useMediaDownload(mediaService: MediaService): {
    downloadMedia: (media: DownloadableMedia, trigger?: TriggerDownload) => Promise<void>;
    triggerDownload: TriggerDownload;
} {
    const { createNotificationError } = useNotification();

    /**
     * Components with a public `triggerDownload` method pass it as `trigger`, so that overrides of it keep working.
     */
    async function downloadMedia(media: DownloadableMedia, trigger: TriggerDownload = triggerDownload): Promise<void> {
        try {
            const download = (await mediaService.prepareDownloadMedia(media.id)) as
                | { type: 'external'; url: string }
                | { type: 'blob' };

            if (download.type === 'external') {
                trigger(download.url);

                return;
            }

            const file = (await mediaService.downloadMedia(media.id)) as Blob;
            const objectUrl = URL.createObjectURL(file);

            try {
                trigger(objectUrl, [media.fileName, media.fileExtension].filter(Boolean).join('.'));
            } finally {
                URL.revokeObjectURL(objectUrl);
            }
        } catch {
            createNotificationError({
                message: 'global.sw-media-media-item.notification.downloadError.message',
            });
        }
    }

    return { downloadMedia, triggerDownload };
}
