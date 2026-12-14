import AjaxOffcanvas from 'src/plugin/offcanvas/ajax-offcanvas.plugin';

/**
 * @package storefront
 */
describe('AjaxOffcanvas tests', () => {

    beforeEach(() => {
        window.PluginManager.initializePluginsInParentElement = jest.fn();

        window.focusHandler = {
            saveFocusState: jest.fn(),
            resumeFocusState: jest.fn(),
            setInitialFocus: jest.fn(),
            // @todo: Remove when upstream issue https://github.com/twbs/bootstrap/issues/42503 is resolved.
            _addFocusTrapGuard: jest.fn(),
            _removeFocusTrapGuard: jest.fn(),
        };
    });

    afterEach(() => {
        jest.useRealTimers();
        document.body.innerHTML = '';
    });

    it('should open with data from url (POST)', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                text: () => Promise.resolve('<div>Interesting content from POST request</div>'),
            })
        );

        AjaxOffcanvas.open(
            '/route/action',
            ['foo', 'bar'],
            null,
            'left',
            true,
            350,
            false,
            'my-class'
        );
        await new Promise(process.nextTick);

        // Ensure OffCanvas exists and has content from ajax request
        expect(AjaxOffcanvas.exists()).toBe(true);
        expect(document.querySelector('.offcanvas').innerHTML).toBe('<div>Interesting content from POST request</div>');

        // Ensure plugins will be re-initialized within the offcanvas
        expect(window.PluginManager.initializePluginsInParentElement).toHaveBeenCalledTimes(1);
    });

    it('should open with data from url (GET)', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                text: () => Promise.resolve('<div>Interesting content from GET request</div>'),
            })
        );

        AjaxOffcanvas.open(
            '/route/action',
            null,
            null,
            'left',
            true,
            350,
            false,
            'my-class'
        );
        await new Promise(process.nextTick);

        // Ensure OffCanvas exists and has content from ajax request
        expect(AjaxOffcanvas.exists()).toBe(true);
        expect(document.querySelector('.offcanvas').innerHTML).toBe('<div>Interesting content from GET request</div>');

        // Ensure plugins will be re-initialized within the offcanvas
        expect(window.PluginManager.initializePluginsInParentElement).toHaveBeenCalledTimes(1);
    });

    it('should execute callback after request', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                text: () => Promise.resolve('<div>Interesting content from GET request</div>'),
            })
        );

        const callbackFn = jest.fn(() => {
            const el = document.createElement('p');
            document.body.appendChild(el);
        });

        AjaxOffcanvas.open(
            '/route/action',
            null,
            callbackFn,
            'left',
            true,
            350,
            false,
            'my-class'
        );
        await new Promise(process.nextTick);

        // Ensure OffCanvas exists and callback was executed
        expect(AjaxOffcanvas.exists()).toBe(true);
        expect(callbackFn).toHaveBeenCalledTimes(1);
        expect(document.querySelector('p')).toBeTruthy();

        AjaxOffcanvas.close();

        // Ensure plugins will be re-initialized within the offcanvas
        expect(window.PluginManager.initializePluginsInParentElement).toHaveBeenCalledTimes(1);
    });

    it('should throw error when no URL is passed', () => {
        expect(() => AjaxOffcanvas.open()).toThrow('A url must be given!');
    });

    it.each([
        ['is still in its show transition', 150],
        ['is already shown', 1000],
    ])('reuses the existing offcanvas when reopened while the previous one %s', async (_, delay) => {
        await new Promise(resolve => setTimeout(resolve, 0));
        jest.useFakeTimers({ doNotFake: ['nextTick'] });
        const pushState = jest.spyOn(window.history, 'pushState');
        window.history.replaceState(null, '');
        document.body.removeAttribute('style');
        document.body.removeAttribute('data-bs-overflow');
        document.body.removeAttribute('data-bs-padding-right');
        document.body.innerHTML = '<style>.offcanvas { transition-duration: 0.3s; transition-delay: 0s; }</style>';

        const onError = jest.fn(event => event.message);
        window.addEventListener('error', onError);

        global.fetch = jest.fn()
            .mockResolvedValueOnce({ text: () => Promise.resolve('<div>First response</div>') })
            .mockResolvedValueOnce({ text: () => Promise.resolve('<div>Second response</div>') });

        AjaxOffcanvas.open('/route/first');
        const firstOffCanvas = AjaxOffcanvas.getOffCanvas()[0];
        jest.advanceTimersByTime(delay);
        AjaxOffcanvas.open('/route/second');

        await new Promise(process.nextTick);
        jest.runAllTimers();

        expect(AjaxOffcanvas.getOffCanvas()).toHaveLength(1);
        expect(AjaxOffcanvas.getOffCanvas()[0]).toBe(firstOffCanvas);
        expect(firstOffCanvas.innerHTML).toBe('<div>Second response</div>');
        expect(document.querySelectorAll('.offcanvas-backdrop')).toHaveLength(1);

        AjaxOffcanvas.close();
        jest.runAllTimers();

        window.removeEventListener('error', onError);
        expect(onError.mock.results.map(result => result.value)).toEqual([]);
        expect(document.body.style.overflow).toBe('');
        expect(pushState).toHaveBeenCalledTimes(1);
        pushState.mockRestore();
    });
});
