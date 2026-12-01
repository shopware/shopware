/**
 * @sw-package discovery
 */
const { Criteria } = Shopware.Data;

/** @private */
export type VideoCaption = {
    mediaId: string;
    language: string;
    label: string | null;
    default: boolean;
};

/** @private */
export type CaptionCue = {
    start: number;
    end: number;
    text: string;
};

/** @private */
export type CaptionLanguageOption = {
    id: string;
    value: string;
    label: string;
};

/** @private */
export type LinkedVideo = {
    video: Entity<'media'>;
    caption: VideoCaption;
};

type MediaLike = {
    fileExtension?: string | null;
    mimeType?: string | null;
    metaData?: unknown;
};

// ISO 639-1, the codes browsers accept in the srclang attribute of a caption track
const LANGUAGE_CODES = (
    'aa ab af ak am an ar as av ay az ba be bg bi bm bn bo br bs ca ce ch co cr cs cu cv cy da de dv dz ee el en eo es ' +
    'et eu fa ff fi fj fo fr fy ga gd gl gn gu gv ha he hi hr ht hu hy ia id ie ig ii ik io is it iu ja jv ka kg ki kk ' +
    'kl km kn ko ks ku kv kw ky la lb lg li ln lo lt lu lv mg mi mk ml mn mr ms mt my na nb nd ne nl nn no nv ny oc oj ' +
    'om or os pa pl ps pt qu rm rn ro ru rw sa sc sd se sg si sk sl sm sn so sq sr ss st su sv sw ta te tg th ti tk tn ' +
    'to tr ts tt ty ug uk ur uz ve vi vo wa wo xh yi yo za zh zu'
).split(' ');

const VIDEO_SEARCH_LIMIT = 500;

/** @private */
export function isCaptionFile(item?: MediaLike | null): boolean {
    return item?.fileExtension?.toLowerCase() === 'vtt' || item?.mimeType === 'text/vtt';
}

/**
 * SubRip files can be linked too, but only as a WebVTT copy, because browsers play no other caption format.
 *
 * @private
 */
export function isSubRipFile(item?: MediaLike | null): boolean {
    return item?.fileExtension?.toLowerCase() === 'srt';
}

/**
 * Stores WebVTT copies of the given SubRip files and returns the id of each copy by the id of its source.
 *
 * @private
 */
export async function convertSubRipFiles(mediaIds: string[]): Promise<Map<string, string>> {
    const converted = new Map<string, string>();

    // One after the other, so two copies never compete for one file name
    for (const mediaId of mediaIds) {
        const response: unknown = await Shopware.Service('mediaService').convertCaptionFile(mediaId);

        converted.set(mediaId, (response as { mediaId: string }).mediaId);
    }

    return converted;
}

/** @private */
export function getVideoCaptions(item?: MediaLike | null): VideoCaption[] {
    const metaData = item?.metaData as { video?: { captions?: unknown } } | null | undefined;
    const captions = metaData?.video?.captions;

    if (!Array.isArray(captions)) {
        return [];
    }

    return (captions as Partial<VideoCaption>[])
        .filter((caption) => typeof caption?.mediaId === 'string' && typeof caption?.language === 'string')
        .map((caption) => ({
            mediaId: caption.mediaId as string,
            language: caption.language as string,
            label: caption.label || null,
            default: caption.default === true,
        }));
}

/**
 * The default caption comes first, the others keep the order they were added in.
 *
 * @private
 */
export function sortVideoCaptions(captions: VideoCaption[]): VideoCaption[] {
    return [...captions].sort((a, b) => Number(b.default) - Number(a.default));
}

/** @private */
export function getLanguageName(language: string, locale: string): string {
    let name: string | undefined;

    try {
        name = new Intl.DisplayNames([locale], { type: 'language' }).of(language);
    } catch {
        return language;
    }

    if (!name || name === language) {
        return language;
    }

    return name.charAt(0).toLocaleUpperCase(locale) + name.slice(1);
}

/** @private */
export function getLanguageOptions(locale: string): CaptionLanguageOption[] {
    return LANGUAGE_CODES.map((code) => ({ id: code, value: code, label: getLanguageName(code, locale) }))
        .filter((option) => option.label !== option.value)
        .sort((a, b) => a.label.localeCompare(b.label, locale));
}

/**
 * Reads the language from file names like "tent-setup-guide.de" or "sintel_en".
 *
 * @private
 */
export function guessLanguage(fileName: string): string | null {
    const code = /[._-]([a-z]{2})$/i.exec(fileName)?.[1]?.toLowerCase();

    return code && LANGUAGE_CODES.includes(code) ? code : null;
}

function toSeconds(timestamp: string): number {
    return timestamp
        .trim()
        .split(':')
        .reduce((total, part) => total * 60 + parseFloat(part), 0);
}

/** @private */
export function parseCaptionCues(source: string): CaptionCue[] {
    return source
        .replace(/\r/g, '')
        .split(/\n{2,}/)
        .map((block) => block.split('\n'))
        .filter((lines) => lines.some((line) => line.includes('-->')))
        .map((lines) => {
            const timingIndex = lines.findIndex((line) => line.includes('-->'));
            const [from, to] = lines[timingIndex].split('-->');

            return {
                start: toSeconds(from),
                end: toSeconds(to.trim().split(' ')[0]),
                text: lines
                    .slice(timingIndex + 1)
                    .join('\n')
                    .replace(/<[^>]*>/g, '')
                    .trim(),
            };
        })
        .filter((cue) => !Number.isNaN(cue.start) && !Number.isNaN(cue.end));
}

/** @private */
export function formatCueTime(seconds: number): string {
    const whole = Math.floor(seconds);

    return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
}

/** @private */
export async function saveVideoCaptions(videoId: string, captions: VideoCaption[]): Promise<void> {
    await Shopware.Service('mediaService').assignVideoCaptions(videoId, captions);

    Shopware.Utils.EventBus.emit('sw-media-library-item-updated', videoId as EntityKey<'media'>);
}

/** @private */
export type CaptionTrack = {
    mediaId: string;
    language: string;
    label: string;
    default: boolean;
    src: string;
};

/**
 * Reads the caption files of a video through the API and returns them as object URLs for `<track>` elements,
 * because browsers refuse caption tracks from another origin without CORS headers.
 * Release the tracks with `releaseCaptionTracks()` when they are no longer shown.
 *
 * @private
 */
export async function loadCaptionTracks(
    captions: VideoCaption[],
    locale: string,
): Promise<{ tracks: CaptionTrack[]; hasFailures: boolean }> {
    const results = await Promise.allSettled(
        captions.map((caption) => Shopware.Service('mediaService').getVideoCaptionFile(caption.mediaId)),
    );
    const tracks: CaptionTrack[] = [];

    results.forEach((result, index) => {
        if (result.status !== 'fulfilled' || typeof result.value !== 'string') {
            return;
        }

        const caption = captions[index];

        tracks.push({
            mediaId: caption.mediaId,
            language: caption.language,
            label: caption.label || getLanguageName(caption.language, locale),
            default: caption.default,
            src: URL.createObjectURL(new Blob([result.value], { type: 'text/vtt' })),
        });
    });

    return { tracks, hasFailures: tracks.length < captions.length };
}

/** @private */
export function releaseCaptionTracks(tracks: CaptionTrack[]): void {
    tracks.forEach((track) => URL.revokeObjectURL(track.src));
}

function getVideoRepository() {
    return Shopware.Service('repositoryFactory').create('media');
}

/** @private */
export async function findLinkedVideo(captionMediaId: string): Promise<LinkedVideo | null> {
    const criteria = new Criteria(1, VIDEO_SEARCH_LIMIT);
    criteria.addFilter(Criteria.contains('mimeType', 'video/'));
    criteria.addFilter(Criteria.contains('metaData', captionMediaId));

    const videos = await getVideoRepository().search(criteria, Shopware.Context.api);

    for (const video of videos) {
        const caption = getVideoCaptions(video).find((entry) => entry.mediaId === captionMediaId);

        if (caption) {
            return { video, caption };
        }
    }

    return null;
}

/** @private */
export async function findLinkedCaptionIds(): Promise<Set<string>> {
    const criteria = new Criteria(1, VIDEO_SEARCH_LIMIT);
    criteria.addFilter(Criteria.contains('mimeType', 'video/'));
    criteria.addFilter(Criteria.contains('metaData', 'captions'));

    const videos = await getVideoRepository().search(criteria, Shopware.Context.api);
    const linkedIds = new Set<string>();

    videos.forEach((video) => {
        getVideoCaptions(video).forEach((caption) => linkedIds.add(caption.mediaId));
    });

    return linkedIds;
}

/**
 * Folder paths like "Media › Product Media › Videos" by folder id, `null` is the root.
 *
 * @private
 */
export async function loadFolderPaths(rootName: string): Promise<Map<string | null, string>> {
    const criteria = new Criteria(1, VIDEO_SEARCH_LIMIT);
    const folders = await Shopware.Service('repositoryFactory')
        .create('media_folder')
        .search(criteria, Shopware.Context.api);

    const byId = new Map(folders.map((folder) => [folder.id as string, folder]));
    const paths = new Map<string | null, string>([[null, rootName]]);

    folders.forEach((folder) => {
        const names: string[] = [];
        let current: typeof folder | undefined = folder;

        while (current && names.length < 20) {
            names.unshift(current.name ?? '');
            current = current.parentId ? byId.get(current.parentId) : undefined;
        }

        paths.set(folder.id, [rootName, ...names].join(' › '));
    });

    return paths;
}
