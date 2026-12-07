import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the components below extend as a bare global while their own module is evaluated.
import { Shopware } from 'shopware';
import ProductReviews from './Reviews';
import ProductReviewFilters from './ReviewFilters';
import ProductReviewForm from './ReviewForm';

function listener(eventName) {
    return Shopware.on.mock.calls.find(([name]) => name === eventName)[1];
}

function createReviews() {
    const el = document.createElement('section');
    el.dataset.elementId = 'reviews';
    document.body.append(el);

    // The `ShopwareComponent` test double does not call `init()` from its constructor.
    const component = new ProductReviews(el, {
        contentUrl: '/content/product/p1?elementId=reviews',
        productId: 'p1',
        elementId: 'reviews',
    });
    component.init();

    return component;
}

function createReviewFilters() {
    const el = document.createElement('div');
    el.innerHTML = `
        <input type="checkbox" class="js-reviews-language-toggle" value="filter-language">
        <select class="js-reviews-sort"><option value="createdAt" selected></option><option value="points"></option></select>
    `;
    document.body.append(el);

    const component = new ProductReviewFilters(el, { productId: 'p1' });
    component.init();

    return { component, el };
}

describe('Sw:Product:Reviews', () => {
    let fetchReviews;

    beforeEach(() => {
        vi.clearAllMocks();
        vi.spyOn(window.history, 'pushState').mockImplementation(() => {});
        fetchReviews = vi.fn().mockResolvedValue({ text: async () => '<section data-element-id="reviews"></section>' });
        vi.stubGlobal('fetch', fetchReviews);
    });

    afterEach(() => {
        document.body.replaceChildren();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it.each([
        ['ReviewFilters:Change', { productId: 'p2', params: { sort: 'points' } }, { productId: 'p1', params: { sort: 'points' } }, { sort: 'points' }],
        ['Pagination:Change', { elementId: 'listing', page: 2 }, { elementId: 'reviews', page: 2 }, { p: '2' }],
        ['ReviewForm:Submitted', { productId: 'p2' }, { productId: 'p1' }, {}],
    ])('reloads for %s of its own product or pagination only', async (eventName, otherPayload, ownPayload, expectedParams) => {
        const component = createReviews();

        listener(eventName)(otherPayload);
        await Promise.resolve();

        expect(fetchReviews).not.toHaveBeenCalled();

        listener(eventName)(ownPayload);

        await vi.waitFor(() => expect(fetchReviews).toHaveBeenCalledOnce());
        const [url] = fetchReviews.mock.calls[0];
        expect(Object.fromEntries(url.searchParams)).toEqual({ elementId: 'reviews', ...expectedParams });

        component.destroy();
    });

    it('reports the review filters together with their product', () => {
        const { component, el } = createReviewFilters();
        const sort = el.querySelector('.js-reviews-sort');

        sort.value = 'points';
        sort.dispatchEvent(new Event('change'));

        expect(Shopware.emit).toHaveBeenCalledWith('ReviewFilters:Change', { productId: 'p1', params: { sort: 'points' } });

        component.destroy();
    });

    it('resets the review filters only for a review of its product', () => {
        const { component, el } = createReviewFilters();
        const sort = el.querySelector('.js-reviews-sort');
        sort.value = 'points';

        listener('ReviewForm:Submitted')({ productId: 'p2' });
        expect(sort.value).toBe('points');

        listener('ReviewForm:Submitted')({ productId: 'p1' });
        expect(sort.value).toBe('createdAt');

        component.destroy();
    });

    it('reports a saved review together with its product', () => {
        const el = document.createElement('section');
        el.innerHTML = '<form class="sw-product-review-form__form"><input name="id"></form>';
        document.body.append(el);
        const component = new ProductReviewForm(el, { productId: 'p1' });
        component.init();
        const form = el.querySelector('form');

        listener('Form:Response')({ form, payload: { id: 'review-1' } });

        expect(Shopware.emit).toHaveBeenCalledWith('ReviewForm:Submitted', { productId: 'p1', form });

        component.destroy();
    });
});
