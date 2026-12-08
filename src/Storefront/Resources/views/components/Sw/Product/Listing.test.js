import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the component below extends as a bare global while its own module is evaluated.
import { Shopware } from 'shopware';
import ProductListing from './Listing';

const freshListing = '<div data-element-id="listing" class="sw-product-listing"><p class="fresh">Fresh</p></div>';

function createListing() {
    const el = document.createElement('div');
    el.dataset.elementId = 'listing';
    el.className = 'sw-product-listing';
    document.body.append(el);

    // The `ShopwareComponent` test double does not call `init()` from its constructor.
    const listing = new ProductListing(el, { contentUrl: '/content/category/test?elementId=listing', elementId: 'listing' });
    listing.init();

    return listing;
}

function listener(eventName) {
    return Shopware.on.mock.calls.find(([name]) => name === eventName)[1];
}

function requestedParams(fetchMock) {
    const [url] = fetchMock.mock.calls[0];

    return Object.fromEntries(url.searchParams);
}

function interceptPreLoad(interceptor) {
    Shopware.emitInterception.mockImplementation((eventName, payload) => (
        eventName === 'Listing:PreLoad' ? interceptor(payload) : payload
    ));
}

describe('Sw:Product:Listing', () => {
    let fetchMock;
    let pushState;

    beforeEach(() => {
        vi.clearAllMocks();
        window.location.search = '?order=name-asc';
        pushState = vi.spyOn(window.history, 'pushState');
        fetchMock = vi.fn().mockResolvedValue({ text: async () => freshListing });
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        document.body.replaceChildren();
        window.location.search = '';
        Shopware.emitInterception.mockImplementation((_eventName, payload) => payload);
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

    it('reloads for the filters of the page, which carry no element id', async () => {
        createListing();

        listener('Filter:Change')({ paramName: 'manufacturer', value: 'acme' });

        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        expect(requestedParams(fetchMock)).toEqual({ elementId: 'listing', order: 'name-asc', manufacturer: 'acme', p: '1' });
    });

    it('sends the parameters an interceptor adds, without writing them to the browser history', async () => {
        createListing();
        interceptPreLoad((data) => {
            data.params.campaign = 'winter';

            return data;
        });

        listener('Pagination:Change')({ elementId: 'listing', page: 2 });

        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        expect(Shopware.emitCancelableInterception).toHaveBeenCalledWith('Listing:PreLoad', expect.objectContaining({ elementId: 'listing' }));
        expect(requestedParams(fetchMock)).toEqual({ elementId: 'listing', order: 'name-asc', p: '2', campaign: 'winter' });
        expect(pushState.mock.calls[0][2]).not.toContain('campaign');
    });

    it('leaves the loading to an interceptor that cancels it', async () => {
        const error = vi.spyOn(console, 'error');
        const listing = createListing();
        interceptPreLoad((data) => ({ ...data, cancel: true }));

        await listing.fetchListing();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(listing.el.classList.contains('is--loading')).toBe(false);
        expect(error).not.toHaveBeenCalled();
    });

    it('drops the loading state of an older load when an interceptor cancels the newer one', async () => {
        const listing = createListing();
        let respond;
        fetchMock.mockReturnValueOnce(new Promise((resolve) => {
            respond = resolve;
        }));

        const olderLoad = listing.fetchListing();
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());

        listing.activeParams.p = '2';
        interceptPreLoad((data) => ({ ...data, cancel: true }));
        await listing.fetchListing();

        respond({ text: async () => freshListing });
        await olderLoad;

        expect(listing.el.isConnected).toBe(true);
        expect(listing.el.classList.contains('is--loading')).toBe(false);
    });

    it('waits for the tasks of the interceptors before loading', async () => {
        const listing = createListing();
        let finishTask;
        interceptPreLoad((data) => {
            data.tasks.push(new Promise((resolve) => {
                finishTask = resolve;
            }));

            return data;
        });

        const loading = listing.fetchListing();
        await Promise.resolve();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(listing.el.classList.contains('is--loading')).toBe(true);

        finishTask();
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
        interceptPreLoad((data) => {
            data.tasks.push(Promise.reject(new Error('campaign unavailable')));

            return data;
        });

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
