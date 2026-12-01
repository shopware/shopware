import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import {
    findLinkedCaptionIds,
    getLanguageName,
    getLanguageOptions,
    getVideoCaptions,
    guessLanguage,
    convertSubRipFiles,
    isCaptionFile,
    isSubRipFile,
    loadFolderPaths,
    saveVideoCaptions,
    type CaptionLanguageOption,
    type VideoCaption,
} from 'src/app/service/video-caption.service';
import template from './sw-media-modal-captions-add.html.twig';
import './sw-media-modal-captions-add.scss';

const { Criteria } = Shopware.Data;
const { fileReader } = Shopware.Utils;

const FILE_LIMIT = 500;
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

    inject: ['repositoryFactory', 'mediaService'],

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
        folderPaths: Map<string | null, string>;
        hasLinkedFiles: boolean;
        selectedIds: string[];
        uploadedIds: string[];
        languages: Record<string, string | null>;
        isLoading: boolean;
        isSaving: boolean;
        showConvertConfirm: boolean;
    } {
        return {
            step: 'files',
            term: '',
            files: [],
            folderPaths: new Map(),
            hasLinkedFiles: false,
            selectedIds: [],
            uploadedIds: [],
            languages: {},
            isLoading: false,
            isSaving: false,
            showConvertConfirm: false,
        };
    },

    computed: {
        mediaRepository() {
            return this.repositoryFactory.create('media');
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
            const videoName = this.video.fileName ?? '';
            const rank = (file: Entity<'media'>): number => {
                if (this.uploadedIds.includes(file.id)) {
                    return 0;
                }

                return videoName !== '' && (file.fileName ?? '').startsWith(videoName) ? 1 : 2;
            };

            return this.files
                .filter((file) => this.fullName(file).toLowerCase().includes(term))
                .sort((a, b) => rank(a) - rank(b) || this.fullName(a).localeCompare(this.fullName(b)));
        },

        selectedFiles(): Entity<'media'>[] {
            return this.selectedIds
                .map((id) => this.files.find((file) => file.id === id))
                .filter((file): file is Entity<'media'> => !!file);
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

        async loadFiles(): Promise<void> {
            this.isLoading = true;

            const criteria = new Criteria(1, FILE_LIMIT);
            criteria.addFilter(Criteria.equalsAny('fileExtension', ['vtt', 'srt']));
            criteria.addSorting(Criteria.sort('fileName', 'ASC'));

            try {
                const [files, linkedIds, folderPaths] = await Promise.all([
                    this.mediaRepository.search(criteria, Shopware.Context.api),
                    findLinkedCaptionIds(),
                    loadFolderPaths(this.$t('sw-media.index.rootFolderName')),
                ]);

                this.files = files.filter((file) => !linkedIds.has(file.id));
                this.hasLinkedFiles = linkedIds.size > 0;
                this.folderPaths = folderPaths;
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationLoadError'),
                });
            } finally {
                this.isLoading = false;
            }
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
                this.selectedIds = this.selectedIds.filter((id) => id !== file.id);
                delete this.languages[file.id];

                return;
            }

            const guess = guessLanguage(file.fileName ?? '');

            this.selectedIds = [...this.selectedIds, file.id];
            this.languages[file.id] = guess && !this.takenLanguages(file.id).has(guess) ? guess : null;
        },

        onSearchTermChange(term: string): void {
            this.term = term;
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
            this.term = '';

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

                    this.files = [media, ...this.files];
                    this.uploadedIds = [media.id, ...this.uploadedIds];
                    this.toggleFile(media);
                });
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
            const added: VideoCaption[] = this.selectedIds.map((mediaId, index) => ({
                mediaId: convertedIds.get(mediaId) ?? mediaId,
                language: this.languages[mediaId] as string,
                label: null,
                default: this.existingCaptions.length === 0 && index === 0,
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
