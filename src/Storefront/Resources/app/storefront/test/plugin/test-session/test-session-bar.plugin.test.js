import TestSessionBarPlugin from 'src/plugin/test-session/test-session-bar.plugin';

/**
 * @sw-package checkout
 */
describe('TestSessionBarPlugin', () => {
    let bar;
    let resize;
    let observe;
    let disconnect;

    beforeEach(() => {
        document.body.innerHTML = `
            <div class="test-session-bar sticky-top d-none" data-test-session-bar="true">
                <p>Test session active: all orders will be marked as test orders.</p>
                <form action="/test-session/end" method="post">
                    <button type="submit">End test session</button>
                </form>
            </div>
        `;

        bar = document.querySelector('[data-test-session-bar]');

        // jsdom has no ResizeObserver, so the tests call its callback
        resize = null;
        observe = jest.fn();
        disconnect = jest.fn();
        global.ResizeObserver = jest.fn((callback) => {
            resize = callback;

            return { observe, disconnect };
        });
    });

    afterEach(() => {
        document.documentElement.style.removeProperty('--test-session-bar-height');
        delete global.ResizeObserver;
    });

    it('shows the bar', () => {
        new TestSessionBarPlugin(bar);

        expect(bar.classList.contains('d-none')).toBe(false);
    });

    it('shares the height of the shown bar, so the sticky cart summary sticks below it', () => {
        Object.defineProperty(bar, 'offsetHeight', { configurable: true, value: 66 });

        new TestSessionBarPlugin(bar);
        resize();

        expect(document.documentElement.style.getPropertyValue('--test-session-bar-height')).toBe('66px');

        // the bar wraps on a narrow window
        Object.defineProperty(bar, 'offsetHeight', { configurable: true, value: 122 });
        resize();

        expect(document.documentElement.style.getPropertyValue('--test-session-bar-height')).toBe('122px');
    });

    it('sticks below the staging notice', () => {
        const notice = document.createElement('div');
        notice.classList.add('storefront-staging-info');
        document.body.prepend(notice);
        Object.defineProperty(notice, 'offsetHeight', { value: 56 });
        Object.defineProperty(bar, 'offsetHeight', { value: 66 });

        new TestSessionBarPlugin(bar);
        resize();

        // the notice can wrap on its own
        expect(observe).toHaveBeenCalledWith(notice);
        expect(bar.style.top).toBe('56px');
        expect(document.documentElement.style.getPropertyValue('--test-session-bar-height')).toBe('122px');
    });

    it('stops watching the height when an override replaces it', () => {
        new TestSessionBarPlugin(bar).destroy();

        expect(disconnect).toHaveBeenCalledTimes(1);
    });
});
