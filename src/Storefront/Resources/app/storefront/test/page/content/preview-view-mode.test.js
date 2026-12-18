import { readFileSync } from 'fs';
import { resolve } from 'path';
import { TextDecoder, TextEncoder } from 'util';

/** @sw-package discovery */

const template = readFileSync(
    resolve(__dirname, '../../../../../views/storefront/page/content/preview.html.twig'),
    'utf8',
);
const script = new DOMParser().parseFromString(template, 'text/html').querySelector('script').textContent;

// The preview reads its mode from its own URL, which only a separate JSDOM window can set.
Object.assign(global, { TextEncoder, TextDecoder });
const { JSDOM } = require('jsdom');

describe('content layout preview bridge modes', () => {
    let dom;
    let parentMessages;

    function openPreview(query) {
        dom = new JSDOM(`<!DOCTYPE html><html><head></head><body>
            <div data-element-id="slider">
                <button class="slider-next" type="button">Next</button>
                <a class="product-link" href="/beach-sandal">Beach Sandal</a>
                <a class="external-link" href="https://example.com/">Partner</a>
                <a class="anchor-link" href="#reviews">Reviews</a>
                <form class="variant-switch" data-variant-switch="true"><input class="variant-option" type="radio"></form>
                <form class="newsletter"><input class="newsletter-option" type="checkbox"></form>
            </div>
        </body></html>`, {
            url: `https://shop.example/content-system/preview/token-1${query}`,
            runScripts: 'outside-only',
        });

        parentMessages = [];
        Object.defineProperty(dom.window, 'parent', {
            value: { postMessage: (message) => parentMessages.push(message) },
            configurable: true,
        });
        dom.window.eval(script);

        return dom.window.document;
    }

    function click(document, selector, type = 'click', modifiers = {}) {
        const event = new dom.window.MouseEvent(type, {
            bubbles: true,
            cancelable: true,
            button: type === 'auxclick' ? 1 : 0,
            ...modifiers,
        });
        document.querySelector(selector).dispatchEvent(event);

        return event;
    }

    afterEach(() => {
        dom?.window.close();
    });

    it('lets interactive elements work in view mode and does not select elements @spec:ES-PREVIEW-TAB-013', () => {
        const document = openPreview('?mode=view');
        const sliderHandler = jest.fn();
        document.querySelector('.slider-next').addEventListener('click', sliderHandler);

        const event = click(document, '.slider-next');

        expect(sliderHandler).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(false);
        expect(parentMessages).toEqual([]);
        expect(document.head.querySelector('style')).toBeNull();
    });

    it('keeps the previewed page when a link leads to another page in view mode @spec:ES-PREVIEW-TAB-020', () => {
        const document = openPreview('?mode=view');

        expect(click(document, '.product-link').defaultPrevented).toBe(true);
        expect(click(document, '.external-link').defaultPrevented).toBe(true);
    });

    it('opens no other browser tab for a middle-click or a click with Ctrl, Cmd or Shift in view mode @spec:ES-PREVIEW-TAB-020', () => {
        const document = openPreview('?mode=view');

        ['.product-link', '.external-link', '.anchor-link'].forEach((selector) => {
            expect(click(document, selector, 'auxclick').defaultPrevented).toBe(true);
            expect(click(document, selector, 'click', { ctrlKey: true }).defaultPrevented).toBe(true);
            expect(click(document, selector, 'click', { metaKey: true }).defaultPrevented).toBe(true);
            expect(click(document, selector, 'click', { shiftKey: true }).defaultPrevented).toBe(true);
        });
    });

    it('keeps the previewed page when the shopper selects a variant in view mode @spec:ES-PREVIEW-TAB-020', () => {
        const document = openPreview('?mode=view');
        const variantSwitch = jest.fn();
        const otherForm = jest.fn();
        document.querySelector('.variant-switch').addEventListener('change', variantSwitch);
        document.querySelector('.newsletter').addEventListener('change', otherForm);

        document.querySelector('.variant-option').dispatchEvent(new dom.window.Event('change', { bubbles: true }));
        document.querySelector('.newsletter-option').dispatchEvent(new dom.window.Event('change', { bubbles: true }));

        expect(variantSwitch).not.toHaveBeenCalled();
        expect(otherForm).toHaveBeenCalledTimes(1);
    });

    it('follows links within the previewed page in view mode', () => {
        const document = openPreview('?mode=view');

        expect(click(document, '.anchor-link').defaultPrevented).toBe(false);
    });

    it('selects elements and suppresses their clicks without view mode', () => {
        const document = openPreview('');
        const sliderHandler = jest.fn();
        document.querySelector('.slider-next').addEventListener('click', sliderHandler);

        const event = click(document, '.slider-next');

        expect(sliderHandler).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(true);
        expect(parentMessages).toEqual([
            { source: 'sw-experience-studio-preview', type: 'select-element', elementId: 'slider' },
        ]);
    });
});
