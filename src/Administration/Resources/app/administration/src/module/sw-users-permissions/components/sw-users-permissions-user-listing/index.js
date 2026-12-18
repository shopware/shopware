/**
 * @sw-package fundamentals@framework
 */
import template from './sw-users-permissions-user-listing.html.twig';
import './sw-users-permissions-user-listing.scss';

const { Data, Mixin } = Shopware;
const { Criteria } = Data;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'userService',
        /** @deprecated tag:v6.8.0 - Will be removed. Extend sw-verify-user-modal instead. */
        'loginService',
        'repositoryFactory',
        'acl',
        'ssoSettingsService',
        'userVerificationService',
    ],

    emits: ['get-list'],

    mixins: [Mixin.getByName('listing'), Mixin.getByName('notification'), Mixin.getByName('salutation')],

    created() {
        this.ssoSettingsService.isSso().then((response) => {
            this.isSso = response.isSso;
        });
        this.loginService
            .getLoginTemplateConfig()
            .then(({ useDefault }) => {
                this.showLocalMfa = useDefault && this.acl.isAdmin();
                if (this.showLocalMfa) {
                    this.userService
                        .getMfaStates()
                        .then((states) => {
                            this.mfaStates = states;
                        })
                        .catch(() => {
                            this.mfaStates = null;
                        });
                }
            })
            .catch(() => {
                this.showLocalMfa = false;
            });
    },

    data() {
        return {
            user: [],
            mfaStates: null,
            showLocalMfa: false,
            resetUser: null,
            resetTicket: null,
            resetBusy: false,
            isLoading: false,
            itemToDelete: null,
            disableRouteParams: true,
            /** @deprecated tag:v6.8.0 - Will be removed. Extend sw-verify-user-modal instead. */
            confirmPassword: '',
            sortBy: 'username',
            /** @deprecated tag:v6.8.0 - Will be removed. Extend sw-verify-user-modal instead. */
            isConfirmingPassword: false,
            isConfirmDeleteModalOpen: false,
            isConfirmingPasswordModalOpen: false,
            showInvitationModal: false,
            isSso: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        userRepository() {
            return this.repositoryFactory.create('user');
        },

        currentUser: {
            get() {
                return Shopware.Store.get('session').currentUser;
            },
        },

        userDetailRouterLink() {
            return this.isSso ? 'sw.users.permissions.user.sso.detail' : 'sw.users.permissions.user.detail';
        },

        userCriteria() {
            const criteria = new Criteria(this.page, this.limit);

            if (this.term) {
                criteria.setTerm(this.term);
            }

            if (this.sortBy) {
                criteria.addSorting(Criteria.sort(this.sortBy, this.sortDirection || 'ASC'));
            }

            criteria.addAssociation('aclRoles');
            criteria.addAssociation('avatarMedia');

            return criteria;
        },

        userColumns() {
            if (this.isSso) {
                return [
                    ...(this.showLocalMfa
                        ? [{ property: 'mfa', sortable: false, label: this.$t('global.mfa.column') }]
                        : []),
                    {
                        property: 'email',
                        label: this.$t('sw-users-permissions.users.user-grid.labelEmail'),
                    },
                    {
                        property: 'aclRoles',
                        sortable: false,
                        label: this.$t('sw-users-permissions.users.user-grid.labelRoles'),
                    },
                    {
                        property: 'status',
                        label: this.$t('sw-users-permissions.users.user-grid.status'),
                    },
                ];
            }

            return [
                {
                    property: 'username',
                    label: this.$t('sw-users-permissions.users.user-grid.labelUsername'),
                },
                {
                    property: 'firstName',
                    label: this.$t('sw-users-permissions.users.user-grid.labelFirstName'),
                },
                {
                    property: 'lastName',
                    label: this.$t('sw-users-permissions.users.user-grid.labelLastName'),
                },
                ...(this.showLocalMfa ? [{ property: 'mfa', sortable: false, label: this.$t('global.mfa.column') }] : []),
                {
                    property: 'aclRoles',
                    sortable: false,
                    label: this.$t('sw-users-permissions.users.user-grid.labelRoles'),
                },
                {
                    property: 'email',
                    label: this.$t('sw-users-permissions.users.user-grid.labelEmail'),
                },
                {
                    property: 'status',
                    label: this.$t('sw-users-permissions.users.user-grid.status'),
                },
            ];
        },
    },

    methods: {
        async confirmReset() {
            if (this.resetBusy || !this.resetUser) {
                return;
            }
            const user = this.resetUser;
            this.resetBusy = true;
            this.resetUser = null;
            try {
                const context = await this.userVerificationService.verify().catch(() => {
                    // Cancelling the verification dialog leaves the user's authenticator untouched.
                    return null;
                });
                if (!context) {
                    return;
                }
                const ticket = await this.userService.resetMfa(user.id, context.authToken.access);
                this.resetTicket = { ticket, username: user.username };
                if (this.mfaStates) {
                    this.mfaStates[user.id] = 'reset';
                }
            } catch {
                this.createNotificationError({ message: this.$t('global.mfa.failed') });
            } finally {
                this.resetBusy = false;
            }
        },

        canDeleteUser(user) {
            return this.acl.can('users_and_permissions.deleter') && this.acl.isAdmin() && user.id !== this.currentUser?.id;
        },

        getItemToDelete(item) {
            if (!this.itemToDelete) {
                return false;
            }
            return this.itemToDelete.id === item.id;
        },

        onSearch(value) {
            this.term = value;

            this.getList();
        },

        getList() {
            this.isLoading = true;
            this.user = [];

            this.$emit('get-list');

            return this.userRepository
                .search(this.userCriteria)
                .then((users) => {
                    this.total = users.total;
                    this.user = users;
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        onDelete(user) {
            if (!this.canDeleteUser(user)) {
                return;
            }

            this.itemToDelete = user;
            this.isConfirmDeleteModalOpen = true;
        },

        onUserInvited() {
            this.getList();
            this.closeInvitationModal();
        },

        openInvitationModal() {
            this.showInvitationModal = true;
        },

        closeInvitationModal() {
            this.showInvitationModal = false;
        },

        invitationFailed() {
            this.createNotificationError({
                title: this.$t('global.default.error'),
                message: this.$t('sw-users-permissions.sso.error.cannotInviteUser'),
            });
        },

        onConfirmDelete(user) {
            if (user.id === this.currentUser.id) {
                this.createNotificationError({
                    title: this.$t('global.default.error'),
                    message: this.$t('sw-users-permissions.users.user-grid.notification.deleteUserLoggedInError.message'),
                });

                this.onCloseDeleteModal();

                return;
            }

            if (!this.canDeleteUser(user)) {
                return;
            }

            this.isConfirmDeleteModalOpen = false;
            this.isConfirmingPasswordModalOpen = true;

            return this.userVerificationService
                .verify()
                .then((context) => this.deleteUser(context))
                .catch(() => this.onCloseConfirmPasswordModal());
        },

        deleteUser(context) {
            const user = this.itemToDelete;
            if (!user || !this.canDeleteUser(user)) {
                return;
            }

            const username = `${user.firstName} ${user.lastName} `;
            const titleDeleteSuccess = this.$t('global.default.success');
            const messageDeleteSuccess = this.$t(
                'sw-users-permissions.users.user-grid.notification.deleteSuccess.message',
                { name: username },
                0,
            );
            const titleDeleteError = this.$t('global.default.error');
            const messageDeleteError = this.$t(
                'sw-users-permissions.users.user-grid.notification.deleteError.message',
                {
                    name: username,
                },
                0,
            );

            this.isConfirmingPasswordModalOpen = false;

            this.userRepository
                .delete(user.id, context)
                .then(() => {
                    this.createNotificationSuccess({
                        title: titleDeleteSuccess,
                        message: messageDeleteSuccess,
                    });
                    this.getList();
                })
                .catch(() => {
                    this.createNotificationError({
                        title: titleDeleteError,
                        message: messageDeleteError,
                    });
                });

            this.itemToDelete = null;
        },

        onCloseConfirmPasswordModal() {
            this.isConfirmingPasswordModalOpen = false;
        },

        onCloseDeleteModal() {
            this.isConfirmDeleteModalOpen = false;
            this.itemToDelete = null;
        },
    },
};
