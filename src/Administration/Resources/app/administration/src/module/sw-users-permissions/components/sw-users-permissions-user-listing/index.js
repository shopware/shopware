/**
 * @sw-package fundamentals@framework
 */
import template from './sw-users-permissions-user-listing.html.twig';
import './sw-users-permissions-user-listing.scss';

const { Data, Mixin, State } = Shopware;
const { Criteria } = Data;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: [
        'userService',
        'loginService',
        'repositoryFactory',
        'acl',
    ],

    emits: ['get-list'],

    mixins: [
        Mixin.getByName('listing'),
        Mixin.getByName('notification'),
        Mixin.getByName('salutation'),
    ],

    data() {
        return {
            user: [],
            isLoading: false,
            itemToDelete: null,
            mfaStates: null,
            resetUser: null,
            resetTicket: null,
            resetPassword: '',
            resetBusy: false,
            disableRouteParams: true,
            confirmPassword: '',
            sortBy: 'username',
            isConfirmingPassword: false,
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
                return State.get('session').currentUser;
            },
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
            return [
                {
                    property: 'username',
                    label: this.$tc('sw-users-permissions.users.user-grid.labelUsername'),
                },
                {
                    property: 'firstName',
                    label: this.$tc('sw-users-permissions.users.user-grid.labelFirstName'),
                },
                {
                    property: 'lastName',
                    label: this.$tc('sw-users-permissions.users.user-grid.labelLastName'),
                },
                {
                    property: 'aclRoles',
                    sortable: false,
                    label: this.$tc('sw-users-permissions.users.user-grid.labelRoles'),
                },
                {
                    property: 'email',
                    label: this.$tc('sw-users-permissions.users.user-grid.labelEmail'),
                },
                ...(this.currentUser?.admin
                    ? [{ property: 'mfa', sortable: false, label: this.$tc('sw-login.mfa.column') }]
                    : []),
            ];
        },
    },

    methods: {
        closeReset() {
            this.resetUser = null;
            this.resetPassword = '';
            this.resetTicket = null;
        },

        async confirmReset() {
            if (this.resetBusy || !this.resetUser || !this.resetPassword) {
                return;
            }

            const user = this.resetUser;
            this.resetBusy = true;
            try {
                const verification = this.loginService.verifyUserToken(this.resetPassword);
                this.closeReset();
                const token = await verification;
                const ticket = await this.userService.resetMfa(user.id, token);
                this.resetTicket = { ticket, username: user.username };
                if (this.mfaStates) {
                    this.mfaStates[user.id] = 'reset';
                }
            } catch {
                this.createNotificationError({ message: this.$tc('sw-login.mfa.failed') });
            } finally {
                this.resetBusy = false;
            }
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
            if (this.currentUser?.admin) {
                this.userService
                    .getMfaStates()
                    .then((states) => {
                        this.mfaStates = states;
                    })
                    .catch(() => {
                        this.mfaStates = null;
                    });
            }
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
            this.itemToDelete = user;
        },

        async onConfirmDelete(user) {
            const username = `${user.firstName} ${user.lastName} `;
            const titleDeleteSuccess = this.$tc('global.default.success');
            const messageDeleteSuccess = this.$tc(
                'sw-users-permissions.users.user-grid.notification.deleteSuccess.message',
                0,
                { name: username },
            );
            const titleDeleteError = this.$tc('global.default.error');
            const messageDeleteError = this.$tc('sw-users-permissions.users.user-grid.notification.deleteError.message', 0, {
                name: username,
            });
            if (user.id === this.currentUser.id) {
                this.createNotificationError({
                    title: this.$tc('global.default.error'),
                    message: this.$tc('sw-users-permissions.users.user-grid.notification.deleteUserLoggedInError.message'),
                });
                return;
            }

            let verifiedToken;
            try {
                this.isConfirmingPassword = true;
                verifiedToken = await this.loginService.verifyUserToken(this.confirmPassword);
            } catch (e) {
                this.createNotificationError({
                    title: this.$tc(
                        'sw-users-permissions.users.user-detail.passwordConfirmation.notificationPasswordErrorTitle',
                    ),
                    message: this.$tc(
                        'sw-users-permissions.users.user-detail.passwordConfirmation.notificationPasswordErrorMessage',
                    ),
                });
            } finally {
                this.confirmPassword = '';
                this.isConfirmingPassword = false;
            }

            if (!verifiedToken) {
                return;
            }

            this.confirmPasswordModal = false;
            const context = { ...Shopware.Context.api };
            context.authToken.access = verifiedToken;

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
            this.onCloseDeleteModal();
        },

        onCloseDeleteModal() {
            this.itemToDelete = null;
        },
    },
};
