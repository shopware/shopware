/**
 * @sw-package framework
 */

import { config } from '@vue/test-utils';
import createWrapper, { registerAdminModules } from './create-wrapper';

describe('src/app/component/structure/sw-admin-menu: user loading', () => {
    const getUser = jest.fn(() => Promise.resolve({ data: { id: 'loaded-user', password: '' } }));

    async function createMenu({ sessionUser, onLoginListeners }) {
        Shopware.Store.get('session').setCurrentUser(sessionUser);

        const wrapper = await createWrapper({
            provide: {
                loginService: {
                    notifyOnLoginListener: () => onLoginListeners,
                },
                userService: { getUser },
            },
        });
        await flushPromises();

        return wrapper;
    }

    beforeAll(() => {
        Shopware.Store.get('session').currentLocale = 'en-GB';
        Shopware.Context.app.fallbackLocale = 'en-GB';

        registerAdminModules();
    });

    beforeEach(() => {
        config.global.stubs = {
            ...config.global.stubs,
            transition: false,
        };

        jest.spyOn(Shopware.Utils.debug, 'error').mockImplementation(() => true);

        Shopware.Store.get('settingsItems').settingsGroups.shop = [];
        Shopware.Store.get('settingsItems').settingsGroups.system = [];
        Shopware.Store.get('shopwareApps').apps = [];

        getUser.mockClear();
    });

    it('should use the user that was loaded at startup', async () => {
        const wrapper = await createMenu({
            sessionUser: { id: 'startup-user', aclRoles: [] },
            onLoginListeners: null,
        });

        expect(getUser).not.toHaveBeenCalled();
        expect(Shopware.Store.get('session').currentUser.id).toBe('startup-user');
        expect(wrapper.find('.sw-admin-menu__user-actions-toggle mt-loader-stub').exists()).toBe(false);
    });

    it('should load the user after a login', async () => {
        await createMenu({
            sessionUser: { id: 'previous-user', aclRoles: [] },
            onLoginListeners: [],
        });

        expect(getUser).toHaveBeenCalledTimes(1);
        expect(Shopware.Store.get('session').currentUser.id).toBe('loaded-user');
    });

    it('should load the user when the session has none', async () => {
        await createMenu({
            sessionUser: null,
            onLoginListeners: null,
        });

        expect(getUser).toHaveBeenCalledTimes(1);
        expect(Shopware.Store.get('session').currentUser.id).toBe('loaded-user');
    });
});
