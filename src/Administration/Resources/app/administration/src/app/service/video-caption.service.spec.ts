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
    parseCaptionCues,
    saveVideoCaptions,
    sortVideoCaptions,
} from './video-caption.service';

const search = jest.fn();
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
    it('should collect the ids of all linked caption files', async () => {
        search.mockResolvedValue([
            video('first', [
                { mediaId: 'en-file', language: 'en' },
                { mediaId: 'de-file', language: 'de' },
            ]),
            video('second', [{ mediaId: 'fr-file', language: 'fr' }]),
        ]);

        await expect(findLinkedCaptionIds()).resolves.toEqual(new Set(['en-file', 'de-file', 'fr-file']));
    });

    /** @characterization */
    it('should build folder paths from the root down', async () => {
        search.mockResolvedValue([
            { id: 'product', name: 'Product Media', parentId: null },
            { id: 'videos', name: 'Videos', parentId: 'product' },
        ]);

        const paths = await loadFolderPaths('Media');

        expect(paths.get(null)).toBe('Media');
        expect(paths.get('product')).toBe('Media › Product Media');
        expect(paths.get('videos')).toBe('Media › Product Media › Videos');
    });
});
