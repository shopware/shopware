/**
 * @sw-package fundamentals@framework
 */
import template from './sw-profile-index-general.html.twig';

const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: [
        'acl',
        'userService',
        'loginService',
    ],

    data() {
        return {
            mfaState: 'unknown',
            mfaPassword: '',
            mfaBusy: false,
            mfaFailed: false,
        };
    },

    emits: [
        'new-password-change',
        'new-password-confirm-change',
        'media-upload',
        'media-remove',
        'media-open',
    ],

    props: {
        user: {
            type: Object,
            required: true,
        },
        languages: {
            type: Array,
            required: true,
        },
        newPassword: {
            type: String,
            required: false,
            default: null,
        },
        newPasswordConfirm: {
            type: String,
            required: false,
            default: null,
        },
        avatarMediaItem: {
            type: Object,
            required: false,
            default: null,
        },
        isUserLoading: {
            type: Boolean,
            required: true,
        },
        languageId: {
            type: String,
            required: false,
            default: null,
        },
        isDisabled: {
            type: Boolean,
            required: true,
        },
        userRepository: {
            type: Object,
            required: true,
        },
        timezoneOptions: {
            type: Array,
            required: true,
        },
    },

    computed: {
        ...mapPropertyErrors('user', [
            'password',
        ]),

        computedNewPassword: {
            get() {
                return this.newPassword;
            },
            set(newPassword) {
                this.$emit('new-password-change', newPassword);
            },
        },

        computedNewPasswordConfirm: {
            get() {
                return this.newPasswordConfirm;
            },
            set(newPasswordConfirm) {
                this.$emit('new-password-confirm-change', newPasswordConfirm);
            },
        },
    },

    async created() {
        try {
            const states = await this.userService.getMfaStates();
            this.mfaState = states[this.user.id] ?? 'disabled';
        } catch {
            this.mfaState = 'unknown';
        }
    },

    methods: {
        async setupMfa() {
            this.mfaBusy = true;
            this.mfaFailed = false;
            try {
                const username = Shopware.State.get('session').currentUser?.username ?? this.user.username;
                const request = this.loginService.loginByUsername(username, this.mfaPassword, true);
                this.mfaPassword = '';
                await request;
                // The password grant only resolves setup after the first code was verified.
                this.mfaState = 'enabled';
            } catch (error) {
                this.mfaFailed = error.name !== 'AbortError';
            } finally {
                this.mfaBusy = false;
            }
        },

        onUploadMedia(media) {
            this.$emit('media-upload', { targetId: media.targetId });
        },

        onDropMedia(media) {
            this.$emit('media-upload', { targetId: media.id });
        },

        onRemoveMedia() {
            this.$emit('media-remove');
        },

        onOpenMedia() {
            this.$emit('media-open');
        },
    },
};
