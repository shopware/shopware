/* eslint-disable sw-test-rules/test-file-max-lines-warning -- Legacy behavior coverage is kept separate from the focused permission tests. */

/**
 * @sw-package fundamentals@framework
 */
import { mount } from '@vue/test-utils';
import { reactive } from 'vue';
import TimezoneService from 'src/core/service/timezone.service';
import EntityCollection from 'src/core/data/entity-collection.data';
import useModuleIconColors, { USER_MODULE_ICON_COLORS_CONFIG_KEY } from 'src/app/composables/use-module-icon-colors';

let wrapper;

const mockedLoginService = {
    verifyUserToken: jest.fn(() => Promise.resolve('verifiedToken')),
    getBearerAuthentication: jest.fn(),
    setBearerAuthentication: jest.fn(),
};

const userVerificationService = {
    verify: jest.fn(() => Promise.resolve({ ...Shopware.Context.api })),
};

async function createWrapper(
    privileges = [],
    options = {
        global: {
            stubs: {},
        },
    },
    saveUser = () => Promise.resolve(),
) {
    wrapper = mount(
        await wrapTestComponent('sw-users-permissions-user-detail', {
            sync: true,
        }),
        {
            global: {
                config: options.global.config,
                directives: {
                    tooltip: {
                        beforeMount(el, binding) {
                            el.setAttribute('data-tooltip-message', binding.value.message);
                            el.setAttribute('data-tooltip-disabled', binding.value.disabled);
                        },
                        mounted(el, binding) {
                            el.setAttribute('data-tooltip-message', binding.value.message);
                            el.setAttribute('data-tooltip-disabled', binding.value.disabled);
                        },
                        updated(el, binding) {
                            el.setAttribute('data-tooltip-message', binding.value.message);
                            el.setAttribute('data-tooltip-disabled', binding.value.disabled);
                        },
                    },
                },
                renderStubDefaultSlot: true,
                provide: {
                    userVerificationService,
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier);
                        },
                        isAdmin: () => !!Shopware.Store.get('session').currentUser?.admin,
                    },
                    loginService: mockedLoginService,
                    userService: {
                        getUser: () => Promise.resolve({ data: {} }),
                    },
                    mediaDefaultFolderService: {
                        getDefaultFolderId: () => Promise.resolve('1234'),
                    },
                    userValidationService: {
                        checkUserEmail: () => Promise.resolve({ emailIsUnique: true }),
                    },
                    integrationService: {},
                    repositoryFactory: {
                        create: (entityName) => {
                            if (entityName === 'user') {
                                return {
                                    search: () => Promise.resolve(),
                                    get:
                                        options.userGet ??
                                        (() => {
                                            return Promise.resolve({
                                                active: true,
                                                localeId: '7dc07b43229843d387bb5f59233c2d66',
                                                username: 'admin',
                                                firstName: '',
                                                lastName: 'admin',
                                                email: 'info@shopware.com',
                                                accessKeys: {
                                                    entity: 'product',
                                                },
                                            });
                                        }),
                                    save: saveUser,
                                };
                            }

                            if (entityName === 'language') {
                                return {
                                    search: () =>
                                        Promise.resolve(new EntityCollection('', '', Shopware.Context.api, null, [], 0)),
                                    get: () => Promise.resolve(),
                                };
                            }

                            if (entityName === 'media') {
                                return {
                                    get: () =>
                                        Promise.resolve({
                                            id: '2142',
                                        }),
                                };
                            }

                            return {};
                        },
                    },
                    validationService: {},
                },
                mocks: {
                    $route: options.route ?? {
                        params: {
                            id: '1a2b3c4d',
                        },
                        meta: {
                            $module: {
                                icon: 'regular-content',
                            },
                        },
                    },
                    $device: {
                        getSystemKey: () => 'STRG',
                    },
                },
                stubs: {
                    'sw-page': {
                        template: `
<div>
    <slot name="smart-bar-actions"></slot>
    <slot name="content"></slot>
</div>`,
                    },
                    'sw-card-view': true,
                    'mt-card': {
                        template: `
    <div class="sw-card-stub">
        <slot></slot>
        <slot name="grid"></slot>
    </div>
    `,
                    },
                    'sw-button-process': await wrapTestComponent('sw-button-process'),
                    'sw-text-field': await wrapTestComponent('sw-text-field', {
                        sync: true,
                    }),
                    'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
                    'sw-block-field': await wrapTestComponent('sw-block-field'),
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-field-error': await wrapTestComponent('sw-field-error'),
                    'sw-upload-listener': true,
                    'sw-media-upload-v2': true,
                    'sw-select-field': true,

                    'sw-entity-multi-select': true,
                    'sw-single-select': true,
                    'sw-data-grid': {
                        props: ['dataSource'],
                        template: `
                        <div>
                            <template v-for="item in dataSource">
                                <slot name="actions" v-bind="{ item }"></slot>
                            </template>
                        </div>
                    `,
                    },
                    'sw-context-menu-item': true,
                    'sw-skeleton': true,
                    'sw-loader': true,
                    'sw-media-modal-v2': true,

                    'sw-text-field-deprecated': true,
                    'sw-help-text': true,
                    'sw-inheritance-switch': true,
                    'sw-field-copyable': true,
                    'sw-ai-copilot-badge': true,
                    ...options.global.stubs,
                },
            },
        },
    );

    // wait until all loading promises are done
    await flushPromises();

    return wrapper;
}

describe('modules/sw-users-permissions/page/sw-users-permissions-user-detail', () => {
    beforeAll(() => {
        Shopware.Service().register('timezoneService', () => {
            return new TimezoneService();
        });
    });

    beforeEach(async () => {
        // Setup spy before each test since restoreMocks: true in jest.config.js
        // automatically restores mocks after each test
        jest.spyOn(Shopware.ExtensionAPI, 'publishData').mockImplementation(() => {});

        Shopware.Store.get('session').languageId = '123456789';
        Shopware.Store.get('session').setCurrentUser({ id: 'current-user', admin: true });
        wrapper = await createWrapper();
    });

    afterEach(async () => {
        // Unmount need to be called here manually because the publishData cleanup does
        // not work with automatic unmount
        await wrapper.unmount();
        Shopware.Store.get('session').languageId = '';
        Shopware.Store.get('session').removeCurrentUser();
    });

    /**
     * Non-admin editors could toggle the admin flag, making the whole user save fail with 403.
     * @regression
     * @see https://github.com/shopware/shopware/pull/20285
     */
    it.each([
        [true, false],
        [false, true],
    ])('should render the admin switch with admin %s as disabled %s', async (isAdmin, expectedDisabled) => {
        Shopware.Store.get('session').setCurrentUser({ admin: isAdmin });

        wrapper = await createWrapper(['users_and_permissions.editor']);
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        const adminSwitch = wrapper.find('.sw-settings-user-detail__grid-is-admin input');

        expect(adminSwitch.exists()).toBe(true);
        expect(adminSwitch.element.disabled).toBe(expectedDisabled);
    });

    it('should contain all fields', async () => {
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        const fieldFirstName = wrapper.findComponent('.sw-settings-user-detail__grid-firstName');
        const fieldLastName = wrapper.findComponent('.sw-settings-user-detail__grid-lastName');
        const fieldEmail = wrapper.findComponent('.sw-settings-user-detail__grid-eMail');
        const fieldUsername = wrapper.findComponent('.sw-settings-user-detail__grid-username');
        const fieldProfilePicture = wrapper.findComponent('.sw-settings-user-detail__grid-profile-picture');
        const fieldPassword = wrapper.findComponent('.sw-settings-user-detail__grid-password');
        const fieldLanguage = wrapper.findComponent('.sw-settings-user-detail__grid-language');
        const fieldActive = wrapper.findComponent('.sw-settings-user-detail__grid-active');

        expect(fieldFirstName.exists()).toBeTruthy();
        expect(fieldLastName.exists()).toBeTruthy();
        expect(fieldEmail.exists()).toBeTruthy();
        expect(fieldUsername.exists()).toBeTruthy();
        expect(fieldProfilePicture.exists()).toBeTruthy();
        expect(fieldPassword.exists()).toBeTruthy();
        expect(fieldLanguage.exists()).toBeTruthy();
        expect(fieldActive.exists()).toBeTruthy();

        expect(fieldFirstName.props('modelValue')).toBe('');
        expect(fieldLastName.props('modelValue')).toBe('admin');
        expect(fieldEmail.props('modelValue')).toBe('info@shopware.com');
        expect(fieldUsername.props('modelValue')).toBe('admin');
        expect(fieldProfilePicture.attributes('value')).toBeUndefined();
        expect(fieldPassword.attributes('value')).toBeUndefined();
        expect(fieldLanguage.props('modelValue')).toBe('7dc07b43229843d387bb5f59233c2d66');
        expect(fieldActive.props('modelValue')).toBe(true);
    });

    it('should contain all fields with a given user', async () => {
        await wrapper.setData({
            user: {
                localeId: '12345',
                username: 'maxmuster',
                firstName: 'Max',
                lastName: 'Mustermann',
                email: 'max@mustermann.com',
                active: false,
            },
            isLoading: false,
        });
        await flushPromises();

        const fieldFirstName = wrapper.findComponent('.sw-settings-user-detail__grid-firstName');
        const fieldLastName = wrapper.findComponent('.sw-settings-user-detail__grid-lastName');
        const fieldEmail = wrapper.findComponent('.sw-settings-user-detail__grid-eMail');
        const fieldUsername = wrapper.findComponent('.sw-settings-user-detail__grid-username');
        const fieldProfilePicture = wrapper.findComponent('.sw-settings-user-detail__grid-profile-picture');
        const fieldPassword = wrapper.findComponent('.sw-settings-user-detail__grid-password');
        const fieldLanguage = wrapper.findComponent('.sw-settings-user-detail__grid-language');
        const fieldActive = wrapper.findComponent('.sw-settings-user-detail__grid-active');

        expect(fieldFirstName.exists()).toBeTruthy();
        expect(fieldLastName.exists()).toBeTruthy();
        expect(fieldEmail.exists()).toBeTruthy();
        expect(fieldUsername.exists()).toBeTruthy();
        expect(fieldProfilePicture.exists()).toBeTruthy();
        expect(fieldPassword.exists()).toBeTruthy();
        expect(fieldLanguage.exists()).toBeTruthy();
        expect(fieldActive.exists()).toBeTruthy();

        expect(fieldFirstName.props('modelValue')).toBe('Max');
        expect(fieldLastName.props('modelValue')).toBe('Mustermann');
        expect(fieldEmail.props('modelValue')).toBe('max@mustermann.com');
        expect(fieldUsername.props('modelValue')).toBe('maxmuster');
        expect(fieldProfilePicture.attributes('value')).toBeUndefined();
        expect(fieldPassword.attributes('value')).toBeUndefined();
        expect(fieldLanguage.props('modelValue')).toBe('12345');
        expect(fieldActive.props('modelValue')).toBe(false);
    });

    it('should enable the tooltip warning when user is admin', async () => {
        wrapper = await createWrapper('users_and_permissions.editor');
        await wrapper.setData({
            user: {
                admin: true,
                localeId: '12345',
                username: 'maxmuster',
                firstName: 'Max',
                lastName: 'Mustermann',
                email: 'max@mustermann.com',
            },
            isLoading: false,
        });

        const aclRolesSelect = wrapper.find('.sw-settings-user-detail__grid-aclRoles');

        expect(aclRolesSelect.attributes()['data-tooltip-message']).toBe(
            'sw-users-permissions.users.user-detail.disabledRoleSelectWarning',
        );

        expect(aclRolesSelect.attributes()['data-tooltip-disabled']).toBe('false');
    });

    it('should disable the tooltip warning when user is not admin', async () => {
        wrapper = await createWrapper('users_and_permissions.editor');
        await wrapper.setData({
            user: {
                admin: false,
                localeId: '12345',
                username: 'maxmuster',
                firstName: 'Max',
                lastName: 'Mustermann',
                email: 'max@mustermann.com',
            },
            isLoading: false,
        });

        const aclRolesSelect = wrapper.find('.sw-settings-user-detail__grid-aclRoles');

        expect(aclRolesSelect.attributes()['data-tooltip-disabled']).toBe('true');
    });

    it('should disable all fields when user has not editor rights', async () => {
        await wrapper.setData({
            isLoading: false,
            user: {
                admin: false,
                localeId: '12345',
                username: 'maxmuster',
                firstName: 'Max',
                lastName: 'Mustermann',
                email: 'max@mustermann.com',
                active: true,
            },
            integrations: [{}],
        });
        await flushPromises();

        const fieldFirstName = wrapper.findComponent('.sw-settings-user-detail__grid-firstName');
        const fieldLastName = wrapper.findComponent('.sw-settings-user-detail__grid-lastName');
        const fieldEmail = wrapper.findComponent('.sw-settings-user-detail__grid-eMail');
        const fieldUsername = wrapper.findComponent('.sw-settings-user-detail__grid-username');
        const fieldProfilePicture = wrapper.findComponent('.sw-settings-user-detail__grid-profile-picture');
        const fieldPassword = wrapper.findByLabel('sw-users-permissions.users.user-detail.labelPassword');
        const fieldLanguage = wrapper.findComponent('.sw-settings-user-detail__grid-language');
        const fieldActive = wrapper.findComponent('.sw-settings-user-detail__grid-active');
        const contextMenuItemEdit = wrapper.findComponent('.sw-settings-user-detail__grid-context-menu-edit');
        const contextMenuItemDelete = wrapper.findComponent('.sw-settings-user-detail__grid-context-menu-delete');

        expect(fieldFirstName.props('disabled')).toBe(true);
        expect(fieldLastName.props('disabled')).toBe(true);
        expect(fieldEmail.props('disabled')).toBe(true);
        expect(fieldUsername.props('disabled')).toBe(true);
        expect(fieldProfilePicture.attributes().disabled).toBe('true');
        expect(fieldPassword.attributes('disabled')).toBeDefined();
        expect(fieldLanguage.props().disabled).toBe(true);
        expect(fieldActive.props().disabled).toBe(true);
        expect(contextMenuItemEdit.attributes().disabled).toBe('true');
        expect(contextMenuItemDelete.attributes().disabled).toBe('true');
    });

    it('should enable all fields when user has not editor rights', async () => {
        wrapper = await createWrapper('users_and_permissions.editor');

        await wrapper.setData({
            isLoading: false,
            user: {
                admin: false,
                localeId: '12345',
                username: 'maxmuster',
                firstName: 'Max',
                lastName: 'Mustermann',
                email: 'max@mustermann.com',
                active: true,
            },
            integrations: [{}],
        });

        const fieldFirstName = wrapper.find('.sw-settings-user-detail__grid-firstName');
        const fieldLastName = wrapper.find('.sw-settings-user-detail__grid-lastName');
        const fieldEmail = wrapper.find('.sw-settings-user-detail__grid-eMail');
        const fieldUsername = wrapper.find('.sw-settings-user-detail__grid-username');
        const fieldProfilePicture = wrapper.find('.sw-settings-user-detail__grid-profile-picture');
        const fieldPassword = wrapper.find('.sw-settings-user-detail__grid-password');
        const fieldLanguage = wrapper.find('.sw-settings-user-detail__grid-language');
        const fieldActive = wrapper.find('.sw-settings-user-detail__grid-active');
        const contextMenuItemEdit = wrapper.find('.sw-settings-user-detail__grid-context-menu-edit');
        const contextMenuItemDelete = wrapper.find('.sw-settings-user-detail__grid-context-menu-delete');

        expect(fieldFirstName.attributes().disabled).toBeUndefined();
        expect(fieldLastName.attributes().disabled).toBeUndefined();
        expect(fieldEmail.attributes().disabled).toBeUndefined();
        expect(fieldUsername.attributes().disabled).toBeUndefined();
        expect(fieldProfilePicture.attributes().disabled).toBeUndefined();
        expect(fieldPassword.attributes().disabled).toBeUndefined();
        expect(fieldLanguage.attributes().disabled).toBeUndefined();
        expect(fieldActive.attributes().disabled).toBeUndefined();
        expect(contextMenuItemEdit.attributes().disabled).toBeUndefined();
        expect(contextMenuItemDelete.attributes().disabled).toBeUndefined();
    });

    it('should not allow deactivating the current user', async () => {
        wrapper = await createWrapper('users_and_permissions.editor');

        await wrapper.setData({
            isLoading: false,
            userId: 'current-user-id',
            currentUser: {
                id: 'current-user-id',
            },
            user: {
                id: 'current-user-id',
                admin: false,
                localeId: '12345',
                username: 'maxmuster',
                firstName: 'Max',
                lastName: 'Mustermann',
                email: 'max@mustermann.com',
                active: true,
            },
        });

        const fieldActive = wrapper.findComponent('.sw-settings-user-detail__grid-active');

        expect(fieldActive.props().disabled).toBe(true);
    });

    it('should show the theme select only for the own user', async () => {
        wrapper = await createWrapper('users_and_permissions.editor');

        await wrapper.setData({
            isLoading: false,
            userId: 'current-user-id',
            currentUser: { id: 'current-user-id' },
            user: { id: 'current-user-id', localeId: '12345' },
        });

        expect(wrapper.find('.sw-settings-user-detail__grid-theme').exists()).toBe(true);

        await wrapper.setData({
            userId: 'other-user-id',
            user: { id: 'other-user-id', localeId: '12345' },
        });

        expect(wrapper.find('.sw-settings-user-detail__grid-theme').exists()).toBe(false);
    });

    it('should show the module icon colors select only for the own user', async () => {
        wrapper = await createWrapper('users_and_permissions.editor');

        await wrapper.setData({
            isLoading: false,
            userId: 'current-user-id',
            currentUser: { id: 'current-user-id' },
            user: { id: 'current-user-id', localeId: '12345' },
        });

        expect(wrapper.find('.sw-settings-user-detail__grid-module-icon-colors').exists()).toBe(true);

        await wrapper.setData({
            userId: 'other-user-id',
            user: { id: 'other-user-id', localeId: '12345' },
        });

        expect(wrapper.find('.sw-settings-user-detail__grid-module-icon-colors').exists()).toBe(false);
    });

    it('should map the module icon colors preference to the select options', async () => {
        useModuleIconColors().enabled.value = true;

        expect(wrapper.vm.userModuleIconColors).toBe('module');

        wrapper.vm.userModuleIconColors = 'neutral';

        expect(wrapper.vm.userModuleIconColorsSelection).toBe(false);
        expect(wrapper.vm.userModuleIconColors).toBe('neutral');

        useModuleIconColors().enabled.value = false;
    });

    it('should persist the selected module icon colors as a boolean on save', async () => {
        Shopware.Application.$container.resetProviders();
        Shopware.Application.addServiceProvider('localeHelper', () => ({ setLocaleWithId: () => Promise.resolve() }));
        const upsert = jest.spyOn(Shopware.Service('userConfigService'), 'upsert').mockResolvedValue();
        useModuleIconColors().enabled.value = true;

        wrapper.vm.userModuleIconColors = 'neutral';
        await wrapper.vm.saveUser();
        await flushPromises();

        expect(upsert).toHaveBeenCalledWith({
            [USER_MODULE_ICON_COLORS_CONFIG_KEY]: { enabled: false },
        });
        expect(useModuleIconColors().enabled.value).toBe(false);
        expect(wrapper.vm.userModuleIconColorsSelection).toBeNull();
        expect(wrapper.vm.userModuleIconColors).toBe('neutral');
    });

    it('should change the password', async () => {
        wrapper = await createWrapper('users_and_permissions.editor', {
            global: {
                stubs: {
                    'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                },
            },
        });
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        expect(wrapper.vm.user.password).toBeUndefined();

        const fieldPasswordInput = wrapper.find('.sw-settings-user-detail__grid-password input');
        expect(fieldPasswordInput.element.value).toBe('');

        await fieldPasswordInput.setValue('fooBar');
        await fieldPasswordInput.trigger('change');
        await flushPromises();

        expect(wrapper.vm.user.password).toBe('fooBar');
    });

    it('should delete the password when input is empty', async () => {
        wrapper = await createWrapper('users_and_permissions.editor', {
            global: {
                stubs: {
                    'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                },
            },
        });
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        expect(wrapper.vm.user.password).toBeUndefined();

        const fieldPasswordInput = wrapper.find('.sw-settings-user-detail__grid-password input');
        expect(fieldPasswordInput.element.value).toBe('');

        await fieldPasswordInput.setValue('fooBar');
        await fieldPasswordInput.trigger('change');
        await flushPromises();

        expect(wrapper.vm.user.password).toBe('fooBar');

        await fieldPasswordInput.setValue('');
        await fieldPasswordInput.trigger('change');
        await flushPromises();

        expect(wrapper.vm.user.password).toBeUndefined();
    });

    it('should send a request with the new password', async () => {
        wrapper = await createWrapper('users_and_permissions.editor', {
            global: {
                stubs: {
                    'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                },
            },
        });
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        expect(wrapper.vm.user.password).toBeUndefined();

        const fieldPasswordInput = wrapper.find('.sw-settings-user-detail__grid-password input');
        expect(fieldPasswordInput.element.value).toBe('');

        await fieldPasswordInput.setValue('fooBar');
        await fieldPasswordInput.trigger('change');
        await flushPromises();

        expect(wrapper.vm.user.password).toBe('fooBar');
    });

    it('should not send a request when user clears the password field', async () => {
        wrapper = await createWrapper('users_and_permissions.editor', {
            global: {
                stubs: {
                    'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                },
            },
        });
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        expect(wrapper.vm.user.password).toBeUndefined();

        const fieldPasswordInput = wrapper.find('.sw-settings-user-detail__grid-password input');
        expect(fieldPasswordInput.element.value).toBe('');

        await fieldPasswordInput.setValue('fooBar');
        await fieldPasswordInput.trigger('change');
        await flushPromises();

        expect(wrapper.vm.user.password).toBe('fooBar');

        await fieldPasswordInput.setValue('');
        await fieldPasswordInput.trigger('change');
        await flushPromises();

        expect(wrapper.vm.user.password).toBeUndefined();
    });

    it('should update data onDropMedia item', async () => {
        const mediaId = '2142';
        const mediaItem = { id: mediaId };

        wrapper = await createWrapper('users_and_permissions.editor');
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        wrapper.vm.onDropMedia(mediaItem);
        await flushPromises();

        expect(wrapper.vm.user.avatarId).toBe(mediaId);
        expect(wrapper.vm.user.avatarMedia.id).toBe(mediaId);
        expect(wrapper.vm.mediaItem.id).toBe(mediaId);
    });

    it('should set media data', async () => {
        const mediaId = '2142';
        const mediaItem = { id: mediaId };

        wrapper = await createWrapper('users_and_permissions.editor');
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        expect(wrapper.vm.mediaDefaultFolderId).toBe('1234');

        wrapper.vm.onMediaSelectionChange([mediaItem]);
        await flushPromises();

        expect(wrapper.vm.mediaItem.id).toBe(mediaId);
        expect(wrapper.vm.user.avatarId).toBe(mediaId);
        expect(wrapper.vm.user.avatarMedia.id).toBe(mediaId);
    });

    it('should publish current user and editing user', async () => {
        expect(Shopware.ExtensionAPI.publishData).toHaveBeenCalledTimes(2);

        expect(Shopware.ExtensionAPI.publishData).toHaveBeenNthCalledWith(1, {
            id: 'sw-users-permissions-user-detail__currentUser',
            path: 'currentUser',
            scope: expect.anything(),
        });

        expect(Shopware.ExtensionAPI.publishData).toHaveBeenNthCalledWith(2, {
            id: 'sw-users-permissions-user-detail__user',
            path: 'user',
            scope: expect.anything(),
        });
    });

    /**
     * Changing the own password showed a save error and logged the user out.
     * @regression
     * @see https://github.com/shopware/shopware/issues/7606
     */
    it('should update the auth token if user password is changed', async () => {
        Shopware.Application.$container.resetProviders();
        Shopware.Application.addServiceProvider('localeHelper', () => ({ setLocaleWithId: () => Promise.resolve() }));
        wrapper.vm.user.password = 'newPassword';
        await wrapper.vm.saveUser();
        await flushPromises();

        expect(mockedLoginService.verifyUserToken).toHaveBeenCalledWith('newPassword');
        expect(mockedLoginService.setBearerAuthentication).toHaveBeenCalledWith({ access: 'verifiedToken' });
    });

    it('should not update the auth token if user password is not changed', async () => {
        Shopware.Application.$container.resetProviders();
        Shopware.Application.addServiceProvider('localeHelper', () => ({ setLocaleWithId: () => Promise.resolve() }));
        await wrapper.vm.saveUser();
        await flushPromises();

        expect(mockedLoginService.verifyUserToken).not.toHaveBeenCalled();
        expect(mockedLoginService.setBearerAuthentication).not.toHaveBeenCalled();
    });

    /**
     * Saving another user re-authenticated with that user's password and failed.
     * @regression
     * @see https://github.com/shopware/shopware/issues/12040
     */
    it('should not update the auth token if user a different user then the currently logged in user is changed', async () => {
        Shopware.Application.$container.resetProviders();
        Shopware.Application.addServiceProvider('localeHelper', () => ({ setLocaleWithId: () => Promise.resolve() }));
        wrapper.vm.user.password = 'newPassword';
        wrapper.vm.user.id = 'randomId';
        await wrapper.vm.saveUser();
        await flushPromises();

        expect(mockedLoginService.verifyUserToken).not.toHaveBeenCalled();
        expect(mockedLoginService.setBearerAuthentication).not.toHaveBeenCalled();
    });

    /**
     * The user detail page kept loading forever after a duplicate email.
     * @regression
     * @see https://github.com/shopware/shopware/pull/17062
     */
    it('should stop loading when the email is already used', async () => {
        const saveSpy = jest.spyOn(wrapper.vm.userRepository, 'save');
        jest.spyOn(wrapper.vm, 'checkEmail').mockResolvedValue(false);

        await wrapper.setData({
            currentUser: { id: 'current-user-id' },
            user: {
                id: 'edited-user-id',
                email: 'info@shopware.com',
            },
            isLoading: false,
        });

        await wrapper.vm.saveUser();

        expect(wrapper.vm.isLoading).toBe(false);
        expect(saveSpy).not.toHaveBeenCalled();
    });

    it.each([
        ['USER__USERNAME_NOT_UNIQUE', 'global.error-codes.USER__USERNAME_NOT_UNIQUE'],
        ['OTHER_ERROR', 'sw-users-permissions.users.user-detail.notification.saveError.message'],
    ])('shows the expected save notification for %s', async (code, message) => {
        jest.spyOn(console, 'warn').mockImplementation(() => {});
        const error = { response: { data: { errors: [{ code }] } } };
        const save = jest.fn().mockRejectedValue(error);
        const notification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        await wrapper.unmount();
        wrapper = await createWrapper(
            ['users_and_permissions.editor'],
            {
                global: {
                    config: { errorHandler: jest.fn() },
                    stubs: {},
                },
            },
            save,
        );

        await wrapper.find('.sw-settings-user-detail__save-action').trigger('click');
        await flushPromises();

        expect(notification).toHaveBeenCalledWith(expect.objectContaining({ message }));
        expect(save).toHaveBeenCalled();
    });

    it('should save with the context of the user verification', async () => {
        const context = { ...Shopware.Context.api, authToken: { access: 'verified-token' } };
        userVerificationService.verify.mockResolvedValueOnce(context);
        const save = jest.fn(() => Promise.resolve());
        await wrapper.unmount();
        wrapper = await createWrapper(['users_and_permissions.editor'], { global: { stubs: {} } }, save);

        await wrapper.find('.sw-settings-user-detail__save-action').trigger('click');
        await flushPromises();

        expect(userVerificationService.verify).toHaveBeenCalledTimes(1);
        expect(save).toHaveBeenCalledWith(expect.anything(), context);
    });

    it('should not save when the user verification is cancelled', async () => {
        userVerificationService.verify.mockRejectedValueOnce(new Error('cancelled'));
        const save = jest.fn(() => Promise.resolve());
        await wrapper.unmount();
        wrapper = await createWrapper(['users_and_permissions.editor'], { global: { stubs: {} } }, save);

        await wrapper.find('.sw-settings-user-detail__save-action').trigger('click');
        await flushPromises();

        expect(save).not.toHaveBeenCalled();
        expect(wrapper.find('.sw-settings-user-detail__save-action').attributes('disabled')).toBeUndefined();
    });

    it('should stop loading when email validation fails', async () => {
        jest.spyOn(console, 'warn').mockImplementation(() => {});
        const saveSpy = jest.spyOn(wrapper.vm.userRepository, 'save');
        jest.spyOn(wrapper.vm, 'checkEmail').mockRejectedValue(new Error('Email validation failed'));

        await wrapper.setData({
            currentUser: { id: 'current-user-id' },
            user: {
                id: 'edited-user-id',
                email: 'info@shopware.com',
            },
            isLoading: false,
        });

        await expect(wrapper.vm.saveUser()).rejects.toThrow('Email validation failed');

        expect(wrapper.vm.isLoading).toBe(false);
        expect(saveSpy).not.toHaveBeenCalled();
    });

    it('should load the new user when the route id changes', async () => {
        await wrapper.unmount();

        const route = reactive({
            params: { id: 'first-id' },
            meta: { $module: { icon: 'regular-content' } },
        });
        const userGet = jest.fn((id) =>
            Promise.resolve({
                id,
                username: id,
                accessKeys: { entity: 'product' },
            }),
        );
        wrapper = await createWrapper('users_and_permissions.editor', {
            global: { stubs: {} },
            route,
            userGet,
        });
        await flushPromises();

        const usernameValue = () => wrapper.find('input[name="sw-field--user-username"]').element.value;

        expect(userGet).toHaveBeenLastCalledWith('first-id', expect.anything(), expect.anything());
        expect(usernameValue()).toBe('first-id');

        route.params.id = 'second-id';
        await flushPromises();

        expect(userGet).toHaveBeenCalledTimes(2);
        expect(userGet).toHaveBeenLastCalledWith('second-id', expect.anything(), expect.anything());
        expect(usernameValue()).toBe('second-id');
    });

    it('should drop the avatar and check results of the previous user when the route id changes', async () => {
        await wrapper.unmount();

        const route = reactive({
            params: { id: 'first-id' },
            meta: { $module: { icon: 'regular-content' } },
        });
        const userGet = jest.fn((id) =>
            Promise.resolve({
                id,
                username: id,
                accessKeys: { entity: 'product' },
            }),
        );
        wrapper = await createWrapper('users_and_permissions.editor', {
            global: {
                stubs: {
                    'sw-media-upload-v2': {
                        props: ['source'],
                        template: '<div class="sw-settings-user-detail__grid-profile-picture"></div>',
                    },
                },
            },
            route,
            userGet,
        });
        await flushPromises();

        const avatarSource = () => wrapper.getComponent('.sw-settings-user-detail__grid-profile-picture').props('source');
        const usernameError = () => wrapper.find('.sw-settings-user-detail__grid-username').attributes('error-message');

        await wrapper.setData({
            mediaItem: { id: 'first-avatar' },
            isUsernameUsed: true,
        });

        expect(avatarSource()).toEqual({ id: 'first-avatar' });
        expect(usernameError()).toBe('sw-users-permissions.users.user-detail.errorUsernameUsed');

        route.params.id = 'second-id';
        await flushPromises();

        expect(userGet).toHaveBeenLastCalledWith('second-id', expect.anything(), expect.anything());
        expect(wrapper.find('input[name="sw-field--user-username"]').element.value).toBe('second-id');
        expect(avatarSource()).toBeNull();
        expect(usernameError()).toBe('');
    });
});
