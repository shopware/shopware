import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import {
    getLanguageName,
    getLanguageOptions,
    getVideoCaptions,
    guessLanguage,
    convertSubRipFiles,
    isCaptionFile,
    isSubRipFile,
    loadFolderPaths,
    saveVideoCaptions,
    searchUnlinkedCaptionFiles,
    type CaptionLanguageOption,
    type VideoCaption,
} from 'src/app/service/video-caption.service';
import template from './sw-media-modal-captions-add.html.twig';
import './sw-media-modal-captions-add.scss';

const { Criteria } = Shopware.Data;
const { fileReader } = Shopware.Utils;

const UPLOAD_TAG = 'sw-media-modal-captions-add';

type Step = 'files' | 'languages';

/**
 * @sw-package discovery
 *
 * Adds caption files to a video in two steps: pick unlinked caption files from the media library (or upload them),
 * then choose the language of each.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['repositoryFactory', 'mediaService', 'acl'],

    emits: ['modal-close'],

    props: {
        video: {
            type: Object as PropType<Entity<'media'>>,
            required: true,
        },
    },

    data(): {
        step: Step;
        term: string;
        files: Entity<'media'>[];
        suggestedFiles: Entity<'media'>[];
        uploadedFiles: Entity<'media'>[];
        selectedFiles: Entity<'media'>[];
        page: number;
        hasMore: boolean;
        folderPaths: Map<string | null, string>;
        hasLinkedFiles: boolean;
        languages: Record<string, string | null>;
        isLoading: boolean;
        isLoadingMore: boolean;
        isSaving: boolean;
        showConvertConfirm: boolean;
    } {
        return {
            step: 'files',
            term: '',
            files: [],
            suggestedFiles: [],
            uploadedFiles: [],
            selectedFiles: [],
            page: 1,
            hasMore: false,
            folderPaths: new Map(),
            hasLinkedFiles: false,
            languages: {},
            isLoading: false,
            isLoadingMore: false,
            isSaving: false,
            showConvertConfirm: false,
        };
    },

    computed: {
        mediaRepository() {
            return this.repositoryFactory.create('media');
        },

        // Uploading a file and storing the WebVTT copy of a SubRip file both create media
        canCreate(): boolean {
            return this.acl.can('media.creator');
        },

        fileExtensions(): string[] {
            return this.canCreate ? ['vtt', 'srt'] : ['vtt'];
        },

        selectedIds(): string[] {
            return this.selectedFiles.map((file) => file.id);
        },

        locale(): string {
            return Shopware.Store.get('session').currentLocale ?? 'en-GB';
        },

        languageOptions(): CaptionLanguageOption[] {
            return getLanguageOptions(this.locale);
        },

        existingCaptions(): VideoCaption[] {
            return getVideoCaptions(this.video);
        },

        title(): string {
            return this.step === 'files'
                ? this.$t('sw-media.captions.addModal.titleFiles')
                : this.$t('sw-media.captions.addModal.titleLanguages');
        },

        // Uploaded files first, then files named after the video, then by name
        visibleFiles(): Entity<'media'>[] {
            const term = this.term.trim().toLowerCase();
            const uploadedFiles = this.uploadedFiles.filter((file) => this.fullName(file).toLowerCase().includes(term));
            const firstIds = [...uploadedFiles, ...this.suggestedFiles].map((file) => file.id);

            return [
                ...uploadedFiles,
                ...this.suggestedFiles.filter((file) => !uploadedFiles.includes(file)),
                ...this.files.filter((file) => !firstIds.includes(file.id)),
            ];
        },

        selectedSubRipFiles(): Entity<'media'>[] {
            return this.selectedFiles.filter((file) => isSubRipFile(file));
        },

        convertConfirmText(): string {
            return this.$t(
                'sw-media.captions.convert.text',
                { names: this.selectedSubRipFiles.map((file) => this.fullName(file)).join(', ') },
                this.selectedSubRipFiles.length,
            );
        },

        missingLanguageCount(): number {
            return this.selectedIds.filter((id) => !this.languages[id]).length;
        },

        canAdd(): boolean {
            return this.selectedIds.length > 0 && this.missingLanguageCount === 0 && !this.isSaving;
        },

        addLabel(): string {
            return this.$t(
                'sw-media.captions.addModal.buttonAdd',
                { count: this.selectedIds.length },
                this.selectedIds.length,
            );
        },

        emptyDescription(): string {
            if (this.term.trim() === '') {
                return this.$t('sw-media.captions.addModal.emptyDescription');
            }

            return this.hasLinkedFiles
                ? this.$t('sw-media.captions.addModal.emptySearchLinked')
                : this.$t('sw-media.captions.addModal.emptySearchDescription');
        },

        emptyTitle(): string {
            return this.term.trim() === ''
                ? this.$t('sw-media.captions.addModal.emptyTitle')
                : this.$t('sw-media.captions.addModal.emptySearchTitle', { term: this.term.trim() });
        },
    },

    created(): void {
        this.createdComponent();
    },

    methods: {
        createdComponent(): void {
            void this.loadFiles();
        },

        /** Loads the first page for the current search term, a newer search discards the result */
        async loadFiles(): Promise<void> {
            const term = this.term.trim();
            const videoName = this.video.fileName ?? '';

            this.isLoading = true;

            try {
                const [page, suggested] = await Promise.all([
                    searchUnlinkedCaptionFiles({ extensions: this.fileExtensions, page: 1, term }),
                    term === '' && videoName !== ''
                        ? searchUnlinkedCaptionFiles({ extensions: this.fileExtensions, page: 1, namePrefix: videoName })
                        : Promise.resolve({ items: [], hasMore: false, hasLinked: false }),
                ]);

                if (term !== this.term.trim()) {
                    return;
                }

                this.files = page.items;
                this.suggestedFiles = suggested.items;
                this.page = 1;
                this.hasMore = page.hasMore;
                this.hasLinkedFiles = page.hasLinked || suggested.hasLinked;

                await this.loadFolderPathsOf([...suggested.items, ...page.items]);
                await this.loadUntilFilesAreVisible(term);
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationLoadError'),
                });
            } finally {
                if (term === this.term.trim()) {
                    this.isLoading = false;
                }
            }
        },

        async loadMoreFiles(): Promise<void> {
            const term = this.term.trim();

            this.isLoadingMore = true;

            try {
                await this.loadNextPage(term);
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationLoadError'),
                });
            } finally {
                this.isLoadingMore = false;
            }
        },

        async loadNextPage(term: string): Promise<void> {
            const page = await searchUnlinkedCaptionFiles({
                extensions: this.fileExtensions,
                page: this.page + 1,
                term,
            });

            if (term !== this.term.trim()) {
                return;
            }

            this.files = [...this.files, ...page.items];
            this.page += 1;
            this.hasMore = page.hasMore;
            this.hasLinkedFiles = this.hasLinkedFiles || page.hasLinked;

            await this.loadFolderPathsOf(page.items);
        },

        /** A page can consist of linked files only, which are not shown, so the list would look empty */
        async loadUntilFilesAreVisible(term: string): Promise<void> {
            while (this.visibleFiles.length === 0 && this.hasMore && term === this.term.trim()) {
                await this.loadNextPage(term);
            }
        },

        async loadFolderPathsOf(files: Entity<'media'>[]): Promise<void> {
            const folderPaths = await loadFolderPaths(
                files.map((file) => file.mediaFolderId),
                this.$t('sw-media.index.rootFolderName'),
            );

            this.folderPaths = new Map([...this.folderPaths, ...folderPaths]);
        },

        fullName(file: Entity<'media'>): string {
            return `${file.fileName ?? ''}.${file.fileExtension ?? ''}`;
        },

        folderPath(file: Entity<'media'>): string {
            return this.folderPaths.get(file.mediaFolderId ?? null) ?? '';
        },

        isSelected(file: Entity<'media'>): boolean {
            return this.selectedIds.includes(file.id);
        },

        /** Languages the video already has, plus those chosen for the other selected files */
        takenLanguages(fileId: string): Set<string> {
            const taken = new Set(this.existingCaptions.map((caption) => caption.language));

            this.selectedIds.forEach((id) => {
                const language = this.languages[id];

                if (id !== fileId && language) {
                    taken.add(language);
                }
            });

            return taken;
        },

        languageOptionsFor(fileId: string): CaptionLanguageOption[] {
            const taken = this.takenLanguages(fileId);

            return this.languageOptions.filter((option) => !taken.has(option.value));
        },

        toggleFile(file: Entity<'media'>): void {
            if (this.isSelected(file)) {
                this.selectedFiles = this.selectedFiles.filter((selected) => selected.id !== file.id);
                delete this.languages[file.id];

                return;
            }

            const guess = guessLanguage(file.fileName ?? '');

            this.selectedFiles = [...this.selectedFiles, file];
            this.languages[file.id] = guess && !this.takenLanguages(file.id).has(guess) ? guess : null;
        },

        onSearchTermChange(term: string): void {
            this.term = term;

            void this.loadFiles();
        },

        onLanguageChange(fileId: string, language: string | null): void {
            this.languages[fileId] = language;
        },

        openFileDialog(): void {
            (this.$refs.fileInput as HTMLInputElement).click();
        },

        async onFilesPicked(event: Event): Promise<void> {
            const input = event.target as HTMLInputElement;
            const pickedFiles = Array.from(input.files ?? []);

            input.value = '';

            await this.uploadFiles(pickedFiles);
        },

        async uploadFiles(pickedFiles: File[]): Promise<void> {
            if (!this.canCreate) {
                return;
            }

            const captionFiles = pickedFiles.filter((file) => {
                if (/\.(vtt|srt)$/i.test(file.name)) {
                    return true;
                }

                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.addModal.unsupportedFormat', { name: file.name }),
                });

                return false;
            });

            if (captionFiles.length === 0) {
                return;
            }

            this.isLoading = true;

            try {
                const targets = captionFiles.map((file) => {
                    const target = this.mediaRepository.create();
                    target.mediaFolderId = this.video.mediaFolderId;

                    return { file, target };
                });

                await Promise.all(targets.map(({ target }) => this.mediaRepository.save(target, Shopware.Context.api)));

                this.mediaService.addUploads(
                    UPLOAD_TAG,
                    targets.map(({ file, target }) => ({
                        src: file,
                        targetId: target.id,
                        ...fileReader.getNameAndExtensionFromFile(file),
                    })),
                );
                await this.mediaService.runUploads(UPLOAD_TAG);

                const criteria = new Criteria(1, targets.length);
                criteria.setIds(targets.map(({ target }) => target.id));

                const uploaded = await this.mediaRepository.search(criteria, Shopware.Context.api);

                targets.forEach(({ file, target }) => {
                    const media = uploaded.get(target.id);

                    if (!media?.hasFile || (!isCaptionFile(media) && !isSubRipFile(media))) {
                        useNotification().createNotificationError({
                            message: this.$t('sw-media.captions.addModal.uploadError', { name: file.name }),
                        });

                        return;
                    }

                    this.uploadedFiles = [media, ...this.uploadedFiles];
                    this.toggleFile(media);
                });

                await this.loadFolderPathsOf(this.uploadedFiles);

                // Uploaded files are listed first, which a search term would hide
                if (this.term.trim() !== '') {
                    this.term = '';

                    await this.loadFiles();
                }
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.addModal.uploadFailed'),
                });
            } finally {
                this.isLoading = false;
            }
        },

        showLanguages(): void {
            this.step = 'languages';
        },

        showFiles(): void {
            this.step = 'files';
        },

        closeModal(): void {
            this.$emit('modal-close');
        },

        /** SubRip files are only linked as a WebVTT copy, so the merchant is asked before one is created */
        async addCaptions(): Promise<void> {
            if (!this.canAdd) {
                return;
            }

            if (this.selectedSubRipFiles.length > 0) {
                this.showConvertConfirm = true;

                return;
            }

            await this.saveCaptions(new Map());
        },

        onCancelConvert(): void {
            this.showConvertConfirm = false;
        },

        async onConfirmConvert(): Promise<void> {
            this.showConvertConfirm = false;
            this.isSaving = true;

            let convertedIds: Map<string, string>;

            try {
                convertedIds = await convertSubRipFiles(this.selectedSubRipFiles.map((file) => file.id));
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.convert.error'),
                });
                this.isSaving = false;

                return;
            }

            await this.saveCaptions(convertedIds);
        },

        async saveCaptions(convertedIds: Map<string, string>): Promise<void> {
            const added: VideoCaption[] = this.selectedIds.map((mediaId) => ({
                mediaId: convertedIds.get(mediaId) ?? mediaId,
                language: this.languages[mediaId] as string,
                label: null,
                default: false,
            }));

            this.isSaving = true;

            try {
                await saveVideoCaptions(this.video.id, [...this.existingCaptions, ...added]);

                useNotification().createNotificationSuccess({
                    message: this.$t(
                        'sw-media.captions.notificationAdded',
                        {
                            count: added.length,
                            languages: added.map((caption) => getLanguageName(caption.language, this.locale)).join(', '),
                        },
                        added.length,
                    ),
                });

                this.closeModal();
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationSaveError'),
                });
            } finally {
                this.isSaving = false;
            }
        },
    },
});
