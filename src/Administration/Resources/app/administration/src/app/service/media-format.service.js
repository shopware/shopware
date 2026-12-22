/**
 * @sw-package discovery
 */

/**
 * List of video formats that are playable in most browsers
 * @type {string[]}
 * @public
 */
export const PLAYABLE_VIDEO_FORMATS = ['video/mp4', 'video/ogg', 'video/webm'];

/**
 * List of audio formats that are playable in most browsers
 * @type {string[]}
 * @public
 */
export const PLAYABLE_AUDIO_FORMATS = [
    'audio/mp3',
    'audio/mpeg',
    'audio/ogg',
    'audio/wav',
];

/**
 * Combined list of all playable media formats
 * @type {string[]}
 * @public
 */
export const PLAYABLE_MEDIA_FORMATS = [...PLAYABLE_VIDEO_FORMATS, ...PLAYABLE_AUDIO_FORMATS];

/**
 * Mime types the server also detects for more specific formats, e.g. `text/plain` for a CSV file
 * or `application/zip` for an office document. They say less about the file than its extension.
 * @type {string[]}
 * @public
 */
export const GENERIC_MIME_TYPES = [
    'application/octet-stream',
    'text/plain',
    'application/zip',
    'application/x-zip',
    'application/x-zip-compressed',
];

/**
 * Check if a given mime type is a playable media format
 * @param {string} mimeType
 * @returns {boolean}
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function isPlayableMediaFormat(mimeType) {
    return PLAYABLE_MEDIA_FORMATS.includes(mimeType);
}

/**
 * Check if a given mime type should show an unsupported format warning
 * @param {string} mimeType
 * @returns {boolean}
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function shouldShowUnsupportedFormatWarning(mimeType) {
    if (!mimeType) {
        return false;
    }

    const mimeTypeGroup = mimeType.split('/')[0];
    return (mimeTypeGroup === 'video' || mimeTypeGroup === 'audio') && !isPlayableMediaFormat(mimeType);
}

/**
 * Mime type of a file, taken from the extension of its name. An extension can belong to several mime types,
 * e.g. `mp3` to `video/mp3` and `audio/mpeg`. A playable one wins, so the file is not reported as an
 * unsupported format.
 * @private
 * @param {string} fileName
 * @param {{ getMimeTypesByFileName: (fileName: string) => string[] }} [fileValidationService]
 * @returns {string}
 */
export function getMimeTypeByFileName(fileName, fileValidationService) {
    const mimeTypes = fileValidationService?.getMimeTypesByFileName(fileName) ?? [];

    return mimeTypes.find(isPlayableMediaFormat) ?? mimeTypes[0] ?? '';
}

/**
 * Format of the file icon of a stored media entity, taken from its mime type. The server detects that from
 * the content of the file, so it wins over the extension, which is only part of the name. A generic mime type
 * says less about the file than its extension, so the icon derives the format from the file name instead.
 * @private
 * @param {string|null|undefined} mimeType
 * @param {{ extensionByType: Record<string, string[]> }} [fileValidationService]
 * @returns {string|undefined}
 */
export function getFileIconFormat(mimeType, fileValidationService) {
    if (!mimeType || GENERIC_MIME_TYPES.includes(mimeType)) {
        return undefined;
    }

    return fileValidationService?.extensionByType[mimeType]?.[0];
}

/**
 * The file name in the path of a URL, without its query and fragment.
 * @private
 * @param {URL} url
 * @returns {string}
 */
export function getFileNameOfUrl(url) {
    try {
        const path = new URL(url.href);
        path.search = '';
        path.hash = '';

        const { fileName, extension } = Shopware.Utils.fileReader.getNameAndExtensionFromUrl(path);

        return [
            fileName,
            extension,
        ]
            .filter(Boolean)
            .join('.');
    } catch {
        return '';
    }
}
