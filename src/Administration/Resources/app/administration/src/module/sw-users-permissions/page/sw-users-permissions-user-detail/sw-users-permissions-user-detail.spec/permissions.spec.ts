/**
 * @sw-package fundamentals@framework
 */
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';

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

    it.each([
        { admin: false, self: false, existing: true, editor: true, credentials: false, keys: false },
        { admin: false, self: true, existing: true, editor: true, credentials: true, keys: true },
        { admin: true, self: false, existing: true, editor: true, credentials: true, keys: true },
        { admin: false, self: false, existing: false, editor: true, credentials: true, keys: false },
        { admin: true, self: false, existing: false, editor: true, credentials: true, keys: false },
        { admin: false, self: true, existing: true, editor: false, credentials: false, keys: false },
        { admin: true, self: false, existing: true, editor: false, credentials: false, keys: false },
    ])('enforces credentials=$credentials and keys=$keys for $admin/$self/$existing/$editor', async (scenario) => {
        Shopware.Store.get('session').setCurrentUser({ id: 'current-user', admin: scenario.admin } as Entity<'user'>);
        const accessKeys = { get: jest.fn(), has: jest.fn(), add: jest.fn(), remove: jest.fn() };
        const generateKey = jest.fn();
        const field = { props: ['disabled'], template: '<input :disabled="disabled" />' };

        wrapper = shallowMount(await wrapTestComponent('sw-users-permissions-user-detail', { sync: true }), {
            global: {
                renderStubDefaultSlot: true,
                provide: {
                    acl: { can: () => scenario.editor, isAdmin: () => scenario.admin },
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
            user: { id: 'target-user', accessKeys },
            currentUser: { id: scenario.self ? 'target-user' : 'current-user' },
        });

        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-eMail').element.disabled).toBe(
            !scenario.credentials,
        );
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-password').element.disabled).toBe(
            !scenario.credentials,
        );
        expect(wrapper.get<HTMLInputElement>('.sw-settings-user-detail__grid-username').element.disabled).toBe(
            !scenario.editor,
        );
        expect(wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__save-action').element.disabled).toBe(
            !scenario.editor,
        );
        const buttons = wrapper.findAllComponents<ComponentPublicInstance>({ name: 'mt-button' });
        const addKey = buttons.find((button) => button.text().includes('addAccessKey'));
        expect(addKey?.get<HTMLButtonElement>('button').element.disabled).toBe(!scenario.keys);
        expect(wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__grid-context-menu-edit').element.disabled).toBe(
            !scenario.keys,
        );
        expect(wrapper.get<HTMLButtonElement>('.sw-settings-user-detail__grid-context-menu-delete').element.disabled).toBe(
            !scenario.keys,
        );

        if (!scenario.keys) {
            addKey?.vm.$emit('click');
            const editKey = wrapper.getComponent<ComponentPublicInstance>(
                '.sw-settings-user-detail__grid-context-menu-edit',
            );
            editKey.vm.$emit('click');
            await wrapper.setData({ currentIntegration: { id: 'key' }, showDeleteModal: 'key' });
            const saveKey = wrapper.getComponent<ComponentPublicInstance>(
                '.sw-settings-user-detail__detail .sw-settings-user-detail__save-action',
            );
            saveKey.vm.$emit('click');
            const modalButtons = wrapper.findAllComponents<ComponentPublicInstance>({ name: 'mt-button' });
            const deleteKey = modalButtons.find((button) => button.text() === 'global.default.delete');
            deleteKey?.vm.$emit('click');
        }

        expect(generateKey).not.toHaveBeenCalled();
        expect(accessKeys.get).not.toHaveBeenCalled();
        expect(accessKeys.add).not.toHaveBeenCalled();
        expect(accessKeys.remove).not.toHaveBeenCalled();
    });
});
