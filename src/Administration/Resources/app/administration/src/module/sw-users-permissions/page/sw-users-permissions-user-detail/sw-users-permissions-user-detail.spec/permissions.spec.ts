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

    /**
     * @behavior
     * @see adr/2026-12-03-delegated-user-management-boundary.md
     */
    it.each([
        {
            admin: false,
            self: false,
            existing: true,
            editor: true,
            credentials: false,
            keys: false,
            mcp: false,
            targetAdmin: false,
        },
        {
            admin: false,
            self: true,
            existing: true,
            editor: true,
            credentials: true,
            keys: true,
            mcp: true,
            targetAdmin: false,
        },
        {
            admin: true,
            self: false,
            existing: true,
            editor: true,
            credentials: true,
            keys: true,
            mcp: true,
            targetAdmin: true,
        },
        {
            admin: false,
            self: false,
            existing: false,
            editor: true,
            credentials: true,
            keys: false,
            mcp: false,
            targetAdmin: false,
        },
        {
            admin: true,
            self: false,
            existing: false,
            editor: true,
            credentials: true,
            keys: false,
            mcp: true,
            targetAdmin: false,
        },
        {
            admin: false,
            self: true,
            existing: true,
            editor: false,
            credentials: false,
            keys: false,
            mcp: true,
            targetAdmin: false,
        },
        {
            admin: true,
            self: false,
            existing: true,
            editor: false,
            credentials: false,
            keys: false,
            mcp: true,
            targetAdmin: true,
        },
        {
            admin: false,
            self: false,
            existing: true,
            editor: false,
            credentials: false,
            keys: false,
            mcp: false,
            targetAdmin: false,
        },
        {
            admin: false,
            self: false,
            existing: true,
            editor: true,
            credentials: false,
            keys: false,
            mcp: false,
            targetAdmin: true,
        },
    ])('enforces credentials=$credentials and keys=$keys for $admin/$self/$existing/$editor', async (scenario) => {
        Shopware.Store.get('session').setCurrentUser({ id: 'current-user', admin: scenario.admin } as Entity<'user'>);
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
                                return scenario.mcp;
                            }

                            return privilege === 'user.update_profile' ? !scenario.editor : scenario.editor;
                        },
                        isAdmin: () => scenario.admin,
                    },
                    repositoryFactory: { create: () => ({}) },
                    integrationService: { generateKey },
                    userService: {},
                    loginService: {},
                    mediaDefaultFolderService: {},
                    userValidationService: {},
                },
                mocks: {
                    $route: {
                        params: { id: scenario.existing ? 'target-user' : undefined },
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
            userId: scenario.existing ? 'target-user' : '',
            user: { id: 'target-user', accessKeys, admin: scenario.targetAdmin },
            currentUser: { id: scenario.self ? 'target-user' : 'current-user' },
            keyRepository: { create: () => newKey },
        });

        expect(wrapper.find('[position-identifier="sw-users-permissions-user-detail-mcp-allowlist"]').exists()).toBe(
            scenario.mcp,
        );
        expect(wrapper.find('sw-integration-mcp-allowlist-stub').exists()).toBe(scenario.mcp);
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-eMail').element.disabled).toBe(
            !scenario.credentials,
        );
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-password').element.disabled).toBe(
            !scenario.credentials,
        );
        const expectedHelpText =
            scenario.editor && !scenario.credentials
                ? 'sw-users-permissions.users.user-detail.credentialsOwnershipHelpText'
                : undefined;
        expect(wrapper.get('.sw-settings-user-detail__grid-eMail').attributes('data-help-text')).toBe(expectedHelpText);
        expect(wrapper.get('.sw-settings-user-detail__grid-password').attributes('data-help-text')).toBe(expectedHelpText);
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-username').element.disabled).toBe(
            !scenario.editor || (scenario.existing && scenario.targetAdmin && !scenario.admin),
        );
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-active').element.disabled).toBe(
            scenario.self || !scenario.editor || (scenario.existing && scenario.targetAdmin && !scenario.admin),
        );
        // Editing another user's timezone follows the editor role, independently of personal profile access.
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-timezone').element.disabled).toBe(
            !scenario.editor,
        );
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-timezone').element.required).toBe(false);
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-timezone').element.value).toBe('UTC');
        expect(wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__save-action').element.disabled).toBe(
            !scenario.editor,
        );
        const buttons = wrapper.findAllComponents<ComponentPublicInstance>({ name: 'mt-button' });
        const addKey = buttons.find((button) => button.text().includes('addAccessKey'));
        expect(addKey?.get<HTMLButtonElement>('button').element.disabled).toBe(!scenario.keys);
        expect(addKey?.attributes('data-tooltip-message')).toBe(
            `sw-users-permissions.users.user-detail.${
                scenario.existing ? 'accessKeyOwnershipHelpText' : 'accessKeySaveUserHelpText'
            }`,
        );
        expect(addKey?.attributes('data-tooltip-disabled')).toBe(String(scenario.keys));
        expect(addKey?.attributes('data-tooltip-show-on-disabled')).toBe('true');
        expect(wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__grid-context-menu-edit').element.disabled).toBe(
            !scenario.keys,
        );
        expect(wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__grid-context-menu-delete').element.disabled).toBe(
            !scenario.keys,
        );

        addKey?.vm.$emit('click');
        await flushPromises();
        // A dialog opened before permissions changed must also reject the action.
        await wrapper.setData({ currentIntegration: newKey });
        const saveNewKey = wrapper.getComponent<ComponentPublicInstance>(
            '.sw-settings-user-detail__detail .sw-settings-user-detail__save-action',
        );
        saveNewKey.vm.$emit('click');
        await flushPromises();

        const editKey = wrapper.getComponent<ComponentPublicInstance>('.sw-settings-user-detail__grid-context-menu-edit');
        editKey.vm.$emit('click');
        await wrapper.setData({ currentIntegration: existingKey, showDeleteModal: existingKey.id });
        const saveExistingKey = wrapper.getComponent<ComponentPublicInstance>(
            '.sw-settings-user-detail__detail .sw-settings-user-detail__save-action',
        );
        saveExistingKey.vm.$emit('click');
        await flushPromises();
        const modalButtons = wrapper.findAllComponents<ComponentPublicInstance>({ name: 'mt-button' });
        const deleteKey = modalButtons.find((button) => button.text() === 'global.default.delete');
        deleteKey?.vm.$emit('click');
        await flushPromises();

        expect(generateKey).toHaveBeenCalledTimes(scenario.keys ? 1 : 0);
        expect(accessKeys.get).toHaveBeenCalledTimes(scenario.keys ? 1 : 0);
        expect(accessKeys.add.mock.calls).toEqual(scenario.keys ? [[newKey]] : []);
        expect(accessKeys.remove.mock.calls).toEqual(scenario.keys ? [[existingKey.id]] : []);

        const timezone = wrapper.getComponent<ComponentPublicInstance>('.sw-settings-user-detail__grid-timezone');
        timezone.vm.$emit('update:value', 'Europe/Berlin');
        await flushPromises();
        expect(timezone.get<HTMLInputElement>('input').element.value).toBe('Europe/Berlin');

        timezone.vm.$emit('update:value', null);
        await flushPromises();
        expect(timezone.get<HTMLInputElement>('input').element.value).toBe('UTC');
    });
});
