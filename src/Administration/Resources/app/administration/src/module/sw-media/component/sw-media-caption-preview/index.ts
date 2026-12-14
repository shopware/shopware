import { formatCueTime, parseCaptionCues, type CaptionCue } from 'src/app/service/video-caption.service';
import template from './sw-media-caption-preview.html.twig';
import './sw-media-caption-preview.scss';

/**
 * @sw-package discovery
 *
 * Shows the text of a caption file (WebVTT) instead of a file icon, so the file can be told apart before it is linked.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['mediaService'],

    props: {
        mediaId: {
            type: String,
            required: true,
        },
    },

    data(): { cues: CaptionCue[]; isLoading: boolean; hasFailed: boolean } {
        return {
            cues: [],
            isLoading: false,
            hasFailed: false,
        };
    },

    computed: {
        summary(): string {
            const lastCue = this.cues[this.cues.length - 1];

            return this.$t(
                'sw-media.captions.preview.summary',
                { count: this.cues.length, time: formatCueTime(lastCue?.end ?? 0) },
                this.cues.length,
            );
        },
    },

    watch: {
        mediaId: {
            handler(): void {
                void this.loadCues();
            },
        },
    },

    created(): void {
        this.createdComponent();
    },

    methods: {
        createdComponent(): void {
            void this.loadCues();
        },

        async loadCues(): Promise<void> {
            const mediaId = this.mediaId;

            this.cues = [];
            this.hasFailed = false;
            this.isLoading = true;

            /**
             * The text comes from the API instead of the media URL,
             * because media can be delivered from another origin without CORS headers.
             */
            try {
                const content = (await this.mediaService.getVideoCaptionFile(mediaId)) as unknown;
                const cues = parseCaptionCues(typeof content === 'string' ? content : '');

                if (mediaId === this.mediaId) {
                    this.cues = cues;
                }
            } catch {
                if (mediaId === this.mediaId) {
                    this.hasFailed = true;
                }
            } finally {
                if (mediaId === this.mediaId) {
                    this.isLoading = false;
                }
            }
        },

        formatTime(seconds: number): string {
            return formatCueTime(seconds);
        },
    },
});
