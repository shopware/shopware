/**
 * @sw-package discovery
 */
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import { convertSubRipFiles, saveVideoCaptions, searchUnlinkedCaptionFiles } from 'src/app/service/video-caption.service';

type StubComponent = ComponentPublicInstance<Record<string, unknown>>;

const notifySuccess = jest.fn();
const notifyError = jest.fn();

jest.mock('src/app/composables/use-notification', () => ({
    __esModule: true,
    default: () => ({ createNotificationSuccess: notifySuccess, createNotificationError: notifyError }),
}));

jest.mock('src/app/service/video-caption.service', () => ({
    ...jest.requireActual<Record<string, unknown>>('src/app/service/video-caption.service'),
    saveVideoCaptions: jest.fn(() => Promise.resolve()),
    convertSubRipFiles: jest.fn(),
    searchUnlinkedCaptionFiles: jest.fn(),
    loadFolderPaths: jest.fn(() =>
        Promise.resolve(
            new Map<string | null, string>([
                [null, 'Media'],
                ['videos', 'Media › Videos'],
            ]),
        ),
    ),
}));

type MediaStub = { id: string; fileName: string; fileExtension: string; mediaFolderId: string | null };

const libraryFiles: MediaStub[] = [
    { id: 'final-file', fileName: 'captions-final-v2', fileExtension: 'vtt', mediaFolderId: null },
    { id: 'linked-file', fileName: 'tent-setup-guide.en', fileExtension: 'vtt', mediaFolderId: 'videos' },
    { id: 'de-file', fileName: 'tent-setup-guide.de', fileExtension: 'vtt', mediaFolderId: 'videos' },
    { id: 'en-copy-file', fileName: 'tent-setup-guide-copy.en', fileExtension: 'vtt', mediaFolderId: 'videos' },
];

let library: MediaStub[] = [];
let linkedIds = new Set<string>();
let pageSize = 25;
let privileges: string[] = [];

/** Stands in for the server: filters, sorts and pages the library, then leaves linked files out of the page */
function searchLibrary(options: { extensions: string[]; page: number; term?: string; namePrefix?: string }) {
    const matching = library
        .filter((file) => options.extensions.includes(file.fileExtension))
        .filter((file) => !options.term || file.fileName.toLowerCase().includes(options.term.toLowerCase()))
        .filter((file) => !options.namePrefix || file.fileName.startsWith(options.namePrefix))
        .sort((a, b) => (a.fileName < b.fileName ? -1 : 1));
    const page = matching.slice((options.page - 1) * pageSize, options.page * pageSize);

    return Promise.resolve({
        items: page.filter((file) => !linkedIds.has(file.id)),
        hasMore: page.length === pageSize,
        hasLinked: page.some((file) => linkedIds.has(file.id)),
    });
}

const mediaRepository = {
    search: jest.fn(),
    create: jest.fn(),
    save: jest.fn(() => Promise.resolve()),
};
const mediaService = {
    addUploads: jest.fn(),
    runUploads: jest.fn(() => Promise.resolve()),
};

function translate(key: string, values?: Record<string, unknown>): string {
    return values ? `${key} ${JSON.stringify(values)}` : key;
}

async function createWrapper(existingCaptions: unknown[] = [{ mediaId: 'linked-file', language: 'en', default: true }]) {
    const wrapper = mount(await wrapTestComponent('sw-media-modal-captions-add', { sync: true }), {
        props: {
            video: {
                id: 'video',
                fileName: 'tent-setup-guide',
                fileExtension: 'mp4',
                mediaFolderId: 'videos',
                metaData: { video: { captions: existingCaptions } },
            } as never,
        },
        global: {
            mocks: { $t: translate },
            provide: {
                repositoryFactory: { create: () => mediaRepository },
                mediaService,
                acl: { can: (privilege: string) => privileges.includes(privilege) },
            },
            directives: { tooltip: {} },
            stubs: {
                'sw-modal': {
                    props: ['title'],
                    template: '<section><h2>{{ title }}</h2><slot /><footer><slot name="modal-footer" /></footer></section>',
                },
                'sw-simple-search-field': {
                    props: ['value'],
                    emits: ['search-term-change'],
                    template: '<input class="search" :value="value" />',
                },
                'mt-icon': true,
                'mt-button': {
                    props: ['disabled'],
                    emits: ['click'],
                    template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
                },
                'mt-checkbox': {
                    props: ['checked'],
                    emits: ['update:checked'],
                    template:
                        '<input type="checkbox" :checked="checked" @change="$emit(\'update:checked\', $event.target.checked)" />',
                },
                'sw-confirm-modal': {
                    props: ['title', 'text'],
                    emits: ['confirm', 'cancel', 'close'],
                    template:
                        '<div class="convert-confirm"><p>{{ text }}</p><button class="convert-yes" @click="$emit(\'confirm\')" /><button class="convert-no" @click="$emit(\'cancel\')" /></div>',
                },
                'mt-select': {
                    props: ['modelValue', 'options'],
                    emits: ['update:modelValue'],
                    template: '<div class="language-select" />',
                },
            },
        },
    });

    await flushPromises();

    return wrapper;
}

function fileNames(wrapper: VueWrapper): string[] {
    return wrapper.findAll('.sw-media-modal-captions-add__name').map((name) => name.text());
}

async function pickFile(wrapper: VueWrapper, name: string): Promise<void> {
    const row = wrapper.findAll('.sw-media-modal-captions-add__file').find((file) => file.text().includes(name));

    if (!row) {
        throw new Error(`Caption file not found: ${name}`);
    }

    await row.get('input[type="checkbox"]').setValue(true);
}

describe('module/sw-media/component/sw-media-modal-captions-add', () => {
    beforeEach(() => {
        jest.clearAllMocks();
        library = [...libraryFiles];
        linkedIds = new Set(['linked-file']);
        pageSize = 25;
        privileges = ['media.editor', 'media.creator'];
        jest.mocked(searchUnlinkedCaptionFiles).mockImplementation(searchLibrary as never);
        Shopware.Store.get('session').currentLocale = 'en-GB';
    });

    /** @characterization */
    it('should list unlinked caption files with their folder, files named after the video first', async () => {
        const wrapper = await createWrapper();

        expect(fileNames(wrapper)).toEqual([
            'tent-setup-guide-copy.en.vtt',
            'tent-setup-guide.de.vtt',
            'captions-final-v2.vtt',
        ]);
        expect(wrapper.findAll('.sw-media-modal-captions-add__path-text').map((path) => path.text())).toEqual([
            'Media › Videos',
            'Media › Videos',
            'Media',
        ]);
    });

    /** @characterization */
    it('should filter the files by the search term and explain an empty result', async () => {
        const wrapper = await createWrapper();

        wrapper.getComponent<StubComponent>('.search').vm.$emit('search-term-change', 'FINAL');
        await flushPromises();

        expect(fileNames(wrapper)).toEqual(['captions-final-v2.vtt']);

        wrapper.getComponent<StubComponent>('.search').vm.$emit('search-term-change', 'tent-setup-guide.en');
        await flushPromises();

        expect(wrapper.find('.sw-media-modal-captions-add__empty-title').text()).toBe(
            'sw-media.captions.addModal.emptySearchTitle {"term":"tent-setup-guide.en"}',
        );
        expect(wrapper.find('.sw-media-modal-captions-add__empty-description').text()).toBe(
            'sw-media.captions.addModal.emptySearchLinked',
        );
    });

    /** @characterization */
    it('should say that all caption files are linked when none is left', async () => {
        linkedIds = new Set(libraryFiles.map((file) => file.id));

        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-media-modal-captions-add__empty-title').text()).toBe(
            'sw-media.captions.addModal.emptyTitle',
        );
    });

    /**
     * The caption files are searched and paged on the server instead of loading a fixed number of them.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785250008
     */
    describe('paging', () => {
        /** @behavior */
        it('should load the next page of caption files on demand', async () => {
            pageSize = 3;

            const wrapper = await createWrapper();

            expect(fileNames(wrapper)).toEqual([
                'tent-setup-guide-copy.en.vtt',
                'tent-setup-guide.de.vtt',
                'captions-final-v2.vtt',
            ]);

            library.push({ id: 'zz-file', fileName: 'zz-last', fileExtension: 'vtt', mediaFolderId: null });

            await wrapper.find('.sw-media-modal-captions-add__load-more').trigger('click');
            await flushPromises();

            expect(searchUnlinkedCaptionFiles).toHaveBeenLastCalledWith({
                extensions: ['vtt', 'srt'],
                page: 2,
                term: '',
            });
            expect(fileNames(wrapper)).toContain('zz-last.vtt');
        });

        /** @behavior */
        it('should send the search term to the server', async () => {
            const wrapper = await createWrapper();

            wrapper.getComponent<StubComponent>('.search').vm.$emit('search-term-change', 'final');
            await flushPromises();

            expect(searchUnlinkedCaptionFiles).toHaveBeenLastCalledWith({
                extensions: ['vtt', 'srt'],
                page: 1,
                term: 'final',
            });
        });

        /** @behavior */
        it('should keep loading while a page only holds linked files', async () => {
            pageSize = 1;
            library = [
                { id: 'a-file', fileName: 'a-linked', fileExtension: 'vtt', mediaFolderId: null },
                { id: 'b-file', fileName: 'b-linked', fileExtension: 'vtt', mediaFolderId: null },
                { id: 'c-file', fileName: 'c-free', fileExtension: 'vtt', mediaFolderId: null },
            ];
            linkedIds = new Set(['a-file', 'b-file']);

            const wrapper = await createWrapper();

            expect(fileNames(wrapper)).toEqual(['c-free.vtt']);
        });
    });

    /**
     * Uploading a file and storing the WebVTT copy of a SubRip file both need the privilege to create media.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785856842
     */
    describe('without the privilege to create media', () => {
        /** @behavior */
        it('should neither offer the upload nor SubRip files', async () => {
            privileges = ['media.editor'];
            library.push({ id: 'srt-file', fileName: 'tent-setup-guide.nl', fileExtension: 'srt', mediaFolderId: null });

            const wrapper = await createWrapper();

            expect(wrapper.find('.sw-media-modal-captions-add__upload').attributes('disabled')).toBeDefined();
            expect(fileNames(wrapper)).not.toContain('tent-setup-guide.nl.srt');
            expect(searchUnlinkedCaptionFiles).toHaveBeenCalledWith({ extensions: ['vtt'], page: 1, term: '' });
        });
    });

    /** @characterization */
    it('should guess languages from the file names and only offer languages that are still free', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-media-modal-captions-add__next').attributes('disabled')).toBeDefined();

        await pickFile(wrapper, 'tent-setup-guide.de.vtt');
        await pickFile(wrapper, 'tent-setup-guide-copy.en.vtt');
        await wrapper.find('.sw-media-modal-captions-add__next').trigger('click');

        const selects = wrapper.findAllComponents<StubComponent>('.language-select');

        // The video already has English captions, so the second file gets no guess and cannot choose English or German
        expect(selects.map((select) => select.props('modelValue'))).toEqual(['de', null]);
        expect(
            (selects[1].props('options') as { value: string }[]).some((option) => ['en', 'de'].includes(option.value)),
        ).toBe(false);
        expect(wrapper.find('.sw-media-modal-captions-add__status').text()).toBe(
            'sw-media.captions.addModal.missingLanguages {"count":1}',
        );
        expect(wrapper.find('.sw-media-modal-captions-add__confirm').attributes('disabled')).toBeDefined();
    });

    /** @characterization */
    it('should append the chosen captions to the existing ones', async () => {
        const wrapper = await createWrapper();

        await pickFile(wrapper, 'tent-setup-guide.de.vtt');
        await pickFile(wrapper, 'captions-final-v2.vtt');
        await wrapper.find('.sw-media-modal-captions-add__next').trigger('click');

        wrapper.findAllComponents<StubComponent>('.language-select')[1].vm.$emit('update:modelValue', 'fr');
        await flushPromises();

        await wrapper.find('.sw-media-modal-captions-add__confirm').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('video', [
            { mediaId: 'linked-file', language: 'en', label: null, default: true },
            { mediaId: 'de-file', language: 'de', label: null, default: false },
            { mediaId: 'final-file', language: 'fr', label: null, default: false },
        ]);
        expect(notifySuccess).toHaveBeenCalledWith({
            message: 'sw-media.captions.notificationAdded {"count":2,"languages":"German, French"}',
        });
        expect(wrapper.emitted('modal-close')).toHaveLength(1);
    });

    /**
     * A default caption switches captions on when the video starts, which is the decision of the merchant.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4786175850
     */
    it('should not make an added caption the default of a video without captions', async () => {
        const wrapper = await createWrapper([]);

        await pickFile(wrapper, 'tent-setup-guide.de.vtt');
        await wrapper.find('.sw-media-modal-captions-add__next').trigger('click');
        await wrapper.find('.sw-media-modal-captions-add__confirm').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('video', [
            { mediaId: 'de-file', language: 'de', label: null, default: false },
        ]);
    });

    describe('SubRip files', () => {
        const subRipFile = {
            id: 'srt-file',
            fileName: 'tent-setup-guide.nl',
            fileExtension: 'srt',
            mediaFolderId: 'videos',
        };

        async function createWrapperWithSubRipFilePicked() {
            library.push(subRipFile);

            const wrapper = await createWrapper();

            await pickFile(wrapper, 'tent-setup-guide.nl.srt');
            await wrapper.find('.sw-media-modal-captions-add__next').trigger('click');
            await wrapper.find('.sw-media-modal-captions-add__confirm').trigger('click');
            await flushPromises();

            return wrapper;
        }

        /** @characterization */
        it('should ask before a SubRip file is converted and name the file', async () => {
            const wrapper = await createWrapperWithSubRipFilePicked();

            expect(wrapper.find('.convert-confirm').text()).toBe(
                'sw-media.captions.convert.text {"names":"tent-setup-guide.nl.srt"}',
            );
            expect(convertSubRipFiles).not.toHaveBeenCalled();
            expect(saveVideoCaptions).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('should link the WebVTT copy after the merchant agreed', async () => {
            jest.mocked(convertSubRipFiles).mockResolvedValue(new Map([['srt-file', 'converted-file']]));

            const wrapper = await createWrapperWithSubRipFilePicked();

            await wrapper.find('.convert-yes').trigger('click');
            await flushPromises();

            expect(convertSubRipFiles).toHaveBeenCalledWith(['srt-file']);
            expect(saveVideoCaptions).toHaveBeenCalledWith('video', [
                { mediaId: 'linked-file', language: 'en', label: null, default: true },
                { mediaId: 'converted-file', language: 'nl', label: null, default: false },
            ]);
            expect(wrapper.emitted('modal-close')).toHaveLength(1);
        });

        /** @characterization */
        it('should link nothing when the merchant declines', async () => {
            const wrapper = await createWrapperWithSubRipFilePicked();

            await wrapper.find('.convert-no').trigger('click');
            await flushPromises();

            expect(wrapper.find('.convert-confirm').exists()).toBe(false);
            expect(convertSubRipFiles).not.toHaveBeenCalled();
            expect(saveVideoCaptions).not.toHaveBeenCalled();
            expect(wrapper.emitted('modal-close')).toBeUndefined();
        });

        /** @characterization */
        it('should report a failed conversion and link nothing', async () => {
            jest.mocked(convertSubRipFiles).mockRejectedValue(new Error('failed'));

            const wrapper = await createWrapperWithSubRipFilePicked();

            await wrapper.find('.convert-yes').trigger('click');
            await flushPromises();

            expect(notifyError).toHaveBeenCalledWith({ message: 'sw-media.captions.convert.error' });
            expect(saveVideoCaptions).not.toHaveBeenCalled();
        });
    });

    /** @characterization */
    it('should keep the modal open and report when saving fails', async () => {
        jest.mocked(saveVideoCaptions).mockRejectedValueOnce(new Error('failed'));

        const wrapper = await createWrapper();

        await pickFile(wrapper, 'tent-setup-guide.de.vtt');
        await wrapper.find('.sw-media-modal-captions-add__next').trigger('click');
        await wrapper.find('.sw-media-modal-captions-add__confirm').trigger('click');
        await flushPromises();

        expect(notifyError).toHaveBeenCalledWith({ message: 'sw-media.captions.notificationSaveError' });
        expect(wrapper.emitted('modal-close')).toBeUndefined();
    });

    /** @characterization */
    it('should upload caption files into the folder of the video and select them', async () => {
        const uploaded = {
            id: 'uploaded-file',
            fileName: 'tent-setup-guide.nl',
            fileExtension: 'vtt',
            mediaFolderId: 'videos',
            hasFile: true,
        };
        const target: Record<string, unknown> = { id: 'uploaded-file' };

        mediaRepository.create.mockReturnValue(target);

        const wrapper = await createWrapper();
        const input = wrapper.find<HTMLInputElement>('.sw-media-modal-captions-add__file-input');

        mediaRepository.search.mockResolvedValue({ get: () => uploaded });

        Object.defineProperty(input.element, 'files', {
            value: [new File(['WEBVTT'], 'tent-setup-guide.nl.vtt', { type: 'text/vtt' })],
        });
        await input.trigger('change');
        await flushPromises();

        expect(target.mediaFolderId).toBe('videos');
        expect(mediaRepository.save).toHaveBeenCalledWith(target, Shopware.Context.api);
        expect(mediaService.addUploads).toHaveBeenCalledWith('sw-media-modal-captions-add', [
            expect.objectContaining({ targetId: 'uploaded-file', fileName: 'tent-setup-guide.nl', extension: 'vtt' }),
        ]);
        expect(fileNames(wrapper)[0]).toBe('tent-setup-guide.nl.vtt');
        expect(wrapper.find('.sw-media-modal-captions-add__file.is--selected').text()).toContain('tent-setup-guide.nl.vtt');
    });

    /** @characterization */
    it('should reject files that are neither WebVTT nor SubRip', async () => {
        const wrapper = await createWrapper();
        const input = wrapper.find<HTMLInputElement>('.sw-media-modal-captions-add__file-input');

        Object.defineProperty(input.element, 'files', {
            value: [new File(['1'], 'small-en.ass', { type: 'text/plain' })],
        });
        await input.trigger('change');
        await flushPromises();

        expect(notifyError).toHaveBeenCalledWith({
            message: 'sw-media.captions.addModal.unsupportedFormat {"name":"small-en.ass"}',
        });
        expect(mediaRepository.save).not.toHaveBeenCalled();
    });
});
