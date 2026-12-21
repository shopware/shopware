/**
 * @sw-package framework
 */
import initContext from 'src/app/init/context.init';
import {
    getCurrency,
    getEnvironment,
    getLocale,
    getShopwareVersion,
    getModuleInformation,
    getAppInformation,
    getUserInformation,
    getUserTimezone,
    getShopId,
    getTheme,
} from '@shopware-ag/meteor-admin-sdk/es/context';
import { isService } from '@shopware-ag/meteor-admin-sdk/es/_private/context';
import { getId } from '@shopware-ag/meteor-admin-sdk/es/window';
import { publish } from '@shopware-ag/meteor-admin-sdk/es/channel';
import { nextTick } from 'vue';
import useTheme from 'src/app/composables/use-theme';
import ExtensionSdkService from 'src/core/service/api/extension-sdk.service';

jest.mock('@shopware-ag/meteor-admin-sdk/es/channel', () => {
    const actual = jest.requireActual('@shopware-ag/meteor-admin-sdk/es/channel');

    return {
        __esModule: true,
        ...actual,
        publish: jest.fn(actual.publish),
    };
});

describe('src/app/init/context.init.ts', () => {
    let aclTokenHandler;

    beforeAll(() => {
        const handle = jest.spyOn(Shopware.ExtensionAPI, 'handle');
        initContext();
        aclTokenHandler = handle.mock.calls.find(([type]) => type === 'contextAclToken')[1];
        handle.mockRestore();
    });

    beforeEach(() => {
        Shopware.Store.get('extensions').extensionsState = {};
        Shopware.Store.get('context').app.windowId = null;
    });

    it('should handle currency', async () => {
        await getCurrency().then((currency) => {
            expect(currency).toEqual(
                expect.objectContaining({
                    systemCurrencyId: expect.any(String),
                    systemCurrencyISOCode: expect.any(String),
                }),
            );
        });
    });

    it('should handle environment', async () => {
        await getEnvironment().then((environment) => {
            expect(environment).toEqual(expect.any(String));
        });
    });

    it('should handle locale', async () => {
        await getLocale().then((locale) => {
            expect(locale).toEqual(
                expect.objectContaining({
                    fallbackLocale: expect.any(String),
                    locale: expect.any(String),
                }),
            );
        });
    });

    it('should handle shopware version', async () => {
        await getShopwareVersion().then((version) => {
            expect(version).toEqual(expect.any(String));
        });
    });

    it('should handle module information', async () => {
        await getModuleInformation().then((moduleInformation) => {
            expect(moduleInformation).toEqual(
                expect.objectContaining({
                    modules: expect.any(Array),
                }),
            );
        });
    });

    it('should return placeholder app information', async () => {
        await getAppInformation().then((appInformation) => {
            expect(appInformation).toEqual(
                expect.objectContaining({
                    name: 'unknown',
                    version: '0.0.0',
                    type: 'app',
                }),
            );
        });
    });

    it('should return user timezone', async () => {
        Shopware.Store.get('session').setCurrentUser({
            timeZone: 'Europe/Berlin',
        });
        await getUserTimezone().then((timezone) => {
            expect(timezone).toBe('Europe/Berlin');
        });

        Shopware.Store.get('session').setCurrentUser({
            timeZone: undefined,
        });
        await getUserTimezone().then((timezone) => {
            expect(timezone).toBe('UTC');
        });
    });

    it('should return app information', async () => {
        Shopware.Store.get('extensions').addExtension({
            name: 'jestapp',
            baseUrl: '',
            permissions: {
                read: ['product'],
            },
            version: '1.0.0',
            type: 'app',
            integrationId: '123',
            active: true,
        });

        await getAppInformation().then((appInformation) => {
            expect(appInformation).toEqual(
                expect.objectContaining({
                    name: 'jestapp',
                    version: '1.0.0',
                    type: 'app',
                    privileges: {
                        read: ['product'],
                    },
                }),
            );
        });
    });

    it('should identify a Shopware Service through the private SDK API', async () => {
        // The SDK only answers `isService()` from Shopware 6.7.14.0 on
        Shopware.Store.get('context').app.config.version = '6.7.14.0';
        Shopware.Store.get('extensions').addExtension({
            name: 'jestservice',
            baseUrl: window.location.origin,
            permissions: {},
            version: '1.0.0',
            type: 'app',
            sourceType: 'service',
        });

        await expect(isService()).resolves.toBe(true);
    });

    it('should return user information', async () => {
        Shopware.Store.get('extensions').addExtension({
            name: 'jestapp',
            baseUrl: '',
            permissions: {
                read: ['user'],
            },
            version: '1.0.0',
            type: 'app',
            integrationId: '123',
            active: true,
        });

        Shopware.Store.get('session').setCurrentUser({
            aclRoles: [],
            active: true,
            admin: true,
            email: 'john.doe@test.com',
            firstName: 'John',
            id: '123',
            lastName: 'Doe',
            localeId: 'lOcAlEiD',
            title: 'Dr.',
            type: 'user',
            username: 'john.doe',
        });

        await getUserInformation().then((userInformation) => {
            expect(userInformation).toEqual(
                expect.objectContaining({
                    aclRoles: expect.any(Array),
                    active: true,
                    admin: true,
                    email: 'john.doe@test.com',
                    firstName: 'John',
                    id: '123',
                    lastName: 'Doe',
                    localeId: 'lOcAlEiD',
                    title: 'Dr.',
                    type: 'user',
                    username: 'john.doe',
                }),
            );
        });
    });

    it('should not return user information when permissions arent existing', async () => {
        Shopware.Store.get('extensions').addExtension({
            name: 'jestapp',
            baseUrl: '',
            permissions: [],
            version: '1.0.0',
            type: 'app',
            integrationId: '123',
            active: true,
        });

        Shopware.Store.get('session').setCurrentUser({
            aclRoles: [],
            active: true,
            admin: true,
            email: 'john.doe@test.com',
            firstName: 'John',
            id: '123',
            lastName: 'Doe',
            localeId: 'lOcAlEiD',
            title: 'Dr.',
            type: 'user',
            username: 'john.doe',
        });

        await expect(getUserInformation()).rejects.toThrow('Extension "jestapp" does not have the permission to read users');
    });

    it('should not return user information when extension is not existing', async () => {
        Shopware.Store.get('session').setCurrentUser({
            aclRoles: [],
            active: true,
            admin: true,
            email: 'john.doe@test.com',
            firstName: 'John',
            id: '123',
            lastName: 'Doe',
            localeId: 'lOcAlEiD',
            title: 'Dr.',
            type: 'user',
            username: 'john.doe',
        });

        await expect(getUserInformation()).rejects.toThrow('Could not find a extension with the given event origin ""');
    });

    it('returns windowId from store', async () => {
        Shopware.Store.get('context').app.windowId = '123';

        const windowId = await getId();

        expect(windowId).toBe('123');
    });

    it('should initialize windowId if not set', async () => {
        expect(Shopware.Store.get('context').app.windowId).toBeNull();

        const windowId = await getId();

        expect(Shopware.Store.get('context').windowId).not.toBeNull();
        expect(windowId).toBe(Shopware.Store.get('context').app.windowId);
    });

    it('should return correct shopId', async () => {
        expect(Shopware.Store.get('context').app.config.shopId).toBeNull();

        expect(await getShopId()).toBeNull();

        Shopware.Store.get('context').app.config.shopId = 'shop-id';

        expect(await getShopId()).toBe('shop-id');
    });

    describe('theme', () => {
        afterEach(async () => {
            useTheme().setTheme('system');
            await nextTick();

            localStorage.removeItem('mt-theme');
        });

        it('should handle the resolved theme', async () => {
            useTheme().setTheme('dark');
            await nextTick();

            await expect(getTheme()).resolves.toBe('dark');

            useTheme().setTheme('light');
            await nextTick();

            await expect(getTheme()).resolves.toBe('light');
        });

        it('should resolve the system preference to a concrete theme', async () => {
            await expect(getTheme()).resolves.toBe('light');
        });

        it('should publish the resolved theme on change', async () => {
            publish.mockClear();

            useTheme().setTheme('dark');
            await nextTick();

            expect(publish).toHaveBeenCalledWith('contextTheme', 'dark');
        });

        it('should not publish when the resolved theme stays the same', async () => {
            publish.mockClear();

            useTheme().setTheme('light');
            await nextTick();

            publish.mockClear();

            useTheme().setTheme('system');
            await nextTick();

            expect(publish).not.toHaveBeenCalledWith('contextTheme', expect.anything());
        });
    });

    /**
     * The Administration picks the app from the origin of the calling iframe, the iframe never names it.
     * @behavior
     * @see adr/2026-06-15-signed-administration-acl-token-for-apps.md
     */
    describe('ACL token', () => {
        const aclToken = { token: 'signed-token', expiresAt: '2026-12-02T10:05:00+00:00' };
        let getAclToken;

        // The handler is called with an explicit message origin, the SDK sends none in Jest.
        function requestAclTokenFrom(origin) {
            return aclTokenHandler({}, { _event_: { origin } });
        }

        function registerExtension(name, baseUrl, type = 'app') {
            Shopware.Store.get('extensions').addExtension({
                name,
                baseUrl,
                permissions: {},
                version: '1.0.0',
                type,
                active: true,
            });
        }

        beforeAll(() => {
            Shopware.Service().register('extensionSdkService', () => {
                return new ExtensionSdkService();
            });
        });

        beforeEach(() => {
            getAclToken = jest.spyOn(Shopware.Service('extensionSdkService'), 'getAclToken').mockResolvedValue(aclToken);
        });

        /** @behavior */
        it('should request the token for the app that owns the calling origin', async () => {
            registerExtension('OtherApp', 'https://other-app.example/admin');
            registerExtension('SwagExample', 'https://app.example/admin');

            await expect(requestAclTokenFrom('https://app.example')).resolves.toEqual(aclToken);

            expect(getAclToken).toHaveBeenCalledTimes(1);
            expect(getAclToken).toHaveBeenCalledWith('SwagExample');
        });

        /** @behavior */
        it('should reject a caller whose origin belongs to no extension', async () => {
            registerExtension('SwagExample', 'https://app.example/admin');

            await expect(requestAclTokenFrom('https://unknown.example')).rejects.toThrow(
                'Could not find an extension with the given event origin "https://unknown.example"',
            );

            expect(getAclToken).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('should reject a caller whose origin is only a prefix of an app origin', async () => {
            registerExtension('SwagExample', 'https://app.example.com/admin');

            await expect(requestAclTokenFrom('https://app.example')).rejects.toThrow(
                'Could not find an extension with the given event origin "https://app.example"',
            );

            expect(getAclToken).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('should reject a plugin, which has no app secret to sign a token with', async () => {
            registerExtension('SwagPlugin', 'https://plugin.example/admin', 'plugin');

            await expect(requestAclTokenFrom('https://plugin.example')).rejects.toThrow(
                'Extension "SwagPlugin" is not an app and cannot request an ACL token',
            );

            expect(getAclToken).not.toHaveBeenCalled();
        });
    });
});
