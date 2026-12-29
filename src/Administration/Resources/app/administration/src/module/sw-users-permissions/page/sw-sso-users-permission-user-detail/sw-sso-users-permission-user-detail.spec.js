/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import { reactive } from 'vue';
import useTheme, { USER_THEME_CONFIG_KEY } from 'src/app/composables/use-theme';

const createDefaultUser = function () {
    return {
        id: '1',
        attributes: {
            id: '1',
            title: '',
            firstName: 'foo',
            lastName: 'bar',
            email: 'foo@bar.baz',
            localeId: 'one',
            timeZone: '111',
            admin: true,
        },
        relationships: {
            aclRoles: {
                data: [],
                links: {
                    related: 'http://localhost/',
                },
            },
            accessKeys: {
                data: [
                    {
                        id: '12',
                        accessKey: 'accessKey',
                        secretAccessKey: 'secretAccessKey',
                    },
                ],
                links: {
                    related: 'http://localhost/',
                },
            },
        },
    };
};

const responses = global.repositoryFactoryMock.responses;
responses.addResponse({
    method: 'Post',
    url: '/search/language',
    status: 200,
    response: {
        data: [
            {
                id: 'one',
                attributes: {
                    id: 'one',
                    localeId: 'locale1',
                    name: 'languageOne',
                    locale: {
                        id: 'locale1',
                        translated: {
                            name: 'localeOne',
                        },
                    },
                },
                relationships: [],
            },
            {
                id: 'two',
                attributes: {
                    id: 'two',
                    localeId: 'locale2',
                    name: 'languageTwo',
                    locale: {
                        id: 'locale2',
                        translated: {
                            name: 'localeTwo',
                        },
                    },
                },
                relationships: [],
            },
        ],
    },
});

responses.addResponse({
    method: 'Post',
    url: '/search/user-config',
    status: 200,
    response: {
        data: [
            {
                id: 'YourId',
                attributes: {
                    id: 'YourId',
                },
                relationships: [],
            },
        ],
    },
});

Shopware.Service().register('timezoneService', () => {
    return {
        getTimezoneOptions: () => {
            return [
                {
                    id: '111',
                    name: 'tz111',
                },
                {
                    id: '112',
                    name: 'tz112',
                },
            ];
        },
    };
});

const userVerificationService = {
    verify: jest.fn(() => Promise.resolve({ ...Shopware.Context.api })),
};

async function createWrapper(user, route = null) {
    const userResult = user || createDefaultUser();

    responses.addResponse({
        method: 'Post',
        url: '/search/user',
        status: 200,
        response: {
            included: [],
            data: [userResult],
        },
    });

    const wrapper = mount(
        await wrapTestComponent('sw-sso-users-permission-user-detail', {
            sync: true,
        }),
        {
            global: {
                stubs: {
                    'sw-select-base': await wrapTestComponent('sw-select-base'),
                    'sw-block-field': await wrapTestComponent('sw-block-field'),
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-field-error': await wrapTestComponent('sw-field-error'),
                    'sw-popover': await wrapTestComponent('sw-popover'),
                    'sw-label': await wrapTestComponent('sw-label'),
                    'sw-product-variant-info': await wrapTestComponent('sw-product-variant-info'),
                    'sw-entity-multi-select': await wrapTestComponent('sw-entity-multi-select'),
                    'sw-context-menu': await wrapTestComponent('sw-context-menu'),
                    'sw-context-menu-item': await wrapTestComponent('sw-context-menu-item'),
                    'sw-data-grid': true,
                    'sw-data-grid-column-boolean': await wrapTestComponent('sw-data-grid-column-boolean'),
                    'sw-card-view': await wrapTestComponent('sw-card-view'),
                    'sw-user-sso-access-key-create-modal': await wrapTestComponent('sw-user-sso-access-key-create-modal'),
                    'sw-page': await wrapTestComponent('sw-page'),
                    'sw-app-topbar-button': await wrapTestComponent('sw-app-topbar-button'),
                    'sw-app-topbar-sidebar': true,
                    'sw-notification-center': await wrapTestComponent('sw-notification-center'),
                    'sw-notification-center-item': await wrapTestComponent('sw-notification-center-item'),
                    'sw-context-button': await wrapTestComponent('sw-context-button'),
                    'sw-select-result-list': await wrapTestComponent('sw-select-result-list'),
                    'sw-select-result': await wrapTestComponent('sw-select-result'),
                    'sw-select-selection-list': await wrapTestComponent('sw-select-selection-list'),
                    'sw-empty-state': true,
                    'sw-search-bar': true,
                    'sw-help-center-v2': true,
                    'router-link': true,
                    'sw-app-actions': true,
                    'sw-error-summary': true,
                    'sw-button-process': true,
                    'sw-data-grid-settings': true,
                    'sw-data-grid-inline-edit': true,
                    'sw-data-grid-skeleton': true,
                    'sw-provide': true,
                    'sw-help-text': true,
                    'sw-ai-copilot-badge': true,
                    'sw-inheritance-switch': true,
                    'sw-loader': true,
                    'sw-highlight-text': true,
                    'sw-upload-listener': true,
                    'sw-media-upload-v2': true,
                },

                provide: {
                    userVerificationService,
                    acl: {
                        can: () => {
                            return true;
                        },
                        isAdmin: () => !!Shopware.Store.get('session').currentUser?.admin,
                    },
                    integrationService: {
                        generateKey: () => {
                            return Promise.resolve({
                                accessKey: 'accessKey',
                                secretAccessKey: 'secretAccessKey',
                            });
                        },
                    },
                    mediaService: {
                        addListener: () => {},
                        removeListener: () => {},
                        mediaService: () => {},
                        getDefaultFolderId: () => {},
                    },
                    userService: {
                        getUser: () => {
                            return Promise.resolve({
                                data: {
                                    id: '2',
                                    attributes: {
                                        id: '2',
                                    },
                                    relationships: {
                                        accessKeys: {
                                            data: [
                                                {
                                                    id: '12',
                                                    accessKey: 'accessKey',
                                                    secretAccessKey: 'secretAccessKey',
                                                },
                                            ],
                                            links: {
                                                related: 'http://localhost/',
                                            },
                                        },
                                    },
                                },
                            });
                        },
                    },
                },

                mocks: {
                    $route: route ?? {
                        params: {
                            id: '1',
                        },
                        meta: {
                            $module: {
                                icon: 'regular-content',
                                description: 'Foo bar',
                            },
                        },
                    },
                },
            },
        },
    );

    await flushPromises();

    return wrapper;
}

describe('module/sw-users-permissions/page/sw-sso-users-permission-user-detail', () => {
    let repositoryCreateSpy = null;

    afterEach(() => {
        useTheme().setTheme('system');
        localStorage.removeItem('mt-theme');
        repositoryCreateSpy?.mockRestore();
        repositoryCreateSpy = null;
    });

    it('should not show invitation banner', async () => {
        const wrapper = await createWrapper();

        const invitationBanner = wrapper.find('.sw-sso-user-invitation-info');
        expect(invitationBanner.exists()).toBeFalsy();
    });

    it('should show invitation banner', async () => {
        const user = createDefaultUser();
        user.attributes.firstName = user.attributes.email;
        user.attributes.lastName = user.attributes.email;

        const wrapper = await createWrapper(user);

        const invitationBanner = wrapper.find('.sw-sso-user-invitation-info');
        expect(invitationBanner.exists()).toBeTruthy();
        expect(invitationBanner.find('.mt-banner__message').text()).toBe(
            'sw-users-permissions.sso.invitationNotYetAccepted',
        );
    });

    it('should not be possible to edit fistName, lastName, email', async () => {
        const wrapper = await createWrapper();

        const firstNameField = wrapper.find('#sw-field--user-firstName');
        expect(firstNameField.exists()).toBeTruthy();
        const lastNameField = wrapper.find('#sw-field--user-lastName');
        expect(lastNameField.exists()).toBeTruthy();
        const emailField = wrapper.find('#sw-field--user-email');
        expect(emailField.exists()).toBeTruthy();

        const activeField = wrapper.find('.sw-sso-detail-card__information-active');
        expect(activeField.exists()).toBeTruthy();

        expect(firstNameField.attributes('disabled')).toBeDefined();
        expect(firstNameField.attributes('disabled')).toBe('');

        expect(lastNameField.attributes('disabled')).toBeDefined();
        expect(lastNameField.attributes('disabled')).toBe('');

        expect(emailField.attributes('disabled')).toBeDefined();
        expect(emailField.attributes('disabled')).toBe('');
        expect(activeField.attributes('disabled')).toBeUndefined();
    });

    it('should not be possible to edit fistName, lastName, email with given user', async () => {
        const user = createDefaultUser();
        user.attributes.firstName = user.attributes.email;
        user.attributes.lastName = user.attributes.email;

        const wrapper = await createWrapper(user);

        const firstNameField = wrapper.find('#sw-field--user-firstName');
        expect(firstNameField.exists()).toBeTruthy();
        const lastNameField = wrapper.find('#sw-field--user-lastName');
        expect(lastNameField.exists()).toBeTruthy();
        const emailField = wrapper.find('#sw-field--user-email');
        expect(emailField.exists()).toBeTruthy();

        const activeField = wrapper.find('.sw-sso-detail-card__information-active');
        expect(activeField.exists()).toBeTruthy();

        expect(firstNameField.attributes('disabled')).toBeDefined();
        expect(firstNameField.attributes('disabled')).toBe('');

        expect(lastNameField.attributes('disabled')).toBeDefined();
        expect(lastNameField.attributes('disabled')).toBe('');

        expect(emailField.attributes('disabled')).toBeDefined();
        expect(emailField.attributes('disabled')).toBe('');
        expect(activeField.attributes('disabled')).toBeUndefined();
    });

    it('should render the profile picture field with the SSO-specific class', async () => {
        const wrapper = await createWrapper();

        const profilePictureField = wrapper.find('.sw-sso-detail-card__information-picture');

        expect(profilePictureField.exists()).toBeTruthy();
    });

    it('should show the theme select only for the own user', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-sso-detail-card__user-interface-theme').exists()).toBe(false);

        await wrapper.setData({
            currentUser: { id: '1' },
        });

        expect(wrapper.find('.sw-sso-detail-card__user-interface-theme').exists()).toBe(true);
    });

    it('should disable the roles field', async () => {
        const wrapper = await createWrapper();

        const aclSelect = wrapper.find('.sw-sso-detail-card__roles-and-permission-aclRoles');
        expect(aclSelect.attributes('class')).toContain('is--disabled');
    });

    it('should enable the roles field', async () => {
        const user = createDefaultUser();
        user.attributes.admin = false;

        const wrapper = await createWrapper(user);

        const aclSelect = wrapper.find('.sw-sso-detail-card__roles-and-permission-aclRoles');

        expect(aclSelect.attributes('class')).not.toContain('is--disabled');
    });

    it('should reflect an externally changed theme until the user picks one', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.userTheme).toBe('system');

        useTheme().setTheme('dark');
        expect(wrapper.vm.userTheme).toBe('dark');

        wrapper.vm.userTheme = 'light';
        useTheme().setTheme('system');
        expect(wrapper.vm.userTheme).toBe('light');
    });

    function mockUserRepositorySave() {
        const repositoryFactory = Shopware.Service('repositoryFactory');
        const createRepository = repositoryFactory.create.bind(repositoryFactory);
        const save = jest.fn(() => Promise.resolve());

        repositoryCreateSpy = jest.spyOn(repositoryFactory, 'create').mockImplementation((entityName, ...args) => {
            const repository = createRepository(entityName, ...args);

            if (entityName === 'user') {
                repository.save = save;
            }

            return repository;
        });

        return save;
    }

    it('should save with the context the user verification returned', async () => {
        const save = mockUserRepositorySave();
        const verifiedContext = { ...Shopware.Context.api, authToken: { access: 'verified-token' } };
        userVerificationService.verify.mockResolvedValueOnce(verifiedContext);
        const wrapper = await createWrapper();

        await wrapper.find('.sw-settings-user-detail__save-action').trigger('click');
        await flushPromises();

        expect(userVerificationService.verify).toHaveBeenCalledTimes(1);
        expect(save).toHaveBeenCalledWith(expect.objectContaining({ id: '1' }), verifiedContext);
    });

    it('should not save when the user verification is cancelled', async () => {
        const save = mockUserRepositorySave();
        userVerificationService.verify.mockRejectedValueOnce(new Error('cancelled'));
        const wrapper = await createWrapper();

        await wrapper.find('.sw-settings-user-detail__save-action').trigger('click');
        await flushPromises();

        expect(userVerificationService.verify).toHaveBeenCalledTimes(1);
        expect(save).not.toHaveBeenCalled();
    });

    it('should persist the changed theme when saving the own user', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({ currentUser: { id: '1' } });
        jest.spyOn(wrapper.vm.userRepository, 'save').mockResolvedValue();

        wrapper.vm.userTheme = 'dark';
        await wrapper.vm.onSave();
        await flushPromises();

        expect(Shopware.Service('userConfigService').upsert).toHaveBeenCalledWith({
            [USER_THEME_CONFIG_KEY]: { theme: 'dark' },
        });
        expect(useTheme().theme.value).toBe('dark');

        // The selection is cleared after saving, so the select follows external changes again
        expect(wrapper.vm.userThemeSelection).toBeNull();
        useTheme().setTheme('light');
        expect(wrapper.vm.userTheme).toBe('light');
    });

    it('should not persist the theme when it is unchanged', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({ currentUser: { id: '1' } });
        jest.spyOn(wrapper.vm.userRepository, 'save').mockResolvedValue();

        await wrapper.vm.onSave();
        await flushPromises();

        expect(Shopware.Service('userConfigService').upsert).not.toHaveBeenCalled();
    });

    it('should not persist the theme when saving another user', async () => {
        const wrapper = await createWrapper();
        jest.spyOn(wrapper.vm.userRepository, 'save').mockResolvedValue();

        wrapper.vm.userTheme = 'dark';
        await wrapper.vm.onSave();
        await flushPromises();

        expect(Shopware.Service('userConfigService').upsert).not.toHaveBeenCalled();
        expect(useTheme().theme.value).toBe('system');
    });

    it('should report a theme-specific error when persisting the theme fails', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({ currentUser: { id: '1' } });
        jest.spyOn(wrapper.vm.userRepository, 'save').mockResolvedValue();

        Shopware.Service('userConfigService').upsert.mockRejectedValueOnce(new Error('upsert failed'));
        wrapper.vm.createNotificationError = jest.fn();

        wrapper.vm.userTheme = 'dark';
        await wrapper.vm.onSave();
        await flushPromises();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-users-permissions.users.user-detail.notification.themeSaveError.message',
        });

        // The selection is kept on failure, so saving again retries the persistence
        await wrapper.vm.onSave();
        await flushPromises();

        expect(Shopware.Service('userConfigService').upsert).toHaveBeenCalledTimes(2);
        expect(wrapper.vm.userThemeSelection).toBeNull();
    });

    it('should show the create access key modal', async () => {
        const wrapper = await createWrapper();

        let modalAccessKeyField = wrapper.find('.sw-settings-sso-user-create-access-key-modal');
        expect(modalAccessKeyField.exists()).toBeFalsy();

        const createAccessKeyButton = wrapper.find('.sw-sso-detail-card__integrations-create-access-key');
        await createAccessKeyButton.trigger('click');
        await flushPromises();

        modalAccessKeyField = wrapper.find('.sw-settings-sso-user-create-access-key-modal');

        expect(modalAccessKeyField.isVisible()).toBeTruthy();
    });

    it('should load the new user when the route id changes', async () => {
        const route = reactive({
            params: { id: '1' },
            meta: { $module: { icon: 'regular-content', description: 'Foo bar' } },
        });
        const wrapper = await createWrapper(undefined, route);

        const lastSearchedUserId = () =>
            JSON.parse(
                global.repositoryFactoryMock.clientMock.history.post
                    .filter((request) => request.url === '/search/user')
                    .at(-1).data,
            ).ids;
        const firstNameValue = () => wrapper.find('#sw-field--user-firstName').element.value;

        expect(lastSearchedUserId()).toBe('1');
        expect(firstNameValue()).toBe('foo');

        const otherUser = createDefaultUser();
        otherUser.id = '3';
        otherUser.attributes.id = '3';
        otherUser.attributes.firstName = 'other';
        responses.addResponse({ method: 'Post', url: '/search/user', response: { included: [], data: [otherUser] } });

        route.params.id = '3';
        await flushPromises();

        expect(lastSearchedUserId()).toBe('3');
        expect(firstNameValue()).toBe('other');
    });
});
