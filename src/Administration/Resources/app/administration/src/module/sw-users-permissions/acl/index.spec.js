/**
 * @sw-package fundamentals@framework
 */

const addPrivilegeMappingEntryMock = jest.fn();

const originalShopwareService = Shopware.Service;

describe('src/module/sw-users-permissions/acl/index.js', () => {
    beforeAll(() => {
        Shopware.Service = () => {
            return {
                addPrivilegeMappingEntry: addPrivilegeMappingEntryMock,
            };
        };
    });

    beforeEach(async () => {
        jest.resetAllMocks();
        jest.resetModules();

        await import('./index');
    });

    afterAll(() => {
        Shopware.Service = originalShopwareService;
    });

    it('should register privilege mapping entry', () => {
        expect(addPrivilegeMappingEntryMock).toHaveBeenNthCalledWith(1, {
            category: 'permissions',
            parent: 'settings',
            key: 'users_and_permissions',
            roles: expect.any(Object),
        });
    });

    /**
     * Users and permissions viewers lacked read privileges and hit missing-privilege errors.
     * @regression
     * @see https://github.com/shopware/shopware/pull/16981
     */
    it('should include read privileges needed by the users and permissions viewer pages', () => {
        expect(addPrivilegeMappingEntryMock).toHaveBeenCalledTimes(1);

        const registeredRoles = addPrivilegeMappingEntryMock.mock.calls[0][0].roles;

        expect(registeredRoles.viewer.privileges).toEqual(
            expect.arrayContaining(['api_acl_privileges_additional_get', 'media_folder:read']),
        );
    });

    it('should let the users and permissions editor assign roles to a user and remove them', () => {
        const registeredRoles = addPrivilegeMappingEntryMock.mock.calls[0][0].roles;

        expect(registeredRoles.editor.privileges).toEqual(
            expect.arrayContaining(['acl_user_role:create', 'acl_user_role:delete']),
        );
    });
});
