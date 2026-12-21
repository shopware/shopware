/**
 * @sw-package inventory
 */

import DisplayedVariantUrlPlugin from 'src/plugin/product-detail/displayed-variant-url.plugin';

describe('DisplayedVariantUrlPlugin tests', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/Main-Product/SW10000?referrerCategoryId=abc#reviews');
    });

    test('shows the URL of the displayed variant and keeps the query and hash', () => {
        new DisplayedVariantUrlPlugin(document.createElement('div'), {
            url: 'http://localhost/Main-Product/SW10000.1',
        });

        expect(window.location.pathname).toBe('/Main-Product/SW10000.1');
        expect(window.location.search).toBe('?referrerCategoryId=abc');
        expect(window.location.hash).toBe('#reviews');
    });

    test('keeps the URL when the variant URL has its own query', () => {
        new DisplayedVariantUrlPlugin(document.createElement('div'), {
            url: 'http://localhost/Main-Product?color=red',
        });

        expect(window.location.pathname).toBe('/Main-Product/SW10000');
        expect(window.location.search).toBe('?referrerCategoryId=abc');
    });

    test('keeps the URL when the variant URL is on another origin', () => {
        new DisplayedVariantUrlPlugin(document.createElement('div'), {
            url: 'https://other-shop.test/Main-Product/SW10000.1',
        });

        expect(window.location.pathname).toBe('/Main-Product/SW10000');
    });
});
