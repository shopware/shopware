import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the component below extends as a bare global while its own module is evaluated.
import { Shopware } from 'shopware';
import {
    addInterceptionTask,
    cancelInterception,
    deferred,
    intercept,
    listener,
    mount,
    resetInterceptions,
    spyOnPushState,
} from 'shopware-test-utils';
import ProductListing from './Listing';

const freshListing = '<div data-element-id="listing" class="sw-product-listing"><p class="fresh">Fresh</p></div>';

function createListing() {
    const el = document.createElement('div');
    el.dataset.elementId = 'listing';
    el.className = 'sw-product-listing';
    document.body.append(el);

    return mount(ProductListing, el, { contentUrl: '/content/category/test?elementId=listing', elementId: 'listing' });
}

function requestedParams(fetchMock) {
    const [url] = fetchMock.mock.calls[0];

    return Object.fromEntries(url.searchParams);
}

describe('Sw:Product:Listing', () => {
    let fetchMock;
    let pushState;

    beforeEach(() => {
        vi.clearAllMocks();
        window.location.search = '?order=name-asc';
        pushState = spyOnPushState();
        fetchMock = vi.fn().mockResolvedValue({ text: async () => freshListing });
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        document.body.replaceChildren();
        window.location.search = '';
        resetInterceptions();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it.each([
        ['Pagination:Change', { page: 2 }, { p: '2' }],
        ['FilterSorting:Change', { sorting: 'price-desc' }, { order: 'price-desc' }],
        ['LayoutSwitch:Change', { paramName: 'listingLayout', layout: 'horizontal' }, { listingLayout: 'horizontal' }],
    ])('reloads for its own %s only', async (eventName, payload, expectedParams) => {
        createListing();

        listener(eventName)({ elementId: 'other-listing', ...payload });

        expect(fetchMock).not.toHaveBeenCalled();
        expect(pushState).not.toHaveBeenCalled();

        listener(eventName)({ elementId: 'listing', ...payload });

        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        expect(requestedParams(fetchMock)).toEqual({ elementId: 'listing', order: 'name-asc', ...expectedParams });
    });

    it('keeps the hash of the page when it writes the listing state to the URL', async () => {
        window.location.hash = '#products';
        createListing();

        listener('Pagination:Change')({ elementId: 'listing', page: 2 });

        await vi.waitFor(() => expect(pushState).toHaveBeenCalledOnce());
        expect(pushState.mock.calls[0][2]).toBe(`${window.location.pathname}?order=name-asc&p=2#products`);

        window.location.hash = '';
    });

    it('reloads for the filters of the page, which carry no element id', async () => {
        createListing();

        listener('Filter:Change')({ paramName: 'manufacturer', value: 'acme' });

        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        expect(requestedParams(fetchMock)).toEqual({ elementId: 'listing', order: 'name-asc', manufacturer: 'acme', p: '1' });
    });

    it('sends the parameters an interceptor adds, without writing them to the browser history', async () => {
        createListing();
        intercept('Listing:PreLoad', (data) => {
            data.params.campaign = 'winter';

            return data;
        });

        listener('Pagination:Change')({ elementId: 'listing', page: 2 });

        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        expect(Shopware.awaitCancelableInterception).toHaveBeenCalledWith('Listing:PreLoad', expect.objectContaining({ elementId: 'listing' }));
        expect(requestedParams(fetchMock)).toEqual({ elementId: 'listing', order: 'name-asc', p: '2', campaign: 'winter' });
        expect(pushState.mock.calls[0][2]).not.toContain('campaign');
    });

    it('leaves the loading to an interceptor that cancels it', async () => {
        const error = vi.spyOn(console, 'error');
        const listing = createListing();
        cancelInterception('Listing:PreLoad');

        await listing.fetchListing();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(listing.el.classList.contains('is--loading')).toBe(false);
        expect(error).not.toHaveBeenCalled();
    });

    it('drops the loading state of an older load when an interceptor cancels the newer one', async () => {
        const listing = createListing();
        const response = deferred();
        fetchMock.mockReturnValueOnce(response.promise);

        const olderLoad = listing.fetchListing();
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());

        listing.activeParams.p = '2';
        cancelInterception('Listing:PreLoad');
        await listing.fetchListing();

        response.resolve({ text: async () => freshListing });
        await olderLoad;

        expect(listing.el.isConnected).toBe(true);
        expect(listing.el.classList.contains('is--loading')).toBe(false);
    });

    it('waits for the tasks of the interceptors before loading', async () => {
        const listing = createListing();
        const task = deferred();
        addInterceptionTask('Listing:PreLoad', () => task.promise);

        const loading = listing.fetchListing();
        await Promise.resolve();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(listing.el.classList.contains('is--loading')).toBe(true);

        task.resolve();
        await loading;

        expect(fetchMock).toHaveBeenCalledOnce();
    });

    it('reports the loaded listing with its new element', async () => {
        const listing = createListing();

        await listing.fetchListing();

        const fresh = document.querySelector('[data-element-id="listing"]');
        expect(fresh.querySelector('.fresh')).not.toBeNull();
        expect(Shopware.emit).toHaveBeenCalledWith('Listing:Loaded', {
            elementId: 'listing',
            el: fresh,
            params: { order: 'name-asc' },
        });
    });

    it('drops its loading state without loading when a task of the interceptors fails', async () => {
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});
        const listing = createListing();
        addInterceptionTask('Listing:PreLoad', () => Promise.reject(new Error('campaign unavailable')));

        await listing.fetchListing();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(error).toHaveBeenCalled();
        expect(listing.el.classList.contains('is--loading')).toBe(false);
        expect(Shopware.emit).not.toHaveBeenCalledWith('Listing:Loaded', expect.anything());
    });

    it('keeps its content and drops its loading state when the response holds no listing', async () => {
        fetchMock.mockResolvedValueOnce({ text: async () => '<div data-element-id="other"></div>' });
        const listing = createListing();

        await listing.fetchListing();

        expect(listing.el.isConnected).toBe(true);
        expect(listing.el.classList.contains('is--loading')).toBe(false);
        expect(Shopware.emit).not.toHaveBeenCalledWith('Listing:Loaded', expect.anything());
    });

    it('drops its loading state when the request fails', async () => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        fetchMock.mockRejectedValueOnce(new Error('offline'));
        const listing = createListing();

        await listing.fetchListing();

        expect(listing.el.isConnected).toBe(true);
        expect(listing.el.classList.contains('is--loading')).toBe(false);
        expect(Shopware.emit).not.toHaveBeenCalledWith('Listing:Loaded', expect.anything());
    });

    it('stops listening when destroyed', () => {
        const listing = createListing();
        const onPageChange = listener('Pagination:Change');

        listing.destroy();

        expect(Shopware.off).toHaveBeenCalledWith('Pagination:Change', onPageChange);
    });
});
