import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the components below extend as a bare global while their own module is evaluated.
import { Shopware } from 'shopware';
import { listener, mount, spyOnPushState } from 'shopware-test-utils';
import ProductReviews from './Reviews';
import ProductReviewFilters from './ReviewFilters';
import ProductReviewForm from './ReviewForm';

/** The children of the reviews element, as the template renders them. */
function reviewsMarkup(message = '', content = '') {
    return `
        <p class="sw-product-reviews__status" role="status" data-message="${message}"></p>
        <div class="sw-product-reviews__confirmation d-none" role="status" tabindex="-1" hidden></div>
        <div class="sw-product-reviews__error d-none" role="alert" hidden></div>
        <div class="sw-product-reviews__content">${content}</div>
    `;
}

function reviewsResponse(message, content) {
    return { ok: true, text: async () => `<section data-element-id="reviews">${reviewsMarkup(message, content)}</section>` };
}

function createReviews() {
    const el = document.createElement('section');
    el.dataset.elementId = 'reviews';
    el.innerHTML = reviewsMarkup();
    document.body.append(el);

    return mount(ProductReviews, el, {
        contentUrl: '/content/product/p1?elementId=reviews',
        productId: 'p1',
        elementId: 'reviews',
    });
}

function createReviewFilters() {
    const el = document.createElement('div');
    el.innerHTML = `
        <div class="sw-filter">
            <input type="checkbox" class="js-reviews-points" value="5">
            <input type="checkbox" class="js-reviews-points" value="2">
            <input type="checkbox" class="js-reviews-language-toggle" value="filter-language">
        </div>
        <select class="js-reviews-sort"><option value="createdAt" selected></option><option value="points"></option></select>
    `;
    document.body.append(el);

    return { component: mount(ProductReviewFilters, el, { productId: 'p1' }), el };
}

function createReviewForm() {
    const el = document.createElement('section');
    el.innerHTML = `
        <div class="sw-product-review-form__modal">
            <button class="sw-modal__close" data-bs-dismiss="modal"></button>
            <form class="sw-product-review-form__form"><input name="id"></form>
            <button class="sw-product-review-form__cancel" data-bs-dismiss="modal">Cancel</button>
        </div>
    `;
    document.body.append(el);

    return { component: mount(ProductReviewForm, el, { productId: 'p1' }), el, form: el.querySelector('form') };
}

describe('Sw:Product:Reviews', () => {
    let fetchReviews;

    beforeEach(() => {
        vi.clearAllMocks();
        spyOnPushState();
        fetchReviews = vi.fn().mockResolvedValue(reviewsResponse());
        vi.stubGlobal('fetch', fetchReviews);
        Element.prototype.scrollIntoView = vi.fn();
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

    it('keeps the hash of the page when it writes the page number to the URL', async () => {
        window.location.hash = '#reviews';
        const component = createReviews();

        listener('Pagination:Change')({ elementId: 'reviews', page: 2 });

        await vi.waitFor(() => expect(window.history.pushState).toHaveBeenCalledOnce());
        expect(window.history.pushState.mock.calls[0][2]).toBe(`${window.location.pathname}?p=2#reviews`);

        component.destroy();
        window.location.hash = '';
    });

    it('drops the star ratings again when the review filters no longer report them', async () => {
        const component = createReviews();

        listener('ReviewFilters:Change')({ productId: 'p1', params: { sort: 'createdAt', points: '5|2' } });

        await vi.waitFor(() => expect(fetchReviews).toHaveBeenCalledOnce());
        expect(fetchReviews.mock.calls[0][0].searchParams.get('points')).toBe('5|2');

        listener('ReviewFilters:Change')({ productId: 'p1', params: { sort: 'createdAt' } });

        await vi.waitFor(() => expect(fetchReviews).toHaveBeenCalledTimes(2));
        expect(fetchReviews.mock.calls[1][0].searchParams.has('points')).toBe(false);

        component.destroy();
    });

    it('reports the star ratings with the other review filters and counts the active ones in the badge', () => {
        const { component, el } = createReviewFilters();
        const badge = vi.fn();
        el.querySelector('.sw-filter').addEventListener('Filter:UpdateBadge', (event) => badge(event.detail.content));

        el.querySelectorAll('.js-reviews-points').forEach((points) => { points.checked = true; });
        el.querySelector('.js-reviews-language-toggle').checked = true;
        el.querySelector('.js-reviews-points').dispatchEvent(new Event('change'));

        expect(Shopware.emit).toHaveBeenCalledWith('ReviewFilters:Change', {
            productId: 'p1',
            params: { sort: 'createdAt', language: 'filter-language', points: '5|2' },
        });
        expect(badge).toHaveBeenLastCalledWith('3');

        listener('ReviewForm:Submitted')({ productId: 'p1' });

        expect(el.querySelectorAll(':checked:not(option)')).toHaveLength(0);
        expect(badge).toHaveBeenLastCalledWith('');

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

    it('marks itself as loading while reloading, leaves the reviews in place and clears the state when the reload fails', async () => {
        const component = createReviews();
        const content = component.el.querySelector('.sw-product-reviews__content');
        content.innerHTML = `
            <article class="sw-product-review-item is--own"><h3>First</h3></article>
            <article class="sw-product-review-item"><h3>Second</h3></article>
        `;
        const markup = content.innerHTML;
        let failRequest;
        fetchReviews.mockReturnValue(new Promise((resolve, reject) => { failRequest = reject; }));
        vi.spyOn(console, 'error').mockImplementation(() => {});

        listener('ReviewForm:Submitted')({ productId: 'p1' });
        await vi.waitFor(() => expect(fetchReviews).toHaveBeenCalledOnce());

        // The styles show the placeholders of the templates. The reviews stay untouched.
        expect(component.el.classList.contains('is--loading')).toBe(true);
        expect(component.el.getAttribute('aria-busy')).toBe('true');
        expect(content.innerHTML).toBe(markup);

        failRequest(new Error('offline'));

        await vi.waitFor(() => expect(component.el.hasAttribute('aria-busy')).toBe(false));
        expect(component.el.classList.contains('is--loading')).toBe(false);
        expect(content.innerHTML).toBe(markup);

        component.destroy();
    });

    it('shows an error when the reload fails and hides it on the next successful reload', async () => {
        const component = createReviews();
        const error = component.el.querySelector('.sw-product-reviews__error');
        const isShown = () => !error.hidden && !error.classList.contains('d-none');
        vi.spyOn(console, 'error').mockImplementation(() => {});

        fetchReviews.mockRejectedValueOnce(new Error('offline'));
        listener('ReviewFilters:Change')({ productId: 'p1', params: { sort: 'points' } });

        await vi.waitFor(() => expect(isShown()).toBe(true));
        expect(window.history.pushState).not.toHaveBeenCalled();

        listener('ReviewFilters:Change')({ productId: 'p1', params: { sort: 'createdAt' } });

        await vi.waitFor(() => expect(window.history.pushState).toHaveBeenCalledOnce());
        expect(isShown()).toBe(false);

        component.destroy();
    });

    it('shows an error and keeps the reviews when the server answers with an error status', async () => {
        const component = createReviews();
        const error = component.el.querySelector('.sw-product-reviews__error');
        const content = component.el.querySelector('.sw-product-reviews__content');
        content.innerHTML = '<article class="sw-product-review-item"><h3>First</h3></article>';
        const markup = content.innerHTML;
        vi.spyOn(console, 'error').mockImplementation(() => {});

        // An error page without the reviews element.
        fetchReviews.mockResolvedValue({ ok: false, status: 500, text: async () => '<html></html>' });
        listener('Pagination:Change')({ elementId: 'reviews', page: 2 });

        await vi.waitFor(() => expect(error.hidden).toBe(false));
        expect(error.classList.contains('d-none')).toBe(false);
        expect(content.innerHTML).toBe(markup);
        expect(console.error).toHaveBeenCalledWith('[Sw:Product:Reviews]: Reload failed.', expect.any(Error));
        expect(window.history.pushState).not.toHaveBeenCalled();

        component.destroy();
    });

    it('clears the loading state after a successful reload', async () => {
        const component = createReviews();

        listener('ReviewForm:Submitted')({ productId: 'p1' });

        await vi.waitFor(() => expect(window.history.pushState).toHaveBeenCalledOnce());
        expect(component.el.classList.contains('is--loading')).toBe(false);
        expect(component.el.hasAttribute('aria-busy')).toBe(false);

        component.destroy();
    });

    it('announces the result of a filter change in a status region that the reload keeps', async () => {
        const component = createReviews();
        const status = component.el.querySelector('.sw-product-reviews__status');
        fetchReviews.mockResolvedValue(reviewsResponse('3 of 23 reviews', '<article class="sw-product-review-item"></article>'));

        listener('ReviewFilters:Change')({ productId: 'p1', params: { points: '5' } });

        await vi.waitFor(() => expect(status.textContent).toBe('3 of 23 reviews'));
        expect(status.isConnected).toBe(true);
        expect(component.el.querySelectorAll('.sw-product-review-item')).toHaveLength(1);
        expect(document.activeElement).toBe(document.body);

        // A saved review has its own confirmation, so the reload after it clears the status and stays silent.
        fetchReviews.mockResolvedValue(reviewsResponse('24 of 24 reviews'));
        listener('ReviewForm:Submitted')({ productId: 'p1' });

        await vi.waitFor(() => expect(window.history.pushState).toHaveBeenCalledTimes(2));
        expect(status.textContent).toBe('');

        component.destroy();
    });

    it('confirms a saved review of its product until the visitor filters or changes the page', async () => {
        const component = createReviews();
        const confirmation = component.el.querySelector('.sw-product-reviews__confirmation');
        const isShown = () => !confirmation.hidden && !confirmation.classList.contains('d-none');

        listener('ReviewForm:Submitted')({ productId: 'p2' });
        expect(isShown()).toBe(false);

        listener('ReviewForm:Submitted')({ productId: 'p1' });
        expect(isShown()).toBe(true);
        expect(document.activeElement).toBe(confirmation);

        // The reload replaces the list only, so the confirmation stays.
        await vi.waitFor(() => expect(window.history.pushState).toHaveBeenCalledOnce());
        expect(isShown()).toBe(true);

        listener('ReviewFilters:Change')({ productId: 'p1', params: { sort: 'points' } });
        expect(isShown()).toBe(false);

        listener('ReviewForm:Submitted')({ productId: 'p1' });
        listener('Pagination:Change')({ elementId: 'reviews', page: 2 });
        expect(isShown()).toBe(false);

        component.destroy();
    });

    it('moves focus and viewport to the first review of a new page instead of announcing it', async () => {
        const component = createReviews();
        fetchReviews.mockResolvedValue(reviewsResponse('23 of 23 reviews', `
            <article class="sw-product-review-item"></article>
            <article class="sw-product-review-item"></article>
        `));

        listener('Pagination:Change')({ elementId: 'reviews', page: 2 });

        await vi.waitFor(() => expect(window.history.pushState).toHaveBeenCalledOnce());
        expect(document.activeElement).toBe(component.el.querySelector('.sw-product-review-item'));
        expect(component.el.scrollIntoView).toHaveBeenCalledWith({ block: 'start' });
        expect(component.el.scrollIntoView.mock.contexts[0]).toBe(component.el);
        expect(component.el.querySelector('.sw-product-reviews__status').textContent).toBe('');

        component.destroy();
    });

    it('reports a saved review together with its product', () => {
        const el = document.createElement('section');
        el.innerHTML = `
            <div class="sw-product-review-form__empty"><p>No reviews yet</p></div>
            <button class="sw-product-review-form__trigger">Write review</button>
            <div class="sw-product-review-form__modal">
                <h2 class="sw-modal__title">Write review</h2>
                <form class="sw-product-review-form__form"><input name="id"></form>
            </div>
        `;
        document.body.append(el);
        const hide = vi.fn();
        vi.stubGlobal('bootstrap', { Modal: { getInstance: () => ({ hide }) } });
        const component = mount(ProductReviewForm, el, { productId: 'p1', editLabel: 'Edit review' });
        const form = el.querySelector('form');

        listener('Form:Response')({ form, payload: { id: 'review-1' } });

        // Bootstrap focuses the trigger when the modal is hidden. The review list takes the focus for its
        // confirmation, so it hears about the review only after that.
        expect(hide).toHaveBeenCalledOnce();
        expect(Shopware.emit).not.toHaveBeenCalledWith('ReviewForm:Submitted', expect.anything());
        el.querySelector('.sw-product-review-form__modal').dispatchEvent(new Event('hidden.bs.modal'));
        expect(Shopware.emit).toHaveBeenCalledWith('ReviewForm:Submitted', { productId: 'p1', form });

        // A follow-up submit edits the saved review.
        expect(el.querySelector('input[name="id"]').value).toBe('review-1');
        expect(el.querySelector('.sw-product-review-form__trigger').textContent).toBe('Edit review');
        expect(el.querySelector('.sw-modal__title').textContent).toBe('Edit review');

        // The product has its first review now, so the invitation to write one goes away.
        expect(el.querySelector('.sw-product-review-form__empty').hidden).toBe(true);

        component.destroy();
    });

    it('keeps the modal open while the review is saved', () => {
        const { component, el, form } = createReviewForm();
        const modal = el.querySelector('.sw-product-review-form__modal');
        const isHidePrevented = () => {
            const event = new Event('hide.bs.modal', { cancelable: true });
            modal.dispatchEvent(event);

            return event.defaultPrevented;
        };

        expect(isHidePrevented()).toBe(false);

        // Sw:Form marks the form as busy until the request is done.
        form.setAttribute('aria-busy', 'true');
        expect(isHidePrevented()).toBe(true);

        form.removeAttribute('aria-busy');
        expect(isHidePrevented()).toBe(false);

        component.destroy();
    });

    it.each([
        ['Form:Response', { payload: { id: 'review-1' } }],
        ['Form:Error', {}],
        ['Form:ValidationFailed', { invalidFields: [] }],
    ])('disables the buttons that close the modal while the review is saved, until %s', (eventName, payload) => {
        const { component, el, form } = createReviewForm();
        const buttons = [...el.querySelectorAll('[data-bs-dismiss="modal"]')];
        const disabled = () => buttons.map((button) => button.disabled);

        listener('Form:Submit')({ form: document.createElement('form') });
        expect(disabled()).toEqual([false, false]);

        listener('Form:Submit')({ form });
        expect(disabled()).toEqual([true, true]);

        listener(eventName)({ form, ...payload });
        expect(disabled()).toEqual([false, false]);

        component.destroy();
    });

    it('leaves the login link of a guest account without a redirect target', () => {
        const el = document.createElement('section');
        el.innerHTML = `
            <div class="sw-product-review-form__modal">
                <a class="sw-product-review-form__login-link" href="/account/login">Continue</a>
            </div>
        `;
        document.body.append(el);
        const component = mount(ProductReviewForm, el, { productId: 'p1' });

        window.location.hash = '#reviews';
        el.querySelector('.sw-product-review-form__modal').dispatchEvent(new Event('show.bs.modal'));

        // The login page logs a guest account out only when the link names no redirect.
        expect(new URL(el.querySelector('a').href).search).toBe('');

        component.destroy();
        window.history.replaceState(null, '', window.location.pathname);
    });

    it('hands the current hash to the login, so a guest returns to the place they left', () => {
        const el = document.createElement('section');
        el.innerHTML = `
            <div class="sw-product-review-form__modal">
                <a class="sw-product-review-form__login-link"
                   href="/account/login?redirectTo=frontend.detail.page&redirectParameters%5BproductId%5D=p1">Continue</a>
            </div>
        `;
        document.body.append(el);
        const component = mount(ProductReviewForm, el, { productId: 'p1' });
        const modal = el.querySelector('.sw-product-review-form__modal');
        const params = () => new URL(el.querySelector('a').href).searchParams;

        // Without a hash the link stays as rendered.
        modal.dispatchEvent(new Event('show.bs.modal'));
        expect(params().has('redirectParameters[_fragment]')).toBe(false);

        window.location.hash = '#reviews';
        modal.dispatchEvent(new Event('show.bs.modal'));

        expect(params().get('redirectParameters[_fragment]')).toBe('reviews');
        expect(params().get('redirectParameters[productId]')).toBe('p1');
        expect(params().get('redirectTo')).toBe('frontend.detail.page');

        component.destroy();
        window.history.replaceState(null, '', window.location.pathname);
    });

    it('reports a saved review right away when no modal is open', () => {
        const el = document.createElement('section');
        el.innerHTML = '<form class="sw-product-review-form__form"><input name="id"></form>';
        document.body.append(el);
        const component = mount(ProductReviewForm, el, { productId: 'p1' });
        const form = el.querySelector('form');

        listener('Form:Response')({ form, payload: { id: 'review-1' } });

        expect(Shopware.emit).toHaveBeenCalledWith('ReviewForm:Submitted', { productId: 'p1', form });

        component.destroy();
    });
});
