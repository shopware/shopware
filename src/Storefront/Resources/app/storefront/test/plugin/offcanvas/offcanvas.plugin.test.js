import OffCanvas, { OffCanvasInstance } from 'src/plugin/offcanvas/offcanvas.plugin';
import FocusHandler from 'src/helper/focus-handler.helper';

/**
 * @package storefront
 */
describe('OffCanvas tests', () => {

    beforeEach(() => {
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

    it('should create and open with content', () => {
        jest.useFakeTimers();

        OffCanvas.open('Interesting content');
        jest.runAllTimers();

        // Ensure offCanvas was injected to the DOM by selecting it
        const offCanvasElement = document.querySelector('.offcanvas');

        // Ensure exists check works
        expect(OffCanvas.exists()).toBe(true);

        // Ensure OffCanvas has all configured CSS classes
        expect(offCanvasElement.classList.contains('show')).toBe(true);

        // Ensure accessibility attrs are set
        expect(offCanvasElement.getAttribute('aria-modal')).toBe('true');
        expect(offCanvasElement.getAttribute('role')).toBe('dialog');

        // Ensure the OffCanvas content is set
        expect(offCanvasElement.innerHTML).toBe('Interesting content');
    });

    it.each([
        ['is still in its show transition', 150],
        ['is already shown', 1000],
    ])('reuses the existing offcanvas when reopened while the previous one %s', (_, delay) => {
        jest.useFakeTimers();
        const pushState = jest.spyOn(window.history, 'pushState');
        window.history.replaceState(null, '');
        // earlier tests leave their scroll lock on the body
        document.body.removeAttribute('style');
        document.body.removeAttribute('data-bs-overflow');
        document.body.removeAttribute('data-bs-padding-right');
        // without a transition duration Bootstrap runs its show/hide callbacks synchronously
        document.body.innerHTML = '<style>.offcanvas { transition-duration: 0.3s; transition-delay: 0s; }</style>';

        const onError = jest.fn(event => event.message);
        window.addEventListener('error', onError);

        OffCanvas.open('First content');
        const firstOffCanvas = OffCanvas.getOffCanvas()[0];
        jest.advanceTimersByTime(delay);

        const callback = jest.fn();
        OffCanvas.open('Second content', callback);

        jest.runAllTimers();

        expect(OffCanvas.getOffCanvas()).toHaveLength(1);
        expect(OffCanvas.getOffCanvas()[0]).toBe(firstOffCanvas);
        expect(firstOffCanvas.innerHTML).toBe('Second content');
        expect(callback).toHaveBeenCalledTimes(1);
        expect(document.querySelectorAll('.offcanvas-backdrop')).toHaveLength(1);

        OffCanvas.close();
        jest.runAllTimers();

        window.removeEventListener('error', onError);
        expect(onError.mock.results.map(result => result.value)).toEqual([]);
        expect(document.body.style.overflow).toBe('');
        expect(pushState).toHaveBeenCalledTimes(1);
    });

    it('reopens cleanly while the previous offcanvas is still closing', () => {
        jest.useFakeTimers();
        document.body.removeAttribute('style');
        document.body.removeAttribute('data-bs-overflow');
        document.body.removeAttribute('data-bs-padding-right');
        document.body.innerHTML = '<style>.offcanvas { transition-duration: 0.3s; transition-delay: 0s; }</style>';

        const onError = jest.fn(event => event.message);
        window.addEventListener('error', onError);

        OffCanvas.open('First content');
        jest.runAllTimers();

        OffCanvas.close();
        jest.advanceTimersByTime(150);

        OffCanvas.open('Second content');
        jest.runAllTimers();

        expect(OffCanvas.getOffCanvas()).toHaveLength(1);
        expect(OffCanvas.getOffCanvas()[0].innerHTML).toBe('Second content');
        expect(document.querySelectorAll('.offcanvas-backdrop')).toHaveLength(1);

        OffCanvas.close();
        jest.runAllTimers();

        window.removeEventListener('error', onError);
        expect(onError.mock.results.map(result => result.value)).toEqual([]);
        expect(document.body.style.overflow).toBe('');
    });

    it.each([
        ['position', ['right', true, 350, false, '']],
        ['closable', ['left', false, 350, false, '']],
        ['fullwidth', ['left', true, 350, true, '']],
        ['cssClass', ['left', true, 350, false, 'cart-offcanvas']],
    ])('replaces the open offcanvas when %s differs', (_, options) => {
        jest.useFakeTimers();
        document.body.innerHTML = '<style>.offcanvas { transition-duration: 0.3s; transition-delay: 0s; }</style>';

        OffCanvas.open('First content', null, 'left', true, 350, false, '');
        const firstOffCanvas = OffCanvas.getOffCanvas()[0];
        jest.runAllTimers();

        OffCanvas.open('Second content', null, ...options);
        jest.runAllTimers();

        const currentOffCanvas = OffCanvas.getOffCanvas()[0];
        expect(OffCanvas.getOffCanvas()).toHaveLength(1);
        expect(currentOffCanvas).not.toBe(firstOffCanvas);
        expect(currentOffCanvas.innerHTML).toBe('Second content');
    });

    it('replaces an open offcanvas that was not created by OffCanvas', () => {
        jest.useFakeTimers();
        document.body.innerHTML = '<div class="offcanvas js-offcanvas-singleton show">Existing content</div>';
        const existingOffCanvas = document.querySelector('.offcanvas');

        OffCanvas.open('New content');
        jest.runAllTimers();

        const currentOffCanvas = OffCanvas.getOffCanvas()[0];
        expect(OffCanvas.getOffCanvas()).toHaveLength(1);
        expect(currentOffCanvas).not.toBe(existingOffCanvas);
        expect(currentOffCanvas.innerHTML).toBe('New content');
    });

    it('should close', () => {
        jest.useFakeTimers();

        // Open the OffCanvas
        OffCanvas.open('Interesting content');
        jest.runAllTimers();

        // Ensue OffCanvas was opened
        expect(OffCanvas.exists()).toBe(true);
        expect(document.querySelector('.offcanvas').classList.contains('show')).toBe(true);

        // Close the OffCanvas
        OffCanvas.close();
        jest.runAllTimers();

        // Ensure OffCanvas is no longer existing in the DOM
        expect(document.querySelector('.offcanvas')).toBeFalsy();
        expect(OffCanvas.exists()).toBe(false);
    });

    it('restores the previous accessibility state of the background after closing', () => {
        document.body.innerHTML = `
            <header id="header"></header>
            <main id="main" aria-hidden="false"></main>
            <footer id="footer" inert></footer>
        `;

        const header = document.getElementById('header');
        const main = document.getElementById('main');
        const footer = document.getElementById('footer');
        footer.inert = true;

        jest.useFakeTimers();
        OffCanvas.open('Interesting content');
        jest.runAllTimers();

        [header, main, footer].forEach(element => {
            expect(element.inert).toBe(true);
            expect(element.getAttribute('aria-hidden')).toBe('true');
        });

        OffCanvas.close();
        jest.runAllTimers();

        expect(header.inert).not.toBe(true);
        expect(header.hasAttribute('aria-hidden')).toBe(false);
        expect(main.inert).not.toBe(true);
        expect(main.getAttribute('aria-hidden')).toBe('false');
        expect(footer.inert).toBe(true);
        expect(footer.hasAttribute('aria-hidden')).toBe(false);
    });

    it('saves and restores the focused trigger before making the background inaccessible', () => {
        document.body.innerHTML = `
            <main id="main">
                <button id="trigger">Open offcanvas</button>
            </main>
        `;

        const main = document.getElementById('main');
        const trigger = document.getElementById('trigger');
        let savedFocus = null;

        window.focusHandler.saveFocusState.mockImplementation(() => {
            expect(main.inert).not.toBe(true);
            expect(main.hasAttribute('aria-hidden')).toBe(false);
            savedFocus = document.activeElement;
        });
        window.focusHandler.resumeFocusState.mockImplementation(() => savedFocus?.focus());

        trigger.focus();
        jest.useFakeTimers();
        OffCanvas.open('Interesting content');
        jest.runAllTimers();

        expect(window.focusHandler.saveFocusState).toHaveBeenCalledWith('offcanvas');

        OffCanvas.close();
        jest.runAllTimers();

        expect(document.activeElement).toBe(trigger);
    });

    it('moves the focus to the first focusable element when opened', () => {
        const focusHandler = new FocusHandler();
        window.focusHandler.setInitialFocus = focusHandler.setInitialFocus.bind(focusHandler);

        jest.useFakeTimers();
        OffCanvas.open('<button class="js-offcanvas-close">Close</button><a href="#">Link</a>');
        jest.runAllTimers();

        expect(document.activeElement).toBe(document.querySelector('.offcanvas .js-offcanvas-close'));
    });

    it('moves the focus to the first focusable element when the content is loaded after opening', () => {
        const focusHandler = new FocusHandler();
        window.focusHandler.setInitialFocus = focusHandler.setInitialFocus.bind(focusHandler);

        jest.useFakeTimers();
        OffCanvas.open('<div class="loader"></div>');
        jest.runAllTimers();

        const offCanvasElement = document.querySelector('.offcanvas');
        expect(document.activeElement).toBe(offCanvasElement);

        OffCanvasInstance.setContent('<button class="js-offcanvas-close">Close</button>', 350);

        expect(document.activeElement).toBe(offCanvasElement.querySelector('.js-offcanvas-close'));
    });

    it('keeps the focus untouched when the content changes while the offcanvas itself is not focused', () => {
        jest.useFakeTimers();
        OffCanvas.open('<button class="js-offcanvas-close">Close</button>');
        jest.runAllTimers();

        window.focusHandler.setInitialFocus.mockClear();
        document.querySelector('.offcanvas .js-offcanvas-close').focus();

        OffCanvasInstance.setContent('<button class="js-offcanvas-close">Close</button>', 350);

        expect(window.focusHandler.setInitialFocus).not.toHaveBeenCalled();
    });

    it('should close via click on backdrop', () => {
        jest.useFakeTimers();

        // Open the OffCanvas
        OffCanvas.open('Interesting content');
        jest.runAllTimers();

        // Ensue OffCanvas was opened
        expect(OffCanvas.exists()).toBe(true);

        const backdrop = document.querySelector('.offcanvas-backdrop');
        const clickEvent = new MouseEvent('mousedown', {
            view: window,
            bubbles: true,
            cancelable: true,
            clientX: 0,
        });

        backdrop.dispatchEvent(clickEvent);
        jest.runAllTimers();

        // Ensure OffCanvas is no longer existing in the DOM
        expect(OffCanvas.exists()).toBe(false);
        expect(document.querySelector('.offcanvas')).toBeFalsy();
    });

    it('should not close via click on backdrop when configured', () => {
        jest.useFakeTimers();

        // Open the OffCanvas
        OffCanvas.open(
            'Interesting content',
            null,
            'right',
            false // Don't allow close on backdrop
        );
        jest.runAllTimers();

        // Ensue OffCanvas was opened
        expect(OffCanvas.exists()).toBe(true);

        const backdrop = document.querySelector('.offcanvas-backdrop');
        const clickEvent = new MouseEvent('mousedown', {
            view: window,
            bubbles: true,
            cancelable: true,
            clientX: 0,
        });

        // Try to close OffCanvas via backdrop
        backdrop.dispatchEvent(clickEvent);
        jest.runAllTimers();

        // Ensure OffCanvas is still in the DOM
        expect(OffCanvas.exists()).toBe(true);
        expect(document.querySelector('.offcanvas')).toBeTruthy();
    });

    it('should be able to set additional CSS classes', () => {
        jest.useFakeTimers();

        OffCanvas.open(
            'Interesting content',
            () => {},
            'right',
            true,
            100,
            true,
            'custom-class'
        );
        jest.runAllTimers();

        const offCanvasElement = document.querySelector('.offcanvas');

        // Only initially configured class should be given
        expect(offCanvasElement.classList.contains('fancy-class')).toBe(false);
        expect(offCanvasElement.classList.contains('custom-class')).toBe(true);

        // Set additional class
        OffCanvas.setAdditionalClassName('fancy-class');

        // Ensure additional class was set on OffCanvas element
        expect(offCanvasElement.classList.contains('fancy-class')).toBe(true);
    });

    it('should be able to update the content for already existing OffCanvas', () => {
        jest.useFakeTimers();

        OffCanvas.open(
            'Interesting content',
            () => {},
            'right',
            true,
            100,
            true,
            'custom-class'
        );
        jest.runAllTimers();

        const offCanvasElement = document.querySelector('.offcanvas');

        // Should have initial content in the beginning
        expect(offCanvasElement.innerHTML).toBe('Interesting content');

        // Set other content
        OffCanvas.setContent('Even more interesting content');

        // Ensure other content was set
        expect(offCanvasElement.innerHTML).toBe('Even more interesting content');
    });

    it('should close when clicking on close-trigger element', () => {
        jest.useFakeTimers();

        // Set content containing a close trigger button with class "js-offcanvas-close"
        OffCanvas.open(
            '<button class="js-offcanvas-close">Close</button><div class="offcanvas-body">Lorem ipsum</div>',
        );

        jest.runAllTimers();

        const closeBtn = document.querySelector('.js-offcanvas-close');

        // Click on the close button
        closeBtn.dispatchEvent(new Event('click', { bubbles: true }));

        jest.runAllTimers();

        // OffCanvas should not exist after closing it via the close button
        expect(OffCanvas.exists()).toBe(false);
    });

    /**
     * Closing the OffCanvas with its close button left its history entry, so the back button did nothing.
     * @regression
     * @see https://github.com/shopware/shopware/issues/8017
     */
    it('removes its history entry when closed with the close button', () => {
        jest.useFakeTimers();
        const backSpy = jest.spyOn(window.history, 'back').mockImplementation(() => {});

        OffCanvas.open('<button class="js-offcanvas-close">Close</button>');
        jest.runAllTimers();
        expect(window.history.state).toBe('offcanvas-open');

        document.querySelector('.js-offcanvas-close').dispatchEvent(new Event('click', { bubbles: true }));
        jest.runAllTimers();

        expect(OffCanvas.exists()).toBe(false);
        expect(backSpy).toHaveBeenCalledTimes(1);

        backSpy.mockRestore();
        window.history.replaceState(null, '');
    });

    it('removes its history entry only once when the content was set several times', () => {
        jest.useFakeTimers();
        const backSpy = jest.spyOn(window.history, 'back').mockImplementation(() => {});

        OffCanvas.open('Loading');
        OffCanvas.setContent('<button class="js-offcanvas-close">Close</button>');
        jest.runAllTimers();

        document.querySelector('.js-offcanvas-close').dispatchEvent(new Event('click', { bubbles: true }));
        jest.runAllTimers();

        expect(OffCanvas.exists()).toBe(false);
        expect(backSpy).toHaveBeenCalledTimes(1);

        backSpy.mockRestore();
        window.history.replaceState(null, '');
    });

    /**
     * Opening the cookie preferences from the consent OffCanvas closed the new OffCanvas right away,
     * because the history back of the closed one ran after the new one had opened.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23750#discussion_r4826241309
     */
    it('keeps the next OffCanvas open when it opens right after another one closed', () => {
        jest.useFakeTimers();
        const backSpy = jest.spyOn(window.history, 'back').mockImplementation(() => {});
        const pushStateSpy = jest.spyOn(window.history, 'pushState');

        OffCanvas.open('First');
        jest.runAllTimers();

        OffCanvas.close();
        OffCanvas.open('Second');
        jest.advanceTimersByTime(1);

        expect(OffCanvas.exists()).toBe(true);
        expect(document.querySelector('.offcanvas').textContent).toBe('Second');
        expect(backSpy).not.toHaveBeenCalled();
        expect(pushStateSpy).toHaveBeenCalledTimes(1);
        expect(window.history.state).toBe('offcanvas-open');

        backSpy.mockRestore();
        pushStateSpy.mockRestore();
        window.history.replaceState(null, '');
    });

    it('does not go back again when closed with the browser back button', () => {
        jest.useFakeTimers();
        const backSpy = jest.spyOn(window.history, 'back').mockImplementation(() => {});

        OffCanvas.open('Interesting content');
        jest.runAllTimers();

        window.history.replaceState(null, '');
        window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
        jest.runAllTimers();

        expect(OffCanvas.exists()).toBe(false);
        expect(backSpy).not.toHaveBeenCalled();

        backSpy.mockRestore();
    });

    it('should be able to pass initial CSS classes as an array', () => {
        jest.useFakeTimers();

        OffCanvas.open(
            'Interesting content',
            () => {},
            'right',
            true,
            350,
            true,
            ['super-sticky', 'extra-wide'] // Pass CSS as array
        );
        jest.runAllTimers();

        const offCanvasElement = document.querySelector('.offcanvas');

        // Should have CSS classes from array on OffCanvas element
        expect(offCanvasElement.classList.contains('super-sticky')).toBe(true);
        expect(offCanvasElement.classList.contains('extra-wide')).toBe(true);
    });

    it('should throw an error when no string or array is passed for CSS classes', () => {
        expect(() => {
            OffCanvas.open(
                'Interesting content',
                () => {},
                'right',
                true,
                100,
                true,
                { foo: 'Not allowed' } // Cause some trouble
            )
        }).toThrow('The type "object" is not supported. Please pass an array or a string.');
    });

    it('should add aria-labelledby attribute to the OffCanvas', () => {
        jest.useFakeTimers();

        OffCanvas.open(
            '<div class="offcanvas-body">Lorem ipsum<div data-id="off-canvas-headline">Nice headline</div></div>',
            () => {},
            'right',
            true,
            100,
            true,
            'custom-class',
        );
        jest.runAllTimers();

        const offCanvasElement = document.querySelector('.offcanvas');

        // Should have aria-labelledby attribute on OffCanvas element
        expect(offCanvasElement.getAttribute('aria-labelledby')).toBe('off-canvas-headline');
    });

    const offCanvasPositions = [
        {  passedPosition: 'start', expectedPositionClass: 'offcanvas-start' },
        {  passedPosition: 'end', expectedPositionClass: 'offcanvas-end' },
        {  passedPosition: 'top', expectedPositionClass: 'offcanvas-top' },
        {  passedPosition: 'bottom', expectedPositionClass: 'offcanvas-bottom' },

        // Ensure backwards compatible positions "left" and "right"
        {  passedPosition: 'left', expectedPositionClass: 'offcanvas-start' },
        {  passedPosition: 'right', expectedPositionClass: 'offcanvas-end' },
    ];

    offCanvasPositions.forEach((position) => {
        it(`should open with position "${position.passedPosition}"`, () => {
            jest.useFakeTimers();

            OffCanvas.open(
                'Interesting content',
                () => {},
                position.passedPosition,
            );
            jest.runAllTimers();

            // Should have the correct position class
            expect(document.querySelector('.offcanvas').classList.contains(position.expectedPositionClass)).toBe(true);
        });
    });

    it('removes only offcanvas from the DOM created by OffCanvasSingleton and ignores other Bootstrap offcanvas', () => {
        // Add a hard-coded Bootstrap offcanvas to the HTML which must not be removed by OffCanvasSingleton
        document.body.innerHTML = `
            <button class="btn btn-primary" type="button" data-bs-toggle="offcanvas" data-bs-target="#offcanvasExample" aria-controls="offcanvasExample">
                Open Bootstrap offcanvas
            </button>

            <div class="offcanvas offcanvas-start" tabindex="-1" id="offcanvasExample" aria-labelledby="offcanvasExampleLabel">
                <div class="offcanvas-header">
                    <h5 class="offcanvas-title" id="offcanvasExampleLabel">Offcanvas</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
                </div>
                <div class="offcanvas-body">
                    Bootstrap offcanvas
                </div>
            </div>
        `;

        jest.useFakeTimers();

        // Open the shopware OffCanvas via OffCanvasSingleton
        OffCanvas.open('Interesting content');
        jest.runAllTimers();

        // Ensue shopware OffCanvas was opened
        expect(OffCanvas.exists()).toBe(true);
        expect(document.querySelector('.js-offcanvas-singleton').classList.contains('show')).toBe(true);

        // Ensure hard-coded Bootstrap offcanvas is also present in the DOM. It must not be removed by "_removeExistingOffCanvas".
        expect(document.getElementById('offcanvasExample')).toBeTruthy();

        // Close the shopware OffCanvas
        OffCanvas.close();
        jest.runAllTimers();

        // Ensure shopware OffCanvas is no longer existing in the DOM
        expect(document.querySelector('.js-offcanvas-singleton')).toBeFalsy();
        expect(OffCanvas.exists()).toBe(false);

        // Ensure the hard-coded Bootstrap offcanvas is still in the DOM
        expect(document.getElementById('offcanvasExample')).toBeTruthy();
    });

    it('should properly dispose Bootstrap instances when removing existing offcanvas', () => {
        jest.useFakeTimers();

        // Open first offcanvas
        OffCanvas.open('First offcanvas');
        jest.runAllTimers();

        const firstOffcanvas = document.querySelector('.js-offcanvas-singleton');
        expect(firstOffcanvas).toBeTruthy();

        // Mock bootstrap.Offcanvas.getInstance and dispose
        const mockDispose = jest.fn();
        const mockInstance = { dispose: mockDispose };
        const getInstanceSpy = jest.spyOn(bootstrap.Offcanvas, 'getInstance').mockReturnValue(mockInstance);

        // Remove existing offcanvas directly
        OffCanvasInstance._removeExistingOffCanvas();

        // Verify dispose was called on the first offcanvas instance
        expect(getInstanceSpy).toHaveBeenCalledWith(firstOffcanvas);
        expect(mockDispose).toHaveBeenCalled();

        // Verify no offcanvas remains
        expect(document.querySelectorAll('.js-offcanvas-singleton').length).toBe(0);

        // Cleanup
        getInstanceSpy.mockRestore();
    });
});
