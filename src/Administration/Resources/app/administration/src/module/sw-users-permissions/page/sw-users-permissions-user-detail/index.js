/**
 * @sw-package fundamentals@framework
 */
import useTheme from 'src/app/composables/use-theme';
import useModuleIconColors from 'src/app/composables/use-module-icon-colors';
import template from './sw-users-permissions-user-detail.html.twig';
import './sw-users-permissions-user-detail.scss';

const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;
const { mapPropertyErrors } = Component.getComponentHelper();
const { warn } = Shopware.Utils.debug;
const { ShopwareError } = Shopware.Classes;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'userService',
        'loginService',
        'mediaDefaultFolderService',
        'userValidationService',
        'integrationService',
        'repositoryFactory',
        'acl',
        'feature',
        'userVerificationService',
    ],

    mixins: [Mixin.getByName('notification'), Mixin.getByName('salutation')],

    shortcuts: {
        'SYSTEMKEY+S': 'onSave',
        ESCAPE: 'onCancel',
    },

    data() {
        return {
            isLoading: false,
            userId: '',
            user: null,
            currentUser: null,
            languages: [],
            integrations: [],
            currentIntegration: null,
            mediaItem: null,
            newPassword: '',
            newPasswordConfirm: '',
            isEmailAlreadyInUse: false,
            isUsernameUsed: false,
            isIntegrationsLoading: false,
            isSaveSuccessful: false,
            isModalLoading: false,
            showSecretAccessKey: false,
            showDeleteModal: null,
            skeletonItemAmount: 3,
            confirmPasswordModal: false,
            timezoneOptions: [],
            mediaDefaultFolderId: null,
            showMediaModal: false,
            // Only edited for the own user — the theme select & module icon colors select are hidden otherwise.
            userThemeSelection: null,
            userModuleIconColorsSelection: null,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.identifier),
        };
    },

    computed: {
        userTheme: {
            get() {
                return this.userThemeSelection ?? useTheme().theme.value;
            },
            set(theme) {
                this.userThemeSelection = theme;
            },
        },

        userModuleIconColors: {
            get() {
                const enabled = this.userModuleIconColorsSelection ?? useModuleIconColors().enabled.value;

                return enabled ? 'module' : 'neutral';
            },
            set(value) {
                this.userModuleIconColorsSelection = value === 'module';
            },
        },

        ...mapPropertyErrors('user', [
            'firstName',
            'lastName',
            'email',
            'username',
            'localeId',
            'password',
        ]),

        identifier() {
            return this.fullName;
        },

        fullName() {
            return this.salutation(this.user, this.$t('sw-users-permissions.users.user-detail.labelNewUser'));
        },

        userRepository() {
            return this.repositoryFactory.create('user');
        },

        userCriteria() {
            const criteria = new Criteria(1, 25);

            criteria.addAssociation('accessKeys');
            criteria.addAssociation('locale');
            criteria.addAssociation('aclRoles');

            return criteria;
        },

        aclRoleCriteria() {
            const criteria = new Criteria(1, 25);

            // Roles created by apps should not be assignable in the admin
            criteria.addFilter(Criteria.equals('app.id', null));
            criteria.addFilter(Criteria.equals('deletedAt', null));

            return criteria;
        },

        languageRepository() {
            return this.repositoryFactory.create('language');
        },

        languageCriteria() {
            const criteria = new Criteria(1, 500);

            criteria.addAssociation('locale');
            criteria.addSorting(Criteria.sort('locale.name', 'ASC'));
            criteria.addSorting(Criteria.sort('locale.territory', 'ASC'));

            return criteria;
        },

        localeRepository() {
            return this.repositoryFactory.create('locale');
        },

        avatarMedia() {
            return this.mediaItem;
        },

        isError() {
            return this.isEmailAlreadyInUse || this.isUsernameUsed || !this.hasLanguage;
        },

        hasLanguage() {
            return this.user && this.user.localeId;
        },

        disableConfirm() {
            return this.newPassword !== this.newPasswordConfirm || this.newPassword === '' || this.newPassword === null;
        },

        isCurrentUser() {
            if (!this.user || !this.currentUser) {
                return false;
            }

            return this.userId === this.currentUser.id;
        },

        canEditCredentials() {
            return (
                this.acl.can('users_and_permissions.editor') &&
                (!this.$route.params.id || this.acl.isAdmin() || this.isCurrentUser)
            );
        },

        canManageAccessKeys() {
            return !!this.$route.params.id && this.canEditCredentials;
        },

        canEditUserAccess() {
            return (
                this.acl.can('users_and_permissions.editor') &&
                (!this.$route.params.id || !this.user?.admin || this.acl.isAdmin())
            );
        },

        mediaRepository() {
            return this.repositoryFactory.create('media');
        },

        integrationColumns() {
            return [
                {
                    property: 'accessKey',
                    label: this.$t('sw-users-permissions.users.user-detail.labelAccessKey'),
                },
            ];
        },

        languageId() {
            return Shopware.Store.get('session').languageId;
        },

        tooltipSave() {
            const systemKey = this.$device.getSystemKey();

            return {
                message: `${systemKey} + S`,
                appearance: 'light',
            };
        },

        tooltipCancel() {
            return {
                message: 'ESC',
                appearance: 'light',
            };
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

        mcpGrantedPrivileges() {
            if (!this.user?.aclRoles) {
                return [];
            }

            return [...new Set(this.user.aclRoles.flatMap((role) => role.privileges ?? []))];
        },
    },

    watch: {
        languageId: 'createdComponent',

        '$route.params.id'() {
            Object.assign(this, { mediaItem: null, isEmailAlreadyInUse: false, isUsernameUsed: false });
            Object.assign(this, { userThemeSelection: null, userModuleIconColorsSelection: null });
            this.createdComponent();
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            // Create the theme & module icon colors singleton before the first render — creating it inside a computed would trigger Vue's onMounted warning
            useTheme();
            useModuleIconColors();

            Shopware.ExtensionAPI.publishData({
                id: 'sw-users-permissions-user-detail__currentUser',
                path: 'currentUser',
                scope: this,
            });

            Shopware.ExtensionAPI.publishData({
                id: 'sw-users-permissions-user-detail__user',
                path: 'user',
                scope: this,
            });

            this.isLoading = true;

            if (!this.languageId) {
                this.isLoading = false;
                return;
            }

            this.getMediaDefaultFolderId()
                .then((id) => {
                    this.mediaDefaultFolderId = id;
                })
                .catch(() => {
                    this.mediaDefaultFolderId = null;
                });

            this.timezoneOptions = Shopware.Service('timezoneService').getTimezoneOptions();
            const languagePromise = new Promise((resolve) => {
                Shopware.Store.get('context').api.languageId = this.languageId;
                resolve(this.languageId);
            });

            const promises = [
                languagePromise,
                this.loadLanguages(),
                this.loadUser(),
                this.loadCurrentUser(),
            ];

            Promise.all(promises).then(() => {
                this.isLoading = false;
            });
        },

        loadLanguages() {
            return this.languageRepository.search(this.languageCriteria).then((result) => {
                this.languages = [];
                result.forEach((lang) => {
                    lang.customLabel = `${lang.locale.translated.name} (${lang.locale.translated.territory})`;
                    this.languages.push(lang);
                });

                return this.languages;
            });
        },

        loadUser() {
            this.userId = this.$route.params.id?.toLowerCase();

            return this.userRepository.get(this.userId, Shopware.Context.api, this.userCriteria).then((user) => {
                this.user = user;

                if (this.user.avatarId) {
                    this.loadMediaItem(this.user.avatarId);
                }

                this.keyRepository = this.repositoryFactory.create(user.accessKeys.entity, this.user.accessKeys.source);
                this.loadKeys();
            });
        },

        loadCurrentUser() {
            return this.userService.getUser().then((response) => {
                this.currentUser = response.data;
            });
        },

        loadKeys() {
            this.integrations = this.user.accessKeys;
        },

        addAccessKey() {
            if (!this.canManageAccessKeys) {
                return;
            }

            const newKey = this.keyRepository.create();

            this.isModalLoading = true;
            newKey.quantityStart = 1;
            this.integrationService.generateKey({}, {}, true).then((response) => {
                newKey.accessKey = response.accessKey;
                newKey.secretAccessKey = response.secretAccessKey;
                this.currentIntegration = newKey;
                this.isModalLoading = false;
                this.showSecretAccessKey = true;
            });
        },

        async checkEmail() {
            if (!this.user.email) {
                return true;
            }

            const { emailIsUnique } = await this.userValidationService.checkUserEmail({
                email: this.user.email,
                id: this.user.id,
            });

            this.isEmailAlreadyInUse = !emailIsUnique;

            if (this.isEmailAlreadyInUse) {
                const expression = `user.${this.user.id}.email`;
                const error = new ShopwareError({
                    code: 'USER_EMAIL_ALREADY_EXISTS',
                    detail: this.$t('sw-users-permissions.users.user-detail.errorEmailUsed'),
                });

                Shopware.Store.get('error').addApiError({
                    expression,
                    error,
                });
                return false;
            }

            return true;
        },

        checkUsername() {
            return this.userValidationService
                .checkUserUsername({
                    username: this.user.username,
                    id: this.user.id,
                })
                .then(({ usernameIsUnique }) => {
                    this.isUsernameUsed = !usernameIsUnique;
                });
        },

        loadMediaItem(targetId) {
            this.mediaRepository.get(targetId).then((media) => {
                this.mediaItem = media;
                this.user.avatarMedia = media;
            });
        },

        setMediaItem({ targetId }) {
            this.user.avatarId = targetId;
            this.loadMediaItem(targetId);
        },

        onUnlinkLogo() {
            this.mediaItem = null;
            this.user.avatarMedia = null;
            this.user.avatarId = null;
        },

        onDropMedia(mediaItem) {
            this.setMediaItem({ targetId: mediaItem.id });
        },

        onOpenMedia() {
            this.showMediaModal = true;
        },

        onMediaSelectionChange([mediaEntity]) {
            this.mediaItem = mediaEntity;
            this.user.avatarMedia = mediaEntity;
            this.user.avatarId = mediaEntity.id;
        },

        getMediaDefaultFolderId() {
            return this.mediaDefaultFolderService.getDefaultFolderId('user');
        },

        onSearch(value) {
            this.term = value;
            this.clearSelection();
        },

        saveFinish() {
            this.isSaveSuccessful = false;
        },

        onSave() {
            this.confirmPasswordModal = true;

            this.userVerificationService.verify().then(this.saveUser).catch(this.onCloseConfirmPasswordModal);
        },

        async saveUser(context) {
            this.isSaveSuccessful = false;
            this.isLoading = true;

            try {
                if (this.currentUser.id === this.user.id) {
                    await Shopware.Service('localeHelper').setLocaleWithId(this.user.localeId);
                }

                const isEmailValid = await this.checkEmail();

                if (!isEmailValid) {
                    return;
                }

                await this.userRepository.save(this.user, context);

                if (this.currentUser.id === this.user.id) {
                    if (this.user.password) {
                        await this.updateAuthToken();
                    }
                    await this.updateCurrentUser();
                    await useTheme().saveUserTheme(this.userTheme);
                    await useModuleIconColors().saveUserModuleIconColors(this.userModuleIconColors === 'module');
                    this.userThemeSelection = null;
                    this.userModuleIconColorsSelection = null;
                }

                this.createdComponent();

                this.confirmPasswordModal = false;
                this.isSaveSuccessful = true;
            } catch (exception) {
                this.createNotificationError({
                    title: this.$t('global.default.error'),
                    message:
                        exception.response?.data?.errors?.[0]?.code === 'USER__USERNAME_NOT_UNIQUE'
                            ? this.$t('global.error-codes.USER__USERNAME_NOT_UNIQUE')
                            : this.$t(
                                  'sw-users-permissions.users.user-detail.notification.saveError.message',
                                  { name: this.fullName },
                                  0,
                              ),
                });
                warn(this._name, exception.message, exception.response);
                throw exception;
            } finally {
                this.isLoading = false;
            }
        },

        async updateCurrentUser() {
            await this.userService.getUser().then((response) => {
                const data = response.data;
                delete data.password;
                Shopware.Store.get('session').setCurrentUser(data);
            });
        },

        onCancel() {
            this.$router.push({ name: 'sw.users.permissions.index' });
        },

        setPassword(password) {
            if (typeof password === 'string' && password.length <= 0) {
                delete this.user.password;
                return;
            }

            this.user.password = password;
        },

        onShowDetailModal(id) {
            if (!this.canManageAccessKeys) {
                return;
            }

            if (!id) {
                this.addAccessKey();
                return;
            }

            this.currentIntegration = this.user.accessKeys.get(id);
        },

        onCloseDetailModal() {
            this.currentIntegration = null;
            this.showSecretAccessKey = false;
            this.isModalLoading = false;
        },

        onSaveIntegration() {
            if (!this.canManageAccessKeys || !this.currentIntegration) {
                return;
            }

            if (!this.user.accessKeys.has(this.currentIntegration.id)) {
                this.user.accessKeys.add(this.currentIntegration);
            }

            this.onCloseDetailModal();
        },

        onMcpAllowlistUpdate(allowlist) {
            if (!this.userId) {
                return;
            }

            this.userService
                .saveMcpAllowlist(this.userId, allowlist)
                .then(() => {
                    this.user.mcpAllowlist = allowlist;
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$t('sw-users-permissions.users.user-detail.mcpAllowlistSaveError'),
                    });
                });
        },

        onCloseDeleteModal() {
            this.showDeleteModal = null;
        },

        onConfirmDelete(id) {
            if (!this.canManageAccessKeys || !id) {
                return;
            }

            this.onCloseDeleteModal();
            this.user.accessKeys.remove(id);
        },

        onCloseConfirmPasswordModal() {
            this.confirmPasswordModal = false;
        },

        async updateAuthToken() {
            const verifiedToken = await this.loginService.verifyUserToken(this.user.password);
            Shopware.Store.get('context').api.authToken.access = verifiedToken;
            const authObject = {
                ...this.loginService.getBearerAuthentication(),
                access: verifiedToken,
            };
            this.loginService.setBearerAuthentication(authObject);
        },
    },
};
