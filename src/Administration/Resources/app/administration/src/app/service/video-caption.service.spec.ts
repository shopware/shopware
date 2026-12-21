/**
 * @sw-package discovery
 */
import {
    convertSubRipFiles,
    findLinkedCaptionIds,
    findLinkedVideo,
    formatCueTime,
    getLanguageName,
    getLanguageOptions,
    getVideoCaptions,
    guessLanguage,
    isCaptionFile,
    isSubRipFile,
    loadFolderPaths,
    findVideosNamedLike,
    parseCaptionCues,
    saveVideoCaptions,
    searchUnlinkedCaptionFiles,
    searchVideos,
    sortVideoCaptions,
} from './video-caption.service';

type SearchedCriteria = { page: number; limit: number; filters: unknown[]; ids: string[] };

const search = jest.fn<Promise<unknown[]>, [SearchedCriteria]>();
const assignVideoCaptions = jest.fn(() => Promise.resolve());
const convertCaptionFile = jest.fn();

function video(id: string, captions: unknown) {
    return { id, mimeType: 'video/mp4', metaData: { video: { captions } } };
}

describe('src/app/service/video-caption.service', () => {
    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- registers a test double, not a feature
        Shopware.Service().register('mediaService', () => ({ assignVideoCaptions, convertCaptionFile }) as never);
    });

    beforeEach(() => {
        search.mockReset();
        assignVideoCaptions.mockClear();

        jest.spyOn(Shopware.Service('repositoryFactory'), 'create').mockReturnValue({ search } as never);
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('should recognize caption files by extension or mime type', () => {
        expect(isCaptionFile({ fileExtension: 'VTT', mimeType: 'text/plain' })).toBe(true);
        expect(isCaptionFile({ fileExtension: 'txt', mimeType: 'text/vtt' })).toBe(true);
        expect(isCaptionFile({ fileExtension: 'srt', mimeType: 'text/plain' })).toBe(false);
        expect(isCaptionFile(null)).toBe(false);
    });

    /** @characterization */
    it('should recognize SubRip files by their extension', () => {
        expect(isSubRipFile({ fileExtension: 'SRT' })).toBe(true);
        expect(isSubRipFile({ fileExtension: 'vtt' })).toBe(false);
        expect(isSubRipFile(null)).toBe(false);
    });

    /** @characterization */
    it('should convert SubRip files one after the other and return the copies by their source', async () => {
        convertCaptionFile.mockImplementation((mediaId: string) => Promise.resolve({ mediaId: `${mediaId}-as-vtt` }));

        const converted = await convertSubRipFiles(['first', 'second']);

        expect(convertCaptionFile.mock.calls).toEqual([['first'], ['second']]);
        expect(converted).toEqual(
            new Map([
                ['first', 'first-as-vtt'],
                ['second', 'second-as-vtt'],
            ]),
        );
    });

    /** @characterization */
    it('should read the captions of a video and skip malformed entries', () => {
        const captions = getVideoCaptions(
            video('video', [
                { mediaId: 'en-file', language: 'en', label: '', default: true },
                { mediaId: 'de-file', language: 'de', label: 'Deutsch' },
                { language: 'fr' },
                'broken',
            ]),
        );

        expect(captions).toEqual([
            { mediaId: 'en-file', language: 'en', label: null, default: true },
            { mediaId: 'de-file', language: 'de', label: 'Deutsch', default: false },
        ]);
        expect(getVideoCaptions({ metaData: null })).toEqual([]);
        expect(getVideoCaptions({ metaData: { video: { captions: 'broken' } } })).toEqual([]);
    });

    /** @characterization */
    it('should put the default caption first and keep the order of the others', () => {
        const sorted = sortVideoCaptions([
            { mediaId: 'en-file', language: 'en', label: null, default: false },
            { mediaId: 'de-file', language: 'de', label: null, default: true },
            { mediaId: 'fr-file', language: 'fr', label: null, default: false },
        ]);

        expect(sorted.map((caption) => caption.mediaId)).toEqual(['de-file', 'en-file', 'fr-file']);
    });

    /** @characterization */
    it('should name languages in the given locale and fall back to the code', () => {
        expect(getLanguageName('de', 'en-GB')).toBe('German');
        expect(getLanguageName('de', 'de-DE')).toBe('Deutsch');
        expect(getLanguageName('fr', 'fr-FR')).toBe('Français');
        expect(getLanguageName('not a language tag', 'en-GB')).toBe('not a language tag');
    });

    /** @characterization */
    it('should offer the languages sorted by their name', () => {
        const options = getLanguageOptions('en-GB');
        const labels = options.map((option) => option.label);

        expect(options).toContainEqual({ id: 'de', value: 'de', label: 'German' });
        expect(labels).toEqual([...labels].sort((a, b) => a.localeCompare(b, 'en-GB')));
    });

    /** @characterization */
    it.each([
        ['tent-setup-guide.de', 'de'],
        ['sintel_EN', 'en'],
        ['brand-story-fr', 'fr'],
        ['captions-final-v2', null],
        ['trailer.xx', null],
    ])('should guess the language of "%s" as %s', (fileName, expected) => {
        expect(guessLanguage(fileName)).toBe(expected);
    });

    /** @characterization */
    it('should parse the cues of a WebVTT file', () => {
        const cues = parseCaptionCues(
            [
                'WEBVTT',
                '',
                'NOTE a comment',
                '',
                '1',
                '00:00:00.500 --> 00:00:03.500 line:10%',
                '<v Guide>Pitch the <b>tent</b>.</v>',
                '',
                '01:02.000 --> 01:04.250',
                'Two',
                'lines',
                '',
            ].join('\r\n'),
        );

        expect(cues).toEqual([
            { start: 0.5, end: 3.5, text: 'Pitch the tent.' },
            { start: 62, end: 64.25, text: 'Two\nlines' },
        ]);
    });

    /** @characterization */
    it('should show escaped characters of a cue as text', () => {
        const cues = parseCaptionCues('WEBVTT\n\n00:00.000 --> 00:02.000\n<i>Tom</i> &amp; Jerry: 3 &lt; 5, a --&gt; b');

        expect(cues[0].text).toBe('Tom & Jerry: 3 < 5, a --> b');
    });

    /** @characterization */
    it('should drop cues with unreadable timestamps', () => {
        expect(parseCaptionCues('NOT A WEBVTT HEADER\n\n00:00:xx.000 --> nope\nBroken cue')).toEqual([]);
        expect(parseCaptionCues('')).toEqual([]);
    });

    /** @characterization */
    it('should format cue times as minutes and seconds', () => {
        expect(formatCueTime(4.3)).toBe('0:04');
        expect(formatCueTime(159.9)).toBe('2:39');
    });

    /** @characterization */
    it('should save the captions and tell the media library to refresh the video', async () => {
        const emit = jest.spyOn(Shopware.Utils.EventBus, 'emit');
        const captions = [{ mediaId: 'en-file', language: 'en', label: null, default: true }];

        await saveVideoCaptions('video-id', captions);

        expect(assignVideoCaptions).toHaveBeenCalledWith('video-id', captions);
        expect(emit).toHaveBeenCalledWith('sw-media-library-item-updated', 'video-id');
    });

    /** @characterization */
    it('should find the video a caption file is linked to', async () => {
        const linkedVideo = video('linked', [{ mediaId: 'en-file', language: 'en', default: true }]);

        // The search matches the id anywhere in the meta data, so a cover reference has to be ruled out
        search.mockResolvedValue([
            { id: 'cover-only', mimeType: 'video/mp4', metaData: { video: { coverMediaId: 'en-file' } } },
            linkedVideo,
        ]);

        await expect(findLinkedVideo('en-file')).resolves.toEqual({
            video: linkedVideo,
            caption: { mediaId: 'en-file', language: 'en', label: null, default: true },
        });

        search.mockResolvedValue([]);

        await expect(findLinkedVideo('en-file')).resolves.toBeNull();
    });

    /** @characterization */
    it('should tell which of the given media are linked as caption files', async () => {
        search.mockResolvedValue([
            video('first', [
                { mediaId: 'en-file', language: 'en' },
                { mediaId: 'de-file', language: 'de' },
            ]),
            { id: 'cover-only', mimeType: 'video/mp4', metaData: { video: { coverMediaId: 'fr-file' } } },
        ]);

        await expect(findLinkedCaptionIds(['en-file', 'fr-file'])).resolves.toEqual(new Set(['en-file']));
        await expect(findLinkedCaptionIds([])).resolves.toEqual(new Set());
        expect(search).toHaveBeenCalledTimes(1);
    });

    /**
     * Only a prefix match can use the mime type index, a contains match reads the whole media table.
     * @characterization
     */
    it.each([
        ['findLinkedVideo', () => findLinkedVideo('en-file')],
        ['findLinkedCaptionIds', () => findLinkedCaptionIds(['en-file'])],
        ['searchVideos', () => searchVideos('', 1)],
        ['findVideosNamedLike', () => findVideosNamedLike('tent')],
    ])('should match videos by the start of their mime type in %s', async (_name, searchForVideos) => {
        search.mockResolvedValue([]);

        await searchForVideos();

        expect(search.mock.calls[0][0].filters).toContainEqual({ type: 'prefix', field: 'mimeType', value: 'video/' });
    });

    /**
     * Videos, caption files and folders are searched and paged on the server instead of loading a fixed number.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785250008
     */
    describe('searching on the server', () => {
        /** @behavior */
        it('should read every page of the videos that mention a caption file', async () => {
            const page = Array.from({ length: 25 }, (_, index) => video(`other-${index}`, []));
            const linkedVideo = video('linked', [{ mediaId: 'en-file', language: 'en' }]);

            search.mockResolvedValueOnce(page).mockResolvedValueOnce([linkedVideo]);

            await expect(findLinkedVideo('en-file')).resolves.toEqual(expect.objectContaining({ video: linkedVideo }));
            expect(search).toHaveBeenCalledTimes(2);
        });

        /** @behavior */
        it('should search one page of videos by the term', async () => {
            const videos = Array.from({ length: 25 }, (_, index) => video(`video-${index}`, []));

            search.mockResolvedValue(videos);

            await expect(searchVideos('tent', 2)).resolves.toEqual({ items: videos, hasMore: true });

            const criteria = search.mock.calls[0][0];

            expect(criteria.page).toBe(2);
            expect(criteria.limit).toBe(25);
            expect(criteria.filters).toContainEqual({ type: 'contains', field: 'fileName', value: 'tent' });
        });

        /** @behavior */
        it('should find the videos a caption file is named after', async () => {
            search.mockResolvedValue([]);

            await findVideosNamedLike('tent-setup.de');

            const criteria = search.mock.calls[0][0];

            expect(criteria.filters).toContainEqual({
                type: 'equalsAny',
                field: 'fileName',
                value: 'tent|tent-setup|tent-setup.de',
            });

            await expect(findVideosNamedLike('')).resolves.toEqual([]);
            expect(search).toHaveBeenCalledTimes(1);
        });

        /** @behavior */
        it('should leave linked files out of a page of caption files', async () => {
            search
                .mockResolvedValueOnce([
                    { id: 'en-file', fileName: 'tent.en', fileExtension: 'vtt' },
                    { id: 'de-file', fileName: 'tent.de', fileExtension: 'vtt' },
                ])
                .mockResolvedValueOnce([video('linked', [{ mediaId: 'en-file', language: 'en' }])]);

            const page = await searchUnlinkedCaptionFiles({ extensions: ['vtt'], page: 1, term: 'tent', namePrefix: 'te' });

            expect(page.items.map((file) => file.id)).toEqual(['de-file']);
            expect(page.hasMore).toBe(false);
            expect(page.hasLinked).toBe(true);

            const criteria = search.mock.calls[0][0];

            expect(criteria.filters).toContainEqual({ type: 'equalsAny', field: 'fileExtension', value: 'vtt' });
            expect(criteria.filters).toContainEqual({ type: 'contains', field: 'fileName', value: 'tent' });
            expect(criteria.filters).toContainEqual({ type: 'prefix', field: 'fileName', value: 'te' });
        });

        /** @behavior */
        it('should build folder paths from the root down and only read the folders it needs', async () => {
            search
                .mockResolvedValueOnce([{ id: 'videos', name: 'Videos', parentId: 'product' }])
                .mockResolvedValueOnce([{ id: 'product', name: 'Product Media', parentId: null }]);

            const paths = await loadFolderPaths(['videos', null, 'videos'], 'Media');

            expect(paths.get(null)).toBe('Media');
            expect(paths.get('videos')).toBe('Media › Product Media › Videos');
            expect(search.mock.calls[0][0].ids).toEqual(['videos']);
            expect(search.mock.calls[1][0].ids).toEqual(['product']);
            expect(search).toHaveBeenCalledTimes(2);
        });
    });
});
