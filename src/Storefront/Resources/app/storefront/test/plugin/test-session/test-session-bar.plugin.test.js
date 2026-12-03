import TestSessionBarPlugin from 'src/plugin/test-session/test-session-bar.plugin';

/**
 * @sw-package checkout
 */
describe('TestSessionBarPlugin', () => {
    let bar;
    let resize;

    beforeEach(() => {
        document.body.innerHTML = `
            <div class="test-session-bar" data-test-session-bar="true" hidden>
                <p>Test session active: all orders will be marked as test orders.</p>
                <form action="/test-session/end" method="post">
                    <button type="submit">End test session</button>
                </form>
            </div>
        `;

        bar = document.querySelector('[data-test-session-bar]');

        // jsdom has no ResizeObserver; the tests call the observer's callback themselves
        resize = null;
        global.ResizeObserver = jest.fn((callback) => {
            resize = callback;

            return { observe: jest.fn(), disconnect: jest.fn() };
        });
    });

    afterEach(() => {
        document.cookie = 'sw-test-session=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
        document.documentElement.style.removeProperty('--test-session-bar-height');
        delete global.ResizeObserver;
    });

    it('shows the bar while the marker cookie of a test session is set', () => {
        document.cookie = 'sw-test-session=1; path=/';

        new TestSessionBarPlugin(bar);

        expect(bar.hidden).toBe(false);
    });

    it('keeps the bar hidden without the marker cookie', () => {
        new TestSessionBarPlugin(bar);

        expect(bar.hidden).toBe(true);
    });

    it('shares the height of the shown bar, so the sticky cart summary sticks below it', () => {
        document.cookie = 'sw-test-session=1; path=/';
        Object.defineProperty(bar, 'offsetHeight', { configurable: true, value: 66 });

        new TestSessionBarPlugin(bar);
        resize();

        expect(document.documentElement.style.getPropertyValue('--test-session-bar-height')).toBe('66px');

        // the bar wraps to more lines on a narrow window
        Object.defineProperty(bar, 'offsetHeight', { configurable: true, value: 122 });
        resize();

        expect(document.documentElement.style.getPropertyValue('--test-session-bar-height')).toBe('122px');
    });

    it('shares no height while the bar stays hidden, so the cart summary keeps sticking to the top', () => {
        new TestSessionBarPlugin(bar);

        expect(global.ResizeObserver).not.toHaveBeenCalled();
        expect(document.documentElement.style.getPropertyValue('--test-session-bar-height')).toBe('');
    });
});
