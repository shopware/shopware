import NativeEventEmitter from 'src/helper/emitter.helper';

describe('Storefront main entry point', () => {
    beforeEach(async () => {
        global.themeJsPublicPath = 'public/theme/#theme-hash#';

        window.validationMessages = {
            required: 'Input should not be empty.',
            email: 'Invalid email address.',
            confirmation: 'Confirmation field does not match.',
            minLength: 'Input is too short.',
        };

        await import('src/main');
    });

    it('should have all needed window properties', () => {
        expect(window.bootstrap).toBeDefined();
        expect(typeof window.bootstrap).toBe('object');

        expect(window.eventEmitter).toBeInstanceOf(NativeEventEmitter);

        expect(window.Feature).toBeDefined();
        expect(typeof window.Feature).toBe('function');

        expect(window.PluginManager).toBeDefined();
        expect(window.PluginBaseClass).toBeDefined();

        expect(window.formValidation).toBeDefined();
    });

    it('registers the test session bar only while the marker cookie of a test session is set', async () => {
        expect(window.PluginManager.getPluginList()).not.toHaveProperty('TestSessionBar');

        document.cookie = 'sw-test-session=1; path=/';
        jest.resetModules();
        await import('src/main');

        expect(window.PluginManager.getPluginList()).toHaveProperty('TestSessionBar');

        document.cookie = 'sw-test-session=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
    });
});
