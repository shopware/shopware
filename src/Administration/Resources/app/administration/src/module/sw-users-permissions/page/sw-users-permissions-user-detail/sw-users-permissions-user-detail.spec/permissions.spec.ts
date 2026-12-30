/**
 * @sw-package fundamentals@framework
 */
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance, DirectiveBinding } from 'vue';

type TooltipOptions = {
    message: string;
    disabled?: boolean;
    showOnDisabledElements?: boolean;
};

type PermissionOptions = {
    admin?: boolean;
    self?: boolean;
    existing?: boolean;
    editor?: boolean;
    mcp?: boolean;
    targetAdmin?: boolean;
};

/**
 * @behavior
 * @see adr/2026-12-03-delegated-user-management-boundary.md
 */
describe('user detail permissions', () => {
    let wrapper: VueWrapper;

    beforeEach(() => {
        Shopware.Store.get('session').languageId = '';
        jest.spyOn(Shopware.ExtensionAPI, 'publishData').mockImplementation(() => () => {});
    });

    afterEach(() => {
        wrapper.unmount();
        Shopware.Store.get('session').removeCurrentUser();
    });

    async function createWrapper({
        admin = false,
        self = false,
        existing = true,
        editor = true,
        mcp = false,
        targetAdmin = false,
    }: PermissionOptions = {}) {
        Shopware.Store.get('session').setCurrentUser({ id: 'current-user', admin } as Entity<'user'>);
        const newKey = { id: 'new-key' };
        const existingKey = { id: 'key' };
        const accessKeys = {
            get: jest.fn(() => existingKey),
            has: jest.fn((id: string) => id === existingKey.id),
            add: jest.fn(),
            remove: jest.fn(),
        };
        const generateKey = jest.fn().mockResolvedValue({ accessKey: 'access-key', secretAccessKey: 'secret-key' });
        const field = {
            props: ['disabled', 'helpText', 'value'],
            template: '<input :disabled="disabled" :data-help-text="helpText" :value="value" />',
        };

        wrapper = shallowMount(await wrapTestComponent('sw-users-permissions-user-detail', { sync: true }), {
            global: {
                renderStubDefaultSlot: true,
                directives: {
                    tooltip: (el: HTMLElement, binding: DirectiveBinding<TooltipOptions>) => {
                        el.setAttribute('data-tooltip-message', binding.value.message);
                        el.setAttribute('data-tooltip-disabled', String(binding.value.disabled));
                        el.setAttribute('data-tooltip-show-on-disabled', String(binding.value.showOnDisabledElements));
                    },
                },
                provide: {
                    acl: {
                        can: (privilege: string) => {
                            if (privilege === 'integration_mcp.editor') {
                                return mcp;
                            }

                            return privilege === 'user.update_profile' ? !editor : editor;
                        },
                        isAdmin: () => admin,
                    },
                    repositoryFactory: { create: () => ({}) },
                    integrationService: { generateKey },
                    userService: {},
                    loginService: {},
                    mediaDefaultFolderService: {},
                    userValidationService: {},
                    userVerificationService: {},
                },
                mocks: {
                    $route: {
                        params: { id: existing ? 'target-user' : undefined },
                        meta: { $module: { icon: 'regular-content' } },
                    },
                    $device: { getSystemKey: () => 'CTRL' },
                },
                stubs: {
                    'sw-page': { template: '<div><slot name="smart-bar-actions" /><slot name="content" /></div>' },
                    'mt-card': { template: '<div><slot /><slot name="headerRight" /><slot name="grid" /></div>' },
                    'mt-text-field': field,
                    'mt-password-field': field,
                    'sw-single-select': field,
                    'mt-switch': field,
                    'sw-integration-mcp-allowlist': true,
                    'sw-button-process': { props: ['disabled'], template: '<button :disabled="disabled" />' },
                    'mt-button': {
                        name: 'mt-button',
                        props: ['disabled'],
                        template: '<button :disabled="disabled"><slot /></button>',
                    },
                    'sw-modal': { template: '<div><slot /><slot name="modal-footer" /></div>' },
                    'sw-data-grid': {
                        template: '<div><slot name="actions" :item="{ id: \'key\' }" /></div>',
                    },
                    'sw-context-menu-item': {
                        props: ['disabled'],
                        template: '<button :disabled="disabled"><slot /></button>',
                    },
                },
            },
        });

        await wrapper.setData({
            userId: existing ? 'target-user' : '',
            user: { id: 'target-user', accessKeys, admin: targetAdmin },
            currentUser: { id: self ? 'target-user' : 'current-user' },
            keyRepository: { create: () => newKey },
        });

        return { newKey, existingKey, accessKeys, generateKey };
    }

    /** @behavior */
    it.each([
        { name: 'another existing user', options: {}, disabled: true, help: true },
        { name: 'the current user', options: { self: true }, disabled: false, help: false },
        { name: 'an administrator', options: { admin: true }, disabled: false, help: false },
        { name: 'a new user', options: { existing: false }, disabled: false, help: false },
        { name: 'a new user as administrator', options: { existing: false, admin: true }, disabled: false, help: false },
        { name: 'the current user without editor', options: { self: true, editor: false }, disabled: true, help: false },
        { name: 'an administrator without editor', options: { admin: true, editor: false }, disabled: true, help: false },
        { name: 'another user without editor', options: { editor: false }, disabled: true, help: false },
    ])('sets credential fields and ownership help for $name', async ({ options, disabled, help }) => {
        await createWrapper(options);

        const helpText = help ? 'sw-users-permissions.users.user-detail.credentialsOwnershipHelpText' : undefined;
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-eMail').element.disabled).toBe(disabled);
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-password').element.disabled).toBe(disabled);
        expect(wrapper.get('.sw-settings-user-detail__grid-eMail').attributes('data-help-text')).toBe(helpText);
        expect(wrapper.get('.sw-settings-user-detail__grid-password').attributes('data-help-text')).toBe(helpText);
    });

    /** @behavior */
    it.each([
        { name: 'another regular user', options: {}, usernameDisabled: false, activeDisabled: false, help: false },
        {
            name: 'another administrator',
            options: { targetAdmin: true },
            usernameDisabled: true,
            activeDisabled: true,
            help: true,
        },
        {
            name: 'another administrator as administrator',
            options: { admin: true, targetAdmin: true },
            usernameDisabled: false,
            activeDisabled: false,
            help: false,
        },
        {
            name: 'a new user',
            options: { existing: false, targetAdmin: true },
            usernameDisabled: false,
            activeDisabled: false,
            help: false,
        },
        { name: 'the current user', options: { self: true }, usernameDisabled: false, activeDisabled: true, help: false },
        {
            name: 'a user without editor',
            options: { editor: false },
            usernameDisabled: true,
            activeDisabled: true,
            help: false,
        },
        {
            name: 'another administrator without editor',
            options: { targetAdmin: true, editor: false },
            usernameDisabled: true,
            activeDisabled: true,
            help: false,
        },
        {
            name: 'an administrator without editor',
            options: { admin: true, targetAdmin: true, editor: false },
            usernameDisabled: true,
            activeDisabled: true,
            help: false,
        },
    ])('sets username and active fields for $name', async ({ options, usernameDisabled, activeDisabled, help }) => {
        await createWrapper(options);

        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-username').element.disabled).toBe(
            usernameDisabled,
        );
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-active').element.disabled).toBe(activeDisabled);
        expect(wrapper.get('.sw-settings-user-detail__grid-username').attributes('data-help-text')).toBe(
            help ? 'sw-users-permissions.users.user-detail.adminUsernameHelpText' : undefined,
        );
        expect(wrapper.get('.sw-settings-user-detail__grid-active').attributes('data-help-text')).toBe(
            help ? 'sw-users-permissions.users.user-detail.adminActiveHelpText' : undefined,
        );
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/23576
     */
    it.each([true, false])('renders the MCP card only with integration_mcp.editor=%s', async (mcp) => {
        await createWrapper({ mcp });

        expect(wrapper.find('[position-identifier="sw-users-permissions-user-detail-mcp-allowlist"]').exists()).toBe(mcp);
        expect(wrapper.find('sw-integration-mcp-allowlist-stub').exists()).toBe(mcp);
    });

    describe.each([
        { name: 'another existing user', options: {}, allowed: false, tooltip: 'accessKeyOwnershipHelpText' },
        { name: 'the current user', options: { self: true }, allowed: true, tooltip: 'accessKeyOwnershipHelpText' },
        { name: 'an administrator', options: { admin: true }, allowed: true, tooltip: 'accessKeyOwnershipHelpText' },
        { name: 'a new user', options: { existing: false }, allowed: false, tooltip: 'accessKeySaveUserHelpText' },
        {
            name: 'a new user as administrator',
            options: { existing: false, admin: true },
            allowed: false,
            tooltip: 'accessKeySaveUserHelpText',
        },
        {
            name: 'the current user without editor',
            options: { self: true, editor: false },
            allowed: false,
            tooltip: 'accessKeyOwnershipHelpText',
        },
        {
            name: 'an administrator without editor',
            options: { admin: true, editor: false },
            allowed: false,
            tooltip: 'accessKeyOwnershipHelpText',
        },
        {
            name: 'another user without editor',
            options: { editor: false },
            allowed: false,
            tooltip: 'accessKeyOwnershipHelpText',
        },
    ])('access keys for $name', ({ options, allowed, tooltip }) => {
        /** @behavior */
        it('sets action availability and the create button tooltip', async () => {
            await createWrapper(options);

            const addKey = wrapper.getComponent<ComponentPublicInstance>('[data-tooltip-show-on-disabled="true"]');
            expect(addKey.get<HTMLButtonElement>('button').element.disabled).toBe(!allowed);
            expect(addKey.attributes('data-tooltip-message')).toBe(`sw-users-permissions.users.user-detail.${tooltip}`);
            expect(addKey.attributes('data-tooltip-disabled')).toBe(String(allowed));
            expect(wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__grid-context-menu-edit').element.disabled).toBe(
                !allowed,
            );
            expect(
                wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__grid-context-menu-delete').element.disabled,
            ).toBe(!allowed);
        });

        /** @behavior */
        it('guards key generation even when a disabled button emits a click', async () => {
            const { generateKey } = await createWrapper(options);

            wrapper.getComponent<ComponentPublicInstance>('[data-tooltip-show-on-disabled="true"]').vm.$emit('click');
            await flushPromises();

            expect(generateKey).toHaveBeenCalledTimes(allowed ? 1 : 0);
        });

        /** @behavior */
        it('guards adding a key from an already open dialog', async () => {
            const { newKey, accessKeys } = await createWrapper(options);
            await wrapper.setData({ currentIntegration: newKey });

            wrapper
                .getComponent<ComponentPublicInstance>(
                    '.sw-settings-user-detail__detail .sw-settings-user-detail__save-action',
                )
                .vm.$emit('click');
            await flushPromises();

            expect(accessKeys.add.mock.calls).toEqual(allowed ? [[newKey]] : []);
        });

        /** @behavior */
        it('guards opening an existing key and does not add it again on save', async () => {
            const { existingKey, accessKeys } = await createWrapper(options);

            wrapper
                .getComponent<ComponentPublicInstance>('.sw-settings-user-detail__grid-context-menu-edit')
                .vm.$emit('click');
            await wrapper.setData({ currentIntegration: existingKey });
            wrapper
                .getComponent<ComponentPublicInstance>(
                    '.sw-settings-user-detail__detail .sw-settings-user-detail__save-action',
                )
                .vm.$emit('click');
            await flushPromises();

            expect(accessKeys.get).toHaveBeenCalledTimes(allowed ? 1 : 0);
            expect(accessKeys.add).not.toHaveBeenCalled();
        });

        /** @behavior */
        it('guards deleting a key from an already open confirmation dialog', async () => {
            const { existingKey, accessKeys } = await createWrapper(options);
            await wrapper.setData({ showDeleteModal: existingKey.id });

            const deleteKey = wrapper
                .findAllComponents<ComponentPublicInstance>({ name: 'mt-button' })
                .find((button) => button.text() === 'global.default.delete');
            expect(deleteKey).toBeDefined();
            deleteKey?.vm.$emit('click');
            await flushPromises();

            expect(accessKeys.remove.mock.calls).toEqual(allowed ? [[existingKey.id]] : []);
        });
    });

    /** @behavior */
    it.each([true, false])('allows saving only with users_and_permissions.editor=%s', async (editor) => {
        await createWrapper({ editor });

        expect(wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__save-action').element.disabled).toBe(!editor);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/23576
     */
    it.each([true, false])('allows timezone editing only with users_and_permissions.editor=%s', async (editor) => {
        // Personal profile access is the opposite of the editor permission in the shared ACL stub.
        await createWrapper({ editor });

        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-timezone').element.disabled).toBe(!editor);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/23576
     */
    it('defaults the optional timezone to UTC and restores UTC when cleared', async () => {
        await createWrapper();

        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-timezone').element.required).toBe(false);
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-timezone').element.value).toBe('UTC');
        const timezone = wrapper.getComponent<ComponentPublicInstance>('.sw-settings-user-detail__grid-timezone');
        timezone.vm.$emit('update:value', 'Europe/Berlin');
        await flushPromises();
        expect(timezone.get<HTMLInputElement>('input').element.value).toBe('Europe/Berlin');

        timezone.vm.$emit('update:value', null);
        await flushPromises();
        expect(timezone.get<HTMLInputElement>('input').element.value).toBe('UTC');
    });
});
