import ListingPlugin from 'src/plugin/listing/listing.plugin';
import ListingPaginationPlugin from 'src/plugin/listing/listing-pagination.plugin';
import FilterMultiSelectPlugin from 'src/plugin/listing/filter-multi-select.plugin';
import FilterPropertySelectPlugin from 'src/plugin/listing/filter-property-select.plugin';
import FilterRangePlugin from 'src/plugin/listing/filter-range.plugin';
import FilterBooleanPlugin from 'src/plugin/listing/filter-boolean.plugin';
import FilterRatingSelectPlugin from 'src/plugin/listing/filter-rating-select.plugin';

describe('ListingPlugin tests', () => {
    let listingPlugin = undefined;
    const spyInit = jest.fn();
    const spyInitializePlugins = jest.fn();

    beforeEach(() => {
        document.body.innerHTML = `
            <!-- Filter panel -->
            <div class="cms-element-sidebar-filter">
                <div class="filter-panel">
                    <div class="filter-panel-items-container" role="list" aria-label="Filter">
                    </div>
                    <div class="filter-panel-active-container"></div>
                    <div class="filter-panel-aria-live visually-hidden" aria-live="polite" aria-atomic="true"></div>
                </div>
            </div>

            <!-- Product results -->
            <div class="cms-element-product-listing-wrapper" data-listing="true">
                <div class="cms-element-product-listing">
                    <div class="row cms-listing-row js-listing-wrapper" data-aria-live-text="Showing 24 out of 1000 products.">
                        <div class="card product-box box-standard"></div>
                        <div class="card product-box box-standard"></div>
                        <div class="card product-box box-standard"></div>
                        <div class="card product-box box-standard"></div>
                    </div>
                </div>
            </div>
        `;

        // mock listing plugins
        listingPlugin = new ListingPlugin(document.querySelector('[data-listing="true"]'));
        listingPlugin._registry = [];

        // create spy elements
        listingPlugin.init = spyInit;
        window.PluginManager.initializePlugins = spyInitializePlugins;
    });

    afterEach(() => {
        listingPlugin = undefined;
        spyInit.mockClear();
        spyInitializePlugins.mockClear();
        window.PluginManager.initializePlugins = undefined;
        delete window.activeRoute;
        delete window.activeRouteParameters;
        if (window.router) {
            delete window.router['frontend.account.login.page'];
        }
        window.history.replaceState({}, '', '/');
    });

    test('listing plugin exists', () => {
        expect(typeof listingPlugin).toBe('object');
    });

    test('initializes without an active-filter container', () => {
        document.querySelectorAll('.filter-panel-active-container').forEach(container => container.remove());
        const listing = new ListingPlugin(document.querySelector('[data-listing="true"]'));

        expect(listing.activeFilterContainers).toHaveLength(0);
        expect(listing.activeFilterContainer).toBeNull();
        expect(() => listing._buildLabels()).not.toThrow();
    });

    describe('_getFilterSnapshot', () => {
        test.each([null, undefined])('returns an empty snapshot when a filter returns %s', (values) => {
            expect(listingPlugin._getFilterSnapshot({ getValues: () => values })).toEqual({});
        });

        test('returns an empty snapshot when a filter does not provide getValues', () => {
            expect(listingPlugin._getFilterSnapshot({})).toEqual({});
        });
    });

    describe('accessible result announcements', () => {
        let regions;

        beforeEach(() => {
            const panel = document.querySelector('.cms-element-sidebar-filter');

            document.body.append(panel.cloneNode(true), panel.cloneNode(true));
            listingPlugin = new ListingPlugin(document.querySelector('[data-listing="true"]'));
            regions = [...listingPlugin.ariaLiveContainers];
            listingPlugin.el.querySelector('.js-listing-wrapper').dataset.ariaLiveText = 'Showing 2 products.';

            expect(regions).toHaveLength(3);
        });

        test('writes to only one visually hidden live region across three panels', () => {
            const setters = regions.map(region => jest.spyOn(region, 'innerHTML', 'set'));

            listingPlugin._updateAriaLive();

            expect(regions[0].textContent).toBe('Showing 2 products.');
            expect(regions[1].textContent).toBe('');
            expect(regions[2].textContent).toBe('');
            expect(setters.reduce((count, setter) => count + setter.mock.calls.length, 0)).toBe(1);
        });

        test.each([
            ['inert attribute', element => element.setAttribute('inert', '')],
            ['inert property', element => { element.inert = true; }],
            ['aria-hidden', element => element.setAttribute('aria-hidden', 'true')],
            ['hidden attribute', element => { element.hidden = true; }],
            ['display none', element => { element.style.display = 'none'; }],
            ['visibility hidden', element => { element.style.visibility = 'hidden'; }],
            ['visibility collapse', element => { element.style.visibility = 'collapse'; }],
            ['content visibility hidden', element => { element.style.contentVisibility = 'hidden'; }],
        ])('skips regions inside ancestors with %s', (_name, hide) => {
            hide(regions[0].closest('.cms-element-sidebar-filter'));

            listingPlugin._updateAriaLive();

            expect(regions[0].textContent).toBe('');
            expect(regions[1].textContent).toBe('Showing 2 products.');
            expect(regions[2].textContent).toBe('');
        });

        test('ignores a detached legacy region and selects an exposed region', () => {
            regions[0].remove();

            listingPlugin._updateAriaLive();

            expect(regions[0].textContent).toBe('');
            expect(regions[1].textContent).toBe('Showing 2 products.');
            expect(regions[2].textContent).toBe('');
        });

        test.each([
            '<div role="dialog" aria-modal="true"></div>',
            '<dialog open></dialog>',
        ])('prefers the exposed modal region in %s', (markup) => {
            const wrapper = document.createElement('div');
            wrapper.innerHTML = markup;
            const dialog = wrapper.firstElementChild;
            document.body.append(dialog);
            dialog.append(regions[2]);

            listingPlugin._updateAriaLive();

            expect(regions[0].textContent).toBe('');
            expect(regions[1].textContent).toBe('');
            expect(regions[2].textContent).toBe('Showing 2 products.');
        });

        test('selects the accessible region at results-change time when the mobile dialog opens and closes', () => {
            const dialog = document.createElement('div');
            dialog.setAttribute('role', 'dialog');
            dialog.setAttribute('aria-modal', 'true');
            document.body.append(dialog);
            const mobilePanel = regions[2].closest('.cms-element-sidebar-filter');
            dialog.append(mobilePanel);
            const backgroundPanels = regions.slice(0, 2).map(region => region.closest('.cms-element-sidebar-filter'));
            backgroundPanels.forEach(panel => {
                panel.inert = true;
                panel.setAttribute('aria-hidden', 'true');
            });

            listingPlugin._updateAriaLive();

            expect(regions[2].textContent).toBe('Showing 2 products.');
            expect(regions[0].textContent).toBe('');
            expect(regions[1].textContent).toBe('');

            document.body.append(mobilePanel);
            dialog.remove();
            backgroundPanels.forEach(panel => {
                panel.inert = false;
                panel.removeAttribute('aria-hidden');
            });
            listingPlugin.el.querySelector('.js-listing-wrapper').dataset.ariaLiveText = 'Showing 3 products.';

            listingPlugin._updateAriaLive();

            expect(regions[0].textContent).toBe('Showing 3 products.');
            expect(regions[1].textContent).toBe('');
            expect(regions[2].textContent).toBe('Showing 2 products.');
        });

        test('does not mutate live regions when none is exposed', () => {
            const setters = regions.map(region => jest.spyOn(region, 'innerHTML', 'set'));
            regions.forEach(region => region.setAttribute('aria-hidden', 'true'));

            listingPlugin._updateAriaLive();

            setters.forEach(setter => expect(setter).not.toHaveBeenCalled());
        });
    });

    /** @deprecated tag:v6.8.0 - Tests for legacy filter panel properties. Remove in v6.8.0 */
    describe('legacy filter panel properties', () => {
        beforeEach(() => {
            document.body.append(document.querySelector('.cms-element-sidebar-filter').cloneNode(true));
            listingPlugin = new ListingPlugin(document.querySelector('[data-listing="true"]'));
        });

        test('initializes the legacy properties with the first matching elements', () => {
            expect(listingPlugin._filterPanel).toBe(listingPlugin._filterPanels[0]);
            expect(listingPlugin.activeFilterContainer).toBe(listingPlugin.activeFilterContainers[0]);
            expect(listingPlugin.ariaLiveContainer).toBe(listingPlugin.ariaLiveContainers[0]);
        });

        test.each(['external', 'existing', 'null'])('updates only one aria-live region after %s container reassignment', (target) => {
            const replacement = target === 'external'
                ? document.createElement('div')
                : target === 'existing' ? listingPlugin.ariaLiveContainers[1] : null;
            listingPlugin.ariaLiveContainer = replacement;
            const containers = new Set(listingPlugin.ariaLiveContainers);

            if (replacement) {
                containers.add(replacement);
                if (target === 'external') {
                    document.body.append(replacement);
                }
            }

            const setters = [...containers].map(container => jest.spyOn(container, 'innerHTML', 'set'));
            listingPlugin.el.querySelector('.js-listing-wrapper').dataset.ariaLiveText = 'Showing 2 products.';

            listingPlugin._updateAriaLive();

            const expected = replacement ?? listingPlugin.ariaLiveContainers[0];
            expect(expected.textContent).toBe('Showing 2 products.');
            expect(setters.reduce((count, setter) => count + setter.mock.calls.length, 0)).toBe(1);
            containers.forEach(container => {
                if (container !== expected) {
                    expect(container.textContent).toBe('');
                }
            });
        });

        test('updates a reassigned aria-live container when no matching regions exist', () => {
            document.querySelectorAll('.filter-panel-aria-live').forEach(container => container.remove());
            listingPlugin = new ListingPlugin(document.querySelector('[data-listing="true"]'));

            expect(listingPlugin.ariaLiveContainers).toHaveLength(0);
            expect(listingPlugin.ariaLiveContainer).toBeNull();
            expect(() => listingPlugin._updateAriaLive()).not.toThrow();

            const replacement = document.createElement('div');
            document.body.append(replacement);
            listingPlugin.ariaLiveContainer = replacement;
            listingPlugin.el.querySelector('.js-listing-wrapper').dataset.ariaLiveText = 'Showing 2 products.';

            listingPlugin._updateAriaLive();

            expect(replacement.textContent).toBe('Showing 2 products.');
        });

        test('does not update reassigned or existing aria-live containers when updates are disabled', () => {
            const replacement = document.createElement('div');
            replacement.textContent = 'Previous results';
            listingPlugin.ariaLiveContainer = replacement;
            listingPlugin.options.ariaLiveUpdates = false;
            listingPlugin.ariaLiveContainers.forEach(container => {
                container.textContent = 'Previous results';
            });

            listingPlugin._updateAriaLive();

            expect(replacement.textContent).toBe('Previous results');
            listingPlugin.ariaLiveContainers.forEach(container => {
                expect(container.textContent).toBe('Previous results');
            });
        });

        test.each(['external', 'existing', 'null'])('updates loading indicators after %s panel reassignment', (target) => {
            const replacement = target === 'external'
                ? document.createElement('div')
                : target === 'existing' ? listingPlugin._filterPanels[1] : null;
            listingPlugin._filterPanel = replacement;

            listingPlugin.addLoadingIndicatorClass();

            listingPlugin._filterPanels.forEach(panel => {
                expect(panel.classList.contains('is-loading')).toBe(true);
            });

            if (replacement) {
                expect(replacement.classList.contains('is-loading')).toBe(true);
            }

            listingPlugin.removeLoadingIndicatorClass();

            listingPlugin._filterPanels.forEach(panel => {
                expect(panel.classList.contains('is-loading')).toBe(false);
            });

            if (replacement) {
                expect(replacement.classList.contains('is-loading')).toBe(false);
            }
        });

        test('loading indicator methods are safe when no filter panel exists', () => {
            document.querySelectorAll('.filter-panel').forEach(panel => panel.remove());
            listingPlugin = new ListingPlugin(document.querySelector('[data-listing="true"]'));

            expect(listingPlugin._filterPanel).toBeNull();
            expect(() => listingPlugin.addLoadingIndicatorClass()).not.toThrow();
            expect(() => listingPlugin.removeLoadingIndicatorClass()).not.toThrow();
        });

        test.each(['external', 'existing', 'null'])('renders labels and binds resets after %s container reassignment', (target) => {
            const replacement = target === 'external'
                ? document.createElement('div')
                : target === 'existing' ? listingPlugin.activeFilterContainers[1] : null;
            listingPlugin.activeFilterContainer = replacement;
            listingPlugin._registry = [{
                getLabels: () => [{ id: 'brand', label: 'Brand' }],
            }];
            listingPlugin._showResetAll = true;
            const reset = jest.spyOn(listingPlugin, 'resetFilter').mockImplementation(() => {});
            const resetAll = jest.spyOn(listingPlugin, 'resetAllFilter').mockImplementation(() => {});
            const containers = new Set(listingPlugin.activeFilterContainers);

            if (replacement) {
                containers.add(replacement);
            }

            listingPlugin._buildLabels();
            listingPlugin._buildLabels();

            containers.forEach(container => {
                expect(container.querySelectorAll('.filter-active')).toHaveLength(1);
                expect(container.querySelectorAll('.filter-reset-all')).toHaveLength(1);

                const label = container.querySelector('.filter-active');

                label.click();

                expect(reset).toHaveBeenLastCalledWith(label);

                container.querySelector('.filter-reset-all').click();
            });

            expect(reset).toHaveBeenCalledTimes(containers.size);
            expect(resetAll).toHaveBeenCalledTimes(containers.size);

            listingPlugin._registry = [];
            listingPlugin._buildLabels();

            containers.forEach(container => expect(container.innerHTML).toBe(''));
        });

        test('supports createResetAllButton without an argument after container reassignment', () => {
            const replacement = document.createElement('div');
            listingPlugin.activeFilterContainer = replacement;
            listingPlugin._showResetAll = true;
            const resetAll = jest.spyOn(listingPlugin, 'resetAllFilter').mockImplementation(() => {});

            listingPlugin.createResetAllButton();
            replacement.querySelector('.filter-reset-all').click();

            expect(resetAll).toHaveBeenCalledTimes(1);
        });
    });

    test.each([0, 1, 2, 3])('only synchronizes multiple filter panels with %i panels present', (panelCount) => {
        const panel = document.querySelector('.filter-panel');

        panel.remove();

        for (let index = 0; index < panelCount; index++) {
            document.body.append(panel.cloneNode(true));
        }

        const listing = new ListingPlugin(document.querySelector('[data-listing="true"]'));
        const registry = jest.spyOn(listing, '_getPrioritisedRegistry');
        const buildRequest = jest.spyOn(listing, '_buildRequest').mockImplementation(() => {});
        const buildLabels = jest.spyOn(listing, '_buildLabels').mockImplementation(() => {});

        listing.changeListing(false, { p: 1 });

        expect(registry).toHaveBeenCalledTimes(panelCount > 1 ? 1 : 0);
        expect(buildRequest).toHaveBeenCalledWith(false, { p: 1 });
        expect(buildLabels).toHaveBeenCalledTimes(panelCount > 0 ? 1 : 0);
    });

    function createSnapshotFixture(panelCount) {
        const panel = document.querySelector('.filter-panel');

        panel.remove();

        for (let index = 0; index < panelCount; index++) {
            document.body.append(panel.cloneNode(true));
        }

        const listing = new ListingPlugin(document.querySelector('[data-listing="true"]'));
        const snapshot = jest.spyOn(listing, '_getFilterSnapshot');
        const filter = {
            el: document.querySelector('[data-listing="true"]'),
            getValues: jest.fn(() => ({ manufacturer: [] })),
            setValuesFromUrl: jest.fn(() => false),
        };

        listing.registerFilter(filter);
        listing._urlFilterParams = { manufacturer: 'brand' };
        listing._setFilterState(filter);
        listing.refreshRegistry();

        return { listing, filter, snapshot };
    }

    test.each([0, 1])('does not track filter snapshots with %i panel', (panelCount) => {
        const { listing, filter, snapshot } = createSnapshotFixture(panelCount);

        expect(snapshot).not.toHaveBeenCalled();
        expect(listing._filterSnapshots).toBeNull();
        expect(filter.getValues).not.toHaveBeenCalled();

        listing.deregisterFilter(filter);

        expect(listing._registry).not.toContain(filter);
    });

    test.each([2, 3])('removes tracked filter snapshots on deregistration with %i panels', (panelCount) => {
        const { listing, filter, snapshot } = createSnapshotFixture(panelCount);

        expect(snapshot).toHaveBeenCalledTimes(2);
        expect(listing._filterSnapshots.has(filter)).toBe(true);

        listing.deregisterFilter(filter);

        expect(listing._registry).not.toContain(filter);
        expect(listing._filterSnapshots.has(filter)).toBe(false);
    });

    test('updates snapshot tracking when refreshRegistry changes the panel count', () => {
        const listing = new ListingPlugin(document.querySelector('[data-listing="true"]'));
        const filter = {
            el: document.querySelector('[data-listing="true"]'),
            getValues: jest.fn(() => ({ manufacturer: [] })),
        };

        listing.registerFilter(filter);

        expect(filter.getValues).not.toHaveBeenCalled();

        const panel = document.querySelector('.filter-panel').cloneNode(true);

        document.body.append(panel);

        listing.refreshRegistry();

        expect(listing._filterSnapshots.get(filter)).toEqual({ manufacturer: [] });

        panel.remove();
        filter.getValues.mockClear();
        listing.refreshRegistry();

        expect(listing._filterSnapshots).toBeNull();
        expect(filter.getValues).not.toHaveBeenCalled();
    });

    test('listing plugin has the function refreshRegistry', () => {
        expect(typeof listingPlugin.refreshRegistry).toBe('function');
    });

    test('the init function is not called', () => {
        expect(spyInit).not.toHaveBeenCalled();
    });

    test('refreshRegistry calls the init function', () => {
        listingPlugin.refreshRegistry();

        expect(spyInit).toHaveBeenCalled();
    });

    test('the initialize should not be called', () => {
        expect(spyInitializePlugins).not.toHaveBeenCalled();
    });

    test('refreshRegistry calls the initializePlugins function', () => {
        listingPlugin.refreshRegistry();

        expect(spyInitializePlugins).toHaveBeenCalled();
    });

    test('the init is called before initalizePlugins', () => {
        listingPlugin.refreshRegistry();

        const initCallOrder = spyInit.mock.invocationCallOrder[0];
        const spyInitializePluginsCallOrder = spyInitializePlugins.mock.invocationCallOrder[0];

        expect(initCallOrder).toBeLessThan(spyInitializePluginsCallOrder);
    });

    test('initalizePlugins is called after', () => {
        listingPlugin.refreshRegistry();

        const spyInitializePluginsCallOrder = spyInitializePlugins.mock.invocationCallOrder[0];
        const initCallOrder = spyInit.mock.invocationCallOrder[0];

        expect(spyInitializePluginsCallOrder).toBeGreaterThan(initCallOrder);
    });

    test('refreshRegistry filters non visible elements', () => {
        // mock _registry elements which are visible in the dom
        const inDomFirst = document.createElement('div');
        inDomFirst.classList.add('first-in-dom');
        const inDomSecond = document.createElement('div');
        inDomSecond.classList.add('second-in-dom');
        const inDomThird = document.createElement('div');
        inDomThird.classList.add('third-in-dom');

        document.body.append(inDomFirst);
        document.body.append(inDomSecond);
        document.body.append(inDomThird);

        const elementsInDocument = [
            {
                el: inDomFirst,
            },
            {
                el: inDomSecond,
            },
            {
                el: inDomThird,
            },
        ];

        // mock _registry elements which are not visible in the dom
        const outDomFirst = document.createElement('div');
        outDomFirst.classList.add('first-out-dom');
        const outDomSecond = document.createElement('div');
        outDomSecond.classList.add('second-out-dom');
        const outDomThird = document.createElement('div');
        outDomThird.classList.add('third-out-dom');

        const elementsOutsideDocument = [
            {
                el: outDomFirst,
            },
            {
                el: outDomSecond,
            },
            {
                el: outDomThird,
            },
        ];

        // add elements to listing plugin
        listingPlugin._registry = [...elementsInDocument, ...elementsOutsideDocument];

        // filter the registry
        listingPlugin.refreshRegistry();

        // expect that there are the elements which are existing in the dom
        expect(listingPlugin._registry).toContain(elementsInDocument[0]);
        expect(listingPlugin._registry).toContain(elementsInDocument[1]);
        expect(listingPlugin._registry).toContain(elementsInDocument[2]);

        // expect no elements which are not existing in the dom
        expect(listingPlugin._registry).not.toContain(elementsOutsideDocument[0]);
        expect(listingPlugin._registry).not.toContain(elementsOutsideDocument[1]);
        expect(listingPlugin._registry).not.toContain(elementsOutsideDocument[2]);
    });

    test('should not autoscroll to top because we are at the top', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: true,
                text: () => Promise.resolve('Listing result HTML'),
            }),
        );

        jest.spyOn(listingPlugin, '_scrollTopOfListing');
        window.scrollTo = jest.fn();
        window.scrollY = 0;

        expect(listingPlugin._scrollTopOfListing).not.toHaveBeenCalled();

        listingPlugin._buildRequest();
        await new Promise(process.nextTick);

        expect(listingPlugin._scrollTopOfListing).toHaveBeenCalled();

        expect(window.scrollTo).not.toHaveBeenCalled();
    });

    test('should autoscroll to top with scrollOffset because we are not at the top', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: true,
                text: () => Promise.resolve('Listing result HTML'),
            }),
        );

        jest.spyOn(listingPlugin, '_scrollTopOfListing');
        window.scrollTo = jest.fn();
        window.scrollY = 500;

        listingPlugin._cmsProductListingWrapper.getBoundingClientRect = () => ({
            top: -500,
        });

        expect(listingPlugin._scrollTopOfListing).not.toHaveBeenCalled();

        listingPlugin._buildRequest();
        await new Promise(process.nextTick);

        expect(listingPlugin._scrollTopOfListing).toHaveBeenCalled();

        expect(window.scrollTo).toHaveBeenCalledWith({
            behavior: 'smooth',
            top: listingPlugin.options.scrollOffset * -1,
        });
    });

    test('should autoscroll to top of cmsElementProductListingWrapper because we are not at the top', () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: true,
                text: () => Promise.resolve('Listing result HTML'),
            }),
        );

        const distanceToTop = 250;

        jest.spyOn(listingPlugin, '_scrollTopOfListing');
        window.scrollTo = jest.fn();
        window.scrollY = 500;

        listingPlugin._cmsProductListingWrapper.getBoundingClientRect = () => ({
            top: -1 * distanceToTop,
        });

        expect(listingPlugin._scrollTopOfListing).not.toHaveBeenCalled();

        listingPlugin._buildRequest();

        expect(listingPlugin._scrollTopOfListing).toHaveBeenCalled();

        expect(window.scrollTo).toHaveBeenCalledWith({
            behavior: 'smooth',
            top: distanceToTop - listingPlugin.options.scrollOffset,
        });
    });

    test('do not push history state if pass false pushHistory parameter into changeListing', () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: true,
                text: () => Promise.resolve('Listing result HTML'),
            }),
        );

        jest.spyOn(listingPlugin, '_updateHistory');
        listingPlugin.changeListing(false);

        expect(listingPlugin._updateHistory).not.toHaveBeenCalled();

        listingPlugin.changeListing(true);

        expect(listingPlugin._updateHistory).toHaveBeenCalled();
    });

    test('_onWindowPopstate get called when browser back', () => {
        const url = new URL(window.location);
        url.searchParams.set('foo', 'bar');
        window.history.pushState({}, '', url);

        const mockElement = document.createElement('div');
        const cmsElementProductListingWrapper = document.createElement('div');
        cmsElementProductListingWrapper.classList.add('cms-element-product-listing-wrapper');

        document.body.append(cmsElementProductListingWrapper);

        const mockOnWindowPopstateCallback = jest.fn();

        jest.spyOn(ListingPlugin.prototype, '_onWindowPopstate').mockImplementation(mockOnWindowPopstateCallback);

        listingPlugin = new ListingPlugin(mockElement);

        const popStateEvent = new PopStateEvent('popstate', { state: {} });
        dispatchEvent(popStateEvent);

        expect(mockOnWindowPopstateCallback).toHaveBeenCalled();

        ListingPlugin.prototype._onWindowPopstate.mockRestore();
    });

    test('updates the aria-live section after product results have changed',async () => {
        // Mock listing ajax call returning updated results
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: true,
                text: () => Promise.resolve(`
                <div class="cms-element-product-listing-wrapper" data-listing="true">
                    <div class="cms-element-product-listing">
                        <div class="row cms-listing-row js-listing-wrapper" data-aria-live-text="Showing 2 products.">
                            <div class="card product-box box-standard"></div>
                            <div class="card product-box box-standard"></div>
                        </div>
                    </div>
                </div>
                `),
            }),
        );

        listingPlugin.changeListing(true);
        await new Promise(process.nextTick);

        // Verify that the new product results contain the data attribute with the updated aria-live text
        expect(document.querySelector('.js-listing-wrapper').dataset.ariaLiveText).toBe('Showing 2 products.');

        // Verify that the aria-live text in the filter panel has been updated
        expect(document.querySelector('.filter-panel-aria-live').textContent).toBe('Showing 2 products.');
    });

    describe('multiple filter panels', () => {
        let sendDataRequest;

        beforeEach(() => {
            document.body.append(document.querySelector('.cms-element-sidebar-filter').cloneNode(true));
            listingPlugin = new ListingPlugin(document.querySelector('[data-listing="true"]'), {
                scrollTopListingWrapper: false,
            });
            sendDataRequest = jest.spyOn(listingPlugin, 'sendDataRequest').mockImplementation(() => {});
            jest.spyOn(window.PluginManager, 'getPluginInstanceFromElement').mockReturnValue(listingPlugin);
        });

        function createFilter(name, ids, PluginClass = FilterMultiSelectPlugin, panelIndex = 0) {
            const element = document.createElement('div');
            element.innerHTML = `
                <button class="filter-panel-item-toggle">
                    <span class="filter-multi-select-count"></span>
                </button>
                ${ids.map(id => `
                    <input type="checkbox" class="filter-multi-select-checkbox"
                        id="${id}" data-label="${id}">
                `).join('')}
            `;

            document.querySelectorAll('.filter-panel-items-container')[panelIndex].append(element);

            return new PluginClass(element, {
                name,
                snippets: {
                    ariaLabel: 'Filter',
                    ariaLabelCount: '%count% selected',
                },
            });
        }

        function createRangeFilter(panelIndex = 0, options = {}) {
            const element = document.createElement('div');
            element.innerHTML = `
                <div class="filter-range-container">
                    <input type="number" class="min-input">
                    <input type="number" class="max-input">
                </div>
            `;

            document.querySelectorAll('.filter-panel-items-container')[panelIndex].append(element);

            return new FilterRangePlugin(element, options);
        }

        test('establishes a baseline for a filter without a snapshot without treating its values as changes', () => {
            const filter = {
                getValues: () => ({ properties: ['red'] }),
                setValuesFromUrl: jest.fn(),
            };
            listingPlugin._registry.push(filter);

            listingPlugin.changeListing();

            expect(filter.setValuesFromUrl).not.toHaveBeenCalled();
            expect(listingPlugin._filterSnapshots.get(filter)).toEqual({ properties: ['red'] });
            expect(sendDataRequest.mock.calls[0][0].get('properties')).toBe('red');
        });

        test('synchronizes array values when a filter previously reported a scalar', () => {
            let values = { properties: '' };
            const filter = {
                getValues: () => values,
                setValuesFromUrl: jest.fn(),
            };
            listingPlugin.registerFilter(filter);
            const other = createFilter('properties', ['red'], FilterPropertySelectPlugin, 1);
            values = { properties: ['red'] };

            listingPlugin.changeListing();

            expect(filter.setValuesFromUrl).toHaveBeenCalledWith({ properties: 'red' });
            expect(other.getValues()).toEqual({ properties: ['red'] });
            expect(sendDataRequest.mock.calls[0][0].get('properties')).toBe('red');
        });

        test.each([null, undefined])('serializes a cleared scalar value of %s as an empty string', (value) => {
            let values = { 'min-price': '10' };
            const filter = {
                getValues: () => values,
                setValuesFromUrl: jest.fn(),
            };
            listingPlugin.registerFilter(filter);
            values = { 'min-price': value };

            listingPlugin.changeListing();

            expect(filter.setValuesFromUrl).toHaveBeenCalledWith({ 'min-price': '' });
            expect(sendDataRequest.mock.calls[0][0].has('min-price')).toBe(false);
            expect(listingPlugin._filterSnapshots.get(filter)).toEqual({ 'min-price': value });
        });

        test('synchronizes boolean filters including clearing the checked state', () => {
            const filters = [0, 1].map((panelIndex) => {
                const element = document.createElement('div');
                element.innerHTML = '<input type="checkbox" class="filter-boolean-input">';

                document.querySelectorAll('.filter-panel-items-container')[panelIndex].append(element);

                return new FilterBooleanPlugin(element, { name: 'shipping-free' });
            });

            filters[0].checkbox.click();

            filters.forEach(filter => expect(filter.checkbox.checked).toBe(true));

            filters[1].checkbox.click();

            filters.forEach(filter => expect(filter.checkbox.checked).toBe(false));
            expect(sendDataRequest).toHaveBeenCalledTimes(2);
            expect(sendDataRequest.mock.calls[1][0].has('shipping-free')).toBe(false);
        });

        test('synchronizes ratings by value and clears them on reset', () => {
            const filters = [0, 1].map((panelIndex) => {
                const element = document.createElement('div');
                element.innerHTML = `
                    <button class="filter-panel-item-toggle"><span class="filter-multi-select-count"></span></button>
                    <input type="radio" class="filter-multi-select-checkbox" name="rating-${panelIndex}" value="3" id="rating-${panelIndex}-3">
                    <input type="radio" class="filter-multi-select-checkbox" name="rating-${panelIndex}" value="4" id="rating-${panelIndex}-4">
                `;

                document.querySelectorAll('.filter-panel-items-container')[panelIndex].append(element);

                return new FilterRatingSelectPlugin(element, { name: 'rating' });
            });

            filters[0].el.querySelector('[value="3"]').click();

            filters.forEach(filter => expect(filter.getValues()).toEqual({ rating: '3' }));

            filters[1].el.querySelector('[value="4"]').click();

            filters.forEach((filter) => {
                expect(filter.getValues()).toEqual({ rating: '4' });
                expect(filter.el.querySelectorAll(':checked')).toHaveLength(1);
            });

            listingPlugin.resetAllFilter();

            filters.forEach((filter) => {
                expect(filter.getValues()).toEqual({ rating: '' });
                expect(filter.counter.textContent).toBe('');
            });
            expect(sendDataRequest).toHaveBeenCalledTimes(3);
        });

        test('keeps snapshots aligned after resets and registration of another panel', () => {
            const filters = [createFilter('manufacturer', ['brand'])];

            filters[0].el.querySelector('input').click();

            filters.push(createFilter('manufacturer', ['brand'], FilterMultiSelectPlugin, 1));

            expect(filters[1].el.querySelector('input').checked).toBe(true);

            listingPlugin.resetAllFilter();

            filters[1].el.querySelector('input').click();

            filters.forEach(filter => expect(filter.el.querySelector('input').checked).toBe(true));

            filters[0].el.querySelector('input').click();

            filters.forEach(filter => expect(filter.el.querySelector('input').checked).toBe(false));
        });

        test('keeps snapshots aligned after browser history navigation', () => {
            const filters = [
                createFilter('manufacturer', ['brand', 'other']),
                createFilter('manufacturer', ['brand', 'other'], FilterMultiSelectPlugin, 1),
            ];
            const ranges = [createRangeFilter(), createRangeFilter(1)];

            filters[0].el.querySelector('input').click();

            window.history.replaceState({}, '', '/?manufacturer=other&min-price=10');
            listingPlugin._onWindowPopstate();

            filters.forEach(filter => expect(filter.getValues()).toEqual({ manufacturer: ['other'] }));
            ranges.forEach(filter => expect(filter.getValues()).toEqual({ 'min-price': '10', 'max-price': '' }));

            window.history.replaceState({}, '', '/');
            listingPlugin._onWindowPopstate();

            filters.forEach(filter => expect(filter.getValues()).toEqual({ manufacturer: [] }));
            ranges.forEach(filter => expect(filter.getValues()).toEqual({ 'min-price': '', 'max-price': '' }));

            filters[1].el.querySelector('input').click();

            filters.forEach(filter => expect(filter.getValues()).toEqual({ manufacturer: ['brand'] }));
        });

        describe('range filters', () => {
            beforeEach(() => {
                jest.useFakeTimers();
            });

            afterEach(() => {
                jest.clearAllTimers();
                jest.useRealTimers();
            });

            function changeInput(filter, selector, value) {
                const input = filter.el.querySelector(selector);
                input.value = value;

                input.dispatchEvent(new Event('input', { bubbles: true }));
            }

            test.each(['.min-input', '.max-input'])('synchronizes lower-bound validation for %s and clears it after correction', (selector) => {
                const options = {
                    snippets: {
                        filterRangeLowerBoundErrorMessage: 'Price must not be negative',
                    },
                };
                const filters = [createRangeFilter(0, options), createRangeFilter(1, options)];

                changeInput(filters[0], selector, '-1');
                jest.advanceTimersByTime(500);

                filters.forEach((filter) => {
                    expect(filter.el.querySelectorAll('.is-invalid')).toHaveLength(2);
                    expect(filter.el.querySelector('.filter-range-error').textContent).toBe('Price must not be negative');
                });

                changeInput(filters[1], selector, '0');
                jest.advanceTimersByTime(500);

                filters.forEach((filter) => {
                    expect(filter.el.querySelectorAll('.is-invalid')).toHaveLength(0);
                    expect(filter.el.querySelector('.filter-range-error')).toBeNull();
                });
                expect(sendDataRequest).toHaveBeenCalledTimes(2);
            });

            test.each([0, 1])('synchronizes and clears both bounds from panel %i', (sourceIndex) => {
                const filters = [createRangeFilter(), createRangeFilter(1)];

                changeInput(filters[sourceIndex], '.min-input', '10');
                changeInput(filters[sourceIndex], '.max-input', '100');

                expect(sendDataRequest).not.toHaveBeenCalled();

                jest.advanceTimersByTime(500);

                filters.forEach((filter) => {
                    expect(filter.getValues()).toEqual({ 'min-price': '10', 'max-price': '100' });
                });
                expect(sendDataRequest).toHaveBeenCalledTimes(1);
                expect(sendDataRequest.mock.calls[0][0].get('min-price')).toBe('10');
                expect(sendDataRequest.mock.calls[0][0].get('max-price')).toBe('100');
                document.querySelectorAll('.filter-panel-active-container').forEach((container) => {
                    expect(container.querySelectorAll('.filter-active')).toHaveLength(2);
                });

                changeInput(filters[sourceIndex], '.min-input', '');
                changeInput(filters[sourceIndex], '.max-input', '');
                jest.advanceTimersByTime(500);

                filters.forEach((filter) => {
                    expect(filter.getValues()).toEqual({ 'min-price': '', 'max-price': '' });
                });
                expect(sendDataRequest).toHaveBeenCalledTimes(2);
                expect(sendDataRequest.mock.calls[1][0].has('min-price')).toBe(false);
                expect(sendDataRequest.mock.calls[1][0].has('max-price')).toBe(false);
            });

            test('preserves edits across panels during the debounce and cancels stale requests', () => {
                const filters = [createRangeFilter(), createRangeFilter(1)];

                changeInput(filters[0], '.min-input', '10');
                jest.advanceTimersByTime(250);
                changeInput(filters[1], '.max-input', '100');
                jest.advanceTimersByTime(500);

                filters.forEach((filter) => {
                    expect(filter.getValues()).toEqual({ 'min-price': '10', 'max-price': '100' });
                });
                expect(sendDataRequest).toHaveBeenCalledTimes(1);
            });

            test('synchronizes validation errors and clears them when corrected', () => {
                const filters = [createRangeFilter(), createRangeFilter(1)];

                changeInput(filters[0], '.min-input', '100');
                changeInput(filters[0], '.max-input', '10');
                jest.advanceTimersByTime(500);

                filters.forEach((filter) => {
                    expect(filter.el.querySelectorAll('.is-invalid')).toHaveLength(2);
                    expect(filter.el.querySelectorAll('.filter-range-error')).toHaveLength(1);
                });

                changeInput(filters[1], '.max-input', '200');
                jest.advanceTimersByTime(500);

                filters.forEach((filter) => {
                    expect(filter.el.querySelectorAll('.is-invalid')).toHaveLength(0);
                    expect(filter.el.querySelectorAll('.filter-range-error')).toHaveLength(0);
                });
            });

            test('does not synchronize different range keys or listings', () => {
                const source = createRangeFilter();
                const differentRange = createRangeFilter(1, { minKey: 'min-weight', maxKey: 'max-weight' });
                const otherListing = new ListingPlugin(document.createElement('div'));
                window.PluginManager.getPluginInstanceFromElement.mockReturnValue(otherListing);
                const differentListing = createRangeFilter(1);

                changeInput(source, '.min-input', '10');
                jest.advanceTimersByTime(500);

                expect(differentRange.getValues()).toEqual({ 'min-weight': '', 'max-weight': '' });
                expect(differentListing.getValues()).toEqual({ 'min-price': '', 'max-price': '' });
            });

            test.each(['label', 'all'])('resets range values in all panels through %s reset', (resetType) => {
                const filters = [createRangeFilter(), createRangeFilter(1)];

                changeInput(filters[0], '.min-input', '10');
                changeInput(filters[0], '.max-input', '100');
                jest.advanceTimersByTime(500);

                document.querySelector(resetType === 'label' ? '[data-id="min-price"]' : '.filter-reset-all').click();

                filters.forEach((filter) => {
                    expect(filter.getValues()).toEqual({
                        'min-price': '',
                        'max-price': resetType === 'label' ? '100' : '',
                    });
                });
                expect(sendDataRequest).toHaveBeenCalledTimes(2);
                expect(sendDataRequest.mock.calls[1][0].has('min-price')).toBe(false);
            });
        });

        test.each([0, 1])('synchronizes checking and unchecking from panel %i with one request per change', (sourceIndex) => {
            const filters = [
                createFilter('manufacturer', ['brand']),
                createFilter('manufacturer', ['brand'], FilterMultiSelectPlugin, 1),
            ];
            const checkbox = filters[sourceIndex].el.querySelector('input');

            checkbox.click();

            filters.forEach((filter) => {
                expect(filter.el.querySelector('input').checked).toBe(true);
                expect(filter.selection).toEqual(['brand']);
                expect(filter.counter.textContent).toBe('(1)');
                expect(filter.mainFilterButton.getAttribute('aria-label')).toBe('Filter (1 selected)');
            });
            expect(sendDataRequest).toHaveBeenCalledTimes(1);
            expect(sendDataRequest.mock.calls[0][0].get('manufacturer')).toBe('brand');
            expect(sendDataRequest.mock.calls[0][0].get('p')).toBe('1');
            document.querySelectorAll('.filter-panel-active-container').forEach((container) => {
                expect(container.querySelectorAll('.filter-active')).toHaveLength(1);
            });

            checkbox.click();

            filters.forEach((filter) => {
                expect(filter.el.querySelector('input').checked).toBe(false);
                expect(filter.selection).toEqual([]);
                expect(filter.counter.textContent).toBe('');
                expect(filter.mainFilterButton.getAttribute('aria-label')).toBe('Filter');
            });
            expect(sendDataRequest).toHaveBeenCalledTimes(2);
            expect(sendDataRequest.mock.calls[1][0].has('manufacturer')).toBe(false);
            expect(document.querySelectorAll('.filter-active')).toHaveLength(0);
        });

        test('preserves selections in other property groups sharing the same parameter', () => {
            const colors = [
                createFilter('properties', ['red', 'blue'], FilterPropertySelectPlugin),
                createFilter('properties', ['red', 'blue'], FilterPropertySelectPlugin, 1),
            ];
            const sizes = [
                createFilter('properties', ['large'], FilterPropertySelectPlugin),
                createFilter('properties', ['large'], FilterPropertySelectPlugin, 1),
            ];

            sizes[0].el.querySelector('input').click();
            colors[0].el.querySelector('input').click();
            colors[1].el.querySelector('input').click();

            colors.forEach((filter) => {
                expect(filter.getValues()).toEqual({ properties: [] });
                expect(filter.counter.textContent).toBe('');
            });
            sizes.forEach((filter) => {
                expect(filter.getValues()).toEqual({ properties: ['large'] });
                expect(filter.counter.textContent).toBe('(1)');
            });
            expect(sendDataRequest.mock.calls[2][0].get('properties')).toBe('large');
        });

        test('does not synchronize filters with a different parameter or listing', () => {
            const source = createFilter('manufacturer', ['brand']);
            const differentParameter = createFilter('properties', ['brand']);
            const otherListing = new ListingPlugin(document.createElement('div'), {
                scrollTopListingWrapper: false,
            });
            window.PluginManager.getPluginInstanceFromElement.mockReturnValue(otherListing);
            const differentListing = createFilter('manufacturer', ['brand']);

            source.el.querySelector('input').click();

            expect(differentParameter.el.querySelector('input').checked).toBe(false);
            expect(differentListing.el.querySelector('input').checked).toBe(false);
        });

        test.each(['label', 'all'])('resets synchronized selections through %s reset', (resetType) => {
            const filters = [
                createFilter('manufacturer', ['brand']),
                createFilter('manufacturer', ['brand'], FilterMultiSelectPlugin, 1),
            ];
            filters[0].el.querySelector('input').click();

            document.querySelector(resetType === 'label' ? '.filter-active' : '.filter-reset-all').click();

            filters.forEach((filter) => {
                expect(filter.el.querySelector('input').checked).toBe(false);
                expect(filter.selection).toEqual([]);
                expect(filter.counter.textContent).toBe('');
            });
            expect(sendDataRequest).toHaveBeenCalledTimes(2);
            expect(sendDataRequest.mock.calls[1][0].has('manufacturer')).toBe(false);
        });
    });

    describe('_fetchValuesOfRegisteredFilters', () => {
        test('does not crash when multiple filters contribute the same scalar key', () => {
            const filterA = { getValues: () => ({ p: 1 }) };
            const filterB = { getValues: () => ({ p: 2 }) };

            listingPlugin._registry = [filterA, filterB];

            expect(() => listingPlugin._fetchValuesOfRegisteredFilters()).not.toThrow();

            const result = listingPlugin._fetchValuesOfRegisteredFilters();
            expect(result.p).toEqual([1, 2]);
        });

        test('normalizes scalars, arrays and objects into a single array per key', () => {
            const scalarFilter = { getValues: () => ({ manufacturer: 'abc' }) };
            const arrayFilter = { getValues: () => ({ manufacturer: ['def', 'ghi'] }) };
            const objectFilter = { getValues: () => ({ properties: { a: 'p1', b: 'p2' } }) };

            listingPlugin._registry = [scalarFilter, arrayFilter, objectFilter];

            const result = listingPlugin._fetchValuesOfRegisteredFilters();

            expect(result.manufacturer).toEqual(['abc', 'def', 'ghi']);
            expect(result.properties).toEqual(['p1', 'p2']);
        });

        test('skips filters without getValues and handles null values gracefully', () => {
            const brokenFilter = {};
            const nullReturning = { getValues: () => null };
            const withNullValue = { getValues: () => ({ manufacturer: null, rating: undefined }) };
            const validFilter = { getValues: () => ({ manufacturer: ['abc'] }) };

            listingPlugin._registry = [brokenFilter, nullReturning, withNullValue, validFilter];

            expect(() => listingPlugin._fetchValuesOfRegisteredFilters()).not.toThrow();

            const result = listingPlugin._fetchValuesOfRegisteredFilters();
            expect(result.manufacturer).toEqual(['abc']);
            expect(result.rating).toEqual([]);
        });

        test('drops empty values so they cannot leak into the query as a bare separator', () => {
            const uncheckedA = { getValues: () => ({ 'shipping-free': '' }) };
            const uncheckedB = { getValues: () => ({ 'shipping-free': '' }) };

            listingPlugin._registry = [uncheckedA, uncheckedB];

            const filters = listingPlugin._fetchValuesOfRegisteredFilters();

            expect(filters['shipping-free']).toEqual([]);
            expect(listingPlugin._mapFilters(filters)['shipping-free']).toBeUndefined();
        });

        test('skips filters whose getValues throws and continues with remaining filters', () => {
            const consoleWarnSpy = jest.spyOn(console, 'warn').mockImplementation(() => {});
            const throwingFilter = { getValues: () => { throw new Error('boom'); } };
            const validFilter = { getValues: () => ({ manufacturer: ['abc'] }) };

            listingPlugin._registry = [throwingFilter, validFilter];

            expect(() => listingPlugin._fetchValuesOfRegisteredFilters()).not.toThrow();

            const result = listingPlugin._fetchValuesOfRegisteredFilters();
            expect(result.manufacturer).toEqual(['abc']);
            expect(consoleWarnSpy).toHaveBeenCalledWith(
                expect.stringContaining('Listing filter plugin threw from getValues()'),
                expect.any(Error),
            );

            consoleWarnSpy.mockRestore();
        });
    });

    describe('_mapFilters', () => {
        test('deduplicates multi-valued keys without changing last-value-wins scalar parameters', () => {
            const mapped = listingPlugin._mapFilters({
                manufacturer: ['abc', 'def', 'abc'],
                properties: ['red', 'large', 'red'],
                rating: ['3', '4', '3'],
            });

            expect(mapped.manufacturer).toBe('abc|def');
            expect(mapped.properties).toBe('red|large');
            expect(mapped.rating).toBe('3');
        });

        test('returns single-valued keys like `p` as scalars even when multiple values were collected', () => {
            const mapped = listingPlugin._mapFilters({
                p: [1, 2],
                order: ['name-asc', 'price-desc'],
                limit: [24, 48],
            });

            expect(mapped.p).toBe('2');
            expect(mapped.order).toBe('price-desc');
            expect(mapped.limit).toBe('48');
            expect(mapped.p).not.toContain('|');
            expect(mapped.order).not.toContain('|');
            expect(mapped.limit).not.toContain('|');
        });

        test('pipe-joins multi-valued filter keys like `manufacturer` and `properties`', () => {
            const mapped = listingPlugin._mapFilters({
                manufacturer: ['abc', 'def'],
                properties: ['p1', 'p2', 'p3'],
            });

            expect(mapped.manufacturer).toBe('abc|def');
            expect(mapped.properties).toBe('p1|p2|p3');
        });

        test('keeps scalar `p` as a string without pipe when only one value exists', () => {
            const filter = { getValues: () => ({ p: 2 }) };
            listingPlugin._registry = [filter];

            const mapped = listingPlugin._mapFilters(listingPlugin._fetchValuesOfRegisteredFilters());

            expect(mapped.p).toBe('2');
            expect(mapped.p).not.toContain('|');
        });

        test('produces a valid scalar `p` when multiple filters contribute the page param', () => {
            const filterA = { getValues: () => ({ p: 1 }) };
            const filterB = { getValues: () => ({ p: 2 }) };
            listingPlugin._registry = [filterA, filterB];

            const mapped = listingPlugin._mapFilters(listingPlugin._fetchValuesOfRegisteredFilters());

            expect(mapped.p).toBe('2');
            expect(mapped.p).not.toBe('1|2');
        });

        test('returns scalar backend filter params as single values', () => {
            const mapped = listingPlugin._mapFilters({
                rating: ['3', '4'],
                'shipping-free': ['1', '1'],
                'min-price': ['10', '20'],
                'max-price': ['50', '60'],
            });

            expect(mapped.rating).toBe('4');
            expect(mapped['shipping-free']).toBe('1');
            expect(mapped['min-price']).toBe('20');
            expect(mapped['max-price']).toBe('60');
        });

        test('omits empty and nullish values', () => {
            const mapped = listingPlugin._mapFilters({
                manufacturer: [],
                properties: null,
                rating: undefined,
                shippingFree: '',
                order: ['name-asc'],
            });

            expect(mapped.manufacturer).toBeUndefined();
            expect(mapped.properties).toBeUndefined();
            expect(mapped.rating).toBeUndefined();
            expect(mapped.shippingFree).toBeUndefined();
            expect(mapped.order).toBe('name-asc');
        });
    });

    test('lets the built-in pagination plugin win the `p` param regardless of registration order', () => {
        const paginationPlugin = Object.create(ListingPaginationPlugin.prototype);
        paginationPlugin.getValues = () => ({ p: 5 });
        const thirdPartyFilter = { getValues: () => ({ p: 2 }) };

        listingPlugin._registry = [paginationPlugin, thirdPartyFilter];

        const mapped = listingPlugin._mapFilters(listingPlugin._fetchValuesOfRegisteredFilters());

        expect(mapped.p).toBe('5');
    });

    test('does not break the listing update when a filter plugin throws from getLabels', () => {
        const consoleWarnSpy = jest.spyOn(console, 'warn').mockImplementation(() => {});
        const throwingFilter = { getLabels: () => { throw new Error('boom'); } };
        const validFilter = { getLabels: () => [{ id: 'abc', label: 'ABC' }] };

        listingPlugin._registry = [throwingFilter, validFilter];

        expect(() => listingPlugin._buildLabels()).not.toThrow();
        expect(listingPlugin.activeFilterContainer.innerHTML).toContain('ABC');

        consoleWarnSpy.mockRestore();
    });

    test('builds the labels for the active filters and renders them inside the filter panel', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: true,
                text: () => Promise.resolve(`
                <div class="cms-element-product-listing-wrapper" data-listing="true">
                    <div class="cms-element-product-listing">
                        <div class="row cms-listing-row js-listing-wrapper" data-aria-live-text="Showing 2 products.">
                            <div class="card product-box box-standard"></div>
                            <div class="card product-box box-standard"></div>
                        </div>
                    </div>
                </div>
                `),
            }),
        );

        const MockBooleanFilter = {
            getLabels: () => [{ label: 'Free shipping', id: 'shipping-free' }],
            getValues: () => { return { 'shipping-free': '1' }; },
        };

        const MockMultiSelectFilter = {
            getLabels: () => [{ label: 'Balistreri-Johns', id: '0190da2684cb710aac3d3291a340b3e3' }, { label: 'Pommes Spezial', id: '0190da2684cb710aac3d32919db761bb' }],
            getValues: () => { return { 'manufacturer': ['0190da2684cb710aac3d3291a340b3e3', '0190da2684cb710aac3d32919db761bb'] }; },
        };

        // Register filters so that the labels can be built later
        listingPlugin.registerFilter(MockBooleanFilter);
        listingPlugin.registerFilter(MockMultiSelectFilter);

        listingPlugin.changeListing(true);
        await new Promise(process.nextTick);

        const activeFilterElements = document.querySelectorAll('.filter-panel-active-container .filter-active');

        // Verify active filters are generated inside the DOM with correct aria-labels
        expect(activeFilterElements[0].textContent).toMatch('Free shipping');
        expect(activeFilterElements[0].getAttribute('aria-label')).toBe('Remove filter: Free shipping');

        expect(activeFilterElements[1].textContent).toMatch('Balistreri-Johns');
        expect(activeFilterElements[1].getAttribute('aria-label')).toBe('Remove filter: Balistreri-Johns');

        expect(activeFilterElements[2].textContent).toMatch('Pommes Spezial');
        expect(activeFilterElements[2].getAttribute('aria-label')).toBe('Remove filter: Pommes Spezial');
    });

    test('redirects to login on forbidden listing request', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: false,
                status: 403,
                text: jest.fn(),
            }),
        );

        const renderResponseSpy = jest.spyOn(listingPlugin, 'renderResponse');
        const navigateToSpy = jest.spyOn(listingPlugin, '_navigateTo')
            .mockImplementation(() => {});

        window.router = {
            ...window.router,
            'frontend.account.login.page': 'http://localhost/account/login',
        };
        window.activeRoute = 'frontend.wishlist.page';
        window.activeRouteParameters = JSON.stringify({ wishlistId: 'test-wishlist' });

        listingPlugin._buildRequest(true, { p: '2', order: 'name-asc' });
        await new Promise(process.nextTick);

        expect(renderResponseSpy).not.toHaveBeenCalled();
        expect(navigateToSpy).toHaveBeenCalledTimes(1);

        const loginUrl = new URL(navigateToSpy.mock.calls[0][0]);
        const redirectParameters = JSON.parse(loginUrl.searchParams.get('redirectParameters'));

        expect(`${loginUrl.origin}${loginUrl.pathname}`).toBe('http://localhost/account/login');
        expect(loginUrl.searchParams.get('redirectTo')).toBe('frontend.wishlist.page');
        expect(redirectParameters).toEqual({
            wishlistId: 'test-wishlist',
            p: '2',
            order: 'name-asc',
        });
    });

    describe('limit parameter', () => {
        let sendDataRequest;

        beforeEach(() => {
            sendDataRequest = jest.spyOn(listingPlugin, 'sendDataRequest').mockImplementation(() => {});
            jest.spyOn(listingPlugin, '_scrollTopOfListing').mockImplementation(() => {});
        });

        test('keeps the limit of the URL when the page changes', () => {
            listingPlugin._urlFilterParams = { limit: '48', p: '1' };

            listingPlugin._buildRequest(true, { p: '2' });

            expect(sendDataRequest.mock.calls[0][0].get('limit')).toBe('48');
            expect(sendDataRequest.mock.calls[0][0].get('p')).toBe('2');
            expect(new URL(window.location).searchParams.get('limit')).toBe('48');
        });

        test('keeps the limit for following requests', () => {
            listingPlugin._urlFilterParams = { limit: '48' };

            listingPlugin._buildRequest(true, { p: '2' });
            listingPlugin._buildRequest(true, { p: '3' });

            expect(sendDataRequest.mock.calls[1][0].get('limit')).toBe('48');
        });

        test('prefers a limit set by a registered filter over the limit of the URL', () => {
            listingPlugin._urlFilterParams = { limit: '48' };
            listingPlugin._registry = [{ getValues: () => ({ limit: '12' }) }];

            listingPlugin._buildRequest(true);

            expect(sendDataRequest.mock.calls[0][0].get('limit')).toBe('12');
        });

        test('sends no limit when the URL has none', () => {
            listingPlugin._urlFilterParams = {};

            listingPlugin._buildRequest(true, { p: '2' });

            expect(sendDataRequest.mock.calls[0][0].has('limit')).toBe(false);
        });
    });
});
