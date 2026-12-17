/**
 * @sw-package fundamentals@framework
 */
import template from './sw-profile-index-general.html.twig';
import './sw-profile-index-general.scss';

const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'acl',
        'ssoSettingsService',
        'userService',
        'loginService',
    ],

    emits: [
        'new-password-change',
        'new-password-confirm-change',
        'user-theme-change',
        'user-module-icon-colors-change',
        'media-upload',
        'media-remove',
        'media-open',
    ],

    created() {
        this.ssoSettingsService.isSso().then((isSso) => {
            this.showPasswordChangeCard = !isSso.isSso;
        });
        this.loginService
            .getLoginTemplateConfig()
            .then(({ useDefault }) => {
                this.showLocalMfa = useDefault;
                if (this.showLocalMfa) {
                    this.userService
                        .getMfaStates()
                        .then((states) => {
                            this.mfaState = states[this.user.id] ?? 'disabled';
                        })
                        .catch(() => {
                            this.mfaState = 'unknown';
                        });
                }
            })
            .catch(() => {
                this.showLocalMfa = false;
            });
    },

    data() {
        return {
            showPasswordChangeCard: true,
            showLocalMfa: false,
            mfaState: 'unknown',
            mfaPassword: '',
            mfaBusy: false,
            mfaFailed: false,
        };
    },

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
        userTheme: {
            type: String,
            required: false,
            default: 'system',
        },
        userModuleIconColors: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    computed: {
        ...mapPropertyErrors('user', ['password']),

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

        localeOptions() {
            return this.languages.map((language) => {
                return {
                    id: language.locale.id,
                    value: language.locale.id,
                    label: language.customLabel,
                };
            });
        },

        computedUserTheme: {
            get() {
                return this.userTheme;
            },
            set(userTheme) {
                this.$emit('user-theme-change', userTheme);
            },
        },

        moduleIconColorsOptions() {
            return [
                {
                    value: 'neutral',
                    label: this.$t('sw-profile.index.optionModuleIconColorsNeutral'),
                },
                {
                    value: 'module',
                    label: this.$t('sw-profile.index.optionModuleIconColorsColored'),
                },
            ];
        },

        computedUserModuleIconColors: {
            get() {
                return this.userModuleIconColors ? 'module' : 'neutral';
            },
            set(value) {
                this.$emit('user-module-icon-colors-change', value === 'module');
            },
        },
    },

    methods: {
        async setupMfa() {
            this.mfaBusy = true;
            this.mfaFailed = false;
            try {
                const username = Shopware.Store.get('session').currentUser?.username ?? this.user.username;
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
