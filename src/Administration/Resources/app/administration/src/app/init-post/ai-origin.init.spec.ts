/**
 * @sw-package discovery
 */
import type { LoginService } from 'src/core/service/login.service';
import { startC2pa } from 'src/core/helper/ai-origin.helper';
import initializeAiOriginDetection from './ai-origin.init';

jest.mock('src/core/helper/ai-origin.helper', () => ({ startC2pa: jest.fn(() => Promise.resolve({})) }));

let isLoggedIn = false;
let loginListeners: Array<() => void> = [];

describe('src/app/init-post/ai-origin.init.ts', () => {
    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- a mock service, not a feature
        Shopware.Service().register(
            'loginService',
            () =>
                ({
                    isLoggedIn: () => isLoggedIn,
                    addOnLoginListener: (listener: () => void) => loginListeners.push(listener),
                }) as unknown as LoginService,
        );
    });

    beforeEach(() => {
        loginListeners = [];
        jest.mocked(startC2pa).mockClear();
    });

    /** @characterization */
    it('starts the C2PA SDK in the background when the user is logged in already', () => {
        isLoggedIn = true;

        initializeAiOriginDetection();

        expect(startC2pa).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it('starts the C2PA SDK after the login', () => {
        isLoggedIn = false;

        initializeAiOriginDetection();
        expect(startC2pa).not.toHaveBeenCalled();

        loginListeners.forEach((listener) => listener());
        expect(startC2pa).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it('does not fail when the C2PA SDK cannot be started', async () => {
        isLoggedIn = true;
        jest.mocked(startC2pa).mockRejectedValueOnce(new Error('offline'));

        expect(() => initializeAiOriginDetection()).not.toThrow();
        await flushPromises();
    });
});
