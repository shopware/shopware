import CookieStorage from 'src/helper/storage/cookie-storage.helper';
import Storage from 'src/helper/storage/storage.helper';
import CookieConfiguration, { COOKIE_CONFIGURATION_UPDATE } from 'src/plugin/cookie/cookie-configuration.plugin';
import AjaxOffCanvas from 'src/plugin/offcanvas/ajax-offcanvas.plugin';
import OffCanvas from 'src/plugin/offcanvas/offcanvas.plugin';

const template = `
    <div class="offcanvas-cookie">
    <div class="offcanvas-cookie-description"></div>

    <div class="offcanvas-cookie-list">
        <div class="offcanvas-cookie-group">

            <div class="custom-control custom-checkbox">
                <input type="checkbox" class="custom-control-input offcanvas-cookie-parent-input" id="cookie_Technically required" checked="checked" disabled="disabled" data-cookie-required="true">
            </div>

            <div class="offcanvas-cookie-entries">

                <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                    <input type="checkbox" class="custom-control-input" id="cookie_session-" checked="checked" disabled="disabled" data-cookie-required="true" data-cookie="session-">
                </div>

                <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                    <input type="checkbox" class="custom-control-input" id="cookie_timezone" checked="checked" disabled="disabled" data-cookie-required="true" data-cookie="timezone">
                </div>

            </div>

        </div>

        <div class="offcanvas-cookie-group">

            <div class="custom-control custom-checkbox">
                <input type="checkbox" class="custom-control-input offcanvas-cookie-parent-input" id="cookie_Statistics">
            </div>

            <div class="offcanvas-cookie-entries">
                <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                    <input type="checkbox" class="custom-control-input" id="cookie_lorem" data-cookie="lorem" data-cookie-value="1" data-cookie-expiration="30">
                </div>

                <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                    <input type="checkbox" class="custom-control-input" id="cookie_ipsum" data-cookie="ipsum" data-cookie-value="1" data-cookie-expiration="30">
                </div>

                <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                    <input type="checkbox" class="custom-control-input" id="cookie_dolor" data-cookie="dolor" data-cookie-value="1" data-cookie-expiration="30">
                </div>

                <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                    <input type="checkbox" class="custom-control-input" id="cookie_sit" data-cookie="sit" data-cookie-value="1" data-cookie-expiration="30">
                </div>
            </div>

        </div>

    </div>

    <button type="submit" class="btn btn-primary btn-block js-offcanvas-cookie-submit"></button>
    <button type="submit" class="btn btn-primary btn-block js-offcanvas-cookie-accept-all"></button>
</div>
`;

describe('CookieConfiguration plugin tests', () => {
    let plugin;
    let mockCookiePermissionPlugin;

    beforeEach(() => {
        window.router = {
            'frontend.cookie.offcanvas': 'https://shop.example.com/offcanvas',
            'frontend.cookie.groups': 'https://shop.example.com/cookie/groups',
            'frontend.account.login.page': 'https://shop.example.com/login',
        };

        window.focusHandler = {
            saveFocusState: jest.fn(),
            resumeFocusState: jest.fn(),
            setInitialFocus: jest.fn(),
            // @todo: Remove when upstream issue https://github.com/twbs/bootstrap/issues/42503 is resolved.
            _addFocusTrapGuard: jest.fn(),
            _removeFocusTrapGuard: jest.fn(),
        };

        // Create a proper mock for CookiePermission plugin
        mockCookiePermissionPlugin = {
            _showCookieBar: jest.fn(),
            _hideCookieBar: jest.fn(),
            _setBodyPadding: jest.fn(),
            _removeBodyPadding: jest.fn(),
        };

        window.PluginManager = {
            initializePlugins: jest.fn(),
            initializePluginsInParentElement: jest.fn(),
            getPluginInstances: jest.fn((pluginName) => {
                if (pluginName === 'CookiePermission') {
                    return [mockCookiePermissionPlugin];
                }
                return [];
            }),
            getPluginInstancesFromElement: jest.fn(() => new Map()),
            getPlugin: jest.fn(() => new Map([['instances', []]])),
        };

        global.fetch = jest.fn(() =>
            Promise.resolve({
                text: () => Promise.resolve(template),
                json: () => Promise.resolve({
                    hash: 'default-test-hash',
                    languageId: 'default-language-id',
                    elements: [],
                }),
            }),
        );

        const container = document.createElement('div');
        plugin = new CookieConfiguration(container);

        plugin.openOffCanvas(() => {});

        jest.spyOn(AjaxOffCanvas, 'open').mockImplementation(jest.fn());
        jest.spyOn(AjaxOffCanvas, 'close').mockImplementation(jest.fn());
    });

    afterEach(() => {
        const cookies = plugin._getCookies('all');

        cookies.forEach(el => { CookieStorage.removeItem(el.cookie); });
        CookieStorage.removeItem(plugin.options.cookiePreference);
        CookieStorage.removeItem(plugin.options.cookieConfigHash);

        document.$emitter.unsubscribe(COOKIE_CONFIGURATION_UPDATE);

        plugin = undefined;
    });

    test('The cookie configuration plugin can be instantiated', () => {
        expect(plugin).toBeInstanceOf(CookieConfiguration);
    });

    test('Ensure no previously inactive cookies have been set after the "submit" handler was executed without selection', () => {
        const cookies = plugin._getCookies('inactive');

        plugin._handleSubmit();

        cookies.forEach(val => {
            void expect(CookieStorage.getItem(val.cookie)).toBeFalsy();
        });
    });

    test('Ensure all previously inactive cookies have been set after the "allow all" handler was executed', async () => {
        const cookies = plugin._getCookies('inactive');

        // Mock API response with cookie data
        const mockCookieData = cookies.map(({ cookie }) => ({
            cookie,
            value: '1',
            expiration: 30,
        }));

        global.fetch = jest.fn().mockResolvedValue({
            json: jest.fn().mockResolvedValue({
                hash: 'test-hash',
                languageId: 'test-lang-id',
                elements: mockCookieData,
            }),
        });

        await plugin.acceptAllCookies();

        cookies.forEach(val => {
            void expect(CookieStorage.getItem(val.cookie)).toBeTruthy();
        });

        global.fetch.mockRestore();
    });

    test('The preference flag is set when cookie settings are submitted or all cookies are accepted', async () => {
        expect(CookieStorage.getItem(plugin.options.cookiePreference)).toBeFalsy();

        // Mock API response for submit
        global.fetch = jest.fn().mockResolvedValue({
            json: jest.fn().mockResolvedValue({
                hash: 'test-hash',
                languageId: 'test-lang-id',
                elements: [
                    {
                        isRequired: true,
                        entries: [
                            {
                                cookie: 'cookie-preference',
                                value: '1',
                                expiration: 30,
                            },
                        ],
                    },
                ],
            }),
        });

        // Test submit
        await plugin._handleSubmit();
        expect(CookieStorage.getItem(plugin.options.cookiePreference)).toBeTruthy();

        CookieStorage.removeItem(plugin.options.cookiePreference);
        expect(CookieStorage.getItem(plugin.options.cookiePreference)).toBeFalsy();

        // Test accept all
        await plugin.acceptAllCookies();
        expect(CookieStorage.getItem(plugin.options.cookiePreference)).toBeTruthy();

        global.fetch.mockRestore();
    });

    test('Ensure the COOKIE_CONFIGURATION_UPDATE event is fired with all previously inactive cookies', done => {
        const cookies = plugin._getCookies('inactive');

        function cb(event) {
            try {
                expect(Object.keys(event.detail)).toHaveLength(cookies.length);

                Object.keys(event.detail).forEach(key => {
                    void expect(cookies.find(({ cookie }) => cookie === key)).toBeTruthy();
                });

                done();
            } catch (err) {
                done(err);
            }
        }

        document.$emitter.subscribe(COOKIE_CONFIGURATION_UPDATE, cb);

        // Mock API response with cookie data
        const mockCookieData = cookies.map(({ cookie }) => ({
            cookie,
            value: '1',
            expiration: 30,
        }));

        global.fetch = jest.fn().mockResolvedValue({
            json: jest.fn().mockResolvedValue({
                hash: 'test-hash',
                languageId: 'test-lang-id',
                elements: mockCookieData,
            }),
        });

        plugin.acceptAllCookies().catch(done);
    });

    test('Ensure handleCustomLink opens the off-canvas-menu for normal left-click', () => {
        const openOffCanvas = jest.spyOn(plugin, 'openOffCanvas');

        // Test normal left-click (should open offcanvas)
        plugin._handleCustomLink({
            preventDefault: jest.fn(),
            button: 0,
            ctrlKey: false,
            metaKey: false,
            shiftKey: false,
            defaultPrevented: false,
        });

        expect(openOffCanvas).toHaveBeenCalled();
    });

    test('Ensure handleCustomLink does not open offcanvas for middle-click or Ctrl+click', () => {
        const openOffCanvas = jest.spyOn(plugin, 'openOffCanvas');

        // Test middle-click (should not open offcanvas)
        plugin._handleCustomLink({
            preventDefault: jest.fn(),
            button: 1,
            ctrlKey: false,
            metaKey: false,
            shiftKey: false,
            defaultPrevented: false,
        });

        expect(openOffCanvas).not.toHaveBeenCalled();

        // Test Ctrl+click (should not open offcanvas)
        plugin._handleCustomLink({
            preventDefault: jest.fn(),
            button: 0,
            ctrlKey: true,
            metaKey: false,
            shiftKey: false,
            defaultPrevented: false,
        });

        expect(openOffCanvas).not.toHaveBeenCalled();
    });

    test('Ensure the plugin is initialised when the off-canvas-panel is opened', () => {
        const setInitialState = jest.spyOn(plugin, '_setInitialState');

        plugin._onOffCanvasOpened(jest.fn());

        expect(setInitialState).toHaveBeenCalled();
    });

    test('Ensure _setInitialState reads the correct state from the template', () => {
        // These cookies are represented in the offcanvas.template.html
        const requiredAndActive = ['session-', 'timezone'];
        const optionalAndInactive = ['lorem', 'ipsum', 'dolor', 'sit'];

        delete plugin.lastState;

        expect(plugin.lastState).not.toBeDefined();

        plugin._setInitialState();

        expect(plugin.lastState).toBeDefined();
        expect(plugin.lastState.active).toEqual(requiredAndActive);
        expect(plugin.lastState.inactive).toEqual(optionalAndInactive);
    });

    test('Ensure cookies deactivated by the user are removed when the preferences are submitted', async () => {
        // These cookies are represented in the offcanvas.template.html
        const requiredAndActive = ['session-', 'timezone'];
        const optionalAndInactive = ['lorem', 'ipsum', 'dolor', 'sit'];
        const checkbox = document.body.querySelector(`[data-cookie="${optionalAndInactive[0]}"]`);

        delete plugin.lastState;

        CookieStorage.setItem(optionalAndInactive[0], optionalAndInactive[0], 30);

        plugin._setInitialState();
        plugin._setInitialOffcanvasState();

        expect(plugin.lastState.active).toEqual([...requiredAndActive, optionalAndInactive[0]]);
        expect(CookieStorage.getItem(optionalAndInactive[0])).toBeTruthy();
        expect(checkbox.checked).toBeTruthy();

        checkbox.checked = false;

        expect(checkbox.checked).toBeFalsy();

        // Mock API response for submit
        global.fetch = jest.fn().mockResolvedValue({
            json: jest.fn().mockResolvedValue({
                hash: 'test-hash',
                languageId: 'test-lang-id',
                elements: [
                    {
                        isRequired: true,
                        entries: [
                            {
                                cookie: 'cookie-preference',
                                value: '1',
                                expiration: 30,
                            },
                        ],
                    },
                    {
                        isRequired: false,
                        entries: optionalAndInactive.map(cookie => ({
                            cookie,
                            value: '1',
                            expiration: 30,
                        })),
                    },
                ],
            }),
        });

        await plugin._handleSubmit();

        expect(CookieStorage.getItem(optionalAndInactive[0])).toBeFalsy();

        global.fetch.mockRestore();
    });

    test('Accept all button from cookie bar fetches cookie groups from API', async () => {
        const mockResponse = {
            hash: 'test-hash-123',
            languageId: 'test-lang-id',
            elements: [
                {
                    isRequired: true,
                    entries: [
                        {
                            cookie: 'cookie-preference',
                            value: '1',
                            expiration: 30,
                        },
                        {
                            cookie: 'cookie-config-hash',
                            value: 'test-hash-123',
                            expiration: 30,
                        },
                    ],
                },
                {
                    isRequired: false,
                    entries: [
                        {
                            cookie: 'analytics',
                            value: '1',
                            expiration: 30,
                        },
                    ],
                },
            ],
        };

        global.fetch = jest.fn().mockResolvedValue({
            json: jest.fn().mockResolvedValue(mockResponse),
        });

        const setItemSpy = jest.spyOn(CookieStorage, 'setItem');

        await plugin._acceptAllCookiesFromCookieBar();

        expect(global.fetch).toHaveBeenCalledWith(window.router['frontend.cookie.groups'], {
            method: 'GET',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });

        // Check that cookie preference was set from the entries
        expect(setItemSpy).toHaveBeenCalledWith(
            'cookie-preference',
            '1',
            30,
        );

        // Check that cookie hash was set from the entries (in new JSON format per language)
        expect(setItemSpy).toHaveBeenCalledWith(
            'cookie-config-hash',
            JSON.stringify({ 'test-lang-id': 'test-hash-123' }),
            30,
        );

        setItemSpy.mockRestore();
        global.fetch.mockRestore();
    });

    test('COOKIE_CONFIGURATION_UPDATE fires with all active cookies when offcanvas was never opened', done => {
        // Simulate the bug scenario: user clicks "Accept all" in the cookie bar
        // without ever opening the offcanvas, so lastState remains empty
        const freshPlugin = new CookieConfiguration(document.createElement('div'));
        expect(freshPlugin.lastState.active).toHaveLength(0);
        expect(freshPlugin.lastState.inactive).toHaveLength(0);

        const mockResponse = {
            hash: 'test-hash',
            languageId: 'test-lang-id',
            elements: [
                {
                    isRequired: true,
                    entries: [
                        { cookie: 'cookie-preference', value: '1', expiration: 30 },
                    ],
                },
                {
                    isRequired: false,
                    entries: [
                        { cookie: 'analytics', value: '1', expiration: 30 },
                        { cookie: 'marketing', value: '1', expiration: 30 },
                    ],
                },
            ],
        };

        global.fetch = jest.fn().mockResolvedValue({
            json: jest.fn().mockResolvedValue(mockResponse),
        });

        function cb(event) {
            try {
                // All active cookies (PHP-managed + from API) must appear as true
                expect(event.detail['cookie-preference']).toBe(true);
                expect(event.detail['analytics']).toBe(true);
                expect(event.detail['marketing']).toBe(true);
                // PHP-managed cookies are also reported
                expect(event.detail['session-']).toBe(true);
                expect(event.detail['timezone']).toBe(true);
                done();
            } catch (err) {
                done(err);
            } finally {
                document.$emitter.unsubscribe(COOKIE_CONFIGURATION_UPDATE, cb);
                global.fetch.mockRestore();
            }
        }

        document.$emitter.subscribe(COOKIE_CONFIGURATION_UPDATE, cb);
        freshPlugin._acceptAllCookiesFromCookieBar().catch(done);
    });

    test('openRequestConsentOffCanvas sets lastTriggerElement and calls AjaxOffCanvas.open', () => {
        document.body.innerHTML += '<button id="wishlist-btn">Add to wishlist</button>';
        const triggerBtn = document.getElementById('wishlist-btn');
        triggerBtn.focus();
        plugin.openRequestConsentOffCanvas('/cookie/consent-offcanvas', 'wishlist-enabled');
        expect(CookieConfiguration.lastTriggerElement).toBe(triggerBtn);
        expect(AjaxOffCanvas.open).toHaveBeenCalledWith(
            '/cookie/consent-offcanvas',
            false,
            expect.any(Function),
            'left',
        );
        document.body.removeChild(triggerBtn);
    });

    test('_onAccept sets the cookie and closes the offcanvas', () => {
        const setItemSpy = jest.spyOn(CookieStorage, 'setItem').mockImplementation(jest.fn());
        plugin._onAccept('wishlist-enabled');
        expect(setItemSpy).toHaveBeenCalledWith('wishlist-enabled', '1', 30);
        expect(AjaxOffCanvas.close).toHaveBeenCalled();
        setItemSpy.mockRestore();
    });

    test('_onLogin closes the offcanvas and redirects', () => {
        const navigateToSpy = jest.spyOn(CookieConfiguration.prototype, '_navigateTo').mockImplementation(() => {});
        window.router['frontend.account.login.page'] = 'https://shop.example.com/login';
        plugin._onLogin();
        expect(AjaxOffCanvas.close).toHaveBeenCalled();
        expect(navigateToSpy).toHaveBeenCalledWith('https://shop.example.com/login');
    });

    test('_onCancel closes the offcanvas', () => {
        plugin._onCancel();
        expect(AjaxOffCanvas.close).toHaveBeenCalled();
    });

    test('_onPreferences closes the offcanvas and opens config modal', () => {
        const openOffCanvasSpy = jest.spyOn(plugin, 'openOffCanvas');
        const event = { preventDefault: jest.fn() };
        plugin._onPreferences(event);
        expect(event.preventDefault).toHaveBeenCalled();
        expect(AjaxOffCanvas.close).toHaveBeenCalled();
        expect(openOffCanvasSpy).toHaveBeenCalled();
    });

    test('openRequestConsentOffCanvas does not throw exception if .offcanvas is missing', () => {
        plugin._getOffCanvas = jest.fn(() => ({
            querySelectorAll: () => [],
        }));
        expect(() => {
            plugin.openRequestConsentOffCanvas('/cookie/consent-offcanvas', 'wishlist-enabled');
        }).not.toThrow();
        expect(AjaxOffCanvas.open).toHaveBeenCalled();
    });

    test('_restoreFocus focuses the lastTriggerElement', () => {
        const btn = document.createElement('button');
        document.body.appendChild(btn);
        CookieConfiguration.lastTriggerElement = btn;
        const focusSpy = jest.spyOn(btn, 'focus');
        plugin._restoreFocus();
        expect(focusSpy).toHaveBeenCalled();
        document.body.removeChild(btn);
    });

    describe('Cookie Hash Configuration Management', () => {
        let mockFetch;

        beforeEach(() => {
            mockFetch = jest.fn();
            global.fetch = mockFetch;

            // Reset mock call counts for each test
            mockCookiePermissionPlugin._showCookieBar.mockClear();
            mockCookiePermissionPlugin._setBodyPadding.mockClear();
        });

        afterEach(() => {
            jest.restoreAllMocks();
        });

        test('skips hash check for fresh user (no preference and no hash)', async () => {
            // Fresh user - no cookies set
            expect(CookieStorage.getItem(plugin.options.cookiePreference)).toBeFalsy();
            expect(CookieStorage.getItem(plugin.options.cookieConfigHash)).toBeFalsy();

            await plugin._checkCookieConfigurationHash();

            // Should not make API call for fresh user
            expect(mockFetch).not.toHaveBeenCalled();
        });

        test('shows the cookie bar without clearing consent when no hash exists for the current language', async () => {
            const languageId = 'test-language-id';
            const mockApiResponse = {
                hash: 'abc123hash',
                languageId: languageId,
                elements: [
                    {
                        technicalName: 'required-group',
                        isRequired: true,
                        entries: [
                            { cookie: 'cookie-preference', value: '1', expiration: 30 },
                        ],
                    },
                ],
            };

            mockFetch.mockResolvedValueOnce({
                json: () => Promise.resolve(mockApiResponse),
            });

            // User has made a choice for another language, but not for this one
            CookieStorage.setItem(plugin.options.cookiePreference, '1', '30');

            const removeItemSpy = jest.spyOn(CookieStorage, 'removeItem');

            // Mock dispatchEvent to simulate showCookieBar event
            const dispatchEventSpy = jest.spyOn(document, 'dispatchEvent').mockImplementation((event) => {
                if (event.type === 'showCookieBar') {
                    mockCookiePermissionPlugin._setBodyPadding();
                    mockCookiePermissionPlugin._showCookieBar();
                }
                return true;
            });

            await plugin._checkCookieConfigurationHash();

            expect(mockFetch).toHaveBeenCalledWith(window.router['frontend.cookie.groups'], {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            // The shared cookie-preference must NOT be removed - that would reset consent given
            // for another language and re-trigger the banner there.
            expect(removeItemSpy).not.toHaveBeenCalledWith('cookie-preference');

            // Cookie bar is shown so the user can consent for this language.
            expect(mockCookiePermissionPlugin._showCookieBar).toHaveBeenCalled();

            removeItemSpy.mockRestore();
            dispatchEventSpy.mockRestore();
        });

        test('resets cookies when hash has changed and shows cookie bar for re-consent', async () => {
            const languageId = 'test-language-id';
            const oldHash = 'old123hash';
            const newHash = 'new456hash';
            const mockApiResponse = {
                hash: newHash,
                languageId: languageId,
                elements: [
                    {
                        technicalName: 'required-group',
                        isRequired: true,
                        entries: [
                            { cookie: 'session-', value: 'abc123', expiration: 30 }, // PHP-managed, should not be set
                            { cookie: 'csrf-token', value: 'xyz789', expiration: 30 }, // Should be set
                            { cookie: 'cookie-preference', value: '1', expiration: 30 }, // Will be removed to trigger re-consent
                            { cookie: 'cookie-config-hash', value: newHash, expiration: 30 }, // Should be set to prevent re-consent loop
                        ],
                    },
                    {
                        technicalName: 'analytics-group',
                        isRequired: false,
                        entries: [
                            { cookie: 'analytics', value: '1', expiration: 365 },
                        ],
                    },
                ],
            };

            mockFetch.mockResolvedValueOnce({
                json: () => Promise.resolve(mockApiResponse),
            });

            // Simulate user has made choice with old hash (stored in new JSON format)
            CookieStorage.setItem(plugin.options.cookiePreference, '1', '30');
            CookieStorage.setItem(plugin.options.cookieConfigHash, JSON.stringify({ [languageId]: oldHash }), '30');
            CookieStorage.setItem('analytics', '1', 365); // User had accepted analytics

            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');
            const removeItemSpy = jest.spyOn(CookieStorage, 'removeItem');
            const checkAndShowCookieBarSpy = jest.spyOn(plugin, '_checkAndShowCookieBarIfNeeded');

            // Mock dispatchEvent to simulate the showCookieBar event triggering the cookie permission plugin
            const dispatchEventSpy = jest.spyOn(document, 'dispatchEvent').mockImplementation((event) => {
                if (event.type === 'showCookieBar') {
                    // Simulate the cookie permission plugin's event handler
                    mockCookiePermissionPlugin._setBodyPadding();
                    mockCookiePermissionPlugin._showCookieBar();
                }
                return true;
            });

            await plugin._checkCookieConfigurationHash();

            // Verify hash mismatch detected and non-required cookies are removed
            expect(removeItemSpy).toHaveBeenCalledWith('analytics'); // not required, should be removed
            expect(removeItemSpy).toHaveBeenCalledWith('cookie-preference'); // removed to trigger re-consent

            // Verify technically required cookies are set (excluding PHP-managed ones and hash)
            expect(setItemSpy).toHaveBeenCalledWith('csrf-token', 'xyz789', 30); // Required but not PHP-managed
            expect(setItemSpy).not.toHaveBeenCalledWith('session-', 'abc123', 30); // PHP-managed, should not be set

            // Verify cookie-config-hash IS stored for the language to prevent re-consent loop
            expect(setItemSpy).toHaveBeenCalledWith('cookie-config-hash', JSON.stringify({ [languageId]: newHash }), 30);

            // Verify _checkAndShowCookieBarIfNeeded was called to show the banner
            expect(checkAndShowCookieBarSpy).toHaveBeenCalled();

            // Verify showCookieBar event was dispatched
            expect(dispatchEventSpy).toHaveBeenCalledWith(expect.objectContaining({
                type: 'showCookieBar',
            }));

            // Verify cookie bar functionality is called through event simulation
            expect(mockCookiePermissionPlugin._showCookieBar).toHaveBeenCalled();
            expect(mockCookiePermissionPlugin._setBodyPadding).toHaveBeenCalled();

            setItemSpy.mockRestore();
            removeItemSpy.mockRestore();
            checkAndShowCookieBarSpy.mockRestore();
            dispatchEventSpy.mockRestore();
        });

        test('refreshes hash when configuration matches', async () => {
            const languageId = 'test-language-id';
            const sameHash = 'consistent123hash';
            const mockApiResponse = {
                hash: sameHash,
                languageId: languageId,
                elements: [],
            };

            mockFetch.mockResolvedValueOnce({
                json: () => Promise.resolve(mockApiResponse),
            });

            // User has made choice with same hash (stored in new JSON format)
            CookieStorage.setItem(plugin.options.cookiePreference, '1', '30');
            CookieStorage.setItem(plugin.options.cookieConfigHash, JSON.stringify({ [languageId]: sameHash }), '30');

            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');
            const removeItemSpy = jest.spyOn(CookieStorage, 'removeItem');

            await plugin._checkCookieConfigurationHash();

            // Should not remove any cookies since hash matches
            expect(removeItemSpy).not.toHaveBeenCalled();
            expect(mockCookiePermissionPlugin._showCookieBar).not.toHaveBeenCalled();

            // Should refresh the hash cookie to extend expiration (stored as JSON object)
            expect(setItemSpy).toHaveBeenCalledWith(
                plugin.options.cookieConfigHash,
                JSON.stringify({ [languageId]: sameHash }),
                30,
            );

            removeItemSpy.mockRestore();
            setItemSpy.mockRestore();
        });

        test('handles API errors gracefully', async () => {
            mockFetch.mockRejectedValueOnce(new Error('Network error'));

            CookieStorage.setItem(plugin.options.cookiePreference, '1', '30');
            CookieStorage.setItem(plugin.options.cookieConfigHash, 'some-hash', '30');

            const consoleErrorSpy = jest.spyOn(console, 'error').mockImplementation();

            await plugin._checkCookieConfigurationHash();

            expect(consoleErrorSpy).toHaveBeenCalledWith(
                'Failed to fetch cookie groups:',
                expect.any(Error),
            );

            consoleErrorSpy.mockRestore();
        });

        test('_getTechnicallyRequiredCookieNames returns PHP-managed cookie list', () => {
            const result = plugin._getTechnicallyRequiredCookieNames();
            expect(result).toEqual(['session-', 'timezone']);
        });

    });

    describe('_handlePermission', () => {
        let mockFetch;

        beforeEach(() => {
            mockFetch = jest.fn();
            global.fetch = mockFetch;
        });

        afterEach(() => {
            jest.restoreAllMocks();
        });

        test('calls storefront route and sets only required cookies', async () => {
            const mockApiResponse = {
                hash: 'test123hash',
                languageId: 'test-lang-id',
                elements: [
                    {
                        technicalName: 'required-group',
                        isRequired: true,
                        entries: [
                            {
                                cookie: 'session-',
                                value: 'abc123',
                                expiration: 30,
                            },
                            {
                                cookie: 'csrf-token',
                                value: 'xyz789',
                                expiration: 30,
                            },
                            {
                                cookie: 'cookie-preference',
                                value: '1',
                                expiration: 30,
                            },
                            {
                                cookie: 'cookie-config-hash',
                                value: 'test123hash',
                                expiration: 30,
                            },
                        ],
                    },
                    {
                        technicalName: 'marketing-group',
                        isRequired: false,
                        entries: [
                            {
                                cookie: 'analytics',
                                value: '1',
                                expiration: 365,
                            },
                            {
                                cookie: 'tracking',
                                value: '1',
                                expiration: 90,
                            },
                        ],
                    },
                ],
            };

            mockFetch.mockResolvedValueOnce({
                json: () => Promise.resolve(mockApiResponse),
            });

            // Set non-required cookies first
            CookieStorage.setItem('analytics', '1', 365);
            CookieStorage.setItem('tracking', '1', 90);

            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');
            const removeItemSpy = jest.spyOn(CookieStorage, 'removeItem');
            const closeOffCanvasSpy = jest.spyOn(plugin, 'closeOffCanvas');
            const handleUpdateListenerSpy = jest.spyOn(plugin, '_handleUpdateListener');

            const event = { preventDefault: jest.fn() };

            await plugin._handlePermission(event);

            // Verify API call
            expect(mockFetch).toHaveBeenCalledWith(window.router['frontend.cookie.groups'], {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            // Verify non-required cookies are removed
            expect(removeItemSpy).toHaveBeenCalledWith('analytics');
            expect(removeItemSpy).toHaveBeenCalledWith('tracking');

            // Verify technically required cookies are set (excluding PHP-managed ones)
            expect(setItemSpy).toHaveBeenCalledWith('csrf-token', 'xyz789', 30); // Required but not PHP-managed
            expect(setItemSpy).not.toHaveBeenCalledWith('session-', 'abc123', 30); // PHP-managed, should not be set

            // Verify preference cookies are set
            expect(setItemSpy).toHaveBeenCalledWith('cookie-preference', '1', 30);
            // cookie-config-hash is stored in new JSON format per language
            expect(setItemSpy).toHaveBeenCalledWith('cookie-config-hash', JSON.stringify({ 'test-lang-id': 'test123hash' }), 30);

            // Verify non-required cookies are NOT set
            expect(setItemSpy).not.toHaveBeenCalledWith('analytics', '1', 365);
            expect(setItemSpy).not.toHaveBeenCalledWith('tracking', '1', 90);

            // Verify total call count (3 required cookies: csrf-token, cookie-preference, cookie-config-hash from entries)
            expect(setItemSpy).toHaveBeenCalledTimes(3);

            // Verify update listener called with correct parameters
            expect(handleUpdateListenerSpy).toHaveBeenCalledWith(
                ['session-', 'timezone', 'csrf-token', 'cookie-preference', 'cookie-config-hash'], // active (PHP-managed + cookies we set)
                ['analytics', 'tracking'], // inactive (remaining cookies)
            );

            // Verify offcanvas closes
            expect(closeOffCanvasSpy).toHaveBeenCalled();

            setItemSpy.mockRestore();
            removeItemSpy.mockRestore();
        });

        test('handles standalone cookie groups correctly', async () => {
            const mockApiResponse = {
                hash: 'standalone123hash',
                languageId: 'test-lang-id',
                elements: [
                    {
                        technicalName: 'session-cookie',
                        isRequired: true,
                        cookie: 'PHPSESSID',
                        value: 'session123',
                        expiration: 30,
                    },
                    {
                        technicalName: 'preference-cookie',
                        isRequired: true,
                        cookie: 'cookie-preference',
                        value: '1',
                        expiration: 30,
                    },
                    {
                        technicalName: 'hash-cookie',
                        isRequired: true,
                        cookie: 'cookie-config-hash',
                        value: 'standalone123hash',
                        expiration: 30,
                    },
                    {
                        technicalName: 'analytics-cookie',
                        isRequired: false,
                        cookie: 'ga_tracking',
                        value: 'GA1.2.123456789',
                        expiration: 365,
                    },
                ],
            };

            mockFetch.mockResolvedValueOnce({
                json: () => Promise.resolve(mockApiResponse),
            });

            // Set the non-required cookie first
            CookieStorage.setItem('ga_tracking', 'GA1.2.123456789', 365);

            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');
            const removeItemSpy = jest.spyOn(CookieStorage, 'removeItem');

            const event = { preventDefault: jest.fn() };

            await plugin._handlePermission(event);

            // Verify only non-required cookies are removed
            expect(removeItemSpy).toHaveBeenCalledWith('ga_tracking'); // not technically required

            // Verify technically required cookie is set (PHPSESSID is required but not PHP-managed)
            expect(setItemSpy).toHaveBeenCalledWith('PHPSESSID', 'session123', 30);

            // Verify preference cookies are set
            expect(setItemSpy).toHaveBeenCalledWith('cookie-preference', '1', 30);
            // cookie-config-hash is stored in new JSON format per language
            expect(setItemSpy).toHaveBeenCalledWith('cookie-config-hash', JSON.stringify({ 'test-lang-id': 'standalone123hash' }), 30);

            // Verify non-required standalone cookie is NOT set
            expect(setItemSpy).not.toHaveBeenCalledWith('ga_tracking', 'GA1.2.123456789', 365);

            // Verify total call count (3: PHPSESSID, cookie-preference, cookie-config-hash)
            expect(setItemSpy).toHaveBeenCalledTimes(3);

            setItemSpy.mockRestore();
            removeItemSpy.mockRestore();
        });

        test('handles empty cookie groups gracefully', async () => {
            const mockApiResponse = {
                hash: 'empty123hash',
                languageId: 'test-lang-id',
                elements: [
                    {
                        technicalName: 'minimal-required',
                        isRequired: true,
                        entries: [
                            {
                                cookie: 'cookie-preference',
                                value: '1',
                                expiration: 30,
                            },
                            {
                                cookie: 'cookie-config-hash',
                                value: 'empty123hash',
                                expiration: 30,
                            },
                        ],
                    },
                ],
            };

            mockFetch.mockResolvedValueOnce({
                json: () => Promise.resolve(mockApiResponse),
            });

            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');
            const closeOffCanvasSpy = jest.spyOn(plugin, 'closeOffCanvas');
            const handleUpdateListenerSpy = jest.spyOn(plugin, '_handleUpdateListener');

            const event = { preventDefault: jest.fn() };

            await plugin._handlePermission(event);

            // Verify preference cookies are set by shared function
            expect(setItemSpy).toHaveBeenCalledWith('cookie-preference', '1', 30);
            // cookie-config-hash is stored in new JSON format per language
            expect(setItemSpy).toHaveBeenCalledWith('cookie-config-hash', JSON.stringify({ 'test-lang-id': 'empty123hash' }), 30);

            // Verify total call count (2: cookie-preference, cookie-config-hash from entries)
            expect(setItemSpy).toHaveBeenCalledTimes(2);

            // PHP-managed cookies + cookies we set are considered active
            expect(handleUpdateListenerSpy).toHaveBeenCalledWith(['session-', 'timezone', 'cookie-preference', 'cookie-config-hash'], []);
            expect(closeOffCanvasSpy).toHaveBeenCalled();

            setItemSpy.mockRestore();
        });

        test('returns early when API returns null', async () => {
            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');

            // Mock fetch to return null (already tested in Cookie Hash Configuration Management)
            plugin._fetchCookieGroups = jest.fn().mockResolvedValue(null);

            const event = { preventDefault: jest.fn() };
            await plugin._handlePermission(event);

            expect(plugin._fetchCookieGroups).toHaveBeenCalled();
            expect(setItemSpy).not.toHaveBeenCalled();

            setItemSpy.mockRestore();
        });
    });

    describe('Additional Plugin Methods', () => {
        test('Google reCAPTCHA plugins are initialized when registerGoogleReCaptchaPlugins function exists', () => {
            // Test uncovered lines 285-286
            const mockRegisterFunction = jest.fn();
            window.registerGoogleReCaptchaPlugins = mockRegisterFunction;
            const initializePluginsSpy = jest.spyOn(window.PluginManager, 'initializePlugins');

            plugin._handleUpdateListener(['test-cookie'], []);

            expect(mockRegisterFunction).toHaveBeenCalled();
            expect(initializePluginsSpy).toHaveBeenCalled();

            delete window.registerGoogleReCaptchaPlugins;
            initializePluginsSpy.mockRestore();
        });

        test('_getOffCanvas behavior with and without elements', () => {
            const originalGetOffCanvas = OffCanvas.getOffCanvas;

            // Test with element available
            const mockElement = { test: 'element' };
            OffCanvas.getOffCanvas = jest.fn(() => [mockElement]);
            expect(plugin._getOffCanvas()).toBe(mockElement);

            // Test with no elements available
            OffCanvas.getOffCanvas = jest.fn(() => []);
            expect(plugin._getOffCanvas()).toBe(false);

            // Restore original function
            OffCanvas.getOffCanvas = originalGetOffCanvas;
        });

        test('_findParentEl finds parent or returns null correctly', () => {
            // Test finding correct parent element
            const grandparent = document.createElement('div');
            grandparent.className = 'grandparent';

            const parent = document.createElement('div');
            parent.className = 'parent test-class';
            grandparent.appendChild(parent);

            const child = document.createElement('div');
            child.className = 'child';
            parent.appendChild(child);

            document.body.appendChild(grandparent);

            // Should find the parent with target class
            expect(plugin._findParentEl(child, 'test-class')).toBe(parent);

            // Should return null when class not found
            expect(plugin._findParentEl(child, 'non-existent-class')).toBe(null);

            document.body.removeChild(grandparent);
        });

        test('checkbox utility functions work correctly', () => {
            // Test _isChecked
            const checkedInput = document.createElement('input');
            checkedInput.type = 'checkbox';
            checkedInput.checked = true;

            const uncheckedInput = document.createElement('input');
            uncheckedInput.type = 'checkbox';
            uncheckedInput.checked = false;

            expect(plugin._isChecked(checkedInput)).toBe(true);
            expect(plugin._isChecked(uncheckedInput)).toBe(false);

            // Test _toggleWholeGroup
            const group = document.createElement('div');
            const checkbox1 = document.createElement('input');
            checkbox1.type = 'checkbox';
            checkbox1.checked = false;
            group.appendChild(checkbox1);

            const checkbox2 = document.createElement('input');
            checkbox2.type = 'checkbox';
            checkbox2.checked = false;
            group.appendChild(checkbox2);

            // Toggle to true
            plugin._toggleWholeGroup(true, group);
            expect(checkbox1.checked).toBe(true);
            expect(checkbox2.checked).toBe(true);

            // Toggle to false
            plugin._toggleWholeGroup(false, group);
            expect(checkbox1.checked).toBe(false);
            expect(checkbox2.checked).toBe(false);
        });

        test('_getCookies with "default" type returns empty array', () => {
            const result = plugin._getCookies('default');
            expect(result).toEqual([]);
        });
    });

    describe('Checkbox Event Handling', () => {
        test('_handleCheckbox calls correct callback for parent input', () => {
            const parentCheckboxEventSpy = jest.spyOn(plugin, '_parentCheckboxEvent').mockImplementation();

            const input = document.createElement('input');
            input.classList.add(plugin.options.parentInputClass.replace('.', ''));

            const event = { target: input };

            plugin._handleCheckbox(event);

            expect(parentCheckboxEventSpy).toHaveBeenCalledWith(input);

            parentCheckboxEventSpy.mockRestore();
        });

        test('_handleCheckbox calls correct callback for child input', () => {
            const childCheckboxEventSpy = jest.spyOn(plugin, '_childCheckboxEvent').mockImplementation();

            const input = document.createElement('input');
            // Don't add parent class, so it's treated as child

            const event = { target: input };

            plugin._handleCheckbox(event);

            expect(childCheckboxEventSpy).toHaveBeenCalledWith(input);

            childCheckboxEventSpy.mockRestore();
        });

        test('_parentCheckboxEvent toggles whole group', () => {
            const toggleWholeGroupSpy = jest.spyOn(plugin, '_toggleWholeGroup').mockImplementation();
            const findParentElSpy = jest.spyOn(plugin, '_findParentEl').mockReturnValue(document.createElement('div'));

            const target = document.createElement('input');
            target.type = 'checkbox';
            target.checked = true;

            plugin._parentCheckboxEvent(target);

            expect(findParentElSpy).toHaveBeenCalledWith(target, plugin.options.groupClass);
            expect(toggleWholeGroupSpy).toHaveBeenCalledWith(true, expect.any(HTMLElement));

            toggleWholeGroupSpy.mockRestore();
            findParentElSpy.mockRestore();
        });

        test('_childCheckboxEvent toggles parent checkbox', () => {
            const toggleParentCheckboxSpy = jest.spyOn(plugin, '_toggleParentCheckbox').mockImplementation();
            const findParentElSpy = jest.spyOn(plugin, '_findParentEl').mockReturnValue(document.createElement('div'));

            const target = document.createElement('input');
            target.type = 'checkbox';
            target.checked = false;

            plugin._childCheckboxEvent(target);

            expect(findParentElSpy).toHaveBeenCalledWith(target, plugin.options.groupClass);
            expect(toggleParentCheckboxSpy).toHaveBeenCalledWith(false, expect.any(HTMLElement));

            toggleParentCheckboxSpy.mockRestore();
            findParentElSpy.mockRestore();
        });

        test('_toggleParentCheckbox handles different child checkbox states correctly', () => {
            const createGroup = (childStates) => {
                const group = document.createElement('div');

                const parentCheckbox = document.createElement('input');
                parentCheckbox.type = 'checkbox';
                parentCheckbox.className = plugin.options.parentInputClass.replace('.', '');
                group.appendChild(parentCheckbox);

                childStates.forEach(checked => {
                    const childCheckbox = document.createElement('input');
                    childCheckbox.type = 'checkbox';
                    childCheckbox.checked = checked;
                    group.appendChild(childCheckbox);
                });

                return { group, parentCheckbox };
            };

            // Test with some children checked (indeterminate state)
            const { group: group1, parentCheckbox: parent1 } = createGroup([true, false]);
            plugin._toggleParentCheckbox(true, group1);
            expect(parent1.checked).toBe(true);
            expect(parent1.indeterminate).toBe(true);

            // Test with no children checked
            const { group: group2, parentCheckbox: parent2 } = createGroup([false, false]);
            plugin._toggleParentCheckbox(false, group2);
            expect(parent2.checked).toBe(false);
            expect(parent2.indeterminate).toBe(false);

            // Test with all children checked
            const { group: group3, parentCheckbox: parent3 } = createGroup([true, true]);
            plugin._toggleParentCheckbox(true, group3);
            expect(parent3.checked).toBe(true);
            expect(parent3.indeterminate).toBe(false);
        });
    });

    describe('Event Subscription and Registration', () => {
        test('_registerEvents uses event delegation on document', () => {
            const addEventListenerSpy = jest.spyOn(document, 'addEventListener');

            // Clear the existing handler to test fresh registration
            plugin._delegatedEventHandler = null;

            // Re-register events
            plugin._registerEvents();

            // Should add a single delegated event listener on document with capture phase
            expect(addEventListenerSpy).toHaveBeenCalledWith('click', expect.any(Function), true);

            addEventListenerSpy.mockRestore();
        });

        test.each([
            {
                description: 'button open selector',
                className: 'js-cookie-configuration-button',
                methodName: 'openOffCanvas',
                needsInnerButton: true,
            },
            {
                description: 'permission button',
                className: 'js-cookie-permission-button',
                methodName: '_handlePermission',
                needsInnerButton: false,
            },
            {
                description: 'accept all button',
                className: 'js-cookie-accept-all-button',
                methodName: '_acceptAllCookiesFromCookieBar',
                needsInnerButton: false,
            },
        ])('event delegation handles $description', ({ className, methodName, needsInnerButton }) => {
            const methodSpy = jest.spyOn(plugin, methodName);

            const button = document.createElement('button');
            button.className = className;

            let clickTarget = button;
            if (needsInnerButton) {
                const innerButton = document.createElement('button');
                innerButton.textContent = 'Inner';
                button.appendChild(innerButton);
                clickTarget = innerButton;
            }

            document.body.appendChild(button);

            // Event delegation is already set up, just click the button
            clickTarget.click();

            expect(methodSpy).toHaveBeenCalled();

            // Cleanup
            document.body.removeChild(button);
            methodSpy.mockRestore();
        });

        test('handles CustomEvent vs regular payload in subscription', () => {
            let requestConsentCallback;

            // Mock subscribe to capture the callback
            const subscribeSpy = jest.spyOn(document.$emitter, 'subscribe').mockImplementation((eventName, callback) => {
                if (eventName === 'CookieConfiguration/requestConsent') {
                    requestConsentCallback = callback;
                }
            });

            // Create a new instance to trigger init() and our mocked subscribe
            const newPlugin = new CookieConfiguration(document.createElement('div'));
            const openSpy = jest.spyOn(newPlugin, 'openRequestConsentOffCanvas').mockImplementation();

            // Test CustomEvent payload (lines 75-78 coverage)
            const customEvent = new CustomEvent('CookieConfiguration/requestConsent', {
                detail: {
                    route: '/custom-route',
                    cookieName: 'custom-cookie',
                },
            });
            requestConsentCallback.call(newPlugin, customEvent);
            expect(openSpy).toHaveBeenCalledWith('/custom-route', 'custom-cookie');

            // Test regular object payload
            const regularPayload = {
                route: '/regular-route',
                cookieName: 'regular-cookie',
            };

            // Simulate handler with regular payload (no instanceof check)
            requestConsentCallback.call(newPlugin, regularPayload);
            expect(openSpy).toHaveBeenCalledWith('/regular-route', 'regular-cookie');

            subscribeSpy.mockRestore();
            openSpy.mockRestore();
        });
    });

    describe('OffCanvas and UI Interactions', () => {
        test('closeOffCanvas calls callback when provided', () => {
            const callback = jest.fn();

            plugin.closeOffCanvas(callback);

            expect(callback).toHaveBeenCalled();
        });

        test('openRequestConsentOffCanvas callback with offcanvas element', () => {
            const registerEventsSpy = jest.spyOn(plugin, '_registerConsentOffcanvasEvents');
            const openSpy = jest.spyOn(AjaxOffCanvas, 'open').mockImplementation((_route, _reload, callback) => {
                callback();
            });

            plugin.openRequestConsentOffCanvas('/test-route', 'test-cookie');

            const offcanvas = document.querySelector('.offcanvas');
            expect(registerEventsSpy).toHaveBeenCalledWith(offcanvas, 'test-cookie');

            openSpy.mockRestore();
            registerEventsSpy.mockRestore();
        });

        test('openRequestConsentOffCanvas registers events on the singleton offcanvas when another offcanvas exists', () => {
            const hardCodedOffcanvas = document.createElement('div');
            hardCodedOffcanvas.className = 'offcanvas offcanvas-end';
            document.body.prepend(hardCodedOffcanvas);

            const registerEventsSpy = jest.spyOn(plugin, '_registerConsentOffcanvasEvents');
            const openSpy = jest.spyOn(AjaxOffCanvas, 'open').mockImplementation((_route, _reload, callback) => {
                callback();
            });

            plugin.openRequestConsentOffCanvas('/test-route', 'test-cookie');

            const offcanvas = document.querySelector('.js-offcanvas-singleton');
            expect(registerEventsSpy).toHaveBeenCalledWith(offcanvas, 'test-cookie');

            hardCodedOffcanvas.remove();
            openSpy.mockRestore();
            registerEventsSpy.mockRestore();
        });

        test('openRequestConsentOffCanvas handles missing parameters', () => {
            const openSpy = jest.spyOn(AjaxOffCanvas, 'open');

            // Test with missing route (line 369 coverage)
            plugin.openRequestConsentOffCanvas(null, 'test-cookie');
            expect(openSpy).not.toHaveBeenCalled();

            // Test with missing cookieName
            plugin.openRequestConsentOffCanvas('/test-route', null);
            expect(openSpy).not.toHaveBeenCalled();

            openSpy.mockRestore();
        });

        test('_registerConsentOffcanvasEvents registers all button events', () => {
            // Create a mock offcanvas with all possible buttons
            const mockOffcanvas = document.createElement('div');

            const acceptBtn = document.createElement('button');
            acceptBtn.className = 'js-wishlist-cookie-accept';
            mockOffcanvas.appendChild(acceptBtn);

            const loginBtn = document.createElement('button');
            loginBtn.className = 'js-wishlist-login';
            mockOffcanvas.appendChild(loginBtn);

            const cancelBtn = document.createElement('button');
            cancelBtn.className = 'js-wishlist-cookie-offcanvas-cancel';
            mockOffcanvas.appendChild(cancelBtn);

            const prefBtn = document.createElement('button');
            prefBtn.className = 'js-wishlist-cookie-preferences';
            mockOffcanvas.appendChild(prefBtn);

            const addEventListenerSpy = jest.spyOn(HTMLElement.prototype, 'addEventListener');

            plugin._registerConsentOffcanvasEvents(mockOffcanvas, 'test-cookie');

            // Should have added 4 event listeners (lines 398-416 coverage)
            expect(addEventListenerSpy).toHaveBeenCalledTimes(4);

            addEventListenerSpy.mockRestore();
        });

        test('_onPreferences with offcanvas element present', () => {
            const preventDefault = jest.fn();
            const event = { preventDefault };

            // Mock _getOffCanvas to return an element in the callback
            const mockOffcanvasElement = {
                addEventListener: jest.fn(),
            };

            const getOffCanvasSpy = jest.spyOn(plugin, '_getOffCanvas').mockReturnValue(mockOffcanvasElement);

            const openOffCanvasSpy = jest.spyOn(plugin, 'openOffCanvas').mockImplementation((callback) => {
                // Simulate callback execution which would run querySelector
                if (callback) callback();
            });

            plugin._onPreferences(event);

            expect(preventDefault).toHaveBeenCalled();
            expect(AjaxOffCanvas.close).toHaveBeenCalled();
            expect(openOffCanvasSpy).toHaveBeenCalled();
            expect(mockOffcanvasElement.addEventListener).toHaveBeenCalledWith('hidden.bs.offcanvas', expect.any(Function), { once: true });

            // Restore
            getOffCanvasSpy.mockRestore();
            openOffCanvasSpy.mockRestore();
        });

        test('openRequestConsentOffCanvas callback with no offcanvas element', () => {
            // Test lines 375-380 coverage - callback when offcanvas not found
            const getOffCanvasSpy = jest.spyOn(plugin, '_getOffCanvas').mockReturnValue(false); // No offcanvas found

            const registerEventsSpy = jest.spyOn(plugin, '_registerConsentOffcanvasEvents');
            const openSpy = jest.spyOn(AjaxOffCanvas, 'open').mockImplementation((_route, _reload, callback) => {
                // Simulate the callback execution
                callback();
            });

            plugin.openRequestConsentOffCanvas('/test-route', 'test-cookie');

            // Should not register events when no offcanvas is found
            expect(registerEventsSpy).not.toHaveBeenCalled();

            // Restore
            getOffCanvasSpy.mockRestore();
            openSpy.mockRestore();
            registerEventsSpy.mockRestore();
        });

        test('_onPreferences with no offcanvas element present', () => {
            // Test line 765 coverage - return when no offcanvas element
            const preventDefault = jest.fn();
            const event = { preventDefault };

            const getOffCanvasSpy = jest.spyOn(plugin, '_getOffCanvas').mockReturnValue(false); // No offcanvas found

            const openOffCanvasSpy = jest.spyOn(plugin, 'openOffCanvas').mockImplementation((callback) => {
                // Simulate callback execution
                if (callback) callback();
            });

            plugin._onPreferences(event);

            expect(preventDefault).toHaveBeenCalled();
            expect(AjaxOffCanvas.close).toHaveBeenCalled();
            expect(openOffCanvasSpy).toHaveBeenCalled();

            // Restore
            getOffCanvasSpy.mockRestore();
            openOffCanvasSpy.mockRestore();
        });
    });

    describe('Cookie Handling Edge Cases', () => {
        test('_handleSubmit with cookies without values', async () => {
            // Test that cookies without values are not set
            const mockResponse = {
                hash: 'test-hash',
                languageId: 'test-lang-id',
                elements: [
                    {
                        isRequired: true,
                        entries: [
                            { cookie: 'cookie-preference', value: '1', expiration: 30 },
                        ],
                    },
                    {
                        isRequired: false,
                        entries: [
                            { cookie: 'valid-cookie', value: '1', expiration: 30 },
                            { cookie: 'invalid-cookie', value: null, expiration: 30 }, // No value
                            { cookie: 'empty-cookie', value: '', expiration: 30 }, // Empty value
                        ],
                    },
                ],
            };

            global.fetch = jest.fn().mockResolvedValue({
                json: jest.fn().mockResolvedValue(mockResponse),
            });

            // Find the offcanvas element and add test checkboxes
            const offcanvas = plugin._getOffCanvas();
            const cookieList = offcanvas.querySelector('.offcanvas-cookie-list');

            // Create a test cookie group
            const testGroup = document.createElement('div');
            testGroup.className = 'offcanvas-cookie-group';
            testGroup.innerHTML = `
                <div class="offcanvas-cookie-entries">
                    <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                        <input type="checkbox" class="custom-control-input" id="cookie_valid-cookie" checked="checked" data-cookie="valid-cookie" data-cookie-value="1" data-cookie-expiration="30">
                    </div>
                    <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                        <input type="checkbox" class="custom-control-input" id="cookie_invalid-cookie" checked="checked" data-cookie="invalid-cookie">
                    </div>
                    <div class="offcanvas-cookie-entry custom-control custom-checkbox">
                        <input type="checkbox" class="custom-control-input" id="cookie_empty-cookie" checked="checked" data-cookie="empty-cookie" data-cookie-value="">
                    </div>
                </div>
            `;
            cookieList.appendChild(testGroup);

            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');

            await plugin._handleSubmit();

            // Should only set valid cookies with values (invalid and empty should not be set due to missing/empty values)
            expect(setItemSpy).toHaveBeenCalledWith('valid-cookie', '1', 30);
            expect(setItemSpy).not.toHaveBeenCalledWith('invalid-cookie', null, 30);
            expect(setItemSpy).not.toHaveBeenCalledWith('empty-cookie', '', 30);

            // Cleanup
            cookieList.removeChild(testGroup);
            setItemSpy.mockRestore();
            global.fetch.mockRestore();
        });

        test('acceptAllCookies methods work correctly with different contexts', async () => {
            const mockResponse = {
                hash: 'test-hash-789',
                languageId: 'test-lang-id',
                cookieHashes: { analytics: 'analytics-hash' },
                elements: [
                    {
                        isRequired: false,
                        entries: [
                            {
                                cookie: 'analytics',
                                value: '1',
                                expiration: 30,
                            },
                        ],
                    },
                ],
            };

            global.fetch = jest.fn().mockResolvedValue({
                json: jest.fn().mockResolvedValue(mockResponse),
            });

            const closeOffCanvasSpy = jest.spyOn(plugin, 'closeOffCanvas').mockImplementation();
            const fetchCookieGroupsSpy = jest.spyOn(plugin, '_fetchCookieGroups');
            const applyCookieConfigurationSpy = jest.spyOn(plugin, '_applyCookieConfiguration');

            // Test acceptAllCookies
            await plugin.acceptAllCookies(false);
            expect(fetchCookieGroupsSpy).toHaveBeenCalled();
            expect(applyCookieConfigurationSpy).toHaveBeenCalledWith(mockResponse.elements, 'all', [], mockResponse.languageId, mockResponse.cookieHashes);
            expect(closeOffCanvasSpy).toHaveBeenCalled();

            // Test _acceptAllCookiesFromOffCanvas
            fetchCookieGroupsSpy.mockClear();
            applyCookieConfigurationSpy.mockClear();
            closeOffCanvasSpy.mockClear();

            await plugin._acceptAllCookiesFromOffCanvas();
            expect(fetchCookieGroupsSpy).toHaveBeenCalled();
            expect(applyCookieConfigurationSpy).toHaveBeenCalledWith(mockResponse.elements, 'all', [], mockResponse.languageId, mockResponse.cookieHashes);
            expect(closeOffCanvasSpy).toHaveBeenCalled();

            closeOffCanvasSpy.mockRestore();
            fetchCookieGroupsSpy.mockRestore();
            applyCookieConfigurationSpy.mockRestore();
            global.fetch.mockRestore();
        });
    });

    describe('Cookie Groups Fetching', () => {
        test('_fetchCookieGroups makes correct API call and returns data', async () => {
            const mockResponse = {
                hash: 'test-hash',
                languageId: 'test-lang-id',
                elements: [{ cookie: 'test-cookie' }],
            };

            global.fetch = jest.fn().mockResolvedValue({
                json: jest.fn().mockResolvedValue(mockResponse),
            });

            const result = await plugin._fetchCookieGroups();

            expect(global.fetch).toHaveBeenCalledWith(window.router['frontend.cookie.groups'], {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            expect(result).toEqual(mockResponse);

            global.fetch.mockRestore();
        });

        test('_fetchCookieGroups handles errors and returns null', async () => {
            const consoleErrorSpy = jest.spyOn(console, 'error').mockImplementation();

            global.fetch = jest.fn().mockRejectedValue(new Error('Network error'));

            const result = await plugin._fetchCookieGroups();

            expect(result).toBeNull();
            expect(consoleErrorSpy).toHaveBeenCalledWith('Failed to fetch cookie groups:', expect.any(Error));

            global.fetch.mockRestore();
            consoleErrorSpy.mockRestore();
        });
    });


    describe('Per-language hash storage helpers', () => {
        afterEach(() => {
            jest.restoreAllMocks();
        });

        test.each([
            ['null', null, 'lang-123', null],
            ['empty string', '', 'lang-123', null],
            ['legacy plain string (deprecated)', 'plain-string-hash', 'lang-123', null],
            ['malformed JSON', '{invalid-json', 'lang-123', null],
            ['valid JSON, language exists', JSON.stringify({ 'lang-123': 'hash-123' }), 'lang-123', 'hash-123'],
            ['valid JSON, language missing', JSON.stringify({ 'lang-123': 'hash-123' }), 'lang-456', null],
        ])('_getStoredHashForLanguage handles %s', (_name, storedData, langId, expected) => {
            expect(plugin._getStoredHashForLanguage(storedData, langId)).toBe(expected);
        });

        test.each([
            ['new hash (no existing)', null, 'lang-123', 'hash-123', { 'lang-123': 'hash-123' }],
            ['merge with existing', JSON.stringify({ 'lang-existing': 'existing-hash' }), 'lang-new', 'new-hash', { 'lang-existing': 'existing-hash', 'lang-new': 'new-hash' }],
            ['update existing language', JSON.stringify({ 'lang-123': 'old-hash' }), 'lang-123', 'updated-hash', { 'lang-123': 'updated-hash' }],
            ['replace legacy string', 'plain-string-hash', 'lang-123', 'new-hash', { 'lang-123': 'new-hash' }],
        ])('_storeHashForLanguage stores %s', (_name, existingData, langId, newHash, expected) => {
            if (existingData) {
                jest.spyOn(CookieStorage, 'getItem').mockReturnValue(existingData);
            }
            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');

            plugin._storeHashForLanguage(langId, newHash);

            expect(setItemSpy).toHaveBeenCalledWith(
                plugin.options.cookieConfigHash,
                JSON.stringify(expected),
                30,
            );
        });
    });

    describe('Cookie expiration configuration', () => {
        test.each([
            ['default (undefined)', undefined, 30],
            ['valid number', 60, 60],
            ['valid numeric string', '90', 90],
            ['invalid string', 'invalid', 30],
            ['negative number', -5, 30],
            ['zero', 0, 30],
            ['float', 3.14, 30],
        ])('_getDefaultCookieExpiration handles %s', (_name, value, expected) => {
            const testPlugin = new CookieConfiguration(document.body, value !== undefined ? { defaultCookieExpiration: value } : {});
            expect(testPlugin._getDefaultCookieExpiration()).toBe(expected);
        });
    });

    describe('Consent logging', () => {
        const cookieGroups = [
            {
                technicalName: 'cookie.groupRequired',
                isRequired: true,
                entries: [{ cookie: 'session-' }, { cookie: 'timezone' }],
            },
            {
                technicalName: 'cookie.groupStatistical',
                isRequired: false,
                entries: [{ cookie: 'lorem' }, { cookie: 'ipsum' }],
            },
        ];

        beforeEach(() => {
            window.router['frontend.cookie.consent.log'] = 'https://shop.example.com/cookie/consent-log';
            CookieStorage.setItem(plugin.options.cookieConsentId, 'existing-consent-id', 30);
        });

        afterEach(() => {
            delete navigator.sendBeacon;
            CookieStorage.removeItem(plugin.options.cookieConsentId);
        });

        test('_logConsent sends the payload via sendBeacon', () => {
            navigator.sendBeacon = jest.fn(() => true);
            global.fetch = jest.fn();

            plugin._logConsent('accept_all');

            expect(navigator.sendBeacon).toHaveBeenCalledTimes(1);
            expect(navigator.sendBeacon).toHaveBeenCalledWith(
                'https://shop.example.com/cookie/consent-log',
                expect.any(Blob),
            );
            expect(global.fetch).not.toHaveBeenCalled();
        });

        test('_logConsent sends the consent id and the ticked cookies, no group conclusion', () => {
            global.fetch = jest.fn(() => Promise.resolve());

            plugin._logConsent('accept_selected', ['lorem']);

            expect(global.fetch).toHaveBeenCalledWith('https://shop.example.com/cookie/consent-log', {
                method: 'POST',
                body: JSON.stringify({
                    consentId: 'existing-consent-id',
                    consentAction: 'accept_selected',
                    acceptedCookies: ['lorem'],
                }),
                keepalive: true,
                headers: { 'Content-Type': 'application/json' },
            });
        });

        test('_logConsent does nothing when the route is not registered', () => {
            delete window.router['frontend.cookie.consent.log'];
            navigator.sendBeacon = jest.fn();
            global.fetch = jest.fn();

            plugin._logConsent('accept_all');

            expect(navigator.sendBeacon).not.toHaveBeenCalled();
            expect(global.fetch).not.toHaveBeenCalled();
        });

        test('_getConsentId generates a token once and reuses it afterwards', () => {
            CookieStorage.removeItem(plugin.options.cookieConsentId);

            const first = plugin._getConsentId();
            const second = plugin._getConsentId();

            expect(first).toMatch(/^[A-Za-z0-9_-]{1,64}$/);
            expect(second).toBe(first);
            expect(CookieStorage.getItem(plugin.options.cookieConsentId)).toBe(first);
        });

        test('_getConsentId keeps the token of an earlier decision', () => {
            expect(plugin._getConsentId()).toBe('existing-consent-id');
        });

        test('_getConsentId takes the cookie lifetime from the cookie configuration', () => {
            const setItemSpy = jest.spyOn(CookieStorage, 'setItem');
            const groupsWithConsentId = [{
                technicalName: 'cookie.groupRequired',
                isRequired: true,
                entries: [{ cookie: 'session-' }, { cookie: 'cookie-consent-id', expiration: 120 }],
            }];

            plugin._getConsentId(groupsWithConsentId);
            expect(setItemSpy).toHaveBeenLastCalledWith('cookie-consent-id', 'existing-consent-id', 120);

            // Without the declared entry the default lifetime applies
            plugin._getConsentId(cookieGroups);
            expect(setItemSpy).toHaveBeenLastCalledWith('cookie-consent-id', 'existing-consent-id', 30);

            setItemSpy.mockRestore();
        });

        test('_generateConsentId prefers the browser UUID and falls back to random hex', () => {
            const originalCrypto = window.crypto;

            Object.defineProperty(window, 'crypto', { value: { randomUUID: () => 'browser-uuid' }, configurable: true });
            expect(plugin._generateConsentId()).toBe('browser-uuid');

            Object.defineProperty(window, 'crypto', { value: undefined, configurable: true });
            expect(plugin._generateConsentId()).toMatch(/^[0-9a-f]{32}$/);

            Object.defineProperty(window, 'crypto', { value: originalCrypto, configurable: true });
        });

        test('acceptAllCookies logs an accept_all consent', async () => {
            global.fetch = jest.fn().mockResolvedValue({
                json: jest.fn().mockResolvedValue({
                    hash: 'test-hash',
                    languageId: 'test-lang-id',
                    elements: cookieGroups,
                }),
            });
            const logConsentSpy = jest.spyOn(plugin, '_logConsent').mockImplementation(jest.fn());

            await plugin.acceptAllCookies();

            expect(logConsentSpy).toHaveBeenCalledWith('accept_all', [], cookieGroups);
        });

        test('_handlePermission logs an accept_required consent', async () => {
            global.fetch = jest.fn().mockResolvedValue({
                json: jest.fn().mockResolvedValue({
                    hash: 'test-hash',
                    languageId: 'test-lang-id',
                    elements: cookieGroups,
                }),
            });
            const logConsentSpy = jest.spyOn(plugin, '_logConsent').mockImplementation(jest.fn());

            await plugin._handlePermission({ preventDefault: jest.fn() });

            expect(logConsentSpy).toHaveBeenCalledWith('accept_required', [], cookieGroups);
        });

        test('_handleSubmit logs the checked cookies, not a group verdict', async () => {
            global.fetch = jest.fn().mockResolvedValue({
                json: jest.fn().mockResolvedValue({
                    hash: 'test-hash',
                    languageId: 'test-lang-id',
                    elements: cookieGroups,
                }),
            });
            const logConsentSpy = jest.spyOn(plugin, '_logConsent').mockImplementation(jest.fn());
            jest.spyOn(plugin, '_getCookies').mockReturnValue([
                { cookie: 'lorem', required: false },
            ]);

            await plugin._handleSubmit();

            expect(logConsentSpy).toHaveBeenCalledWith('accept_selected', ['lorem'], cookieGroups);
        });

        test('_onAccept logs the feature cookie together with the earlier selection', async () => {
            const groupsWithWishlist = [
                ...cookieGroups,
                {
                    technicalName: 'cookie.groupComfortFeatures',
                    isRequired: false,
                    entries: [{ cookie: 'wishlist-enabled' }],
                },
            ];
            global.fetch = jest.fn().mockResolvedValue({
                json: jest.fn().mockResolvedValue({
                    hash: 'test-hash',
                    languageId: 'test-lang-id',
                    elements: groupsWithWishlist,
                }),
            });
            const logConsentSpy = jest.spyOn(plugin, '_logConsent').mockImplementation(jest.fn());
            CookieStorage.setItem('lorem', '1', 30);

            await plugin._onAccept('wishlist-enabled');

            // Only the new cookie would record the earlier accepted statistics as rejected
            expect(logConsentSpy).toHaveBeenCalledWith('accept_selected', ['lorem', 'wishlist-enabled'], groupsWithWishlist);
            expect(AjaxOffCanvas.close).toHaveBeenCalled();

            CookieStorage.removeItem('lorem');
            CookieStorage.removeItem('wishlist-enabled');
        });

        test('_onAccept does not fetch the cookie groups while logging is off', async () => {
            delete window.router['frontend.cookie.consent.log'];
            global.fetch = jest.fn();

            await plugin._onAccept('wishlist-enabled');

            expect(global.fetch).not.toHaveBeenCalled();
            expect(CookieStorage.getItem('wishlist-enabled')).toBe('1');

            CookieStorage.removeItem('wishlist-enabled');
        });
    });
});

describe('Cookie configuration additions and removals', () => {
    const configuration = (hash, cookies, languageId = 'language-id', changedHashes = {}) => {
        const cookieHashes = {
            'cookie-preference': 'cookie-preference-hash',
            'cookie-config-hash': 'cookie-config-hash-hash',
        };
        cookies.forEach(cookie => { cookieHashes[cookie] = `${cookie}-hash`; });

        return {
            hash,
            languageId,
            cookieHashes: { ...cookieHashes, ...changedHashes },
            elements: [
                {
                    isRequired: true,
                    entries: [
                        { cookie: 'cookie-preference', value: '1', expiration: 30 },
                        { cookie: 'cookie-config-hash', value: hash, expiration: 30 },
                    ],
                },
                {
                    entries: cookies.map(cookie => ({ cookie, value: '1', expiration: 30 })),
                },
            ],
        };
    };

    const accept = (data, mode) => {
        plugin._applyCookieConfiguration(data.elements, mode, [], data.languageId, plugin._getCookieHashes(data));
    };

    let plugin;

    beforeEach(() => {
        window.router = {
            'frontend.cookie.groups': '/cookie/groups',
            'frontend.cookie.offcanvas': '/cookie/offcanvas',
        };
        window.PluginManager = {
            initializePlugins: jest.fn(),
            getPluginInstancesFromElement: jest.fn(() => new Map()),
            getPlugin: jest.fn(() => new Map([['instances', []]])),
        };
        global.fetch = jest.fn();
        plugin = new CookieConfiguration(document.createElement('div'));
    });

    afterEach(() => {
        plugin.destroy();
        jest.restoreAllMocks();
        document.cookie.split(';').forEach(cookie => CookieStorage.removeItem(cookie.split('=')[0].trim()));
        Storage.removeItem('cookie-config-hash-language-id-cookies');
        Storage.removeItem('cookie-config-hash-other-language-id-cookies');
    });

    test('removing a cookie preserves consent and remaining choices without showing the banner', async () => {
        accept(configuration('previous-hash', ['analytics', 'advertising']), 'all');
        const current = configuration('current-hash', ['analytics']);
        fetch.mockResolvedValue({ json: async () => current });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');
        const reset = jest.spyOn(plugin, '_resetCookieConfiguration');
        const publish = jest.spyOn(document.$emitter, 'publish');

        await plugin._checkCookieConfigurationHash();

        expect(reset).not.toHaveBeenCalled();
        expect(showBanner).not.toHaveBeenCalled();
        expect(CookieStorage.getItem('cookie-preference')).toBe('1');
        expect(CookieStorage.getItem('analytics')).toBe('1');
        expect(CookieStorage.getItem('advertising')).toBeFalsy();
        expect(publish).toHaveBeenCalledWith(COOKIE_CONFIGURATION_UPDATE, { advertising: false });
        expect(plugin._getStoredHashForLanguage(CookieStorage.getItem('cookie-config-hash'), current.languageId)).toBe(current.hash);
        expect(plugin._getStoredCookieHashes(current.languageId, current.hash)).toEqual(current.cookieHashes);
    });

    test.each([
        ['adding a cookie', ['analytics'], ['analytics', 'advertising']],
        ['replacing a cookie', ['analytics'], ['advertising']],
        ['adding a cookie after all optional cookies were removed', [], ['advertising']],
    ])('%s requires renewed consent', async (_name, previousNames, currentNames) => {
        accept(configuration('previous-hash', previousNames), 'all');
        fetch.mockResolvedValue({ json: async () => configuration('current-hash', currentNames) });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(CookieStorage.getItem('cookie-preference')).toBeFalsy();
        [...previousNames, ...currentNames].forEach(name => expect(CookieStorage.getItem(name)).toBeFalsy());
        expect(showBanner).toHaveBeenCalledTimes(1);
    });

    test.each([
        ['removing all optional cookies', []],
        ['changing only the configuration hash', ['analytics', 'advertising']],
        ['reordering cookies', ['advertising', 'analytics']],
    ])('%s preserves a declined choice', async (_name, currentNames) => {
        accept(configuration('previous-hash', ['analytics', 'advertising']), 'required');
        fetch.mockResolvedValue({ json: async () => configuration('current-hash', currentNames) });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(showBanner).not.toHaveBeenCalled();
        expect(CookieStorage.getItem('cookie-preference')).toBe('1');
        expect(CookieStorage.getItem('analytics')).toBeFalsy();
        expect(CookieStorage.getItem('advertising')).toBeFalsy();
    });

    test('a changed hash of a retained cookie requires renewed consent', async () => {
        accept(configuration('previous-hash', ['analytics', 'advertising']), 'all');
        const current = configuration('current-hash', ['analytics', 'advertising'], 'language-id', { analytics: 'changed-hash' });
        fetch.mockResolvedValue({ json: async () => current });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(showBanner).toHaveBeenCalledTimes(1);
        expect(CookieStorage.getItem('cookie-preference')).toBeFalsy();
        expect(CookieStorage.getItem('analytics')).toBeFalsy();
        expect(CookieStorage.getItem('advertising')).toBeFalsy();
    });

    test('making a retained cookie required asks for renewed consent and keeps the cookie', async () => {
        accept(configuration('previous-hash', ['analytics']), 'required');
        const current = configuration('current-hash', ['analytics'], 'language-id', { analytics: 'required-hash' });
        current.elements[1].isRequired = true;
        fetch.mockResolvedValue({ json: async () => current });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(showBanner).toHaveBeenCalledTimes(1);
        expect(CookieStorage.getItem('cookie-preference')).toBeFalsy();
        expect(CookieStorage.getItem('analytics')).toBe('1');
    });

    test('direct group cookies also require renewed consent when added', async () => {
        accept(configuration('previous-hash', []), 'required');
        const current = configuration('current-hash', [], 'language-id', { advertising: 'advertising-hash' });
        current.elements.push({ cookie: 'advertising', value: '1', expiration: 30 });
        fetch.mockResolvedValue({ json: async () => current });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(showBanner).toHaveBeenCalledTimes(1);
        expect(CookieStorage.getItem('advertising')).toBeFalsy();
    });

    test('a matching legacy hash records cookie hashes without asking for consent', async () => {
        const current = configuration('current-hash', ['analytics']);
        CookieStorage.setItem('cookie-preference', '1', 30);
        CookieStorage.setItem('cookie-config-hash', JSON.stringify({ [current.languageId]: current.hash }), 30);
        fetch.mockResolvedValue({ json: async () => current });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(showBanner).not.toHaveBeenCalled();
        expect(plugin._getStoredCookieHashes(current.languageId, current.hash)).toEqual(current.cookieHashes);
    });

    test.each([
        ['missing snapshot', null],
        ['invalid JSON', '{invalid'],
        ['a snapshot for another hash', JSON.stringify({ hash: 'different-hash', cookies: { analytics: 'analytics-hash' } })],
        ['invalid cookie hashes', JSON.stringify({ hash: 'previous-hash', cookies: { analytics: null } })],
        ['a snapshot containing only cookie names', JSON.stringify({ hash: 'previous-hash', cookies: ['analytics'] })],
    ])('%s falls back to asking for consent when the hash changes', async (_name, stored) => {
        CookieStorage.setItem('cookie-preference', '1', 30);
        CookieStorage.setItem('cookie-config-hash', JSON.stringify({ 'language-id': 'previous-hash' }), 30);
        if (stored !== null) {
            Storage.setItem('cookie-config-hash-language-id-cookies', stored);
        }
        fetch.mockResolvedValue({ json: async () => configuration('current-hash', []) });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(showBanner).toHaveBeenCalledTimes(1);
        expect(CookieStorage.getItem('cookie-preference')).toBeFalsy();
    });

    test.each([
        ['without cookie hashes', undefined],
        ['with an empty list of cookie hashes', []],
    ])('a response %s falls back to asking for consent when the hash changes', async (_name, cookieHashes) => {
        accept(configuration('previous-hash', ['analytics']), 'all');
        const current = { ...configuration('current-hash', ['analytics']), cookieHashes };
        fetch.mockResolvedValue({ json: async () => current });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(showBanner).toHaveBeenCalledTimes(1);
        expect(CookieStorage.getItem('cookie-preference')).toBeFalsy();
        expect(CookieStorage.getItem('analytics')).toBeFalsy();
    });

    test('cookie hashes and configuration hashes remain independent for each language', async () => {
        accept(configuration('previous-hash', ['analytics']), 'selected');
        const other = configuration('other-hash', ['advertising'], 'other-language-id');
        accept(other, 'required');
        fetch.mockResolvedValue({ json: async () => configuration('current-hash', []) });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await plugin._checkCookieConfigurationHash();

        expect(showBanner).not.toHaveBeenCalled();
        expect(plugin._getStoredCookieHashes(other.languageId, other.hash)).toEqual(other.cookieHashes);
        expect(plugin._getStoredHashForLanguage(CookieStorage.getItem('cookie-config-hash'), other.languageId)).toBe(other.hash);
    });

    test('unavailable browser storage preserves the hash-based consent fallback', async () => {
        accept(configuration('previous-hash', ['analytics']), 'all');
        jest.spyOn(Object.getPrototypeOf(Storage), 'getItem').mockImplementation(() => { throw new Error('Unavailable storage'); });
        jest.spyOn(Object.getPrototypeOf(Storage), 'setItem').mockImplementation(() => { throw new Error('Unavailable storage'); });
        fetch.mockResolvedValue({ json: async () => configuration('current-hash', []) });
        const showBanner = jest.spyOn(plugin, '_showCookieBar');

        await expect(plugin._checkCookieConfigurationHash()).resolves.toBeUndefined();

        expect(showBanner).toHaveBeenCalledTimes(1);
        expect(CookieStorage.getItem('cookie-preference')).toBeFalsy();
    });
});
