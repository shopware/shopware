/**
 * @sw-package fundamentals@framework
 */
import { mount, RouterLinkStub } from '@vue/test-utils';
import EntityCollection from 'src/core/data/entity-collection.data';
import Criteria from 'src/core/data/criteria.data';
import 'src/app/mixin/translate-with-fallback.mixin';

const resetMfa = jest.fn();
const userVerificationService = {
    verify: jest.fn(() => Promise.resolve({ ...Shopware.Context.api })),
};

async function createWrapper(privileges = [], isSso = { isSso: false }, deleteFunction = () => {}) {
    return mount(
        await wrapTestComponent('sw-users-permissions-user-listing', {
            sync: true,
        }),
        {
            global: {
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
                    userService: { getMfaStates: async () => ({}), resetMfa },
                    loginService: { getLoginTemplateConfig: async () => ({ useDefault: true }) },
                    repositoryFactory: {
                        create: () => ({
                            search: () => {
                                return Promise.resolve(
                                    new EntityCollection(
                                        'user',
                                        'user',
                                        Shopware.Context.api,
                                        new Criteria(1),
                                        [
                                            {
                                                id: '019bff8c86e773e79ec5538c7b1edabc',
                                                username: 'maxmuster',
                                                firstName: 'Max',
                                                lastName: 'Mustermann',
                                                email: 'max@mustermann.com',
                                                active: false,
                                                aclRoles: [{ name: 'testRole' }],
                                            },
                                            {
                                                id: '019bff8c86e773e79ec5538c7b1ed571',
                                                username: 'admin',
                                                firstName: '',
                                                lastName: 'admin',
                                                email: 'info@shopware.com',
                                                active: true,
                                                aclRoles: [{ name: 'adminRole' }, { name: 'superUser' }],
                                            },
                                        ],
                                        1,
                                    ),
                                );
                            },
                            delete: deleteFunction,
                        }),
                    },
                    searchRankingService: {
                        isValidTerm: (term) => {
                            return term && term.trim().length >= 1;
                        },
                    },
                    ssoSettingsService: {
                        isSso: () => Promise.resolve(isSso),
                    },
                },
                mocks: {
                    $route: { query: '' },
                },
                stubs: {
                    'sw-user-sso-status-label': await wrapTestComponent('sw-user-sso-status-label'),
                    'sw-data-grid': await wrapTestComponent('sw-data-grid'),
                    'router-link': RouterLinkStub,
                    'sw-context-menu-item': {
                        template:
                            '<div class="sw-context-menu-item-stub" :disabled="disabled ? \'true\' : undefined"><slot /></div>',
                        props: ['disabled', 'routerLink', 'variant'],
                    },
                    'sw-user-sso-invitation-modal': true,
                    'sw-modal': { template: '<div><slot /><slot name="modal-footer" /></div>' },
                    'sw-container': true,
                    'sw-simple-search-field': true,
                    'sw-avatar': true,
                    'sw-pagination': true,
                    'sw-context-button': true,
                    'sw-data-grid-settings': true,
                    'sw-data-grid-column-boolean': true,
                    'sw-data-grid-inline-edit': true,
                    'sw-provide': true,
                    'sw-data-grid-skeleton': true,
                    'sw-color-badge': true,
                },
            },
        },
    );
}

describe('module/sw-users-permissions/components/sw-users-permissions-user-listing', () => {
    let wrapper;

    beforeEach(async () => {
        Shopware.Store.get('session').setCurrentUser({ id: 'current-user', admin: true });
        wrapper = await createWrapper();
    });

    afterEach(() => {
        wrapper.unmount();
        Shopware.Store.get('session').removeCurrentUser();
    });

    it('requires verification before issuing a ticket for the selected user', async () => {
        await flushPromises();
        resetMfa.mockResolvedValue('ticket');
        const reset = async () => {
            const action = wrapper
                .findAll('.sw-context-menu-item-stub')
                .find((item) => item.text().includes('global.mfa.resetTitle'));
            await action.trigger('click');
            const button = wrapper.findAll('button').find((item) => item.text().includes('global.mfa.resetTitle'));
            await button.trigger('click');
            await flushPromises();
        };
        userVerificationService.verify.mockRejectedValueOnce(new Error('cancelled'));
        await reset();
        expect(resetMfa).not.toHaveBeenCalled();
        userVerificationService.verify.mockResolvedValueOnce({ authToken: { access: 'verified' } });
        await reset();
        expect(resetMfa).toHaveBeenCalledWith('019bff8c86e773e79ec5538c7b1edabc', 'verified');
        expect(wrapper.get('code').text()).toBe('ticket');
    });

    it('should retain the deprecated password verification members', () => {
        expect(wrapper.vm.loginService).toBeDefined();
        expect(wrapper.vm.confirmPassword).toBe('');
        expect(wrapper.vm.isConfirmingPassword).toBe(false);
    });

    it('the data-grid should show the right columns', async () => {
        await flushPromises();

        const expectedColumns = [
            {
                property: 'username',
                label: 'sw-users-permissions.users.user-grid.labelUsername',
            },
            {
                property: 'firstName',
                label: 'sw-users-permissions.users.user-grid.labelFirstName',
            },
            {
                property: 'lastName',
                label: 'sw-users-permissions.users.user-grid.labelLastName',
            },
            {
                property: 'aclRoles',
                label: 'sw-users-permissions.users.user-grid.labelRoles',
            },
            {
                property: 'email',
                label: 'sw-users-permissions.users.user-grid.labelEmail',
            },
            {
                property: 'status',
                label: 'sw-users-permissions.users.user-grid.status',
            },
        ];

        expectedColumns.forEach((column) => {
            const label = wrapper.findByText('div', column.label);
            expect(label.exists()).toBe(true);

            const dataCell = wrapper.find('td', column.property);
            expect(dataCell.exists()).toBe(true);
        });
    });

    it('the data-grid should show the right columns with SSO', async () => {
        wrapper = await createWrapper(['users_and_permissions.creator'], { isSso: true });
        await flushPromises();

        const expectedColumns = [
            {
                property: 'email',
                label: 'sw-users-permissions.users.user-grid.labelEmail',
            },
            {
                property: 'aclRoles',
                label: 'sw-users-permissions.users.user-grid.labelRoles',
            },
            {
                property: 'status',
                label: 'sw-users-permissions.users.user-grid.status',
            },
        ];

        expectedColumns.forEach((column) => {
            const label = wrapper.findByText('div', column.label);
            expect(label.exists()).toBe(true);

            const dataCell = wrapper.find('td', column.property);
            expect(dataCell.exists()).toBe(true);
        });
    });

    it('the data-grid should get the right user data', async () => {
        await flushPromises();

        const expectedUser = [
            {
                username: 'maxmuster',
                firstName: 'Max',
                lastName: 'Mustermann',
                email: 'max@mustermann.com',
                active: false,
                aclRoles: ['testRole'],
            },
            {
                username: 'admin',
                firstName: '',
                lastName: 'admin',
                email: 'info@shopware.com',
                active: true,
                aclRoles: ['adminRole', 'superUser'],
            },
        ];

        const allAclRoles = wrapper.findAll('td.sw-data-grid__cell--aclRoles');
        allAclRoles.forEach((aclRole, index) => {
            expectedUser[index].aclRoles.forEach((role) => {
                expect(aclRole.text()).toContain(role);
            });
        });

        expectedUser.forEach((user) => {
            const userName = wrapper.findByText('a.sw-settings-user-list__columns', user.username);
            expect(userName.exists()).toBe(true);

            const firstName = wrapper.findByText('div.sw-data-grid__cell-content', user.firstName);
            expect(firstName.exists()).toBe(true);

            const lastName = wrapper.findByText('div.sw-data-grid__cell-content', user.lastName);
            expect(lastName.exists()).toBe(true);

            const email = wrapper.findByText('div.sw-data-grid__cell-content', user.email);
            expect(email.exists()).toBe(true);

            const activeText = user.active ? 'active' : 'inactive';
            const statusLabel = wrapper.findByText(
                '.sw-user-sso-status-label',
                `sw-users-permissions.sso.user-listing.status-label.${activeText}`,
            );
            expect(statusLabel.exists()).toBe(true);
        });
    });

    it('the data-grid should get the right user data with SSO', async () => {
        wrapper = await createWrapper(['users_and_permissions.creator'], { isSso: true });
        await flushPromises();

        const expectedUser = [
            {
                email: 'max@mustermann.com',
                active: false,
                aclRoles: ['testRole'],
            },
            {
                email: 'info@shopware.com',
                active: true,
                aclRoles: ['adminRole', 'superUser'],
            },
        ];

        const allAclRoles = wrapper.findAll('td.sw-data-grid__cell--aclRoles');
        allAclRoles.forEach((aclRole, index) => {
            expectedUser[index].aclRoles.forEach((role) => {
                expect(aclRole.text()).toContain(role);
            });
        });

        expectedUser.forEach((user) => {
            const email = wrapper.findByText('a.sw-settings-user-list__columns', user.email);
            expect(email.exists()).toBe(true);

            const activeText = user.active ? 'active' : 'inactive';
            const statusLabel = wrapper.findByText(
                '.sw-user-sso-status-label',
                `sw-users-permissions.sso.user-listing.status-label.${activeText}`,
            );
            expect(statusLabel.exists()).toBe(true);
        });
    });

    it('the card should contain the right title', async () => {
        const title = wrapper.findByText('div', 'sw-users-permissions.users.general.cardLabel');
        expect(title.exists()).toBe(true);
    });

    it('the add user button should be disabled', async () => {
        const addUser = wrapper.find('.sw-users-permissions-user-listing__add-user-button');
        expect(addUser.attributes('disabled')).toBeDefined();
    });

    it('the add user button should be enabled', async () => {
        wrapper = await createWrapper(['users_and_permissions.creator']);
        await flushPromises();

        const addUser = wrapper.find('.sw-users-permissions-user-listing__add-user-button');
        expect(addUser.attributes().disabled).toBeUndefined();
    });

    it('the context menu should be disabled', async () => {
        wrapper = await createWrapper([]);
        await flushPromises();

        const contextMenuEdit = wrapper.find('.sw-settings-user-list__user-view-action');
        const contextMenuDelete = wrapper.find('.sw-settings-user-list__user-delete-action');

        expect(contextMenuEdit.attributes().disabled).toBe('true');
        expect(contextMenuDelete.attributes().disabled).toBe('true');
    });

    it('the context menu edit should be enabled', async () => {
        wrapper = await createWrapper(['users_and_permissions.editor']);
        await flushPromises();

        const contextMenuEdit = wrapper.find('.sw-settings-user-list__user-view-action');
        const contextMenuDelete = wrapper.find('.sw-settings-user-list__user-delete-action');

        expect(contextMenuEdit.attributes().disabled).toBeUndefined();
        expect(contextMenuDelete.attributes().disabled).toBe('true');
    });

    it('the context menu delete should be enabled', async () => {
        wrapper = await createWrapper(['users_and_permissions.deleter']);
        await flushPromises();

        const contextMenuEdit = wrapper.find('.sw-settings-user-list__user-view-action');
        const contextMenuDelete = wrapper.find('.sw-settings-user-list__user-delete-action');

        expect(contextMenuEdit.attributes().disabled).toBe('true');
        expect(contextMenuDelete.attributes().disabled).toBeUndefined();
    });

    it.each([
        [false, false, true],
        [false, true, true],
        [true, true, true],
        [true, false, false],
    ])('enforces admin=%s and self=%s with delete disabled=%s', async (admin, self, disabled) => {
        const deleteUser = jest.fn().mockResolvedValue(undefined);
        wrapper = await createWrapper(['users_and_permissions.deleter'], { isSso: false }, deleteUser);
        await flushPromises();
        const user = { id: '019bff8c86e773e79ec5538c7b1edabc', firstName: 'Max', lastName: 'Mustermann' };
        Shopware.Store.get('session').setCurrentUser({ id: self ? user.id : 'current-user', admin });
        await flushPromises();

        expect(wrapper.find('.sw-settings-user-list__user-delete-action').attributes('disabled')).toBe(
            disabled ? 'true' : undefined,
        );
        const deleteAction = wrapper.findComponent('.sw-settings-user-list__user-delete-action');
        deleteAction.vm.$emit('click');
        await flushPromises();
        expect(wrapper.find('.sw-settings-user-list__delete-modal').exists()).toBe(!disabled);

        await wrapper.setData({ itemToDelete: user });
        wrapper.vm.deleteUser(Shopware.Context.api);
        await flushPromises();
        expect(deleteUser).toHaveBeenCalledTimes(disabled ? 0 : 1);
    });

    /** @characterization */
    it('rejects a delete confirmation after administrator permissions are revoked', async () => {
        const deleteUser = jest.fn().mockResolvedValue(undefined);
        wrapper = await createWrapper(['users_and_permissions.deleter'], { isSso: false }, deleteUser);
        await flushPromises();
        const deleteAction = wrapper.findComponent('.sw-settings-user-list__user-delete-action');
        deleteAction.vm.$emit('click');
        await flushPromises();

        Shopware.Store.get('session').setCurrentUser({ id: 'current-user', admin: false });
        await flushPromises();
        const confirmation = wrapper
            .findComponent('.sw-settings-user-list__delete-modal')
            .findAllComponents({ name: 'mt-button' })
            .find((button) => button.text() === 'global.default.delete');
        confirmation.vm.$emit('click');
        await flushPromises();

        expect(wrapper.find('.sw-settings-user-list__delete-modal').exists()).toBe(true);
        expect(userVerificationService.verify).not.toHaveBeenCalled();
        expect(deleteUser).not.toHaveBeenCalled();
    });

    it('should add avatar media as association', async () => {
        wrapper = await createWrapper(['users_and_permissions.editor']);
        await flushPromises();

        expect(wrapper.vm.userCriteria.associations[1].association).toBe('avatarMedia');
    });

    it('should show the default add user button', async () => {
        wrapper = await createWrapper(['users_and_permissions.creator']);
        await flushPromises();

        const addUserButton = wrapper.find('.sw-users-permissions-user-listing__add-user-button');
        expect(addUserButton.find('span').text()).toBe('sw-users-permissions.users.general.labelCreateNewUser');
    });

    it('should show the invite user button', async () => {
        wrapper = await createWrapper(['users_and_permissions.creator'], { isSso: true });
        await flushPromises();

        const addUserButton = wrapper.find('.sw-users-permissions-user-listing__add-user-button');
        expect(addUserButton.find('span').text()).toBe('sw-users-permissions.sso.inviteButtonLabel');
    });

    /**
     * Deleting a user asked for a password instead of using the verification modal.
     * @regression
     * @see https://github.com/shopware/shopware/issues/17565
     */
    it('should verify the user before deleting a user', async () => {
        const deleteFunction = jest.fn().mockResolvedValue(undefined);
        wrapper = await createWrapper(['users_and_permissions.deleter'], { isSso: false }, deleteFunction);
        userVerificationService.verify.mockReturnValueOnce(new Promise(() => {}));
        await flushPromises();

        await wrapper.find('.sw-settings-user-list__user-delete-action').trigger('click');
        await flushPromises();

        const confirmButton = wrapper
            .findAll('.sw-settings-user-list__delete-modal .mt-button')
            .find((button) => button.text() === 'global.default.delete');
        await confirmButton.trigger('click');
        await flushPromises();

        expect(userVerificationService.verify).toHaveBeenCalledTimes(1);
        expect(deleteFunction).not.toHaveBeenCalled();
    });

    it('should not delete the user when the verification is cancelled', async () => {
        const deleteFunction = jest.fn().mockResolvedValue(undefined);
        wrapper = await createWrapper(['users_and_permissions.deleter'], { isSso: false }, deleteFunction);
        userVerificationService.verify.mockRejectedValueOnce(new Error('cancelled'));
        Shopware.Store.get('session').setCurrentUser({ id: 'current-user', admin: true });
        await flushPromises();

        await wrapper.find('.sw-settings-user-list__user-delete-action').trigger('click');
        await flushPromises();

        const confirmButton = wrapper
            .findAll('.sw-settings-user-list__delete-modal .mt-button')
            .find((button) => button.text() === 'global.default.delete');
        await confirmButton.trigger('click');
        await flushPromises();

        expect(userVerificationService.verify).toHaveBeenCalledTimes(1);
        expect(deleteFunction).not.toHaveBeenCalled();
        expect(wrapper.find('.sw-settings-user-list__delete-modal').exists()).toBe(false);
    });

    it('should delete an SSO user without password verification', async () => {
        const deleteFunction = jest.fn().mockResolvedValue(undefined);
        wrapper = await createWrapper(['users_and_permissions.deleter'], { isSso: true }, deleteFunction);
        const user = { id: 'different-user', firstName: 'Max', lastName: 'Mustermann' };
        Shopware.Store.get('session').setCurrentUser({ id: 'current-user', admin: true });

        wrapper.vm.onDelete(user);
        wrapper.vm.onConfirmDelete(user);
        await flushPromises();

        expect(deleteFunction).toHaveBeenCalledWith(user.id, Shopware.Context.api);
    });

    /**
     * The user listing edit action skipped the password prompt and saving failed with 403.
     * @regression
     * @see https://github.com/shopware/shopware/issues/13888
     */
    it('should use the correct route for the Edit context menu item', async () => {
        wrapper = await createWrapper(['users_and_permissions.editor']);

        await flushPromises();

        const contextMenuEdit = wrapper.findComponent('.sw-settings-user-list__user-view-action');
        expect(contextMenuEdit.exists()).toBe(true);

        // Check that the router-link prop uses the correct route name
        const routerLinkProp = contextMenuEdit.vm.$props.routerLink;
        expect(routerLinkProp).toBeDefined();
        expect(routerLinkProp.name).toBe('sw.users.permissions.user.detail');
        expect(routerLinkProp.params.id).toBe('019bff8c86e773e79ec5538c7b1edabc');
    });

    /**
     * With SSO enabled, the user edit links pointed to the non-SSO user detail page.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14586
     */
    describe('edit routes with SSO', () => {
        /** @regression */
        it('should use the correct route for the Edit context menu item with SSO', async () => {
            wrapper = await createWrapper(['users_and_permissions.editor'], { isSso: true });

            await flushPromises();

            const contextMenuEdit = wrapper.findComponent('.sw-settings-user-list__user-view-action');
            expect(contextMenuEdit.exists()).toBe(true);

            // Check that the router-link prop uses the correct route name
            const routerLinkProp = contextMenuEdit.vm.$props.routerLink;
            expect(routerLinkProp).toBeDefined();
            expect(routerLinkProp.name).toBe('sw.users.permissions.user.sso.detail');
            expect(routerLinkProp.params.id).toBe('019bff8c86e773e79ec5538c7b1edabc');
        });

        /** @regression */
        it('should use the correct route for editing on the user name', async () => {
            wrapper = await createWrapper(['users_and_permissions.editor']);

            await flushPromises();

            const routerLink = wrapper.findComponent('.sw-settings-user-list__columns');
            expect(routerLink.exists()).toBe(true);

            // Check that the router-link prop uses the correct route name
            const routerLinkProp = routerLink.vm.$props.to;
            expect(routerLinkProp).toBeDefined();
            expect(routerLinkProp.name).toBe('sw.users.permissions.user.detail');
            expect(routerLinkProp.params.id).toBe('019bff8c86e773e79ec5538c7b1edabc');
        });

        /** @regression */
        it('should use the correct route for editing on the user name with SSO', async () => {
            wrapper = await createWrapper(['users_and_permissions.editor'], { isSso: true });

            await flushPromises();

            const routerLink = wrapper.findComponent('.sw-settings-user-list__columns');
            expect(routerLink.exists()).toBe(true);

            // Check that the router-link prop uses the correct route name
            const routerLinkProp = routerLink.vm.$props.to;
            expect(routerLinkProp).toBeDefined();
            expect(routerLinkProp.name).toBe('sw.users.permissions.user.sso.detail');
            expect(routerLinkProp.params.id).toBe('019bff8c86e773e79ec5538c7b1edabc');
        });
    });
});
