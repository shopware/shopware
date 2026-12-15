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

const PAGE_SIZE = 25;

/** @private */
export type MediaPage = {
    items: Entity<'media'>[];
    hasMore: boolean;
};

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
                    .replace(/&lt;/g, '<')
                    .replace(/&gt;/g, '>')
                    .replace(/&amp;/g, '&')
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

function getMediaRepository() {
    return Shopware.Service('repositoryFactory').create('media');
}

/** Reads every page of a search whose filters already narrow it down to a few media. */
async function searchAllPages(criteria: InstanceType<typeof Criteria>): Promise<Entity<'media'>[]> {
    const media: Entity<'media'>[] = [];
    let pageSize: number;

    do {
        const result = await getMediaRepository().search(criteria, Shopware.Context.api);

        media.push(...result);
        pageSize = result.length;
        criteria.setPage((criteria.page ?? 1) + 1);
    } while (pageSize === PAGE_SIZE);

    return media;
}

/** @private */
export async function findLinkedVideo(captionMediaId: string): Promise<LinkedVideo | null> {
    const criteria = new Criteria(1, PAGE_SIZE);
    criteria.addFilter(Criteria.contains('mimeType', 'video/'));
    criteria.addFilter(Criteria.contains('metaData', captionMediaId));

    for (const video of await searchAllPages(criteria)) {
        const caption = getVideoCaptions(video).find((entry) => entry.mediaId === captionMediaId);

        if (caption) {
            return { video, caption };
        }
    }

    return null;
}

/**
 * Returns which of the given media are linked to a video as caption files.
 *
 * @private
 */
export async function findLinkedCaptionIds(mediaIds: string[]): Promise<Set<string>> {
    const linkedIds = new Set<string>();

    if (mediaIds.length === 0) {
        return linkedIds;
    }

    const criteria = new Criteria(1, PAGE_SIZE);
    criteria.addFilter(Criteria.contains('mimeType', 'video/'));
    criteria.addFilter(
        Criteria.multi(
            'OR',
            mediaIds.map((mediaId) => Criteria.contains('metaData', mediaId)),
        ),
    );

    (await searchAllPages(criteria)).forEach((video) => {
        getVideoCaptions(video)
            .filter((caption) => mediaIds.includes(caption.mediaId))
            .forEach((caption) => linkedIds.add(caption.mediaId));
    });

    return linkedIds;
}

/**
 * One page of the videos whose file name contains the term, sorted by name.
 *
 * @private
 */
export async function searchVideos(term: string, page: number): Promise<MediaPage> {
    const criteria = new Criteria(page, PAGE_SIZE);
    criteria.addFilter(Criteria.contains('mimeType', 'video/'));
    criteria.addSorting(Criteria.sort('fileName', 'ASC'));

    if (term !== '') {
        criteria.addFilter(Criteria.contains('fileName', term));
    }

    const videos = await getMediaRepository().search(criteria, Shopware.Context.api);

    return { items: [...videos], hasMore: videos.length === PAGE_SIZE };
}

/**
 * The videos a caption file is named after, like "tent-setup-guide" for "tent-setup-guide.de".
 *
 * @private
 */
export async function findVideosNamedLike(captionFileName: string): Promise<Entity<'media'>[]> {
    const candidates = [...captionFileName.matchAll(/[._-]/g)].map((separator) => {
        return captionFileName.slice(0, separator.index);
    });

    if (captionFileName !== '') {
        candidates.push(captionFileName);
    }

    if (candidates.length === 0) {
        return [];
    }

    const criteria = new Criteria(1, PAGE_SIZE);
    criteria.addFilter(Criteria.contains('mimeType', 'video/'));
    criteria.addFilter(Criteria.equalsAny('fileName', candidates));
    criteria.addSorting(Criteria.sort('fileName', 'ASC'));

    return [...(await getMediaRepository().search(criteria, Shopware.Context.api))];
}

/**
 * One page of the caption files that are not linked to a video yet, sorted by name.
 * A page can hold fewer files than were read, because linked files are left out. `hasLinked` tells if any were.
 *
 * @private
 */
export async function searchUnlinkedCaptionFiles(options: {
    extensions: string[];
    page: number;
    term?: string;
    namePrefix?: string;
}): Promise<MediaPage & { hasLinked: boolean }> {
    const criteria = new Criteria(options.page, PAGE_SIZE);
    criteria.addFilter(Criteria.equalsAny('fileExtension', options.extensions));
    criteria.addSorting(Criteria.sort('fileName', 'ASC'));

    if (options.term) {
        criteria.addFilter(Criteria.contains('fileName', options.term));
    }

    if (options.namePrefix) {
        criteria.addFilter(Criteria.prefix('fileName', options.namePrefix));
    }

    const files = await getMediaRepository().search(criteria, Shopware.Context.api);
    const linkedIds = await findLinkedCaptionIds(files.map((file) => file.id));

    return {
        items: files.filter((file) => !linkedIds.has(file.id)),
        hasMore: files.length === PAGE_SIZE,
        hasLinked: linkedIds.size > 0,
    };
}

/**
 * Folder paths like "Media › Product Media › Videos" by folder id, `null` is the root.
 * Only reads the given folders and their parents.
 *
 * @private
 */
export async function loadFolderPaths(
    folderIds: Array<string | null | undefined>,
    rootName: string,
): Promise<Map<string | null, string>> {
    const repository = Shopware.Service('repositoryFactory').create('media_folder');
    const byId = new Map<string, Entity<'media_folder'>>();
    const requestedIds = [...new Set(folderIds.filter((id): id is string => !!id))];
    let missingIds = requestedIds;

    while (missingIds.length > 0) {
        const criteria = new Criteria(1, missingIds.length);
        criteria.setIds(missingIds);

        const folders = await repository.search(criteria, Shopware.Context.api);

        folders.forEach((folder) => byId.set(folder.id, folder));
        missingIds = [
            ...new Set(
                folders
                    .map((folder): string | null | undefined => folder.parentId)
                    .filter((id): id is string => !!id && !byId.has(id)),
            ),
        ];
    }

    const paths = new Map<string | null, string>([[null, rootName]]);

    requestedIds.forEach((folderId) => {
        const names: string[] = [];
        let current = byId.get(folderId);

        while (current && names.length < 20) {
            names.unshift(current.name ?? '');
            current = current.parentId ? byId.get(current.parentId) : undefined;
        }

        paths.set(folderId, [rootName, ...names].join(' › '));
    });

    return paths;
}
