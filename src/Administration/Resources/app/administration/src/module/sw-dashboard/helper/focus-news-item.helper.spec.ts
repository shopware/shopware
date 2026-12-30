/**
 * @sw-package after-sales
 */
import focusNewsItem from './focus-news-item.helper';

describe('src/module/sw-dashboard/helper/focus-news-item.helper', () => {
    let container: HTMLElement;

    beforeEach(() => {
        container = document.createElement('div');
        container.tabIndex = -1;
        container.innerHTML = '<div data-news-id="n1"><a href="#"></a></div><div data-news-id="n.2"><a href="#"></a></div>';
        document.body.append(container);
    });

    afterEach(() => container.remove());

    /** @characterization */
    it('focuses the link of the item', () => {
        focusNewsItem(container, 'n.2', container);

        expect(document.activeElement).toBe(container.querySelectorAll('a')[1]);
    });

    /** @characterization */
    it('focuses the fallback when the item is not shown', () => {
        focusNewsItem(container, 'n3', container);

        expect(document.activeElement).toBe(container);
    });
});
