/**
 * @sw-package fundamentals@framework
 */
import { mount } from '@vue/test-utils';

const userVerificationService = {
    verify: jest.fn(() => Promise.resolve({ ...Shopware.Context.api })),
};

async function createWrapper(privileges = [], isSso = { isSso: false }, deleteFunction = () => {}) {
    return mount(
        await wrapTestComponent('sw-users-permissions-role-listing', {
            sync: true,
        }),
        {
            global: {
                renderStubDefaultSlot: true,
                provide: {
                    userVerificationService,
                    repositoryFactory: {
                        create: () => ({
                            search: () => Promise.resolve([]),
                            delete: deleteFunction,
                        }),
                    },
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier);
                        },
                    },
                    searchRankingService: {
                        isValidTerm: (term) => {
                            return term && term.trim().length >= 1;
                        },
                    },
                    ssoSettingsService: {
                        isSso: () => {
                            return Promise.resolve(isSso);
                        },
                    },
                },
                mocks: {
                    $t: (key, values) => (values?.name ? `${key} ${values.name}` : key),
                    $te: (key) => key === 'sw-users-permissions.roles.role-grid.notification.deleteError.TEST__ROLE_IN_USE',
                    $route: {
                        meta: {
                            $module: {
                                icon: 'regular-content',
                            },
                        },
                    },
                },
                stubs: {
                    'sw-container': true,
                    'sw-simple-search-field': true,
                    'sw-data-grid': {
                        props: ['dataSource'],
                        template: `
<div>
    <template v-for="item in dataSource">
        <slot name="actions" v-bind="{ item }"></slot>
        <slot name="action-modals" v-bind="{ item }"></slot>
    </template>
</div>
`,
                    },
                    'sw-context-menu-item': true,
                    'router-link': true,
                    'sw-pagination': true,
                    'sw-modal': {
                        template: `<div class="modal">
                            <slot></slot>
                            <slot name="modal-footer"></slot>
                        </div>`,
                    },
                },
            },
        },
    );
}

describe('module/sw-users-permissions/components/sw-users-permissions-role-listing', () => {
    let wrapper;

    beforeEach(async () => {
        wrapper = await createWrapper();
    });

    it('the card should contain the right title', async () => {
        const title = wrapper.findByText('h3', 'sw-users-permissions.roles.general.cardLabel');
        expect(title.exists()).toBe(true);
    });

    it('should disable the create button', async () => {
        const createButton = wrapper.find('.sw-users-permissions-role-listing__add-role-button');
        expect(createButton.attributes('disabled')).toBeDefined();
    });

    it('should enable the create button', async () => {
        wrapper = await createWrapper(['users_and_permissions.creator']);

        const createButton = wrapper.find('.sw-users-permissions-role-listing__add-role-button');
        expect(createButton.attributes().disabled).toBeUndefined();
    });

    it('should disable all context menu items', async () => {
        await wrapper.setData({
            roles: [{}, {}],
        });

        const contextMenuItemEdit = wrapper.find('.sw-users-permissions-role-listing__context-menu-edit');
        const contextMenuItemDelete = wrapper.find('.sw-users-permissions-role-listing__context-menu-delete');

        expect(contextMenuItemEdit.attributes().disabled).toBe('true');
        expect(contextMenuItemDelete.attributes().disabled).toBe('true');
    });

    it('should enable the edit context menu item', async () => {
        wrapper = await createWrapper(['users_and_permissions.editor']);
        await flushPromises();
        await wrapper.setData({
            roles: [{}, {}],
        });

        const contextMenuItemEdit = wrapper.find('.sw-users-permissions-role-listing__context-menu-edit');
        const contextMenuItemDelete = wrapper.find('.sw-users-permissions-role-listing__context-menu-delete');

        expect(contextMenuItemEdit.attributes().disabled).toBeUndefined();
        expect(contextMenuItemDelete.attributes().disabled).toBe('true');
    });

    it('should enable the delete context menu item', async () => {
        wrapper = await createWrapper(['users_and_permissions.deleter']);
        await flushPromises();
        await wrapper.setData({
            roles: [{}, {}],
        });

        const contextMenuItemEdit = wrapper.find('.sw-users-permissions-role-listing__context-menu-edit');
        const contextMenuItemDelete = wrapper.find('.sw-users-permissions-role-listing__context-menu-delete');

        expect(contextMenuItemEdit.attributes().disabled).toBe('true');
        expect(contextMenuItemDelete.attributes().disabled).toBeUndefined();
    });

    it('should emit the event when listing change', async () => {
        expect(wrapper.vm).toBeTruthy();

        const emittedGetList = wrapper.emitted('get-list');
        expect(emittedGetList.length).toBeGreaterThan(0);
    });

    it('should verify the user before deleting a role', async () => {
        const deleteFunction = jest.fn().mockReturnValue(Promise.resolve());
        wrapper = await createWrapper(
            ['users_and_permissions.deleter', 'users_and_permissions.editor'],
            { isSso: false },
            deleteFunction,
        );
        userVerificationService.verify.mockReturnValueOnce(new Promise(() => {}));

        await wrapper.setData({
            roles: [
                {
                    id: 'anyId',
                    name: 'anyName',
                },
            ],
        });

        await flushPromises();

        const contextMenuItemDelete = wrapper.find('.sw-users-permissions-role-listing__context-menu-delete');
        await contextMenuItemDelete.trigger('click');
        await flushPromises();

        const confirmButton = wrapper.find('.sw-users-permissions-role-listing__confirm-delete-button');
        await confirmButton.trigger('click');
        await flushPromises();

        expect(userVerificationService.verify).toHaveBeenCalledTimes(1);
        expect(deleteFunction).not.toHaveBeenCalled();
    });

    it('should not delete the role when the verification is cancelled', async () => {
        const deleteFunction = jest.fn().mockReturnValue(Promise.resolve());
        wrapper = await createWrapper(
            ['users_and_permissions.deleter', 'users_and_permissions.editor'],
            { isSso: false },
            deleteFunction,
        );
        userVerificationService.verify.mockRejectedValueOnce(new Error('cancelled'));

        await wrapper.setData({
            roles: [
                {
                    id: 'anyId',
                    name: 'anyName',
                },
            ],
        });
        await flushPromises();

        await wrapper.find('.sw-users-permissions-role-listing__context-menu-delete').trigger('click');
        await flushPromises();

        await wrapper.find('.sw-users-permissions-role-listing__confirm-delete-button').trigger('click');
        await flushPromises();

        expect(userVerificationService.verify).toHaveBeenCalledTimes(1);
        expect(deleteFunction).not.toHaveBeenCalled();
    });

    it('should delete role without pw confirmation', async () => {
        const deleteFunction = jest.fn().mockReturnValue(Promise.resolve());
        wrapper = await createWrapper(
            ['users_and_permissions.deleter', 'users_and_permissions.editor'],
            { isSso: true },
            deleteFunction,
        );

        await wrapper.setData({
            roles: [
                {
                    id: 'anyId',
                    name: 'anyName',
                },
            ],
        });

        await flushPromises();

        const contextMenuItemDelete = wrapper.find('.sw-users-permissions-role-listing__context-menu-delete');
        await contextMenuItemDelete.trigger('click');
        await flushPromises();

        const confirmButton = wrapper.find('.sw-users-permissions-role-listing__confirm-delete-button');
        await confirmButton.trigger('click');
        await flushPromises();

        expect(deleteFunction).toHaveBeenCalled();
    });

    it('names the reason when a role cannot be deleted for a known reason', async () => {
        const deleteFunction = jest.fn(() =>
            Promise.reject(
                Object.assign(new Error('refused'), {
                    response: { data: { errors: [{ code: 'TEST__ROLE_IN_USE', meta: { parameters: {} } }] } },
                }),
            ),
        );
        wrapper = await createWrapper(
            ['users_and_permissions.deleter', 'users_and_permissions.editor'],
            { isSso: true },
            deleteFunction,
        );
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        await wrapper.setData({ roles: [{ id: 'anyId', name: 'anyName' }] });
        await flushPromises();

        await wrapper.find('.sw-users-permissions-role-listing__context-menu-delete').trigger('click');
        await flushPromises();
        await wrapper.find('.sw-users-permissions-role-listing__confirm-delete-button').trigger('click');
        await flushPromises();

        expect(createNotification).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'error',
                message:
                    'sw-users-permissions.roles.role-grid.notification.deleteError.message anyName sw-users-permissions.roles.role-grid.notification.deleteError.TEST__ROLE_IN_USE',
            }),
        );
    });

    /**
     * The delete confirmation showed another role's name than the clicked one.
     * @regression
     * @see https://github.com/shopware/shopware/issues/19006
     */
    it('should show the name of the clicked role in the delete confirmation', async () => {
        wrapper = await createWrapper(['users_and_permissions.deleter', 'users_and_permissions.editor']);

        await wrapper.setData({
            roles: [
                {
                    id: 'firstRoleId',
                    name: 'First role',
                },
                {
                    id: 'secondRoleId',
                    name: 'Second role',
                },
            ],
        });
        await flushPromises();

        const contextMenuItemsDelete = wrapper.findAll('.sw-users-permissions-role-listing__context-menu-delete');
        await contextMenuItemsDelete.at(1).trigger('click');
        await flushPromises();

        const confirmDeleteTexts = wrapper.findAll('.sw-users-permissions-role-listing__confirm-delete-text');

        expect(confirmDeleteTexts).toHaveLength(1);
        expect(confirmDeleteTexts.at(0).text()).toContain('Second role');
    });
});
